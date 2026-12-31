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
  const names = ['status', 'priority', 'group', 'groupId', 'assignee', 'openedBy', 'supportGroupId', 'table', 'bucket', 'tab', 'mine', 'audience', 'reviewStatus', 'tag', 'assetId', 'category', 'entityType', 'entityId', 'parentType', 'parentId', 'activeOnly', 'includeInactive', 'manage', 'location', 'organisationId', 'contractId', 'ciId', 'search', 'type', 'risk', 'from', 'to', 'timezone', 'serviceId', 'customerOrganisationId', 'format', 'sourceType', 'severity', 'subscriptionId'];
  const filters = Object.fromEntries(names.map((name) => [name, { field: name, operators: ['eq', 'in'] }]));
  return { filters, search: ['title'], sorts: ['updatedAt', 'createdAt', 'status', 'priority', 'reference', 'name', 'code', 'category', 'plannedStart', 'title', 'score', 'version'], defaultSort: 'updatedAt', defaultOrder: 'desc', defaultLimit: 100, maxLimit: 5000, scopeKinds: ['tenant'], scopeValues: {}, expands: [] };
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
  for (const id of ['app:tiny_tickets:ticket', 'app:tiny_tickets:major_incident', 'app:tiny_tickets:service_request', 'app:tiny_tickets:service_catalog_item', 'app:tiny_tickets:task', 'app:tiny_tickets:approval', 'app:tiny_tickets:knowledge_article', 'app:tiny_tickets:saved_view', 'app:tiny_tickets:support_queue', 'app:tiny_tickets:routing_rule', 'app:tiny_tickets:sla_policy', 'app:tiny_tickets:sla_calendar', 'app:tiny_tickets:sla_level', 'app:tiny_tickets:sla_alert', 'app:tiny_tickets:service_profile', 'app:tiny_tickets:operations_dashboard', 'app:tiny_tickets:attachment', 'app:tiny_tickets:asset', 'app:tiny_tickets:change', 'app:tiny_tickets:change_template', 'app:tiny_tickets:change_calendar_window', 'app:tiny_tickets:release', 'app:tiny_tickets:problem', 'app:tiny_tickets:feedback', 'app:tiny_tickets:pir', 'app:tiny_tickets:improvement_action', 'app:tiny_tickets:vulnerability', 'app:tiny_tickets:customer_organisation', 'app:tiny_tickets:customer_contact', 'app:tiny_tickets:customer_site', 'app:tiny_tickets:contract', 'app:tiny_tickets:report', 'app:tiny_tickets:report_subscription']) {
    ensure(id, {
      browse: method('browse', 'GET', '/api/_placeholder', queryContract()), read: method('read', 'GET', '/api/_placeholder/{id}'),
      dashboard: method('dashboard', 'GET', '/api/_placeholder'), create: method('create', 'POST', '/api/_placeholder'),
      update: method('update', 'PATCH', '/api/_placeholder/{id}'),
      service_owner: method('service_owner', 'GET', '/api/_placeholder'), kpis: method('kpis', 'GET', '/api/_placeholder'),
    });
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
    'app:tiny_tickets:screen.assets': screen('app:tiny_tickets:screen.assets', 'app:tiny_tickets:asset', '/configuration', 'browse', 'tiny-tickets-assets', nav('service_management', 'configuration', 'Configuration items', 'bi-hdd-stack-fill', 30)),
    'app:tiny_tickets:screen.my_cis': screen('app:tiny_tickets:screen.my_cis', 'app:tiny_tickets:asset', '/my-cis', 'browse', 'tiny-tickets-my-cis'),
    'app:tiny_tickets:screen.dcim': screen('app:tiny_tickets:screen.dcim', 'app:tiny_tickets:asset', '/dcim', 'browse', 'tiny-tickets-dcim', nav('service_management', 'dcim', 'DCIM', 'bi-hdd-rack-fill', 50)),
    'app:tiny_tickets:screen.changes': screen('app:tiny_tickets:screen.changes', 'app:tiny_tickets:change', '/changes', 'browse', 'tiny-tickets-changes', nav('service_desk', 'changes', 'Changes', 'bi-arrow-left-right', 30)),
    'app:tiny_tickets:screen.change_new': screen('app:tiny_tickets:screen.change_new', 'app:tiny_tickets:change', '/changes/new', 'create', 'tiny-tickets-change-new'),
    'app:tiny_tickets:screen.change_detail': screen('app:tiny_tickets:screen.change_detail', 'app:tiny_tickets:change', '/changes/:id', 'read', 'tiny-tickets-change-detail'),
    'app:tiny_tickets:screen.change_templates': screen('app:tiny_tickets:screen.change_templates', 'app:tiny_tickets:change_template', '/change-templates', 'browse', 'tiny-tickets-change-templates'),
    'app:tiny_tickets:screen.change_calendar': screen('app:tiny_tickets:screen.change_calendar', 'app:tiny_tickets:change_calendar_window', '/change-calendar', 'browse', 'tiny-tickets-change-calendar'),
    'app:tiny_tickets:screen.problems': screen('app:tiny_tickets:screen.problems', 'app:tiny_tickets:problem', '/problems', 'browse', 'tiny-tickets-problems', nav('service_desk', 'problems', 'Problems', 'bi-life-preserver', 40)),
    'app:tiny_tickets:screen.problem_detail': screen('app:tiny_tickets:screen.problem_detail', 'app:tiny_tickets:problem', '/problems/:id', 'read', 'tiny-tickets-problem-detail'),
    'app:tiny_tickets:screen.releases': screen('app:tiny_tickets:screen.releases', 'app:tiny_tickets:release', '/releases', 'browse', 'tiny-tickets-releases', nav('service_desk', 'releases', 'Releases', 'bi-rocket-takeoff', 31)),
    'app:tiny_tickets:screen.release_detail': screen('app:tiny_tickets:screen.release_detail', 'app:tiny_tickets:release', '/releases/:id', 'read', 'tiny-tickets-release-detail'),
    'app:tiny_tickets:screen.improvement': screen('app:tiny_tickets:screen.improvement', 'app:tiny_tickets:improvement_action', '/improvement', 'browse', 'tiny-tickets-improvement'),
    'app:tiny_tickets:screen.improvement_report': screen('app:tiny_tickets:screen.improvement_report', 'app:tiny_tickets:improvement_action', '/reports/improvement', 'browse', 'tiny-tickets-improvement-report'),
    'app:tiny_tickets:screen.customers': screen('app:tiny_tickets:screen.customers', 'app:tiny_tickets:customer_organisation', '/customers', 'browse', 'tiny-tickets-customers', nav('data', 'customers', 'Customers', 'bi-buildings', 85)),
    'app:tiny_tickets:screen.reports': screen('app:tiny_tickets:screen.reports', 'app:tiny_tickets:report', '/reports', 'service_owner', 'tiny-tickets-reports', nav('reports', 'reports', 'Reports', 'bi-graph-up-arrow', 10)),
    'app:tiny_tickets:screen.report_kpis': screen('app:tiny_tickets:screen.report_kpis', 'app:tiny_tickets:report', '/reports/kpis', 'kpis', 'tiny-tickets-report-kpis'),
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
            { screen: 'app:tiny_tickets:screen.changes', key: 'changes', route: '/changes', href: '#/changes', label: 'Changes', labelKey: '', icon: 'bi-arrow-left-right' },
            { screen: 'app:tiny_tickets:screen.releases', key: 'releases', route: '/releases', href: '#/releases', label: 'Releases', labelKey: '', icon: 'bi-rocket-takeoff' },
            { screen: 'app:tiny_tickets:screen.problems', key: 'problems', route: '/problems', href: '#/problems', label: 'Problems', labelKey: '', icon: 'bi-life-preserver' },
          ],
        }, {
          id: 'service_management', label: 'Service management', labelKey: '', icon: 'bi-diagram-3', links: [
            { screen: 'app:tiny_tickets:screen.assets', key: 'configuration', route: '/configuration', href: '#/configuration', label: 'Configuration items', labelKey: '', icon: 'bi-hdd-stack-fill' },
            { screen: 'app:tiny_tickets:screen.dcim', key: 'dcim', route: '/dcim', href: '#/dcim', label: 'DCIM', labelKey: '', icon: 'bi-hdd-rack-fill' },
          ],
        }, {
          id: 'data', label: 'Data', labelKey: '', icon: 'bi-database', links: [
            { screen: 'app:tiny_tickets:screen.routing_rules', key: 'routing_rules', route: '/data/routing', href: '#/data/routing', label: 'Routing rules', labelKey: '', icon: 'bi-signpost-split-fill' },
            { screen: 'app:tiny_tickets:screen.support_queues', key: 'support_queues', route: '/data/support-queues', href: '#/data/support-queues', label: 'Support queues', labelKey: '', icon: 'bi-inboxes-fill' },
            { screen: 'app:tiny_tickets:screen.customers', key: 'customers', route: '/customers', href: '#/customers', label: 'Customers', labelKey: '', icon: 'bi-buildings' },
          ],
        }, {
          id: 'reports', label: 'Reports', labelKey: '', icon: 'bi-graph-up-arrow', links: [
            { screen: 'app:tiny_tickets:screen.reports', key: 'reports', route: '/reports', href: '#/reports', label: 'Reports', labelKey: '', icon: 'bi-graph-up-arrow' },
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
  if (path === '/api/assets' && method === 'GET') return { total: 0, rows: [] };
  if (path === '/api/assets/ast_1') return { data: { id: 'ast_1', ciNumber: 'CI-001', name: 'Payroll', type: 'service', lifecycleStatus: 'active', criticality: 'high', environment: 'production', assetIds: [], dependsOnIds: [], dependencies: [], linkedIncidents: [], linkedTotal: 0, access: { read: true, update: false, decommission: false, reactivate: false }, permissions: {} } };
  if (path === '/api/changes/calendar') return { data: { changes: [], windows: [], releases: [] } };
  if (path === '/api/changes' && method === 'GET') return { data: { scope: 'full', ownedCiCount: 0, counts: { current: 0, upcoming: 0, past: 0 }, collisionCount: 0, bucket: 'current', total: 0, rows: [] } };
  if (path === '/api/changes' && method === 'POST') return { data: { id: 'chg_1', reference: 'CHG-000001', title: 'Projection change', status: 'draft' } };
  if (path === '/api/change-templates') return { data: [] };
  if (path === '/api/change-calendar/windows') return { data: [] };
  if (path === '/api/releases' && method === 'GET') return { data: { counts: {}, summary: {}, tab: 'all', total: 0, rows: [] } };
  if (path === '/api/problems' && method === 'GET') return { data: { counts: { open: 0, knownErrors: 0, past: 0 }, bucket: 'open', total: 0, rows: [] } };
  if (path === '/api/pirs') return { data: { items: [], total: 0 } };
  if (path === '/api/improvement-actions') return { data: { items: [], summary: {}, total: 0 } };
  if (path === '/api/feedback') return { data: { items: [], summary: {} } };
  if (path.startsWith('/api/customers/')) return { data: [] };
  if (path === '/api/reports/service-owner') return { data: { ownedCiCount: 0, ownedServiceCount: 0, cmdbHealth: {}, services: [], kcsMissingCoverage: [], backlog: {}, satisfaction: null, vulnerabilities: { summary: {}, findings: [], importedCount: 0 } } };
  if (path === '/api/reports/kpis') return { data: { kpis: {}, scope: {}, filters: {}, metricFormats: {}, filterOptions: {}, definitions: [], generatedAt: '', customerDetails: { organisations: [], contracts: [] } } };
  if (path === '/api/reports/subscriptions' && method === 'GET') return { data: { items: [], total: 0 } };
  if (path === '/api/reports/runs') return { data: { items: [], total: 0 } };
  if (path === '/api/reports/definitions') return { data: [] };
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
  dataSource.getContext = async () => ({ user: store.state.user, tenant: store.state.tenant, permissions: store.state.permissions, meta: store.state.meta, csrfToken: 'csrf-test' });
  router = new Router();
  runtime = createFrameworkRuntime({ router, dataSource });
});

afterEach(() => {
  dataSource.callAppMethod = originalCallAppMethod;
  dataSource.getForm = originalGetForm;
  delete dataSource.getEffectiveAccess;
  delete dataSource.getContext;
  clearFrameworkSlots();
  clearTinyTicketsDataContext();
});

test('Tiny Tickets framework slots mount dashboard, incidents, requests, knowledge, views, routing, queues, SLA, services, dossier and operations through projected methods', async () => {
  for (const id of ['tiny-tickets-dashboard', 'tiny-tickets-tickets', 'tiny-tickets-ticket-new', 'tiny-tickets-ticket-detail', 'tiny-tickets-views', 'tiny-tickets-service-requests', 'tiny-tickets-knowledge', 'tiny-tickets-routing', 'tiny-tickets-support-queues', 'tiny-tickets-sla', 'tiny-tickets-services', 'tiny-tickets-service-profile', 'tiny-tickets-operations', 'tiny-tickets-assets', 'tiny-tickets-my-cis', 'tiny-tickets-dcim', 'tiny-tickets-changes', 'tiny-tickets-change-new', 'tiny-tickets-change-detail', 'tiny-tickets-change-templates', 'tiny-tickets-change-calendar', 'tiny-tickets-problems', 'tiny-tickets-problem-detail', 'tiny-tickets-releases', 'tiny-tickets-release-detail', 'tiny-tickets-improvement', 'tiny-tickets-improvement-report', 'tiny-tickets-customers', 'tiny-tickets-reports', 'tiny-tickets-report-kpis']) {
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
    ['/configuration', '/api/assets', '[data-framework-nav="configuration"]'],
    ['/dcim', '/api/assets', '[data-framework-nav="dcim"]'],
    ['/changes', '/api/changes', '[data-framework-nav="changes"]'],
    ['/change-templates', '/api/change-templates'],
    ['/change-calendar', '/api/changes/calendar'],
    ['/problems', '/api/problems', '[data-framework-nav="problems"]'],
    ['/releases', '/api/releases', '[data-framework-nav="releases"]'],
    ['/customers', '/api/customers/organisations', '[data-framework-nav="customers"]'],
    ['/reports', '/api/reports/service-owner', '[data-framework-nav="reports"]'],
    ['/reports/kpis', '/api/reports/kpis'],
    ['/improvement', '/api/feedback'],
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
  for (const name of ['listTickets', 'getDashboard', 'listTasks', 'listApprovals', 'listServiceRequests', 'getServiceCatalog', 'listRoutingRules', 'listSupportQueues', 'listSlaCalendars', 'getSlaPolicy', 'listServiceProfiles', 'getOperationsDashboard', 'listKnowledge', 'listViews', 'listAttachments', 'uploadAttachment', 'downloadAttachment', 'listAssets', 'getAsset', 'createAsset', 'updateAsset', 'decommissionAsset', 'reactivateAsset', 'listChanges', 'getChange', 'createChange', 'updateChange', 'submitChange', 'approveChange', 'rejectChange', 'startChange', 'completeChange', 'cancelChange', 'listChangeTemplates', 'createChangeTemplate', 'updateChangeTemplate', 'deactivateChangeTemplate', 'listCalendarWindows', 'createCalendarWindow', 'updateCalendarWindow', 'deleteCalendarWindow', 'listReleases', 'getRelease', 'createRelease', 'updateRelease', 'markReleaseReady', 'startRelease', 'recordReleaseOutcome', 'cancelRelease', 'listFeedback', 'listPirs', 'getPir', 'createPir', 'updatePir', 'listImprovementActions', 'createImprovementAction', 'updateImprovementAction', 'deleteImprovementAction', 'listCustomerOrganisations', 'createCustomerOrganisation', 'updateCustomerOrganisation', 'listCustomerContacts', 'createCustomerContact', 'updateCustomerContact', 'listCustomerSites', 'createCustomerSite', 'updateCustomerSite', 'listContracts', 'createContract', 'updateContract', 'listProblems', 'getProblem', 'createProblem', 'updateProblem', 'transitionProblem', 'getServiceOwnerReport', 'getReportDefinitions', 'getKpiReport', 'kpiReportExportUrl', 'getChangeCalendar', 'getReportSubscriptionsOverview', 'createReportSubscription', 'updateReportSubscription', 'deleteReportSubscription', 'runReportSubscription', 'listReportRuns']) {
    assert.equal(typeof dataSource[name], 'undefined', `legacy dataSource method removed: ${name}`);
  }
  assert.equal(typeof dataSource.getPublicKnowledgeFeedback, 'function', 'public knowledge feedback method remains on public dataSource');
  assert.equal(typeof dataSource.getFeedback, 'function', 'public closure feedback view method remains on public dataSource');
  assert.equal(typeof dataSource.submitFeedback, 'function', 'public closure feedback submit method remains on public dataSource');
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
  await tinyTicketsDataSource.listAssets();
  await tinyTicketsDataSource.listChanges({ table: '1', bucket: 'current', limit: 25, offset: 0, search: 'payroll' });
  await tinyTicketsDataSource.listChangeTemplates(true);
  await tinyTicketsDataSource.getChangeCalendar('2040-01-01', '2040-01-31');
  await tinyTicketsDataSource.createChange({ title: 'Change' });
  await tinyTicketsDataSource.listReleases({ table: '1', tab: 'active' });
  await tinyTicketsDataSource.createPir({ title: 'PIR' });
  await tinyTicketsDataSource.createCustomerOrganisation({ name: 'Acme' });
  await tinyTicketsDataSource.getServiceOwnerReport('ast_1');
  await tinyTicketsDataSource.getKpiReport({ from: '2040-01-01', to: '2040-12-31', timezone: 'UTC' });
  await tinyTicketsDataSource.listReportRuns({ limit: 25 });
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
  assert.equal(calls[6].operation, 'listAssets');
  assert.equal(calls[7].operation, 'listChanges');
  assert.deepEqual(calls[7].options.query, { table: '1', bucket: 'current', limit: 25, offset: 0, search: 'payroll' });
  assert.equal(calls[8].operation, 'listChangeTemplates');
  assert.deepEqual(calls[8].options.query, { includeInactive: '1' });
  assert.equal(calls[9].operation, 'getChangeCalendar');
  assert.deepEqual(calls[9].options.query, { from: '2040-01-01', to: '2040-01-31' });
  assert.equal(calls[10].operation, 'createChange');
  assert.deepEqual(calls[10].options.body, { title: 'Change' });
  assert.equal(calls[11].operation, 'listReleases');
  assert.deepEqual(calls[11].options.query, { table: '1', tab: 'active' });
  assert.equal(calls[12].operation, 'createPir');
  assert.equal(calls[13].operation, 'createCustomerOrganisation');
  assert.equal(calls[14].operation, 'getServiceOwnerReport');
  assert.deepEqual(calls[14].options.query, { serviceId: 'ast_1' });
  assert.equal(calls[15].operation, 'getKpiReport');
  assert.deepEqual(calls[15].options.query, { from: '2040-01-01', to: '2040-12-31', timezone: 'UTC' });
  assert.equal(calls[16].operation, 'listReportRuns');
  assert.deepEqual(calls[16].options.query, { limit: 25 });
  assert.equal(typeof tinyTicketsDataSource.kpiReportExportUrl({ from: '2040-01-01' }), 'string', 'KPI export URL helper remains synchronous');
});
