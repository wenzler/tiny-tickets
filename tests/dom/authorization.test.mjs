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
const { renderWorkItemDetailPage } = await import('../../public/assets/js/ui/projects/work-item-detail.js');
const { PROJECT_DATA_CALLS, setProjectDataContext, clearProjectDataContext } = await import('../../public/assets/js/ui/projects/data.js');
const { clearProjectSlotContext } = await import('../../public/assets/js/ui/projects/shell.js');
const { renderTicketDetailPage } = await import('../../public/assets/js/ui/tiny-tickets/ticket-detail.js');
const { renderServiceRequestsPage } = await import('../../public/assets/js/ui/tiny-tickets/service-requests.js');
const { appendWorkflowPanel } = await import('../../public/assets/js/ui/workflow-panel.js');
const { renderChangeDetailPage } = await import('../../public/assets/js/ui/tiny-tickets/change-detail.js');
const { renderReleaseDetailPage } = await import('../../public/assets/js/ui/tiny-tickets/release-detail.js');
const { renderAssetsPage } = await import('../../public/assets/js/ui/tiny-tickets/assets.js');
const { renderKnowledgePage } = await import('../../public/assets/js/ui/tiny-tickets/knowledge.js');
const { renderProblemDetailPage } = await import('../../public/assets/js/ui/tiny-tickets/problem-detail.js');
const { renderCustomersPage } = await import('../../public/assets/js/ui/tiny-tickets/customers.js');
const { renderViewsPage } = await import('../../public/assets/js/ui/tiny-tickets/views.js');
const { renderImprovementPage } = await import('../../public/assets/js/ui/tiny-tickets/improvement.js');

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function directProjectApi() {
  const objects = {};
  for (const [name, call] of Object.entries(PROJECT_DATA_CALLS)) {
    objects[name] = { id: name, methods: { [name]: { operation: name, httpMethod: call.verb, path: '/api' + call.path } } };
  }
  return {
    methodClient: {
      projection: { apps: { scope_crepe: { objects } } },
      invoke: async (_appId, _objectId, operation, options = {}) => {
        const call = PROJECT_DATA_CALLS[operation];
        const params = Object.values(options.params || {});
        let paramIndex = 0;
        const args = [];
        for (const arg of call.args || []) {
          if (arg === 'params') args.push(options.query || {});
          else if (arg === 'payload') args.push(options.body === undefined ? {} : options.body);
          else args.push(params[paramIndex++]);
        }
        const impl = dataSource[operation];
        if (typeof impl !== 'function') throw new Error('Missing Scope Crepe test data-source stub: ' + operation);
        return { data: await impl(...args) };
      },
    },
  };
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
  clearProjectSlotContext();
  setProjectDataContext(directProjectApi());
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    if (impl === undefined) delete dataSource[name];
    else dataSource[name] = impl;
    delete originalMethods[name];
  }
  clearProjectDataContext();
  clearProjectSlotContext();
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

  // Legacy permission maps are ignored at runtime; only standard access decisions count.
  assert.equal(canOperation('ticket', 'update', { permissions: { canEdit: true } }), false);
  assert.equal(operationAccess('ticket', 'update', { permissions: { canEdit: true } }).reason, 'missing_object_access');
  assert.equal(canOperation('ticket', 'update', { permissions: { canEdit: false }, access: { update: true } }), true, 'standard access map is authoritative');
  assert.equal(canOperation('ticket', 'update', { permissions: { canEdit: true }, access: { update: false } }), false);
  assert.equal(canOperation('ticket', 'delete', { permissions: { canEdit: true } }), false, 'legacy shape never grants access');

  // Visibility is explicit and deny-by-default; hidden flags always win.
  assert.equal(isVisible(editable), true);
  assert.equal(isVisible(readOnly), true);
  assert.equal(isVisible(hidden), false);
  assert.equal(isVisible({ access: { read: false } }), false);
  assert.equal(isVisible({ access: { view: true } }), true);
  assert.equal(isVisible({ permissions: { canView: true } }), false);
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
  assert.equal(sidebar.querySelector('a[href="#/reports"]'), null, 'ported Reports nav is owned by the framework projection');
  assert.equal(sidebar.querySelector('a[href="#/changes"]'), null, 'ported Changes nav is owned by the framework projection');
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


function ticketFixture(overrides = {}) {
  return {
    id: 'tkt_std_1', number: 'INC-000777', title: 'Standard access incident', description: 'Incident detail fixture for standard access maps.',
    status: 'new', priority: 'medium', impact: 'medium', urgency: 'medium', majorIncident: false, majorStatus: null,
    category: 'hardware', channel: 'portal', requesterName: 'Rita Requester', requesterEmail: 'rita@example.test', requesterUserId: 'usr_rita',
    assetIds: [], assets: [], assetCount: 0, groupId: 'grp_1', groupName: 'Service Desk', assigneeId: null, assigneeName: null,
    createdAt: '2026-12-19T09:00:00.000Z', updatedAt: '2026-12-19T10:00:00.000Z', resolvedAt: null, closedAt: null, version: 1, archived: false,
    resolutionCode: null, resolutionNotes: null,
    allowedTransitions: ['assigned', 'in_progress'], statusOptions: ['new', 'assigned', 'in_progress'],
    requester: { name: 'Rita Requester', email: 'rita@example.test', userId: 'usr_rita', notifyRequester: true, emailPreferenceUpdatedAt: null, emailPreferenceSource: null },
    comments: [], events: [], timeline: [], sla: null,
    ...overrides,
  };
}

test('incident detail and major incident command use standard access maps over conflicting legacy permissions', async () => {
  const ticket = ticketFixture({
    majorIncident: true, majorStatus: 'declared',
    access: { read: true, update: true, comment: true, comment_internal: false, assign: false, major_manage: true },
    permissions: { canUpdate: false, canComment: false, canCommentInternal: true, canAssign: true },
  });
  const panel = {
    ticketId: ticket.id, reference: ticket.number, title: ticket.title, status: ticket.status, priority: ticket.priority,
    majorIncident: true, majorStatus: 'declared', stakeholderSummary: '', nextUpdateDueAt: null, updates: [],
    permissions: { canManage: true, canPostUpdate: false, canPostInternal: true },
    access: { read: true, manage: false, post_update: true, post_internal: false },
    links: { problems: [], knownErrors: [], changes: [], changeFreezes: [], cis: [], children: [] }, availableChildIncidents: [], pir: null,
  };
  stubDataSource({
    getTicket: async () => ticket,
    getMajorIncident: async () => panel,
    listAttachments: async () => ({ items: [], limits: { maxBytes: 1024, maxPerEntity: 5 } }),
    listTasks: async () => ({ parent: { type: 'ticket', id: ticket.id }, tasks: [], total: 0, access: { read: true, create: false, manage: false }, permissions: { canManage: false } }),
    listApprovals: async () => ({ parent: { type: 'ticket', id: ticket.id }, approvals: [], total: 0, access: { read: true, request: false, manage: false }, permissions: { canRequest: false } }),
    getForm: async () => ({ id: 'comment', fields: [] }),
  });
  await renderTicketDetailPage({ params: { id: ticket.id }, path: `/tickets/${ticket.id}`, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => document.querySelector('[data-page-title]')?.textContent.includes('Standard access incident'));
  assert.ok(document.querySelector('[data-action="edit"]'), 'standard update=true shows Edit despite legacy canUpdate=false');
  assert.ok(document.querySelector('[data-action="comment"]'), 'standard comment=true shows reply action');
  assert.equal(document.querySelector('[data-action="assign-me"]'), null, 'standard assign=false hides Assign to me despite legacy canAssign=true');
  const major = await waitFor(() => document.querySelector('[data-major-incident-panel]'));
  await waitFor(() => major.querySelector('[data-action="post-major-update"]'));
  assert.ok(major.querySelector('[data-action="post-major-update"]'), 'standard post_update=true shows Post update despite legacy false');
  assert.equal(major.querySelector('[data-action="edit-major"]'), null, 'standard manage=false hides Edit command despite legacy canManage=true');
  assert.equal(major.querySelector('[data-action="undeclare-major"]'), null, 'standard manage=false hides Undeclare');
});

test('service request detail actions and workflow panel consume standard access maps instead of local permission flags', async () => {
  const request = {
    id: 'srv_std_1', reference: 'SR-000777', title: 'Standard access request', description: 'Service request fixture.',
    status: 'new', priority: 'medium', catalogItem: 'other', category: 'other',
    requesterName: 'Rita Requester', requesterEmail: 'rita@example.test', requestedById: 'usr_rita', assetIds: [], assets: [], sla: null,
    access: { read: true, approve: true, reject: true, start: false, fulfill: false, cancel: true, reopen: false },
  };
  stubDataSource({
    listServiceRequests: async () => ({ items: [request], counts: { total: 1 } }),
    getServiceRequest: async () => request,
    actionServiceRequest: async () => request,
    listAttachments: async () => ({ items: [], limits: { maxBytes: 1024, maxPerEntity: 5 } }),
    listTasks: async () => ({ parent: { type: 'service_request', id: request.id }, tasks: [], total: 0, access: { read: true, create: false, manage: false }, permissions: { canManage: false } }),
    listApprovals: async () => ({ parent: { type: 'service_request', id: request.id }, approvals: [], total: 0, access: { read: true, request: false, manage: false }, permissions: { canRequest: false } }),
  });
  await renderServiceRequestsPage({ path: '/service-requests', query: { open: request.id }, params: {}, isCurrent: () => true });
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.ok(modal.querySelector('[data-sr-action="approve"]'), 'standard approve=true shows Approve even with wildcard capabilities');
  assert.ok(modal.querySelector('[data-sr-action="reject"]'), 'standard reject=true shows Reject');
  assert.ok(modal.querySelector('[data-sr-action="cancel"]'), 'standard cancel=true shows Cancel');
  assert.equal(modal.querySelector('[data-sr-action="start"]'), null, 'standard start=false hides Start despite wildcard capabilities');
  assert.equal(modal.querySelector('[data-sr-action="fulfill"]'), null, 'standard fulfill=false hides Fulfil despite wildcard capabilities');
  assert.equal(modal.querySelector('[data-sr-action="reopen"]'), null, 'standard reopen=false hides Reopen');

  const task = {
    id: 'tsk_std', title: 'Standard access task', status: 'todo', checklist: [], checklistTotal: 0, checklistDone: 0,
    access: { read: true, manage: false, complete: false, update: false },
    permissions: { canManage: true, canComplete: true },
  };
  const approval = {
    id: 'apr_std', chainName: 'Standard access approval', mode: 'single', status: 'pending', requestedByName: 'Dana Demo', requestedAt: '2026-12-19T09:00:00Z',
    steps: [{ id: 'ast_std', order: 1, name: 'Step 1', approverType: 'user', approverName: 'Dana Demo', status: 'pending', canDecide: true, access: { decide: false } }],
    access: { read: true, decide: false, cancel: false },
    permissions: { canDecide: true, canCancel: true, isRequester: false },
  };
  stubDataSource({
    listTasks: async () => ({ parent: { type: 'ticket', id: 'tkt_std_1' }, tasks: [task], total: 1, access: { read: true, create: false, manage: false }, permissions: { canManage: true } }),
    listApprovals: async () => ({ parent: { type: 'ticket', id: 'tkt_std_1' }, approvals: [approval], total: 1, access: { read: true, request: false, manage: false }, permissions: { canRequest: true, canManage: true } }),
  });
  const shell = { contentEl: document.createElement('div') };
  document.body.appendChild(shell.contentEl);
  appendWorkflowPanel(shell, { parentType: 'ticket', parentId: 'tkt_std_1' });
  const panel = await waitFor(() => shell.contentEl.querySelector('[data-workflow-panel]'));
  await waitFor(() => panel.querySelector('[data-wf-task-id="tsk_std"]') && panel.querySelector('[data-wf-approval-id="apr_std"]'));
  assert.ok(panel.querySelector('[data-wf-task-id="tsk_std"]'));
  assert.equal(panel.querySelector('[data-wf-action="add-task"]'), null, 'standard task create/manage=false hides Add task despite legacy canManage=true');
  assert.equal(panel.querySelector('[data-wf-action="complete-task"]'), null, 'standard task complete=false hides Complete despite legacy canComplete=true');
  assert.equal(panel.querySelector('[data-wf-action="delete-task"]'), null, 'standard task manage=false hides Delete task');
  assert.equal(panel.querySelector('[data-wf-action="request-approval"]'), null, 'standard approval request=false hides Request approval');
  assert.equal(panel.querySelector('[data-wf-action="decide"]'), null, 'standard step decide=false hides approval decision buttons despite legacy canDecide=true');
  assert.equal(panel.querySelector('[data-wf-action="cancel-approval"]'), null, 'standard approval cancel=false hides Cancel request');
});


test('change and release detail pages consume standard access maps over legacy permission flags', async () => {
  const change = {
    id: 'chg_std', reference: 'CHG-000777', title: 'Standard access change', description: 'Change detail fixture.', reason: 'Policy migration verification.',
    type: 'normal', status: 'approved', risk: 'medium', impact: 'medium', category: 'other',
    plannedStart: '2030-06-10T10:00:00.000Z', plannedEnd: '2030-06-10T12:00:00.000Z', windowLabel: '10 Jun 2030 10:00 - 12:00 UTC',
    assetIds: ['ast_1'], assets: [{ id: 'ast_1', ciNumber: 'CI-000001', name: 'Payroll', type: 'service', lifecycleStatus: 'active' }], assetCount: 1,
    createdById: 'usr_tom', createdByName: 'Tom Becker', submittedAt: '2026-12-01T10:00:00.000Z', submittedById: 'usr_tom', submittedByName: 'Tom Becker',
    decidedAt: '2026-12-02T10:00:00.000Z', decidedById: 'usr_approver', decidedByName: 'Approver', decisionNote: 'Approved',
    startedAt: null, startedById: null, startedByName: null, actualEndAt: null, outcome: null, implementationNotes: null,
    cancelledAt: null, cancelledById: null, cancelledByName: null, cancelReason: null,
    implementationPlan: 'Implement carefully.', rollbackPlan: 'Rollback carefully.', testPlan: 'Test carefully.',
    collisions: [], freezeConflicts: [], events: [], timeline: [], hasCollisions: false, collisionCount: 0, hasFreezeConflict: false, freezeCount: 0,
    selfApproved: false, scope: 'full',
    access: { read: true, update: true, submit: false, approve: false, reject: false, start: true, complete: false, cancel: false },
    permissions: { canEdit: true, canSubmit: true, canApprove: false, canReject: false, canStart: false, canComplete: true, canCancel: true },
  };
  const release = {
    id: 'rel_std', reference: 'REL-000777', name: 'Standard access release', description: 'Release detail fixture.', version: '1.0',
    status: 'ready', plannedStart: '2030-06-10T10:00:00.000Z', plannedEnd: '2030-06-10T12:00:00.000Z', windowLabel: '10 Jun 2030 10:00 - 12:00 UTC',
    ownerId: 'usr_tom', ownerName: 'Tom Becker', supportGroupId: null, supportGroupName: null,
    maintenanceWindowId: null, maintenanceWindow: null, goNoGo: [{ id: 'gng_1', label: 'Reviewed', done: true, notes: '' }],
    actualStart: null, actualEnd: null, outcome: null, outcomeNotes: '', rollbackReason: null, verificationResult: null,
    incidentIds: [], incidents: [], assets: [], collisions: [], freezeConflicts: [], linkedPirs: [], improvementActions: [],
    linkedChanges: [{ id: 'chg_std', reference: 'CHG-000777', title: 'Standard access change', status: 'approved', plannedStart: '2030-06-10T10:00:00.000Z', plannedEnd: '2030-06-10T12:00:00.000Z', assets: [] }],
    events: [], timeline: [], createdAt: '2026-12-01T09:00:00.000Z', updatedAt: '2026-12-19T09:00:00.000Z', archived: false,
    readiness: { hasChanges: true, unapprovedChangeCount: 0, unapprovedChanges: [], goNoGoComplete: true, goNoGoRemaining: 0, collisionCount: 0, freezeConflictCount: 0, canDeploy: true },
    access: { read: true, update: true, manage: true, mark_ready: false, start: true, record_outcome: false, cancel: false, link_pir: false, link_improvement: true },
    permissions: { canEdit: false, canMarkReady: true, canStart: false, canRecordOutcome: false, canCancel: true, canManage: true, canLinkPir: true, canLinkImprovement: false },
  };
  stubDataSource({
    getChange: async () => change,
    getRelease: async () => release,
    listAttachments: async () => ({ items: [], limits: { maxBytes: 1024, maxPerEntity: 5 } }),
    listTasks: async () => ({ parent: { type: 'change', id: change.id }, tasks: [], total: 0, access: { read: true, create: false, manage: false }, permissions: { canManage: false } }),
    listApprovals: async () => ({ parent: { type: 'change', id: change.id }, approvals: [], total: 0, access: { read: true, request: false, manage: false }, permissions: { canRequest: false } }),
  });
  await renderChangeDetailPage({ path: '/changes/chg_std', params: { id: change.id }, query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-page-title]')?.textContent === 'Standard access change');
  assert.ok(document.querySelector('[data-action="edit-change"]'), 'standard change update=true shows Edit despite legacy canEdit=true');
  assert.equal(document.querySelector('[data-action="submit-change"]'), null, 'standard change submit=false hides Submit despite legacy canSubmit=true');
  assert.equal(document.querySelector('[data-action="complete-change"]'), null, 'standard change complete=false hides Record outcome despite legacy canComplete=true');
  assert.equal(document.querySelector('[data-action="cancel-change"]'), null, 'standard change cancel=false hides Cancel despite legacy canCancel=true');

  await renderReleaseDetailPage({ path: '/releases/rel_std', params: { id: release.id }, query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('#release-summary-title'));
  assert.ok(document.querySelector('[data-action="edit-release"]'), 'standard release update=true shows Edit despite legacy canEdit=false');
  assert.ok(document.querySelector('[data-action="start-release"]'), 'standard release start=true shows Start deployment despite legacy canStart=false');
  assert.equal(document.querySelector('[data-action="ready-release"]'), null, 'standard release mark_ready=false hides Mark ready despite legacy canMarkReady=true');
  assert.equal(document.querySelector('[data-action="cancel-release"]'), null, 'standard release cancel=false hides Cancel despite legacy canCancel=true');
  assert.equal(document.querySelector('[data-action="release-create-pir"]'), null, 'standard release link_pir=false hides PIR action despite legacy canLinkPir=true');
  assert.ok(document.querySelector('[data-action="release-create-action"]'), 'standard release link_improvement=true shows improvement action despite legacy canLinkImprovement=false');
});


test('asset and knowledge pages consume standard access maps over conflicting legacy permissions', async () => {
  store.applyContext({
    user: store.state.user,
    tenant: store.state.tenant,
    tenants: [],
    permissions: ['app:tiny_tickets:knowledge.viewPublished'],
    meta: baseMeta(),
    access: catalog(['app:tiny_tickets:knowledge.viewPublished'], {
      asset: { read: true, create: true, update: false, decommission: false, reactivate: false },
      knowledge_article: { read: true, create: false, update: false, publish: false, archive: false },
    }),
  });
  const assetRows = [
    {
      id: 'ast_auth', ciNumber: 'CI-000900', name: 'Scoped payroll service', type: 'service', description: 'Policy migration fixture.',
      lifecycleStatus: 'active', criticality: 'high', environment: 'production', ownerName: 'Tom', supportGroupName: 'Service Desk',
      incidentCount: 0, openIncidentCount: 0, isDecommissioned: false, createdAt: '2026-12-01T00:00:00Z', updatedAt: '2026-12-20T00:00:00Z',
      canEdit: true, canDecommission: false, canReactivate: true,
      access: { read: true, update: false, decommission: true, reactivate: false, upload_attachment: false, delete_attachment: false },
    },
    {
      id: 'ast_retired', ciNumber: 'CI-000901', name: 'Retired payroll service', type: 'service', description: 'Retired fixture.',
      lifecycleStatus: 'decommissioned', criticality: 'low', environment: 'production', ownerName: 'Tom', supportGroupName: 'Service Desk',
      incidentCount: 0, openIncidentCount: 0, isDecommissioned: true, createdAt: '2026-12-01T00:00:00Z', updatedAt: '2026-12-20T00:00:00Z',
      canEdit: true, canDecommission: true, canReactivate: false,
      access: { read: true, update: false, decommission: false, reactivate: true, upload_attachment: false, delete_attachment: false },
    },
  ];
  const assetDetail = {
    ...assetRows[0],
    access: { read: true, update: false, decommission: true, reactivate: false, upload_attachment: false, delete_attachment: false },
    linkedIncidents: [], linkedTotal: 0, goLiveDate: null, endOfSupportDate: null, reviewDate: null, refreshDate: null, lastVerifiedAt: null,
    vendorSupportEndDate: null, complianceStatus: 'compliant', complianceExpiry: null, dependsOnIds: [], customFields: {}, networkInterfaces: [],
  };
  const article = {
    id: 'kb_auth', reference: 'KB-000900', title: 'Standard access article', summary: 'Policy article summary', status: 'draft',
    audience: 'internal', category: 'howto', authorId: 'usr_demo', tags: [], assetIds: [], assets: [],
    updatedAt: '2026-12-20T00:00:00Z',
    access: { read: true, update: false, submit_review: false, publish: true, archive: false, reopen: false, upload_attachment: false, delete_attachment: false },
  };
  const articleDetail = {
    ...article, body: 'Article body used by the standard access DOM proof.',
    events: [], permissions: { canEdit: true, canPublish: false },
  };
  stubDataSource({
    listAssets: async () => ({ rows: assetRows }),
    getAsset: async () => assetDetail,
    listAttachments: async () => ({
      items: [{
        id: 'att_auth', filename: 'evidence.txt', mime: 'text/plain', extension: 'txt', sizeBytes: 10,
        description: 'Fixture', uploadedByName: 'Dana', uploadedAt: '2026-12-20T00:00:00Z', canDelete: true,
        access: { read: true, delete: false },
      }],
      limits: { maxBytes: 1024, maxPerEntity: 5 },
    }),
    listKnowledge: async () => ({ items: [article], counts: { total: 1 } }),
    getKnowledge: async () => articleDetail,
  });

  await renderAssetsPage({ path: '/configuration', query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-asset-id="ast_auth"]'));
  assert.equal(document.querySelector('[data-action="edit-asset"][data-asset-id="ast_auth"]'), null, 'asset update=false hides Edit despite legacy canEdit=true');
  assert.ok(document.querySelector('[data-action="decommission-asset"][data-asset-id="ast_auth"]'), 'asset decommission=true shows Decommission despite legacy canDecommission=false');
  assert.equal(document.querySelector('[data-action="reactivate-asset"][data-asset-id="ast_auth"]'), null, 'asset reactivate=false hides Reactivate despite legacy canReactivate=true');
  assert.equal(document.querySelector('[data-action="decommission-asset"][data-asset-id="ast_retired"]'), null, 'decommissioned asset hides Decommission despite legacy canDecommission=true');
  assert.ok(document.querySelector('[data-action="reactivate-asset"][data-asset-id="ast_retired"]'), 'decommissioned asset shows Reactivate from standard access');
  document.querySelector('[data-action="view-asset"][data-asset-id="ast_auth"]').click();
  await waitFor(() => document.querySelector('.modal.show [data-attachment-id="att_auth"]'));
  assert.equal(document.querySelector('.modal.show [data-att-form]'), null, 'asset upload_attachment=false hides the upload form');
  assert.equal(document.querySelector('.modal.show [data-attachment-action="delete"]'), null, 'attachment access.delete=false hides Delete despite legacy canDelete=true');

  await renderKnowledgePage({ path: '/knowledge', query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-action="open-kb"][data-id="kb_auth"]'));
  assert.equal(document.querySelector('[data-action="new-kb"]'), null, 'knowledge create=false hides New article');
  document.querySelector('[data-action="open-kb"][data-id="kb_auth"]').click();
  await waitFor(() => document.querySelector('.modal.show [data-kb-action="publish"]'));
  assert.equal(document.querySelector('.modal.show [data-kb-action="edit"]'), null, 'knowledge update=false hides Edit despite legacy canEdit=true');
  assert.ok(document.querySelector('.modal.show [data-kb-action="publish"]'), 'knowledge publish=true shows Publish despite legacy canPublish=false');
  assert.equal(document.querySelector('.modal.show [data-kb-action="archive"]'), null, 'knowledge archive=false hides Archive');
  assert.equal(document.querySelector('.modal.show .tt-attachments [data-att-form]'), null, 'knowledge upload_attachment=false hides upload form');
});

test('problem, customer, improvement and saved-view pages consume standard access maps over conflicting legacy permissions', async () => {
  store.applyContext({
    user: store.state.user,
    tenant: store.state.tenant,
    tenants: [],
    permissions: ['app:tiny_tickets:customers.view', 'app:tiny_tickets:contracts.view', 'app:tiny_tickets:views.manage'],
    meta: baseMeta(),
    access: catalog(['app:tiny_tickets:customers.view', 'app:tiny_tickets:contracts.view', 'app:tiny_tickets:views.manage'], {
      problem: { read: true, create: false, update: true, close: false },
      customer_organisation: { read: true, create: false, update: false },
      customer_contact: { read: true, create: false, update: false },
      customer_site: { read: true, create: false, update: false },
      contract: { read: true, create: false, update: false },
      saved_view: { read: true, create: true, update: false, delete: false },
      pir: { read: true, create: true, update: false },
      improvement_action: { read: true, create: true, update: false, delete: false },
      feedback: { read: true },
    }),
  });
  const problem = {
    id: 'prb_auth', reference: 'PRB-000900', title: 'Standard access problem', description: 'Problem detail proof fixture.',
    category: 'application', priority: 'high', status: 'identified', ownerId: 'usr_demo', ownerName: 'Dana Demo', supportGroupId: null,
    assetIds: [], assets: [], incidentIds: [], changeIds: [], linkedIncidents: [], linkedChanges: [], isKnownError: false,
    workaround: '', symptoms: '', rootCause: '', resolutionNotes: '', events: [], archived: false,
    access: { read: true, create: false, update: true, close: false, upload_attachment: false, delete_attachment: false },
    permissions: { canEdit: false, canClose: true, canTransition: true },
  };
  const organisations = [{
    id: 'org_auth', name: 'Standard Access Customer', code: 'STD', status: 'active', accountManagerName: null,
    description: 'Fixture', contactCount: 1, siteCount: 0, contractCount: 1, source: 'manual', directoryScope: null,
    access: { read: true, create: false, update: false, delete: false },
  }];
  const contacts = [{
    id: 'ctc_auth', organisationId: 'org_auth', organisationName: 'Standard Access Customer', name: 'Cora Access',
    email: 'cora.access@example.test', jobTitle: 'Buyer', phone: '', location: '', active: true, vip: false, source: 'manual',
    userId: '', userName: null,
    access: { read: true, create: false, update: false, delete: false },
  }];
  const views = [{
    id: 'view_auth', name: 'Standard access view', description: 'Fixture', icon: 'bi-collection', visibility: 'shared',
    isDefault: true, isSharedDefault: true, isPersonalDefault: false, isEffectiveDefault: true,
    canEdit: true, canDelete: true, sections: [],
    access: { read: true, create: true, manage: true, update: false, delete: false },
  }];
  const pirs = [{
    id: 'pir_auth', ticketId: 'tkt_auth', ticketNumber: 'INC-000900', title: 'Standard access PIR', status: 'draft',
    statusLabel: 'Draft', rootCause: 'Fixture', facilitatorName: 'Dana Demo', updatedAt: '2026-12-20T00:00:00Z',
    access: { read: true, create: true, update: false },
  }];
  const actionsData = {
    items: [{
      id: 'imp_auth', title: 'Standard access action', description: 'Fixture action', sourceType: 'pir', sourceLabel: 'INC-000900',
      priority: 'high', status: 'open', ownerName: 'Dana Demo', dueDate: null, overdue: false, benefit: 'Proof',
      access: { read: true, create: true, update: false, delete: false },
    }],
    summary: { total: 1, open: 1, inProgress: 0, done: 0, overdue: 0, bySource: { pir: 1 } },
  };
  stubDataSource({
    getProblem: async () => problem,
    listAttachments: async () => ({ items: [], limits: { maxBytes: 1024, maxPerEntity: 5 } }),
    listTasks: async () => ({ parent: { type: 'problem', id: problem.id }, tasks: [], total: 0, access: { read: true, create: false, manage: false }, permissions: { canManage: false } }),
    listApprovals: async () => ({ parent: { type: 'problem', id: problem.id }, approvals: [], total: 0, access: { read: true, request: false, manage: false }, permissions: { canRequest: false } }),
    listCustomerOrganisations: async () => organisations,
    listCustomerContacts: async () => contacts,
    listCustomerSites: async () => [],
    listContracts: async () => [],
    listViews: async () => ({ views, defaultViewId: 'view_auth', sharedDefaultViewId: 'view_auth' }),
    getViewResults: async () => ({ view: views[0], total: 0, sections: [] }),
    listFeedback: async () => ({ items: [], summary: { total: 0, responses: 0, pending: 0 } }),
    listPirs: async () => pirs,
    listImprovementActions: async () => actionsData,
  });

  await renderProblemDetailPage({ path: `/problems/${problem.id}`, params: { id: problem.id }, query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-page-title]')?.textContent === problem.title);
  assert.ok(document.querySelector('[data-action="edit-problem"]'), 'problem update=true shows Edit despite legacy canEdit=false');
  assert.equal(document.querySelector('[data-action="close"]'), null, 'problem close=false hides Close despite legacy canClose=true');
  assert.equal(document.querySelector('.tt-attachments [data-att-form]'), null, 'problem upload_attachment=false hides upload form');

  await renderCustomersPage({ query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-customer-org-id="org_auth"]'));
  assert.equal(document.querySelector('[data-action="new-organisation"]'), null, 'customer create=false hides New organisation');
  assert.equal(document.querySelector('[data-action="edit-organisation"]'), null, 'customer update=false hides Edit organisation');
  document.querySelector('[data-customer-tab="contacts"]').click();
  await waitFor(() => document.querySelector('[data-customer-contact-id="ctc_auth"]'));
  assert.equal(document.querySelector('[data-action="new-contact"]'), null, 'contact create=false hides New contact');
  assert.equal(document.querySelector('[data-action="edit-contact"]'), null, 'contact update=false hides Edit contact');

  await renderViewsPage({ query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-view-section="tickets"], .tt-views-layout'));
  await waitFor(() => document.querySelector('[data-action="edit-view"]') === null);
  assert.equal(document.querySelector('[data-action="edit-view"]'), null, 'saved view update=false hides Edit despite legacy canEdit=true');
  assert.equal(document.querySelector('[data-action="delete-view"]'), null, 'saved view delete=false hides Delete despite legacy canDelete=true');
  assert.ok(document.querySelector('[data-action="new-view"]'), 'saved view create=true shows New view');

  await renderImprovementPage({ query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-improvement-action-id="imp_auth"]'));
  assert.ok(document.querySelector('[data-action="new-pir"]'), 'PIR create=true shows New PIR');
  assert.ok(document.querySelector('[data-action="new-action"]'), 'improvement action create=true shows New action');
  assert.equal(document.querySelector('[data-action="edit-pir"]'), null, 'PIR update=false hides Edit PIR');
  assert.equal(document.querySelector('[data-action="edit-action"]'), null, 'improvement action update=false hides Edit action');
  assert.equal(document.querySelector('[data-action="delete-action"]'), null, 'improvement action delete=false hides Delete action');
});
