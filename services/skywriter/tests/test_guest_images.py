import hashlib
import json
import os
import subprocess
import sys
import tempfile
import threading
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
CORE_ROOT = Path(__file__).resolve().parents[3]
sys.path.insert(0, str(ROOT))

import host_agent  # noqa: E402
from common import ProviderError, http_json_request, make_handler, make_server  # noqa: E402


PUBLIC_KEY = 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAITestGuestKeyMaterialOnlyForUnitTests skywriter@example.test'


class GuestImageProvisioningTests(unittest.TestCase):
    def _image_payload(self, path: Path, checksum: str | None = None) -> dict:
        data = path.read_bytes()
        return {
            'id': 'swgimg_test1', 'name': 'Ubuntu 24.04 cloud image', 'distro': 'ubuntu', 'version': '24.04',
            'architecture': 'x86_64', 'format': 'qcow2', 'sourceType': 'path', 'sourceLocator': str(path),
            'checksum': checksum or 'sha256:' + hashlib.sha256(data).hexdigest(), 'sizeBytes': len(data),
            'firmwares': ['bios', 'uefi'], 'cloudInit': True, 'guestTools': True, 'defaultUser': 'ubuntu',
            'provisioningModes': ['cloud_init'],
        }

    def _profile_payload(self, instance_id: str = 'iid-guest-0001') -> dict:
        return {
            'instanceId': instance_id, 'seedId': 'swseed_test1', 'hostname': 'web-01.example.test',
            'defaultUser': 'ubuntu', 'sshAuthorizedKeys': [PUBLIC_KEY],
            'consolePasswordHash': '$6$rounds=5000$abcdefgh$' + 'a' * 64,
            'networkConfig': {'version': 2, 'ethernets': {'eth0': {'dhcp4': True}}},
            'enableSerialConsole': True, 'provisioningMode': 'cloud_init',
        }

    def test_cloud_init_files_iso_and_validation(self):
        profile = host_agent.normalize_cloud_init_profile(self._profile_payload())
        self.assertIsNotNone(profile)
        files = host_agent.build_cloud_init_files(profile)
        self.assertEqual(set(files), {'meta-data', 'user-data', 'network-config'})
        self.assertIn('instance-id: iid-guest-0001', files['meta-data'])
        self.assertIn('#cloud-config', files['user-data'])
        self.assertIn('ssh-ed25519 ', files['user-data'])
        self.assertIn('passwd: "$6$rounds=5000$abcdefgh$', files['user-data'])
        self.assertNotIn('plaintext-password', files['user-data'])
        self.assertIn('version', files['network-config'])
        iso = host_agent.build_nocloud_iso(files)
        self.assertEqual(len(iso) % 2048, 0)
        self.assertEqual(iso[32769:32774], b'CD001')
        self.assertIn(b'CIDATA', iso[:34816])
        self.assertIn(b'user-data', iso)
        self.assertIn(b'instance-id: iid-guest-0001', iso)
        self.assertIn(b'#cloud-config', iso)
        for bad in [
            {'instanceId': 'iid-guest-0001', 'hostname': 'web-01', 'consolePassword': 'plaintext-password'},
            {'instanceId': 'iid-guest-0001', 'hostname': 'bad host'},
            {'instanceId': 'iid-guest-0001', 'hostname': 'web-01', 'sshAuthorizedKeys': ['-----BEGIN OPENSSH PRIVATE KEY-----']},
            {'instanceId': 'iid-guest-0001', 'hostname': 'web-01', 'token': 'tenant-secret'},
        ]:
            with self.assertRaises(ProviderError):
                host_agent.normalize_cloud_init_profile(bad)

    def test_fake_backend_guest_image_seed_lifecycle_and_cleanup(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            base = root / 'ubuntu-24.04.qcow2'
            base.write_bytes(b'fake-cloud-image-binary-content')
            backend = host_agent.FakeBackend(str(root / 'fake.json'))
            service = host_agent.HostAgentService(backend, tmp)
            result = service.handle_operation({
                'operationId': 'op-guest-1', 'type': 'virtual_machine.create', 'resourceId': 'swvm_guest_1',
                'siteId': 'sws_1', 'desiredGeneration': 2, 'idempotencyKey': 'guest-create-1',
                'input': {
                    'vmName': 'web-01', 'cpuCores': 2, 'memoryGiB': 4, 'diskGiB': 20, 'nicCount': 1,
                    'firmware': 'uefi', 'guestImage': self._image_payload(base), 'cloudInit': self._profile_payload(),
                },
            })
            self.assertEqual(result['status'], 'succeeded', result)
            facts = result['observed']['observed']
            self.assertEqual(facts['firmware'], 'uefi')
            self.assertEqual(facts['guestImageId'], 'swgimg_test1')
            cloud = facts['cloudInit']
            self.assertEqual(cloud['instanceId'], 'iid-guest-0001')
            self.assertEqual(cloud['hostname'], 'web-01.example.test')
            self.assertEqual(cloud['sshAuthorizedKeyCount'], 1)
            self.assertTrue(cloud['consolePasswordConfigured'])
            seed_iso = Path(cloud['seedIso'])
            seed_dir = seed_iso.parent
            self.assertEqual(seed_dir.stat().st_mode & 0o777, 0o700)
            self.assertEqual(seed_iso.stat().st_mode & 0o777, 0o600)
            for name in ('meta-data', 'user-data', 'network-config'):
                self.assertEqual((seed_dir / name).stat().st_mode & 0o777, 0o600)
                self.assertNotIn('PRIVATE KEY', (seed_dir / name).read_text(encoding='utf-8'))
            state = json.loads((root / 'fake.json').read_text(encoding='utf-8'))
            self.assertEqual(state['vms']['sw-swvm_guest_1']['firmware'], 'uefi')
            self.assertEqual(state['vms']['sw-swvm_guest_1']['instanceId'], 'iid-guest-0001')
            self.assertEqual(state['vms']['sw-swvm_guest_1']['seedIso'], str(seed_iso))
            # No plaintext password/private key in API/result payload.
            serialized = json.dumps(result)
            self.assertNotIn('plaintext-password', serialized)
            self.assertNotIn('PRIVATE KEY', serialized)
            # Start works and delete removes seed directory/ISO.
            started = service.handle_operation({'operationId': 'op-guest-2', 'type': 'virtual_machine.start', 'resourceId': 'swvm_guest_1', 'idempotencyKey': 'guest-start-1'})
            self.assertEqual(started['status'], 'succeeded')
            deleted = service.handle_operation({'operationId': 'op-guest-3', 'type': 'virtual_machine.delete', 'resourceId': 'swvm_guest_1', 'idempotencyKey': 'guest-delete-1'})
            self.assertEqual(deleted['status'], 'succeeded')
            self.assertFalse(seed_dir.exists())

    def test_guest_image_checksum_size_path_and_prepare_errors(self):
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            base = root / 'base.qcow2'
            base.write_bytes(b'cloud-base-image')
            backend = host_agent.FakeBackend(str(root / 'fake.json'))
            service = host_agent.HostAgentService(backend, tmp)
            bad = self._image_payload(base, 'sha256:' + '0' * 64)
            failed = service.handle_operation({
                'operationId': 'op-guest-bad', 'type': 'virtual_machine.create', 'resourceId': 'swvm_bad',
                'idempotencyKey': 'guest-bad-1', 'input': {'guestImage': bad, 'cloudInit': self._profile_payload()},
            })
            self.assertEqual(failed['status'], 'failed')
            self.assertEqual(failed['observed']['observed']['errorCode'], 'guest_image_checksum_mismatch')
            # Prepare copy into state_dir/images verifies and enforces allowlisted roots.
            prepared = service.prepare_image({'sourcePath': str(base), 'checksum': self._image_payload(base)['checksum'], 'sizeBytes': base.stat().st_size, 'imageId': 'swgimg_prepared'})
            self.assertTrue(prepared['verified'])
            self.assertTrue(Path(prepared['path']).is_file())
            self.assertEqual(Path(prepared['path']).stat().st_mode & 0o777, 0o600)
            outside = root.parent / ('outside-' + root.name + '.qcow2')
            outside.write_bytes(b'outside')
            try:
                with self.assertRaises(ProviderError) as ctx:
                    service.prepare_image({'sourcePath': str(outside), 'checksum': 'sha256:' + hashlib.sha256(b'outside').hexdigest()})
                self.assertEqual(ctx.exception.code, 'path_not_allowed')
            finally:
                outside.unlink(missing_ok=True)
            # HTTP prepare endpoint works and refuses secret fields.
            server = make_server('127.0.0.1', 0, make_handler(host_agent.HostAgentApi(service), ''))
            thread = threading.Thread(target=server.serve_forever, kwargs={'poll_interval': 0.05}, daemon=True)
            thread.start()
            try:
                url = f'http://127.0.0.1:{server.server_address[1]}'
                response = http_json_request('POST', url + '/v1/images/prepare', {'sourcePath': str(base), 'checksum': self._image_payload(base)['checksum'], 'imageId': 'swgimg_http'})
                self.assertTrue(response['data']['verified'])
                with self.assertRaises(ProviderError):
                    http_json_request('POST', url + '/v1/images/prepare', {'sourcePath': str(base), 'secretValue': 'never-store'})
            finally:
                server.shutdown()
                server.server_close()

    def test_domain_xml_guest_image_cdrom_uefi_and_cli_helper(self):
        xml = host_agent.domain_xml(
            'sw-guest', 2, 4, '/tmp/root.qcow2', 1, memory_mib=512, seed_iso='/tmp/seed/seed.iso', firmware='uefi'
        )
        self.assertIn("<os firmware='efi'>", xml)
        self.assertIn("<disk type='file' device='cdrom'>", xml)
        self.assertIn("<source file='/tmp/seed/seed.iso'/>", xml)
        self.assertIn('<readonly/>', xml)
        self.assertIn("<serial type='pty'>", xml)
        self.assertIn("<console type='pty'>", xml)
        with self.assertRaises(ProviderError):
            host_agent.domain_xml('sw-guest', 2, 4, '/tmp/root.qcow2', 1, firmware='coreboot')
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            image = root / 'cloud.qcow2'
            image.write_bytes(b'QFI\xfb' + b'cloud-image-content')
            helper = CORE_ROOT / 'bin' / 'skywriter-image'
            inspect = subprocess.run([sys.executable, str(helper), 'inspect', '--file', str(image)], text=True, capture_output=True, check=False)
            self.assertEqual(inspect.returncode, 0, inspect.stderr)
            self.assertEqual(json.loads(inspect.stdout)['format'], 'qcow2')
            metadata = subprocess.run([
                sys.executable, str(helper), 'metadata', '--file', str(image), '--name', 'Ubuntu cloud',
                '--distro', 'ubuntu', '--version', '24.04', '--out', str(root / 'metadata.json'),
            ], text=True, capture_output=True, check=False)
            self.assertEqual(metadata.returncode, 0, metadata.stderr)
            meta = json.loads((root / 'metadata.json').read_text(encoding='utf-8'))
            self.assertTrue(meta['checksum'].startswith('sha256:'))
            self.assertEqual(meta['sizeBytes'], image.stat().st_size)
            self.assertNotIn('secret', json.dumps(meta).lower())
            seed_dry = subprocess.run([
                sys.executable, str(helper), 'seed', '--instance-id', 'iid-cli-1', '--hostname', 'vm-cli',
                '--user', 'ubuntu', '--password-hash', '$6$rounds=5000$abcdefgh$' + 'b' * 64, '--dry-run',
            ], text=True, capture_output=True, check=False)
            self.assertEqual(seed_dry.returncode, 0, seed_dry.stderr)
            dry = json.loads(seed_dry.stdout)
            self.assertTrue(dry['dryRun'])
            self.assertTrue(dry['consolePasswordConfigured'])
            iso_out = root / 'seed.iso'
            seed_real = subprocess.run([
                sys.executable, str(helper), 'seed', '--instance-id', 'iid-cli-2', '--hostname', 'vm-cli2',
                '--user', 'ubuntu', '--iso', str(iso_out),
            ], text=True, capture_output=True, check=False)
            self.assertEqual(seed_real.returncode, 0, seed_real.stderr)
            self.assertTrue(iso_out.is_file())
            self.assertEqual(iso_out.stat().st_mode & 0o777, 0o600)
            self.assertEqual(iso_out.read_bytes()[32769:32774], b'CD001')


if __name__ == '__main__':
    unittest.main()
