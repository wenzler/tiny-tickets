import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');
const { renderPlatformPage } = await import('../../public/assets/js/pages/platform.js');
const { renderCategoriesPage } = await import('../../public/assets/js/pages/categories.js');
const { renderReportsPage } = await import('../../public/assets/js/ui/tiny-tickets/reports.js');
const { renderServicesPage } = await import('../../public/assets/js/ui/tiny-tickets/services.js');
const { renderKpiReportPage } = await import('../../public/assets/js/ui/tiny-tickets/report-kpis.js');
const { renderServiceRequestsPage } = await import('../../public/assets/js/ui/tiny-tickets/service-requests.js');
const { renderForbiddenPage } = await import('../../public/assets/js/pages/not-found.js');
const { renderI18nPage } = await import('../../public/assets/js/pages/i18n.js');
const { NAV_SECTIONS, resolveActiveNavItem } = await import('../../public/assets/js/config/navigation.js');
const dataListForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/data_list_item.json', import.meta.url), 'utf8'));

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function baseMeta(overrides = {}) {
  return {
    app: { name: 'Tiny Tickets', version: '1.9.0' },
    workspacePlugins: {
      available: {
        tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: true, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' },
        scope_crepe: { id: 'scope_crepe', label: 'Scope Crepe', enabled: true, railIcon: 'bi-kanban-fill', railShortLabel: 'SC', entryRoute: '/projects' },
        doc_drawer: { id: 'doc_drawer', label: 'Doc Drawer', enabled: false, railIcon: 'bi-journal-richtext', railShortLabel: 'DD', entryRoute: '/drawer' },
      }, enabled: ['tiny_tickets', 'scope_crepe'], canManage: true,
    },
    platform: {
      canAccessSetup: true,
      mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] },
      adminSections: [
        { id: 'notification_settings', app: 'tiny_tickets', group: 'Messaging', label: 'Notification bindings', icon: 'bi-envelope-at-fill', href: '/admin/notification-settings', permissions: ['core:admin.notifications', 'core:admin.mail', 'core:admin.tenant'] },
      ],
    },
    roles: [],
    groups: [{ id: 'grp_1', name: 'Service Desk', code: 'SERVICE-DESK', active: true }],
    assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
    ...overrides,
  };
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC' };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('legacy Tiny Tickets admin sidebar retains only unported Data entries while framework projection owns service desk navigation', () => {
  store.state.permissions = ['*'];
  store.state.meta = baseMeta();
  renderShell({ path: '/data', title: 'Data', subtitle: '', contentHtml: '' });
  const sidebar = document.querySelector('.tt-sidebar');
  const labels = Array.from(sidebar.querySelectorAll('.tt-nav-label')).map((el) => el.textContent.trim());
  assert.deepEqual(labels, ['Data']);
  assert.equal(sidebar.querySelector('a[href="#/privacy"]'), null, 'privacy is not a sidebar/trust section');
  assert.ok(document.querySelector('.tt-user-menu a[href="#/privacy"]'), 'privacy remains available from the user dropdown in every app shell');
  assert.equal(sidebar.querySelector('.tt-sidebar-nav a[href="#/dashboard"]'), null, 'Dashboard moved to framework projection');
  assert.equal(sidebar.querySelector('a[href="#/configuration"]'), null, 'Configuration items moved to framework projection');
  assert.equal(sidebar.querySelector('a[href="#/dcim"]'), null, 'DCIM moved to framework projection');
  assert.equal(sidebar.querySelector('a[href="#/changes"]'), null, 'Changes moved to framework projection');
  assert.equal(sidebar.querySelector('a[href="#/reports"]'), null, 'Reports moved to framework projection');
  assert.equal(sidebar.querySelector('a[href="#/my-cis"]'), null, 'My CIs is a filter, not a top-level nav item');
  assert.equal(sidebar.querySelector('a[href="#/projects"]'), null, 'Scope Crepe Projects does not leak into Tiny Tickets');
  assert.equal(sidebar.querySelector('a[href^="#/admin"]'), null, 'no Administration links in Tiny Tickets sidebar');
  assert.equal(sidebar.querySelector('a[href="#/operations"]'), null, 'Operations moved into Reports');
  assert.equal(sidebar.querySelector('a[href="#/improvement"]'), null, 'Improvement moved into Reports');
  assert.equal(sidebar.querySelector('a[href="#/data/routing"]'), null, 'routing screen moved to framework projection');
  assert.equal(sidebar.querySelector('a[href="#/data/support-queues"]'), null, 'support-queue screen moved to framework projection');
  assert.ok(sidebar.querySelector('a[href="#/data/groups"]'));
});

test('shared nav resolver activates exactly the most specific sidebar item for Data and nested routes', () => {
  store.state.permissions = ['*'];
  const cases = [
    ['/data', '#/data'],
    ['/data/groups', '#/data/groups'],
  ];
  for (const [path, expectedHref] of cases) {
    renderShell({ path, title: 'Test', subtitle: '', contentHtml: '' });
    const active = Array.from(document.querySelectorAll('.tt-sidebar .tt-nav-link.active'));
    assert.equal(active.length, 1, `${path} has exactly one active nav item`);
    assert.equal(active[0].getAttribute('href'), expectedHref, `${path} activates ${expectedHref}`);
    assert.equal(active[0].getAttribute('aria-current'), 'page');
  }
  for (const path of ['/changes/abc123', '/change-templates', '/change-calendar']) {
    renderShell({ path, title: 'Test', subtitle: '', contentHtml: '' });
    assert.equal(document.querySelectorAll('.tt-sidebar .tt-nav-link.active').length, 0, `${path} is owned by the framework projection navigation`);
  }
  renderShell({ path: '/data/groups', title: 'Teams', subtitle: '', contentHtml: '' });
  assert.equal(document.querySelector('.tt-sidebar a[href="#/data"]').classList.contains('active'), false, '/data is not active on nested route');
  renderShell({ path: '/unrelated/path', title: 'None', subtitle: '', contentHtml: '' });
  assert.equal(document.querySelectorAll('.tt-sidebar .tt-nav-link.active').length, 0, 'unrelated path has no active nav item');
});

test('shared nav resolver selects by exact then most-specific prefix and keeps one active per section', () => {
  const items = [
    { id: 'data', route: '/data', match: '/data' },
    { id: 'routing', route: '/data/routing', match: '/data/routing' },
    { id: 'queues', route: '/data/routing/queues', match: '/data/routing/queues' },
    { id: 'tickets', route: '/tickets', match: '/tickets' },
  ];
  assert.equal(resolveActiveNavItem(items, '/data').id, 'data');
  assert.equal(resolveActiveNavItem(items, '/data/routing').id, 'routing');
  assert.equal(resolveActiveNavItem(items, '/data/routing/queues').id, 'queues');
  assert.equal(resolveActiveNavItem(items, '/data/routing/queues/42').id, 'queues');
  assert.equal(resolveActiveNavItem(items, '/tickets/42').id, 'tickets');
  assert.equal(resolveActiveNavItem(items, '/elsewhere'), null);
  store.state.permissions = ['*'];
  const paths = new Set();
  for (const section of NAV_SECTIONS) {
    for (const item of section.items) {
      paths.add(item.route);
      paths.add(item.route + '/detail-id');
      for (const alias of item.matchAliases || []) paths.add(alias);
    }
  }
  for (const path of paths) {
    renderShell({ path, title: 'Nav regression', subtitle: '', contentHtml: '' });
    const sections = Array.from(document.querySelectorAll('.tt-sidebar .tt-nav-section'));
    for (const section of sections) {
      const activeCount = section.querySelectorAll('.tt-nav-link.active').length;
      assert.ok(activeCount <= 1, `${path} has at most one active item in section ${section.querySelector('.tt-nav-label')?.textContent}`);
    }
  }
});

test('Reports navigation moved to the framework projection and remains gated by reports.view', () => {
  store.state.permissions = ['app:tiny_tickets:tickets.create'];
  renderShell({ path: '/dashboard', title: 'Dashboard', subtitle: '', contentHtml: '' });
  assert.equal(document.querySelector('.tt-sidebar a[href="#/reports"]'), null);
  store.state.permissions = ['app:tiny_tickets:reports.view'];
  renderShell({ path: '/dashboard', title: 'Dashboard', subtitle: '', contentHtml: '' });
  assert.equal(document.querySelector('.tt-sidebar a[href="#/reports"]'), null, 'legacy sidebar no longer duplicates ported Reports navigation');
  const reportsEntry = NAV_SECTIONS.flatMap((section) => section.items).find((item) => item.route === '/reports');
  assert.equal(reportsEntry, undefined, 'ported Reports nav entry is generated from the AppModel projection');
});

test('Administration shell groups Messaging and orders reports under reports.view', async () => {
  const overview = {
    tenant: { id: 'ten_1', name: 'Northwind Demo' },
    apps: [], enabledApps: [],
    auth: { handler: 'local', handlerLabel: 'Local accounts', session: 'cookie', apiTokens: 'tokens', availableHandlers: [], directory: null, canManageDirectory: true, canViewDirectoryDetails: true },
    mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] },
    storage: { driver: 'json', transactions: false, multiWriter: false, tenantScopedTree: true },
    sharedAdmin: [
      { id: 'users', label: 'Users & roles', description: 'Users', href: '/admin/users', icon: 'bi-people-fill' },
      { id: 'mail', label: 'Mail accounts & delivery agents', description: 'Mail', href: '/admin/mail', icon: 'bi-envelope-arrow-up-fill' },
      { id: 'notification_settings', label: 'Notification bindings', description: 'Bindings', href: '/admin/notification-settings', icon: 'bi-envelope-at-fill' },
    ],
    permissions: { canAccessSetup: true, canManagePlugins: true, canManageDirectory: true, canChooseMainApp: true },
  };
  stubDataSource({ getPlatformOverview: async () => overview });
  await renderPlatformPage({ path: '/admin/overview', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.textContent.includes('Authentication handler'));
  const sidebar = document.querySelector('.tt-sidebar');
  assert.match(sidebar.textContent, /Administration/);
  assert.match(sidebar.textContent, /Tenant administration/);
  assert.match(sidebar.textContent, /Messaging/);
  const bindings = sidebar.querySelector('a[href="#/admin/notification-settings"]');
  assert.ok(bindings, 'Notification bindings live under Messaging');
  assert.ok(bindings.querySelector('.bi-envelope-at-fill'), 'existing Bootstrap icon is used');
  assert.equal(sidebar.querySelector('.bi-envelope-gear'), null, 'missing icon class not used');
  assert.equal(sidebar.querySelector('a[href="#/admin/groups"]'), null, 'teams/groups moved to Data management');
});

test('Administration shell blends app-contributed admin sections and filters them by permission', () => {
  const meta = baseMeta({
    platform: {
      canAccessSetup: true,
      mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] },
      adminSections: [
        { id: 'sale_sail_mail', app: 'sale_sail', group: 'Messaging', label: 'Sale Sail mail', icon: 'bi-envelope-paper', href: '/admin/sale-sail/mail', permissions: ['app:sale_sail:mail.manage'] },
        { id: 'app_setup', app: 'scope_crepe', group: 'Project tools', label: 'Project setup', icon: 'bi-kanban', href: '/admin/projects', permissions: ['core:admin.tenant'] },
      ],
    },
  });
  store.state.meta = meta;
  store.state.permissions = ['app:sale_sail:mail.manage'];
  renderShell({ path: '/admin/sale-sail/mail', title: 'Sale Sail mail', subtitle: '', contentHtml: '' });
  const sidebar = document.querySelector('.tt-sidebar');
  const messagingLinks = sidebar.querySelector('[data-admin-section="Messaging"]');
  assert.ok(messagingLinks, 'contributed section blends into the existing Messaging group');
  const saleSailLink = sidebar.querySelector('a[href="#/admin/sale-sail/mail"]');
  assert.ok(saleSailLink, 'app admin section link is rendered');
  assert.ok(saleSailLink.classList.contains('active'), 'app admin route marks the contributed link active');
  assert.ok(saleSailLink.querySelector('.bi-envelope-paper'));
  assert.equal(sidebar.querySelector('a[href="#/admin/projects"]'), null, 'sections without the required permission are hidden');
  assert.equal(sidebar.querySelector('a[href="#/admin/notification-settings"]'), null, 'other app sections without permission stay hidden');
  store.state.permissions = ['*'];
  renderShell({ path: '/admin/overview', title: 'Administration', subtitle: '', contentHtml: '' });
  const freshSidebar = document.querySelector('.tt-sidebar');
  assert.ok(freshSidebar.querySelector('[data-admin-section="Project tools"]'), 'new contributed groups are added without editing the shell');
  assert.ok(freshSidebar.querySelector('a[href="#/admin/projects"]'));
});

test('Administration authentication page refreshes directory groups and reports sync failures', async () => {
  const overview = {
    tenant: { id: 'ten_1', name: 'Northwind Demo' },
    apps: [], enabledApps: [],
    auth: {
      handler: 'ldap', handlerLabel: 'LDAP / Active Directory', session: 'cookie', apiTokens: 'tokens', availableHandlers: [], canManageDirectory: true, canViewDirectoryDetails: true,
      directory: {
        configured: true, enabled: true, host: 'ldap.example.test', port: 389, encryption: 'starttls', baseDn: 'dc=northwind,dc=example',
        roleMappingsCount: 2, lastGroupSyncAt: '2026-02-10T09:00:00Z', groupSyncErrors: 0, updatedAt: '2026-02-09T09:00:00Z',
      },
    },
    mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] },
    storage: { driver: 'json', transactions: false, multiWriter: false, tenantScopedTree: true },
    sharedAdmin: [],
    permissions: { canAccessSetup: true, canManagePlugins: true, canManageDirectory: true, canChooseMainApp: true },
  };
  const syncCalls = [];
  stubDataSource({
    getPlatformOverview: async () => overview,
    syncTenantDirectoryGroups: async (tenantId) => {
      syncCalls.push(tenantId);
      return { processed: 2, synced: 1, failed: 1, errors: [{ userId: 'usr_sam', email: 'sync.sam@contoso.example', message: 'Connection refused' }], groupSync: { lastSyncedAt: '2026-02-10T10:00:00Z', syncedUsers: 1, failedUsers: 1, errors: [] } };
    },
    getContext: async () => ({ user: store.state.user, tenant: store.state.tenant, permissions: ['*'], meta: store.state.meta, roles: [], forms: [] }),
  });
  await renderPlatformPage({ path: '/admin/auth', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.textContent.includes('Last group refresh'));
  assert.match(body.textContent, /2026-02-10 09:00 UTC/);
  assert.match(body.textContent, /Group refresh errors/);
  const syncBtn = body.querySelector('[data-platform-action="sync-directory-groups"]');
  assert.ok(syncBtn, 'Refresh directory groups action is visible to directory managers');
  syncBtn.click();
  await waitFor(() => syncCalls.length === 1);
  assert.equal(syncCalls[0], 'ten_1');
  await waitFor(() => body.querySelector('[data-directory-sync-result]'));
  assert.match(body.querySelector('[data-directory-sync-result]').textContent, /Refreshed 1 of 2 directory user\(s\); 1 failed/);
  assert.match(body.querySelector('[data-directory-sync-result]').textContent, /sync.sam@contoso.example: Connection refused/);
});

test('Services page has New service and creates a service CI through the asset form', async () => {
  store.state.permissions = ['app:tiny_tickets:assets.view', 'app:tiny_tickets:assets.manage'];
  const assetForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/asset.json', import.meta.url), 'utf8'));
  let createdPayload = null;
  stubDataSource({
    listServiceProfiles: async () => ({ items: [] }),
    getForm: async (name) => { assert.equal(name, 'asset'); return assetForm; },
    createAsset: async (payload) => { createdPayload = payload; return { id: 'ast_new', ciNumber: 'CI-000500', name: 'New Payments Service' }; },
  });
  await renderServicesPage({ query: {}, params: {}, isCurrent: () => true });
  const button = await waitFor(() => document.querySelector('[data-action="new-service"]'));
  assert.match(button.textContent, /New service/);
  button.click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('select[name="type"]').value, 'service');
  modal.querySelector('input[name="name"]').value = 'New Payments Service';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => createdPayload !== null);
  assert.equal(createdPayload.type, 'service');
  assert.equal(createdPayload.name, 'New Payments Service');
});

test('Data management has SLA tab and approval queue for data_manager', async () => {
  store.state.permissions = ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:reports.view'];
  const level = { id: 'sla_p1', name: 'P1', criticality: 'high', environment: 'production', responseMinutes: 15, resolutionMinutes: 240, availabilityTarget: '99.9%' };
  const changes = [
    { id: 'dch_1', summary: 'Categories: Create - New Cat', method: 'POST', path: '/api/categories', status: 'pending', submittedByName: 'Data Admin', submittedAt: '2026-02-10T10:00:00Z' },
    { id: 'dch_2', summary: 'Routing rules: Update - Rule', method: 'PATCH', path: '/api/routing-rules/r1', status: 'approved', submittedByName: 'Data Admin', submittedAt: '2026-02-09T10:00:00Z', decidedByName: 'Data Manager' },
  ];
  const approved = [];
  const createdEnvironments = [];
  stubDataSource({
    listSlaLevels: async () => ({ levels: [level] }),
    listDataChanges: async () => ({ changes, permissions: { canSubmit: true, canApprove: true } }),
    approveDataChange: async (id, payload) => { approved.push({ id, payload }); return { change: { ...changes[0], status: 'approved' } }; },
    getForm: async (name) => { assert.equal(name, 'data_list_item'); return dataListForm; },
    createDataListEntry: async (payload) => { createdEnvironments.push(payload); return { id: 'pre_prod', listKey: 'environments', label: payload.label }; },
  });
  await renderCategoriesPage({ query: { tab: 'sla' }, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('#cat-host [data-sla-id="sla_p1"]'));
  assert.ok(document.querySelector('#data-sla-table')?.closest('.bootstrap-table'), 'SLA levels use Bootstrap Table');
  assert.match(document.querySelector('#cat-host').textContent, /SLA levels/);
  const addEnvironment = document.querySelector('[data-action="add-sla-environment"]');
  assert.ok(addEnvironment, 'SLA levels expose the add custom environment action for permitted data managers');
  addEnvironment.click();
  const environmentModal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(environmentModal.querySelector('.modal-title').textContent, /Add custom environment/);
  assert.match(environmentModal.querySelector('[data-modal-submit]').textContent, /Add custom environment/);
  assert.equal(environmentModal.querySelector('select[name="listKey"]').value, 'environments');
  environmentModal.querySelector('input[name="label"]').value = 'Pre-production';
  environmentModal.querySelector('[data-modal-submit]').click();
  await waitFor(() => createdEnvironments.length === 1);
  assert.equal(createdEnvironments[0].listKey, 'environments');
  assert.equal(createdEnvironments[0].label, 'Pre-production');
  await waitFor(() => !document.querySelector('.modal.show'));
  assert.ok(document.querySelector('[data-data-tab="approvals"]'));
  document.querySelector('[data-data-tab="approvals"]').click();
  await waitFor(() => document.querySelector('[data-data-change="dch_1"]'));
  assert.match(document.querySelector('#cat-host').textContent, /Data Manager approves/);
  document.querySelector('[data-action="approve-change"][data-id="dch_1"]').click();
  await waitFor(() => approved.length === 1);
  assert.equal(approved[0].id, 'dch_1');
});

test('Core Data management renders contributed resource catalog and respects per-list allowed actions', async () => {
  store.state.permissions = ['core:data.manage'];
  store.state.meta = baseMeta({
    dataAdmin: {
      resources: [
        { id: 'lists', label: 'Option lists', description: 'Shared tenant option lists and vocabularies.', group: 'Core', kind: 'option_lists', actions: {}, actionNames: ['list', 'create', 'update', 'deactivate'], approval: true, auditOnly: false, route: '/data?tab=lists' },
        { id: 'governance_vocabularies', label: 'Governance vocabularies', description: 'Contributed by Governance.', group: 'Governance', kind: 'option_list', actions: {}, actionNames: ['list', 'update'], approval: true, auditOnly: false, route: '' },
      ],
    },
  });
  const listCalls = [];
  let allowed = ['create', 'update'];
  stubDataSource({
    listDataLists: async (listKey) => {
      listCalls.push(listKey);
      return {
        listKey: 'plugin_vocab',
        listKeys: [{ key: 'plugin_vocab', id: 'plugin_vocab', label: 'Plugin vocabulary', description: 'From a plugin', actions: ['create', 'update'], allowedActions: allowed }],
        entries: [{ id: 'custom_1', listKey: 'plugin_vocab', label: 'Custom entry', description: '', icon: '', color: '', sortOrder: 100, base: false, active: true }],
      };
    },
  });
  await renderCategoriesPage({ query: { tab: 'lists', list: 'plugin_vocab' }, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('#cat-host [data-list-entry="custom_1"]'));
  assert.ok(document.querySelector('#data-lists-table')?.closest('.bootstrap-table'), 'option lists use Bootstrap Table');
  assert.ok(document.querySelector('[data-page-actions] [data-action="add-list"]'), 'create action shows Add list entry');
  assert.ok(document.querySelector('[data-action="edit-list"][data-id="custom_1"]'), 'update action shows Edit');
  assert.equal(document.querySelector('[data-action="off-list"][data-id="custom_1"]'), null, 'missing deactivate action hides Deactivate');
  assert.ok(document.querySelector('.tt-user-menu a[href="#/data"]'), 'data-management users reach core Data management from the user menu');

  allowed = ['update'];
  await renderCategoriesPage({ query: { tab: 'lists', list: 'plugin_vocab' }, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('#cat-host [data-list-entry="custom_1"]'));
  assert.equal(document.querySelector('[data-page-actions] [data-action="add-list"]'), null, 'create action hidden when list descriptor disallows create');
  assert.ok(document.querySelector('[data-action="edit-list"][data-id="custom_1"]'));
  assert.ok(listCalls.length >= 2);

  await renderCategoriesPage({ query: { tab: 'resources' }, params: {}, isCurrent: () => true });
  const resourcesHost = await waitFor(() => document.querySelector('[data-data-resource="lists"]'));
  assert.ok(document.querySelector('#data-resources-table')?.closest('.bootstrap-table'), 'data resources use Bootstrap Table');
  assert.ok(document.querySelector('[data-data-tab="resources"]'));
  assert.match(resourcesHost.textContent, /Core/);
  assert.match(resourcesHost.textContent, /Option lists/);
  assert.ok(document.querySelector('[data-data-resource="governance_vocabularies"]'));
  assert.match(document.querySelector('[data-data-resource="governance_vocabularies"]').textContent, /Governance vocabularies/);
  assert.match(document.querySelector('[data-data-resource="governance_vocabularies"]').textContent, /update/);
});

test('app-scoped Data management view shows only app contributions and links back to central management', async () => {
  store.state.permissions = ['core:data.manage'];
  const appCatalog = {
    app: 'doc_drawer', includeShared: false,
    permissions: { canView: true, canManage: true, canApprove: false },
    access: { read: true, manage: true, approve: false },
    resources: [
      { id: 'drawer_vocabularies', label: 'Drawer vocabularies', description: 'Contributed by Doc Drawer', group: 'Doc Drawer', kind: 'option_list', actions: {}, actionNames: ['list', 'update'], approval: true, auditOnly: false, route: '' },
    ],
    optionLists: [
      { key: 'drawer_vocab', id: 'drawer_vocab', label: 'Drawer vocabulary', description: 'Contributed by Doc Drawer', actions: ['create', 'update'], allowedActions: ['create', 'update'], access: { read: true, manage: true, create: true, update: true, deactivate: false } },
    ],
  };
  store.state.meta = baseMeta({
    dataAdmin: {
      permissions: { canView: true, canManage: true, canApprove: true },
      access: { read: true, manage: true, approve: true },
      resources: [{ id: 'lists', label: 'Option lists', description: 'Shared lists', group: 'Core', kind: 'option_lists', actions: {}, actionNames: ['list', 'create'], approval: true, auditOnly: false, route: '/data?tab=lists' }],
      optionLists: [{ key: 'asset_locations', id: 'asset_locations', label: 'Asset locations', actions: ['create', 'update'], allowedActions: ['create', 'update'] }],
    },
    appDataAdmin: {
      doc_drawer: { app: 'doc_drawer', label: 'Doc Drawer', brand: 'Doc Drawer', catalog: appCatalog },
    },
  });
  const calls = [];
  stubDataSource({
    listDataLists: async (listKey) => {
      calls.push(listKey);
      return {
        listKey,
        listKeys: [
          { key: 'drawer_vocab', id: 'drawer_vocab', label: 'Drawer vocabulary', description: 'Contributed by Doc Drawer', actions: ['create', 'update'], allowedActions: ['create', 'update'], access: { read: true, manage: true, create: true, update: true, deactivate: false } },
          { key: 'asset_locations', id: 'asset_locations', label: 'Asset locations', description: 'Central list', actions: ['create', 'update'], allowedActions: ['create', 'update'] },
        ],
        entries: [{ id: 'drawer_item', listKey, label: 'Drawer value', description: '', icon: '', color: '', sortOrder: 100, base: false, active: true }],
      };
    },
  });
  await renderCategoriesPage({ query: { app: 'doc_drawer', tab: 'lists' }, params: {}, isCurrent: () => true });
  const row = await waitFor(() => document.querySelector('#cat-host [data-list-entry="drawer_item"]'));
  assert.match(document.querySelector('[data-page-title]').textContent, /Data management - Doc Drawer/);
  assert.match(document.querySelector('#cat-host').textContent, /Showing only data administration contributed by this app/);
  assert.ok(document.querySelector('#cat-host [data-app-data-all]'), 'app view links back to central data management');
  assert.deepEqual(Array.from(document.querySelectorAll('[data-data-tab]')).map((el) => el.dataset.dataTab), ['lists', 'resources']);
  assert.deepEqual(Array.from(document.querySelector('#list-key').options).map((option) => option.value), ['drawer_vocab']);
  assert.equal(calls.includes('asset_locations'), false, 'central option lists are not requested in app scope');
  assert.match(row.textContent, /Drawer value/);

  await renderCategoriesPage({ query: { app: 'doc_drawer', tab: 'resources' }, params: {}, isCurrent: () => true });
  const resource = await waitFor(() => document.querySelector('[data-data-resource="drawer_vocabularies"]'));
  assert.match(resource.textContent, /Drawer vocabularies/);
  assert.equal(document.querySelector('[data-data-resource="lists"]'), null, 'central resources hidden in app scope');

  await renderCategoriesPage({ query: { app: 'sale_sail' }, params: {}, isCurrent: () => true });
  const emptyHost = await waitFor(() => document.querySelector('#cat-host'));
  await waitFor(() => emptyHost.textContent.includes('does not contribute any editable option lists'));
  assert.equal(document.querySelector('#data-lists-table'), null);
  assert.ok(document.querySelector('#cat-host [data-app-data-all]'), 'empty app scope still links to central management');
});

test('Data management change log renders traceability entries and filters for data-management viewers', async () => {
  store.state.permissions = ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'];
  const entries = [
    { id: 'dml_1', at: '2026-02-10T10:00:00Z', event: 'submitted', actorName: 'Data Admin', actorEmail: 'admin@example.test', area: 'categories', scope: '', action: 'create', targetId: 'approval-cat', targetLabel: 'Approval category', summary: 'Categories: Create - Approval category', path: '/api/categories', method: 'POST', payload: { objectType: 'problem', id: 'approval-cat', label: 'Approval category' }, changeId: 'dch_1', decisionNote: null },
    { id: 'dml_2', at: '2026-02-10T11:00:00Z', event: 'approved', actorName: 'Data Manager', actorEmail: 'manager@example.test', area: 'lists', scope: 'asset_locations', action: 'create', targetId: 'approval-loc', targetLabel: 'Approval location', summary: 'Option lists: Create - Approval location', path: '/api/lists', method: 'POST', payload: { listKey: 'asset_locations', alias: 'Hide me', token: 'secret' }, changeId: 'dch_2', decisionNote: 'Approved for use' },
  ];
  stubDataSource({ getDataManagementLog: async () => ({ entries, total: entries.length, permissions: { canView: true } }) });
  await renderCategoriesPage({ query: { tab: 'log' }, params: {}, isCurrent: () => true });
  const row = await waitFor(() => document.querySelector('[data-log-entry="dml_1"]'));
  assert.ok(document.querySelector('#data-log-table')?.closest('.bootstrap-table'), 'data change log uses Bootstrap Table');
  const host = document.querySelector('#cat-host');
  assert.ok(document.querySelector('[data-data-tab="log"]'));
  assert.match(host.textContent, /Change log/);
  assert.match(row.textContent, /Data Admin/);
  assert.match(row.textContent, /Submitted/);
  assert.match(row.textContent, /Categories/);
  assert.match(row.textContent, /Approval category/);
  const details = row.querySelector('details pre').textContent;
  assert.match(details, /"id": "approval-cat"/);
  assert.match(details, /"changeId": "dch_1"/);

  const areaFilter = document.querySelector('#log-area');
  areaFilter.value = 'lists';
  areaFilter.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => document.querySelector('[data-log-entry="dml_2"]'));
  assert.equal(document.querySelector('[data-log-entry="dml_1"]'), null);
  const listRow = document.querySelector('[data-log-entry="dml_2"]');
  assert.match(listRow.textContent, /Approved/);
  assert.match(listRow.textContent, /asset_locations/);
  assert.match(listRow.querySelector('details pre').textContent, /Approved for use/);
  const search = document.querySelector('#log-search');
  search.value = 'no-such-target';
  search.dispatchEvent(new Event('input', { bubbles: true }));
  await waitFor(() => host.textContent.includes('No data-management changes recorded yet.'));
});

test('Reports workspace uses tt-tree and service selector and passes serviceId to the report API', async () => {
  store.state.permissions = ['app:tiny_tickets:reports.view', 'app:tiny_tickets:assets.view'];
  const reportCalls = [];
  const baseReport = {
    generatedAt: '2026-02-10T10:00:00Z', owner: { id: 'usr_demo', name: 'Dana Demo' },
    satisfaction: { responses: 1, pending: 0, averageScore: 5, satisfactionPercent: 100 },
    ownedCiCount: 1, ownedServiceCount: 1, ownedStuff: [], services: [],
    cmdbHealth: { refreshDue: [], eol: [], vendorSupport: [], compliance: [] },
    kcsMissingCoverage: [], backlog: { counts: {}, incidents: [], changes: [], problems: [], serviceRequests: [] },
    vulnerabilities: { summary: { total: 0, bySeverity: {}, affectedCiCount: 0 }, findings: [], importedCount: 0 },
  };
  stubDataSource({
    getServiceOwnerReport: async (serviceId) => { reportCalls.push(serviceId); return baseReport; },
    listServiceProfiles: async () => ({ items: [{ id: 'ast_1', ciNumber: 'CI-000010', name: 'Payments' }, { id: 'ast_2', ciNumber: 'CI-000011', name: 'Portal' }] }),
  });
  await renderReportsPage({ query: { serviceId: 'ast_2' }, params: {}, isCurrent: () => true });
  const tree = await waitFor(() => document.querySelector('[data-reports-tree]'));
  assert.ok(tree.querySelector('a[href="#/reports"]'));
  assert.ok(tree.querySelector('a[href="#/reports/operations"]'));
  assert.ok(tree.querySelector('a[href="#/reports/kpis"]'));
  assert.ok(tree.querySelector('a[href="#/reports/improvement"]'));
  const select = document.querySelector('#reports-service-select');
  assert.ok(select);
  assert.equal(select.value, 'ast_2');
  assert.equal(reportCalls[0], 'ast_2');
  select.value = 'ast_1';
  select.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(window.location.hash, '#/reports?serviceId=ast_1');
});


test('KPI report page filters by date/service/timezone, renders bounded scope and exposes CSV export', async () => {
  store.state.permissions = ['app:tiny_tickets:reports.view'];
  const calls = [];
  stubDataSource({
    getKpiReport: async (params) => {
      calls.push(params);
      return {
        generatedAt: '2026-12-19T10:00:00Z',
        filters: { ...params, from: params.from || '2026-12-01', to: params.to || '2026-12-19', timezone: params.timezone || 'Europe/London', limit: 2000 },
        scope: { driver: 'json', bounded: true, rowLimit: 2000, truncated: true, datasets: {} },
        definitions: [],
        metricFormats: {
          volume: { label: 'Volume', unit: 'count', precision: 0 },
          mttaMinutes: { label: 'Mean time to acknowledge', unit: 'minutes', precision: 1 },
          mttrHours: { label: 'Mean time to resolve', unit: 'hours', precision: 2 },
          satisfactionPercent: { label: 'Satisfaction', unit: 'percent', precision: 1 },
        },
        kpis: {
          incidents: {
            volume: 4, open: 1, resolved: 3, mttaMinutes: 12.5, mttrHours: 3.2, satisfactionPercent: 90,
            byPriority: { critical: 1, high: 2, low: 1 },
            byCategory: { software: 2, hardware: 1, other: 1 },
            byGroup: { _unrouted: 1, grp_1: 3 },
          },
          service_requests: { volume: 2, fulfilled: 2 },
          changes: { volume: 1, completed: 1, successRatePercent: 100 },
          problems: { volume: 1, open: 1 },
          knowledge: { total: 5, published: 4 },
          improvement: { pirs: 1, actions: 2, overdueActions: 1 },
          customers: { organisations: 3, contracts: 2 },
        },
      };
    },
    listServiceProfiles: async () => ({ items: [{ id: 'ast_1', ciNumber: 'CI-000010', name: 'Payments' }] }),
  });
  await renderKpiReportPage({ query: { from: '2026-12-01', to: '2026-12-19', timezone: 'Europe/London', serviceId: 'ast_1' }, params: {}, isCurrent: () => true });
  const tree = await waitFor(() => document.querySelector('[data-reports-tree]'));
  assert.ok(tree.querySelector('a[href="#/reports/kpis"].active'));
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-kpi-section="incidents"]'));
  assert.equal(calls[0].serviceId, 'ast_1');
  assert.equal(calls[0].timezone, 'Europe/London');
  assert.equal(body.querySelector('#kpi-from').value, '2026-12-01');
  assert.equal(body.querySelector('#kpi-service').value, 'ast_1');
  assert.match(body.textContent, /Bounded limit 2000/);
  assert.match(body.textContent, /reached the row limit/);
  assert.match(body.querySelector('[data-kpi-section="incidents"]').textContent, /12.5 min/);
  assert.match(body.querySelector('[data-kpi-section="incidents"]').textContent, /3.2 h/);
  assert.match(body.querySelector('[data-kpi-section="incidents"]').textContent, /Mean time to acknowledge/);
  const incidentsText = body.querySelector('[data-kpi-section="incidents"]').textContent;
  assert.doesNotMatch(incidentsText, /\{\s*"critical"/, 'breakdowns render as readable rows, not raw JSON');
  assert.doesNotMatch(incidentsText, /grp_1|_unrouted/, 'group ids and internal keys are resolved');
  assert.match(incidentsText, /By priority/);
  assert.match(incidentsText, /By support group/);
  assert.match(incidentsText, /Critical\s*1/);
  assert.match(incidentsText, /Service Desk\s*3/);
  assert.match(incidentsText, /Unrouted\s*1/);
  assert.ok(body.querySelector('[data-kpi-breakdown="byGroup"] [data-kpi-breakdown-item="grp_1"]'));
  assert.ok(body.querySelector('[data-kpi-section="incidents"] .bootstrap-table'), 'scalar KPI metrics use bootstrap-table');
  const exportLink = body.querySelector('[data-action="export-kpis"]');
  assert.ok(exportLink && exportLink.getAttribute('href').includes('/api/reports/kpis/export'));
  assert.ok(exportLink.getAttribute('href').includes('format=csv'));
  const form = body.querySelector('[data-kpi-filters]');
  form.querySelector('#kpi-service').value = '';
  form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  assert.match(window.location.hash, /^#\/reports\/kpis\?/);
  assert.match(window.location.hash, /from=2026-12-01/);
  assert.match(window.location.hash, /timezone=Europe%2FLondon/);
});


test('Data management service catalogue admin creates an item with JSON form fields and eligibility', async () => {
  store.state.permissions = ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:service_catalog.manage'];
  const created = [];
  let items = [{ id: 'cat_1', name: 'New starter onboarding', code: 'new-starter-onboarding', category: 'service', visibility: 'public', defaultPriority: 'medium', active: true, version: 1, formFields: [{ name: 'title', label: 'Summary', type: 'text', required: true }] }];
  stubDataSource({
    getServiceCatalog: async (params, manage) => ({ items, permissions: { canManage: true } }),
    createServiceCatalogItem: async (payload) => { created.push(payload); const item = { id: 'cat_2', version: 1, ...payload }; items = [...items, item]; return item; },
  });
  await renderCategoriesPage({ query: { tab: 'catalogue' }, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-catalogue-item="cat_1"]'));
  assert.match(document.querySelector('#cat-host').textContent, /Service catalogue items/);
  document.querySelector('[data-action="add-catalogue"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Add service catalogue item/);
  modal.querySelector('#cat-name').value = 'Equipment request';
  modal.querySelector('#cat-code').value = 'equipment-request';
  modal.querySelector('#cat-group').value = 'grp_1';
  modal.querySelector('#cat-fields').value = JSON.stringify([{ name: 'title', label: 'Summary', type: 'text', required: true }, { name: 'equipment', label: 'Equipment', type: 'select', required: true, options: [{ value: 'laptop', label: 'Laptop' }] }]);
  modal.querySelector('#cat-eligibility').value = JSON.stringify({ mode: 'all', roles: ['app:tiny_tickets:incident_coordinator'] });
  modal.querySelector('#cat-cost').value = '850.5';
  modal.querySelector('#cat-currency').value = 'EUR';
  modal.querySelector('#cat-approval').value = '1';
  modal.querySelector('#cat-approver').value = 'manager';
  modal.querySelector('#cat-checklist').value = 'Pick device\nShip device';
  modal.querySelector('[data-save-catalogue]').click();
  await waitFor(() => created.length === 1);
  assert.equal(created[0].name, 'Equipment request');
  assert.equal(created[0].supportGroupId, 'grp_1');
  assert.equal(created[0].formFields.length, 2);
  assert.deepEqual(created[0].eligibility, { mode: 'all', roles: ['app:tiny_tickets:incident_coordinator'] });
  assert.equal(created[0].cost, '850.5');
  assert.equal(created[0].currency, 'EUR');
  assert.equal(created[0].approvalRequired, true);
  assert.equal(created[0].approverType, 'manager');
  assert.deepEqual(created[0].fulfilmentChecklist, ['Pick device', 'Ship device']);
});

test('visual request form fields editor builds catalogue fields and writes JSON into the catalogue form', async () => {
  store.state.permissions = ['app:tiny_tickets:service_catalog.manage'];
  store.state.meta = {
    ...store.state.meta,
    groups: [{ id: 'grp_1', name: 'Service Desk', active: true }],
    assetOwners: [],
    assignableUsers: [],
    assetTypes: [{ id: 'server', label: 'Server' }, { id: 'service', label: 'Service' }],
    ciReferences: [{ id: 'ast_1', ciNumber: 'CI-000001', name: 'Payroll', type: 'server' }],
  };
  const created = [];
  stubDataSource({
    getServiceCatalog: async () => ({ items: [], permissions: { canManage: true } }),
    createServiceCatalogItem: async (payload) => { created.push(payload); return { id: 'cat_new', version: 1, ...payload }; },
  });
  await renderCategoriesPage({ query: { tab: 'catalogue' }, params: {}, isCurrent: () => true });
  document.querySelector('[data-action="add-catalogue"]').click();
  const outer = await waitFor(() => document.querySelector('.modal.show'));
  outer.querySelector('#cat-name').value = 'Equipment request';
  outer.querySelector('#cat-code').value = 'equipment-request';
  outer.querySelector('#cat-group').value = 'grp_1';
  assert.match(outer.querySelector('[data-request-fields-summary]').textContent, /No request fields/);

  outer.querySelector('[data-edit-request-fields]').click();
  const editorModal = await waitFor(() => Array.from(document.querySelectorAll('.modal.show')).find((el) => el.querySelector('[data-rfe-root]')));
  editorModal.querySelector('[data-rfe-add]').click();
  editorModal.querySelector('[data-rfe-label]').value = 'Equipment';
  editorModal.querySelector('[data-rfe-label]').dispatchEvent(new Event('input', { bubbles: true }));
  assert.equal(editorModal.querySelector('[data-rfe-name]').value, 'equipment');
  editorModal.querySelector('[data-rfe-type]').value = 'select';
  editorModal.querySelector('[data-rfe-type]').dispatchEvent(new Event('change', { bubbles: true }));
  editorModal.querySelector('[data-rfe-col]').value = '6';
  editorModal.querySelector('[data-rfe-required]').checked = true;
  editorModal.querySelector('[data-rfe-placeholder]').value = 'Choose equipment';
  editorModal.querySelector('[data-rfe-help]').value = 'Pick one standard device.';
  const firstOption = editorModal.querySelector('[data-rfe-option-row]');
  firstOption.querySelector('[data-rfe-option-value]').value = 'laptop';
  firstOption.querySelector('[data-rfe-option-label]').value = 'Laptop';
  editorModal.querySelector('[data-rfe-option-add]').click();
  const optionRows = editorModal.querySelectorAll('[data-rfe-option-row]');
  optionRows[1].querySelector('[data-rfe-option-value]').value = 'desktop';
  optionRows[1].querySelector('[data-rfe-option-label]').value = 'Desktop';

  // Language buttons switch the edit locale; untranslated inputs start preset with English.
  editorModal.querySelector('[data-rfe-locale="de"]').click();
  assert.equal(editorModal.querySelector('[data-rfe-label]').value, 'Equipment');
  assert.equal(editorModal.querySelector('[data-rfe-placeholder]').value, 'Choose equipment');
  assert.equal(editorModal.querySelector('[data-rfe-help]').value, 'Pick one standard device.');
  assert.equal(editorModal.querySelectorAll('[data-rfe-option-row]')[0].querySelector('[data-rfe-option-label]').value, 'Laptop');
  editorModal.querySelector('[data-rfe-label]').value = 'Ausrüstung';
  editorModal.querySelector('[data-rfe-placeholder]').value = 'Ausrüstung wählen';
  editorModal.querySelector('[data-rfe-help]').value = 'Wählen Sie ein Standardgerät.';
  const deOptionRows = editorModal.querySelectorAll('[data-rfe-option-row]');
  deOptionRows[0].querySelector('[data-rfe-option-label]').value = 'Notebook';
  deOptionRows[1].querySelector('[data-rfe-option-label]').value = 'Desktop-PC';

  editorModal.querySelector('[data-rfe-locale="ru"]').click();
  assert.equal(editorModal.querySelector('[data-rfe-label]').value, 'Equipment');
  assert.equal(editorModal.querySelector('[data-rfe-placeholder]').value, 'Choose equipment');
  assert.equal(editorModal.querySelector('[data-rfe-help]').value, 'Pick one standard device.');
  assert.equal(editorModal.querySelectorAll('[data-rfe-option-row]')[0].querySelector('[data-rfe-option-label]').value, 'Laptop');
  editorModal.querySelector('[data-rfe-label]').value = 'Оборудование';
  editorModal.querySelector('[data-rfe-placeholder]').value = 'Выберите оборудование';
  editorModal.querySelector('[data-rfe-help]').value = 'Выберите стандартное устройство.';
  const ruOptionRows = editorModal.querySelectorAll('[data-rfe-option-row]');
  ruOptionRows[0].querySelector('[data-rfe-option-label]').value = 'Ноутбук';
  ruOptionRows[1].querySelector('[data-rfe-option-label]').value = 'Настольный компьютер';

  editorModal.querySelector('[data-rfe-locale="en"]').click();
  assert.equal(editorModal.querySelector('[data-rfe-label]').value, 'Equipment');
  assert.equal(editorModal.querySelector('[data-rfe-placeholder]').value, 'Choose equipment');
  assert.equal(editorModal.querySelector('[data-rfe-help]').value, 'Pick one standard device.');
  assert.equal(editorModal.querySelectorAll('[data-rfe-option-row]')[0].querySelector('[data-rfe-option-label]').value, 'Laptop');
  assert.equal(editorModal.querySelector('[data-rfe-locale="en"]').getAttribute('aria-pressed'), 'true');

  editorModal.querySelector('[data-rfe-save-field]').click();
  await waitFor(() => editorModal.querySelectorAll('[data-rfe-item]').length === 1);
  assert.equal(editorModal.querySelector('[data-rfe-editor]').classList.contains('d-none'), true);
  assert.match(editorModal.querySelector('[data-rfe-item]').textContent, /Equipment/);

  // Reopening a saved field keeps its localized blocks and edits the selected locale.
  editorModal.querySelector('[data-rfe-edit="0"]').click();
  assert.equal(editorModal.querySelector('[data-rfe-label]').value, 'Equipment');
  editorModal.querySelector('[data-rfe-locale="de"]').click();
  assert.equal(editorModal.querySelector('[data-rfe-label]').value, 'Ausrüstung');
  assert.equal(editorModal.querySelectorAll('[data-rfe-option-row]')[0].querySelector('[data-rfe-option-label]').value, 'Notebook');
  editorModal.querySelector('[data-rfe-cancel-edit]').click();

  editorModal.querySelector('[data-rfe-add]').click();
  editorModal.querySelector('[data-rfe-label]').value = 'Target CI';
  editorModal.querySelector('[data-rfe-label]').dispatchEvent(new Event('input', { bubbles: true }));
  editorModal.querySelector('[data-rfe-type]').value = 'ci-select';
  editorModal.querySelector('[data-rfe-type]').dispatchEvent(new Event('change', { bubbles: true }));
  const ciType = Array.from(editorModal.querySelectorAll('[data-rfe-ci-type]')).find((input) => input.value === 'server');
  ciType.checked = true;
  editorModal.querySelector('[data-rfe-save-field]').click();
  await waitFor(() => editorModal.querySelectorAll('[data-rfe-item]').length === 2);

  // Reorder the two fields with the move-up control before saving.
  editorModal.querySelector('[data-rfe-move="-1"][data-rfe-index="1"]').click();
  assert.match(editorModal.querySelector('[data-rfe-item="0"]').textContent, /Target CI/);
  assert.match(editorModal.querySelector('[data-rfe-preview]').textContent, /Equipment/);

  // Duplicate and delete also stay inside the visual model.
  editorModal.querySelector('[data-rfe-duplicate="0"]').click();
  await waitFor(() => editorModal.querySelectorAll('[data-rfe-item]').length === 3);
  editorModal.querySelector('[data-rfe-delete="1"]').click();
  await waitFor(() => editorModal.querySelectorAll('[data-rfe-item]').length === 2);

  editorModal.querySelector('[data-rfe-save]').click();
  await waitFor(() => !document.querySelector('[data-rfe-root]'));
  const fields = JSON.parse(outer.querySelector('#cat-fields').value);
  assert.equal(fields.length, 2);
  assert.equal(fields[0].name, 'target_ci');
  assert.equal(fields[0].type, 'ci-select');
  assert.deepEqual(fields[0].ciTypes, ['server']);
  assert.equal(fields[1].name, 'equipment');
  assert.equal(fields[1].type, 'select');
  assert.equal(fields[1].required, true);
  assert.equal(fields[1].col, 6);
  assert.deepEqual(fields[1].label, { en: 'Equipment', de: 'Ausrüstung', ru: 'Оборудование' });
  assert.deepEqual(fields[1].placeholder, { en: 'Choose equipment', de: 'Ausrüstung wählen', ru: 'Выберите оборудование' });
  assert.deepEqual(fields[1].help, { en: 'Pick one standard device.', de: 'Wählen Sie ein Standardgerät.', ru: 'Выберите стандартное устройство.' });
  assert.deepEqual(fields[1].options, [
    { value: 'laptop', label: { en: 'Laptop', de: 'Notebook', ru: 'Ноутбук' } },
    { value: 'desktop', label: { en: 'Desktop', de: 'Desktop-PC', ru: 'Настольный компьютер' } },
  ]);
  assert.deepEqual(fields[0].label, { en: 'Target CI', de: 'Target CI', ru: 'Target CI' });
  assert.match(outer.querySelector('[data-request-fields-summary]').textContent, /Equipment/);
  assert.match(outer.querySelector('[data-request-fields-summary]').textContent, /Target CI/);

  outer.querySelector('[data-save-catalogue]').click();
  await waitFor(() => created.length === 1);
  assert.equal(created[0].formFields.length, 2);
  assert.equal(created[0].formFields[1].options.length, 2);
});

test('Service requester legacy sidebar no longer carries moved service-desk framework screens', () => {
  store.state.permissions = ['app:tiny_tickets:tickets.create', 'app:tiny_tickets:service_requests.create', 'app:tiny_tickets:service_requests.viewOwn'];
  renderShell({ path: '/dashboard', title: 'Dashboard', subtitle: '', contentHtml: '' });
  const sidebar = document.querySelector('.tt-sidebar');
  assert.equal(sidebar.querySelector('a[href="#/service-requests"]'), null, 'service requests moved to framework-projected screens');
  assert.equal(sidebar.querySelector('a[href="#/knowledge"]'), null, 'requesters do not see the KCS workspace');
  assert.equal(sidebar.querySelector('a[href="#/changes"]'), null, 'requesters do not see change overview navigation');
  assert.equal(sidebar.querySelector('a[href="#/reports"]'), null, 'requesters do not see reports');
  assert.equal(sidebar.querySelector('a[href="#/data"]'), null, 'requesters do not see data management');
});

test('New service request renders the selected catalogue item dynamic form and submits form data', async () => {
  store.state.permissions = ['app:tiny_tickets:service_requests.create'];
  const submitted = [];
  const item = {
    id: 'cat_1', name: 'Equipment request', code: 'equipment-request', description: 'Order standard equipment.', category: 'hardware',
    visibility: 'public', active: true, version: 1, defaultPriority: 'medium',
    formFields: [
      { name: 'title', label: 'Request summary', type: 'text', required: true, col: 12 },
      { name: 'description', label: 'Details', type: 'textarea', required: true, col: 12 },
      { name: 'equipment', label: 'Equipment', type: 'select', required: true, col: 6, default: 'laptop', options: [{ value: 'laptop', label: 'Laptop' }, { value: 'desktop', label: 'Desktop' }] },
    ],
  };
  stubDataSource({
    listServiceRequests: async () => ({ items: [], counts: { total: 0 } }),
    getServiceCatalog: async () => ({ items: [item], permissions: { canManage: false } }),
    createServiceRequest: async (payload) => { submitted.push(payload); return { id: 'srv_new', reference: 'SR-000099', catalogueItemName: item.name, ...payload }; },
  });
  await renderServiceRequestsPage({ query: {}, params: {}, isCurrent: () => true });
  const newButton = await waitFor(() => document.querySelector('[data-action="new-sr"]'));
  newButton.click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('#sr-catalogue-select'));
  assert.equal(modal.querySelector('#sr-catalogue-select').value, 'cat_1');
  assert.match(modal.querySelector('[data-sr-cat-desc]').textContent, /Order standard equipment/);
  await waitFor(() => modal.querySelector('input[name="title"]'));
  modal.querySelector('input[name="title"]').value = 'Need a laptop';
  modal.querySelector('textarea[name="description"]').value = 'New starter requires a standard laptop.';
  modal.querySelector('select[name="equipment"]').value = 'desktop';
  modal.querySelector('select[name="equipment"]').dispatchEvent(new Event('change', { bubbles: true }));
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => submitted.length === 1);
  assert.equal(submitted[0].catalogueItemId, 'cat_1');
  assert.equal(submitted[0].formData.title, 'Need a laptop');
  assert.equal(submitted[0].formData.equipment, 'desktop');
});


test('403 page follows the current app context, hides the plugin sidebar and links only to the default main app', () => {
  store.state.meta = baseMeta({
    platform: {
      canAccessSetup: true,
      mainApp: { current: 'scope_crepe', entryRoute: '/projects', label: 'Scope Crepe', options: [] },
    },
  });
  store.state.permissions = ['app:tiny_tickets:tickets.create'];
  renderForbiddenPage({ path: '/projects', pluginId: 'scope_crepe', message: 'Your role does not include permission to open this page.' });
  assert.equal(document.querySelector('[data-context-brand]').textContent.trim(), 'Scope Crepe');
  assert.equal(document.querySelector('.tt-sidebar'), null, '403 renders no plugin sidebar/tree');
  assert.equal(document.querySelector('[data-plugin-sidebar-loading]'), null, 'no sidebar loading placeholder');
  assert.ok(document.querySelector('.tt-app-rail'), 'app rail remains available');
  const card = document.querySelector('[data-error-page]');
  assert.ok(card);
  assert.equal(card.dataset.errorCode, '403');
  const mainLink = card.querySelector('[data-error-main-app]');
  assert.equal(mainLink.getAttribute('href'), '#/projects');
  assert.match(mainLink.textContent, /Go to main page/);
  assert.equal(card.querySelector('a[href="#/tickets"]'), null, 'no Tiny Tickets-specific links on a Scope Crepe error page');
  assert.equal(card.querySelector('a[href="#/dashboard"]'), null);
  assert.doesNotMatch(card.textContent, /Dashboard|Incidents/);
});

test('403 page for a disabled app uses that app brand with a neutral sidebar and main-app link', () => {
  store.state.meta = baseMeta({
    platform: {
      canAccessSetup: true,
      mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] },
    },
  });
  renderForbiddenPage({ path: '/drawer', pluginId: 'doc_drawer', message: 'This app is disabled for the current tenant.' });
  assert.equal(document.querySelector('[data-context-brand]').textContent.trim(), 'Doc Drawer');
  assert.equal(document.querySelector('.tt-sidebar'), null, 'disabled plugin 403 renders no sidebar tree or placeholder');
  assert.equal(document.querySelector('[data-plugin-sidebar-loading]'), null);
  assert.doesNotMatch(document.querySelector('[data-error-page]').textContent, /Dashboard|Incidents/);
  assert.doesNotMatch(document.querySelector('.tt-content')?.textContent || '', /Dashboard|Incidents/);
  assert.equal(document.querySelector('[data-error-main-app]').getAttribute('href'), '#/dashboard');
  assert.match(document.querySelector('[data-error-page]').textContent, /This app is disabled for the current tenant/);
});

test('Translations admin page lists catalog keys, filters gaps and saves edited locales', async () => {
  store.state.user = { id: 'usr_master', name: 'Mara Master', email: 'master', roles: ['core:master_administrator'], roleLabel: 'Master Administrator', assignments: [] };
  store.state.permissions = ['*'];
  const catalog = {
    locales: [{ id: 'en', label: 'English' }, { id: 'de', label: 'Deutsch' }, { id: 'ru', label: 'Русский' }],
    stats: {
      en: { total: 3, missing: 0, stub: 0, mismatch: 0 },
      de: { total: 3, missing: 0, stub: 1, mismatch: 0 },
      ru: { total: 3, missing: 1, stub: 0, mismatch: 1 },
    },
    keys: [
      { key: 'shell.signOut', values: { en: 'Sign out', de: 'Sign out', ru: 'Выйти' }, states: { en: 'ok', de: 'stub', ru: 'ok' } },
      { key: 'actions.save', values: { en: 'Save', de: 'Speichern', ru: 'Save' }, states: { en: 'ok', de: 'ok', ru: 'stub' } },
      { key: 'pages.i18n.title', values: { en: 'Translations', de: 'Übersetzungen', ru: 'Переводы' }, states: { en: 'ok', de: 'ok', ru: 'ok' } },
    ],
  };
  const saves = [];
  stubDataSource({
    getI18nCatalog: async () => JSON.parse(JSON.stringify(catalog)),
    updateI18nLocale: async (locale, translations) => { saves.push({ locale, translations }); return { locale, updated: Object.keys(translations).length, catalogSize: 3 }; },
  });
  await renderI18nPage({ path: '/admin/i18n', params: {}, query: {}, isCurrent: () => true });
  const table = await waitFor(() => document.querySelector('[data-i18n-table]'));
  assert.match(table.textContent, /shell\.signOut/);
  assert.match(table.textContent, /Stub/);
  const filter = document.querySelector('#i18n-filter');
  filter.value = 'gaps';
  filter.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => document.querySelectorAll('[data-i18n-row]').length === 2);
  const input = document.querySelector('[data-i18n-input][data-locale="de"][data-key="shell.signOut"]');
  input.value = 'Abmelden';
  input.dispatchEvent(new Event('input', { bubbles: true }));
  assert.equal(document.querySelector('[data-i18n-save]').disabled, false);
  document.querySelector('[data-i18n-save]').click();
  await waitFor(() => saves.length === 1);
  assert.equal(saves[0].locale, 'de');
  assert.equal(saves[0].translations['shell.signOut'], 'Abmelden');
});

test('Platform, i18n and Data administration pages honour standard access maps over legacy permissions', async () => {
  store.state.permissions = ['*'];
  store.state.meta = baseMeta();
  const overview = {
    tenant: { id: 'ten_1', name: 'Northwind Demo' }, apps: [], enabledApps: [],
    auth: { handler: 'local', availableHandlers: [], directory: null, canManageDirectory: true, canViewDirectoryDetails: true },
    mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] },
    storage: { driver: 'json' }, sharedAdmin: [], grantAudit: [],
    permissions: { canAccessSetup: true, canManagePlugins: true, canManageDirectory: true, canChooseMainApp: true },
    access: { setup_access: true, manage_plugins: false, manage_directory: false, manage_grants: false, manage_credentials: false, main_app: true },
  };
  stubDataSource({ getPlatformOverview: async () => overview });
  await renderPlatformPage({ path: '/admin/auth', params: {}, query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-page-body]'));
  assert.equal(document.querySelector('[data-page-body] [data-auth-actions]'), null, 'access manage_directory=false hides directory controls');
  assert.equal(document.querySelector('[data-platform-action="configure-directory"]'), null);

  const i18nCatalog = {
    locales: [{ id: 'en', label: 'English' }, { id: 'de', label: 'Deutsch' }, { id: 'ru', label: 'Русский' }],
    stats: { en: { total: 1, missing: 0, stub: 0, mismatch: 0 }, de: { total: 1, missing: 0, stub: 0, mismatch: 0 }, ru: { total: 1, missing: 0, stub: 0, mismatch: 0 } },
    keys: [{ key: 'shell.signOut', values: { en: 'Sign out', de: 'Abmelden', ru: 'Выйти' }, states: { en: 'ok', de: 'ok', ru: 'ok' } }],
    permissions: { canView: true, canUpdate: true },
    access: { read: true, update: false },
  };
  stubDataSource({ getI18nCatalog: async () => i18nCatalog, updateI18nLocale: async () => { throw new Error('must not save'); } });
  await renderI18nPage({ path: '/admin/i18n', params: {}, query: {}, isCurrent: () => true });
  const table = await waitFor(() => document.querySelector('[data-i18n-table]'));
  const input = table.querySelector('[data-i18n-input][data-locale="de"]');
  assert.equal(input.disabled, true, 'i18n access update=false disables editors despite legacy permissions');
  input.value = 'Changed';
  input.dispatchEvent(new Event('input', { bubbles: true }));
  assert.equal(document.querySelector('[data-i18n-save]').disabled, true, 'i18n save stays disabled when access update=false');

  const listDescriptor = {
    key: 'plugin_vocab', id: 'plugin_vocab', label: 'Plugin vocabulary', description: 'From a plugin',
    actions: ['create', 'update', 'deactivate'], allowedActions: ['create', 'update', 'deactivate'],
    access: { read: true, manage: true, create: false, update: true, deactivate: false },
  };
  store.state.meta = baseMeta({
    dataAdmin: {
      permissions: { canView: true, canManage: true, canApprove: true },
      access: { read: true, manage: true, approve: false },
      resources: [{ id: 'lists', label: 'Option lists', description: 'Shared lists', group: 'Core', kind: 'option_lists', actions: {}, actionNames: ['list'], approval: true, auditOnly: false, route: '/data?tab=lists', permissions: { canManage: true, canSubmit: true, canApprove: true }, access: { read: true, manage: false, submit: true, approve: false } }],
      optionLists: [],
    },
  });
  stubDataSource({
    listDataLists: async () => ({
      listKey: 'plugin_vocab', listKeys: [listDescriptor],
      entries: [{ id: 'custom_1', listKey: 'plugin_vocab', label: 'Custom entry', description: '', icon: '', color: '', sortOrder: 100, base: false, active: true }],
    }),
  });
  await renderCategoriesPage({ query: { tab: 'lists', list: 'plugin_vocab' }, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('#cat-host [data-list-entry="custom_1"]'));
  assert.equal(document.querySelector('[data-page-actions] [data-action="add-list"]'), null, 'option-list create access=false hides Add list entry');
  assert.ok(document.querySelector('[data-action="edit-list"][data-id="custom_1"]'), 'option-list update access=true shows Edit');
  assert.equal(document.querySelector('[data-action="off-list"][data-id="custom_1"]'), null, 'option-list deactivate access=false hides Deactivate');
});
