import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderLoginPage } = await import('../../public/assets/js/pages/login.js');
const { renderTenantStoragePage } = await import('../../public/assets/js/ui/core/tenant-storage.js');
const { renderTenantsPage } = await import('../../public/assets/js/ui/core/tenants.js');

const original = {};
function stub(name, impl) {
  if (!(name in original)) original[name] = dataSource[name];
  dataSource[name] = impl;
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.authenticated = false;
  store.state.loginContext = {
    companyName: 'Acme Support',
    modules: [],
    tenant: { slug: 'acme', name: 'Acme Support', brandColor: '#123456', logoUrl: 'https://cdn.example.test/acme.png', loginMessage: 'Use your Acme account' },
    tenants: [{ slug: 'acme', name: 'Acme Support' }, { slug: 'globex', name: 'Globex' }],
  };
  stub('setupStatus', async () => ({ initialized: true }));
});

afterEach(() => {
  for (const [name, impl] of Object.entries(original)) {
    dataSource[name] = impl;
    delete original[name];
  }
});

test('login page renders tenant branding, sign-in message and tenant selector and submits the chosen tenant', async () => {
  const calls = [];
  stub('login', async (email, password, tenant) => {
    calls.push({ email, password, tenant });
    return { user: { id: 'usr_1', name: 'Admin' }, tenant: { id: 'ten_1', slug: tenant }, permissions: [], meta: {} };
  });
  renderLoginPage();
  assert.equal(document.querySelector('[data-login-heading]').textContent.replace(/\s+/g, ' ').trim(), 'Acme Support - ITSM');
  assert.equal(document.querySelector('[data-login-message]').textContent, 'Use your Acme account');
  assert.equal(document.querySelector('#login-tenant'), null, 'resolved tenant hides the selector');
  document.querySelector('#login-email').value = 'admin@acme.example';
  document.querySelector('#login-password').value = 'Str0ngPassword!123';
  document.querySelector('#login-form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.length === 1);
  assert.equal(calls[0].tenant, 'acme');
  assert.equal(calls[0].email, 'admin@acme.example');

  // Shared-host login without a resolved tenant shows the selector and submits the chosen workspace.
  store.state.loginContext = { ...store.state.loginContext, tenant: null };
  renderLoginPage();
  const select = document.querySelector('#login-tenant');
  assert.ok(select, 'tenant selector is rendered for shared-host multi-tenant login');
  select.value = 'globex';
  document.querySelector('#login-email').value = 'admin@globex.example';
  document.querySelector('#login-password').value = 'Str0ngPassword!123';
  document.querySelector('#login-form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => calls.length === 2);
  assert.equal(calls[1].tenant, 'globex');
  assert.equal(calls[1].email, 'admin@globex.example');
});

test('tenant storage page tests and saves isolated tenant storage profile with reset confirmation', async () => {
  store.state.authenticated = true;
  store.state.tenant = { id: 'ten_1', name: 'Acme Support', slug: 'acme' };
  store.state.permissions = ['core:admin.storage'];
  const testCalls = [];
  const saveCalls = [];
  stub('getTenantStorage', async (tenantId) => ({
    tenantId, tenantSlug: 'acme', driver: 'json', region: 'local', blobRegion: 'local', state: 'active', configured: true, blobConfigured: false,
  }));
  stub('testTenantStorage', async (tenantId, payload) => {
    testCalls.push({ tenantId, payload });
    return { ok: true, message: 'Storage connection successful.', driver: payload.driver };
  });
  stub('saveTenantStorage', async (tenantId, payload) => {
    saveCalls.push({ tenantId, payload });
    return { tenantId, tenantSlug: 'acme', driver: payload.driver, region: payload.region, blobRegion: payload.blobRegion, state: 'active', configured: true, blobConfigured: true };
  });
  await renderTenantStoragePage({ isCurrent: () => true });
  const form = await waitFor(() => document.querySelector('#tenant-storage-form'));
  assert.ok(form);
  assert.equal(document.querySelector('#storage-driver').value, 'json');
  document.querySelector('#storage-region').value = 'eu-west';
  document.querySelector('#storage-blob-path').value = '/srv/tenant-blobs/acme';
  document.querySelector('#storage-test').click();
  await waitFor(() => testCalls.length === 1);
  assert.equal(testCalls[0].tenantId, 'ten_1');
  assert.equal(testCalls[0].payload.region, 'eu-west');
  assert.equal(testCalls[0].payload.blobPath, '/srv/tenant-blobs/acme');
  await waitFor(() => document.querySelector('#storage-result').textContent.includes('Storage connection successful'));
  document.querySelector('#storage-driver').value = 'pgsql';
  document.querySelector('#storage-driver').dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(document.querySelector('[data-storage-pg]').hidden, false);
  document.querySelector('#storage-dsn').value = 'pgsql:host=db.example;dbname=acme';
  document.querySelector('#storage-reset').checked = true;
  document.querySelector('#tenant-storage-form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => saveCalls.length === 1);
  assert.equal(saveCalls[0].tenantId, 'ten_1');
  assert.equal(saveCalls[0].payload.driver, 'pgsql');
  assert.equal(saveCalls[0].payload.dsn, 'pgsql:host=db.example;dbname=acme');
  assert.equal(saveCalls[0].payload.confirmStorageReset, true);
  assert.equal(saveCalls[0].payload.blobPath, '/srv/tenant-blobs/acme');
});


test('platform administrator tenant management UI distinguishes platform provisioning from tenant data grants', async () => {
  const baseMeta = {
    app: { name: 'Tiny Tickets', version: '1.5.0' },
    roles: [
      { id: 'core:platform_administrator', label: 'Platform Administrator' },
      { id: 'core:tenant_administrator', label: 'Tenant Administrator' },
      { id: 'app:tiny_tickets:support_agent', label: 'Support agent' },
    ],
    groups: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
  };
  const rows = [
    { id: 'ten_a', name: 'Acme Support', slug: 'acme', isCurrent: true, supportEmail: 'help@acme.example', timezone: 'UTC', brandColor: '#4f8cff', createdAt: '2026-01-01T00:00:00Z' },
    { id: 'ten_b', name: 'Globex', slug: 'globex', isCurrent: false, supportEmail: 'help@globex.example', timezone: 'UTC', brandColor: '#22aa66', createdAt: '2026-01-02T00:00:00Z' },
  ];
  store.state.authenticated = true;
  store.state.user = { id: 'usr_platform', name: 'Pat Platform', email: 'pat@platform.example', roles: ['core:platform_administrator'], roleLabel: 'Platform Administrator' };
  store.state.tenant = rows[0];
  store.state.platformAdmin = true;
  store.state.masterAdmin = false;
  store.state.permissions = ['core:admin.platform', 'core:admin.tenants', 'core:admin.storage'];
  store.state.meta = baseMeta;
  assert.equal(store.isPlatformAdmin(), true);
  assert.equal(store.isMasterAdmin(), false, 'platform principal without tenant grant is not a tenant-data admin');
  stub('listTenants', async () => ({ total: rows.length, rows }));
  stub('listWorkspacePlugins', async () => ({ canManage: false, plugins: [] }));
  await renderTenantsPage({ query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-action="add-tenant"]'));
  assert.ok(document.querySelector('[data-action="add-tenant"]'), 'platform admin can provision tenants');
  assert.ok(document.querySelector('[data-action="clone-bundle"]'), 'platform admin can clone bundles');
  assert.ok(document.querySelector('[data-action="delete-tenant"][data-tenant-id="ten_b"]'), 'platform admin can delete another tenant');
  assert.ok(document.querySelector('[data-action="import-tenant"][data-tenant-id="ten_b"]'), 'platform admin can import a bundle');
  assert.equal(document.querySelector('[data-action="add-demo-tenant"]'), null, 'compatibility demo seeding stays master-only');
  assert.equal(document.querySelector('[data-action="switch-tenant"]'), null, 'platform admin without grant cannot switch tenant context');
  assert.equal(document.querySelector('[data-action="export-tenant"][data-mode="full"]'), null, 'platform admin without tenant grant cannot export tenant data');

  // A platform principal with an explicit tenant-administrator grant gains tenant data actions.
  store.state.user = { ...store.state.user, roles: ['core:platform_administrator', 'core:tenant_administrator'] };
  store.state.masterAdmin = true;
  assert.equal(store.isMasterAdmin(), true);
  await renderTenantsPage({ query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-action="switch-tenant"]'));
  assert.ok(document.querySelector('[data-action="switch-tenant"][data-tenant-id="ten_b"]'), 'granted platform principal can switch to assigned tenant');
  assert.ok(document.querySelector('[data-action="export-tenant"][data-mode="full"]'), 'granted platform principal can export full tenant data');
  assert.ok(document.querySelector('[data-action="add-demo-tenant"]'), 'compatibility master composition can seed the demo tenant');
});
