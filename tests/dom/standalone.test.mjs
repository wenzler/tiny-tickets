import test, { before, after, beforeEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderPlatformPage } = await import('../../public/assets/js/ui/core/platform.js');
const { appEnabled } = await import('../../public/assets/js/core/authorization.js');
const { renderAppRail } = await import('../../public/assets/js/ui/shell.js');
const fs = await import('node:fs');
const { ApiError, StandaloneAppClient, createPkcePair } = await import('../../public/assets/js/standalone/client.js');

const originalFetch = globalThis.fetch;
const originalMethods = {};
const testVerifier = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-_';

function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function jsonResponse(status, payload, headers = {}) {
  const lower = Object.fromEntries(Object.entries(headers).map(([key, value]) => [key.toLowerCase(), String(value)]));
  return {
    ok: status >= 200 && status < 300,
    status,
    headers: { get: (name) => lower[String(name).toLowerCase()] ?? null },
    text: async () => (payload === undefined ? '' : JSON.stringify(payload)),
    blob: async () => new Blob(['provider-bytes'], { type: 'text/plain' }),
  };
}

const contract = {
  contractVersion: 1,
  app: { id: 'scope_crepe', label: 'Scope Crepe', version: '1.0.0' },
  enabled: true,
  frontend: { mode: 'remote', mount: '/apps/scope-crepe', standalone: { enabled: true, origin: '', allowedOrigins: [], redirectUris: ['https://scope-crepe.example/auth/callback'], locales: ['en', 'de', 'ru'] } },
  entryUrl: '/apps/scope-crepe/',
  assetBase: '/apps/scope-crepe/assets',
  cacheKey: 'abc123',
  locales: ['en', 'de', 'ru'],
  providerApi: {
    version: 'v1', supportedVersions: ['v1'], mediaType: 'application/vnd.tiny-tickets.provider.v1+json',
    versionHeader: 'X-Tiny-Tickets-Provider-API', baseUrl: 'https://tickets.example',
  },
  providers: {
    tiny_tickets: {
      provider: 'tiny_tickets', apiVersion: 'v1', mediaType: 'application/vnd.tiny-tickets.provider.v1+json', versionHeader: 'X-Tiny-Tickets-Provider-API',
      operations: [
        { name: 'incidents.search', httpMethod: 'GET', versionedPath: '/api/provider/v1/tiny_tickets/incidents.search', scopes: ['incidents:read'], mutating: false },
        { name: 'incidents.link', httpMethod: 'POST', versionedPath: '/api/provider/v1/tiny_tickets/incidents.link', scopes: ['incidents:link'], mutating: true },
      ],
    },
  },
  auth: { flow: 'oidc_pkce', tokenUrl: 'https://tickets.example/api/auth/standalone/token', refreshUrl: 'https://tickets.example/api/auth/standalone/refresh', revokeUrl: 'https://tickets.example/api/auth/standalone/revoke' },
  tenant: { id: 'ten_1', slug: 'northwind', name: 'Northwind' },
  health: { status: 'ok', enabled: true },
};

beforeEach(() => {
  globalThis.fetch = originalFetch;
});

after(() => {
  globalThis.fetch = originalFetch;
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('standalone client reads bootstrap metadata, performs PKCE login, refreshes on 401 and calls versioned provider operations', async () => {
  const calls = [];
  const storageMap = new Map();
  const storage = {
    setItem: (key, value) => storageMap.set(key, String(value)),
    getItem: (key) => storageMap.get(key) ?? null,
    removeItem: (key) => storageMap.delete(key),
  };
  let refreshed = false;
  let searchPage = 0;
  globalThis.fetch = async (url, init = {}) => {
    const target = new URL(url);
    const method = String(init.method || 'GET').toUpperCase();
    const headers = init.headers || {};
    calls.push({ method, path: target.pathname, query: target.searchParams, headers, body: init.body });
    if (target.pathname === '/api/standalone/apps/scope_crepe/bootstrap') {
      assert.equal(target.searchParams.get('tenant'), 'northwind');
      return jsonResponse(200, { data: contract });
    }
    if (target.pathname === '/api/auth/standalone/start') {
      assert.equal(target.searchParams.get('appId'), 'scope_crepe');
      assert.equal(target.searchParams.get('codeChallengeMethod'), 'S256');
      assert.ok(target.searchParams.get('codeChallenge'));
      return jsonResponse(200, { data: { authorizeUrl: 'https://idp.example/authorize?state=idp-state', state: 'idp-state', redirectUri: target.searchParams.get('redirectUri'), scopes: ['incidents:read'] } });
    }
    if (target.pathname === '/api/auth/standalone/token') {
      const body = JSON.parse(String(init.body));
      assert.equal(body.appId, 'scope_crepe');
      assert.equal(body.codeVerifier, testVerifier);
      assert.equal(body.code, 'ttsac_one_time');
      return jsonResponse(200, { data: { token: 'ttapp_initial', refreshToken: 'ttsrt_initial', expiresIn: 300, refreshExpiresIn: 3600, scopes: ['incidents:read'], appId: 'scope_crepe', providerApp: 'tiny_tickets' } });
    }
    if (target.pathname === '/api/auth/standalone/refresh') {
      const body = JSON.parse(String(init.body));
      assert.equal(body.refreshToken, 'ttsrt_initial');
      refreshed = true;
      return jsonResponse(200, { data: { token: 'ttapp_refreshed', refreshToken: 'ttsrt_rotated', expiresIn: 300, refreshExpiresIn: 3600, scopes: ['incidents:read'], appId: 'scope_crepe', providerApp: 'tiny_tickets' } });
    }
    if (target.pathname === '/api/provider/v1/tiny_tickets/incidents.search') {
      assert.equal(headers.Authorization, refreshed ? 'Bearer ttapp_refreshed' : 'Bearer ttapp_initial');
      assert.equal(headers.Accept, 'application/vnd.tiny-tickets.provider.v1+json');
      assert.equal(headers['X-Tiny-Tickets-Provider-API'], 'v1');
      if (!refreshed) return jsonResponse(200, { data: { items: [{ id: 'inc_1', title: 'First' }], total: 1, limit: 25, offset: 0, apiVersion: 'v1' } });
      searchPage += 1;
      const offset = Number(target.searchParams.get('offset') || 0);
      if (offset === 0) return jsonResponse(200, { data: { items: [{ id: 'inc_2' }, { id: 'inc_3' }], total: 3, limit: 2, offset: 0, apiVersion: 'v1' } });
      return jsonResponse(200, { data: { items: [{ id: 'inc_4' }], total: 3, limit: 2, offset: 2, apiVersion: 'v1' } });
    }
    if (target.pathname === '/api/provider/v1/tiny_tickets/incidents.link') {
      const body = JSON.parse(String(init.body));
      assert.equal(headers['X-Idempotency-Key'], 'idem-1');
      assert.equal(headers['If-Match'], '3');
      assert.equal(body.incidentId, 'inc_2');
      return jsonResponse(200, { data: { reference: { id: 'fref_1' }, created: true } });
    }
    if (target.pathname === '/api/provider/v1/tiny_tickets/incidents.search' && method === 'POST') {
      return jsonResponse(200, { data: { uploaded: true } });
    }
    if (target.pathname.startsWith('/api/provider/v1/tiny_tickets/incidents.')) {
      return jsonResponse(200, { data: { ok: true } });
    }
    if (target.pathname === '/api/standalone/apps/scope_crepe/health') {
      return jsonResponse(200, { data: { status: 'ok' } });
    }
    return jsonResponse(404, { error: { code: 'not_found', message: 'Not found' } });
  };

  const client = new StandaloneAppClient({
    apiBaseUrl: 'https://tickets.example',
    appId: 'scope_crepe',
    tenant: 'northwind',
    redirectUri: 'https://scope-crepe.example/auth/callback',
    storage,
  });
  const loaded = await client.bootstrap();
  assert.equal(loaded.providerApi.version, 'v1');
  assert.equal((await client.health()).status, 'ok');
  const login = await client.beginLogin({ state: 'app-state', codeVerifier: testVerifier });
  assert.equal(login.codeVerifier, testVerifier);
  assert.match(login.authorizeUrl, /^https:\/\/idp\.example\/authorize/);
  assert.ok(storage.getItem('tiny-tickets:standalone:scope_crepe:pkce'), 'PKCE verifier is kept in app storage rather than URL');
  const tokens = await client.handleCallback('?code=ttsac_one_time&state=app-state');
  assert.equal(tokens.token, 'ttapp_initial');
  assert.equal(storage.getItem('tiny-tickets:standalone:scope_crepe:pkce'), null, 'PKCE verifier is consumed once');

  // First call succeeds; simulated expiry forces automatic refresh and retry with the new bearer token.
  const first = await client.call('incidents.search', { params: { search: 'one' } });
  assert.equal(first.items[0].id, 'inc_1');
  client.tokenExpiresAt = Date.now() - 1;
  const second = await client.call('incidents.search', { params: { search: 'two' } });
  assert.equal(refreshed, true, 'expired access token triggers refresh');
  assert.equal(client.token, 'ttapp_refreshed');
  assert.equal(second.items.length, 2);

  // Metadata-driven pagination uses the provider envelope.
  client.tokenExpiresAt = Date.now() + 60_000;
  const all = await client.paginate('incidents.search', { params: { limit: 2 } });
  assert.deepEqual(all.map((row) => row.id), ['inc_2', 'inc_3', 'inc_4']);

  const linked = await client.call('incidents.link', {
    params: { incidentId: 'inc_2' },
    idempotencyKey: 'idem-1',
    ifMatch: '3',
  });
  assert.equal(linked.reference.id, 'fref_1');

  // Error envelopes become ApiError with stable code.
  globalThis.fetch = async () => jsonResponse(403, { error: { code: 'app_grant_missing', message: 'Scope is not granted.' } });
  await assert.rejects(() => client.call('incidents.search', { params: {} }), (error) => error instanceof ApiError && error.status === 403 && error.code === 'app_grant_missing');

  // Upload/download keep auth headers and return data/blob.
  globalThis.fetch = async (url, init = {}) => {
    const path = new URL(url).pathname;
    if (path.endsWith('/incidents.link')) return jsonResponse(201, { data: { uploaded: true } });
    if (path.endsWith('/incidents.search')) return jsonResponse(200, undefined, { 'Content-Disposition': 'attachment; filename="export.txt"' });
    return jsonResponse(404, {});
  };
  const uploaded = await client.upload('incidents.link', { field: 'x' });
  assert.equal(uploaded.uploaded, true);
  const downloaded = await client.download('incidents.search');
  assert.equal(downloaded.filename, 'export.txt');
});

test('PKCE helper produces S256 challenge and remote apps stay out of the in-shell rail', async () => {
  const pkce = await createPkcePair(testVerifier);
  assert.equal(pkce.codeVerifier, testVerifier);
  assert.equal(pkce.codeChallengeMethod, 'S256');
  assert.match(pkce.codeChallenge, /^[A-Za-z0-9_-]{43}$/);
  assert.notEqual(pkce.codeChallenge, testVerifier);
  const meta = {
    workspacePlugins: {
      available: {
        tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', enabled: true, entryRoute: '/dashboard', frontend: { mode: 'bundled' } },
        scope_crepe: { id: 'scope_crepe', label: 'Scope Crepe', enabled: true, entryRoute: '/projects', railShortLabel: 'SC', frontend: { mode: 'remote' }, standaloneDeployment: { mode: 'remote' } },
        doc_drawer: { id: 'doc_drawer', label: 'Doc Drawer', enabled: true, entryRoute: '/drawer', railShortLabel: 'DD', frontend: { mode: 'bundled' } },
      },
      enabled: ['tiny_tickets', 'scope_crepe', 'doc_drawer'],
    },
    platform: { canAccessSetup: false },
  };
  assert.equal(fs.existsSync(new URL('../../public/assets/js/modules/index.js', import.meta.url)), false, 'legacy in-shell module registry deleted');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/ui/plugin-sidebar.js', import.meta.url)), false, 'legacy plugin sidebar deleted');
  assert.equal(appEnabled('scope_crepe', meta), false, 'remote app is not merged into in-shell module registry');
  assert.equal(appEnabled('doc_drawer', meta), true, 'bundled app remains enabled');
  const rail = renderAppRail('/dashboard', meta);
  assert.equal(rail.includes('Scope Crepe'), false, 'remote app stays out of global app rail');
  assert.equal(rail.includes('Doc Drawer'), true);
});

test('platform apps page renders standalone deployment contract metadata', async () => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = { app: { name: 'Tiny Tickets', version: '1.0.0' }, workspacePlugins: { available: {}, enabled: [] }, platform: { canAccessSetup: true } };
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Test', slug: 'northwind-test' };
  stubDataSource({
    getPlatformOverview: async () => ({
      tenant: { id: 'ten_1', name: 'Northwind Test', slug: 'northwind-test' },
      apps: [{
        id: 'scope_crepe', kind: 'app', builtIn: true, label: 'Scope Crepe', brand: 'Scope Crepe', version: '1.0.0',
        description: 'Project delivery workspace.', railIcon: 'bi-kanban-fill', railShortLabel: 'SC', entryRoute: '/projects',
        enabled: true, canToggle: true,
        manifest: { manifestVersion: 1, apiVersion: 'v1', authModel: 'shared-session-or-bearer', runtime: 'in-shell-frontend', exposedScopes: ['projects:read'], requestedGrants: [] },
        standaloneDeployment: {
          appId: 'scope_crepe', enabled: true, standaloneEnabled: true, status: 'ok', mode: 'bundled',
          origin: 'https://scope-crepe.example', entry: 'https://scope-crepe.example/', allowedOrigins: ['https://scope-crepe.example'],
          redirectUris: ['https://scope-crepe.example/auth/callback'], cacheBusting: 'content-hash',
          bootstrapUrl: 'https://tickets.example/api/standalone/apps/scope_crepe/bootstrap',
          healthUrl: 'https://tickets.example/api/standalone/apps/scope_crepe/health',
        },
      }],
      enabledApps: ['scope_crepe'],
      auth: { handler: 'local', session: 'Session', apiTokens: 'Bearer tokens', availableHandlers: [], directory: null, canManageDirectory: true, canViewDirectoryDetails: true },
      mainApp: { current: 'platform', entryRoute: '/admin/overview', label: 'Administration', options: [] },
      storage: { driver: 'json', transactions: false, multiWriter: false, tenantScopedTree: true },
      sharedAdmin: [], permissions: { canManagePlugins: true, canManageDirectory: true, canChooseMainApp: true },
      access: { overview: true, setup_access: true, manage_plugins: true, manage_directory: true, manage_grants: true, manage_credentials: true, main_app: true },
    }),
    getContext: async () => ({ user: store.state.user, tenant: { id: 'ten_1', name: 'Northwind Test', slug: 'northwind-test' }, permissions: ['*'], meta: store.state.meta }),
  });
  await renderPlatformPage({ path: '/admin/apps', params: {}, query: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-standalone-deployment="scope_crepe"]'));
  assert.match(card.textContent, /Standalone deployment/);
  assert.match(card.textContent, /https:\/\/scope-crepe\.example/);
  assert.match(card.textContent, /bootstrap/);
  assert.equal(card.getAttribute('data-standalone-status'), 'ok');
});

test('platform authentication page manages trusted identity federation providers', async () => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = {
    app: { name: 'Tiny Tickets', version: '1.0.0' },
    roles: [{ id: 'app:tiny_tickets:incident_manager', label: 'Incident manager' }, { id: 'app:tiny_tickets:service_requester', label: 'Service requester' }],
    workspacePlugins: { available: {}, enabled: [] },
    platform: { canAccessSetup: true },
  };
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Test', slug: 'northwind-test' };
  let savedPayload = null;
  const overview = {
    tenant: { id: 'ten_1', name: 'Northwind Test', slug: 'northwind-test' },
    apps: [],
    enabledApps: [],
    auth: { handler: 'local', session: 'Session', apiTokens: 'Bearer tokens', availableHandlers: [], directory: null, canManageDirectory: true, canViewDirectoryDetails: true },
    mainApp: { current: 'platform', entryRoute: '/admin/overview', label: 'Administration', options: [] },
    storage: { driver: 'json', transactions: false, multiWriter: false, tenantScopedTree: true },
    sharedAdmin: [],
    permissions: { canManagePlugins: true, canManageDirectory: true, canChooseMainApp: true },
    access: { overview: true, setup_access: true, manage_plugins: true, manage_directory: true, manage_grants: true, manage_credentials: true, main_app: true },
  };
  const authConfig = {
    oidc: { enabled: false, displayName: 'Single sign-on', issuer: '', clientId: '', hasClientSecret: false, scopes: 'openid email profile', allowedDomains: [], groupClaim: 'groups', defaultRole: 'app:tiny_tickets:service_requester', autoProvision: true, roleMappings: {} },
    session: { idleTimeoutMinutes: 0, absoluteTimeoutMinutes: 720 },
    mfa: { required: false, requireForPrivileged: false },
    identityFederation: {
      enabled: true,
      providers: [{
        id: 'shared-idp', label: 'Shared IdP', enabled: true, issuer: 'https://idp.example.test', clientId: 'central-client',
        audience: ['central-client'], hasClientSecret: true, jwksUri: '', allowedDomains: ['example.test'],
        autoProvision: true, defaultRole: 'app:tiny_tickets:service_requester', groupClaim: 'groups',
        roleMappings: { FederatedOps: 'app:tiny_tickets:incident_manager' }, claimMapping: { subject: 'sub', email: 'email', name: 'name', groups: 'groups' },
        peerInstallId: '', allowedScopes: ['incidents:read'], maxAssertionAgeSeconds: 300,
      }],
    },
  };
  stubDataSource({
    getPlatformOverview: async () => overview,
    getTenantAuthConfig: async () => authConfig,
    listAuthEvents: async () => ({ items: [], total: 0 }),
    getTenantQuotas: async () => ({ limits: {}, usage: {} }),
    saveTenantAuthConfig: async (tenantId, payload) => { assert.equal(tenantId, 'ten_1'); savedPayload = payload; return authConfig; },
    getContext: async () => ({ user: store.state.user, tenant: overview.tenant, permissions: ['*'], meta: store.state.meta }),
  });
  await renderPlatformPage({ path: '/admin/auth', params: {}, query: {}, isCurrent: () => true });
  const summary = await waitFor(() => document.querySelector('[data-identity-federation-summary]'));
  assert.match(summary.textContent, /Trusted identity federation/);
  assert.match(summary.textContent, /Shared IdP/);
  assert.match(summary.textContent, /https:\/\/idp\.example\.test/);
  summary.querySelector('[data-platform-action="configure-identity-federation"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('[data-idfed-provider="shared-idp"]'));
  assert.equal(modal.querySelector('[data-idfed-global-enabled]').checked, true);
  assert.equal(modal.querySelector('[data-idfed-issuer]').value, 'https://idp.example.test');
  modal.querySelector('[data-idfed-add]').click();
  const rows = modal.querySelectorAll('[data-idfed-provider]');
  assert.equal(rows.length, 2);
  const second = rows[1];
  second.querySelector('[data-idfed-id]').value = 'remote-idp';
  second.querySelector('[data-idfed-label]').value = 'Remote IdP';
  second.querySelector('[data-idfed-issuer]').value = 'https://idp.remote.test';
  second.querySelector('[data-idfed-client-id]').value = 'remote-client';
  second.querySelector('[data-idfed-audience]').value = 'remote-client, tiny-tickets';
  second.querySelector('[data-idfed-secret]').value = 'RemoteSecret!123';
  second.querySelector('[data-idfed-domains]').value = 'example.test';
  second.querySelector('[data-idfed-role-mappings]').value = 'RemoteOps=app:tiny_tickets:incident_manager';
  second.querySelector('[data-idfed-scopes]').value = 'incidents:read';
  modal.querySelector('[data-save-idfed]').click();
  await waitFor(() => savedPayload !== null);
  assert.equal(savedPayload.identityFederation.enabled, true);
  assert.equal(savedPayload.identityFederation.providers.length, 2);
  assert.equal(savedPayload.identityFederation.providers[0].id, 'shared-idp');
  assert.equal(savedPayload.identityFederation.providers[0].clientSecret, undefined, 'blank secret preserves existing encrypted secret');
  assert.deepEqual(savedPayload.identityFederation.providers[1].audience, ['remote-client', 'tiny-tickets']);
  assert.equal(savedPayload.identityFederation.providers[1].clientSecret, 'RemoteSecret!123');
  assert.deepEqual(savedPayload.identityFederation.providers[1].roleMappings, { RemoteOps: 'app:tiny_tickets:incident_manager' });
});
