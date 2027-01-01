import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { mainAppHash } = await import('../../public/assets/js/core/main-app.js');
const { renderPlatformPage } = await import('../../public/assets/js/ui/core/platform.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');
const { pluginSidebarFootHtml } = await import('../../public/assets/js/ui/plugin-sidebar.js');
const { drawerSidebarBodyHtml } = await import('../../public/assets/js/ui/drawer/sidebar.js');
const { governanceSidebarBodyHtml } = await import('../../public/assets/js/ui/governance/sidebar.js');

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function baseMeta(overrides = {}) {
  return {
    app: { name: 'Tiny Tickets', version: '1.8.0' },
    workspacePlugins: {
      available: {
        scope_crepe: { id: 'scope_crepe', label: 'Scope Crepe', brand: 'Scope Crepe', enabled: true, railIcon: 'bi-kanban-fill', railShortLabel: 'SC', entryRoute: '/projects', sidebarNote: 'Project delivery workspace' },
        doc_drawer: { id: 'doc_drawer', label: 'Doc Drawer', brand: 'Doc Drawer', enabled: false, railIcon: 'bi-journal-richtext', railShortLabel: 'DD', entryRoute: '/drawer', sidebarNote: 'Documentation workspace' },
      },
      enabled: ['scope_crepe'],
      canManage: true,
    },
    platform: {
      canAccessSetup: true,
      mainApp: {
        current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets',
        options: [{ id: 'tiny_tickets', label: 'Tiny Tickets', entryRoute: '/dashboard', kind: 'core', railIcon: 'bi-ticket-perforated-fill' }],
      },
    },
    projectPermissions: { canCreate: false },
    drawerPermissions: { canEdit: false },
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [],
    ...overrides,
  };
}

function overviewPayload(overrides = {}) {
  return {
    tenant: { id: 'ten_1', name: 'Northwind Test', slug: 'northwind-test' },
    apps: [
      {
        id: 'tiny_tickets', kind: 'app', builtIn: true, label: 'Tiny Tickets', brand: 'Tiny Tickets', version: '1.0.0',
        description: 'ITSM incident desk.', railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard',
        enabled: true, canToggle: true,
        manifest: { manifestVersion: 1, apiVersion: 'v1', authModel: 'shared-session-or-bearer', runtime: 'in-shell-frontend', exposedScopes: ['incidents:read', 'problems:read'], requestedGrants: [] },
      },
      {
        id: 'scope_crepe', kind: 'app', builtIn: true, label: 'Scope Crepe', brand: 'Scope Crepe', version: '1.0.0',
        description: 'Project delivery workspace.', railIcon: 'bi-kanban-fill', railShortLabel: 'SC', entryRoute: '/projects',
        enabled: true, canToggle: true,
        manifest: { manifestVersion: 1, apiVersion: 'v1', authModel: 'shared-session-or-bearer', runtime: 'in-shell-frontend', exposedScopes: ['projects:read'], requestedGrants: [{ app: 'tiny_tickets', scopes: ['incidents:read', 'problems:read'] }] },
      },
      {
        id: 'doc_drawer', kind: 'app', builtIn: true, label: 'Doc Drawer', brand: 'Doc Drawer', version: '1.0.0',
        description: 'Documentation workspace.', railIcon: 'bi-journal-richtext', railShortLabel: 'DD', entryRoute: '/drawer',
        enabled: false, canToggle: true,
        manifest: { manifestVersion: 1, apiVersion: 'v1', authModel: 'shared-session-or-bearer', runtime: 'in-shell-frontend', exposedScopes: ['drawers:read'], requestedGrants: [] },
      },
    ],
    enabledApps: ['tiny_tickets', 'scope_crepe'],
    auth: {
      handler: 'local', handlerLabel: 'Local accounts',
      session: 'PHP session cookie + CSRF token', apiTokens: 'Bearer API tokens (hashed at rest; service accounts supported)',
      availableHandlers: [{ id: 'local', label: 'Local accounts' }, { id: 'ldap', label: 'LDAP / Active Directory' }],
      directory: null, canManageDirectory: true, canViewDirectoryDetails: true,
    },
    mainApp: {
      current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets',
      options: [
        { id: 'tiny_tickets', label: 'Tiny Tickets', description: 'ITSM desk.', entryRoute: '/dashboard', railIcon: 'bi-ticket-perforated-fill', kind: 'core' },
        { id: 'scope_crepe', label: 'Scope Crepe', description: 'Project delivery workspace.', entryRoute: '/projects', railIcon: 'bi-kanban-fill', kind: 'workspace' },
      ],
      preferenceStored: false,
    },
    storage: { driver: 'sqlite', transactions: true, multiWriter: true, tenantScopedTree: false },
    sharedAdmin: [
      { id: 'users', label: 'Users & roles', description: 'Tenant user accounts, role assignments and API tokens.', href: '/admin/users', icon: 'bi-people-fill' },
      { id: 'groups', label: 'Teams & groups', description: 'Shared team/group identity and membership.', href: '/admin/groups', icon: 'bi-diagram-3-fill' },
      { id: 'tenants', label: 'Workspace & directory', description: 'Organisation settings and LDAP / Active Directory.', href: '/admin/tenants', icon: 'bi-buildings-fill' },
      { id: 'mail', label: 'Mail accounts & delivery agents', description: 'Central sender mail accounts and delivery agents.', href: '/admin/mail', icon: 'bi-envelope-arrow-up-fill' },
      { id: 'notifications', label: 'Outbox & email log', description: 'Queued outbox delivery attempts and retries.', href: '/admin/notifications', icon: 'bi-envelope-check-fill' },
    ],
    permissions: { canManagePlugins: true, canManageDirectory: true, canChooseMainApp: true },
    access: { overview: true, setup_access: true, manage_plugins: true, manage_directory: true, manage_grants: true, manage_credentials: true, manage_roles: true, main_app: true },
    ...overrides,
  };
}

function contextPayload(meta, mainApp = null) {
  return {
    user: store.state.user, tenant: { id: 'ten_1', name: 'Northwind Test', slug: 'northwind-test' },
    permissions: ['*'], meta: mainApp ? baseMeta({ platform: { mainApp } }) : meta,
  };
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Test', slug: 'northwind-test', timezone: 'UTC' };
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('app rail always includes Tiny Tickets core app, enabled plugins and Setup sprocket; Setup sidebar and overview render', async () => {
  stubDataSource({ getPlatformOverview: async () => overviewPayload() });
  await renderPlatformPage({ path: '/admin/overview', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.textContent.includes('Authentication handler'));

  const rail = document.querySelector('.tt-app-rail');
  assert.ok(rail, 'rail always rendered');
  assert.ok(rail.querySelector('a[href="#/dashboard"]'), 'Tiny Tickets app rail entry');
  assert.ok(rail.querySelector('a[href="#/projects"]'), 'enabled plugin rail entry');
  assert.equal(rail.querySelector('a[href="#/drawer"]'), null, 'disabled plugin hidden from rail');
  const setup = rail.querySelector('.tt-app-rail-setup');
  assert.ok(setup && setup.getAttribute('href') === '#/admin/overview', 'sprocket Administration entry');
  assert.ok(setup.querySelector('.bi-gear-wide-connected'), 'sprocket icon');
  assert.ok(setup.classList.contains('active'));
  assert.match(document.querySelector('.tt-sidebar').textContent, /Administration/);
  assert.match(document.querySelector('.tt-sidebar').textContent, /Authentication/);
  assert.match(document.querySelector('.tt-sidebar').textContent, /Apps & plugins/);
  assert.doesNotMatch(document.querySelector('.tt-sidebar').textContent, /Main app/);
  assert.match(document.querySelector('[data-context-brand]').textContent, /Administration/);
  assert.match(body.textContent, /Local accounts/);
  assert.match(body.textContent, /Apps & plugins/);
  assert.match(body.textContent, /sqlite/);
  assert.match(body.textContent, /Shared administration & messaging/);
  assert.ok(body.querySelector('[data-page-body] a[href="#/admin/users"]'));
  assert.ok(body.querySelector('[data-page-body] a[href="#/admin/mail"]'));
  assert.ok(document.querySelector('.tt-sidebar a[href="#/admin/users"]'), 'Setup sidebar exposes shared user management');
  assert.ok(document.querySelector('.tt-sidebar a[href="#/admin/mail"]'), 'Setup sidebar exposes central mail queues');
});

test('Setup apps page shows manifests and toggles workspace plugins with refreshed context', async () => {
  const calls = [];
  let docEnabled = false;
  const currentOverview = () => {
    const base = overviewPayload();
    base.apps[2].enabled = docEnabled;
    base.enabledApps = docEnabled ? ['tiny_tickets', 'scope_crepe', 'doc_drawer'] : ['tiny_tickets', 'scope_crepe'];
    return base;
  };
  stubDataSource({
    getPlatformOverview: async () => currentOverview(),
    updateWorkspacePlugin: async (id, enabled) => { calls.push({ id, enabled }); docEnabled = enabled; return { plugin: { id, enabled }, enabled: [] }; },
    getContext: async () => contextPayload(null),
  });
  await renderPlatformPage({ path: '/admin/apps', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-plugin-id="doc_drawer"]'));
  assert.match(body.textContent, /Built-in app/);
  assert.match(body.textContent, /incidents:read/);
  assert.match(body.textContent, /Requested cross-app grants/);
  assert.match(body.textContent, /requested.*grants/i);
  const requestedGrants = body.querySelector('[data-requested-grants]');
  assert.ok(requestedGrants && requestedGrants.classList.contains('flex-wrap'), 'requested cross-app grant chips wrap inside the app card');
  assert.ok(requestedGrants.querySelector('.tt-chip-wrap'), 'long grant chips can wrap instead of overflowing the plugin card');
  const toggle = body.querySelector('[data-platform-action="toggle-plugin"][data-plugin-id="doc_drawer"]');
  assert.ok(toggle, 'optional plugin toggle button');
  assert.match(toggle.textContent, /Enable/);
  toggle.click();
  await waitFor(() => calls.length === 1);
  assert.deepEqual(calls[0], { id: 'doc_drawer', enabled: true });
  await waitFor(() => body.querySelector('[data-plugin-id="doc_drawer"]')?.textContent.includes('Enabled'));
  const ttToggle = body.querySelector('[data-plugin-id="tiny_tickets"] [data-platform-action="toggle-plugin"]');
  assert.ok(ttToggle, 'Tiny Tickets is toggleable like any other app');
  assert.match(ttToggle.textContent, /Disable/);
});

test('Setup apps page manages cross-app grant checkboxes and renders the grant audit log', async () => {
  let granted = ['incidents:read', 'problems:read'];
  let explicit = false;
  const updates = [];
  const grantOverview = () => {
    const base = overviewPayload();
    base.apps[1].grants = [{
      app: 'tiny_tickets', provider: 'tiny_tickets', providerLabel: 'Tiny Tickets',
      requested: ['incidents:read', 'problems:read'], exposed: ['incidents:read', 'problems:read'],
      granted: [...granted], explicit, source: explicit ? 'explicit' : 'default',
      scopes: ['incidents:read', 'problems:read'].map((id) => ({
        id, label: id, description: id === 'incidents:read' ? 'Read project-linked incidents.' : 'Read project-linked problems.',
        available: true, granted: granted.includes(id),
      })),
      updatedAt: explicit ? '2026-12-19T10:00:00Z' : null, updatedBy: explicit ? 'usr_demo' : null, updatedByName: explicit ? 'Dana Demo' : null,
    }];
    base.grantAudit = [
      { type: 'app_call', outcome: 'allowed', app: 'scope_crepe', provider: 'tiny_tickets', actorName: 'Dana Demo', actorId: 'usr_demo', action: 'overview', scopes: ['incidents:read'], at: '2026-12-19T10:00:00Z' },
      { type: 'grant_updated', outcome: 'updated', app: 'scope_crepe', provider: 'tiny_tickets', actorName: 'Dana Demo', actorId: 'usr_demo', action: '', scopes: [...granted], at: '2026-12-19T09:55:00Z' },
    ];
    return base;
  };
  stubDataSource({
    getPlatformOverview: async () => grantOverview(),
    updatePlatformAppGrants: async (appId, payload) => {
      updates.push({ appId, payload });
      granted = payload.grants[0].scopes;
      explicit = true;
      return { appId, grants: [], grantAudit: grantOverview().grantAudit };
    },
    getContext: async () => contextPayload(null),
  });
  await renderPlatformPage({ path: '/admin/apps', params: {}, query: {}, isCurrent: () => true });
  const block = await waitFor(() => document.querySelector('[data-grant-provider="tiny_tickets"][data-grant-app="scope_crepe"]'));
  assert.match(block.textContent, /Cross-app grants from Tiny Tickets/);
  assert.match(block.textContent, /Manifest defaults/);
  assert.match(block.textContent, /Read project-linked incidents/);
  const checks = Array.from(block.querySelectorAll('[data-grant-scope]'));
  assert.equal(checks.length, 2);
  assert.equal(checks.find((input) => input.value === 'incidents:read').checked, true);
  assert.equal(checks.find((input) => input.value === 'problems:read').checked, true);
  checks.find((input) => input.value === 'problems:read').checked = false;
  block.querySelector('[data-platform-action="save-grants"]').click();
  await waitFor(() => updates.length === 1);
  assert.equal(updates[0].appId, 'scope_crepe');
  assert.deepEqual(updates[0].payload, { grants: [{ app: 'tiny_tickets', scopes: ['incidents:read'] }] });
  await waitFor(() => document.querySelector('[data-grant-provider="tiny_tickets"][data-grant-app="scope_crepe"]')?.textContent.includes('Custom'));
  const auditRow = await waitFor(() => document.querySelector('[data-grant-audit-entry]'));
  assert.match(auditRow.textContent, /scope_crepe/);
  assert.match(document.querySelector('[data-grant-audit-entry]').textContent, /Dana Demo/);
  const auditTable = document.querySelector('#platform-grant-audit-title')?.closest('.tt-card')?.querySelector('table');
  assert.ok(auditTable?.classList.contains('tt-table'), 'grant audit table uses tt-table');
  assert.equal(auditTable.closest('.tt-card-body-flush'), null, 'grant audit table keeps card body padding');
});

test('Setup apps page creates, rotates and revokes service-principal client credentials', async () => {
  let credentials = [{
    id: 'appcred_1', clientId: 'appcred_1', app: 'scope_crepe', provider: 'tiny_tickets', providerLabel: 'Tiny Tickets',
    name: 'Existing sync worker', scopes: ['incidents:read'], serviceUserId: 'usr_svc', serviceUserName: 'Worker One',
    serviceUserEmail: 'worker.one@example.test', active: true, hasSecret: true, createdAt: '2026-12-19T08:00:00Z',
    rotatedAt: null, revokedAt: null, lastUsedAt: null,
  }];
  let nextId = 2;
  const createCalls = [];
  const rotateCalls = [];
  const revokeCalls = [];
  const overview = () => {
    const base = overviewPayload();
    base.apps[1].grants = [{
      app: 'tiny_tickets', provider: 'tiny_tickets', providerLabel: 'Tiny Tickets',
      requested: ['incidents:read', 'problems:read'], exposed: ['incidents:read', 'problems:read'],
      granted: ['incidents:read', 'problems:read'], explicit: true, source: 'explicit',
      scopes: ['incidents:read', 'problems:read'].map((id) => ({ id, label: id, description: '', available: true, granted: true })),
      updatedAt: '2026-12-19T09:00:00Z', updatedBy: 'usr_demo', updatedByName: 'Dana Demo',
    }];
    base.apps[1].credentials = credentials.map((row) => ({ ...row }));
    base.serviceAccounts = [{ id: 'usr_svc', name: 'Worker One', email: 'worker.one@example.test', roles: ['app:tiny_tickets:support_agent'] }];
    base.grantAudit = [];
    return base;
  };
  stubDataSource({
    getPlatformOverview: async () => overview(),
    getContext: async () => contextPayload(null),
    createPlatformAppCredential: async (appId, payload) => {
      createCalls.push({ appId, payload });
      const id = `appcred_${nextId++}`;
      const row = {
        id, clientId: id, app: appId, provider: payload.providerApp, providerLabel: 'Tiny Tickets',
        name: payload.name, scopes: payload.scopes, serviceUserId: payload.serviceUserId, serviceUserName: 'Worker One',
        serviceUserEmail: 'worker.one@example.test', active: true, hasSecret: true, createdAt: '2026-12-19T10:00:00Z',
        rotatedAt: null, revokedAt: null, lastUsedAt: null,
      };
      credentials = [row, ...credentials];
      return { credential: row, clientId: id, clientSecret: 'ttcred_created_secret', credentials: credentials.map((r) => ({ ...r })) };
    },
    rotatePlatformAppCredential: async (appId, credentialId) => {
      rotateCalls.push({ appId, credentialId });
      credentials = credentials.map((row) => row.id === credentialId ? { ...row, rotatedAt: '2026-12-19T10:05:00Z' } : row);
      return { credential: credentials.find((row) => row.id === credentialId), clientId: credentialId, clientSecret: 'ttcred_rotated_secret', credentials: credentials.map((r) => ({ ...r })) };
    },
    revokePlatformAppCredential: async (appId, credentialId) => {
      revokeCalls.push({ appId, credentialId });
      credentials = credentials.map((row) => row.id === credentialId ? { ...row, active: false, revokedAt: '2026-12-19T10:10:00Z' } : row);
      return { credential: credentials.find((row) => row.id === credentialId), credentials: credentials.map((r) => ({ ...r })) };
    },
  });
  await renderPlatformPage({ path: '/admin/apps', params: {}, query: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-app-credentials][data-credentials-app="scope_crepe"]'));
  assert.match(card.textContent, /Service-principal client credentials/);
  const existingRow = card.querySelector('[data-app-credential="appcred_1"]');
  assert.ok(existingRow, 'existing service credential listed');
  assert.match(existingRow.textContent, /Existing sync worker/);
  assert.match(existingRow.textContent, /Worker One/);
  assert.match(existingRow.textContent, /incidents:read/);
  assert.match(existingRow.textContent, /Active/);

  card.querySelector('[data-platform-action="new-app-credential"]').click();
  let modal = await waitFor(() => Array.from(document.querySelectorAll('.modal.show')).find((el) => el.querySelector('[data-save-app-credential]')));
  modal.querySelector('#credential-name').value = 'Nightly sync';
  modal.querySelector('#credential-service-user').value = 'usr_svc';
  const scopeChecks = Array.from(modal.querySelectorAll('[data-credential-scope]'));
  assert.equal(scopeChecks.length, 2);
  scopeChecks.find((input) => input.value === 'problems:read').checked = false;
  modal.querySelector('[data-save-app-credential]').click();
  await waitFor(() => createCalls.length === 1);
  assert.equal(createCalls[0].appId, 'scope_crepe');
  assert.deepEqual(createCalls[0].payload, { name: 'Nightly sync', providerApp: 'tiny_tickets', serviceUserId: 'usr_svc', scopes: ['incidents:read'] });
  const secretModal = await waitFor(() => Array.from(document.querySelectorAll('.modal.show')).find((el) => el.querySelector('#credential-client-secret')));
  assert.equal(secretModal.querySelector('#credential-client-id').value, 'appcred_2');
  assert.equal(secretModal.querySelector('#credential-client-secret').value, 'ttcred_created_secret');
  assert.match(secretModal.textContent, /shown only once/);
  await new Promise((resolve) => setTimeout(resolve, 100));
  window.bootstrap.Modal.getInstance(secretModal)?.hide();
  await waitFor(() => !Array.from(document.querySelectorAll('.modal.show')).some((el) => el.querySelector('#credential-client-secret')));
  await waitFor(() => document.querySelector('[data-app-credential="appcred_2"]'));

  const newRow = document.querySelector('[data-app-credential="appcred_2"]');
  newRow.querySelector('[data-platform-action="rotate-app-credential"]').click();
  await waitFor(() => rotateCalls.length === 1);
  assert.deepEqual(rotateCalls[0], { appId: 'scope_crepe', credentialId: 'appcred_2' });
  const rotatedModal = await waitFor(() => Array.from(document.querySelectorAll('.modal.show')).find((el) => el.querySelector('#credential-client-secret')?.value === 'ttcred_rotated_secret'));
  assert.equal(rotatedModal.querySelector('#credential-client-id').value, 'appcred_2');
  await new Promise((resolve) => setTimeout(resolve, 100));
  window.bootstrap.Modal.getInstance(rotatedModal)?.hide();
  await waitFor(() => !Array.from(document.querySelectorAll('.modal.show')).some((el) => el.querySelector('#credential-client-secret')));

  const afterRotate = await waitFor(() => document.querySelector('[data-app-credential="appcred_2"]'));
  afterRotate.querySelector('[data-platform-action="revoke-app-credential"]').click();
  await waitFor(() => revokeCalls.length === 1);
  assert.deepEqual(revokeCalls[0], { appId: 'scope_crepe', credentialId: 'appcred_2' });
  await waitFor(() => document.querySelector('[data-app-credential="appcred_2"]')?.textContent.includes('Revoked'));
  assert.equal(document.querySelector('[data-app-credential="appcred_2"] [data-platform-action="rotate-app-credential"]'), null, 'revoked credential hides rotate action');
});

test('Setup apps page creates actorless provider credentials and shows sanitized remote endpoints', async () => {
  const createCalls = [];
  let credentials = [];
  const overview = () => {
    const base = overviewPayload();
    base.apps[1].grants = [{
      app: 'tiny_tickets', provider: 'tiny_tickets', providerLabel: 'Tiny Tickets',
      requested: ['incidents:read', 'problems:read'], exposed: ['incidents:read', 'problems:read'],
      granted: ['incidents:read', 'problems:read'], explicit: true, source: 'explicit',
      scopes: ['incidents:read', 'problems:read'].map((id) => ({ id, label: id, description: '', available: true, granted: true })),
      updatedAt: '2026-12-19T09:00:00Z', updatedBy: 'usr_demo', updatedByName: 'Dana Demo',
    }];
    base.apps[1].credentials = credentials.map((row) => ({ ...row }));
    base.apps[1].providerEndpoints = [{
      id: 'pendpoint_1', app: 'scope_crepe', provider: 'tiny_tickets', baseUrl: 'https://provider.example',
      allowedHosts: ['provider.example'], requireHttps: true, verifyTls: true, timeoutSeconds: 5,
      maxResponseBytes: 32768, maxRetries: 2, hasCredentials: true, active: true,
    }];
    base.serviceAccounts = [];
    base.grantAudit = [];
    return base;
  };
  stubDataSource({
    getPlatformOverview: async () => overview(),
    getContext: async () => contextPayload(null),
    createPlatformAppCredential: async (appId, payload) => {
      createCalls.push({ appId, payload });
      const row = {
        id: 'appcred_actorless', clientId: 'appcred_actorless', app: appId, provider: payload.providerApp,
        providerLabel: 'Tiny Tickets', name: payload.name, scopes: payload.scopes, actorless: true,
        actorType: 'app', serviceUserId: null, serviceUserName: null, active: true, hasSecret: true,
        createdAt: '2026-12-19T10:00:00Z', rotatedAt: null, revokedAt: null, lastUsedAt: null,
      };
      credentials = [row];
      return { credential: row, clientId: 'appcred_actorless', clientSecret: 'ttcred_actorless_secret', credentials: credentials.map((r) => ({ ...r })) };
    },
  });
  await renderPlatformPage({ path: '/admin/apps', params: {}, query: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-app-credentials][data-credentials-app="scope_crepe"]'));
  const endpointBlock = document.querySelector('[data-app-provider-endpoints][data-endpoints-app="scope_crepe"]');
  assert.ok(endpointBlock, 'sanitized remote endpoints are rendered');
  assert.match(endpointBlock.textContent, /https:\/\/provider\.example/);
  assert.match(endpointBlock.textContent, /provider\.example/);
  assert.doesNotMatch(endpointBlock.textContent, /credentialsEncrypted|remote-secret/);
  card.querySelector('[data-platform-action="new-app-credential"]').click();
  const modal = await waitFor(() => Array.from(document.querySelectorAll('.modal.show')).find((el) => el.querySelector('[data-save-app-credential]')));
  modal.querySelector('#credential-name').value = 'Actorless sync';
  const actorless = modal.querySelector('[data-credential-actorless]');
  assert.ok(actorless, 'actorless checkbox rendered');
  actorless.checked = true;
  actorless.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
  assert.equal(modal.querySelector('#credential-service-user').disabled, true, 'service account selector disabled for actorless principal');
  modal.querySelector('[data-save-app-credential]').click();
  await waitFor(() => createCalls.length === 1);
  assert.deepEqual(createCalls[0].payload, { name: 'Actorless sync', providerApp: 'tiny_tickets', scopes: ['incidents:read', 'problems:read'], actorless: true });
  const secretModal = await waitFor(() => Array.from(document.querySelectorAll('.modal.show')).find((el) => el.querySelector('#credential-client-secret')));
  assert.match(secretModal.textContent, /Actorless provider principal/);
  window.bootstrap.Modal.getInstance(secretModal)?.hide();
});

test('personal main-app preference lives in the user menu and refreshes metadata', async () => {
  const options = [
    { id: 'tiny_tickets', label: 'Tiny Tickets', description: 'ITSM desk.', entryRoute: '/dashboard', railIcon: 'bi-ticket-perforated-fill', kind: 'core' },
    { id: 'scope_crepe', label: 'Scope Crepe', description: 'Project delivery workspace.', entryRoute: '/projects', railIcon: 'bi-kanban-fill', kind: 'app' },
  ];
  const mainFor = (current) => {
    const opt = options.find((o) => o.id === current);
    return { current: opt.id, entryRoute: opt.entryRoute, label: opt.label, options, preferenceStored: current !== 'tiny_tickets' };
  };
  let current = 'tiny_tickets';
  let saved = null;
  store.state.meta = baseMeta({ platform: { canAccessSetup: true, mainApp: mainFor(current) } });
  stubDataSource({
    setPlatformMainApp: async (appId) => { saved = appId; current = appId; return mainFor(current); },
    getContext: async () => ({
      user: store.state.user, tenant: store.state.tenant, permissions: ['*'],
      meta: baseMeta({ platform: { canAccessSetup: true, mainApp: mainFor(current) } }),
    }),
  });
  renderShell({ path: '/tickets', title: 'Incidents', subtitle: '', contentHtml: '' });
  const select = await waitFor(() => document.querySelector('#tt-user-main-app'));
  assert.equal(select.options.length, 2);
  assert.equal(select.value, 'tiny_tickets');
  renderShell({ path: '/admin/overview', title: 'Administration', subtitle: '', contentHtml: '' });
  assert.match(document.querySelector('.tt-sidebar-foot').textContent, /Administration/);
  assert.doesNotMatch(document.querySelector('.tt-sidebar-foot').textContent, /Main app:/);
  renderShell({ path: '/tickets', title: 'Incidents', subtitle: '', contentHtml: '' });
  const userSelect = document.querySelector('#tt-user-main-app');
  userSelect.value = 'scope_crepe';
  userSelect.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => saved === 'scope_crepe' && store.state.meta.platform.mainApp.current === 'scope_crepe');
  assert.equal(saved, 'scope_crepe');
  assert.equal(userSelect.value, 'scope_crepe');
  assert.equal(mainAppHash(store.state.meta), '#/projects');
  assert.equal(mainAppHash({}), '#/dashboard');
  assert.equal(document.querySelector('.tt-user-menu input[name="platform-main-app"]'), null, 'old main-app page controls are gone');
});

test('Setup auth page shows LDAP handler details only when permitted', async () => {
  const auth = {
    handler: 'ldap', handlerLabel: 'LDAP / Active Directory',
    session: 'PHP session cookie + CSRF token', apiTokens: 'Bearer API tokens (hashed at rest; service accounts supported)',
    availableHandlers: [{ id: 'local', label: 'Local accounts' }, { id: 'ldap', label: 'LDAP / Active Directory' }],
    directory: { configured: true, enabled: true, host: 'ldap.northwind.example', port: 636, encryption: 'ldaps', baseDn: 'DC=northwind,DC=example', userFilter: '(mail={login})', roleMappingsCount: 3, updatedAt: '2026-02-10T10:00:00Z' },
    canManageDirectory: true, canViewDirectoryDetails: true,
  };
  stubDataSource({ getPlatformOverview: async () => overviewPayload({ auth }) });
  await renderPlatformPage({ path: '/admin/auth', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.textContent.includes('ldap.northwind.example'));
  assert.match(body.textContent, /LDAP \/ Active Directory/);
  assert.match(body.textContent, /Directory configured/);
  assert.match(body.textContent, /Group -> role mappings/);
  assert.ok(body.querySelector('[data-platform-action="configure-directory"]'), 'directory config action available');
  assert.ok(body.querySelector('[data-platform-action="test-directory"]'), 'directory connection test available');
  assert.ok(body.querySelector('[data-platform-action="switch-backend-local"]'), 'switch to local backend available');
});

test('disabling Tiny Tickets hides its rail entry and falls back to Setup / another enabled app', () => {
  const meta = baseMeta({
    workspacePlugins: {
      available: {
        tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: false, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' },
        scope_crepe: { id: 'scope_crepe', label: 'Scope Crepe', brand: 'Scope Crepe', enabled: true, railIcon: 'bi-kanban-fill', railShortLabel: 'SC', entryRoute: '/projects' },
        doc_drawer: { id: 'doc_drawer', label: 'Doc Drawer', brand: 'Doc Drawer', enabled: false, railIcon: 'bi-journal-richtext', railShortLabel: 'DD', entryRoute: '/drawer' },
      },
      enabled: ['scope_crepe'], canManage: true,
    },
    platform: { mainApp: { current: 'platform', entryRoute: '/admin/overview', label: 'Administration', options: [], fallbackToSetup: true } },
  });
  store.state.meta = meta;
  renderShell({ path: '/admin/users', title: 'Users', subtitle: '', contentHtml: '' });
  const rail = document.querySelector('.tt-app-rail');
  assert.ok(rail, 'rail remains with Setup');
  assert.equal(rail.querySelector('a[href="#/dashboard"]'), null, 'disabled Tiny Tickets hidden from rail');
  assert.ok(rail.querySelector('a[href="#/projects"]'), 'enabled app remains');
  assert.ok(rail.querySelector('.tt-app-rail-setup.active') || rail.querySelector('.tt-app-rail-setup'), 'Setup sprocket remains');
  assert.match(document.querySelector('.tt-sidebar').textContent, /Administration/);
  assert.match(document.querySelector('.tt-sidebar-foot').textContent, /Administration/);
  assert.equal(mainAppHash(meta), '#/admin/overview');

  // With only Setup available and zero enabled apps, main app fallback opens Setup.
  meta.workspacePlugins.enabled = [];
  meta.workspacePlugins.available.scope_crepe.enabled = false;
  renderShell({ path: '/admin/overview', title: 'Administration', subtitle: '', contentHtml: '' });
  const emptyRail = document.querySelector('.tt-app-rail');
  assert.equal(emptyRail.querySelector('a[href="#/projects"]'), null);
  assert.equal(emptyRail.querySelector('a[href="#/dashboard"]'), null);
  assert.ok(emptyRail.querySelector('.tt-app-rail-setup.active'));
});

test('shared kernel administration pages use Setup shell even when Tiny Tickets is enabled', () => {
  store.state.meta = baseMeta();
  renderShell({ path: '/admin/users', title: 'Users & roles', subtitle: '', contentHtml: '' });
  assert.ok(document.querySelector('.tt-shell.is-setup-app'), 'kernel admin uses Setup shell');
  const rail = document.querySelector('.tt-app-rail');
  assert.ok(rail.querySelector('.tt-app-rail-setup.active'), 'Setup sprocket active for shared admin');
  assert.ok(rail.querySelector('a[href="#/dashboard"]'), 'enabled Tiny Tickets app still available in rail');
  const sidebar = document.querySelector('.tt-sidebar');
  assert.match(sidebar.textContent, /Tenant administration/);
  assert.ok(sidebar.querySelector('a[href="#/admin/users"].active'), 'Users & roles marked active');
  assert.match(document.querySelector('[data-context-brand]').textContent, /Administration/);
});

test('Setup auth page tests directory, switches tenant backend and handles local admin conversion modal', async () => {
  const auth = {
    handler: 'local', handlerLabel: 'Local accounts',
    session: 'PHP session cookie + CSRF token', apiTokens: 'Bearer API tokens (hashed at rest; service accounts supported)',
    availableHandlers: [{ id: 'local', label: 'Local accounts' }, { id: 'ldap', label: 'LDAP / Active Directory' }],
    directory: { configured: true, enabled: false, host: 'ldap.northwind.example', port: 389, encryption: 'starttls', baseDn: 'DC=northwind,DC=example', userFilter: '(mail={login})', roleMappingsCount: 1, updatedAt: '2026-02-10T10:00:00Z' },
    canManageDirectory: true, canViewDirectoryDetails: true,
  };
  const currentOverview = () => overviewPayload({ auth, permissions: { canManagePlugins: true, canManageDirectory: true, canChooseMainApp: true } });
  const switches = [];
  stubDataSource({
    getPlatformOverview: async () => currentOverview(),
    testTenantDirectory: async (tenantId) => { assert.equal(tenantId, 'ten_1'); return { ok: true, message: 'Connection successful; 1 directory entry visible at the base DN.' }; },
    switchTenantAuthBackend: async (tenantId, payload) => {
      assert.equal(tenantId, 'ten_1');
      switches.push(payload);
      if (payload.backend === 'ldap') {
        auth.handler = 'ldap'; auth.handlerLabel = 'LDAP / Active Directory'; auth.directory.enabled = true;
      } else {
        auth.handler = 'local'; auth.handlerLabel = 'Local accounts'; auth.directory.enabled = false;
      }
      return { backend: payload.backend };
    },
    listUsers: async () => ({ rows: [
      { id: 'usr_tessa', name: 'Tessa Admin', email: 'tessa@northwind.example', active: true, accountType: 'person', apiOnly: false, roles: ['core:tenant_administrator'] },
      { id: 'usr_rita', name: 'Rita Requester', email: 'rita@northwind.example', active: true, accountType: 'person', apiOnly: false, roles: ['app:tiny_tickets:service_requester'] },
      { id: 'usr_bot', name: 'Bot', email: 'bot@northwind.example', active: true, accountType: 'service', apiOnly: true, roles: ['core:tenant_administrator'] },
    ] }),
    getContext: async () => contextPayload(null),
  });
  await renderPlatformPage({ path: '/admin/auth', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-platform-action="switch-backend"]'));
  const testBtn = body.querySelector('[data-platform-action="test-directory"]');
  assert.ok(testBtn);
  testBtn.click();
  await waitFor(() => body.querySelector('[data-directory-test-result]')?.textContent.includes('Connection successful'));
  assert.ok(body.querySelector('[data-directory-test-result] .alert-success'));
  assert.ok(body.querySelector('[data-platform-action="configure-directory"]'));

  const switchBtn = body.querySelector('[data-platform-action="switch-backend"]');
  assert.equal(switchBtn.disabled, false);
  switchBtn.click();
  await waitFor(() => switches.length === 1);
  assert.deepEqual(switches[0], { backend: 'ldap' });
  await waitFor(() => document.querySelector('[data-platform-action="switch-backend-local"]'));
  assert.match(document.querySelector('[data-page-body]').textContent, /LDAP \/ Active Directory/);

  document.querySelector('[data-platform-action="switch-backend-local"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  const adminSelect = modal.querySelector('#auth-local-admin');
  assert.ok(adminSelect, 'local admin selector');
  assert.equal(adminSelect.options.length, 1, 'only active tenant administrators are offered');
  assert.equal(adminSelect.value, 'tessa@northwind.example');
  modal.querySelector('#auth-local-password').value = 'NewLocalPass!123';
  modal.querySelector('#auth-local-password-confirm').value = 'DifferentPass!123';
  modal.querySelector('[data-switch-local-save]').click();
  await waitFor(() => modal.querySelector('[data-switch-local-error]')?.textContent.includes('do not match'));
  assert.equal(switches.length, 1, 'mismatched confirmation does not call API');
  modal.querySelector('#auth-local-password-confirm').value = 'NewLocalPass!123';
  modal.querySelector('[data-switch-local-save]').click();
  await waitFor(() => switches.length === 2);
  assert.deepEqual(switches[1], { backend: 'local', adminEmail: 'tessa@northwind.example', adminPassword: 'NewLocalPass!123' });
  await waitFor(() => document.querySelector('[data-platform-action="switch-backend"]') && !document.querySelector('.modal.show'));
  assert.match(document.querySelector('[data-page-body]').textContent, /Switch to LDAP \/ AD sign-in/);
});

test('Setup auth page configures LDAP directory connection from the auth view', async () => {
  const directoryForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/directory.json', import.meta.url), 'utf8'));
  let directory = null;
  const savedCalls = [];
  const auth = {
    handler: 'local', handlerLabel: 'Local accounts',
    session: 'PHP session cookie + CSRF token', apiTokens: 'Bearer API tokens (hashed at rest; service accounts supported)',
    availableHandlers: [{ id: 'local', label: 'Local accounts' }, { id: 'ldap', label: 'LDAP / Active Directory' }],
    directory: null, canManageDirectory: true, canViewDirectoryDetails: true,
  };
  stubDataSource({
    getPlatformOverview: async () => overviewPayload({ auth, permissions: { canManagePlugins: true, canManageDirectory: true, canChooseMainApp: true } }),
    getTenantDirectory: async () => directory,
    getForm: async (name) => { assert.equal(name, 'directory'); return directoryForm; },
    saveTenantDirectory: async (tenantId, payload) => {
      assert.equal(tenantId, 'ten_1');
      savedCalls.push(payload);
      directory = { configured: true, enabled: Boolean(payload.enabled), host: payload.host, port: payload.port, encryption: payload.encryption, baseDn: payload.baseDn, userFilter: payload.userFilter, roleMappingsCount: 1, updatedAt: '2026-02-11T09:00:00Z' };
      auth.directory = directory;
      return directory;
    },
    getContext: async () => contextPayload(null),
  });
  await renderPlatformPage({ path: '/admin/auth', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-platform-action="configure-directory"]'));
  assert.equal(body.querySelector('[data-platform-action="switch-backend"]').disabled, true, 'LDAP switch disabled before configuration');
  body.querySelector('[data-platform-action="configure-directory"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="host"]'));
  assert.match(modal.querySelector('.modal-title').textContent, /LDAP \/ Active Directory - Northwind Test/);
  modal.querySelector('input[name="host"]').value = 'ldap.northwind.example';
  modal.querySelector('input[name="baseDn"]').value = 'DC=northwind,DC=example';
  modal.querySelector('input[name="bindPassword"]').value = 'BindSecret123!';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => savedCalls.length === 1);
  assert.equal(savedCalls[0].host, 'ldap.northwind.example');
  assert.equal(savedCalls[0].baseDn, 'DC=northwind,DC=example');
  assert.equal(savedCalls[0].bindPassword, 'BindSecret123!');
  await waitFor(() => document.querySelector('[data-platform-action="configure-directory"]')?.textContent.includes('Edit directory connection'));
  assert.ok(document.querySelector('[data-platform-action="test-directory"]'));
  assert.equal(document.querySelector('[data-platform-action="switch-backend"]').disabled, false);
});

test('Setup auth page hides backend and directory controls without core:admin.auth permission', async () => {
  const auth = {
    handler: 'ldap', handlerLabel: 'LDAP / Active Directory',
    session: 'PHP session cookie + CSRF token', apiTokens: 'Bearer API tokens (hashed at rest; service accounts supported)',
    availableHandlers: [{ id: 'local', label: 'Local accounts' }, { id: 'ldap', label: 'LDAP / Active Directory' }],
    directory: { configured: true, enabled: true, host: null, port: null, encryption: null, baseDn: null, userFilter: null, roleMappingsCount: null, updatedAt: '2026-02-10T10:00:00Z' },
    canManageDirectory: false, canViewDirectoryDetails: false,
  };
  stubDataSource({ getPlatformOverview: async () => overviewPayload({ auth, permissions: { canManagePlugins: false, canManageDirectory: false, canChooseMainApp: true }, access: { overview: true, setup_access: true, manage_plugins: false, manage_directory: false, manage_grants: false, manage_credentials: false, manage_roles: true, main_app: true } }) });
  await renderPlatformPage({ path: '/admin/auth', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.textContent.includes('LDAP / Active Directory'));
  assert.equal(body.querySelector('[data-platform-action="configure-directory"]'), null);
  assert.equal(body.querySelector('[data-platform-action="test-directory"]'), null);
  assert.equal(body.querySelector('[data-platform-action="switch-backend-local"]'), null);
  assert.equal(body.querySelector('[data-platform-action="switch-backend"]'), null);
  assert.ok(body.querySelector('a[href="#/admin/tenants"]'));
  assert.doesNotMatch(body.textContent, /ldap\.northwind/);
});


test('shared admin stays in Setup, TT sidebar drops duplicates and Setup overview has no self-link action', async () => {
  store.state.meta = baseMeta();
  renderShell({ path: '/tickets', title: 'Incidents', subtitle: '', contentHtml: '' });
  const ttSidebar = document.querySelector('.tt-sidebar');
  for (const path of ['/admin/users', '/admin/groups', '/admin/tenants', '/admin/mail', '/admin/notifications']) {
    assert.equal(ttSidebar.querySelector(`a[href="#${path}"]`), null, `${path} belongs to Setup shared administration`);
  }
  assert.equal(ttSidebar.querySelector('a[href^="#/admin"]'), null, 'TT sidebar contains no /admin links');
  assert.equal(ttSidebar.querySelector('a[href="#/data/routing"]'), null, 'moved routing screen is framework-projected, not a legacy module link');
  assert.equal(ttSidebar.querySelector('a[href="#/data/support-queues"]'), null, 'moved support-queue screen is framework-projected, not a legacy module link');
  assert.doesNotMatch(ttSidebar.textContent, /Support groups|Mail queues|Email log/);

  renderShell({ path: '/admin/overview', title: 'Administration', subtitle: '', contentHtml: '' });
  const setupSidebar = document.querySelector('.tt-sidebar');
  assert.equal(setupSidebar.querySelector('.tt-plugin-foot-links'), null, 'no Open main-app footer link in Setup sidebar');
  assert.equal(Array.from(setupSidebar.querySelectorAll('a')).some((a) => /^Open /.test(a.textContent.trim())), false);
  assert.ok(setupSidebar.querySelector('a[href="#/admin/users"]'));
  assert.ok(setupSidebar.querySelector('a[href="#/admin/mail"]'));

  stubDataSource({ getPlatformOverview: async () => overviewPayload() });
  await renderPlatformPage({ path: '/admin/overview', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.textContent.includes('Authentication handler'));
  assert.equal(document.querySelector('[data-page-actions] a[href="#/admin/overview"]'), null, 'no Administration overview self-link action');
  assert.equal(body.querySelector('.tt-plugin-foot-links'), null);
});

test('drawer sidebar roots use switcher dropdowns without redundant footer/all links and legacy project sidebar helpers are removed', async () => {
  const sidebar = await import('../../public/assets/js/ui/plugin-sidebar.js');
  assert.equal(sidebar.projectSidebarBodyHtml, undefined, 'legacy project sidebar helper removed');
  assert.equal(sidebar.renderProjectSidebar, undefined, 'legacy project sidebar renderer removed');
  assert.equal(sidebar.portfolioSidebarBodyHtml, undefined, 'legacy portfolio sidebar helper removed');
  assert.equal(sidebar.drawerSidebarBodyHtml, undefined, 'legacy drawer sidebar helper removed from plugin-sidebar');
  assert.equal(sidebar.renderDrawerSidebar, undefined, 'legacy drawer sidebar renderer removed from plugin-sidebar');
  assert.equal(sidebar.renderPortfolioSidebar, undefined, 'legacy portfolio sidebar renderer removed');
  const newSidebar = await import('../../public/assets/js/ui/drawer/sidebar.js');
  assert.equal(typeof newSidebar.drawerSidebarBodyHtml, 'function');
  assert.equal(typeof newSidebar.renderDrawerSidebar, 'function');
  const foot = pluginSidebarFootHtml({ id: 'doc_drawer', sidebarNote: 'Documentation workspace' });
  assert.equal(foot.includes('tt-plugin-foot-links'), false);
  assert.doesNotMatch(foot, /All projects|All drawers|Setup &/);

  const drawerHost = document.createElement('div');
  drawerHost.innerHTML = drawerSidebarBodyHtml({
    drawers: [
      { id: 'drw_1', key: 'DD', name: 'Runbooks', tree: [{ id: 'pg_1', type: 'page', title: 'Startup' }] },
      { id: 'drw_2', key: 'KB', name: 'Knowledge Base' },
    ],
    activeDrawerId: 'drw_1', activeNodeId: 'pg_1', view: 'space',
  });
  const drawerSwitcher = drawerHost.querySelector('[data-tree-root-switcher]');
  assert.ok(drawerSwitcher, 'drawer root switcher rendered');
  assert.ok(drawerSwitcher.querySelector('a[href="#/drawer/drawers/drw_1"].is-current'));
  assert.ok(drawerSwitcher.querySelector('a[href="#/drawer/drawers/drw_2"]'));
  assert.doesNotMatch(drawerHost.textContent, /All drawers/);
  assert.ok(drawerHost.querySelector('.tt-drawer-side-tree a[href="#/drawer/pages/pg_1"]'));
});

test('governance sidebar helpers moved out of plugin-sidebar and use app capabilities', async () => {
  const sidebar = await import('../../public/assets/js/ui/plugin-sidebar.js');
  assert.equal(sidebar.governanceSidebarBodyHtml, undefined, 'legacy governance sidebar helper removed from plugin-sidebar');
  assert.equal(sidebar.renderGovernanceSidebar, undefined, 'legacy governance sidebar renderer removed from plugin-sidebar');
  const newSidebar = await import('../../public/assets/js/ui/governance/sidebar.js');
  assert.equal(typeof newSidebar.governanceSidebarBodyHtml, 'function');
  assert.equal(typeof newSidebar.renderGovernanceSidebar, 'function');
  store.state.meta = baseMeta({ permissions: ['app:governance:view', 'app:governance:compliance.access'] });
  store.state.permissions = ['app:governance:view', 'app:governance:compliance.access'];
  const host = document.createElement('div');
  host.innerHTML = governanceSidebarBodyHtml({ active: 'compliance' });
  assert.ok(host.querySelector('[data-governance-sidebar] a[href="#/governance/compliance"].active'));
  assert.ok(host.querySelector('[data-governance-sidebar] a[href="#/governance/audit"]'), 'audit link visible for governance viewer');
  assert.equal(host.querySelector('[data-governance-sidebar] a[href="#/governance/privacy"]'), null, 'privacy link requires privacy manage capability');
  const shell = renderShell({ path: '/governance', title: 'Governance', subtitle: '', contentHtml: '<p>x</p>', pluginId: 'governance' });
  assert.equal(sidebar.hydratePluginSidebar(shell, '/governance', 'governance'), false, 'legacy governance sidebar branch removed');
});

test('Administration sprocket is hidden for non-admin users', () => {
  store.state.permissions = ['app:tiny_tickets:tickets.create', 'tickets.viewOwn'];
  store.state.meta = baseMeta({
    platform: {
      canAccessSetup: false,
      mainApp: {
        current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets',
        options: [{ id: 'tiny_tickets', label: 'Tiny Tickets', entryRoute: '/dashboard', kind: 'core' }],
      },
    },
  });
  renderShell({ path: '/tickets', title: 'Incidents', subtitle: '', contentHtml: '' });
  let rail = document.querySelector('.tt-app-rail');
  assert.equal(rail.querySelector('.tt-app-rail-setup'), null, 'non-admin does not see Setup sprocket');
  assert.ok(rail.querySelector('a[href="#/dashboard"]'), 'Tiny Tickets remains accessible');
  assert.ok(rail.querySelector('a[href="#/projects"]'), 'enabled workspace app remains accessible');
  assert.equal(document.querySelector('.tt-sidebar a[href="#/admin/users"]'), null);

  // With every app disabled the Setup fallback remains reachable.
  const meta = store.state.meta;
  meta.workspacePlugins.enabled = [];
  meta.workspacePlugins.available.scope_crepe.enabled = false;
  meta.workspacePlugins.available.tiny_tickets = { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: false, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' };
  meta.platform.mainApp = { current: 'platform', entryRoute: '/admin/overview', label: 'Administration', options: [], fallbackToSetup: true };
  renderShell({ path: '/admin/overview', title: 'Administration', subtitle: '', contentHtml: '' });
  rail = document.querySelector('.tt-app-rail');
  assert.equal(rail.querySelector('.tt-app-rail-setup'), null, 'non-admin never sees Administration sprocket');
  assert.equal(rail.querySelector('a[href="#/projects"]'), null);
});


test('Authentication page edits AD group to role mappings for the current tenant', async () => {
  store.state.meta = baseMeta({ roles: [
    { id: 'app:tiny_tickets:incident_coordinator', label: 'Incident Coordinator' },
    { id: 'app:tiny_tickets:change_manager', label: 'Change Manager' },
  ] });
  const auth = {
    handler: 'ldap', handlerLabel: 'LDAP / Active Directory',
    session: 'PHP session cookie + CSRF token', apiTokens: 'Bearer API tokens (hashed at rest; service accounts supported)',
    availableHandlers: [{ id: 'local', label: 'Local accounts' }, { id: 'ldap', label: 'LDAP / Active Directory' }],
    directory: { configured: true, enabled: true, host: 'ldap.example', port: 389, encryption: 'starttls', baseDn: 'dc=northwind,dc=example', userFilter: '(mail={login})', roleMappingsCount: 1, updatedAt: '2026-02-10T10:00:00Z' },
    canManageDirectory: true, canViewDirectoryDetails: true,
  };
  const saves = [];
  stubDataSource({
    getPlatformOverview: async () => overviewPayload({ auth, tenant: { id: 'ten_1', name: 'Northwind Test', slug: 'northwind-test' }, permissions: { canAccessSetup: true, canManagePlugins: true, canManageDirectory: true, canChooseMainApp: true } }),
    getTenantDirectory: async (tenantId) => ({
      id: 'dir_1', tenantId, enabled: true, host: 'ldap.example', port: 389, baseDn: 'dc=northwind,dc=example',
      groupAttribute: 'memberOf', defaultRole: 'app:tiny_tickets:service_requester',
      roleMappings: [{ group: 'TinyTickets-Agents', role: 'app:tiny_tickets:incident_coordinator' }],
    }),
    saveTenantDirectoryRoleMappings: async (tenantId, mappings) => { saves.push({ tenantId, mappings }); return { roleMappings: mappings }; },
  });
  await renderPlatformPage({ path: '/admin/auth', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-platform-action="role-mappings"]'));
  body.querySelector('[data-platform-action="role-mappings"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /AD group -> role mappings - Northwind Test/);
  const firstGroup = modal.querySelector('[data-mapping-row] [data-map-group]');
  const firstRole = modal.querySelector('[data-mapping-row] [data-map-role]');
  assert.equal(firstGroup.value, 'TinyTickets-Agents');
  await waitFor(() => firstRole.value === 'app:tiny_tickets:incident_coordinator');
  assert.ok(Array.from(firstRole.options).every((o) => !['core:master_administrator', 'core:platform_administrator', 'core:tenant_administrator'].includes(o.value)));
  modal.querySelector('[data-add-mapping]').click();
  const rows = modal.querySelectorAll('[data-mapping-row]');
  rows[1].querySelector('[data-map-group]').value = 'CN=TinyTickets-ChangeManagers,OU=Groups';
  rows[1].querySelector('[data-map-role]').value = 'app:tiny_tickets:change_manager';
  modal.querySelector('[data-save-mappings]').click();
  await waitFor(() => saves.length === 1);
  assert.equal(saves[0].tenantId, 'ten_1');
  assert.deepEqual(saves[0].mappings, [
    { group: 'TinyTickets-Agents', role: 'app:tiny_tickets:incident_coordinator' },
    { group: 'CN=TinyTickets-ChangeManagers,OU=Groups', role: 'app:tiny_tickets:change_manager' },
  ]);
});

test('Setup apps page manages connected installations, bootstrap secrets, handshakes, rotation and deletion', async () => {
  let peers = [];
  const calls = [];
  const currentOverview = () => {
    const base = overviewPayload();
    base.permissions = { ...base.permissions, canManageFederation: true };
    base.federationIdentity = { id: 'inst_local_test', name: 'Tiny Tickets', version: '1.9.0' };
    base.federationPeers = peers.map((peer) => ({ ...peer }));
    base.grantAudit = [];
    return base;
  };
  stubDataSource({
    getPlatformOverview: async () => currentOverview(),
    getContext: async () => contextPayload(null),
    createFederationPeer: async (payload) => {
      calls.push({ action: 'create', payload });
      peers = [{
        id: 'peer_1', name: payload.name, installId: payload.installId, baseUrl: payload.baseUrl,
        direction: payload.direction, callingApp: payload.callingApp, providerApp: payload.providerApp,
        allowedScopes: payload.allowedScopes, apiVersion: 'v1', authMode: 'client_credentials',
        remoteTenantId: payload.remoteTenantId || null, remoteTenantSlug: payload.remoteTenantSlug || null,
        active: true, hasCredentials: false, trustBound: true, credentialRef: 'appcred_new',
        lastHealth: {}, lastCall: [],
      }];
      return { peer: peers[0], peers: peers.map((p) => ({ ...p })), bootstrapCredential: { clientId: 'appcred_new', clientSecret: 'ttcred_bootstrap_once' } };
    },
    handshakeFederationPeer: async (peerId) => {
      calls.push({ action: 'handshake', peerId });
      peers = peers.map((peer) => peer.id === peerId ? { ...peer, lastHealth: { status: 'ok', at: '2026-12-26T10:00:00Z' }, lastCall: { operation: 'handshake', outcome: 'ok', at: '2026-12-26T10:00:00Z' } } : peer);
      return { peer: peers[0], compatible: true };
    },
    updateFederationPeer: async (peerId, payload) => {
      calls.push({ action: 'update', peerId, payload });
      peers = peers.map((peer) => peer.id === peerId ? { ...peer, active: payload.active } : peer);
      return { peer: peers[0], peers: peers.map((p) => ({ ...p })) };
    },
    rotateFederationPeerCredential: async (peerId, payload) => {
      calls.push({ action: 'rotate', peerId, payload });
      peers = peers.map((peer) => peer.id === peerId ? { ...peer, rotatedAt: '2026-12-26T10:05:00Z' } : peer);
      return { peer: peers[0], peers: peers.map((p) => ({ ...p })), bootstrapCredential: { clientId: 'appcred_new', clientSecret: 'ttcred_rotated_once' } };
    },
    deleteFederationPeer: async (peerId) => {
      calls.push({ action: 'delete', peerId });
      peers = peers.filter((peer) => peer.id !== peerId);
      return { deleted: true, id: peerId, peers: [] };
    },
  });
  await renderPlatformPage({ path: '/admin/apps', params: {}, query: {}, isCurrent: () => true });
  const section = await waitFor(() => document.querySelector('[data-federation-peers]'));
  assert.match(section.textContent, /Connected installations/);
  assert.match(section.querySelector('[data-federation-identity]').textContent, /inst_local_test/);
  assert.match(section.textContent, /No connected installations yet/);

  section.querySelector('[data-platform-action="new-federation-peer"]').click();
  const modal = await waitFor(() => Array.from(document.querySelectorAll('.modal.show')).find((el) => el.querySelector('[data-save-federation-peer]')));
  modal.querySelector('#federation-peer-name').value = 'Scope Remote';
  modal.querySelector('#federation-peer-install').value = 'inst_remote_test';
  modal.querySelector('#federation-peer-base-url').value = 'https://scope.test';
  const direction = modal.querySelector('#federation-peer-direction');
  direction.value = 'inbound';
  direction.dispatchEvent(new dom.window.Event('change', { bubbles: true }));
  assert.equal(modal.querySelector('[data-federation-outbound-fields]').classList.contains('d-none'), true);
  assert.equal(modal.querySelector('[data-federation-inbound-fields]').classList.contains('d-none'), false);
  assert.equal(modal.querySelector('#federation-peer-bootstrap').checked, true);
  const scopeBoxes = Array.from(modal.querySelectorAll('[data-peer-scope]'));
  assert.ok(scopeBoxes.length >= 1, 'scope checkboxes come from provider manifest metadata');
  modal.querySelector('[data-save-federation-peer]').click();
  await waitFor(() => calls.length === 1);
  assert.equal(calls[0].payload.name, 'Scope Remote');
  assert.equal(calls[0].payload.direction, 'inbound');
  assert.equal(calls[0].payload.bootstrap, true);
  assert.equal(calls[0].payload.callingApp, 'scope_crepe');
  assert.equal(calls[0].payload.providerApp, 'tiny_tickets');
  assert.deepEqual(calls[0].payload.allowedScopes, scopeBoxes.map((input) => input.value));
  const secretModal = await waitFor(() => Array.from(document.querySelectorAll('.modal.show')).find((el) => el.querySelector('#peer-bootstrap-client-secret')));
  assert.equal(secretModal.querySelector('#peer-bootstrap-client-id').value, 'appcred_new');
  assert.equal(secretModal.querySelector('#peer-bootstrap-client-secret').value, 'ttcred_bootstrap_once');
  assert.match(secretModal.textContent, /shown only once/);
  await new Promise((resolve) => setTimeout(resolve, 100));
  window.bootstrap.Modal.getInstance(secretModal)?.hide();
  await waitFor(() => !Array.from(document.querySelectorAll('.modal.show')).some((el) => el.querySelector('#peer-bootstrap-client-secret')));
  const row = await waitFor(() => document.querySelector('[data-federation-peer="peer_1"]'));
  assert.match(row.textContent, /Scope Remote/);
  assert.match(row.textContent, /Inbound trust/);
  assert.match(row.textContent, /trust credential bound/);

  row.querySelector('[data-platform-action="handshake-federation-peer"]').click();
  await waitFor(() => calls.some((call) => call.action === 'handshake'));
  await waitFor(() => document.querySelector('[data-federation-peer="peer_1"]')?.textContent.includes('ok'));

  document.querySelector('[data-federation-peer="peer_1"] [data-platform-action="toggle-federation-peer"]').click();
  await waitFor(() => calls.some((call) => call.action === 'update'));
  await waitFor(() => document.querySelector('[data-federation-peer="peer_1"]')?.getAttribute('data-peer-active') === '0');
  assert.match(document.querySelector('[data-federation-peer="peer_1"] [data-platform-action="toggle-federation-peer"]').textContent, /Enable/);
  assert.equal(document.querySelector('[data-federation-peer="peer_1"] [data-platform-action="rotate-federation-peer"]'), null, 'disabled peer hides rotate until enabled');
  document.querySelector('[data-federation-peer="peer_1"] [data-platform-action="toggle-federation-peer"]').click();
  await waitFor(() => document.querySelector('[data-federation-peer="peer_1"]')?.getAttribute('data-peer-active') === '1');

  document.querySelector('[data-federation-peer="peer_1"] [data-platform-action="rotate-federation-peer"]').click();
  await waitFor(() => calls.some((call) => call.action === 'rotate'));
  const rotatedModal = await waitFor(() => Array.from(document.querySelectorAll('.modal.show')).find((el) => el.querySelector('#peer-bootstrap-client-secret')?.value === 'ttcred_rotated_once'));
  await new Promise((resolve) => setTimeout(resolve, 100));
  window.bootstrap.Modal.getInstance(rotatedModal)?.hide();
  await waitFor(() => !Array.from(document.querySelectorAll('.modal.show')).some((el) => el.querySelector('#peer-bootstrap-client-secret')));

  document.querySelector('[data-federation-peer="peer_1"] [data-platform-action="delete-federation-peer"]').click();
  const confirm = await waitFor(() => Array.from(document.querySelectorAll('.modal.show')).find((el) => el.querySelector('[data-confirm]')));
  confirm.querySelector('[data-confirm]').click();
  await waitFor(() => calls.some((call) => call.action === 'delete'));
  await waitFor(() => document.querySelector('[data-federation-peers]')?.textContent.includes('No connected installations yet'));
});
