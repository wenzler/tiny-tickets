#!/usr/bin/env python3
"""Reference Skywriter stage 1.5 single-KVM host agent.

Supports a real libvirt/QEMU backend using `virsh` and `qemu-img` command
arrays, plus a deterministic fake backend for tests/demo. No third-party Python
packages are required.
"""
from __future__ import annotations

import argparse
import json
import os
import platform
import re
import shutil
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
    if kernel_path:
        direct_boot = (
            f"    <kernel>{xml_escape(kernel_path)}</kernel>\n"
            + (f"    <initrd>{xml_escape(initrd_path)}</initrd>\n" if initrd_path else '')
            + (f"    <cmdline>{xml_escape(cmdline)}</cmdline>\n" if cmdline else '')
        )
        os_block = "  <os>\n    <type arch='x86_64'>hvm</type>\n" + direct_boot + "  </os>\n"
    else:
        os_block = "  <os>\n    <type arch='x86_64'>hvm</type>\n    <boot dev='hd'/>\n  </os>\n"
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

    def define(self, name: str, vcpus: int, memory_gib: int, disk_ref: str, nic_count: int) -> None:
        _ = (vcpus, memory_gib, disk_ref, nic_count)
        with self.lock:
            doc = self.state.read()
            existing = doc['vms'].get(name)
            doc['vms'][name] = {
                'name': name,
                'state': existing.get('state') if existing and existing.get('state') in {'running', 'stopped'} else 'defined',
                'vcpus': vcpus,
                'memoryGiB': memory_gib,
                'nicCount': nic_count,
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
    ):
        self.vm_dir = Path(vm_dir)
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

    def define(self, name: str, vcpus: int, memory_gib: int, disk_ref: str, nic_count: int) -> None:
        xml = domain_xml(
            name, vcpus, memory_gib, disk_ref, nic_count,
            memory_mib=self.memory_mib,
            kernel_path=self.kernel_path,
            initrd_path=self.initrd_path,
            cmdline=self.cmdline,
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
    def __init__(self, backend: Any, state_dir: str):
        self.backend = backend
        self.state_dir = state_dir
        self.op_state = JsonState(os.path.join(state_dir, 'host-operations.json'), lambda: {'version': 1, 'operations': {}})
        self.lock = threading.RLock()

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
        try:
            if op_type in {'virtual_machine.create', 'virtual_machine.define'}:
                disk_ref = self.backend.ensure_disk(name, disk_gib)
                self.backend.define(name, vcpus, memory, disk_ref, nic_count)
                state = 'defined'
            elif op_type == 'virtual_machine.clone':
                source_id = str(input_data.get('sourceVmId') or '').strip()
                source_name = safe_domain_name(source_id) if source_id else ''
                target_disk = self.backend.copy_disk(source_name, name) if source_name else self.backend.ensure_disk(name, disk_gib)
                self.backend.define(name, vcpus, memory, target_disk, nic_count)
                state = 'defined'
            elif op_type == 'virtual_machine.update':
                disk_ref = self.backend.ensure_disk(name, disk_gib)
                self.backend.define(name, vcpus, memory, disk_ref, nic_count)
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
                'supportedFeatures': [],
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
        )
    else:
        backend = FakeBackend(os.path.join(args.state_dir, 'fake-host.json'))
    service = HostAgentService(backend, args.state_dir)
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
