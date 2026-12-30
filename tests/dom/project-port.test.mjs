import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { createFrameworkRuntime } = await import('../../public/assets/js/framework/index.js');
const { Router } = await import('../../public/assets/js/core/router.js');
const { clearFrameworkSlots, hasFrameworkSlot } = await import('../../public/assets/js/framework/slots.js');
const { registerProjectSlots } = await import('../../public/assets/js/ui/projects/slots.js');
const { PROJECT_DATA_CALLS } = await import('../../public/assets/js/ui/projects/data.js');

function field(name, extra = {}) {
  return { name, type: 'string', source: 'stored', readable: true, writable: false, redacted: false, projected: true, deniedWrite: false, ...extra };
}

function queryContract(filters = {}, search = [], sorts = ['updatedAt'], scopeKinds = ['tenant']) {
  return {
    filters: Object.fromEntries(Object.entries(filters).map(([name, fieldName]) => [name, { field: fieldName, operators: ['eq', 'in'] }])),
    search, sorts, defaultSort: sorts[0] || 'updatedAt', defaultOrder: 'desc', defaultLimit: 50, maxLimit: 100,
    scopeKinds, scopeValues: {}, expands: [],
  };
}

function method(operation, httpMethod, path, query = null) {
  return {
    id: operation, operation, httpMethod, path, classification: 'method', allowed: true, reason: 'allowed',
    query, fields: { fields: { id: field('id'), name: field('name'), title: field('title'), status: field('status'), reference: field('reference'), projectId: field('projectId') }, readableFields: ['id', 'name', 'title', 'status', 'reference', 'projectId'], writableFields: [], redactedFields: [], deniedWriteFields: [], projectedFields: [] },
    obligations: [], requiresApproval: false, fourEyes: false, auditRequired: false, action: null, ui: {},
  };
}

function makeProjection() {
  const projectQuery = queryContract({ type: 'type', status: 'status' }, ['name', 'key'], ['key']);
  const workQuery = queryContract({ projectId: 'projectId', status: 'status' }, ['title', 'reference'], ['reference']);
  const screens = {
    'app:scope_crepe:screen.portfolio': {
      id: 'app:scope_crepe:screen.portfolio', object: 'app:scope_crepe:project', kind: 'custom', title: 'Projects', subtitle: 'Portfolio', form: null, template: null,
      slots: [{ id: 'portfolio_page', region: 'main', component: 'projects-portfolio', kind: 'custom', label: 'Projects portfolio', metadata: {} }],
      metadata: { route: '/projects', operation: 'list' }, route: '/projects', operation: 'list', allowed: true, reason: 'allowed',
      navigation: { group: 'portfolio', key: 'projects', label: 'Projects', icon: 'bi-kanban-fill', order: 10 },
    },
    'app:scope_crepe:screen.project_backlog': {
      id: 'app:scope_crepe:screen.project_backlog', object: 'app:scope_crepe:project', kind: 'custom', title: 'Backlog & epics', subtitle: '', form: null, template: null,
      slots: [{ id: 'project_backlog_page', region: 'main', component: 'project-backlog', kind: 'custom', label: 'Project backlog', metadata: {} }],
      metadata: { route: '/projects/:id/backlog', operation: 'backlog' }, route: '/projects/:id/backlog', operation: 'backlog', allowed: true, reason: 'allowed', navigation: null,
    },
    'app:scope_crepe:screen.work_items': {
      id: 'app:scope_crepe:screen.work_items', object: 'app:scope_crepe:work_item', kind: 'list', title: 'Work items', subtitle: '', form: 'work_item', template: null,
      slots: [], metadata: { route: '/work-items', operation: 'list' }, route: '/work-items', operation: 'list', allowed: true, reason: 'allowed',
      navigation: { group: 'delivery', key: 'work-items', label: 'Work items', icon: 'bi-list-task', order: 10 },
    },
  };
  return {
    schema: 'tiny-tickets-effective-access-v1', schemaVersion: 1, contextFingerprint: 'fp-proj', etag: 'etag-proj',
    actor: { id: 'usr_demo', kind: 'user', actorless: false, tenantId: 'ten_1', tenantSlug: 'northwind', teamIds: [], memberTeamIds: [], managerTeamIds: [], managedTeamIds: [], teamSubtreeIds: [], activeTeamId: null },
    context: { app: 'scope_crepe', workspaceId: null, workspaceType: null, objectType: null, objectId: null, screen: null, operation: null, activeTeamId: null, scope: {}, hasQuery: false, hasInput: false, fingerprint: 'fp-proj' },
    cache: { key: 'cache-proj', hit: false, epoch: 1, ttlSeconds: 60, dependencies: [], versions: {} },
    apps: {
      scope_crepe: {
        id: 'scope_crepe', label: 'Scope Crepe', brand: 'Scope Crepe', icon: 'bi-kanban-fill', enabled: true, schemaVersion: 1, modelVersion: '2026.12',
        landing: { screen: 'app:scope_crepe:screen.portfolio', route: '/projects' },
        tree: [
          { id: 'app:scope_crepe:project', label: 'Project', icon: 'bi-kanban-fill', scope: 'tenant', children: [{ id: 'app:scope_crepe:work_item', label: 'Work item', icon: 'bi-list-task', scope: 'tenant', children: [] }] },
          { id: 'app:scope_crepe:work_item', label: 'Work item', icon: 'bi-list-task', scope: 'tenant', children: [] },
        ],
        navigation: [
          { id: 'portfolio', label: 'Portfolio', labelKey: '', icon: 'bi-kanban-fill', links: [{ screen: 'app:scope_crepe:screen.portfolio', key: 'projects', route: '/projects', href: '#/projects', label: 'Projects', labelKey: '', icon: 'bi-kanban-fill' }] },
          { id: 'delivery', label: 'Delivery', labelKey: '', icon: 'bi-list-task', links: [{ screen: 'app:scope_crepe:screen.work_items', key: 'work-items', route: '/work-items', href: '#/work-items', label: 'Work items', labelKey: '', icon: 'bi-list-task' }] },
        ],
        objects: {
          'app:scope_crepe:project': {
            id: 'app:scope_crepe:project', label: 'Project', fields: { id: field('id'), name: field('name'), key: field('key'), type: field('type'), status: field('status'), archived: field('archived'), permissions: field('permissions'), access: field('access') },
            access: { list: true, read: true, backlog: true }, methods: {
              list: method('list', 'GET', '/api/projects', projectQuery),
              read: method('read', 'GET', '/api/projects/{id}'),
              backlog: method('backlog', 'GET', '/api/projects/{id}/backlog'),
            }, actions: [],
          },
          'app:scope_crepe:work_item': {
            id: 'app:scope_crepe:work_item', label: 'Work item', fields: { id: field('id'), title: field('title'), reference: field('reference'), status: field('status'), projectId: field('projectId') },
            access: { list: true }, methods: { list: method('list', 'GET', '/api/work-items', workQuery) }, actions: [],
          },
        },
        screens,
      },
    },
    routes: {},
  };
}

const calls = [];
const originalCallAppMethod = dataSource.callAppMethod;

function projectHeader(overrides = {}) {
  return {
    id: 'prj_1', key: 'ATL', name: 'Atlas Replatform', type: 'scrum', typeLabel: 'Scrum', status: 'active', statusLabel: 'Active', archived: false,
    capabilities: { sprints: true, wipLimits: false, phases: false, roadmap: true }, stats: { total: 1, done: 0, inProgress: 1, todo: 0, progress: 0, pointsTotal: 3, pointsDone: 0 },
    forecast: { forecastCost: 1200, currency: 'GBP' }, permissions: { canManage: true, canWork: true, canCeremonies: true }, access: { view: true, work: true, manage: true, ceremony: true },
    ...overrides,
  };
}

async function dispatchProjectCall(args = {}) {
  calls.push(args);
  const method = String(args.httpMethod || 'GET').toUpperCase();
  const path = args.path || '';
  if (method === 'GET' && path === '/api/projects') {
    return { data: { projects: [projectHeader()], total: 1, counts: { scrum: 1, kanban: 0, waterfall: 0 } } };
  }
  if (method === 'GET' && path === '/api/projects/roadmap') return { data: { projects: [projectHeader()], availableProjects: [projectHeader()], epics: [], dependencies: [], range: { from: null, to: null }, total: 0 } };
  if (method === 'GET' && path === '/api/projects/prj_1/backlog') {
    const row = { id: 'wi_1', projectId: 'prj_1', reference: 'ATL-1', title: 'Customer sees request status', type: 'story', typeLabel: 'User story', status: 'in_progress', statusLabel: 'In progress', priority: 'high', priorityLabel: 'High', storyPoints: 3, labels: [], access: { update: true, delete: true, comment: true } };
    return { data: { project: projectHeader(), epics: [], items: [row], total: 1, capabilities: { workItemTypes: ['epic', 'story', 'task', 'bug', 'subtask'] }, permissions: { canWork: true }, access: { view: true, work: true } } };
  }
  if (method === 'GET' && path === '/api/work-items') {
    return { data: { rows: [{ id: 'wi_1', reference: 'ATL-1', title: 'Customer sees request status', status: 'in_progress', projectId: 'prj_1' }], total: 1 } };
  }
  return { data: {} };
}

function baseMeta() {
  return {
    app: { name: 'Tiny Tickets', version: '1.12.0' },
    workspacePlugins: { available: { scope_crepe: { id: 'scope_crepe', label: 'Scope Crepe', brand: 'Scope Crepe', enabled: true, railIcon: 'bi-kanban-fill', railShortLabel: 'SC', entryRoute: '/projects' } }, enabled: ['scope_crepe'], canManage: true },
    platform: { canAccessSetup: true },
    projectPermissions: { canCreate: true, accessMap: { create: true } },
    projectTypes: [{ id: 'scrum', label: 'Scrum', color: 'primary', icon: 'bi-arrow-repeat' }],
    projectStatuses: [{ id: 'active', label: 'Active', color: 'success', icon: 'bi-play-circle' }],
    workItemTypes: [{ id: 'story', label: 'User story', color: 'success', icon: 'bi-bookmark-star' }],
    workItemStatuses: [{ id: 'backlog', label: 'Backlog', category: 'todo', column: false, color: 'secondary', icon: 'bi-inbox' }, { id: 'in_progress', label: 'In progress', category: 'doing', column: true, color: 'primary', icon: 'bi-play-circle' }],
    priorities: [{ id: 'high', label: 'High', color: 'danger', icon: 'bi-flag-fill', rank: 1 }],
    projectUsers: [{ id: 'usr_demo', name: 'Dana Demo', label: 'Dana Demo', active: true }],
    projectEpics: [], parentItems: [], projectSprints: [], projectWorkItems: [], projectCurrencies: [{ value: 'GBP', label: 'British pound' }], projectDefaultCurrency: 'GBP',
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
  };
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
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC', brandColor: '#4f8cff' };
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
  clearFrameworkSlots();
  registerProjectSlots();
  calls.length = 0;
  dataSource.getEffectiveAccess = async () => makeProjection();
  dataSource.callAppMethod = async (args) => dispatchProjectCall(args);
  router = new Router();
  runtime = createFrameworkRuntime({ router, dataSource });
});

afterEach(() => {
  dataSource.callAppMethod = originalCallAppMethod;
  delete dataSource.getEffectiveAccess;
  clearFrameworkSlots();
});

test('Scope Crepe framework slots are registered and portfolio/backlog screens use projected methods', async () => {
  await runtime.bootstrap(router);
  for (const id of ['projects-portfolio', 'projects-roadmap', 'projects-portfolio-report', 'project-overview', 'project-backlog', 'project-board', 'project-planning', 'project-standup', 'project-ceremonies', 'project-ceremony-records', 'project-prince2', 'sprint-review', 'work-item-detail']) {
    assert.equal(hasFrameworkSlot(id), true, `Scope Crepe slot registered: ${id}`);
  }
  await navigate('/projects');
  assert.ok(document.querySelector('[data-framework-shell][data-framework-app="scope_crepe"]'));
  assert.ok(document.querySelector('[data-framework-nav="projects"]'));
  assert.ok(document.querySelector('[data-framework-tree-node="app:scope_crepe:project"]'));
  const card = await waitFor(() => document.querySelector('[data-project-id="prj_1"]'));
  assert.match(card.textContent, /Atlas Replatform/);
  assert.ok(calls.some((call) => call.path === '/api/projects' && call.httpMethod === 'GET'), 'portfolio loaded through projected project list method');

  calls.length = 0;
  await navigate('/projects/prj_1/backlog');
  const list = await waitFor(() => document.querySelector('[data-backlog-items]'));
  assert.match(list.textContent, /Customer sees request status/);
  assert.ok(calls.some((call) => call.path === '/api/projects/prj_1/backlog' && call.httpMethod === 'GET'), 'backlog slot used projected method endpoint');
});

test('Scope Crepe generic work-item list renders projected rows through the framework runtime', async () => {
  await runtime.bootstrap(router);
  await navigate('/work-items');
  const frameworkTable = await waitFor(() => document.querySelector('[data-framework-table]'));
  assert.ok(document.querySelector('[data-framework-screen][data-screen-id="app:scope_crepe:screen.work_items"]'));
  assert.match(frameworkTable.textContent, /Customer sees request status/);
  assert.ok(calls.some((call) => call.path === '/api/work-items' && call.httpMethod === 'GET'));
  for (const legacy of ['listProjects', 'createProject', 'createWorkItem', 'getPrince2Governance']) {
    assert.equal(typeof dataSource[legacy], 'undefined', `legacy dataSource.${legacy} removed`);
    assert.ok(PROJECT_DATA_CALLS[legacy], `projected call mapping exists for ${legacy}`);
  }
});
