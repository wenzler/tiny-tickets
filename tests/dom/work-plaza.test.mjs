import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { createFrameworkRuntime } = await import('../../public/assets/js/framework/index.js');
const { clearFrameworkSlots, hasFrameworkSlot } = await import('../../public/assets/js/framework/slots.js');
const { registerWorkPlazaSlots } = await import('../../public/assets/js/ui/work-plaza-slots.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');

const pluginsJson = JSON.parse(fs.readFileSync(new URL('../../config/plugins.json', import.meta.url), 'utf8'));

const endpointHandlers = {};
const originalCallAppMethod = dataSource.callAppMethod;

function field(name, extra = {}) {
  return { name, type: 'string', source: 'stored', readable: true, writable: false, redacted: false, projected: true, deniedWrite: false, ...extra };
}

function queryContract({ filters = {}, search = [], sorts = [], maxLimit = 100, defaultLimit = 50 } = {}) {
  return {
    filters: Object.fromEntries(Object.entries(filters).map(([name, fieldName]) => [name, { field: fieldName, operators: ['eq', 'in'] }])),
    search, sorts, defaultSort: null, defaultOrder: 'desc', defaultLimit, maxLimit,
    scopeKinds: ['tenant', 'team', 'team_subtree', 'owner', 'consuming_team'], scopeValues: {}, expands: [],
  };
}

function method(operation, httpMethod, path, query = null) {
  return {
    id: operation, operation, httpMethod, path, classification: 'method', allowed: true, reason: 'allowed',
    query, fields: { fields: {}, readableFields: [], writableFields: [], redactedFields: [], deniedWriteFields: [], projectedFields: [] },
    obligations: [], requiresApproval: false, fourEyes: false, auditRequired: false, action: null, ui: {},
  };
}

function makeProjection() {
  const fields = { id: field('id') };
  const screenDefs = [
    ['offerings', 'app:work_plaza:offering', '/plaza', 'Work Plaza', 'work-plaza-offerings', 'list', 'offerings'],
    ['requests', 'app:work_plaza:request', '/plaza/requests', 'My requests', 'work-plaza-requests', 'list', 'requests'],
    ['products', 'app:work_plaza:product', '/plaza/products', 'My products', 'work-plaza-products', 'list', 'products'],
    ['incidents', 'app:work_plaza:incident', '/plaza/incidents', 'My incidents', 'work-plaza-incidents', 'list', 'incidents'],
    ['approvals', 'app:work_plaza:approval', '/plaza/approvals', 'Approvals', 'work-plaza-approvals', 'list', 'approvals'],
    ['feedback', 'app:work_plaza:feedback', '/plaza/feedback', 'Feedback', 'work-plaza-feedback', 'list', 'feedback'],
    ['help', 'app:work_plaza:help', '/plaza/help', 'Help', 'work-plaza-help', 'list', 'help'],
  ];
  const screens = {};
  for (const [key, object, route, title, component, operation, navKey] of screenDefs) {
    const id = `app:work_plaza:screen.${key}`;
    screens[id] = {
      id, object, kind: 'custom', title, subtitle: '', form: null, template: null,
      slots: [{ id: `${key}_portal`, region: 'main', component, kind: 'custom', label: title, metadata: {} }],
      metadata: { route, operation }, route, operation, allowed: true, reason: 'allowed',
      navigation: { group: 'portal', key: navKey, label: title, icon: 'bi-shop-window', order: 10 },
    };
  }
  screens['app:work_plaza:screen.product_inventory'] = {
    id: 'app:work_plaza:screen.product_inventory', object: 'app:work_plaza:product', kind: 'list', title: 'Product inventory', subtitle: '', form: null, template: null, slots: [],
    metadata: { route: '/plaza/admin/products', operation: 'manage_list' }, route: '/plaza/admin/products', operation: 'manage_list', allowed: true, reason: 'allowed', navigation: null,
  };
  const requestQuery = queryContract();
  const offeringListQuery = queryContract({ filters: { category: 'category' }, search: ['name', 'description', 'category'] });
  const ciQuery = queryContract({ filters: { type: 'type' }, search: ['name', 'ciNumber'], maxLimit: 100 });
  const productQuery = queryContract({ filters: { scope: 'scope' }, search: ['offeringName'] });
  const helpQuery = queryContract({ search: ['title', 'summary', 'body', 'tags'] });
  return {
    schema: 'tiny-tickets-effective-access-v1', schemaVersion: 1, contextFingerprint: 'fp-plaza', etag: 'etag-plaza',
    actor: { id: 'usr_demo', kind: 'user', actorless: false, tenantId: 'ten_1', tenantSlug: 'northwind', teamIds: [], memberTeamIds: [], managerTeamIds: [], managedTeamIds: [], teamSubtreeIds: [], activeTeamId: null },
    context: { app: 'work_plaza', workspaceId: null, workspaceType: null, objectType: null, objectId: null, screen: null, operation: null, activeTeamId: null, scope: {}, hasQuery: false, hasInput: false, fingerprint: 'fp-plaza' },
    cache: { key: 'cache-plaza', hit: false, epoch: 1, ttlSeconds: 60, dependencies: [], versions: {} },
    apps: {
      work_plaza: {
        id: 'work_plaza', label: 'Work Plaza', brand: 'Work Plaza', icon: 'bi-shop-window', enabled: true, schemaVersion: 1, modelVersion: '2026.12',
        landing: { screen: 'app:work_plaza:screen.offerings', route: '/plaza' },
        tree: [
          { id: 'app:work_plaza:offering', label: 'Catalogue offering', icon: 'bi-grid-3x3-gap', scope: 'tenant', children: [] },
          { id: 'app:work_plaza:request', label: 'Service request', icon: 'bi-cart-check', scope: 'tenant', children: [] },
          { id: 'app:work_plaza:product', label: 'Product subscription', icon: 'bi-box-seam', scope: 'tenant', children: [] },
        ],
        navigation: [{ id: 'portal', label: 'Self-service', labelKey: '', icon: 'bi-compass', links: screenDefs.map(([key, , route, title]) => ({
          screen: `app:work_plaza:screen.${key}`, key, route, href: `#${route}`, label: title, labelKey: '', icon: 'bi-shop-window',
        })) }],
        objects: {
          'app:work_plaza:overview': { id: 'app:work_plaza:overview', label: 'Work Plaza overview', fields, access: { read: true }, methods: { read: method('read', 'GET', '/api/plaza/overview') }, actions: [] },
          'app:work_plaza:offering': { id: 'app:work_plaza:offering', label: 'Catalogue offering', fields, access: { list: true, read: true }, methods: {
            list: method('list', 'GET', '/api/plaza/catalogue', offeringListQuery),
            read: method('read', 'GET', '/api/plaza/catalogue/{id}'),
            categories: method('categories', 'GET', '/api/plaza/categories'),
            ci_references: method('ci_references', 'GET', '/api/plaza/cis', ciQuery),
          }, actions: [] },
          'app:work_plaza:request': { id: 'app:work_plaza:request', label: 'Service request', fields, access: { list: true, read: true, create: true }, methods: {
            list: method('list', 'GET', '/api/plaza/requests', requestQuery),
            create: method('create', 'POST', '/api/plaza/requests'),
            read: method('read', 'GET', '/api/plaza/requests/{id}'),
            action: method('action', 'POST', '/api/plaza/requests/{id}/action'),
            message: method('message', 'POST', '/api/plaza/requests/{id}/messages'),
          }, actions: [] },
          'app:work_plaza:product': { id: 'app:work_plaza:product', label: 'Product subscription', fields: { id: field('id'), offeringName: field('offeringName'), status: field('status'), quantity: field('quantity', { type: 'integer' }) }, access: { list: true, read: true }, methods: {
            list: method('list', 'GET', '/api/plaza/products', productQuery),
            manage_list: method('manage_list', 'GET', '/api/plaza/admin/products', productQuery),
            remove: method('remove', 'POST', '/api/plaza/products/{id}/removal'),
            update: method('update', 'PATCH', '/api/plaza/products/{id}'),
          }, actions: [] },
          'app:work_plaza:incident': { id: 'app:work_plaza:incident', label: 'Portal incident', fields, access: { list: true, read: true }, methods: {
            list: method('list', 'GET', '/api/plaza/incidents', requestQuery),
            read: method('read', 'GET', '/api/plaza/incidents/{id}'),
            reply: method('reply', 'POST', '/api/plaza/incidents/{id}/replies'),
          }, actions: [] },
          'app:work_plaza:approval': { id: 'app:work_plaza:approval', label: 'Approval decision', fields, access: { list: true, read: true }, methods: {
            list: method('list', 'GET', '/api/plaza/approvals', requestQuery),
            decide: method('decide', 'POST', '/api/plaza/approvals/{id}/decision'),
          }, actions: [] },
          'app:work_plaza:feedback': { id: 'app:work_plaza:feedback', label: 'Closure feedback', fields, access: { list: true }, methods: {
            list: method('list', 'GET', '/api/plaza/feedback', requestQuery),
          }, actions: [] },
          'app:work_plaza:help': { id: 'app:work_plaza:help', label: 'Help article', fields, access: { list: true, read: true }, methods: {
            list: method('list', 'GET', '/api/plaza/help', helpQuery),
            read: method('read', 'GET', '/api/plaza/help/{id}'),
          }, actions: [] },
        },
        screens,
      },
    },
    routes: {},
  };
}

let runtime = null;
let router = null;

function stubDataSource(methods) {
  Object.assign(endpointHandlers, methods);
}

function resetEndpointHandlers() {
  for (const key of Object.keys(endpointHandlers)) delete endpointHandlers[key];
}

async function dispatchPlazaCall(args = {}) {
  const httpMethod = args.httpMethod || 'GET';
  const path = args.path || '';
  const query = args.query || {};
  const body = args.body || {};
  const method = String(httpMethod || 'GET').toUpperCase();
  const h = (name, ...callArgs) => {
    if (typeof endpointHandlers[name] === 'function') return endpointHandlers[name](...callArgs);
    return undefined;
  };
  const match = (pattern) => path.match(pattern);
  let result;
  if (method === 'GET' && path === '/api/plaza/overview') result = await h('getPlazaOverview');
  else if (method === 'GET' && path === '/api/plaza/categories') result = await h('listPlazaCategories');
  else if (method === 'GET' && path === '/api/plaza/catalogue') result = await h('listPlazaCatalogue', query);
  else if (method === 'GET' && path === '/api/plaza/cis') result = await h('listPlazaCis', query);
  else if (method === 'GET' && path === '/api/plaza/requests') result = await h('listPlazaRequests');
  else if (method === 'POST' && path === '/api/plaza/requests') result = await h('createPlazaRequest', body);
  else if (method === 'GET' && path === '/api/plaza/products') result = await h('listPlazaProducts', query);
  else if (method === 'GET' && path === '/api/plaza/admin/products') result = await h('listPlazaAdminProducts', query);
  else if (method === 'GET' && path === '/api/plaza/incidents') result = await h('listPlazaIncidents');
  else if (method === 'GET' && path === '/api/plaza/approvals') result = await h('listPlazaApprovals');
  else if (method === 'GET' && path === '/api/plaza/feedback') result = await h('listPlazaFeedback');
  else if (method === 'GET' && path === '/api/plaza/help') result = await h('listPlazaHelp', query);
  else if (method === 'GET' && (match(/^\/api\/plaza\/requests\/([^/]+)$/) || [])[1]) result = await h('getPlazaRequest', decodeURIComponent(match(/^\/api\/plaza\/requests\/([^/]+)$/)[1]));
  else if (method === 'POST' && (match(/^\/api\/plaza\/requests\/([^/]+)\/action$/) || [])[1]) result = await h('actionPlazaRequest', decodeURIComponent(match(/^\/api\/plaza\/requests\/([^/]+)\/action$/)[1]), body);
  else if (method === 'POST' && (match(/^\/api\/plaza\/requests\/([^/]+)\/messages$/) || [])[1]) result = await h('messagePlazaRequest', decodeURIComponent(match(/^\/api\/plaza\/requests\/([^/]+)\/messages$/)[1]), body);
  else if (method === 'GET' && (match(/^\/api\/plaza\/incidents\/([^/]+)$/) || [])[1]) result = await h('getPlazaIncident', decodeURIComponent(match(/^\/api\/plaza\/incidents\/([^/]+)$/)[1]));
  else if (method === 'POST' && (match(/^\/api\/plaza\/incidents\/([^/]+)\/replies$/) || [])[1]) result = await h('replyPlazaIncident', decodeURIComponent(match(/^\/api\/plaza\/incidents\/([^/]+)\/replies$/)[1]), body);
  else if (method === 'POST' && (match(/^\/api\/plaza\/approvals\/([^/]+)\/decision$/) || [])[1]) result = await h('decidePlazaApproval', decodeURIComponent(match(/^\/api\/plaza\/approvals\/([^/]+)\/decision$/)[1]), body);
  else if (method === 'POST' && (match(/^\/api\/plaza\/products\/([^/]+)\/removal$/) || [])[1]) result = await h('removePlazaProduct', decodeURIComponent(match(/^\/api\/plaza\/products\/([^/]+)\/removal$/)[1]), body);
  else if (method === 'PATCH' && (match(/^\/api\/plaza\/products\/([^/]+)$/) || [])[1]) result = await h('updatePlazaProduct', decodeURIComponent(match(/^\/api\/plaza\/products\/([^/]+)$/)[1]), body);
  else if (method === 'GET' && (match(/^\/api\/plaza\/help\/([^/]+)$/) || [])[1]) result = await h('getPlazaHelp', decodeURIComponent(match(/^\/api\/plaza\/help\/([^/]+)$/)[1]));
  return { data: result === undefined ? {} : result };
}

function baseMeta() {
  return {
    app: { name: 'Tiny Tickets', version: '1.9.0' },
    workspacePlugins: {
      available: {
        tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: true, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' },
        work_plaza: { id: 'work_plaza', label: 'Work Plaza', brand: 'Work Plaza', enabled: true, railIcon: 'bi-shop-window', railShortLabel: 'WP', entryRoute: '/plaza', sidebarNote: 'Self-service portal and approvals' },
      },
      enabled: ['tiny_tickets', 'work_plaza'], canManage: true,
    },
    platform: { canAccessSetup: true, mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] } },
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
  };
}

function overview(overrides = {}) {
  return {
    portal: { name: 'Work Plaza', tenantName: 'Northwind Demo', brandColor: '#4f8cff', userName: 'Dana Demo', userEmail: 'demo@example.test' },
    permissions: { canSubmitRequests: true, canViewApprovals: true, canDecideApprovals: true, canReplyIncidents: true },
    access: { read: true, submit_request: true, view_approvals: true, decide_approvals: true, reply_incidents: true, manage_products: true },
    counts: { offerings: 1, myRequests: 1, openIncidents: 1, pendingApprovals: 1, feedback: 1, help: 1 },
    ...overrides,
  };
}

async function renderWorkPlazaPage(navCtx = {}) {
  const path = navCtx.path || '/plaza';
  const query = navCtx.query || {};
  const params = new URLSearchParams();
  for (const [key, value] of Object.entries(query)) {
    if (value !== undefined && value !== null && value !== '') params.set(key, String(value));
  }
  const qs = params.toString();
  window.location.hash = `#${path}${qs ? `?${qs}` : ''}`;
  await runtime.handleRoute({ path, query, params: navCtx.params || {}, isCurrent: () => true });
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC', brandColor: '#4f8cff' };
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
  clearFrameworkSlots();
  registerWorkPlazaSlots();
  resetEndpointHandlers();
  dataSource.getEffectiveAccess = async () => makeProjection();
  dataSource.callAppMethod = async (args) => dispatchPlazaCall(args);
  runtime = createFrameworkRuntime({ dataSource });
});

afterEach(() => {
  resetEndpointHandlers();
  dataSource.callAppMethod = originalCallAppMethod;
  delete dataSource.getEffectiveAccess;
  clearFrameworkSlots();
});

test('Work Plaza is an AppModel app without legacy module, page or sidebar metadata and registers framework custom slots', async () => {
  const manifest = pluginsJson.apps.find((app) => app.id === 'work_plaza');
  assert.ok(manifest, 'work_plaza manifest app exists');
  assert.equal(manifest.kind, 'app');
  assert.equal(manifest.entryRoute, '/plaza');
  assert.equal(Object.hasOwn(manifest, 'moduleIds'), false);
  assert.equal(Object.hasOwn(manifest, 'frontendModules'), false);
  assert.equal(manifest.moduleId, undefined);
  assert.equal(Object.hasOwn(manifest.manifest, 'moduleIds'), false);
  assert.equal(Object.hasOwn(manifest.manifest, 'frontendModules'), false);
  assert.deepEqual(manifest.apiPrefixes, ['/api/plaza']);
  assert.equal(fs.existsSync(new URL('../../public/assets/js/modules/index.js', import.meta.url)), false, 'legacy frontend module registry deleted');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/ui/plugin-sidebar.js', import.meta.url)), false, 'legacy plugin sidebar deleted');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/modules/work-plaza.js', import.meta.url)), false, 'legacy frontend module descriptor deleted');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/pages/work-plaza.js', import.meta.url)), false, 'legacy page shell deleted');
  for (const id of ['work-plaza-offerings', 'work-plaza-requests', 'work-plaza-products', 'work-plaza-incidents', 'work-plaza-approvals', 'work-plaza-feedback', 'work-plaza-help']) {
    assert.equal(hasFrameworkSlot(id), true, `Work Plaza custom slot registered: ${id}`);
  }
  const shell = renderShell({ path: '/plaza', title: 'Work Plaza', subtitle: '', contentHtml: '' });
  assert.equal(typeof shell.hydratePluginSidebar, 'undefined', 'legacy Work Plaza sidebar branch removed');
  assert.equal(document.querySelector('[data-work-plaza-sidebar]'), null);

  stubDataSource({ getPlazaOverview: async () => overview(), listPlazaHelp: async () => ({ items: [], counts: { total: 0 } }) });
  await renderWorkPlazaPage({ path: '/plaza/help', query: {} });
  assert.ok(document.querySelector('[data-framework-shell][data-framework-app="work_plaza"]'));
  assert.ok(document.querySelector('[data-framework-nav="requests"]'));
  assert.ok(document.querySelector('[data-framework-tree-node="app:work_plaza:product"]'));
});

test('Work Plaza starts with category tiles, fetches offerings only after a category/search and submits the dynamic request form', async () => {
  const created = [];
  const requests = [];
  const catalogueCalls = [];
  const offering = {
    id: 'cat_laptop', code: 'laptop', name: 'Standard laptop', description: 'Order a standard laptop.', category: 'hardware', icon: 'bi-laptop', color: 'primary', version: 1,
    cost: 900, currency: 'GBP', billingModel: 'one_time', pricing: [], approvalRequired: true, approverType: 'manager', fulfilmentDurationMinutes: 120,
    formFields: [
      { name: 'title', label: 'Request summary', type: 'text', required: true, col: 12 },
      { name: 'description', label: 'Details', type: 'textarea', required: true, col: 12, rows: 3 },
    ],
  };
  const other = { ...offering, id: 'cat_access', code: 'access', name: 'Access pass', description: 'Building access.', category: 'access' };
  stubDataSource({
    getPlazaOverview: async () => overview(),
    listPlazaCategories: async () => ({ items: [
      { id: 'hardware', label: 'Hardware & devices', description: 'Laptops and devices.', icon: 'bi-pc-display', color: 'primary', sortOrder: 10 },
      { id: 'access', label: 'Access & accounts', description: 'Access and permissions.', icon: 'bi-shield-lock', color: 'warning', sortOrder: 20 },
    ], total: 2 }),
    listPlazaCatalogue: async (params) => {
      catalogueCalls.push(params);
      const items = [offering, other].filter((item) => (!params.category || item.category === params.category) && (!params.search || `${item.name} ${item.description}`.toLowerCase().includes(String(params.search).toLowerCase())));
      return { items, total: items.length };
    },
    listPlazaRequests: async () => ({ items: requests, counts: { total: requests.length } }),
    createPlazaRequest: async (payload) => {
      created.push(payload);
      const request = { id: 'srv_1', reference: 'SR-000101', title: payload.formData.title, description: payload.formData.description, status: 'new', statusLabel: 'Awaiting approval', approvalPending: true, catalogueItemName: offering.name, updatedAt: '2026-12-19T10:00:00Z' };
      requests.push(request);
      return request;
    },
  });
  await renderWorkPlazaPage({ path: '/plaza', query: {}, params: {}, isCurrent: () => true });
  const hardwareTile = await waitFor(() => document.querySelector('[data-plaza-category="hardware"]'));
  assert.equal(catalogueCalls.length, 0, 'category landing does not fetch offerings');
  assert.equal(document.querySelector('[data-plaza-offering]'), null);
  assert.equal(hardwareTile.getAttribute('href'), '#/plaza?category=hardware');
  assert.match(hardwareTile.textContent, /Hardware & devices/);
  assert.ok(hardwareTile.querySelector('.bi-pc-display'));
  assert.ok(document.querySelector('#plaza-offering-search'));

  await renderWorkPlazaPage({ path: '/plaza', query: { category: 'hardware' }, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-plaza-offering="cat_laptop"]'));
  assert.ok(document.querySelector('#plaza-offerings-table')?.closest('.bootstrap-table'), 'Work Plaza offerings use Bootstrap Table');
  assert.equal(catalogueCalls.length, 1);
  assert.equal(catalogueCalls[0].category, 'hardware');
  assert.equal(document.querySelector('[data-plaza-offering="cat_access"]'), null, 'category listing is server-filtered');

  document.querySelector('[data-plaza-request-offering="cat_laptop"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Request Standard laptop/);
  modal.querySelector('input[name="title"]').value = 'New starter laptop';
  modal.querySelector('textarea[name="description"]').value = 'Please prepare a laptop for the new starter.';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => created.length === 1 && window.location.hash === '#/plaza/requests');
  assert.equal(created[0].catalogueItemId, 'cat_laptop');
  assert.equal(created[0].formData.title, 'New starter laptop');
  assert.equal(created[0].formData.description, 'Please prepare a laptop for the new starter.');
  assert.equal(window.location.hash, '#/plaza/requests');

  await renderWorkPlazaPage({ path: '/plaza', query: { search: 'access' }, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-plaza-offering="cat_access"]'));
  assert.equal(catalogueCalls.at(-1).search, 'access');
  assert.equal(document.querySelector('[data-plaza-offering="cat_laptop"]'), null);
});

test('Work Plaza renders my requests/incidents, sends a follow-up and replies to a public incident timeline', async () => {
  const messages = [];
  const replies = [];
  const requests = [{
    id: 'srv_1', reference: 'SR-000101', title: 'New starter laptop', description: 'Please prepare a laptop.', status: 'new', statusLabel: 'Awaiting approval', approvalPending: true,
    catalogueItemName: 'Standard laptop', estimatedCost: 900, currency: 'GBP', requesterName: 'Dana Demo', requesterEmail: 'demo@example.test',
    formData: { title: 'New starter laptop', equipment: 'laptop', accessories: ['dock'] }, events: [{ id: 'evt_1', type: 'service_request_created', at: '2026-12-19T09:00:00Z', actorName: 'Dana Demo', message: 'Service request created from catalogue item "Standard laptop".' }],
    createdAt: '2026-12-19T09:00:00Z', updatedAt: '2026-12-19T09:00:00Z', permissions: { canCancel: true, canReopen: false, canMessage: true }, access: { read: true, message: true, cancel: true, reopen: false },
  }];
  const incident = {
    id: 'tkt_1', number: 'INC-000001', title: 'Printer jamming', description: 'The third-floor printer jams.', status: 'resolved', statusLabel: 'Resolved', statusIcon: 'bi-check-circle', priority: 'low', priorityLabel: 'Low',
    categoryLabel: 'Hardware', createdAt: '2026-12-18T09:00:00Z', updatedAt: '2026-12-18T12:00:00Z', resolvedAt: '2026-12-18T12:00:00Z', closedAt: null,
    expectedResolutionAt: null, requesterName: 'Dana Demo', requesterEmail: 'demo@example.test',
    timeline: [{ id: 'cmt_1', kind: 'reply', at: '2026-12-18T10:00:00Z', authorName: 'Alex Morgan', body: 'We cleared the paper jam.', message: null }],
    replyReopens: true, access: { read: true, reply: true },
    permissions: { canReply: true, replyReopens: true }, feedback: { id: 'fbk_1', status: 'pending', url: '#/feedback?token=abc', expired: false },
  };
  let requestsData = requests;
  stubDataSource({
    getPlazaOverview: async () => overview(),
    listPlazaRequests: async () => ({ items: requestsData, counts: { total: requestsData.length } }),
    getPlazaRequest: async () => requests[0],
    messagePlazaRequest: async (id, payload) => {
      messages.push({ id, payload });
      requests[0].events.push({ id: 'evt_2', type: 'service_request_message', at: '2026-12-19T10:00:00Z', actorName: 'Dana Demo', message: `Requester follow-up: ${payload.body}` });
      requests[0].statusLabel = 'Awaiting approval';
      return requests[0];
    },
    listPlazaIncidents: async () => ({ items: [incident], counts: { total: 1, open: 0 } }),
    getPlazaIncident: async () => incident,
    replyPlazaIncident: async (id, payload) => {
      replies.push({ id, payload });
      return { ...incident, status: 'in_progress', statusLabel: 'In progress', replyReopens: false, permissions: { canReply: true, replyReopens: false }, timeline: [...incident.timeline, { id: 'cmt_2', kind: 'reply', at: '2026-12-19T11:00:00Z', authorName: 'Dana Demo', body: payload.body, message: null }] };
    },
  });
  await renderWorkPlazaPage({ path: '/plaza/requests', query: {}, params: {}, isCurrent: () => true });
  const requestCard = await waitFor(() => document.querySelector('[data-plaza-request-card="srv_1"]'));
  assert.ok(document.querySelector('#plaza-requests-table')?.closest('.bootstrap-table'), 'Work Plaza requests use Bootstrap Table');
  assert.match(requestCard.textContent, /SR-000101/);
  assert.match(requestCard.textContent, /Awaiting manager approval/);
  requestCard.querySelector('[data-plaza-open-request="srv_1"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /Submitted details/);
  assert.match(modal.textContent, /Accessories/);
  modal.querySelector('#plaza-request-message').value = 'Please confirm delivery day.';
  modal.querySelector('[data-plaza-send-request-message]').click();
  await waitFor(() => messages.length === 1);
  assert.equal(messages[0].id, 'srv_1');
  assert.equal(messages[0].payload.body, 'Please confirm delivery day.');
  await waitFor(() => !document.querySelector('.modal.show'));

  await renderWorkPlazaPage({ path: '/plaza/incidents', query: {}, params: {}, isCurrent: () => true });
  const incidentCard = await waitFor(() => document.querySelector('[data-plaza-incident-card="tkt_1"]'));
  assert.ok(document.querySelector('#plaza-incidents-table')?.closest('.bootstrap-table'), 'Work Plaza incidents use Bootstrap Table');
  assert.match(incidentCard.textContent, /INC-000001/);
  incidentCard.querySelector('[data-plaza-open-incident="tkt_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /We cleared the paper jam/);
  assert.match(modal.textContent, /reopens it automatically/);
  modal.querySelector('#plaza-incident-reply').value = 'The printer is jamming again.';
  modal.querySelector('[data-plaza-send-incident-reply]').click();
  await waitFor(() => replies.length === 1);
  assert.equal(replies[0].id, 'tkt_1');
  assert.equal(replies[0].payload.body, 'The printer is jamming again.');
  await waitFor(() => !document.querySelector('.modal.show'));
});

test('Work Plaza approval inbox rejects with a reason and calls decision API; feedback and help surfaces render', async () => {
  const decisions = [];
  let approvalRows = [{
    approval: { id: 'apr_1', parentType: 'service_request', parentId: 'srv_1', title: 'SR-000101 - Standard laptop', chainName: 'Service request approval', status: 'pending', statusLabel: 'Pending', permissions: { canDecide: true } },
    request: { id: 'srv_1', reference: 'SR-000101', title: 'New starter laptop', description: 'Please prepare a laptop.', catalogueItemName: 'Standard laptop', requesterName: 'Dana Demo', createdAt: '2026-12-19T09:00:00Z', estimatedCost: 900, currency: 'GBP', formData: { title: 'New starter laptop', equipment: 'laptop' } },
  }];
  stubDataSource({
    getPlazaOverview: async () => overview(),
    listPlazaApprovals: async () => ({ items: approvalRows, counts: { total: approvalRows.length } }),
    decidePlazaApproval: async (id, payload) => {
      decisions.push({ id, payload });
      approvalRows = [];
      return { approval: { id, status: payload.action === 'reject' ? 'rejected' : 'approved' }, request: { id: 'srv_1', reference: 'SR-000101', status: 'rejected' } };
    },
    listPlazaFeedback: async () => ({ items: [
      { id: 'fbk_1', ticketId: 'tkt_1', ticketNumber: 'INC-000001', ticketTitle: 'Printer jamming', status: 'pending', expired: false, expiresAt: '2027-01-18T00:00:00Z', url: '#/feedback?token=abc123' },
      { id: 'fbk_2', ticketId: 'tkt_2', ticketNumber: 'INC-000002', ticketTitle: 'VPN drop', status: 'submitted', score: 5, comment: 'Quick fix.', submittedAt: '2026-12-18T12:00:00Z', expired: false, url: null },
    ], counts: { total: 2, pending: 1, submitted: 1 } }),
    listPlazaHelp: async () => ({ items: [{ id: 'kb_1', reference: 'KB-000001', title: 'Reconnect VPN', summary: 'Steps to reconnect the VPN client.', category: 'howto', tags: ['vpn'] }], counts: { total: 1 } }),
    getPlazaHelp: async () => ({ id: 'kb_1', reference: 'KB-000001', title: 'Reconnect VPN', summary: 'Steps to reconnect the VPN client.', category: 'howto', body: 'Open the VPN client and choose the backup gateway.', tags: ['vpn'] }),
  });
  await renderWorkPlazaPage({ path: '/plaza/approvals', query: {}, params: {}, isCurrent: () => true });
  const approvalCard = await waitFor(() => document.querySelector('[data-plaza-approval-card="apr_1"]'));
  assert.ok(document.querySelector('#plaza-approvals-table')?.closest('.bootstrap-table'), 'Work Plaza approvals use Bootstrap Table');
  assert.match(approvalCard.textContent, /New starter laptop/);
  approvalCard.querySelector('[data-plaza-reject="apr_1"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('[data-plaza-save-decision]').click();
  assert.match(modal.querySelector('[data-plaza-modal-error]').textContent, /rejection reason/);
  assert.equal(decisions.length, 0);
  modal.querySelector('#plaza-decision-note').value = 'Not approved this quarter.';
  modal.querySelector('[data-plaza-save-decision]').click();
  await waitFor(() => decisions.length === 1);
  assert.deepEqual(decisions[0], { id: 'apr_1', payload: { action: 'reject', note: 'Not approved this quarter.' } });
  await waitFor(() => !document.querySelector('.modal.show'));

  await renderWorkPlazaPage({ path: '/plaza/feedback', query: {}, params: {}, isCurrent: () => true });
  const feedbackCards = await waitFor(() => {
    const cards = document.querySelectorAll('[data-plaza-feedback-card]');
    return cards.length === 2 && document.querySelector('#plaza-feedback-table')?.closest('.bootstrap-table') ? cards : null;
  });
  assert.ok(document.querySelector('#plaza-feedback-table')?.closest('.bootstrap-table'), 'Work Plaza feedback uses Bootstrap Table');
  assert.equal(feedbackCards.length, 2);
  assert.ok(document.querySelector('[data-plaza-feedback-card="fbk_1"] a[href="#/feedback?token=abc123"]'));
  assert.match(document.querySelector('[data-plaza-feedback-card="fbk_2"]').textContent, /5 \/ 5/);

  await renderWorkPlazaPage({ path: '/plaza/help', query: {}, params: {}, isCurrent: () => true });
  const helpCard = await waitFor(() => document.querySelector('[data-plaza-help-card="kb_1"]'));
  assert.ok(document.querySelector('#plaza-help-table')?.closest('.bootstrap-table'), 'Work Plaza help uses Bootstrap Table');
  assert.equal(document.querySelector('#plaza-help-search'), null, 'Work Plaza help uses the Bootstrap Table search instead of a duplicate search form');
  assert.ok(document.querySelector('[data-work-plaza-tab="help"] .bootstrap-table .fixed-table-toolbar input'), 'Bootstrap Table search remains available');
  assert.match(helpCard.textContent, /Reconnect VPN/);
  assert.equal(helpCard.tagName, 'ARTICLE');
  assert.ok(helpCard.classList.contains('tt-change-card'));
  assert.equal(helpCard.getAttribute('role'), 'button');
  assert.equal(helpCard.querySelector('button'), null, 'help uses full-item click instead of a separate Read button');
  helpCard.click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /Open the VPN client and choose the backup gateway/);
  await waitFor(() => !document.querySelector('.modal.show') || document.querySelector('.modal.show').textContent.includes('Reconnect VPN'));
});

test('Work Plaza renders dynamic CMDB CI picker fields from portal-safe references', async () => {
  const created = [];
  const offering = {
    id: 'cat_ci', code: 'ci-offering', name: 'CI scoped access', description: 'Request access against a CMDB configuration item.',
    category: 'access', icon: 'bi-shield-lock', color: 'info', version: 1, cost: null, currency: null,
    billingModel: 'one_time', pricing: [], approvalRequired: false, approverType: 'none', fulfilmentDurationMinutes: 30,
    formFields: [
      { name: 'title', label: 'Request summary', type: 'text', required: true, col: 12 },
      { name: 'description', label: 'Details', type: 'textarea', required: true, col: 12, rows: 3 },
      { name: 'ciId', label: 'Target CI', type: 'ci-select', required: true, col: 6, ciTypes: ['server'] },
    ],
  };
  const ciCalls = [];
  stubDataSource({
    getPlazaOverview: async () => overview(),
    listPlazaCategories: async () => ({ items: [{ id: 'access', label: 'Access & accounts', description: 'Access', icon: 'bi-shield-lock', color: 'warning', sortOrder: 20 }], total: 1 }),
    listPlazaCatalogue: async () => ({ items: [offering], total: 1 }),
    listPlazaCis: async (params) => {
      ciCalls.push(params);
      return { items: [
        { id: 'ast_srv', ciNumber: 'CI-000001', name: 'srv-app-01', type: 'server', typeLabel: 'Server', label: 'CI-000001 - srv-app-01' },
        { id: 'ast_svc', ciNumber: 'CI-000002', name: 'Payroll Service', type: 'service', typeLabel: 'Service', label: 'CI-000002 - Payroll Service' },
      ], total: 2, limit: 100, offset: 0 };
    },
    createPlazaRequest: async (payload) => {
      created.push(payload);
      return { id: 'srv_ci', reference: 'SR-000300', title: payload.formData.title, status: 'new', catalogueItemName: offering.name };
    },
  });
  await renderWorkPlazaPage({ path: '/plaza', query: { category: 'access' }, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-plaza-offering="cat_ci"]'));
  document.querySelector('[data-plaza-request-offering="cat_ci"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('select[name="ciId"]'));
  assert.equal(ciCalls.length, 1);
  const ciSelect = modal.querySelector('select[name="ciId"]');
  const values = Array.from(ciSelect.options).map((o) => o.value);
  assert.deepEqual(values, ['ast_srv'], 'CI picker options are filtered by allowed CI types');
  ciSelect.value = 'ast_srv';
  modal.querySelector('input[name="title"]').value = 'Access for payroll server';
  modal.querySelector('textarea[name="description"]').value = 'Request access for the payroll application server.';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => created.length === 1);
  assert.equal(created[0].formData.ciId, 'ast_srv');
});

test('Work Plaza My products lists subscriptions, formats token/currency pricing and submits removal requests', async () => {
  const removed = [];
  const product = {
    id: 'prd_1', offeringId: 'cat_office', offeringName: 'Office license', productKey: 'office_license',
    status: 'active', quantity: 3, billingModel: 'subscription',
    pricing: [
      { unit: 'token', amount: 4, cadence: 'monthly', perSeat: true, currency: null },
      { unit: 'currency', amount: 18, cadence: 'monthly', perSeat: true, currency: 'GBP' },
    ],
    sourceRequestId: 'srv_1', sourceRequestReference: 'SR-000101',
    activatedAt: '2026-12-19T09:00:00Z', updatedAt: '2026-12-19T09:00:00Z', canRemove: true,
    removalOffering: {
      id: 'cat_remove', name: 'Cancel product subscription',
      formFields: [
        { name: 'title', label: 'Request summary', type: 'text', required: true, col: 12 },
        { name: 'description', label: 'Removal details', type: 'textarea', required: true, col: 12, rows: 3 },
      ],
    },
  };
  stubDataSource({
    getPlazaOverview: async () => overview({ permissions: { canSubmitRequests: true, canViewApprovals: false, canDecideApprovals: false, canReplyIncidents: true, canManageProducts: false }, access: { read: true, submit_request: true, view_approvals: false, decide_approvals: false, reply_incidents: true, manage_products: false } }),
    listPlazaProducts: async () => ({ items: [product], counts: { total: 1, active: 1, removed: 0 }, scope: 'own', permissions: { canManageProducts: false } }),
    removePlazaProduct: async (id, payload) => {
      removed.push({ id, payload });
      return { product, request: { id: 'srv_remove', reference: 'SR-000500', productAction: 'remove', productId: id } };
    },
  });
  await renderWorkPlazaPage({ path: '/plaza/products', query: {}, params: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-plaza-product-card="prd_1"]'));
  assert.ok(document.querySelector('#plaza-products-table')?.closest('.bootstrap-table'), 'Work Plaza products use Bootstrap Table');
  assert.match(card.textContent, /Office license/);
  assert.match(card.textContent, /Quantity:\s*3/);
  assert.match(card.textContent, /Activated from SR-000101/);
  const priceText = Array.from(card.querySelectorAll('[data-plaza-price]')).map((el) => el.textContent.trim());
  assert.deepEqual(priceText, ['4 tokens / seat / month', '18 GBP / seat / month']);
  assert.match(document.querySelector('[data-framework-nav="products"]').textContent, /My products/);

  card.querySelector('[data-plaza-remove-product="prd_1"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Request removal - Office license/);
  assert.equal(modal.querySelector('input[name="title"]').value, 'Remove Office license');
  assert.match(modal.querySelector('textarea[name="description"]').value, /3 x Office license/);
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => removed.length === 1 && window.location.hash === '#/plaza/requests');
  assert.equal(removed[0].id, 'prd_1');
  assert.equal(removed[0].payload.formData.title, 'Remove Office license');
  assert.equal(window.location.hash, '#/plaza/requests');
});

test('Work Plaza product inventory managers can inspect all products and reconcile ghost entries', async () => {
  const calls = [];
  const updates = [];
  let product = {
    id: 'prd_ghost', offeringId: 'cat_vm', offeringName: 'Virtual machine', productKey: 'virtual_machine',
    userId: 'usr_emma', userEmail: 'emma@example.test', userName: 'Emma Clarke',
    status: 'active', quantity: 1, billingModel: 'subscription',
    pricing: [{ unit: 'token', amount: 4, cadence: 'monthly', perSeat: false, currency: null }],
    activatedAt: '2026-12-19T09:00:00Z', updatedAt: '2026-12-19T09:00:00Z', canRemove: true, removalOffering: null,
  };
  stubDataSource({
    getPlazaOverview: async () => overview({ permissions: { canSubmitRequests: true, canViewApprovals: false, canDecideApprovals: false, canReplyIncidents: true, canManageProducts: true }, access: { read: true, submit_request: true, view_approvals: false, decide_approvals: false, reply_incidents: true, manage_products: true } }),
    listPlazaProducts: async (params) => {
      calls.push(params);
      return { items: [product], counts: { total: 1, active: product.status === 'active' ? 1 : 0, removed: product.status === 'active' ? 0 : 1 }, scope: 'all', permissions: { canManageProducts: true } };
    },
    updatePlazaProduct: async (id, payload) => {
      updates.push({ id, payload });
      product = { ...product, status: payload.status || product.status };
      return { product };
    },
  });
  await renderWorkPlazaPage({ path: '/plaza/products', query: { scope: 'all' }, params: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-plaza-product-card="prd_ghost"]'));
  assert.equal(calls[0].scope, 'all');
  assert.match(card.textContent, /Emma Clarke/);
  assert.match(card.textContent, /4 tokens \/ month/);
  assert.ok(card.querySelector('[data-plaza-dismiss-product="prd_ghost"]'));
  card.querySelector('[data-plaza-dismiss-product="prd_ghost"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => updates.length === 1);
  assert.equal(updates[0].id, 'prd_ghost');
  assert.equal(updates[0].payload.status, 'removed');
  assert.match(updates[0].payload.note, /product inventory manager/i);
});

test('Work Plaza product inventory desk uses the generic framework list screen and projected method path', async () => {
  stubDataSource({
    listPlazaAdminProducts: async () => ({ rows: [
      { id: 'prd_inv_1', offeringName: 'Office license', status: 'active', quantity: 4 },
      { id: 'prd_inv_2', offeringName: 'Virtual machine', status: 'removed', quantity: 1 },
    ], total: 2 }),
  });
  await renderWorkPlazaPage({ path: '/plaza/admin/products', query: {} });
  await waitFor(() => document.querySelector('[data-framework-table]'));
  const headers = Array.from(document.querySelectorAll('[data-framework-table] th')).map((th) => th.textContent.trim());
  assert.ok(headers.some((header) => /Offering name/i.test(header)) || headers.some((header) => /Product/i.test(header)) || headers.length >= 3);
  assert.match(document.querySelector('[data-framework-table] tbody').textContent, /Office license/);
  assert.match(document.querySelector('[data-framework-table] tbody').textContent, /Virtual machine/);
  assert.ok(document.querySelector('[data-framework-screen][data-screen-id="app:work_plaza:screen.product_inventory"]'));
  assert.ok(document.querySelector('[data-framework-nav="offerings"]'), 'portal navigation remains projected alongside the desk screen');
});

test('Work Plaza controls consume server access maps over legacy permissions', async () => {
  const strictOverview = overview({
    permissions: { canSubmitRequests: true, canViewApprovals: true, canDecideApprovals: true, canReplyIncidents: true, canManageProducts: true },
    access: { read: true, submit_request: false, view_approvals: true, decide_approvals: false, reply_incidents: false, manage_products: false },
  });
  const offering = {
    id: 'cat_strict', code: 'strict', name: 'Strict offering', description: 'Restricted request', category: 'hardware', icon: 'bi-laptop', color: 'primary', version: 1,
    cost: 100, currency: 'GBP', billingModel: 'one_time', pricing: [], approvalRequired: false, approverType: 'none', fulfilmentDurationMinutes: 30,
    formFields: [{ name: 'title', label: 'Summary', type: 'text', required: true, col: 12 }],
    permissions: { canRequest: true }, access: { read: true, create: false, manage: false },
  };
  const request = {
    id: 'srv_strict', reference: 'SR-STRICT', title: 'Strict request', description: 'Guarded request', status: 'new', approvalPending: false,
    catalogueItemName: 'Strict offering', formData: { title: 'Strict request' }, events: [], createdAt: '2026-12-19T09:00:00Z', updatedAt: '2026-12-19T09:00:00Z',
    permissions: { canCancel: true, canReopen: true, canMessage: true },
    access: { read: true, create: false, message: false, cancel: false, reopen: false },
  };
  const incident = {
    id: 'tkt_strict', number: 'INC-STRICT', title: 'Strict incident', description: 'Guarded incident', status: 'resolved', priority: 'low',
    createdAt: '2026-12-18T09:00:00Z', updatedAt: '2026-12-18T12:00:00Z', resolvedAt: '2026-12-18T12:00:00Z', requesterName: 'Dana Demo', requesterEmail: 'demo@example.test',
    timeline: [], replyReopens: false, permissions: { canReply: true, replyReopens: true }, access: { read: true, reply: false },
  };
  stubDataSource({
    getPlazaOverview: async () => strictOverview,
    listPlazaCategories: async () => ({ items: [{ id: 'hardware', label: 'Hardware', description: '', icon: 'bi-pc-display', color: 'primary', sortOrder: 10 }], total: 1 }),
    listPlazaCatalogue: async () => ({ items: [offering], total: 1 }),
    listPlazaRequests: async () => ({ items: [request], counts: { total: 1 } }),
    getPlazaRequest: async () => request,
    listPlazaIncidents: async () => ({ items: [incident], counts: { total: 1, open: 0 } }),
    getPlazaIncident: async () => incident,
    listPlazaApprovals: async () => ({ items: [{ approval: { id: 'apr_strict', status: 'pending', permissions: { canDecide: true }, access: { read: true, decide: false, delegate: false } }, request: { id: 'srv_strict', reference: 'SR-STRICT', title: 'Strict request' } }], counts: { total: 1 } }),
    listPlazaProducts: async () => ({ items: [{ id: 'prd_strict', offeringName: 'Strict product', status: 'active', quantity: 1, canRemove: true, removalCatalogItemId: 'cat_remove', removalOffering: null, permissions: { canRemove: true }, access: { read: true, manage: false, update: false, remove: false } }], permissions: { canManageProducts: true }, access: { read: true, manage: false } }),
  });

  await renderWorkPlazaPage({ path: '/plaza', query: { category: 'hardware' }, params: {}, isCurrent: () => true });
  const requestButton = await waitFor(() => document.querySelector('[data-plaza-request-offering="cat_strict"]'));
  assert.equal(requestButton.disabled, true, 'overview access submit_request=false disables request despite legacy canSubmitRequests=true');

  await renderWorkPlazaPage({ path: '/plaza/requests', query: {}, params: {}, isCurrent: () => true });
  const requestCard = await waitFor(() => document.querySelector('[data-plaza-request-card="srv_strict"]'));
  requestCard.querySelector('[data-plaza-open-request="srv_strict"]').click();
  const requestModal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(requestModal.querySelector('[data-plaza-send-request-message]'), null, 'request access message=false hides follow-up composer despite legacy canMessage=true');
  assert.equal(requestModal.querySelector('[data-plaza-request-action="cancel"]'), null, 'request access cancel=false hides cancel');
  assert.equal(requestModal.querySelector('[data-plaza-request-action="reopen"]'), null, 'request access reopen=false hides reopen');
  requestModal.querySelector('[data-bs-dismiss="modal"]')?.click();

  await renderWorkPlazaPage({ path: '/plaza/incidents', query: {}, params: {}, isCurrent: () => true });
  const incidentCard = await waitFor(() => document.querySelector('[data-plaza-incident-card="tkt_strict"]'));
  incidentCard.querySelector('[data-plaza-open-incident="tkt_strict"]').click();
  const incidentModal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(incidentModal.querySelector('[data-plaza-send-incident-reply]'), null, 'incident access reply=false hides reply composer despite legacy canReply=true');
  incidentModal.querySelector('[data-bs-dismiss="modal"]')?.click();

  await renderWorkPlazaPage({ path: '/plaza/approvals', query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-plaza-approval-card="apr_strict"]'));
  assert.equal(document.querySelector('[data-plaza-approve="apr_strict"]').disabled, true, 'approval access decide=false disables approve despite legacy canDecide=true');
  assert.equal(document.querySelector('[data-plaza-reject="apr_strict"]').disabled, true, 'approval access decide=false disables reject');

  await renderWorkPlazaPage({ path: '/plaza/products', query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-plaza-product-card="prd_strict"]'));
  assert.equal(document.querySelector('[data-plaza-remove-product="prd_strict"]'), null, 'product access remove=false hides removal action despite legacy canRemove=true');
});
