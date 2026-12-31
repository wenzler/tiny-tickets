import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { Router } = await import('../../public/assets/js/core/router.js');
const { createFrameworkRuntime } = await import('../../public/assets/js/framework/index.js');
const { clearFrameworkSlots, hasFrameworkSlot } = await import('../../public/assets/js/framework/slots.js');
const { registerTinyTicketsSlots } = await import('../../public/assets/js/ui/tiny-tickets/slots.js');
const { TINY_TICKETS_DATA_CALLS, tinyTicketsDataSource, setTinyTicketsDataContext, clearTinyTicketsDataContext } = await import('../../public/assets/js/ui/tiny-tickets/data.js');

function field(name, extra = {}) {
  return { name, type: 'string', source: 'stored', readable: true, writable: false, redacted: false, projected: true, deniedWrite: false, ...extra };
}
function queryContract() {
  const names = ['status', 'priority', 'group', 'assignee', 'openedBy', 'supportGroupId', 'table', 'mine', 'audience', 'reviewStatus', 'tag', 'assetId', 'category', 'entityType', 'entityId', 'parentType', 'parentId', 'activeOnly', 'manage', 'location', 'organisationId', 'contractId', 'ciId', 'search'];
  const filters = Object.fromEntries(names.map((name) => [name, { field: name, operators: ['eq', 'in'] }]));
  return { filters, search: ['title'], sorts: ['updatedAt', 'createdAt', 'status', 'priority', 'reference', 'name', 'code', 'category'], defaultSort: 'updatedAt', defaultOrder: 'desc', defaultLimit: 50, maxLimit: 100, scopeKinds: ['tenant'], scopeValues: {}, expands: [] };
}
function method(operation, httpMethod, path, query = null) {
  return {
    id: operation, operation, httpMethod, path, classification: 'method', allowed: true, reason: 'allowed', query,
    fields: { fields: { id: field('id'), name: field('name'), title: field('title'), status: field('status') }, readableFields: ['id', 'name', 'title', 'status'], writableFields: [], redactedFields: [], deniedWriteFields: [], projectedFields: [] },
    obligations: [], requiresApproval: false, fourEyes: false, auditRequired: false, action: null, ui: {},
  };
}
function screen(id, object, route, operation, component, nav = null) {
  return {
    id, object, kind: 'custom', title: id, subtitle: '', form: null, template: null,
    slots: [{ id: `${id}_slot`, region: 'main', component, kind: 'custom', label: component, metadata: {} }],
    metadata: { route, operation }, route, operation, allowed: true, reason: 'allowed', navigation: nav,
  };
}
function makeProjection() {
  const objects = {};
  for (const [name, call] of Object.entries(TINY_TICKETS_DATA_CALLS)) {
    const path = '/api' + call.path;
    objects[name] = {
      id: name, label: name, fields: { id: field('id'), name: field('name'), title: field('title'), status: field('status') }, access: {},
      methods: { [name]: method(name, call.verb, path, call.verb === 'GET' && call.query ? queryContract() : null) }, actions: [],
    };
  }
  const ensure = (id, methods) => {
    objects[id] = { id, label: id, fields: { id: field('id'), name: field('name'), title: field('title'), status: field('status') }, access: {}, methods, actions: [] };
  };
  for (const id of ['app:tiny_tickets:ticket', 'app:tiny_tickets:major_incident', 'app:tiny_tickets:service_request', 'app:tiny_tickets:service_catalog_item', 'app:tiny_tickets:task', 'app:tiny_tickets:approval', 'app:tiny_tickets:knowledge_article', 'app:tiny_tickets:saved_view', 'app:tiny_tickets:support_queue', 'app:tiny_tickets:routing_rule', 'app:tiny_tickets:sla_policy', 'app:tiny_tickets:sla_calendar', 'app:tiny_tickets:sla_level', 'app:tiny_tickets:sla_alert', 'app:tiny_tickets:service_profile', 'app:tiny_tickets:operations_dashboard', 'app:tiny_tickets:attachment']) {
    ensure(id, { browse: method('browse', 'GET', '/api/_placeholder', queryContract()), read: method('read', 'GET', '/api/_placeholder/{id}'), dashboard: method('dashboard', 'GET', '/api/_placeholder'), create: method('create', 'POST', '/api/_placeholder') });
  }
  const nav = (group, key, label, icon, order) => ({ group, key, label, icon, order });
  const screens = {
    'app:tiny_tickets:screen.dashboard': screen('app:tiny_tickets:screen.dashboard', 'app:tiny_tickets:ticket', '/dashboard', 'dashboard', 'tiny-tickets-dashboard', nav('service_desk', 'dashboard', 'Dashboard', 'bi-grid-1x2-fill', 10)),
    'app:tiny_tickets:screen.tickets': screen('app:tiny_tickets:screen.tickets', 'app:tiny_tickets:ticket', '/tickets', 'browse', 'tiny-tickets-tickets', nav('service_desk', 'tickets', 'Incidents', 'bi-ticket-perforated-fill', 20)),
    'app:tiny_tickets:screen.ticket_new': screen('app:tiny_tickets:screen.ticket_new', 'app:tiny_tickets:ticket', '/tickets/new', 'create', 'tiny-tickets-ticket-new'),
    'app:tiny_tickets:screen.ticket_detail': screen('app:tiny_tickets:screen.ticket_detail', 'app:tiny_tickets:ticket', '/tickets/:id', 'read', 'tiny-tickets-ticket-detail'),
    'app:tiny_tickets:screen.views': screen('app:tiny_tickets:screen.views', 'app:tiny_tickets:saved_view', '/views', 'browse', 'tiny-tickets-views', nav('service_desk', 'views', 'Views', 'bi-collection', 15)),
    'app:tiny_tickets:screen.service_requests': screen('app:tiny_tickets:screen.service_requests', 'app:tiny_tickets:service_request', '/service-requests', 'browse', 'tiny-tickets-service-requests', nav('service_desk', 'service_requests', 'Service requests', 'bi-cart-check', 50)),
    'app:tiny_tickets:screen.knowledge': screen('app:tiny_tickets:screen.knowledge', 'app:tiny_tickets:knowledge_article', '/knowledge', 'browse', 'tiny-tickets-knowledge', nav('service_desk', 'knowledge', 'Knowledge', 'bi-journal-bookmark', 60)),
    'app:tiny_tickets:screen.routing_rules': screen('app:tiny_tickets:screen.routing_rules', 'app:tiny_tickets:routing_rule', '/data/routing', 'browse', 'tiny-tickets-routing', nav('data', 'routing_rules', 'Routing rules', 'bi-signpost-split-fill', 20)),
    'app:tiny_tickets:screen.support_queues': screen('app:tiny_tickets:screen.support_queues', 'app:tiny_tickets:support_queue', '/data/support-queues', 'browse', 'tiny-tickets-support-queues', nav('data', 'support_queues', 'Support queues', 'bi-inboxes-fill', 30)),
    'app:tiny_tickets:screen.sla': screen('app:tiny_tickets:screen.sla', 'app:tiny_tickets:sla_policy', '/sla', 'read', 'tiny-tickets-sla', nav('service_management', 'sla', 'SLA & calendars', 'bi-hourglass-split', 45)),
    'app:tiny_tickets:screen.services': screen('app:tiny_tickets:screen.services', 'app:tiny_tickets:service_profile', '/services', 'browse', 'tiny-tickets-services', nav('service_management', 'services', 'Services', 'bi-diagram-3', 40)),
    'app:tiny_tickets:screen.service_profile': screen('app:tiny_tickets:screen.service_profile', 'app:tiny_tickets:service_profile', '/services/:id', 'read', 'tiny-tickets-service-profile'),
    'app:tiny_tickets:screen.operations': screen('app:tiny_tickets:screen.operations', 'app:tiny_tickets:operations_dashboard', '/reports/operations', 'read', 'tiny-tickets-operations'),
  };
  return {
    schema: 'tiny-tickets-effective-access-v1', schemaVersion: 1, contextFingerprint: 'fp-tt', etag: 'etag-tt',
    actor: { id: 'usr_desk', kind: 'user', actorless: false, tenantId: 'ten_1', tenantSlug: 'northwind', teamIds: [], memberTeamIds: [], managerTeamIds: [], managedTeamIds: [], teamSubtreeIds: [], activeTeamId: null },
    context: { app: 'tiny_tickets', workspaceId: null, workspaceType: null, objectType: null, objectId: null, screen: null, operation: null, activeTeamId: null, scope: {}, hasQuery: false, hasInput: false, fingerprint: 'fp-tt' },
    cache: { key: 'cache-tt', hit: false, epoch: 1, ttlSeconds: 60, dependencies: [], versions: {} },
    apps: {
      tiny_tickets: {
        id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', icon: 'bi-ticket-perforated-fill', enabled: true, schemaVersion: 1, modelVersion: '2026.12',
        landing: { screen: 'app:tiny_tickets:screen.dashboard', route: '/dashboard' },
        tree: [{ id: 'app:tiny_tickets:ticket', label: 'Incidents', icon: 'bi-ticket-perforated-fill', scope: 'tenant', children: [] }],
        navigation: [{
          id: 'service_desk', label: 'Service desk', labelKey: '', icon: 'bi-life-preserver', links: [
            { screen: 'app:tiny_tickets:screen.dashboard', key: 'dashboard', route: '/dashboard', href: '#/dashboard', label: 'Dashboard', labelKey: '', icon: 'bi-grid-1x2-fill' },
            { screen: 'app:tiny_tickets:screen.tickets', key: 'tickets', route: '/tickets', href: '#/tickets', label: 'Incidents', labelKey: '', icon: 'bi-ticket-perforated-fill' },
          ],
        }, {
          id: 'data', label: 'Data', labelKey: '', icon: 'bi-database', links: [
            { screen: 'app:tiny_tickets:screen.routing_rules', key: 'routing_rules', route: '/data/routing', href: '#/data/routing', label: 'Routing rules', labelKey: '', icon: 'bi-signpost-split-fill' },
            { screen: 'app:tiny_tickets:screen.support_queues', key: 'support_queues', route: '/data/support-queues', href: '#/data/support-queues', label: 'Support queues', labelKey: '', icon: 'bi-inboxes-fill' },
          ],
        }],
        objects,
        screens,
      },
    },
    routes: {},
  };
}

const calls = [];
const originalCallAppMethod = dataSource.callAppMethod;
const originalGetForm = dataSource.getForm;
function dispatchCall(args = {}) {
  calls.push({ path: args.path, httpMethod: args.httpMethod, query: args.query });
  const path = String(args.path || '');
  const method = String(args.httpMethod || 'GET').toUpperCase();
  if (path === '/api/tickets/dashboard') return { data: { stats: { open: 0, unassigned: 0, breached: 0, atRisk: 0, resolvedToday: 0, majorOpen: 0, myOpen: 0, byStatus: {}, byPriority: {} }, recent: [], attention: [], myOpen: [], majorIncidents: [] } };
  if (path === '/api/tickets' && method === 'GET') return { total: 0, rows: [] };
  if (path === '/api/tickets/tkt_1') return { data: { id: 'tkt_1', number: 'INC-000001', title: 'Projection incident', description: 'Ticket detail slot fixture.', status: 'new', priority: 'medium', category: 'software', impact: 'medium', urgency: 'medium', channel: 'portal', requester: { name: 'Rita', email: 'rita@example.test' }, requesterName: 'Rita', requesterEmail: 'rita@example.test', groupId: null, assigneeId: null, assetIds: [], comments: [], events: [], timeline: [], access: { read: true, update: false, comment: true, comment_internal: false, assign: false, major_manage: false }, permissions: {}, version: 1, createdAt: '2026-01-01T00:00:00Z', updatedAt: '2026-01-01T00:00:00Z' } };
  if (path === '/api/tasks') return { data: { parent: { type: 'ticket', id: 'tkt_1' }, tasks: [], total: 0, permissions: { canManage: false } } };
  if (path === '/api/approvals') return { data: { parent: { type: 'ticket', id: 'tkt_1' }, approvals: [], total: 0, permissions: { canRequest: false, canManage: false } } };
  if (path === '/api/attachments') return { data: { items: [], limits: {} } };
  if (path === '/api/service-requests') return { data: { items: [], counts: { total: 0 }, catalog: [] } };
  if (path === '/api/service-catalog') return { data: { items: [], permissions: { canManage: false } } };
  if (path === '/api/knowledge') return { data: { items: [], counts: {} } };
  if (path === '/api/views') return { data: { views: [], defaultViewId: null, sharedDefaultViewId: null } };
  if (path === '/api/routing-rules') return { total: 0, rows: [] };
  if (path === '/api/support-queues') return { data: { queues: [], mailAccounts: [], routingStrategies: [], permissions: { canManage: true } } };
  if (path === '/api/sla-calendars') return { data: { items: [] } };
  if (path === '/api/sla-policy') return { data: { incidentPauseStatuses: [], requestPauseStatuses: [], changePauseStatuses: [], requestResponseMinutes: {}, requestFulfilmentMinutes: {}, changeImplementationMinutes: {}, nearBreachPercent: 20 } };
  if (path === '/api/sla-alerts') return { data: { items: [], total: 0, counts: {} } };
  if (path === '/api/sla-levels') return { data: { levels: [] } };
  if (path === '/api/services') return { data: { items: [] } };
  if (path === '/api/operations/dashboard') return { data: { metrics: {}, risks: [], serviceHealth: [], workload: { groups: [], assignees: [] }, priorityIncidents: [], activeChanges: [], satisfaction: {}, vulnerabilities: { summary: {} } } };
  return { data: {} };
}

let runtime = null;
let router = null;
async function navigate(path) {
  window.location.hash = `#${path}`;
  await router.resolve();
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = {
    app: { name: 'Tiny Tickets', version: '1.12.0' },
    workspacePlugins: { available: { tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: true, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' } }, enabled: ['tiny_tickets'], canManage: true },
    platform: { canAccessSetup: true },
    roles: [], groups: [{ id: 'grp_1', name: 'Service Desk', code: 'SERVICE-DESK', active: true }], assignableUsers: [{ id: 'usr_desk', name: 'Dana Desk', email: 'desk@example.test', active: true }],
    assets: [{ id: 'ast_1', ciNumber: 'CI-001', name: 'Payroll', label: 'CI-001 - Payroll', active: true }], ownedAssets: [], timezones: ['UTC'],
    statuses: [{ id: 'new', label: 'New' }], priorities: [{ id: 'medium', label: 'Medium' }], activeStatuses: ['new'], categories: [], complianceStatuses: [],
    slaSupportGroups: [], slaAssets: [], slaContracts: [], slaPriorities: [], slaChangeTypes: [], slaRequestStatuses: [],
    taskPermissions: { view: true, manage: true }, approvalPermissions: { view: true, request: true, decide: true, manage: true }, taskStatuses: [], approvalModes: [], workflowParentTypes: [],
    governance: { permissions: {}, compliancePermissions: {} },
  };
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC', brandColor: '#4f8cff' };
  store.state.user = { id: 'usr_desk', name: 'Dana Desk', email: 'desk@example.test', roles: ['app:tiny_tickets:incident_manager'], roleLabel: 'Incident Manager', assignments: [] };
  clearFrameworkSlots();
  registerTinyTicketsSlots();
  calls.length = 0;
  dataSource.getEffectiveAccess = async () => makeProjection();
  dataSource.callAppMethod = async (args) => dispatchCall(args);
  dataSource.getForm = async (name) => ({ id: name, fields: [] });
  router = new Router();
  runtime = createFrameworkRuntime({ router, dataSource });
});

afterEach(() => {
  dataSource.callAppMethod = originalCallAppMethod;
  dataSource.getForm = originalGetForm;
  delete dataSource.getEffectiveAccess;
  clearFrameworkSlots();
  clearTinyTicketsDataContext();
});

test('Tiny Tickets framework slots mount dashboard, incidents, requests, knowledge, views, routing, queues, SLA, services, dossier and operations through projected methods', async () => {
  for (const id of ['tiny-tickets-dashboard', 'tiny-tickets-tickets', 'tiny-tickets-ticket-new', 'tiny-tickets-ticket-detail', 'tiny-tickets-views', 'tiny-tickets-service-requests', 'tiny-tickets-knowledge', 'tiny-tickets-routing', 'tiny-tickets-support-queues', 'tiny-tickets-sla', 'tiny-tickets-services', 'tiny-tickets-service-profile', 'tiny-tickets-operations']) {
    assert.equal(hasFrameworkSlot(id), true, `Tiny Tickets slot registered: ${id}`);
  }
  await runtime.bootstrap(router);
  const checks = [
    ['/dashboard', '/api/tickets/dashboard', '[data-framework-nav="dashboard"]'],
    ['/tickets', '/api/tickets', '[data-framework-nav="tickets"]'],
    ['/views', '/api/views'],
    ['/service-requests', '/api/service-requests'],
    ['/knowledge', '/api/knowledge'],
    ['/data/routing', '/api/routing-rules', '[data-framework-nav="routing_rules"]'],
    ['/data/support-queues', '/api/support-queues', '[data-framework-nav="support_queues"]'],
    ['/sla', '/api/sla-calendars'],
    ['/services', '/api/services'],
    ['/reports/operations', '/api/operations/dashboard'],
    ['/tickets/tkt_1', '/api/tickets/tkt_1'],
  ];
  for (const [path, apiPath, navSelector] of checks) {
    calls.length = 0;
    await navigate(path);
    await waitFor(() => document.querySelector('[data-page-body]'));
    await waitFor(() => calls.some((call) => call.path === apiPath && call.httpMethod === 'GET'));
    if (navSelector) assert.ok(document.querySelector(navSelector), `projected nav visible: ${navSelector}`);
  }
  calls.length = 0;
  await navigate('/tickets/new');
  await waitFor(() => document.querySelector('[data-page-body]'));
});

test('Tiny Tickets projected data adapter maps multipart upload, downloads, conflict bodies and public methods while legacy methods are removed', async () => {
  for (const name of ['listTickets', 'getDashboard', 'listTasks', 'listApprovals', 'listServiceRequests', 'getServiceCatalog', 'listRoutingRules', 'listSupportQueues', 'listSlaCalendars', 'getSlaPolicy', 'listServiceProfiles', 'getOperationsDashboard', 'listKnowledge', 'listViews', 'listAttachments', 'uploadAttachment', 'downloadAttachment']) {
    assert.equal(typeof dataSource[name], 'undefined', `legacy dataSource method removed: ${name}`);
  }
  assert.equal(typeof dataSource.getPublicKnowledgeFeedback, 'function', 'public knowledge feedback method remains on public dataSource');
  const objects = {};
  for (const [name, call] of Object.entries(TINY_TICKETS_DATA_CALLS)) {
    objects[name] = { id: name, methods: { [name]: { operation: name, httpMethod: call.verb, path: '/api' + call.path } } };
  }
  const calls = [];
  setTinyTicketsDataContext({
    methodClient: {
      projection: { apps: { tiny_tickets: { objects } } },
      invoke: async (appId, objectId, operation, options = {}) => { calls.push({ appId, objectId, operation, options }); return { data: { ok: true } }; },
    },
  });
  const file = new File(['hello'], 'note.txt', { type: 'text/plain' });
  await tinyTicketsDataSource.uploadAttachment('ticket', 'tkt_1', file, 'Note');
  await tinyTicketsDataSource.downloadAttachment('att_1');
  await tinyTicketsDataSource.linkMajorIncidentChild('tkt_1', 'tkt_2');
  await tinyTicketsDataSource.setDefaultView('view_1', false);
  await tinyTicketsDataSource.getServiceCatalog({ location: 'London' }, true);
  await tinyTicketsDataSource.restoreKnowledgeVersion('kb_1', 3);
  assert.equal(calls[0].operation, 'uploadAttachment');
  assert.equal(calls[0].options.body instanceof FormData, true);
  assert.equal(calls[0].options.body.get('entityType'), 'ticket');
  assert.equal(calls[0].options.body.get('entityId'), 'tkt_1');
  assert.equal(calls[0].options.body.get('description'), 'Note');
  assert.equal(calls[0].options.body.get('file').name, 'note.txt');
  assert.equal(calls[1].operation, 'downloadAttachment');
  assert.equal(calls[1].options.download, true);
  assert.deepEqual(calls[1].options.params, { id: 'att_1' });
  assert.equal(calls[2].operation, 'linkMajorIncidentChild');
  assert.deepEqual(calls[2].options.params, { id: 'tkt_1' });
  assert.deepEqual(calls[2].options.body, { ticketId: 'tkt_2' });
  assert.equal(calls[3].operation, 'setDefaultView');
  assert.deepEqual(calls[3].options.body, { default: false });
  assert.equal(calls[4].operation, 'getServiceCatalog');
  assert.deepEqual(calls[4].options.query, { location: 'London', manage: '1' });
  assert.equal(calls[5].operation, 'restoreKnowledgeVersion');
  assert.deepEqual(calls[5].options.params, { id: 'kb_1', version: '3' });
});
