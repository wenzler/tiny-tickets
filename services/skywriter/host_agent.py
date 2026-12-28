#!/usr/bin/env python3
"""Reference Skywriter stage 1.5 single-KVM host agent.

Supports a real libvirt/QEMU backend using `virsh` and `qemu-img` command
arrays, plus a deterministic fake backend for tests/demo. No third-party Python
packages are required.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import platform
import re
import shutil
import struct
import subprocess
import sys
import tempfile
import threading
from pathlib import Path
from typing import Any
from urllib.parse import urlparse, parse_qs

sys.path.insert(0, str(Path(__file__).resolve().parent))
from common import (  # noqa: E402
    JsonState,
    PROVIDER_API_VERSION,
    ProviderError,
    assert_contract_header,
    http_json_request,
    json_response,
    make_handler,
    make_server,
    parse_listen,
    read_json_body,
    read_token_file,
    serve_server,
    utc_now,
)

HOST_STATES = {'discovered', 'quarantined', 'enrolled', 'available', 'assigned', 'ready', 'maintenance', 'retired'}
VM_STATES = {'pending', 'defined', 'running', 'stopped', 'error', 'deleting', 'deleted'}
SUPPORTED_VM_OPS = {
    'virtual_machine.create', 'virtual_machine.define', 'virtual_machine.update',
    'virtual_machine.start', 'virtual_machine.stop', 'virtual_machine.restart',
    'virtual_machine.delete', 'virtual_machine.clone',
}
SUPPORTED_HOST_OPS = {
    'host.discover', 'host.enroll', 'host.provision', 'host.sync', 'host.reimage', 'host.retire',
}
SUPPORTED_IMAGE_OPS = {'guest_image.prepare', 'guest_image.verify', 'image.prepare', 'image.verify'}
SAFE_ID = re.compile(r'^[A-Za-z0-9][A-Za-z0-9_.-]{0,158}$')
GUEST_IMAGE_FORMATS = {'qcow2', 'raw', 'iso'}
GUEST_PROVISIONING_MODES = {'cloud_init', 'kickstart', 'preseed', 'autoinstall'}
SSH_KEY_TYPES = {
    'ssh-ed25519', 'ssh-rsa', 'ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384',
    'ecdsa-sha2-nistp521', 'sk-ssh-ed25519@openssh.com', 'sk-ecdsa-sha2-nistp256@openssh.com',
}
SAFE_INSTANCE_ID = re.compile(r'^[A-Za-z0-9][A-Za-z0-9._:-]{3,127}$')
SAFE_HOSTNAME = re.compile(r'^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$')
SAFE_CONSOLE_HASH = re.compile(r'^\$(?:6|5|y|2[abxy])\$[A-Za-z0-9./$=]{8,}$')
SAFE_GUEST_USER = re.compile(r'^[a-z_][a-z0-9_-]{0,31}$')
SECRET_FIELD_RE = re.compile(r'(?:private.?key|secret|token|credential|api.?key|access.?key|passphrase)', re.I)


def file_digest(path: Path) -> tuple[str, int]:
    digest = hashlib.sha256()
    size = 0
    with path.open('rb') as handle:
        while True:
            chunk = handle.read(1024 * 1024)
            if not chunk:
                break
            digest.update(chunk)
            size += len(chunk)
    return digest.hexdigest(), size


def normalize_sha256(value: str) -> str:
    text = (value or '').strip().lower()
    if re.fullmatch(r'[a-f0-9]{64}', text):
        text = 'sha256:' + text
    if not re.fullmatch(r'sha256:[a-f0-9]{64}', text):
        raise ProviderError(422, 'validation_failed', 'A SHA-256 checksum in sha256:<64 hex> format is required.')
    return text


def reject_secret_fields(value: Any, *, allow_keys: set[str] | None = None, path: str = '', depth: int = 0) -> None:
    if depth > 6:
        raise ProviderError(422, 'validation_failed', 'Metadata is too deeply nested.')
    if isinstance(value, dict):
        for key, item in value.items():
            name = str(key)
            if SECRET_FIELD_RE.search(name) and name not in (allow_keys or set()):
                raise ProviderError(422, 'validation_failed', 'Secret or credential fields are not accepted in guest provisioning metadata.', {'field': path + name})
            if isinstance(item, str) and 'PRIVATE KEY' in item and 'BEGIN' in item:
                raise ProviderError(422, 'validation_failed', 'Private key material is not accepted in guest provisioning metadata.', {'field': path + name})
            if isinstance(item, (dict, list)):
                reject_secret_fields(item, allow_keys=allow_keys, path=path + name + '.', depth=depth + 1)
    elif isinstance(value, list):
        for index, item in enumerate(value):
            if isinstance(item, (dict, list)):
                reject_secret_fields(item, allow_keys=allow_keys, path=f'{path}{index}.', depth=depth + 1)
            elif isinstance(item, str) and 'PRIVATE KEY' in item and 'BEGIN' in item:
                raise ProviderError(422, 'validation_failed', 'Private key material is not accepted in guest provisioning metadata.', {'field': path})


def normalize_cloud_init_profile(raw: dict[str, Any] | None) -> dict[str, Any] | None:
    if raw is None:
        return None
    if not isinstance(raw, dict):
        raise ProviderError(422, 'validation_failed', 'cloudInit profile must be an object.')
    if 'consolePassword' in raw:
        raise ProviderError(422, 'validation_failed', 'Plaintext console passwords are not accepted; provide only a hashed console password.')
    reject_secret_fields(raw, allow_keys={'consolePasswordHash'})
    instance_id = str(raw.get('instanceId') or '').strip()
    if not SAFE_INSTANCE_ID.match(instance_id):
        raise ProviderError(422, 'validation_failed', 'A safe cloud-init instanceId is required.', {'field': 'instanceId'})
    hostname = str(raw.get('hostname') or '').strip().lower()
    if not hostname or len(hostname) > 253 or not SAFE_HOSTNAME.match(hostname):
        raise ProviderError(422, 'validation_failed', 'A safe DNS hostname is required for cloud-init.', {'field': 'hostname'})
    mode = str(raw.get('provisioningMode') or 'cloud_init').strip().lower()
    if mode not in GUEST_PROVISIONING_MODES:
        raise ProviderError(422, 'validation_failed', 'Unsupported cloud-init provisioning mode.', {'field': 'provisioningMode'})
    default_user = str(raw.get('defaultUser') or 'debian').strip().lower()
    if not SAFE_GUEST_USER.match(default_user):
        raise ProviderError(422, 'validation_failed', 'Invalid default guest user.', {'field': 'defaultUser'})
    keys_raw = raw.get('sshAuthorizedKeys') or []
    if isinstance(keys_raw, str):
        keys_raw = [line for line in keys_raw.splitlines() if line.strip()]
    if not isinstance(keys_raw, list) or len(keys_raw) > 32:
        raise ProviderError(422, 'validation_failed', 'sshAuthorizedKeys must be a bounded list of OpenSSH public keys.')
    keys: list[str] = []
    for value in keys_raw:
        key = str(value or '').strip()
        if not key:
            continue
        if len(key) > 2048 or any(ord(ch) < 32 or ord(ch) == 127 for ch in key):
            raise ProviderError(422, 'validation_failed', 'SSH public keys must be single-line text of at most 2048 characters.')
        parts = key.split(None, 2)
        if len(parts) < 2 or parts[0] not in SSH_KEY_TYPES or not re.fullmatch(r'[A-Za-z0-9+/=]+', parts[1]):
            raise ProviderError(422, 'validation_failed', 'Invalid OpenSSH public key line.')
        if key not in keys:
            keys.append(key)
    password_hash = str(raw.get('consolePasswordHash') or '').strip()
    if password_hash and (len(password_hash) > 255 or not SAFE_CONSOLE_HASH.match(password_hash)):
        raise ProviderError(422, 'validation_failed', 'Invalid hashed console password format.')
    network = raw.get('networkConfig')
    if isinstance(network, (dict, list)):
        reject_secret_fields(network)
        encoded = json.dumps(network, ensure_ascii=False, separators=(',', ':'))
        if len(encoded) > 8192:
            raise ProviderError(422, 'validation_failed', 'Network configuration is too large.')
    elif isinstance(network, str):
        network = network.strip()
        if network:
            if len(network) > 8192 or re.search(r'PRIVATE KEY|BEGIN [A-Z ]*KEY', network) or re.search(r'(?im)^[^#\n]*(?:password|passwd|token|secret|privateKey)\s*[:=]', network):
                raise ProviderError(422, 'validation_failed', 'Network configuration contains unsupported or secret content.')
            if any(ord(ch) < 32 and ch not in '\n\r\t' for ch in network):
                raise ProviderError(422, 'validation_failed', 'Network configuration contains control characters.')
        else:
            network = None
    elif network is not None:
        raise ProviderError(422, 'validation_failed', 'Network configuration must be an object or YAML text.')
    return {
        'instanceId': instance_id,
        'seedId': str(raw.get('seedId') or '').strip()[:80],
        'hostname': hostname,
        'defaultUser': default_user,
        'sshAuthorizedKeys': keys,
        'networkConfig': network,
        'consolePasswordHash': password_hash,
        'consolePasswordConfigured': bool(password_hash),
        'enableSerialConsole': raw.get('enableSerialConsole', True) is not False,
        'provisioningMode': mode,
        'guestImageId': str(raw.get('guestImageId') or '').strip()[:80],
    }


def normalize_guest_image(raw: dict[str, Any] | None) -> dict[str, Any] | None:
    if raw is None:
        return None
    if not isinstance(raw, dict):
        raise ProviderError(422, 'validation_failed', 'guestImage must be an object.')
    reject_secret_fields(raw)
    image_id = str(raw.get('id') or '').strip()
    if not SAFE_ID.match(image_id):
        raise ProviderError(422, 'validation_failed', 'A valid guest image id is required.')
    fmt = str(raw.get('format') or 'qcow2').strip().lower()
    if fmt not in GUEST_IMAGE_FORMATS:
        raise ProviderError(422, 'validation_failed', 'Unsupported guest image format.')
    checksum = normalize_sha256(str(raw.get('checksum') or ''))
    size_bytes = int(raw.get('sizeBytes') or 0)
    if size_bytes <= 0:
        raise ProviderError(422, 'validation_failed', 'Guest image sizeBytes must be positive.')
    source_type = str(raw.get('sourceType') or 'path').strip().lower()
    source_locator = str(raw.get('sourceLocator') or raw.get('sourcePath') or '').strip()
    if source_type not in {'path', 'url', 'registry'}:
        raise ProviderError(422, 'validation_failed', 'Unsupported guest image source type.')
    if source_locator:
        if len(source_locator) > 500 or any(ord(ch) < 32 or ord(ch) == 127 for ch in source_locator):
            raise ProviderError(422, 'validation_failed', 'Unsafe guest image source locator.')
        if '..' in Path(source_locator).parts:
            raise ProviderError(422, 'validation_failed', 'Guest image source locator must not traverse directories.')
    firmwares = [str(f).lower() for f in (raw.get('firmwares') or ['bios', 'uefi']) if str(f).lower() in {'bios', 'uefi'}]
    if not firmwares:
        firmwares = ['bios', 'uefi']
    modes = [str(m).lower() for m in (raw.get('provisioningModes') or ['cloud_init']) if str(m).lower() in GUEST_PROVISIONING_MODES]
    if not modes:
        modes = ['cloud_init']
    return {
        'id': image_id, 'name': str(raw.get('name') or '')[:160], 'distro': str(raw.get('distro') or 'generic')[:40],
        'version': str(raw.get('version') or '')[:60], 'release': str(raw.get('release') or '')[:60],
        'architecture': str(raw.get('architecture') or 'x86_64')[:20], 'format': fmt,
        'sourceType': source_type, 'sourceLocator': source_locator, 'checksum': checksum,
        'sizeBytes': size_bytes, 'firmwares': firmwares, 'cloudInit': raw.get('cloudInit', True) is not False,
        'guestTools': raw.get('guestTools', True) is not False,
        'defaultUser': str(raw.get('defaultUser') or '')[:32], 'provisioningModes': modes,
    }


def yaml_scalar(value: str) -> str:
    return json.dumps(str(value), ensure_ascii=False)


def build_cloud_init_files(profile: dict[str, Any], image: dict[str, Any] | None = None) -> dict[str, str]:
    hostname = profile['hostname']
    default_user = profile.get('defaultUser') or ((image or {}).get('defaultUser') or 'debian')
    if not SAFE_GUEST_USER.match(default_user):
        default_user = 'debian'
    meta = f"instance-id: {profile['instanceId']}\nlocal-hostname: {hostname}\n"
    lines = [
        '#cloud-config',
        f'hostname: {yaml_scalar(hostname)}',
        'preserve_hostname: false',
        'disable_root: true',
        'ssh_pwauth: ' + ('true' if profile.get('consolePasswordHash') else 'false'),
        'users:',
        f'  - name: {yaml_scalar(default_user)}',
        '    gecos: Skywriter guest',
        '    shell: /bin/bash',
        '    lock_passwd: ' + ('false' if profile.get('consolePasswordHash') else 'true'),
    ]
    if profile.get('consolePasswordHash'):
        lines.append('    passwd: ' + yaml_scalar(profile['consolePasswordHash']))
    keys = profile.get('sshAuthorizedKeys') or []
    if keys:
        lines.append('    ssh_authorized_keys:')
        lines.extend('      - ' + yaml_scalar(key) for key in keys)
    if profile.get('enableSerialConsole', True):
        lines.append('runcmd:')
        lines.append('  - [systemctl, enable, --now, serial-getty@ttyS0.service]')
    network = profile.get('networkConfig')
    if isinstance(network, (dict, list)):
        network_text = json.dumps(network, ensure_ascii=False, indent=2) + '\n'
    elif isinstance(network, str) and network.strip():
        network_text = network.strip() + '\n'
    else:
        network_text = 'version: 2\nethernets: {}\n'
    return {'meta-data': meta, 'user-data': '\n'.join(lines) + '\n', 'network-config': network_text}


def write_seed_files(seed_dir: Path, files: dict[str, str], *, overwrite: bool = False) -> Path:
    if seed_dir.exists():
        if not overwrite:
            raise ProviderError(409, 'seed_exists', 'The cloud-init seed directory already exists.')
        shutil.rmtree(seed_dir, ignore_errors=True)
    seed_dir.mkdir(parents=True, exist_ok=False, mode=0o700)
    try:
        os.chmod(seed_dir, 0o700)
        for name in ('meta-data', 'user-data', 'network-config'):
            if name not in files:
                continue
            target = seed_dir / name
            data = str(files[name]).encode('utf-8')
            fd, tmp_name = tempfile.mkstemp(prefix='.' + name + '-', dir=str(seed_dir))
            try:
                with os.fdopen(fd, 'wb') as handle:
                    handle.write(data)
                    handle.flush()
                    os.fsync(handle.fileno())
                os.chmod(tmp_name, 0o600)
                os.replace(tmp_name, target)
            except Exception:
                try:
                    os.unlink(tmp_name)
                except OSError:
                    pass
                raise
        return seed_dir
    except Exception:
        shutil.rmtree(seed_dir, ignore_errors=True)
        raise


def _iso_both16(value: int) -> bytes:
    return struct.pack('<H', value) + struct.pack('>H', value)


def _iso_both32(value: int) -> bytes:
    return struct.pack('<I', value) + struct.pack('>I', value)


def _iso_dir_record(name: bytes, extent: int, length: int, flags: int, system_use: bytes = b'') -> bytes:
    name = name or b'\x00'
    base = bytearray(33)
    base[0] = 0
    base[1] = 0
    base[2:10] = _iso_both32(extent)
    base[10:18] = _iso_both32(length)
    base[18:25] = bytes([126, 1, 1, 0, 0, 0, 0])
    base[25] = flags
    base[26] = 0
    base[27] = 0
    base[28:32] = _iso_both16(1)
    base[32] = len(name)
    base.extend(name)
    if len(base) % 2 == 1:
        base.append(0)
    base.extend(system_use)
    if len(base) % 2 == 1:
        base.append(0)
    base[0] = len(base)
    return bytes(base)


def build_nocloud_iso(files: dict[str, str], volume_label: str = 'cidata') -> bytes:
    # Dependency-free NoCloud ISO9660 seed image with Rock Ridge lowercase names.
    names = [('user-data', 'USER_DATA.;1'), ('meta-data', 'META_DATA.;1'), ('network-config', 'NETWORK_CONFIG.;1')]
    payloads: list[tuple[str, str, bytes]] = []
    for lower, ident in names:
        content = str(files.get(lower, '')).encode('utf-8')
        payloads.append((lower, ident, content))
    sector = 2048
    root_dir_sector = 20
    next_sector = 21
    extents: list[tuple[str, str, bytes, int, int]] = []
    for lower, ident, content in payloads:
        sectors = max(1, (len(content) + sector - 1) // sector)
        extents.append((lower, ident, content, next_sector, sectors))
        next_sector += sectors
    total_sectors = next_sector
    dot_rr = b'SP' + bytes([7, 1, 0xBE, 0xEF, 0])
    entries = bytearray()
    entries.extend(_iso_dir_record(b'\x00', root_dir_sector, sector, 2, dot_rr))
    entries.extend(_iso_dir_record(b'\x01', root_dir_sector, sector, 2))
    for lower, ident, content, extent, _sectors in extents:
        nm_name = lower.encode('ascii')
        nm = b'NM' + bytes([5 + len(nm_name), 1, 0]) + nm_name
        entries.extend(_iso_dir_record(ident.encode('ascii'), extent, len(content), 0, nm))
    if len(entries) > sector:
        raise ProviderError(500, 'seed_iso_failed', 'Cloud-init seed metadata is too large for one directory sector.')
    root_record = _iso_dir_record(b'\x00', root_dir_sector, sector, 2)
    path_table = bytes([1, 0]) + struct.pack('<I', root_dir_sector) + struct.pack('<H', 1) + b'\x00'
    if len(path_table) % 2:
        path_table += b'\x00'
    path_table_m = bytes([1, 0]) + struct.pack('>I', root_dir_sector) + struct.pack('>H', 1) + b'\x00'
    if len(path_table_m) % 2:
        path_table_m += b'\x00'
    pvd = bytearray(sector)
    pvd[0] = 1
    pvd[1:6] = b'CD001'
    pvd[6] = 1
    pvd[8:40] = b' ' * 32
    label = (volume_label or 'cidata')[:32].upper().encode('ascii', errors='replace')
    pvd[40:72] = label + b' ' * (32 - len(label))
    pvd[80:88] = _iso_both32(total_sectors)
    pvd[120:124] = _iso_both16(1)
    pvd[124:128] = _iso_both16(1)
    pvd[128:132] = _iso_both16(sector)
    pvd[132:140] = _iso_both32(len(path_table))
    pvd[140:144] = struct.pack('<I', 18)
    pvd[148:152] = struct.pack('<I', 19)
    pvd[156:190] = root_record
    pvd[190:318] = b' ' * 128
    pvd[318:446] = b' ' * 128
    pvd[446:574] = b' ' * 128
    pvd[574:702] = b' ' * 128
    pvd[702:739] = b' ' * 37
    pvd[739:776] = b' ' * 37
    pvd[776:813] = b' ' * 37
    date17 = b'2026010100000000' + b'\x00'
    pvd[813:830] = date17
    pvd[830:847] = date17
    pvd[847:864] = b'0' * 16 + b'\x00'
    pvd[864:881] = b'0' * 16 + b'\x00'
    pvd[881] = 1
    if len(pvd) != sector:
        raise ProviderError(500, 'seed_iso_failed', 'Cloud-init ISO primary volume descriptor is invalid.')
    terminator = bytearray(sector)
    terminator[0] = 255
    terminator[1:6] = b'CD001'
    terminator[6] = 1
    image = bytearray(total_sectors * sector)
    image[16 * sector:17 * sector] = pvd
    image[17 * sector:18 * sector] = terminator
    image[18 * sector:18 * sector + len(path_table)] = path_table
    image[19 * sector:19 * sector + len(path_table_m)] = path_table_m
    image[root_dir_sector * sector:root_dir_sector * sector + len(entries)] = entries
    for _lower, _ident, content, extent, _sectors in extents:
        offset = extent * sector
        image[offset:offset + len(content)] = content
    return bytes(image)


def prepare_image_copy(
    source_path: Path,
    output_dir: Path,
    *,
    checksum: str = '',
    size_bytes: int = 0,
    output_name: str = '',
    format: str = 'qcow2',
    allowed_roots: list[Path] | None = None,
) -> dict[str, Any]:
    source = source_path.expanduser().resolve()
    if allowed_roots:
        allowed = False
        for root in allowed_roots:
            try:
                source.relative_to(root.expanduser().resolve())
                allowed = True
                break
            except ValueError:
                continue
        if not allowed:
            raise ProviderError(422, 'path_not_allowed', 'The guest image source path is outside the configured allowed directories.')
    if not source.is_file():
        raise ProviderError(404, 'guest_image_not_found', 'The guest image source file does not exist.')
    digest, actual_size = file_digest(source)
    expected = normalize_sha256(checksum) if checksum else 'sha256:' + digest
    if expected != 'sha256:' + digest:
        raise ProviderError(422, 'guest_image_checksum_mismatch', 'Guest image checksum verification failed.', {'expected': expected, 'actual': 'sha256:' + digest})
    if size_bytes > 0 and size_bytes != actual_size:
        raise ProviderError(422, 'guest_image_size_mismatch', 'Guest image size verification failed.', {'expected': size_bytes, 'actual': actual_size})
    fmt = (format or 'qcow2').strip().lower()
    if fmt not in GUEST_IMAGE_FORMATS:
        raise ProviderError(422, 'validation_failed', 'Unsupported guest image format.')
    base_name = (output_name or source.stem or 'image').strip()
    if not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,120}', base_name):
        raise ProviderError(422, 'validation_failed', 'Invalid guest image output name.')
    output_dir = output_dir.expanduser().resolve()
    output_dir.mkdir(parents=True, exist_ok=True, mode=0o700)
    target = (output_dir / f'{base_name}.{fmt}').resolve()
    if target.parent != output_dir:
        raise ProviderError(422, 'validation_failed', 'Guest image output path escapes the configured directory.')
    fd, tmp_name = tempfile.mkstemp(prefix='.image-', dir=str(output_dir))
    try:
        with os.fdopen(fd, 'wb') as out_handle, source.open('rb') as in_handle:
            shutil.copyfileobj(in_handle, out_handle)
            out_handle.flush()
            os.fsync(out_handle.fileno())
        os.chmod(tmp_name, 0o600)
        os.replace(tmp_name, target)
    except Exception:
        try:
            os.unlink(tmp_name)
        except OSError:
            pass
        raise
    return {
        'path': str(target), 'format': fmt, 'checksum': 'sha256:' + digest,
        'sizeBytes': actual_size, 'verified': True, 'sha256': digest,
    }


def build_seed_files_for_vm(profile: dict[str, Any], image: dict[str, Any] | None) -> dict[str, str]:
    reject_secret_fields(profile, allow_keys={'consolePasswordHash'})
    if 'consolePassword' in profile:
        raise ProviderError(422, 'validation_failed', 'Plaintext console passwords are never accepted.')
    return build_cloud_init_files(profile, image)


SAFE_ID = re.compile(r'^[A-Za-z0-9][A-Za-z0-9_.-]{0,158}$')


def host_facts(backend_name: str, hostname: str, cpu_cores: int, memory_gib: int, libvirt_version: str) -> dict[str, Any]:
    return {
        'provider': 'control-mvp-host-agent',
        'backend': backend_name,
        'hostname': hostname,
        'cpuCores': max(1, cpu_cores),
        'memoryGiB': max(1, memory_gib),
        'libvirtVersion': libvirt_version,
        'kvmDevicePresent': os.path.exists('/dev/kvm'),
        'observedAt': utc_now(),
    }


def safe_domain_name(resource_id: str) -> str:
    raw = (resource_id or '').strip()
    if not raw:
        raise ProviderError(422, 'validation_failed', 'A virtual machine resource identifier is required.')
    cleaned = re.sub(r'[^A-Za-z0-9_.-]+', '-', raw).strip('.-')
    if not cleaned:
        raise ProviderError(422, 'validation_failed', 'The virtual machine resource identifier contains no usable characters.')
    name = 'sw-' + cleaned[:50]
    if not SAFE_ID.match(name):
        raise ProviderError(422, 'validation_failed', 'The virtual machine domain name is invalid.')
    return name


def xml_escape(value: str) -> str:
    return (value.replace('&', '&amp;').replace('<', '&lt;').replace('>', '&gt;')
            .replace('"', '&quot;').replace("'", '&apos;'))


def domain_xml(
    name: str,
    vcpus: int,
    memory_gib: int,
    disk_path: str,
    nic_count: int,
    *,
    memory_mib: int | None = None,
    kernel_path: str = '',
    initrd_path: str = '',
    cmdline: str = '',
    seed_iso: str = '',
    firmware: str = 'bios',
) -> str:
    if not SAFE_ID.match(name):
        raise ProviderError(422, 'validation_failed', 'Invalid libvirt domain name.')
    if vcpus < 1 or vcpus > 512:
        raise ProviderError(422, 'validation_failed', 'CPU cores must be between 1 and 512.')
    effective_memory_mib = int(memory_mib) if memory_mib is not None else int(memory_gib) * 1024
    if effective_memory_mib < 16 or effective_memory_mib > 1073741824:
        raise ProviderError(422, 'validation_failed', 'Memory must be between 16 MiB and 1 TiB.')
    escaped_disk = xml_escape(disk_path)
    network = ("    <interface type='network'>\n      <source network='default'/>\n      <model type='virtio'/>\n    </interface>\n" if nic_count > 0 else '')
    fw = (firmware or 'bios').strip().lower()
    if fw not in {'bios', 'uefi'}:
        raise ProviderError(422, 'validation_failed', 'Unsupported firmware mode.')
    os_attr = " firmware='efi'" if fw == 'uefi' else ''
    if kernel_path:
        direct_boot = (
            f"    <kernel>{xml_escape(kernel_path)}</kernel>\n"
            + (f"    <initrd>{xml_escape(initrd_path)}</initrd>\n" if initrd_path else '')
            + (f"    <cmdline>{xml_escape(cmdline)}</cmdline>\n" if cmdline else '')
        )
        os_block = f"  <os{os_attr}>\n    <type arch='x86_64'>hvm</type>\n" + direct_boot + "  </os>\n"
    else:
        os_block = f"  <os{os_attr}>\n    <type arch='x86_64'>hvm</type>\n    <boot dev='hd'/>\n  </os>\n"
    seed_disk = ''
    if seed_iso:
        seed_disk = (
            "    <disk type='file' device='cdrom'>\n"
            "      <driver name='qemu' type='raw'/>\n"
            f"      <source file='{xml_escape(seed_iso)}'/>\n"
            "      <target dev='sda' bus='sata'/>\n"
            "      <readonly/>\n"
            "    </disk>\n"
        )
    return (
        "<domain type='kvm'>\n"
        f"  <name>{xml_escape(name)}</name>\n"
        f"  <memory unit='MiB'>{effective_memory_mib}</memory>\n"
        f"  <vcpu placement='static'>{vcpus}</vcpu>\n"
        f"{os_block}"
        "  <features><acpi/><apic/></features>\n"
        "  <devices>\n"
        "    <disk type='file' device='disk'>\n"
        "      <driver name='qemu' type='qcow2'/>\n"
        f"      <source file='{escaped_disk}'/>\n"
        "      <target dev='vda' bus='virtio'/>\n"
        "    </disk>\n"
        f"{seed_disk}"
        f"{network}"
        "    <serial type='pty'><target port='0'/></serial>\n"
        "    <console type='pty'><target type='serial' port='0'/></console>\n"
        "  </devices>\n"
        "</domain>\n"
    )


class CommandRunner:
    def run(self, args: list[str], *, input_text: str | None = None, timeout: int = 60) -> subprocess.CompletedProcess[str]:
        try:
            return subprocess.run(
                args,
                input=input_text,
                text=True,
                capture_output=True,
                timeout=timeout,
                check=False,
                env={**os.environ, 'LC_ALL': 'C'},
            )
        except FileNotFoundError:
            raise ProviderError(502, 'host_command_missing', f'Required host command is not installed: {args[0]}')
        except subprocess.TimeoutExpired:
            raise ProviderError(504, 'host_command_timeout', f'Host command timed out: {args[0]}')

    def ok(self, args: list[str], *, input_text: str | None = None, timeout: int = 60) -> str:
        result = self.run(args, input_text=input_text, timeout=timeout)
        if result.returncode != 0:
            message = (result.stderr or result.stdout or '').strip().splitlines()
            safe = message[0][:240] if message else 'command failed'
            raise ProviderError(502, 'host_command_failed', f'Host command failed: {args[0]}', {'exitCode': result.returncode, 'message': safe})
        return result.stdout.strip()


class FakeBackend:
    name = 'fake'

    def __init__(self, state_file: str):
        self.state = JsonState(state_file, lambda: {'version': 1, 'host': {}, 'vms': {}})
        self.lock = threading.RLock()

    def host_info(self) -> dict[str, Any]:
        return {
            'hostname': platform.node() or 'kvm-host',
            'cpuCores': max(1, os.cpu_count() or 4),
            'memoryGiB': 8192,
            'libvirtVersion': 'fake-libvirt-9.0',
            'domainState': 'fake',
        }

    def ensure_disk(self, domain: str, size_gib: int) -> str:
        _ = size_gib
        return f'fake://{domain}.qcow2'

    def provision_from_image(self, domain: str, source_path: str, size_gib: int, format: str = 'qcow2', checksum: str = '', size_bytes: int = 0) -> str:
        _ = size_gib
        source = Path(source_path).expanduser()
        if not source.is_file():
            raise ProviderError(404, 'guest_image_not_found', 'The guest image source file does not exist.')
        digest, actual_size = file_digest(source)
        expected = normalize_sha256(checksum) if checksum else 'sha256:' + digest
        if expected != 'sha256:' + digest:
            raise ProviderError(422, 'guest_image_checksum_mismatch', 'Guest image checksum verification failed.', {'expected': expected, 'actual': 'sha256:' + digest})
        if size_bytes > 0 and size_bytes != actual_size:
            raise ProviderError(422, 'guest_image_size_mismatch', 'Guest image size verification failed.', {'expected': size_bytes, 'actual': actual_size})
        fmt = (format or 'qcow2').lower()
        return f'fake://{domain}.{fmt}'

    def define(self, name: str, vcpus: int, memory_gib: int, disk_ref: str, nic_count: int, *, seed_iso: str = '', firmware: str = 'bios', extra: dict[str, Any] | None = None) -> None:
        with self.lock:
            doc = self.state.read()
            existing = doc['vms'].get(name)
            doc['vms'][name] = {
                'name': name,
                'state': existing.get('state') if existing and existing.get('state') in {'running', 'stopped'} else 'defined',
                'vcpus': vcpus,
                'memoryGiB': memory_gib,
                'diskRef': disk_ref,
                'nicCount': nic_count,
                'seedIso': seed_iso,
                'firmware': firmware,
                'guestImageId': (extra or {}).get('guestImageId'),
                'instanceId': (extra or {}).get('instanceId'),
                'seedId': (extra or {}).get('seedId'),
                'updatedAt': utc_now(),
            }
            self.state.save(doc)

    def set_state(self, name: str, state: str) -> None:
        with self.lock:
            doc = self.state.read()
            vm = doc['vms'].get(name)
            if vm is None:
                raise ProviderError(404, 'vm_not_found', 'The virtual machine domain is not defined on this host.')
            vm['state'] = state
            vm['updatedAt'] = utc_now()
            self.state.save(doc)

    def delete(self, name: str) -> None:
        with self.lock:
            doc = self.state.read()
            doc['vms'].pop(name, None)
            self.state.save(doc)

    def copy_disk(self, source_domain: str, target_domain: str) -> str:
        _ = source_domain
        return f'fake://{target_domain}.qcow2'


class LibvirtBackend:
    name = 'libvirt'

    def __init__(
        self,
        vm_dir: str,
        runner: CommandRunner | None = None,
        virsh_bin: str = 'virsh',
        qemu_img_bin: str = 'qemu-img',
        *,
        memory_mib: int | None = None,
        kernel_path: str = '',
        initrd_path: str = '',
        cmdline: str = '',
        image_dir: str = '',
    ):
        self.vm_dir = Path(vm_dir)
        self.image_dir = Path(image_dir).expanduser().resolve() if image_dir else None
        self.runner = runner or CommandRunner()
        self.virsh = virsh_bin
        self.qemu_img = qemu_img_bin
        self.memory_mib = max(16, min(1048576, int(memory_mib))) if memory_mib else None
        self.kernel_path = kernel_path.strip()
        self.initrd_path = initrd_path.strip()
        self.cmdline = cmdline.strip()
        for label, path in [('kernel', self.kernel_path), ('initrd', self.initrd_path)]:
            if path and not Path(path).is_file():
                raise ProviderError(422, 'validation_failed', f'Configured lab {label} file does not exist.')

    def host_info(self) -> dict[str, Any]:
        memory_kib = 0
        try:
            for line in Path('/proc/meminfo').read_text(encoding='utf-8', errors='replace').splitlines():
                if line.startswith('MemTotal:'):
                    memory_kib = int(line.split()[1])
                    break
        except OSError:
            pass
        cpu = os.cpu_count() or 1
        version = 'unknown'
        result = self.runner.run([self.virsh, 'version'])
        if result.returncode == 0:
            for line in (result.stdout or '').splitlines():
                if line.strip().startswith('Using library:'):
                    version = line.split(':', 1)[1].strip()
                    break
        return {
            'hostname': platform.node() or 'kvm-host',
            'cpuCores': max(1, cpu),
            'memoryGiB': max(1, memory_kib // 1048576) if memory_kib else 1,
            'libvirtVersion': version,
            'domainState': 'libvirt',
        }

    def _safe_path(self, name: str) -> Path:
        if not SAFE_ID.match(name):
            raise ProviderError(422, 'validation_failed', 'Invalid virtual machine domain name.')
        self.vm_dir.mkdir(parents=True, exist_ok=True)
        base = self.vm_dir.resolve()
        candidate = (base / f'{name}.qcow2').resolve()
        if candidate.parent != base:
            raise ProviderError(422, 'validation_failed', 'Virtual machine disk path escapes the configured directory.')
        return candidate

    def ensure_disk(self, domain: str, size_gib: int) -> str:
        path = self._safe_path(domain)
        if path.exists():
            return str(path)
        size_gib = max(1, min(1024, int(size_gib or 1)))
        self.runner.ok([self.qemu_img, 'create', '-f', 'qcow2', str(path), f'{size_gib}G'], timeout=120)
        return str(path)

    def _safe_image_source(self, source_path: str) -> Path:
        raw = (source_path or '').strip()
        if not raw or any(ord(ch) < 32 or ord(ch) == 127 for ch in raw):
            raise ProviderError(422, 'validation_failed', 'A valid guest image source path is required.')
        if '..' in Path(raw).parts:
            raise ProviderError(422, 'validation_failed', 'The guest image source path must not traverse directories.')
        source = Path(raw).expanduser().resolve()
        if self.image_dir is not None:
            try:
                source.relative_to(self.image_dir)
            except ValueError:
                raise ProviderError(422, 'path_not_allowed', 'The guest image source path is outside the configured image directory.')
        if not source.is_file():
            raise ProviderError(404, 'guest_image_not_found', 'The guest image source file does not exist.')
        return source

    def provision_from_image(self, domain: str, source_path: str, size_gib: int, format: str = 'qcow2', checksum: str = '', size_bytes: int = 0) -> str:
        _ = format
        source = self._safe_image_source(source_path)
        digest, actual_size = file_digest(source)
        if checksum:
            expected = normalize_sha256(checksum)
            if expected != 'sha256:' + digest:
                raise ProviderError(422, 'guest_image_checksum_mismatch', 'Guest image checksum verification failed.', {'expected': expected, 'actual': 'sha256:' + digest})
        if size_bytes > 0 and size_bytes != actual_size:
            raise ProviderError(422, 'guest_image_size_mismatch', 'Guest image size verification failed.', {'expected': size_bytes, 'actual': actual_size})
        target = self._safe_path(domain)
        if target.exists():
            return str(target)
        self.runner.ok([self.qemu_img, 'convert', '-O', 'qcow2', str(source), str(target)], timeout=300)
        size_gib = max(1, min(1024, int(size_gib or 1)))
        self.runner.ok([self.qemu_img, 'resize', str(target), f'{size_gib}G'], timeout=120)
        return str(target)

    def define(self, name: str, vcpus: int, memory_gib: int, disk_ref: str, nic_count: int, *, seed_iso: str = '', firmware: str = 'bios', extra: dict[str, Any] | None = None) -> None:
        _ = extra
        xml = domain_xml(
            name, vcpus, memory_gib, disk_ref, nic_count,
            memory_mib=self.memory_mib,
            kernel_path=self.kernel_path,
            initrd_path=self.initrd_path,
            cmdline=self.cmdline,
            seed_iso=seed_iso,
            firmware=firmware,
        )
        self.vm_dir.mkdir(parents=True, exist_ok=True)
        fd, tmp_name = tempfile.mkstemp(prefix='.domain-', suffix='.xml', dir=str(self.vm_dir))
        try:
            with os.fdopen(fd, 'w', encoding='utf-8') as handle:
                handle.write(xml)
            self.runner.ok([self.virsh, 'define', tmp_name], timeout=60)
        finally:
            try:
                os.unlink(tmp_name)
            except OSError:
                pass

    def _domain_state(self, name: str) -> str:
        result = self.runner.run([self.virsh, 'domstate', name])
        if result.returncode != 0:
            return 'absent'
        text = (result.stdout or '').strip().lower()
        if 'running' in text:
            return 'running'
        if 'shut off' in text or 'stopped' in text or 'paused' in text:
            return 'stopped'
        if 'crashed' in text:
            return 'error'
        return text or 'unknown'

    def set_state(self, name: str, state: str) -> None:
        if state == 'running':
            self.runner.ok([self.virsh, 'start', name], timeout=60)
        elif state == 'stopped':
            if self._domain_state(name) == 'running':
                result = self.runner.run([self.virsh, 'shutdown', name], timeout=60)
                if result.returncode != 0:
                    raise ProviderError(502, 'host_command_failed', 'Unable to request a graceful virtual machine shutdown.')
                # Best effort poll with short timeout; fall back to destroy.
                import time
                for _ in range(20):
                    if self._domain_state(name) != 'running':
                        return
                    time.sleep(0.5)
                self.runner.ok([self.virsh, 'destroy', name], timeout=60)
        elif state == 'restarted':
            if self._domain_state(name) == 'running':
                self.runner.ok([self.virsh, 'reboot', name], timeout=60)
            else:
                self.runner.ok([self.virsh, 'start', name], timeout=60)
        else:
            raise ProviderError(422, 'validation_failed', 'Unsupported domain state transition.')

    def delete(self, name: str) -> None:
        if self._domain_state(name) == 'running':
            self.runner.run([self.virsh, 'destroy', name], timeout=60)
        result = self.runner.run([self.virsh, 'undefine', name, '--nvram', '--remove-all-storage'], timeout=60)
        if result.returncode != 0:
            result = self.runner.run([self.virsh, 'undefine', name, '--remove-all-storage'], timeout=60)
        if result.returncode != 0:
            # Treat already-absent domains as deleted; otherwise surface failure.
            if self._domain_state(name) != 'absent':
                raise ProviderError(502, 'host_command_failed', 'Unable to undefine the virtual machine domain.')
        path = self._safe_path(name)
        try:
            if path.exists():
                path.unlink()
        except OSError:
            raise ProviderError(502, 'host_disk_cleanup_failed', 'Unable to remove the virtual machine disk.')

    def copy_disk(self, source_domain: str, target_domain: str) -> str:
        source = self._safe_path(source_domain)
        target = self._safe_path(target_domain)
        if source.exists():
            self.runner.ok([self.qemu_img, 'convert', '-O', 'qcow2', str(source), str(target)], timeout=300)
        else:
            self.runner.ok([self.qemu_img, 'create', '-f', 'qcow2', str(target), '10G'], timeout=120)
        return str(target)

    def observed_domain_facts(self, name: str, state: str) -> dict[str, Any]:
        return {'domainName': name, 'domainState': state, 'observedAt': utc_now()}


class HostAgentService:
    def __init__(self, backend: Any, state_dir: str, image_dir: str = ''):
        self.backend = backend
        self.state_dir = state_dir
        self.image_dir = image_dir
        self.op_state = JsonState(os.path.join(state_dir, 'host-operations.json'), lambda: {'version': 1, 'operations': {}})
        self.lock = threading.RLock()

    def _allowed_image_roots(self) -> list[Path]:
        roots = [Path(self.state_dir)]
        if self.image_dir:
            roots.append(Path(self.image_dir))
        return roots

    def prepare_image(self, payload: dict[str, Any]) -> dict[str, Any]:
        if not isinstance(payload, dict):
            raise ProviderError(422, 'validation_failed', 'Image preparation input must be an object.')
        reject_secret_fields({k: v for k, v in payload.items() if k not in {'checksum', 'sourceLocator', 'sourcePath'}})
        source_raw = str(payload.get('sourcePath') or payload.get('path') or payload.get('sourceLocator') or '').strip()
        if not source_raw:
            raise ProviderError(422, 'validation_failed', 'A guest image source path is required.')
        output_name = str(payload.get('outputName') or payload.get('imageId') or Path(source_raw).stem or 'image').strip()
        if not re.fullmatch(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,120}', output_name):
            raise ProviderError(422, 'validation_failed', 'Invalid guest image output name.')
        checksum = str(payload.get('checksum') or '')
        size_bytes = int(payload.get('sizeBytes') or 0)
        if size_bytes <= 0 and payload.get('sizeGiB'):
            size_bytes = int(round(float(payload.get('sizeGiB')) * 1073741824))
        fmt = str(payload.get('format') or 'qcow2').strip().lower()
        result = prepare_image_copy(
            Path(source_raw), Path(self.state_dir) / 'images',
            checksum=checksum, size_bytes=size_bytes, output_name=output_name,
            format=fmt, allowed_roots=self._allowed_image_roots(),
        )
        result['imageId'] = str(payload.get('imageId') or 'img_' + result['sha256'][:16])
        result['verified'] = True
        return result

    def _seed_paths(self, domain: str) -> tuple[Path, Path]:
        seed_dir = Path(self.state_dir) / 'seeds' / domain
        return seed_dir, seed_dir / 'seed.iso'

    def _cleanup_seed(self, domain: str) -> None:
        seed_dir, _ = self._seed_paths(domain)
        shutil.rmtree(seed_dir, ignore_errors=True)

    def _write_cloud_init_seed(self, domain: str, profile: dict[str, Any], image: dict[str, Any] | None) -> tuple[str, dict[str, Any]]:
        files = build_seed_files_for_vm(profile, image)
        seed_dir, seed_iso = self._seed_paths(domain)
        write_seed_files(seed_dir, files, overwrite=True)
        iso_bytes = build_nocloud_iso(files)
        fd, tmp_name = tempfile.mkstemp(prefix='.seed-', dir=str(seed_dir))
        try:
            with os.fdopen(fd, 'wb') as handle:
                handle.write(iso_bytes)
                handle.flush()
                os.fsync(handle.fileno())
            os.chmod(tmp_name, 0o600)
            os.replace(tmp_name, seed_iso)
        except Exception:
            try:
                os.unlink(tmp_name)
            except OSError:
                pass
            raise
        metadata = {
            'seedMode': 'noCloud', 'instanceId': profile['instanceId'],
            'seedId': profile.get('seedId') or '', 'hostname': profile['hostname'],
            'defaultUser': profile.get('defaultUser') or 'debian',
            'sshAuthorizedKeyCount': len(profile.get('sshAuthorizedKeys') or []),
            'consolePasswordConfigured': bool(profile.get('consolePasswordHash')),
            'enableSerialConsole': profile.get('enableSerialConsole', True),
            'provisioningMode': profile.get('provisioningMode', 'cloud_init'),
            'seedIso': str(seed_iso),
            'seedFiles': ['meta-data', 'user-data', 'network-config'],
            'isoSha256': hashlib.sha256(iso_bytes).hexdigest(),
            'isoSizeBytes': len(iso_bytes),
        }
        return str(seed_iso), metadata

    def host_operation(self, payload: dict[str, Any], op_type: str) -> tuple[str, dict[str, Any], str]:
        observed_facts = self.backend.host_info()
        input_data = payload.get('input') if isinstance(payload.get('input'), dict) else {}
        target = str(input_data.get('desiredState') or '').strip().lower()
        state = {
            'host.discover': 'quarantined',
            'host.enroll': 'enrolled',
            'host.provision': 'ready',
            'host.sync': target if target in HOST_STATES else 'available',
            'host.retire': 'retired',
        }.get(op_type, 'ready')
        if op_type == 'host.reimage':
            return 'failed', host_facts(self.backend.name, observed_facts['hostname'], observed_facts['cpuCores'], observed_facts['memoryGiB'], observed_facts['libvirtVersion']), 'Host reimage is not implemented in the stage 1.5 MVP.'
        facts = host_facts(self.backend.name, observed_facts['hostname'], observed_facts['cpuCores'], observed_facts['memoryGiB'], observed_facts['libvirtVersion'])
        facts['state'] = state
        if input_data.get('hostName'):
            facts['requestedHostName'] = str(input_data.get('hostName'))[:120]
        return 'succeeded', facts, ''

    def vm_operation(self, payload: dict[str, Any], op_type: str) -> tuple[str, dict[str, Any], str]:
        input_data = payload.get('input') if isinstance(payload.get('input'), dict) else {}
        resource_id = str(payload.get('resourceId') or '').strip()
        name = safe_domain_name(resource_id)
        vcpus = max(1, min(512, int(input_data.get('cpuCores') or 2)))
        memory = max(1, min(1048576, int(input_data.get('memoryGiB') or 4)))
        disk_gib = max(1, min(1024, int(input_data.get('diskGiB') or 10)))
        nic_count = max(0, min(8, int(input_data.get('nicCount') or 0)))
        effective_mib = getattr(self.backend, 'memory_mib', None) or memory * 1024
        facts: dict[str, Any] = {'domainName': name, 'backend': self.backend.name, 'vcpus': vcpus, 'memoryGiB': memory, 'memoryMiB': effective_mib, 'diskGiB': disk_gib, 'nicCount': nic_count}
        seed_iso = ''
        try:
            guest_image = normalize_guest_image(input_data.get('guestImage') if isinstance(input_data.get('guestImage'), dict) else None)
            raw_ci = input_data.get('cloudInit') if isinstance(input_data.get('cloudInit'), dict) else None
            profile = normalize_cloud_init_profile(raw_ci) if raw_ci else None
            firmware = str(input_data.get('firmware') or 'bios').strip().lower()
            if firmware not in {'bios', 'uefi'}:
                raise ProviderError(422, 'validation_failed', 'Unsupported firmware mode.')
            if guest_image is not None:
                if firmware not in guest_image['firmwares']:
                    raise ProviderError(422, 'validation_failed', 'The guest image does not support the requested firmware mode.')
                facts['guestImageId'] = guest_image['id']
                facts['guestImageChecksum'] = guest_image['checksum']
                facts['guestImageFormat'] = guest_image['format']
            facts['firmware'] = firmware
            if profile is not None:
                if guest_image is not None and profile['provisioningMode'] not in guest_image['provisioningModes']:
                    raise ProviderError(422, 'validation_failed', 'The guest image does not support the requested provisioning mode.')
                if profile['provisioningMode'] == 'cloud_init' and guest_image is not None and not guest_image['cloudInit']:
                    raise ProviderError(422, 'validation_failed', 'The guest image does not support cloud-init provisioning.')
                if profile['provisioningMode'] == 'cloud_init':
                    seed_iso, seed_meta = self._write_cloud_init_seed(name, profile, guest_image)
                    facts['cloudInit'] = seed_meta
                else:
                    facts['cloudInit'] = {
                        'seedMode': profile['provisioningMode'], 'instanceId': profile['instanceId'],
                        'seedId': profile.get('seedId') or '', 'hostname': profile['hostname'],
                        'provisioningMode': profile['provisioningMode'],
                    }
            extra = {'guestImageId': (guest_image or {}).get('id'), 'instanceId': (profile or {}).get('instanceId'), 'seedId': (profile or {}).get('seedId')}
            if op_type in {'virtual_machine.create', 'virtual_machine.define'}:
                if guest_image is not None:
                    if guest_image['sourceType'] != 'path' or not guest_image['sourceLocator']:
                        raise ProviderError(422, 'guest_image_source_unavailable', 'The reference host agent requires a local guest image path prepared from the catalog source.')
                    disk_ref = self.backend.provision_from_image(name, guest_image['sourceLocator'], disk_gib, guest_image['format'], guest_image['checksum'], guest_image['sizeBytes'])
                else:
                    disk_ref = self.backend.ensure_disk(name, disk_gib)
                self.backend.define(name, vcpus, memory, disk_ref, nic_count, seed_iso=seed_iso, firmware=firmware, extra=extra)
                state = 'defined'
            elif op_type == 'virtual_machine.clone':
                source_id = str(input_data.get('sourceVmId') or '').strip()
                source_name = safe_domain_name(source_id) if source_id else ''
                target_disk = self.backend.copy_disk(source_name, name) if source_name else self.backend.ensure_disk(name, disk_gib)
                self.backend.define(name, vcpus, memory, target_disk, nic_count, seed_iso=seed_iso, firmware=firmware, extra=extra)
                state = 'defined'
            elif op_type == 'virtual_machine.update':
                if guest_image is not None and guest_image['sourceType'] == 'path' and guest_image['sourceLocator']:
                    disk_ref = self.backend.provision_from_image(name, guest_image['sourceLocator'], disk_gib, guest_image['format'], guest_image['checksum'], guest_image['sizeBytes'])
                else:
                    disk_ref = self.backend.ensure_disk(name, disk_gib)
                self.backend.define(name, vcpus, memory, disk_ref, nic_count, seed_iso=seed_iso, firmware=firmware, extra=extra)
                state = 'defined'
            elif op_type == 'virtual_machine.start':
                self.backend.set_state(name, 'running')
                state = 'running'
            elif op_type == 'virtual_machine.stop':
                self.backend.set_state(name, 'stopped')
                state = 'stopped'
            elif op_type == 'virtual_machine.restart':
                self.backend.set_state(name, 'restarted')
                state = 'running'
            elif op_type == 'virtual_machine.delete':
                self.backend.delete(name)
                self._cleanup_seed(name)
                state = 'deleted'
            else:
                raise ProviderError(422, 'provider_operation_unsupported', 'Unsupported host-agent operation type.')
        except ProviderError as exc:
            facts['errorCode'] = exc.code
            return 'failed', facts, exc.message
        except Exception as exc:
            facts['errorCode'] = 'host_operation_failed'
            return 'failed', facts, 'The host operation failed: ' + type(exc).__name__
        facts['state'] = state
        facts['observedAt'] = utc_now()
        return 'succeeded', facts, ''

    def handle_operation(self, payload: dict[str, Any]) -> dict[str, Any]:
        op_type = str(payload.get('type') or '').strip()
        op_id = str(payload.get('operationId') or payload.get('providerOperationId') or '').strip() or 'op_' + os.urandom(4).hex()
        cache_key = str(payload.get('idempotencyKey') or op_id)
        with self.lock:
            doc = self.op_state.read()
            cached = doc['operations'].get(cache_key)
            if isinstance(cached, dict):
                return dict(cached, idempotentReplay=True)
            if op_type in SUPPORTED_IMAGE_OPS:
                input_data = payload.get('input') if isinstance(payload.get('input'), dict) else {}
                request_data = dict(input_data)
                request_data.setdefault('imageId', str(payload.get('resourceId') or '').strip() or None)
                prepared = self.prepare_image(request_data)
                facts = {
                    'imageId': prepared.get('imageId'), 'format': prepared.get('format'),
                    'checksum': prepared.get('checksum'), 'sizeBytes': prepared.get('sizeBytes'),
                    'verified': True, 'localPath': prepared.get('path'), 'observedAt': utc_now(),
                }
                observation = {
                    'resourceType': 'guest_image', 'resourceId': str(payload.get('resourceId') or facts['imageId'] or ''),
                    'siteId': str(payload.get('siteId') or ''), 'desiredGeneration': int(payload.get('desiredGeneration') or 1),
                    'observedGeneration': int(payload.get('desiredGeneration') or 1), 'state': 'ready',
                    'providerStatus': 'succeeded', 'observed': facts, 'lastError': None, 'observedAt': utc_now(),
                }
                result = {
                    'id': op_id, 'provider': 'control-mvp-host-agent', 'type': op_type, 'status': 'succeeded',
                    'providerStatus': 'succeeded', 'desiredGeneration': observation['desiredGeneration'],
                    'observedGeneration': observation['observedGeneration'], 'state': 'ready', 'error': '',
                    'observed': observation, 'completedAt': utc_now(),
                }
                doc['operations'][cache_key] = result
                if len(doc['operations']) > 500:
                    for key in sorted(doc['operations'].keys())[:len(doc['operations']) - 500]:
                        doc['operations'].pop(key, None)
                self.op_state.save(doc)
                return result
            if op_type in SUPPORTED_HOST_OPS:
                status, facts, error = self.host_operation(payload, op_type)
                resource_type = 'host'
                resource_id = str(payload.get('resourceId') or '')
                site_id = str(payload.get('siteId') or '')
                state = facts.get('state') or {'host.discover': 'quarantined', 'host.enroll': 'enrolled', 'host.provision': 'ready', 'host.sync': 'available', 'host.retire': 'retired'}.get(op_type, 'ready')
                if op_type == 'host.reimage':
                    state = 'failed'
                observation = {
                    'resourceType': resource_type,
                    'resourceId': resource_id,
                    'siteId': site_id,
                    'desiredGeneration': int(payload.get('desiredGeneration') or 1),
                    'observedGeneration': int(payload.get('desiredGeneration') or 1) if status == 'succeeded' else max(0, int(payload.get('desiredGeneration') or 1) - 1),
                    'state': state if state in HOST_STATES else 'ready',
                    'providerStatus': status,
                    'observed': facts,
                    'lastError': error or None,
                    'observedAt': utc_now(),
                }
            elif op_type in SUPPORTED_VM_OPS:
                status, facts, error = self.vm_operation(payload, op_type)
                resource_type = 'virtual_machine'
                resource_id = str(payload.get('resourceId') or '')
                site_id = str(payload.get('siteId') or '')
                state = facts.get('state') or ('deleted' if op_type == 'virtual_machine.delete' else 'defined')
                observation = {
                    'resourceType': resource_type,
                    'resourceId': resource_id,
                    'siteId': site_id,
                    'desiredGeneration': int(payload.get('desiredGeneration') or 1),
                    'observedGeneration': int(payload.get('desiredGeneration') or 1) if status == 'succeeded' else max(0, int(payload.get('desiredGeneration') or 1) - 1),
                    'state': state if state in VM_STATES else 'defined',
                    'providerStatus': status,
                    'observed': facts,
                    'lastError': error or None,
                    'observedAt': utc_now(),
                }
            else:
                raise ProviderError(422, 'provider_operation_unsupported', f'Operation type is not supported by the stage 1.5 host agent: {op_type}')
            result = {
                'id': op_id,
                'provider': 'control-mvp-host-agent',
                'type': op_type,
                'status': status,
                'providerStatus': status,
                'desiredGeneration': observation['desiredGeneration'],
                'observedGeneration': observation['observedGeneration'],
                'state': observation['state'],
                'error': error,
                'observed': observation,
                'completedAt': utc_now(),
            }
            doc['operations'][cache_key] = result
            if len(doc['operations']) > 500:
                for key in sorted(doc['operations'].keys())[:len(doc['operations']) - 500]:
                    doc['operations'].pop(key, None)
            self.op_state.save(doc)
            return result


class HostAgentApi:
    def __init__(self, service: HostAgentService):
        self.service = service

    def handle(self, method: str, raw_path: str, handler) -> None:
        parsed = urlparse(raw_path)
        path = parsed.path.rstrip('/') or '/'
        assert_contract_header(handler)
        if method == 'GET' and path == '/healthz':
            info = self.service.backend.host_info()
            json_response(handler, 200, {
                'status': 'ok',
                'service': 'skywriter-host-agent',
                'providerApiVersion': PROVIDER_API_VERSION,
                'supportedFeatures': ['guest_images'],
                'backend': self.service.backend.name,
                'hostname': info.get('hostname'),
                'libvirtVersion': info.get('libvirtVersion'),
            })
            return
        if method == 'GET' and path == '/v1/host':
            info = self.service.backend.host_info()
            json_response(handler, 200, host_facts(self.service.backend.name, info['hostname'], info['cpuCores'], info['memoryGiB'], info['libvirtVersion']))
            return
        if method == 'POST' and path == '/v1/operations':
            payload = read_json_body(handler)
            result = self.service.handle_operation(payload)
            json_response(handler, 200, result)
            return
        if method == 'POST' and path in {'/v1/images/prepare', '/v1/guest-images/prepare'}:
            payload = read_json_body(handler)
            result = self.service.prepare_image(payload)
            json_response(handler, 200, {'data': result})
            return
        raise ProviderError(404, 'not_found', 'Host-agent endpoint not found.')


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(description='Run the Skywriter stage 1.5 reference host agent.')
    parser.add_argument('--listen', default=os.environ.get('SKYWRITER_HOST_AGENT_LISTEN', '127.0.0.1:9100'))
    parser.add_argument('--backend', choices=['fake', 'libvirt'], default=os.environ.get('SKYWRITER_BACKEND', 'fake'))
    parser.add_argument('--state-dir', default=os.environ.get('SKYWRITER_HOST_STATE_DIR', './var/skywriter-host'))
    parser.add_argument('--vm-dir', default=os.environ.get('SKYWRITER_VM_DIR', os.path.join(os.environ.get('SKYWRITER_HOST_STATE_DIR', './var/skywriter-host'), 'vms')))
    parser.add_argument('--token-file', default=os.environ.get('SKYWRITER_HOST_AGENT_TOKEN_FILE', ''))
    parser.add_argument('--tls-cert', default=os.environ.get('SKYWRITER_HOST_AGENT_TLS_CERT', ''))
    parser.add_argument('--tls-key', default=os.environ.get('SKYWRITER_HOST_AGENT_TLS_KEY', ''))
    parser.add_argument('--memory-mib', type=int, default=int(os.environ.get('SKYWRITER_LAB_MEMORY_MIB', '0')) or None, help='Optional lab override for domain memory in MiB (e.g. 64 for tiny busybox VMs).')
    parser.add_argument('--kernel', default=os.environ.get('SKYWRITER_BOOT_KERNEL', ''), help='Optional lab direct-boot kernel image path.')
    parser.add_argument('--initrd', default=os.environ.get('SKYWRITER_BOOT_INITRD', ''), help='Optional lab direct-boot initrd path.')
    parser.add_argument('--cmdline', default=os.environ.get('SKYWRITER_BOOT_CMDLINE', ''), help='Optional lab direct-boot kernel command line.')
    parser.add_argument('--image-dir', default=os.environ.get('SKYWRITER_IMAGE_DIR', ''), help='Optional allowlisted directory containing prepared guest base images.')
    parser.add_argument('--print-host-info', action='store_true')
    return parser


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)
    os.makedirs(args.state_dir, exist_ok=True)
    if args.backend == 'libvirt':
        backend: Any = LibvirtBackend(
            args.vm_dir,
            memory_mib=args.memory_mib,
            kernel_path=args.kernel,
            initrd_path=args.initrd,
            cmdline=args.cmdline,
            image_dir=args.image_dir,
        )
    else:
        backend = FakeBackend(os.path.join(args.state_dir, 'fake-host.json'))
    service = HostAgentService(backend, args.state_dir, image_dir=args.image_dir)
    if args.print_host_info:
        info = backend.host_info()
        print(json.dumps(host_facts(args.backend, info['hostname'], info['cpuCores'], info['memoryGiB'], info['libvirtVersion']), indent=2))
        return 0
    host, port = parse_listen(args.listen)
    token = read_token_file(args.token_file)
    api = HostAgentApi(service)
    server = make_server(host, port, make_handler(api, token), args.tls_cert, args.tls_key)
    serve_server(server)
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
