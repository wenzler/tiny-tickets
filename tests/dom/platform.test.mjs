import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { mainAppHash } = await import('../../public/assets/js/core/main-app.js');
const { renderPlatformPage } = await import('../../public/assets/js/pages/platform.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');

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
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('app rail always includes Tiny Tickets core app, enabled plugins and Setup sprocket; Setup sidebar and overview render', async () => {
  stubDataSource({ getPlatformOverview: async () => overviewPayload() });
  await renderPlatformPage({ path: '/platform', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.textContent.includes('Authentication handler'));

  const rail = document.querySelector('.tt-app-rail');
  assert.ok(rail, 'rail always rendered');
  assert.ok(rail.querySelector('a[href="#/dashboard"]'), 'Tiny Tickets app rail entry');
  assert.ok(rail.querySelector('a[href="#/projects"]'), 'enabled plugin rail entry');
  assert.equal(rail.querySelector('a[href="#/drawer"]'), null, 'disabled plugin hidden from rail');
  const setup = rail.querySelector('.tt-app-rail-setup');
  assert.ok(setup && setup.getAttribute('href') === '#/platform', 'sprocket Setup entry');
  assert.ok(setup.querySelector('.bi-gear-wide-connected'), 'sprocket icon');
  assert.ok(setup.classList.contains('active'));
  assert.match(document.querySelector('.tt-sidebar').textContent, /Setup/);
  assert.match(document.querySelector('.tt-sidebar').textContent, /Authentication/);
  assert.match(document.querySelector('.tt-sidebar').textContent, /Apps & plugins/);
  assert.match(document.querySelector('.tt-sidebar').textContent, /Main app/);
  assert.match(document.querySelector('[data-context-brand]').textContent, /Setup/);
  assert.match(body.textContent, /Local accounts/);
  assert.match(body.textContent, /Apps & plugins/);
  assert.match(body.textContent, /sqlite/);
  assert.match(body.textContent, /Shared administration & mail/);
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
  await renderPlatformPage({ path: '/platform/apps', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-plugin-id="doc_drawer"]'));
  assert.match(body.textContent, /Built-in app/);
  assert.match(body.textContent, /incidents:read/);
  assert.match(body.textContent, /Requested cross-app grants/);
  assert.match(body.textContent, /requested.*grants/i);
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

test('Setup main app page saves preference and refreshes metadata/rail footer', async () => {
  const saved = [];
  let current = 'tiny_tickets';
  const selectedOverview = () => {
    const base = overviewPayload();
    const opt = base.mainApp.options.find((o) => o.id === current);
    base.mainApp.current = opt.id;
    base.mainApp.label = opt.label;
    base.mainApp.entryRoute = opt.entryRoute;
    base.mainApp.preferenceStored = current !== 'tiny_tickets';
    base.platform = { mainApp: base.mainApp };
    return base;
  };
  stubDataSource({
    getPlatformOverview: async () => {
      const o = selectedOverview();
      delete o.platform;
      return o;
    },
    setPlatformMainApp: async (appId) => { saved.push(appId); current = appId; return selectedOverview().mainApp; },
    getContext: async () => {
      const base = selectedOverview();
      const meta = baseMeta({ platform: { mainApp: base.mainApp } });
      return { user: store.state.user, tenant: store.state.tenant, permissions: ['*'], meta };
    },
  });
  await renderPlatformPage({ path: '/platform/main-app', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('input[name="platform-main-app"]'));
  const radios = body.querySelectorAll('input[name="platform-main-app"]');
  assert.equal(radios.length, 2);
  body.querySelector('input[name="platform-main-app"][value="scope_crepe"]').checked = true;
  body.querySelector('[data-platform-action="save-main-app"]').click();
  await waitFor(() => saved.length === 1);
  assert.equal(saved[0], 'scope_crepe');
  const foot = await waitFor(() => {
    const el = document.querySelector('.tt-sidebar-foot');
    if (!el || !/Main app: Scope Crepe/.test(el.textContent)) throw new Error('waiting for refreshed sidebar');
    return el;
  });
  assert.match(foot.textContent, /Main app: Scope Crepe/);
  const refreshedBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => refreshedBody.querySelector('input[value="scope_crepe"]')?.checked && refreshedBody.textContent.includes('Current main app'));
  assert.equal(mainAppHash(store.state.meta), '#/projects');
  assert.equal(mainAppHash({}), '#/dashboard');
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
  await renderPlatformPage({ path: '/platform/auth', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.textContent.includes('ldap.northwind.example'));
  assert.match(body.textContent, /LDAP \/ Active Directory/);
  assert.match(body.textContent, /Directory configured/);
  assert.match(body.textContent, /Group → role mappings/);
  assert.ok(body.querySelector('a[href="#/admin/tenants"]'));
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
    platform: { mainApp: { current: 'platform', entryRoute: '/platform', label: 'Setup', options: [], fallbackToSetup: true } },
  });
  store.state.meta = meta;
  renderShell({ path: '/admin/users', title: 'Users', subtitle: '', contentHtml: '' });
  const rail = document.querySelector('.tt-app-rail');
  assert.ok(rail, 'rail remains with Setup');
  assert.equal(rail.querySelector('a[href="#/dashboard"]'), null, 'disabled Tiny Tickets hidden from rail');
  assert.ok(rail.querySelector('a[href="#/projects"]'), 'enabled app remains');
  assert.ok(rail.querySelector('.tt-app-rail-setup.active') || rail.querySelector('.tt-app-rail-setup'), 'Setup sprocket remains');
  assert.match(document.querySelector('.tt-sidebar').textContent, /Setup/);
  assert.match(document.querySelector('.tt-sidebar-foot').textContent, /Main app: Setup/);
  assert.equal(mainAppHash(meta), '#/platform');

  // With only Setup available and zero enabled apps, main app fallback opens Setup.
  meta.workspacePlugins.enabled = [];
  meta.workspacePlugins.available.scope_crepe.enabled = false;
  renderShell({ path: '/platform', title: 'Setup', subtitle: '', contentHtml: '' });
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
  assert.match(sidebar.textContent, /Shared administration/);
  assert.ok(sidebar.querySelector('a[href="#/admin/users"].active'), 'Users & roles marked active');
  assert.match(document.querySelector('[data-context-brand]').textContent, /Setup/);
});
