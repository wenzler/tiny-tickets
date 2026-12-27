import json
import os
import sys
import tempfile
import threading
import unittest
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT))

import control  # noqa: E402
import host_agent  # noqa: E402
from common import ProviderError, http_json_request, make_handler, make_server  # noqa: E402


def start_server(service, token=''):
    server = make_server('127.0.0.1', 0, make_handler(service, token))
    thread = threading.Thread(target=server.serve_forever, kwargs={'poll_interval': 0.05}, daemon=True)
    thread.start()
    return server, thread


class FakeRunner:
    def __init__(self):
        self.calls = []
        self.fail_on = None
        self.domains = {}

    def run(self, args, *, input_text=None, timeout=60):
        self.calls.append(list(args))
        if self.fail_on and self.fail_on in args:
            return host_agent.subprocess.CompletedProcess(args, 1, '', 'simulated failure')

        class Result:
            def __init__(self, code, out='', err=''):
                self.returncode = code
                self.stdout = out
                self.stderr = err
        if args[0] == 'virsh' and len(args) > 1 and args[1] == 'version':
            return Result(0, 'Compiled against library: libvirt 9.0.0\nUsing library: libvirt 9.0.0\n')
        if args[0] == 'virsh' and len(args) > 1 and args[1] == 'define':
            xml = Path(args[2]).read_text(encoding='utf-8')
            name = xml.split('<name>', 1)[1].split('</name>', 1)[0]
            self.domains[name] = 'shut off'
            return Result(0, f'Domain {name} defined')
        if args[0] == 'virsh' and len(args) > 1 and args[1] == 'start':
            self.domains[args[2]] = 'running'
            return Result(0, 'started')
        if args[0] == 'virsh' and len(args) > 1 and args[1] in {'destroy', 'shutdown'}:
            if len(args) > 2 and args[2] in self.domains:
                self.domains[args[2]] = 'shut off'
            return Result(0, 'ok')
        if args[0] == 'virsh' and len(args) > 1 and args[1] == 'reboot':
            return Result(0, 'ok')
        if args[0] == 'virsh' and len(args) > 1 and args[1] == 'domstate':
            if args[2] not in self.domains:
                return Result(1, '', 'domain not found')
            return Result(0, self.domains[args[2]])
        if args[0] == 'virsh' and len(args) > 1 and args[1] == 'undefine':
            self.domains.pop(args[2], None)
            return Result(0, 'undefine ok')
        if args[0] == 'qemu-img':
            if len(args) > 1 and args[1] == 'create' and len(args) > 4:
                Path(args[4]).write_bytes(b'qcow2-fake')
            elif len(args) > 1 and args[1] == 'convert':
                Path(args[-1]).write_bytes(b'qcow2-fake')
            return Result(0, '')
        return Result(0, '')

    def ok(self, args, *, input_text=None, timeout=60):
        result = self.run(args, input_text=input_text, timeout=timeout)
        if result.returncode != 0:
            raise ProviderError(502, 'host_command_failed', 'command failed')
        return result.stdout.strip()


class HostAgentTests(unittest.TestCase):
    def test_fake_backend_vm_lifecycle_and_unsupported(self):
        with tempfile.TemporaryDirectory() as tmp:
            backend = host_agent.FakeBackend(os.path.join(tmp, 'fake.json'))
            service = host_agent.HostAgentService(backend, tmp)
            created = service.handle_operation({'operationId': 'op1', 'type': 'virtual_machine.create', 'resourceId': 'swvm_1', 'siteId': 'sws_1', 'desiredGeneration': 2, 'idempotencyKey': 'k1', 'input': {'vmName': 'web-01', 'cpuCores': 2, 'memoryGiB': 4, 'diskGiB': 20, 'nicCount': 1}})
            self.assertEqual(created['status'], 'succeeded')
            self.assertEqual(created['observed']['state'], 'defined')
            replay = service.handle_operation({'operationId': 'op1', 'type': 'virtual_machine.create', 'resourceId': 'swvm_1', 'idempotencyKey': 'k1', 'input': {'vmName': 'web-01'}})
            self.assertTrue(replay.get('idempotentReplay'))
            started = service.handle_operation({'operationId': 'op2', 'type': 'virtual_machine.start', 'resourceId': 'swvm_1', 'desiredGeneration': 3, 'idempotencyKey': 'k2'})
            self.assertEqual(started['status'], 'succeeded')
            self.assertEqual(started['observed']['state'], 'running')
            stopped = service.handle_operation({'operationId': 'op3', 'type': 'virtual_machine.stop', 'resourceId': 'swvm_1', 'desiredGeneration': 4, 'idempotencyKey': 'k3'})
            self.assertEqual(stopped['observed']['state'], 'stopped')
            restarted = service.handle_operation({'operationId': 'op4', 'type': 'virtual_machine.restart', 'resourceId': 'swvm_1', 'desiredGeneration': 5, 'idempotencyKey': 'k4'})
            self.assertEqual(restarted['observed']['state'], 'running')
            deleted = service.handle_operation({'operationId': 'op5', 'type': 'virtual_machine.delete', 'resourceId': 'swvm_1', 'desiredGeneration': 6, 'idempotencyKey': 'k5'})
            self.assertEqual(deleted['observed']['state'], 'deleted')
            host = service.handle_operation({'operationId': 'op6', 'type': 'host.enroll', 'resourceId': 'swh_1', 'siteId': 'sws_1', 'desiredGeneration': 1, 'idempotencyKey': 'k6', 'input': {'desiredState': 'enrolled'}})
            self.assertEqual(host['observed']['state'], 'enrolled')
            self.assertTrue(host['observed']['observed']['kvmDevicePresent'] in (True, False))
            reimage = service.handle_operation({'operationId': 'op7', 'type': 'host.reimage', 'resourceId': 'swh_1', 'idempotencyKey': 'k7'})
            self.assertEqual(reimage['status'], 'failed')
            self.assertIn('not implemented', reimage['error'].lower())
            with self.assertRaises(ProviderError) as ctx:
                service.handle_operation({'operationId': 'op8', 'type': 'virtual_machine.console', 'resourceId': 'swvm_1', 'idempotencyKey': 'k8'})
            self.assertEqual(ctx.exception.code, 'provider_operation_unsupported')

    def test_libvirt_backend_commands_and_path_safety(self):
        with tempfile.TemporaryDirectory() as tmp:
            runner = FakeRunner()
            backend = host_agent.LibvirtBackend(os.path.join(tmp, 'vms'), runner)
            info = backend.host_info()
            self.assertGreaterEqual(info['cpuCores'], 1)
            disk = backend.ensure_disk('sw-swvm-1', 20)
            self.assertTrue(Path(disk).exists())
            backend.define('sw-swvm-1', 2, 4, disk, 1)
            self.assertIn('sw-swvm-1', runner.domains)
            xml_calls = [c for c in runner.calls if c[:2] == ['virsh', 'define']]
            self.assertTrue(xml_calls)
            backend.set_state('sw-swvm-1', 'running')
            self.assertEqual(runner.domains['sw-swvm-1'], 'running')
            backend.set_state('sw-swvm-1', 'stopped')
            self.assertEqual(runner.domains['sw-swvm-1'], 'shut off')
            backend.set_state('sw-swvm-1', 'restarted')
            self.assertEqual(runner.domains['sw-swvm-1'], 'running')
            backend.delete('sw-swvm-1')
            self.assertNotIn('sw-swvm-1', runner.domains)
            self.assertFalse(Path(disk).exists())
            with self.assertRaises(ProviderError):
                backend.ensure_disk('../escape', 1)
            with self.assertRaises(ProviderError):
                host_agent.domain_xml('bad name', 1, 1, '/tmp/x', 1)
            self.assertIn('&lt;', host_agent.xml_escape('<'))

    def test_domain_xml_direct_kernel_and_memory_override(self):
        xml = host_agent.domain_xml(
            'sw-test', 1, 1, '/tmp/disk.qcow2', 1,
            memory_mib=96, kernel_path='/tmp/vmlinuz', initrd_path='/tmp/initrd', cmdline='console=ttyS0 rdinit=/init panic=1',
        )
        self.assertIn("<memory unit='MiB'>96</memory>", xml)
        self.assertIn('<kernel>/tmp/vmlinuz</kernel>', xml)
        self.assertIn('<initrd>/tmp/initrd</initrd>', xml)
        self.assertIn('<cmdline>console=ttyS0 rdinit=/init panic=1</cmdline>', xml)
        self.assertNotIn("<boot dev='hd'/>", xml)
        self.assertIn("<interface type='network'>", xml)
        with self.assertRaises(ProviderError):
            host_agent.domain_xml('sw-test', 1, 1, '/tmp/disk.qcow2', 0, memory_mib=8)

    def test_host_agent_http_api(self):
        with tempfile.TemporaryDirectory() as tmp:
            backend = host_agent.FakeBackend(os.path.join(tmp, 'fake.json'))
            service = host_agent.HostAgentService(backend, tmp)
            server, thread = start_server(host_agent.HostAgentApi(service))
            try:
                base = f'http://127.0.0.1:{server.server_address[1]}'
                health = http_json_request('GET', base + '/healthz')
                self.assertEqual(health['status'], 'ok')
                self.assertEqual(health['providerApiVersion'], host_agent.PROVIDER_API_VERSION)
                self.assertIsInstance(health['supportedFeatures'], list)
                with self.assertRaises(ProviderError) as ctx:
                    http_json_request('GET', base + '/healthz', headers={'X-Skywriter-Contract-Version': 'v1-old'})
                self.assertEqual(ctx.exception.status, 502)
                self.assertEqual(ctx.exception.code, 'provider_version_incompatible')
                host = http_json_request('GET', base + '/v1/host')
                self.assertEqual(host['backend'], 'fake')
                result = http_json_request('POST', base + '/v1/operations', {'operationId': 'o1', 'type': 'virtual_machine.create', 'resourceId': 'swvm_1', 'idempotencyKey': 'i1', 'input': {'cpuCores': 1, 'memoryGiB': 2, 'diskGiB': 5}})
                self.assertEqual(result['status'], 'succeeded')
            finally:
                server.shutdown()
                server.server_close()
                thread.join(timeout=2)


class ControlTests(unittest.TestCase):
    def test_control_http_flow_idempotency_and_persistence(self):
        with tempfile.TemporaryDirectory() as tmp:
            backend = host_agent.FakeBackend(os.path.join(tmp, 'fake-host.json'))
            agent_service = host_agent.HostAgentService(backend, tmp)
            agent_server, agent_thread = start_server(host_agent.HostAgentApi(agent_service))
            try:
                agent_url = f'http://127.0.0.1:{agent_server.server_address[1]}'
                service = control.ControlService(os.path.join(tmp, 'control.json'), agent_url)
                server, thread = start_server(control.ControlApi(service))
                base = f'http://127.0.0.1:{server.server_address[1]}'
                try:
                    health = http_json_request('GET', base + '/api/v1/healthz')
                    self.assertEqual(health['status'], 'ok')
                    self.assertTrue(health['hostAgent']['available'])
                    caps = http_json_request('GET', base + '/api/v1/capabilities')
                    self.assertEqual(caps['providerApiVersion'], control.PROVIDER_API_VERSION)
                    self.assertIsInstance(caps['supportedFeatures'], list)
                    self.assertIn('virtual_machine.create', caps['operationTypes'])
                    desired = http_json_request('POST', base + '/api/v1/desired', {'tenantId': 'ten1', 'siteId': 'sws_1', 'site': {'id': 'sws_1'}, 'desiredGeneration': 1})
                    self.assertTrue(desired['accepted'])
                    site = http_json_request('POST', base + '/api/v1/operations', {
                        'operationId': 'swop_site', 'tenantId': 'ten1', 'siteId': 'sws_1', 'type': 'site.provision',
                        'resourceType': 'site', 'resourceId': 'sws_1', 'desiredGeneration': 1, 'idempotencyKey': 'site-1', 'input': {},
                    })
                    self.assertEqual(site['status'], 'succeeded')
                    self.assertEqual(site['observed']['state'], 'ready')
                    vm_req = {
                        'operationId': 'swop_vm', 'tenantId': 'ten1', 'siteId': 'sws_1', 'type': 'virtual_machine.create',
                        'resourceType': 'virtual_machine', 'resourceId': 'swvm_1', 'desiredGeneration': 1,
                        'idempotencyKey': 'vm-1', 'input': {'vmName': 'web-01', 'cpuCores': 2, 'memoryGiB': 4, 'diskGiB': 10, 'nicCount': 1},
                    }
                    vm = http_json_request('POST', base + '/api/v1/operations', vm_req)
                    self.assertEqual(vm['status'], 'succeeded')
                    self.assertEqual(vm['observed']['state'], 'defined')
                    replay = http_json_request('POST', base + '/api/v1/operations', vm_req)
                    self.assertTrue(replay.get('idempotentReplay'))
                    with self.assertRaises(ProviderError) as ctx:
                        http_json_request('POST', base + '/api/v1/operations', dict(vm_req, input={'vmName': 'other'}))
                    self.assertEqual(ctx.exception.code, 'idempotency_conflict')
                    start = http_json_request('POST', base + '/api/v1/operations', {
                        'operationId': 'swop_start', 'tenantId': 'ten1', 'siteId': 'sws_1', 'type': 'virtual_machine.start',
                        'resourceType': 'virtual_machine', 'resourceId': 'swvm_1', 'desiredGeneration': 2,
                        'idempotencyKey': 'start-1', 'input': {'vmName': 'web-01', 'cpuCores': 2, 'memoryGiB': 4},
                    })
                    self.assertEqual(start['observed']['state'], 'running')
                    observed = http_json_request('GET', base + '/api/v1/observed?resourceType=virtual_machine&resourceId=swvm_1')
                    self.assertGreaterEqual(len(observed['items']), 2)
                    self.assertEqual(observed['items'][-1]['state'], 'running')
                    fetched = http_json_request('GET', base + '/api/v1/operations/swop_vm')
                    self.assertEqual(fetched['status'], 'succeeded')
                    cancel = http_json_request('POST', base + '/api/v1/operations/swop_vm/cancel')
                    self.assertFalse(cancel['cancelled'])
                    with self.assertRaises(ProviderError) as ctx:
                        http_json_request('POST', base + '/api/v1/operations', {
                            'operationId': 'swop_bad', 'tenantId': 'ten1', 'siteId': 'sws_1', 'type': 'virtual_machine.console',
                            'resourceType': 'virtual_machine', 'resourceId': 'swvm_1', 'desiredGeneration': 1, 'idempotencyKey': 'bad-1', 'input': {},
                        })
                    self.assertEqual(ctx.exception.status, 422)
                    self.assertEqual(ctx.exception.code, 'provider_operation_unsupported')
                    # Persistence across service re-creation.
                    restored = control.ControlService(os.path.join(tmp, 'control.json'), agent_url)
                    self.assertEqual(restored.get_operation('swop_vm')['status'], 'succeeded')
                    self.assertTrue(restored.state.read()['idempotency']['vm-1'])
                finally:
                    server.shutdown()
                    server.server_close()
                    thread.join(timeout=2)
            finally:
                agent_server.shutdown()
                agent_server.server_close()
                agent_thread.join(timeout=2)

    def test_control_validation_and_auth(self):
        with tempfile.TemporaryDirectory() as tmp:
            service = control.ControlService(os.path.join(tmp, 'state.json'), 'http://127.0.0.1:1')
            server, thread = start_server(control.ControlApi(service), 'secret-token')
            base = f'http://127.0.0.1:{server.server_address[1]}'
            try:
                with self.assertRaises(ProviderError) as ctx:
                    http_json_request('GET', base + '/api/v1/healthz')
                self.assertEqual(ctx.exception.status, 401)
                health = http_json_request('GET', base + '/api/v1/healthz', headers={'Authorization': 'Bearer secret-token'})
                self.assertEqual(health['status'], 'degraded')
                self.assertEqual(health['providerApiVersion'], control.PROVIDER_API_VERSION)
                self.assertFalse(health['hostAgent']['available'])
                with self.assertRaises(ProviderError) as ctx:
                    http_json_request('POST', base + '/api/v1/operations', {'type': 'site.sync'}, headers={'Authorization': 'Bearer secret-token'})
                self.assertEqual(ctx.exception.code, 'validation_failed')
                with self.assertRaises(ProviderError) as ctx:
                    http_json_request('GET', base + '/api/v1/healthz', headers={'Authorization': 'Bearer secret-token', 'X-Skywriter-Contract-Version': 'v1-old'})
                self.assertEqual(ctx.exception.status, 502)
                self.assertEqual(ctx.exception.code, 'provider_version_incompatible')
            finally:
                server.shutdown()
                server.server_close()
                thread.join(timeout=2)


if __name__ == '__main__':
    unittest.main()
