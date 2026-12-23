import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderLoginPage } = await import('../../public/assets/js/pages/login.js');
const { renderTenantStoragePage } = await import('../../public/assets/js/pages/tenant-storage.js');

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
