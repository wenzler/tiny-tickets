import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const {
  canAccessRoute,
  canAnyOperation,
  canOperation,
  canSeeNavItem,
  getAuthorizationCatalog,
  hasAllCapabilities,
  hasAnyCapability,
  hasCapability,
  isVisible,
  operationAccess,
  routeDecision,
  visibleObjects,
} = await import('../../public/assets/js/core/authorization.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');
const { renderWorkItemDetailPage } = await import('../../public/assets/js/pages/work-item-detail.js');

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function baseMeta(overrides = {}) {
  return {
    app: { name: 'Tiny Tickets', version: '1.10.0' },
    workspacePlugins: {
      available: {
        tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: true, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' },
        scope_crepe: { id: 'scope_crepe', label: 'Scope Crepe', brand: 'Scope Crepe', enabled: true, railIcon: 'bi-kanban-fill', railShortLabel: 'SC', entryRoute: '/projects' },
        doc_drawer: { id: 'doc_drawer', label: 'Doc Drawer', brand: 'Doc Drawer', enabled: false, railIcon: 'bi-journal-richtext', railShortLabel: 'DD', entryRoute: '/drawer' },
      },
      enabled: ['tiny_tickets', 'scope_crepe'],
      canManage: true,
    },
    platform: {
      canAccessSetup: true,
      mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] },
    },
    roles: [],
    groups: [],
    assignableUsers: [],
    assets: [],
    ownedAssets: [],
    timezones: ['UTC'],
    assetTypes: [],
    categories: [],
    complianceStatuses: [],
    projectPermissions: { canCreate: false },
    drawerPermissions: { canEdit: false, canManage: false },
    workItemStatuses: [
      { id: 'backlog', label: 'Backlog', category: 'todo', color: 'secondary' },
      { id: 'in_progress', label: 'In progress', category: 'doing', color: 'primary' },
      { id: 'review', label: 'Review', category: 'doing', color: 'warning' },
      { id: 'done', label: 'Done', category: 'done', color: 'success' },
    ],
    waterfallPhases: [],
    priorities: [{ id: 'high', label: 'High', shortLabel: 'High', color: 'danger', rank: 1 }],
    ...overrides,
  };
}

function catalog(permissions = [], capabilities = {}) {
  return {
    schema: 'tiny-tickets-security-catalog-v1',
    schemaVersion: 1,
    actor: {
      id: 'usr_demo',
      roles: [],
      permissions,
      tokenRestricted: false,
      delegatedApp: null,
      appScopes: null,
      capabilities,
    },
  };
}

function workItem(overrides = {}) {
  return {
    id: 'wi_1',
    projectId: 'prj_1',
    projectKey: 'ATL',
    projectName: 'Atlas Replatform',
    reference: 'ATL-2',
    title: 'Customer sees request status',
    type: 'story',
    status: 'in_progress',
    priority: 'high',
    description: 'Show the latest request state.',
    acceptanceCriteria: 'Status is visible on mobile.',
    labels: [],
    assigneeName: 'Milo Member',
    reporterName: 'Dana Demo',
    comments: [],
    events: [],
    children: [],
    dependsOn: [],
    dependents: [],
    archived: false,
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
  store.state.access = null;
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:tenant_administrator'], assignments: [] };
  store.state.tenant = { id: 'ten_1', name: 'Northwind Test', slug: 'northwind-test', timezone: 'UTC' };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('shared authorization helper consumes the security catalog and denies missing or mismatched object metadata by default', () => {
  store.applyContext({
    user: store.state.user,
    tenant: store.state.tenant,
    tenants: [],
    permissions: ['legacy.only'],
    meta: baseMeta(),
    access: catalog(['catalog.read', 'catalog.write'], {
      policy_widget: { read: true, update: false },
      service_request: { read: true, update: true },
    }),
  });
  assert.equal(getAuthorizationCatalog().schema, 'tiny-tickets-security-catalog-v1');
  assert.equal(hasCapability('catalog.read'), true);
  assert.equal(hasCapability('catalog.write'), true);
  assert.equal(hasCapability('legacy.only'), false, 'catalog actor permissions are authoritative when present');
  assert.equal(hasCapability('core:missing'), false);
  assert.equal(hasAnyCapability(['core:missing', 'catalog.read']), true);
  assert.equal(hasAnyCapability([]), true);
  assert.equal(hasAllCapabilities(['catalog.read', 'catalog.write']), true);
  assert.equal(hasAllCapabilities(['catalog.read', 'core:missing']), false);

  // Type-level operations use the actor catalog capabilities when no object is supplied.
  assert.equal(canOperation('policy_widget', 'read'), true);
  assert.equal(canOperation('policy_widget', 'update'), false);
  assert.equal(canOperation('unknown_type', 'read'), false);

  // Object access maps are authoritative, including owner/scope/ACL-derived server maps.
  const editable = { id: 'w1', access: { read: true, update: true, delete: false } };
  const readOnly = { id: 'w2', access: { read: true, update: false, delete: false } };
  const hidden = { id: 'w3', access: { read: false, update: true }, hidden: true };
  assert.equal(canOperation('policy_widget', 'update', editable), true);
  assert.equal(canOperation('policy_widget', 'delete', editable), false);
  assert.equal(canOperation('policy_widget', 'update', readOnly), false);
  assert.equal(canAnyOperation('policy_widget', ['delete', 'update'], editable), true);
  assert.equal(canAnyOperation('policy_widget', ['delete', 'update'], readOnly), false);
  assert.equal(canOperation('policy_widget', 'publish', editable), false, 'missing operation in an access map denies');
  assert.equal(operationAccess('policy_widget', 'publish', editable).reason, 'access_missing_operation');
  assert.equal(canOperation('policy_widget', 'update', { id: 'w4' }), false, 'missing object metadata denies by default');
  assert.equal(operationAccess('policy_widget', 'update', { id: 'w4' }).reason, 'missing_object_access');
  assert.equal(canOperation('policy_widget', 'read', { access: { operations: { read: true } } }), true, 'nested operations access shape is supported');
  assert.equal(canOperation('policy_widget', 'read', { access: { decisions: { read: { allowed: false, reason: 'denied_default' } } } }), false);
  assert.equal(canOperation('drawer', 'update', { access: [{ principalType: 'user', principalId: 'usr_demo', role: 'reader' }] }), false, 'ACL arrays are not mistaken for a standard access map');

  // Legacy permission maps remain a temporary migration fallback only when no access map exists.
  assert.equal(canOperation('ticket', 'update', { permissions: { canEdit: true } }), true);
  assert.equal(operationAccess('ticket', 'update', { permissions: { canEdit: true } }).source, 'legacy');
  assert.equal(canOperation('ticket', 'update', { permissions: { canEdit: false }, access: { update: true } }), true, 'standard access map wins over legacy fallback');
  assert.equal(canOperation('ticket', 'update', { permissions: { canEdit: true }, access: { update: false } }), false);
  assert.equal(canOperation('ticket', 'delete', { permissions: { canEdit: true } }), false, 'missing legacy operation denies');

  // Visibility is explicit and deny-by-default; hidden flags always win.
  assert.equal(isVisible(editable), true);
  assert.equal(isVisible(readOnly), true);
  assert.equal(isVisible(hidden), false);
  assert.equal(isVisible({ access: { read: false } }), false);
  assert.equal(isVisible({ access: { view: true } }), true);
  assert.equal(isVisible({ permissions: { canView: true } }), true);
  assert.equal(isVisible({ permissions: { canView: false } }), false);
  assert.equal(isVisible({ permissions: { canEdit: true } }), false);
  assert.equal(isVisible({ id: 'unannotated' }), false);
  assert.equal(isVisible({ id: 'explicit-visible', visible: true }), true);
  assert.equal(isVisible({ id: 'acl-list', access: [{ principalType: 'user' }] }), false);
  assert.equal(isVisible({ id: 'unannotated' }, { allowUnannotated: true }), true);
  assert.deepEqual(visibleObjects([editable, readOnly, hidden, null]).map((row) => row.id), ['w1', 'w2']);
});

test('route guards and navigation shell share capability and app-enablement evaluation', () => {
  store.state.permissions = ['app:tiny_tickets:reports.view', 'app:scope_crepe:projects.view'];
  const allowedRoute = routeDecision({ permissions: ['app:tiny_tickets:reports.view', 'app:tiny_tickets:missing'] });
  assert.equal(allowedRoute.allowed, true);
  assert.equal(canAccessRoute({ permissions: [] }), true);
  const forbiddenRoute = routeDecision({ permissions: ['app:tiny_tickets:missing'] });
  assert.equal(forbiddenRoute.allowed, false);
  assert.equal(forbiddenRoute.reason, 'forbidden');
  const disabledRoute = routeDecision({ app: 'doc_drawer', permissions: ['app:doc_drawer:drawer.view'] });
  assert.equal(disabledRoute.allowed, false);
  assert.equal(disabledRoute.reason, 'disabled');
  assert.equal(disabledRoute.pluginId, 'doc_drawer');
  assert.equal(routeDecision({ plugin: 'doc_drawer' }).reason, 'disabled');
  assert.equal(routeDecision({ permissions: ['app:scope_crepe:projects.view'], allPermissions: ['app:scope_crepe:projects.view', 'core:missing'] }).reason, 'forbidden');
  assert.equal(routeDecision({ permissions: ['app:scope_crepe:projects.view'], allPermissions: ['app:scope_crepe:projects.view'] }).allowed, true);

  assert.equal(canSeeNavItem({ app: 'tiny_tickets', permission: 'app:tiny_tickets:reports.view' }), true);
  assert.equal(canSeeNavItem({ app: 'tiny_tickets', permission: 'core:missing' }), false);
  assert.equal(canSeeNavItem({ app: 'tiny_tickets', anyPermission: ['core:missing', 'app:scope_crepe:projects.view'] }), true);
  assert.equal(canSeeNavItem({ app: 'tiny_tickets', anyPermission: ['core:missing'] }), false);
  assert.equal(canSeeNavItem({ app: 'tiny_tickets', allPermissions: ['app:tiny_tickets:reports.view', 'core:missing'] }), false);
  assert.equal(canSeeNavItem({ app: 'doc_drawer', permission: 'app:doc_drawer:drawer.view' }), false, 'disabled app nav item hidden');
  assert.equal(canSeeNavItem({ app: 'scope_crepe', permission: 'app:scope_crepe:projects.view' }), true);
  store.state.meta = baseMeta({ ownedAssets: [{ id: 'ast_1' }] });
  assert.equal(canSeeNavItem({ app: 'tiny_tickets', ownerOnly: true }), true, 'owner-only My CIs entry visible to owners without all-view capability');
  store.state.permissions = ['app:tiny_tickets:assets.view'];
  assert.equal(canSeeNavItem({ app: 'tiny_tickets', ownerOnly: true }), false);

  // Sidebar hides capability-gated entries and disabled app rail entries using the shared evaluator.
  store.state.permissions = ['app:tiny_tickets:reports.view'];
  store.state.meta = baseMeta();
  renderShell({ path: '/dashboard', title: 'Dashboard', subtitle: '', contentHtml: '' });
  const sidebar = document.querySelector('.tt-sidebar');
  assert.ok(sidebar.querySelector('a[href="#/reports"]'), 'permitted Reports nav item visible');
  assert.equal(sidebar.querySelector('a[href="#/changes"]'), null, 'forbidden Changes nav item hidden');
  assert.equal(sidebar.querySelector('a[href="#/data"]'), null, 'forbidden Data management nav item hidden');
  assert.equal(document.querySelector('.tt-app-rail a[href="#/drawer"]'), null, 'disabled Doc Drawer rail entry hidden');
  assert.ok(document.querySelector('.tt-app-rail a[href="#/projects"]'), 'enabled Scope Crepe rail entry remains');
});

test('representative work item page consumes server-provided standard access maps and ignores conflicting legacy permissions', async () => {
  const project = {
    id: 'prj_1', key: 'ATL', name: 'Atlas Replatform', type: 'scrum', status: 'active', archived: false,
    allowedStatuses: ['backlog', 'in_progress', 'review', 'done'],
  };
  const editable = workItem({
    access: { read: true, update: true, delete: false, comment: false },
    permissions: { canEdit: false, canDelete: true, canComment: true },
    comments: [{ id: 'cmt_1', authorId: 'usr_milo', authorName: 'Milo Member', body: 'Ready for review.', createdAt: '2026-02-04T10:15:00Z' }],
  });
  stubDataSource({
    getWorkItem: async () => editable,
    getProject: async () => project,
  });
  await renderWorkItemDetailPage({ path: '/projects', params: { id: 'wi_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.textContent.includes('Customer sees request status'));
  assert.ok(document.querySelector('[data-action="edit-item"]'), 'standard access update=true shows Edit');
  assert.ok(body.querySelector('[data-move-status]'), 'standard access update=true shows status move control');
  assert.equal(document.querySelector('[data-action="delete-item"]'), null, 'standard access delete=false hides Delete despite legacy canDelete=true');
  assert.equal(document.querySelector('[data-action="add-comment"]'), null, 'standard access comment=false hides comment composer despite legacy canComment=true');
  assert.match(body.textContent, /Comments are read-only for your role/);

  const readOnly = workItem({ access: { read: true, update: false, delete: false, comment: false } });
  stubDataSource({ getWorkItem: async () => readOnly });
  await renderWorkItemDetailPage({ path: '/projects', params: { id: 'wi_1' }, query: {}, isCurrent: () => true });
  const roBody = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => roBody.textContent.includes('Customer sees request status'));
  assert.equal(document.querySelector('[data-action="edit-item"]'), null);
  assert.equal(document.querySelector('[data-action="delete-item"]'), null);
  assert.equal(roBody.querySelector('[data-move-status]'), null);
  assert.equal(document.querySelector('[data-action="add-comment"]'), null);
});
