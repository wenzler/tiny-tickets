import importlib.machinery
import json
import importlib.util
import io
import os
import shutil
import subprocess
import tempfile
import unittest
from contextlib import redirect_stdout
from pathlib import Path
from types import SimpleNamespace
from unittest import mock

ROOT = Path(__file__).resolve().parents[3]


def load_demo_script():
    path = ROOT / 'bin' / 'skywriter-kvm-demo'
    loader = importlib.machinery.SourceFileLoader('skywriter_kvm_demo', str(path))
    spec = importlib.util.spec_from_loader(loader.name, loader)
    module = importlib.util.module_from_spec(spec)
    loader.exec_module(module)
    return module


DEMO = load_demo_script()


class FakeApi:
    def __init__(self, permissions=None, health=None):
        self.permissions = permissions if permissions is not None else ['*']
        self.health = health if health is not None else {'status': 'ok', 'provider': 'control-mvp', 'version': '1', 'hostAgent': {'backend': 'libvirt'}}
        self.calls = []

    def get(self, path):
        self.calls.append(('GET', path, None))
        if path == '/api/auth/context':
            return {'user': {'email': 'admin@example.test'}, 'tenant': {'slug': 'demo'}, 'permissions': self.permissions}
        if path == '/api/skywriter/provider/health':
            return {'mode': 'http', 'health': self.health}
        if path == '/api/skywriter/provider/capabilities':
            return {'capabilities': {'provider': 'control-mvp', 'apiVersion': 'v1'}}
        raise AssertionError('Unexpected GET ' + path)

    def patch(self, path, payload):
        self.calls.append(('PATCH', path, payload))
        if path == '/api/skywriter/settings':
            return {'settings': payload}
        return {'enabled': True}

    def post(self, path, payload=None):
        self.calls.append(('POST', path, payload))
        raise AssertionError('Unexpected POST ' + path)


class KvmDemoScriptTests(unittest.TestCase):
    def test_url_helpers_and_private_host_detection(self):
        self.assertEqual(DEMO.url_host('https://kvm.example:8443/path'), 'kvm.example')
        self.assertEqual(DEMO.url_host('https://[2001:db8::1]:8443'), '2001:db8::1')
        with self.assertRaises(DEMO.DemoError):
            DEMO.url_host('not-a-url')
        self.assertTrue(DEMO.is_private_host('localhost'))
        self.assertTrue(DEMO.is_private_host('192.168.10.20'))
        self.assertTrue(DEMO.is_private_host('127.0.0.1'))
        self.assertFalse(DEMO.is_private_host('8.8.8.8'))

    def test_control_public_url_validation(self):
        DEMO.validate_control_public_url('https://kvm01.example:8443')
        DEMO.validate_control_public_url('https://kvm01.example:8443/')
        for bad in (
            'http://kvm01.example:8443',
            'https://user:pass@kvm01.example:8443',
            'https://kvm01.example:8443/api',
            'https://kvm01.example:8443/?x=1',
            'https://kvm01.example:8443/#frag',
        ):
            with self.assertRaises(DEMO.DemoError, msg=bad):
                DEMO.validate_control_public_url(bad)

    def test_resolve_token_from_env_and_file(self):
        args = SimpleNamespace(api_token_file='', yes=False)
        with mock.patch.dict(os.environ, {'TINY_TICKETS_API_TOKEN': 'tt_env_token'}):
            self.assertEqual(DEMO.resolve_token(args), 'tt_env_token')
        with tempfile.TemporaryDirectory() as tmp:
            token_file = Path(tmp) / 'token'
            token_file.write_text('tt_file_token\n', encoding='utf-8')
            args = SimpleNamespace(api_token_file=str(token_file), yes=False)
            with mock.patch.dict(os.environ, {'TINY_TICKETS_API_TOKEN': ''}):
                self.assertEqual(DEMO.resolve_token(args), 'tt_file_token')
            args = SimpleNamespace(api_token_file=str(Path(tmp) / 'missing'), yes=False)
            with mock.patch.dict(os.environ, {'TINY_TICKETS_API_TOKEN': ''}):
                with self.assertRaises(DEMO.DemoError):
                    DEMO.resolve_token(args)

    def test_parser_defaults_and_remote_options(self):
        parser = DEMO.build_parser()
        defaults = parser.parse_args([])
        self.assertEqual(defaults.mode, 'local')
        self.assertEqual(defaults.web_port, 8080)
        self.assertEqual(defaults.control_port, 8443)
        self.assertEqual(defaults.agent_port, 9100)
        self.assertFalse(defaults.check_only)
        self.assertFalse(defaults.allow_private_hosts)
        remote = parser.parse_args([
            '--mode', 'remote', '--remote-url', 'https://tickets.example', '--api-token-file', '/tmp/token',
            '--control-public-url', 'https://kvm.example:8443', '--core-ca-cert-path', '/etc/tt/ca.crt',
        ])
        self.assertEqual(remote.mode, 'remote')
        self.assertEqual(remote.tenant, '')

    def test_parser_accepts_optional_guest_image_query_options(self):
        parser = DEMO.build_parser()
        args = parser.parse_args([
            '--image', '/tmp/debian-cloud.qcow2', '--guest-ssh-pubkey-file', '/tmp/id.pub',
            '--guest-default-user', 'debian', '--guest-memory-mib', '1536', '--guest-firmware', 'bios',
        ])
        self.assertEqual(args.guest_image, '/tmp/debian-cloud.qcow2')
        self.assertEqual(args.guest_ssh_pubkey_file, '/tmp/id.pub')
        self.assertEqual(args.guest_default_user, 'debian')
        self.assertEqual(args.guest_memory_mib, 1536)
        self.assertEqual(args.guest_firmware, 'bios')
        defaults = parser.parse_args([])
        self.assertEqual(defaults.guest_image, '')
        self.assertEqual(defaults.guest_firmware, 'uefi')

    def test_ensure_guest_image_catalog_imports_metadata_only(self):
        class CatalogApi:
            def __init__(self):
                self.posted = []

            def get(self, path):
                if path == '/api/skywriter/guest-images':
                    return {'items': []}
                raise AssertionError('Unexpected GET ' + path)

            def post(self, path, payload=None):
                self.posted.append((path, payload))
                return {'id': 'swgimg_demo_1', **payload}

        with tempfile.TemporaryDirectory() as tmp:
            image = Path(tmp) / 'debian-12.qcow2'
            image.write_bytes(b'QFI\xfb' + b'cloud-image-fixture')
            api = CatalogApi()
            args = SimpleNamespace(guest_image=str(image), guest_image_name='', guest_distro='debian', guest_version='12', guest_default_user='debian')
            created = DEMO.ensure_guest_image_catalog(api, args, image)
            self.assertEqual(created['id'], 'swgimg_demo_1')
            path, payload = api.posted[0]
            self.assertEqual(path, '/api/skywriter/guest-images')
            self.assertEqual(payload['format'], 'qcow2')
            self.assertEqual(payload['sourceType'], 'path')
            self.assertEqual(payload['sourceLocator'], str(image.resolve()))
            self.assertTrue(payload['checksum'].startswith('sha256:'))
            self.assertEqual(payload['sizeBytes'], image.stat().st_size)
            self.assertNotIn('password', json.dumps(payload).lower())

    def test_api_token_guidance_mentions_full_token_and_permissions(self):
        out = io.StringIO()
        with redirect_stdout(out):
            DEMO.print_api_token_guidance()
        text = out.getvalue()
        self.assertIn('API tokens', text)
        self.assertIn('"full"', text)
        self.assertIn('app:skywriter:host.manage', text)
        self.assertIn('--api-token-file', text)

    def test_setup_skywriter_saves_private_opt_in_and_ca_path(self):
        api = FakeApi()
        args = SimpleNamespace(yes=True, allow_private_hosts=False)
        result = DEMO.setup_skywriter_via_api(api, args, 'https://127.0.0.1:18443', '/tmp/ca.crt')
        self.assertEqual(result['settings']['baseUrl'], 'https://127.0.0.1:18443')
        patches = [call for call in api.calls if call[0] == 'PATCH']
        self.assertEqual(patches[0][1], '/api/workspace/plugins/skywriter')
        self.assertEqual(patches[0][2], {'enabled': True})
        settings_call = patches[1]
        self.assertEqual(settings_call[1], '/api/skywriter/settings')
        settings = settings_call[2]
        self.assertTrue(settings['allowPrivateHosts'])
        self.assertEqual(settings['allowedHosts'], ['127.0.0.1'])
        self.assertEqual(settings['caCertPath'], '/tmp/ca.crt')
        self.assertTrue(settings['verifyTls'])

    def test_setup_skywriter_rejects_missing_permissions_and_bad_health(self):
        api = FakeApi(permissions=['app:skywriter:view'])
        with self.assertRaises(DEMO.DemoError):
            DEMO.setup_skywriter_via_api(api, SimpleNamespace(yes=True, allow_private_hosts=False), 'https://127.0.0.1:18443', '')
        api = FakeApi(health={'status': 'error', 'message': 'unreachable'})
        with self.assertRaises(DEMO.DemoError):
            DEMO.setup_skywriter_via_api(api, SimpleNamespace(yes=True, allow_private_hosts=False), 'https://127.0.0.1:18443', '')

    @unittest.skipUnless(shutil.which('openssl'), 'openssl is required to test certificate generation')
    def test_ensure_certs_generates_reuses_and_respects_running_service(self):
        with tempfile.TemporaryDirectory() as tmp:
            workdir = Path(tmp) / 'demo'
            args = SimpleNamespace(control_cert='', control_key='', control_ca_cert='', regenerate_certs=False)
            certs = DEMO.ensure_certs(workdir, ['kvm.example'], args)
            self.assertTrue(certs['self_signed'])
            self.assertTrue(certs['cert'].is_file())
            self.assertTrue(certs['key'].is_file())
            self.assertTrue(certs['ca'].is_file())
            self.assertEqual(certs['ca'], certs['verify_ca'])
            self.assertEqual(certs['cert'].stat().st_mode & 0o777, 0o644)
            self.assertEqual(certs['key'].stat().st_mode & 0o777, 0o600)
            san = subprocess.run(
                ['openssl', 'x509', '-in', str(certs['cert']), '-noout', '-ext', 'subjectAltName'],
                text=True, capture_output=True, check=True,
            ).stdout
            self.assertIn('DNS:kvm.example', san)
            self.assertIn('IP Address:127.0.0.1', san)
            self.assertIn('DNS:localhost', san)

            reused = DEMO.ensure_certs(workdir, ['kvm.example'], SimpleNamespace(control_cert='', control_key='', control_ca_cert='', regenerate_certs=False, yes=True))
            self.assertEqual(reused['cert'], certs['cert'])
            self.assertEqual(reused['key'].read_bytes(), certs['key'].read_bytes())

            (workdir / 'control.pid').write_text(str(os.getpid()) + '\n', encoding='utf-8')
            with self.assertRaises(DEMO.DemoError):
                DEMO.ensure_certs(workdir, ['kvm.example'], SimpleNamespace(control_cert='', control_key='', control_ca_cert='', regenerate_certs=True, yes=True))

    @unittest.skipUnless(shutil.which('openssl'), 'openssl is required to test custom certificate reuse')
    def test_ensure_certs_uses_supplied_certificate_and_ca(self):
        with tempfile.TemporaryDirectory() as tmp:
            workdir = Path(tmp) / 'demo'
            generated = DEMO.ensure_certs(workdir, ['kvm.example'], SimpleNamespace(control_cert='', control_key='', control_ca_cert='', regenerate_certs=False))
            args = SimpleNamespace(
                control_cert=str(generated['cert']), control_key=str(generated['key']),
                control_ca_cert=str(generated['ca']), regenerate_certs=False, yes=True,
            )
            custom = DEMO.ensure_certs(workdir, [], args)
            self.assertFalse(custom['self_signed'])
            self.assertEqual(custom['cert'], generated['cert'])
            self.assertEqual(custom['key'], generated['key'])
            self.assertEqual(custom['verify_ca'], generated['ca'])


if __name__ == '__main__':
    unittest.main()
