import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { createFrameworkRuntime } = await import('../../public/assets/js/framework/index.js');
const { clearFrameworkSlots, hasFrameworkSlot } = await import('../../public/assets/js/framework/slots.js');
const { registerSkywriterSlots } = await import('../../public/assets/js/ui/skywriter-slots.js');

function field(name, extra = {}) {
  return { name, type: 'string', source: 'stored', readable: true, writable: false, redacted: false, projected: true, deniedWrite: false, ...extra };
}

function queryContract(filters = {}, search = [], sorts = ['updatedAt', 'createdAt', 'name'], scopeKinds = ['tenant']) {
  return {
    filters: Object.fromEntries(Object.entries(filters).map(([name, fieldName]) => [name, { field: fieldName, operators: ['eq', 'in'] }])),
    search, sorts, defaultSort: 'updatedAt', defaultOrder: 'desc', defaultLimit: 50, maxLimit: 100,
    scopeKinds, scopeValues: {}, expands: [],
  };
}

function method(operation, httpMethod, path, query = null) {
  return {
    id: operation, operation, httpMethod, path, classification: 'method', allowed: true, reason: 'allowed',
    query, fields: { fields: { id: field('id'), name: field('name'), status: field('status'), siteId: field('siteId'), updatedAt: field('updatedAt') }, readableFields: ['id', 'name', 'siteId', 'status', 'updatedAt'], writableFields: [], redactedFields: [], deniedWriteFields: [], projectedFields: [] },
    obligations: [], requiresApproval: false, fourEyes: false, auditRequired: false, action: null, ui: {},
  };
}

function makeProjection() {
  const fields = {
    id: field('id'), name: field('name'), status: field('status'), siteId: field('siteId'),
    location: field('location'), updatedAt: field('updatedAt'), createdAt: field('createdAt'),
  };
  const sitesQuery = queryContract({ status: 'status' }, ['name', 'location'], ['updatedAt', 'createdAt', 'name']);
  const templatesQuery = queryContract({ siteId: 'siteId', status: 'status' }, ['name', 'description'], ['updatedAt', 'createdAt', 'name']);
  const screens = {
    'app:skywriter:screen.operations': {
      id: 'app:skywriter:screen.operations', object: 'app:skywriter:operation', kind: 'custom', title: 'Operations', subtitle: '', form: null, template: null,
      slots: [{ id: 'operations_page', region: 'main', component: 'skywriter-operations', kind: 'custom', label: 'Operations', metadata: {} }],
      metadata: { route: '/skywriter/operations', operation: 'list' }, route: '/skywriter/operations', operation: 'list', allowed: true, reason: 'allowed',
      navigation: { group: 'operations', key: 'operations', label: 'Operations', icon: 'bi-arrow-repeat', order: 10 },
    },
    'app:skywriter:screen.billing': {
      id: 'app:skywriter:screen.billing', object: 'app:skywriter:rate_card', kind: 'custom', title: 'Billing', subtitle: '', form: null, template: null,
      slots: [{ id: 'billing_page', region: 'main', component: 'skywriter-billing', kind: 'custom', label: 'Billing', metadata: {} }],
      metadata: { route: '/skywriter/billing', operation: 'list' }, route: '/skywriter/billing', operation: 'list', allowed: true, reason: 'allowed',
      navigation: { group: 'operations', key: 'billing', label: 'Billing', icon: 'bi-receipt', order: 40 },
    },
    'app:skywriter:screen.settings': {
      id: 'app:skywriter:screen.settings', object: 'app:skywriter:settings', kind: 'custom', title: 'Skywriter settings', subtitle: '', form: null, template: null,
      slots: [{ id: 'settings_page', region: 'main', component: 'skywriter-settings', kind: 'custom', label: 'Skywriter settings', metadata: {} }],
      metadata: { route: '/admin/skywriter/settings', operation: 'read' }, route: '/admin/skywriter/settings', operation: 'read', allowed: true, reason: 'allowed', navigation: null,
    },
    'app:skywriter:screen.sites': {
      id: 'app:skywriter:screen.sites', object: 'app:skywriter:site', kind: 'list', title: 'Sites', subtitle: '', form: 'skywriter_site', template: null,
      slots: [{ id: 'sites_page', region: 'main', component: 'skywriter-sites', kind: 'custom', label: 'Sites', metadata: {} }],
      metadata: { route: '/skywriter/sites', operation: 'list' }, route: '/skywriter/sites', operation: 'list', allowed: true, reason: 'allowed',
      navigation: { group: 'fleet', key: 'sites', label: 'Sites', icon: 'bi-geo-alt', order: 20 },
    },
    'app:skywriter:screen.templates': {
      id: 'app:skywriter:screen.templates', object: 'app:skywriter:template', kind: 'list', title: 'Templates', subtitle: '', form: 'skywriter_template', template: null,
      slots: [], metadata: { route: '/skywriter/templates', operation: 'list' }, route: '/skywriter/templates', operation: 'list', allowed: true, reason: 'allowed',
      navigation: { group: 'resources', key: 'templates', label: 'Templates', icon: 'bi-file-earmark-richtext', order: 30 },
    },
  };
  return {
    schema: 'tiny-tickets-effective-access-v1', schemaVersion: 1, contextFingerprint: 'fp-sky', etag: 'etag-sky',
    actor: { id: 'usr_demo', kind: 'user', actorless: false, tenantId: 'ten_1', tenantSlug: 'northwind', teamIds: [], memberTeamIds: [], managerTeamIds: [], managedTeamIds: [], teamSubtreeIds: [], activeTeamId: null },
    context: { app: 'skywriter', workspaceId: null, workspaceType: null, objectType: null, objectId: null, screen: null, operation: null, activeTeamId: null, scope: {}, hasQuery: false, hasInput: false, fingerprint: 'fp-sky' },
    cache: { key: 'cache-sky', hit: false, epoch: 1, ttlSeconds: 60, dependencies: [], versions: {} },
    apps: {
      skywriter: {
        id: 'skywriter', label: 'Skywriter', brand: 'Skywriter', icon: 'bi-hdd-rack-fill', enabled: true, schemaVersion: 1, modelVersion: '2026.12',
        landing: { screen: 'app:skywriter:screen.sites', route: '/skywriter/sites' },
        tree: [
          { id: 'app:skywriter:site', label: 'Site', icon: 'bi-geo-alt', scope: 'platform', children: [] },
          { id: 'app:skywriter:template', label: 'VM template', icon: 'bi-file-earmark-richtext', scope: 'tenant', children: [] },
        ],
        navigation: [
          { id: 'fleet', label: 'Fleet', labelKey: '', icon: 'bi-hdd-rack', links: [{ screen: 'app:skywriter:screen.sites', key: 'sites', route: '/skywriter/sites', href: '#/skywriter/sites', label: 'Sites', labelKey: '', icon: 'bi-geo-alt' }] },
          { id: 'resources', label: 'Resources', labelKey: '', icon: 'bi-boxes', links: [{ screen: 'app:skywriter:screen.templates', key: 'templates', route: '/skywriter/templates', href: '#/skywriter/templates', label: 'Templates', labelKey: '', icon: 'bi-file-earmark-richtext' }] },
          { id: 'operations', label: 'Operations', labelKey: '', icon: 'bi-arrow-repeat', links: [
            { screen: 'app:skywriter:screen.operations', key: 'operations', route: '/skywriter/operations', href: '#/skywriter/operations', label: 'Operations', labelKey: '', icon: 'bi-arrow-repeat' },
            { screen: 'app:skywriter:screen.billing', key: 'billing', route: '/skywriter/billing', href: '#/skywriter/billing', label: 'Billing', labelKey: '', icon: 'bi-receipt' },
          ] },
        ],
        objects: {
          'app:skywriter:operation': { id: 'app:skywriter:operation', label: 'Skywriter operation', fields, access: { list: true, read: true, create: true }, methods: {
            list: method('list', 'GET', '/api/skywriter/operations', queryContract({ status: 'status' }, ['type'], ['updatedAt', 'createdAt'])),
            create: method('create', 'POST', '/api/skywriter/operations'),
          }, actions: [] },
          'app:skywriter:rate_card': { id: 'app:skywriter:rate_card', label: 'Rate card', fields, access: { list: true, read: true }, methods: {
            list: method('list', 'GET', '/api/skywriter/rate-cards', queryContract({ scope: 'scope' }, ['name'], ['updatedAt', 'createdAt'])),
          }, actions: [] },
          'app:skywriter:billing_account': { id: 'app:skywriter:billing_account', label: 'Billing account', fields, access: { list: true, read: true }, methods: {
            list: method('list', 'GET', '/api/skywriter/billing-accounts', queryContract({}, ['name'], ['updatedAt', 'createdAt'])),
          }, actions: [] },
          'app:skywriter:invoice_draft': { id: 'app:skywriter:invoice_draft', label: 'Invoice draft', fields, access: { list: true, read: true }, methods: {
            list: method('list', 'GET', '/api/skywriter/invoice-drafts', queryContract({}, ['billingAccountName'], ['updatedAt', 'createdAt'])),
          }, actions: [] },
          'app:skywriter:settings': { id: 'app:skywriter:settings', label: 'Skywriter settings', fields, access: { read: true }, methods: {
            read: method('read', 'GET', '/api/skywriter/settings'),
          }, actions: [] },
          'app:skywriter:secret_ref': { id: 'app:skywriter:secret_ref', label: 'Secret reference', fields, access: { list: true }, methods: {
            list: method('list', 'GET', '/api/skywriter/secret-refs', queryContract()),
          }, actions: [] },
          'app:skywriter:enrollment': { id: 'app:skywriter:enrollment', label: 'Enrollment', fields, access: { list: true }, methods: {
            list: method('list', 'GET', '/api/skywriter/enrollments', queryContract()),
          }, actions: [] },
          'app:skywriter:identity_credential': { id: 'app:skywriter:identity_credential', label: 'Identity credential', fields, access: { list: true }, methods: {
            list: method('list', 'GET', '/api/skywriter/identity-credentials', queryContract()),
          }, actions: [] },
          'app:skywriter:console_signing_key': { id: 'app:skywriter:console_signing_key', label: 'Console signing key', fields, access: { read: true }, methods: {
            read: method('read', 'GET', '/api/skywriter/console-signing-key'),
          }, actions: [] },
          'app:skywriter:production_readiness': { id: 'app:skywriter:production_readiness', label: 'Production readiness', fields, access: { read: true }, methods: {
            read: method('read', 'GET', '/api/skywriter/production-readiness'),
          }, actions: [] },
          'app:skywriter:site': {
            id: 'app:skywriter:site', label: 'Site', description: '', icon: 'bi-geo-alt', scope: 'platform', parent: null, children: [],
            fields, access: { list: true, read: true }, methods: {
              list: method('list', 'GET', '/api/skywriter/sites', sitesQuery),
              create: method('create', 'POST', '/api/skywriter/sites'),
              read: method('read', 'GET', '/api/skywriter/sites/{id}'),
              update: method('update', 'PATCH', '/api/skywriter/sites/{id}'),
              delete: method('delete', 'DELETE', '/api/skywriter/sites/{id}'),
            },
            actions: [{ operation: 'create', placement: 'global', allowed: true, reason: 'allowed', action: { placement: 'global', label: 'Create' } }],
          },
          'app:skywriter:template': {
            id: 'app:skywriter:template', label: 'VM template', description: '', icon: 'bi-file-earmark-richtext', scope: 'tenant', parent: null, children: [],
            fields, access: { list: true, read: true }, methods: {
              list: method('list', 'GET', '/api/skywriter/templates', templatesQuery),
            },
            actions: [],
          },
        },
        screens,
      },
    },
    routes: {},
  };
}

let runtime = null;
let router = null;
const originals = {};
const calls = [];
const handlers = {
  listSites: async (query) => ({ items: [{ id: 'sws_1', name: 'Frankfurt DC 1', location: 'Frankfurt', status: 'ready', statusLabel: 'Ready', desiredGeneration: 1, observedGeneration: 1, access: { read: true, update: true, delete: true } }], total: 1, permissions: { canManageSites: true }, filters: query }),
  listTemplates: async () => ({ items: [{ id: 'swtmpl_1', name: 'Ubuntu base', siteId: 'sws_1', status: 'active', statusLabel: 'Active', updatedAt: '2026-12-25T10:00:00Z' }], total: 1, permissions: { canManageVms: true } }),
};

async function dispatchSkywriterCall(args = {}) {
  calls.push(args);
  const method = String(args.httpMethod || 'GET').toUpperCase();
  const path = args.path || '';
  if (method === 'GET' && path === '/api/skywriter/sites') return { data: await handlers.listSites(args.query || {}) };
  if (method === 'GET' && path === '/api/skywriter/templates') return { data: await handlers.listTemplates(args.query || {}) };
  if (method === 'GET' && path === '/api/skywriter/overview') return { data: { counts: { sites: 1, readySites: 1, operations: 0, observations: 0 }, provider: { mode: 'local', billingMode: 'disabled', health: { status: 'ok', provider: 'local', version: 'mock' }, capabilities: { supportedFeatures: [] } }, sites: [], recentOperations: [], recentObservations: [], permissions: { canManageSites: true }, access: { read: true } } };
  if (method === 'GET' && path === '/api/skywriter/operations') return { data: { items: [], total: 0, permissions: { canCreate: true } } };
  if (method === 'GET' && path === '/api/skywriter/rate-cards') return { data: { items: [], total: 0, billing: { mode: 'disabled', enabled: false }, permissions: {}, options: {} } };
  if (method === 'GET' && path === '/api/skywriter/billing-accounts') return { data: { items: [], total: 0, billing: { mode: 'disabled', enabled: false }, permissions: {}, options: {} } };
  if (method === 'GET' && path === '/api/skywriter/invoice-drafts') return { data: { items: [], total: 0, billing: { mode: 'disabled', enabled: false }, permissions: {}, options: {} } };
  if (method === 'GET' && path === '/api/skywriter/settings') return { data: { settings: { providerMode: 'local', billingMode: 'disabled', deploymentMode: 'development' }, access: { read: true, manage: true }, permissions: { canManage: true, canManageSecrets: true }, providerModes: [{ id: 'local', label: 'Local mock' }], haModes: [], deploymentModes: [], billingModes: [], provider: { mode: 'local', health: { status: 'ok', provider: 'local', version: 'mock' } }, billing: { mode: 'disabled', enabled: false, metrics: [] }, metrics: [], productionReadiness: { mode: 'development', ready: true, checks: [] }, controlPlane: null } };
  if (method === 'GET' && path === '/api/skywriter/secret-refs') return { data: { items: [], total: 0, permissions: { canManageSecrets: true } } };
  if (method === 'GET' && path === '/api/skywriter/enrollments') return { data: { items: [], total: 0, permissions: { canIssue: true } } };
  if (method === 'GET' && path === '/api/skywriter/identity-credentials') return { data: { items: [], total: 0, permissions: { canRotate: true } } };
  if (method === 'GET' && path === '/api/skywriter/console-signing-key') return { data: { credential: null, permissions: { canRotate: true } } };
  if (method === 'GET' && path === '/api/skywriter/production-readiness') return { data: { mode: 'development', ready: true, checks: [], boundary: 'test' } };
  return { data: {} };
}

function baseMeta() {
  return {
    app: { name: 'Tiny Tickets', version: '1.12.0' },
    workspacePlugins: { available: { skywriter: { id: 'skywriter', label: 'Skywriter', brand: 'Skywriter', enabled: true, railIcon: 'bi-hdd-rack-fill', railShortLabel: 'SW', entryRoute: '/skywriter' } }, enabled: ['skywriter'], canManage: true },
    platform: { canAccessSetup: true },
    skywriter: { permissions: { accessMap: { read: true, manage_sites: true, manage_vms: true } } },
    skywriterSites: [{ id: 'sws_1', name: 'Frankfurt DC 1' }],
    skywriterHosts: [{ id: 'swh_1', name: 'KVM host 1' }],
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
  };
}

async function navigate(path, query = {}, params = {}) {
  window.location.hash = `#${path}`;
  await runtime.handleRoute({ path, query, params, isCurrent: () => true });
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC', brandColor: '#4f8cff' };
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:master_administrator'], roleLabel: 'Master Administrator', assignments: [] };
  clearFrameworkSlots();
  registerSkywriterSlots();
  calls.length = 0;
  dataSource.getEffectiveAccess = async () => makeProjection();
  dataSource.callAppMethod = async (args) => dispatchSkywriterCall(args);
  for (const [name, impl] of Object.entries({ listSkywriterSites: async () => { throw new Error('legacy dataSource.listSkywriterSites must not be used'); }, getSkywriterOverview: async () => { throw new Error('legacy dataSource.getSkywriterOverview must not be used'); } })) {
    originals[name] = dataSource[name];
    dataSource[name] = impl;
  }
  runtime = createFrameworkRuntime({ dataSource });
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originals)) dataSource[name] = impl;
  delete dataSource.getEffectiveAccess;
  delete dataSource.callAppMethod;
  clearFrameworkSlots();
});

test('Skywriter framework slots are registered and drive the sites portal through projected methods', async () => {
  for (const id of ['skywriter-overview', 'skywriter-sites', 'skywriter-site-detail', 'skywriter-site-cells', 'skywriter-site-cell-detail', 'skywriter-hosts', 'skywriter-host-detail', 'skywriter-virtual-machines', 'skywriter-storage', 'skywriter-networks', 'skywriter-guest-images', 'skywriter-operations', 'skywriter-operation-detail', 'skywriter-plans', 'skywriter-plan-detail', 'skywriter-approvals', 'skywriter-usage', 'skywriter-billing', 'skywriter-backups', 'skywriter-recovery', 'skywriter-upgrades', 'skywriter-rollout-detail', 'skywriter-healing', 'skywriter-alerts', 'skywriter-audit-log', 'skywriter-settings']) {
    assert.equal(hasFrameworkSlot(id), true, `Skywriter slot registered: ${id}`);
  }
  await navigate('/skywriter/sites', {});
  assert.ok(document.querySelector('[data-framework-shell][data-framework-app="skywriter"]'));
  assert.ok(document.querySelector('[data-framework-nav="sites"]'));
  assert.ok(document.querySelector('[data-framework-tree-node="app:skywriter:site"]'));
  const table = await waitFor(() => document.querySelector('[data-skywriter-sites]'));
  assert.match(table.textContent, /Frankfurt DC 1/);
  assert.ok(document.querySelector('[data-skywriter-site-row="sws_1"]'));
  const siteCall = calls.find((call) => call.path === '/api/skywriter/sites');
  assert.ok(siteCall, 'sites list used the projected method endpoint');
  assert.equal(siteCall.httpMethod, 'GET');
});

test('Skywriter templates screen renders through the generic framework list from projected rows', async () => {
  await navigate('/skywriter/templates', {});
  const frameworkTable = await waitFor(() => document.querySelector('[data-framework-table]'));
  assert.ok(document.querySelector('[data-framework-screen][data-screen-id="app:skywriter:screen.templates"]'));
  assert.match(frameworkTable.textContent, /Ubuntu base/);
  assert.ok(calls.some((call) => call.path === '/api/skywriter/templates'));
});


test('Skywriter operations, billing and settings framework slots route through projected methods', async () => {
  await navigate('/skywriter/operations', {});
  assert.ok(await waitFor(() => document.querySelector('[data-skywriter-operations]')), 'operations slot renders inside framework shell');
  assert.ok(calls.some((call) => call.path === '/api/skywriter/operations' && call.httpMethod === 'GET'), 'operations list used projected method endpoint');
  assert.ok(document.querySelector('[data-framework-nav="operations"]'), 'framework operations nav entry rendered');

  await navigate('/skywriter/billing', {});
  assert.ok(await waitFor(() => document.querySelector('[data-skywriter-billing]')), 'billing slot renders inside framework shell');
  for (const path of ['/api/skywriter/rate-cards', '/api/skywriter/billing-accounts', '/api/skywriter/invoice-drafts']) {
    assert.ok(calls.some((call) => call.path === path && call.httpMethod === 'GET'), `billing loaded projected endpoint ${path}`);
  }

  await navigate('/admin/skywriter/settings', {});
  assert.ok(await waitFor(() => document.querySelector('[data-skywriter-settings]')), 'settings slot renders inside framework shell');
  for (const path of ['/api/skywriter/settings', '/api/skywriter/secret-refs', '/api/skywriter/enrollments', '/api/skywriter/identity-credentials', '/api/skywriter/console-signing-key', '/api/skywriter/production-readiness']) {
    assert.ok(calls.some((call) => call.path === path && call.httpMethod === 'GET'), `settings loaded projected endpoint ${path}`);
  }
});
