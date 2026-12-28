#!/usr/bin/env python3
"""Reference Skywriter stage 1.5 single-site control service.

Implements the existing Tiny Tickets Skywriter provider API v1 endpoints and
synchronously dispatches host/VM operations to one reference host-agent.
State is persisted in a local JSON file; no external Python packages and no
access to Tiny Tickets core data are used.
"""
from __future__ import annotations

import argparse
import hashlib
import json
import os
import sys
from pathlib import Path
from typing import Any
from urllib.parse import parse_qs, urlparse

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

SUPPORTED_LOCAL_TYPES = {
    'site.provision', 'site.update', 'site.delete', 'site.sync',
    'storage.cluster.create', 'storage.cluster.update', 'storage.cluster.delete',
    'storage.pool.create', 'storage.pool.update', 'storage.pool.delete',
    'storage.volume.create', 'storage.volume.update', 'storage.volume.delete', 'storage.volume.clone',
    'storage.snapshot.create', 'storage.snapshot.delete',
    'network.create', 'network.update', 'network.delete',
    'network.subnet.create', 'network.subnet.update', 'network.subnet.delete',
    'network.acl.create', 'network.acl.update', 'network.acl.delete',
    'network.ip.allocate', 'network.ip.release',
    'quota.update', 'quota.delete', 'quota.evaluate',
    'template.create', 'template.update', 'template.convert', 'template.delete', 'template.clone',
    'operation.sync',
}
SUPPORTED_HOST_TYPES = {
    'host.discover', 'host.enroll', 'host.provision', 'host.sync', 'host.reimage', 'host.retire',
}
SUPPORTED_VM_TYPES = {
    'virtual_machine.create', 'virtual_machine.define', 'virtual_machine.update',
    'virtual_machine.start', 'virtual_machine.stop', 'virtual_machine.restart',
    'virtual_machine.delete', 'virtual_machine.clone',
}
SUPPORTED_IMAGE_TYPES = {'guest_image.prepare', 'guest_image.verify', 'image.prepare', 'image.verify'}
ALL_OPERATION_TYPES = sorted(SUPPORTED_LOCAL_TYPES | SUPPORTED_HOST_TYPES | SUPPORTED_VM_TYPES | SUPPORTED_IMAGE_TYPES)

RESOURCE_TYPES = [
    'site', 'host', 'storage_cluster', 'storage_pool', 'volume', 'snapshot', 'network', 'subnet',
    'network_acl', 'ip_allocation', 'quota', 'virtual_machine', 'template', 'iso', 'vm_spec', 'vm_pool',
    'console_session', 'guest_image',
]


def default_state() -> dict[str, Any]:
    return {'version': 1, 'desired': {}, 'operations': {}, 'idempotency': {}, 'observations': []}


def canonical_hash(value: Any) -> str:
    return hashlib.sha256(json.dumps(value, sort_keys=True, ensure_ascii=False, separators=(',', ':')).encode('utf-8')).hexdigest()


class ControlService:
    def __init__(self, state_file: str, host_agent_url: str, *, host_agent_token: str = '', host_agent_ca: str = '', host_agent_client_cert: str = '', host_agent_client_key: str = '', timeout: float = 20.0, max_observations: int = 500, max_operations: int = 500):
        self.state = JsonState(state_file, default_state)
        self.host_agent_url = host_agent_url.rstrip('/')
        self.host_agent_token = host_agent_token
        self.host_agent_ca = host_agent_ca
        self.host_agent_client_cert = host_agent_client_cert
        self.host_agent_client_key = host_agent_client_key
        self.timeout = timeout
        self.max_observations = max(50, max_observations)
        self.max_operations = max(50, max_operations)

    def capabilities(self) -> dict[str, Any]:
        return {
            'provider': 'control-mvp',
            'apiVersion': 'v1',
            'providerApiVersion': PROVIDER_API_VERSION,
            'protocolVersion': 1,
            'deterministic': False,
            'externalDependency': True,
            'features': ['sites', 'hosts', 'virtual_machines', 'operations', 'observed', 'metadata_storage_network'],
            'supportedFeatures': ['guest_images'],
            'operationTypes': ALL_OPERATION_TYPES,
            'resourceTypes': RESOURCE_TYPES,
            'supportsSecrets': False,
            'billingEnabled': False,
            'mvpLimits': {
                'singleSite': True,
                'virtualization': 'libvirt-kvm-or-fake-backend',
                'storage': 'metadata-only (no Ceph/RBD)',
                'network': 'metadata-only (no OVN/OVS)',
                'console': 'unsupported in stage 1.5',
            },
        }

    def health(self) -> dict[str, Any]:
        agent: dict[str, Any]
        try:
            response = self._call_host_agent('GET', '/healthz', None)
            if str(response.get('providerApiVersion') or '') != PROVIDER_API_VERSION:
                agent = {
                    'available': False,
                    'status': 'incompatible',
                    'error': 'provider_version_incompatible',
                    'expected': PROVIDER_API_VERSION,
                    'received': str(response.get('providerApiVersion') or ''),
                }
            else:
                agent = {
                    'available': True,
                    'status': str(response.get('status') or 'ok'),
                    'backend': response.get('backend'),
                    'version': response.get('libvirtVersion'),
                    'providerApiVersion': response.get('providerApiVersion'),
                }
        except ProviderError as exc:
            agent = {'available': False, 'status': 'unavailable', 'error': exc.message, 'errorCode': exc.code}
        overall = 'ok' if agent['available'] else 'degraded'
        return {
            'status': overall,
            'provider': 'control-mvp',
            'version': 'stage1.5-mvp',
            'providerApiVersion': PROVIDER_API_VERSION,
            'supportedFeatures': ['guest_images'],
            'checkedAt': utc_now(),
            'hostAgent': agent,
            'message': 'Reference single-site control plane is ready.' if agent['available'] else 'Host agent is unavailable.',
        }

    def _call_host_agent(self, method: str, path: str, payload: dict[str, Any] | None) -> dict[str, Any]:
        if not self.host_agent_url:
            raise ProviderError(502, 'host_agent_unconfigured', 'The Skywriter control service has no host-agent URL configured.')
        headers = {'X-Skywriter-Contract-Version': PROVIDER_API_VERSION}
        if self.host_agent_token:
            headers['Authorization'] = 'Bearer ' + self.host_agent_token
        return http_json_request(
            method,
            self.host_agent_url + path,
            payload,
            headers=headers,
            timeout=self.timeout,
            ca_file=self.host_agent_ca,
            client_cert=self.host_agent_client_cert,
            client_key=self.host_agent_client_key,
        )

    def sync_desired(self, payload: dict[str, Any]) -> dict[str, Any]:
        tenant_id = str(payload.get('tenantId') or '')
        site_id = str(payload.get('siteId') or '')
        generation = max(1, int(payload.get('desiredGeneration') or 1))
        key_parts = [tenant_id, site_id]
        for field in ('hostId', 'vmId', 'resourceType', 'resourceId'):
            if payload.get(field):
                key_parts.append(f'{field}={payload[field]}')
        if len(key_parts) == 2 and payload.get('site'):
            key_parts.append('site')
        elif len(key_parts) == 2 and payload.get('host'):
            key_parts.append('host=' + str((payload.get('host') or {}).get('id') or ''))
        elif len(key_parts) == 2 and payload.get('virtualMachine'):
            key_parts.append('vm=' + str((payload.get('virtualMachine') or {}).get('id') or ''))
        key = '|'.join(key_parts)
        self.state.mutate(lambda doc: doc['desired'].__setitem__(key, {
            'snapshot': payload,
            'desiredGeneration': generation,
            'acceptedAt': utc_now(),
        }))
        return {'accepted': True, 'provider': 'control-mvp', 'siteId': site_id, 'desiredGeneration': generation, 'acceptedAt': utc_now()}

    def list_observed(self, query: dict[str, list[str]]) -> dict[str, Any]:
        filters = {key: str(values[0]).strip() for key, values in query.items() if values and str(values[0]).strip() != ''}
        doc = self.state.read()
        items = []
        for row in reversed(doc.get('observations', [])):
            if not isinstance(row, dict):
                continue
            match = True
            for key in ('tenantId', 'siteId', 'resourceType', 'resourceId', 'operationId', 'providerOperationId'):
                if key in filters and str(row.get(key) or '') != filters[key]:
                    match = False
                    break
            if match:
                items.append(row)
            if len(items) >= 100:
                break
        items.reverse()
        return {'items': items}

    def _result_for_local(self, request: dict[str, Any], op_type: str, provider_op_id: str, desired_generation: int) -> tuple[str, str, dict[str, Any]]:
        resource_type = str(request.get('resourceType') or 'site')
        resource_id = str(request.get('resourceId') or '')
        site_id = str(request.get('siteId') or (resource_id if resource_type == 'site' else ''))
        delete_like = any(token in op_type for token in ('.delete', '.retire', '.release'))
        state = 'retired' if op_type == 'site.delete' or op_type == 'site.retire' else ('deleted' if delete_like else 'ready')
        if resource_type == 'site':
            state = 'retired' if op_type == 'site.delete' else 'ready'
        elif resource_type == 'virtual_machine':
            state = 'defined'
        observed = {
            'resourceType': resource_type,
            'resourceId': resource_id,
            'siteId': site_id,
            'desiredGeneration': desired_generation,
            'observedGeneration': desired_generation,
            'state': state,
            'providerStatus': 'succeeded',
            'observed': {'provider': 'control-mvp', 'metadataOnly': True, 'operationType': op_type},
            'lastError': None,
            'observedAt': utc_now(),
        }
        return 'succeeded', state, observed

    def create_operation(self, request: dict[str, Any]) -> dict[str, Any]:
        op_type = str(request.get('type') or '').strip()
        idempotency_key = str(request.get('idempotencyKey') or '').strip()
        if not op_type:
            raise ProviderError(422, 'validation_failed', 'Operation type is required.', {'fields': {'type': 'Operation type is required.'}})
        if not idempotency_key:
            raise ProviderError(422, 'validation_failed', 'An idempotency key is required.', {'fields': {'idempotencyKey': 'Idempotency key is required.'}})
        if len(idempotency_key) > 200 or any(ord(c) < 32 for c in idempotency_key):
            raise ProviderError(422, 'validation_failed', 'The idempotency key is invalid.', {'fields': {'idempotencyKey': 'Use a single-line idempotency key of 200 characters or fewer.'}})
        core_op_id = str(request.get('operationId') or '').strip()
        if not core_op_id:
            raise ProviderError(422, 'validation_failed', 'Operation ID is required.')
        resource_id = str(request.get('resourceId') or '').strip()
        resource_type = str(request.get('resourceType') or '').strip() or 'site'
        if not resource_id:
            raise ProviderError(422, 'validation_failed', 'Resource identifier is required.')
        payload_hash = canonical_hash(request)
        provider_op_id = 'swctrl_' + hashlib.sha256((core_op_id + '|' + idempotency_key).encode('utf-8')).hexdigest()[:24]
        existing = self.state.read()
        if idempotency_key in existing.get('idempotency', {}):
            stored_id = str(existing['idempotency'][idempotency_key])
            stored = existing.get('operations', {}).get(stored_id)
            if isinstance(stored, dict):
                if stored.get('payloadHash') != payload_hash:
                    raise ProviderError(409, 'idempotency_conflict', 'This idempotency key was already used with a different operation payload.')
                result = stored.get('result')
                if isinstance(result, dict):
                    return dict(result, idempotentReplay=True)
        if op_type not in (SUPPORTED_LOCAL_TYPES | SUPPORTED_HOST_TYPES | SUPPORTED_VM_TYPES | SUPPORTED_IMAGE_TYPES):
            raise ProviderError(422, 'provider_operation_unsupported', f'Operation type is not supported by the stage 1.5 MVP control service: {op_type}', {'type': op_type})
        desired_generation = max(1, int(request.get('desiredGeneration') or 1))
        site_id = str(request.get('siteId') or (resource_id if resource_type == 'site' else ''))
        if op_type in SUPPORTED_HOST_TYPES or op_type in SUPPORTED_VM_TYPES or op_type in SUPPORTED_IMAGE_TYPES:
            agent_result = self._call_host_agent('POST', '/v1/operations', {
                'operationId': core_op_id,
                'providerOperationId': provider_op_id,
                'tenantId': request.get('tenantId'),
                'siteId': site_id,
                'resourceType': resource_type,
                'resourceId': resource_id,
                'type': op_type,
                'desiredGeneration': desired_generation,
                'idempotencyKey': provider_op_id,
                'input': request.get('input') if isinstance(request.get('input'), dict) else {},
            })
            status = str(agent_result.get('status') or 'failed')
            if status not in {'succeeded', 'failed', 'cancelled'}:
                status = 'failed'
            observed = agent_result.get('observed') if isinstance(agent_result.get('observed'), dict) else {}
            observation = {
                'resourceType': resource_type,
                'resourceId': resource_id,
                'siteId': site_id,
                'desiredGeneration': desired_generation,
                'observedGeneration': int(observed.get('observedGeneration') or (desired_generation if status == 'succeeded' else max(0, desired_generation - 1))),
                'state': str(observed.get('state') or ('failed' if status == 'failed' else 'ready')),
                'providerStatus': str(agent_result.get('providerStatus') or status),
                'observed': observed.get('observed') if isinstance(observed.get('observed'), dict) else {},
                'lastError': str(agent_result.get('error') or '') or None,
                'observedAt': str(observed.get('observedAt') or utc_now()),
                'tenantId': str(request.get('tenantId') or ''),
                'operationId': core_op_id,
                'providerOperationId': provider_op_id,
            }
            state = observation['state']
            error = str(agent_result.get('error') or '')
            result_extra = {}
        else:
            status, state, observation = self._result_for_local(request, op_type, provider_op_id, desired_generation)
            observation['tenantId'] = str(request.get('tenantId') or '')
            observation['operationId'] = core_op_id
            observation['providerOperationId'] = provider_op_id
            error = ''
            result_extra = {}
        observed_generation = int(observation['observedGeneration'])
        now = utc_now()
        result = {
            'id': provider_op_id,
            'provider': 'control-mvp',
            'type': op_type,
            'status': status,
            'providerStatus': status,
            'desiredGeneration': desired_generation,
            'observedGeneration': observed_generation,
            'state': state,
            'error': error,
            'observed': observation,
            'completedAt': now,
            **result_extra,
        }
        def mutate(doc: dict[str, Any]) -> None:
            doc.setdefault('operations', {})[provider_op_id] = {
                'coreOperationId': core_op_id,
                'idempotencyKey': idempotency_key,
                'payloadHash': payload_hash,
                'result': result,
                'createdAt': now,
            }
            doc.setdefault('idempotency', {})[idempotency_key] = provider_op_id
            observations = doc.setdefault('observations', [])
            observations.append(observation)
            if len(observations) > self.max_observations:
                del observations[:len(observations) - self.max_observations]
            operations = doc.get('operations', {})
            if len(operations) > self.max_operations:
                for stale in sorted(operations.keys(), key=lambda k: str(operations[k].get('createdAt') or ''))[:len(operations) - self.max_operations]:
                    operations.pop(stale, None)
        self.state.mutate(mutate)
        return result

    def get_operation(self, op_id: str) -> dict[str, Any]:
        doc = self.state.read()
        operations = doc.get('operations', {})
        if op_id in operations:
            return dict(operations[op_id].get('result') or {})
        for stored in operations.values():
            if isinstance(stored, dict) and stored.get('coreOperationId') == op_id:
                return dict(stored.get('result') or {})
        raise ProviderError(404, 'operation_not_found', 'Skywriter operation not found.')

    def cancel_operation(self, op_id: str) -> dict[str, Any]:
        try:
            result = self.get_operation(op_id)
        except ProviderError:
            return {'id': op_id, 'provider': 'control-mvp', 'status': 'unknown', 'cancelled': False}
        status = str(result.get('status') or 'queued')
        if status not in {'queued', 'running'}:
            return dict(result, cancelled=False)
        result['status'] = 'cancelled'
        result['providerStatus'] = 'cancelled'
        result['completedAt'] = utc_now()
        def mutate(doc: dict[str, Any]) -> None:
            for key, stored in doc.get('operations', {}).items():
                if key == op_id or (isinstance(stored, dict) and stored.get('coreOperationId') == op_id):
                    stored['result'] = result
                    break
        self.state.mutate(mutate)
        return dict(result, cancelled=True)


class ControlApi:
    def __init__(self, service: ControlService):
        self.service = service

    def handle(self, method: str, raw_path: str, handler) -> None:
        parsed = urlparse(raw_path)
        path = parsed.path.rstrip('/') or '/'
        query = parse_qs(parsed.query)
        assert_contract_header(handler)
        if method == 'GET' and path == '/api/v1/healthz':
            json_response(handler, 200, self.service.health())
            return
        if method == 'GET' and path == '/api/v1/capabilities':
            json_response(handler, 200, self.service.capabilities())
            return
        if method == 'POST' and path == '/api/v1/desired':
            json_response(handler, 200, self.service.sync_desired(read_json_body(handler)))
            return
        if method == 'GET' and path == '/api/v1/observed':
            json_response(handler, 200, self.service.list_observed(query))
            return
        if method == 'POST' and path == '/api/v1/operations':
            json_response(handler, 200, self.service.create_operation(read_json_body(handler)))
            return
        if path.startswith('/api/v1/operations/'):
            rest = path[len('/api/v1/operations/'):]
            if method == 'GET' and '/' not in rest and rest:
                json_response(handler, 200, self.service.get_operation(rest))
                return
            if method == 'POST' and rest.endswith('/cancel'):
                op_id = rest[:-len('/cancel')].rstrip('/')
                json_response(handler, 200, self.service.cancel_operation(op_id))
                return
        raise ProviderError(404, 'not_found', 'Skywriter provider endpoint not found.')


def build_parser() -> argparse.ArgumentParser:
    parser = argparse.ArgumentParser(description='Run the Skywriter stage 1.5 reference control service.')
    parser.add_argument('--listen', default=os.environ.get('SKYWRITER_CONTROL_LISTEN', '127.0.0.1:8443'))
    parser.add_argument('--state-file', default=os.environ.get('SKYWRITER_CONTROL_STATE_FILE', './var/skywriter-control/state.json'))
    parser.add_argument('--host-agent-url', default=os.environ.get('SKYWRITER_HOST_AGENT_URL', 'http://127.0.0.1:9100'))
    parser.add_argument('--host-agent-token-file', default=os.environ.get('SKYWRITER_HOST_AGENT_TOKEN_FILE', ''))
    parser.add_argument('--host-agent-ca', default=os.environ.get('SKYWRITER_HOST_AGENT_CA', ''))
    parser.add_argument('--host-agent-client-cert', default=os.environ.get('SKYWRITER_HOST_AGENT_CLIENT_CERT', ''))
    parser.add_argument('--host-agent-client-key', default=os.environ.get('SKYWRITER_HOST_AGENT_CLIENT_KEY', ''))
    parser.add_argument('--token-file', default=os.environ.get('SKYWRITER_CONTROL_TOKEN_FILE', ''))
    parser.add_argument('--tls-cert', default=os.environ.get('SKYWRITER_CONTROL_TLS_CERT', ''))
    parser.add_argument('--tls-key', default=os.environ.get('SKYWRITER_CONTROL_TLS_KEY', ''))
    parser.add_argument('--client-ca', default=os.environ.get('SKYWRITER_CONTROL_CLIENT_CA', ''))
    parser.add_argument('--timeout', type=float, default=float(os.environ.get('SKYWRITER_CONTROL_TIMEOUT', '20')))
    return parser


def main(argv: list[str] | None = None) -> int:
    args = build_parser().parse_args(argv)
    service = ControlService(
        args.state_file,
        args.host_agent_url,
        host_agent_token=read_token_file(args.host_agent_token_file),
        host_agent_ca=args.host_agent_ca,
        host_agent_client_cert=args.host_agent_client_cert,
        host_agent_client_key=args.host_agent_client_key,
        timeout=args.timeout,
    )
    host, port = parse_listen(args.listen)
    token = read_token_file(args.token_file)
    api = ControlApi(service)
    server = make_server(host, port, make_handler(api, token), args.tls_cert, args.tls_key, args.client_ca)
    serve_server(server)
    return 0


if __name__ == '__main__':
    raise SystemExit(main())
