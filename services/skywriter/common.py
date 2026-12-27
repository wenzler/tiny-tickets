#!/usr/bin/env python3
"""Shared dependency-free helpers for the Skywriter stage 1.5 reference services."""
from __future__ import annotations

import json
import os
import ssl
import tempfile
import threading
import urllib.error
import urllib.request
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from typing import Any

PROVIDER_API_VERSION = 'v1-2026.12'
CONTRACT_HEADER = 'X-Skywriter-Contract-Version'
SUPPORTED_FEATURES = [
    'plans', 'site_cells', 'fencing', 'live_migration', 'self_healing',
    'rolling_upgrades', 'backup_dr', 'observability', 'billing_showback',
    'cmdb_correlation', 'guest_images',
]


def assert_contract_header(handler: BaseHTTPRequestHandler) -> None:
    received = str(handler.headers.get(CONTRACT_HEADER, '')).strip()
    if received and received != PROVIDER_API_VERSION:
        raise ProviderError(502, 'provider_version_incompatible', 'The Skywriter provider contract version is not compatible with this service.', {
            'expected': PROVIDER_API_VERSION,
            'received': received,
        })


def utc_now() -> str:
    return datetime.now(timezone.utc).strftime('%Y-%m-%dT%H:%M:%S.%f')[:-3] + 'Z'


class ProviderError(Exception):
    def __init__(self, status: int, code: str, message: str, details: dict[str, Any] | None = None):
        super().__init__(message)
        self.status = status
        self.code = code
        self.message = message
        self.details = details or {}


class JsonState:
    """Small atomic JSON state file with an in-process lock for one service process."""

    def __init__(self, path: str, default_factory):
        self.path = Path(path)
        self.default_factory = default_factory
        self.lock = threading.RLock()
        self.path.parent.mkdir(parents=True, exist_ok=True)
        if not self.path.exists():
            self.save(self.default_factory())

    def read(self) -> dict[str, Any]:
        with self.lock:
            try:
                data = json.loads(self.path.read_text(encoding='utf-8'))
                return data if isinstance(data, dict) else self.default_factory()
            except (OSError, ValueError):
                return self.default_factory()

    def save(self, doc: dict[str, Any]) -> None:
        with self.lock:
            self.path.parent.mkdir(parents=True, exist_ok=True)
            encoded = json.dumps(doc, ensure_ascii=False, indent=2, sort_keys=True) + '\n'
            fd, tmp_name = tempfile.mkstemp(prefix='.state-', dir=str(self.path.parent))
            try:
                with os.fdopen(fd, 'w', encoding='utf-8') as handle:
                    handle.write(encoded)
                    handle.flush()
                    os.fsync(handle.fileno())
                os.chmod(tmp_name, 0o600)
                os.replace(tmp_name, self.path)
            except Exception:
                try:
                    os.unlink(tmp_name)
                except OSError:
                    pass
                raise

    def mutate(self, callback) -> Any:
        with self.lock:
            doc = self.read()
            result = callback(doc)
            self.save(doc)
            return result


def read_token_file(path: str | None) -> str:
    if not path:
        return ''
    try:
        return Path(path).read_text(encoding='utf-8').strip()
    except OSError:
        return ''


def require_bearer(handler: BaseHTTPRequestHandler, expected_token: str) -> None:
    if not expected_token:
        return
    header = str(handler.headers.get('Authorization', '')).strip()
    if header != 'Bearer ' + expected_token:
        raise ProviderError(401, 'unauthorized', 'A valid bearer token is required.')


def read_json_body(handler: BaseHTTPRequestHandler, max_bytes: int = 262144) -> dict[str, Any]:
    length_header = handler.headers.get('Content-Length', '0')
    try:
        length = int(length_header)
    except ValueError:
        raise ProviderError(400, 'invalid_content_length', 'Invalid Content-Length header.')
    if length < 0 or length > max_bytes:
        raise ProviderError(413, 'payload_too_large', f'Request payload exceeds {max_bytes} bytes.')
    raw = handler.rfile.read(length) if length else b''
    if not raw:
        return {}
    try:
        data = json.loads(raw.decode('utf-8'))
    except (UnicodeDecodeError, ValueError):
        raise ProviderError(400, 'invalid_json', 'Request body must be valid JSON.')
    if not isinstance(data, dict):
        raise ProviderError(400, 'invalid_json', 'Request body must be a JSON object.')
    return data


def json_response(handler: BaseHTTPRequestHandler, status: int, payload: Any) -> None:
    body = json.dumps(payload, ensure_ascii=False, separators=(',', ':')).encode('utf-8')
    handler.send_response(status)
    handler.send_header('Content-Type', 'application/json; charset=utf-8')
    handler.send_header('Content-Length', str(len(body)))
    handler.send_header('Cache-Control', 'no-store')
    handler.end_headers()
    handler.wfile.write(body)


def error_response(handler: BaseHTTPRequestHandler, error: ProviderError) -> None:
    payload: dict[str, Any] = {'error': {'code': error.code, 'message': error.message, 'details': error.details}}
    json_response(handler, error.status, payload)


class JsonApiHandler(BaseHTTPRequestHandler):
    service: Any  # set by factory
    max_body_bytes = 262144
    inbound_token = ''

    def log_message(self, fmt: str, *args: Any) -> None:  # keep credentials/payloads out of logs
        if os.environ.get('SKYWRITER_ACCESS_LOG') == '1':
            super().log_message(fmt, *args)

    def _dispatch(self, method: str) -> None:
        try:
            require_bearer(self, self.inbound_token)
            self.service.handle(method, self.path, self)
        except ProviderError as exc:
            error_response(self, exc)
        except Exception as exc:  # do not expose Python internals/credentials
            error_response(self, ProviderError(500, 'internal_error', 'The Skywriter reference service failed.', {'error': type(exc).__name__}))

    def do_GET(self) -> None:
        self._dispatch('GET')

    def do_POST(self) -> None:
        self._dispatch('POST')

    def do_PATCH(self) -> None:
        self._dispatch('PATCH')

    def do_DELETE(self) -> None:
        self._dispatch('DELETE')


def make_handler(service: Any, inbound_token: str = '', max_body_bytes: int = 262144):
    class BoundHandler(JsonApiHandler):
        pass

    BoundHandler.service = service
    BoundHandler.inbound_token = inbound_token
    BoundHandler.max_body_bytes = max_body_bytes
    return BoundHandler


def make_server(host: str, port: int, handler_cls: Any, tls_cert: str = '', tls_key: str = '', client_ca: str = '') -> ThreadingHTTPServer:
    server = ThreadingHTTPServer((host, port), handler_cls)
    server.daemon_threads = True
    if tls_cert and tls_key:
        context = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        context.minimum_version = ssl.TLSVersion.TLSv1_2
        context.load_cert_chain(certfile=tls_cert, keyfile=tls_key)
        if client_ca:
            context.verify_mode = ssl.CERT_REQUIRED
            context.load_verify_locations(cafile=client_ca)
        server.socket = context.wrap_socket(server.socket, server_side=True)
    return server


def serve_server(server: ThreadingHTTPServer) -> None:
    try:
        server.serve_forever(poll_interval=0.2)
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()


def parse_listen(value: str) -> tuple[str, int]:
    if ':' not in value:
        raise SystemExit('--listen must be HOST:PORT')
    host, port_raw = value.rsplit(':', 1)
    try:
        port = int(port_raw)
    except ValueError:
        raise SystemExit('--listen port must be an integer')
    if port < 0 or port > 65535:
        raise SystemExit('--listen port out of range')
    return host or '127.0.0.1', port


def http_json_request(
    method: str,
    url: str,
    payload: dict[str, Any] | None = None,
    *,
    headers: dict[str, str] | None = None,
    timeout: float = 15.0,
    max_bytes: int = 262144,
    ca_file: str = '',
    client_cert: str = '',
    client_key: str = '',
) -> dict[str, Any]:
    body = None
    request_headers = {'Accept': 'application/json'}
    if payload is not None:
        body = json.dumps(payload, ensure_ascii=False, separators=(',', ':')).encode('utf-8')
        request_headers['Content-Type'] = 'application/json'
    if headers:
        request_headers.update(headers)
    context = None
    if url.lower().startswith('https://'):
        context = ssl.create_default_context(cafile=ca_file or None)
        context.minimum_version = ssl.TLSVersion.TLSv1_2
        if client_cert:
            context.load_cert_chain(certfile=client_cert, keyfile=client_key or None)
    req = urllib.request.Request(url, data=body, method=method.upper(), headers=request_headers)
    try:
        with urllib.request.urlopen(req, timeout=timeout, context=context) as response:
            raw = response.read(max_bytes + 1)
            status = response.status
    except urllib.error.HTTPError as exc:
        raw = exc.read(max_bytes + 1)
        status = exc.code
    except (urllib.error.URLError, OSError, TimeoutError) as exc:
        raise ProviderError(502, 'provider_transport_error', 'The Skywriter downstream service could not be reached.', {'reason': type(exc).__name__})
    if len(raw) > max_bytes:
        raise ProviderError(502, 'provider_invalid_response', 'The Skywriter downstream response was too large.')
    try:
        data = json.loads(raw.decode('utf-8')) if raw else {}
    except (UnicodeDecodeError, ValueError):
        raise ProviderError(502, 'provider_invalid_response', 'The Skywriter downstream service returned invalid JSON.', {'status': status})
    if status >= 400:
        error = data.get('error') if isinstance(data, dict) else None
        if isinstance(error, dict):
            code = str(error.get('code') or 'provider_api_error')
            message = str(error.get('message') or 'The Skywriter downstream request failed.')
            details = error.get('details') if isinstance(error.get('details'), dict) else {}
            raise ProviderError(status, code, message, details)
        raise ProviderError(502, 'provider_api_error', 'The Skywriter downstream request failed.', {'status': status})
    if not isinstance(data, dict):
        raise ProviderError(502, 'provider_invalid_response', 'The Skywriter downstream service returned an invalid payload.')
    return data
