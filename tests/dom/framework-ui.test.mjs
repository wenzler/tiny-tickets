import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { Router } = await import('../../public/assets/js/core/router.js');
const { createFrameworkRuntime } = await import('../../public/assets/js/framework/index.js');
const { registerFrameworkSlot, clearFrameworkSlots } = await import('../../public/assets/js/framework/slots.js');

function field(name, extra = {}) {
  return { name, type: 'string', source: 'stored', readable: true, writable: false, redacted: false, projected: true, deniedWrite: false, ...extra };
}

function queryContract() {
  return {
    filters: {
      state: { field: 'state', operators: ['eq', 'in'] },
      priority: { field: 'priority', operators: ['eq', 'gte', 'lte'] },
    },
    search: ['name'],
    sorts: ['name', 'priority'],
    defaultSort: 'name',
    defaultOrder: 'asc',
    defaultLimit: 2,
    maxLimit: 5,
    scopeKinds: ['tenant', 'team'],
    scopeValues: { tenant: ['ten_demo'], team: ['team_a', 'team_b'] },
    expands: [],
  };
}

function makeProjection(overrides = {}) {
  const listFields = {
    fields: {
      id: field('id'),
      name: field('name', { metadata: { label: { en: 'Name' } } }),
      state: field('state', { metadata: { label: { en: 'State' }, enum: ['open', 'closed'] } }),
      priority: field('priority', { type: 'integer', metadata: { label: { en: 'Priority' } } }),
      secretNote: field('secretNote', { readable: false, redacted: true, metadata: { label: { en: 'Secret note' } } }),
    },
    readableFields: ['id', 'name', 'state', 'priority'],
    writableFields: [],
    redactedFields: ['secretNote'],
    deniedWriteFields: [],
    projectedFields: ['id', 'name', 'state', 'priority', 'secretNote'],
    approvalRequired: false,
    readOnly: false,
  };
  const detailFields = {
    ...listFields,
    readableFields: ['id', 'name', 'state', 'priority'],
    redactedFields: ['secretNote'],
    obligations: ['redact_fields'],
  };
  const query = queryContract();
  const app = {
    id: 'demo',
    label: 'Demo App',
    brand: 'Demo',
    icon: 'bi-box',
    enabled: true,
    schemaVersion: 1,
    modelVersion: '1.0',
    landing: { screen: 'app:demo:screen.items', route: '/demo/items' },
    tree: [{ id: 'app:demo:item', label: 'Items', icon: 'bi-box', scope: 'tenant', children: [] }],
    navigation: [{
      id: 'main', label: 'Workspace', labelKey: '', icon: 'bi-grid',
      links: [{ screen: 'app:demo:screen.items', key: 'items', route: '/demo/items', href: '#/demo/items', label: 'Items', labelKey: '', icon: 'bi-list' }],
    }],
    navigationLinks: undefined,
    objects: {
      'app:demo:item': {
        id: 'app:demo:item', label: 'Item', description: '', icon: 'bi-box', scope: 'tenant', parent: null, children: [],
        fields: {
          id: { name: 'id', type: 'string', readable: true, writable: false, redacted: false },
          name: { name: 'name', type: 'string', readable: true, writable: true, redacted: false, metadata: { label: { en: 'Name' } } },
          state: { name: 'state', type: 'string', readable: true, writable: true, redacted: false, metadata: { label: { en: 'State' }, enum: ['open', 'closed'] } },
          priority: { name: 'priority', type: 'integer', readable: true, writable: true, redacted: false, metadata: { label: { en: 'Priority' } } },
          secretNote: { name: 'secretNote', type: 'string', readable: false, writable: false, redacted: true, metadata: { label: { en: 'Secret note' } } },
        },
        access: { list: true, read: true, create: true, update: true, delete: false, run: true, freeze: false },
        methods: {
          list: { id: 'app:demo:item:list', operation: 'list', httpMethod: 'GET', path: '/api/demo/items', classification: 'method', allowed: true, reason: 'allowed', query, fields: listFields, obligations: ['audit'], requiresApproval: false, fourEyes: false, auditRequired: true, action: null, ui: {} },
          count: { id: 'app:demo:item:count', operation: 'count', httpMethod: 'GET', path: '/api/demo/items/count', classification: 'method', allowed: true, reason: 'allowed', query, fields: listFields, obligations: ['audit'], requiresApproval: false, fourEyes: false, auditRequired: true, action: null, ui: {} },
          read: { id: 'app:demo:item:read', operation: 'read', httpMethod: 'GET', path: '/api/demo/items/{id}', classification: 'method', allowed: true, reason: 'allowed', query: null, fields: detailFields, obligations: ['redact_fields', 'audit'], requiresApproval: false, fourEyes: false, auditRequired: true, action: null, ui: {} },
          create: { id: 'app:demo:item:create', operation: 'create', httpMethod: 'POST', path: '/api/demo/items', classification: 'method', allowed: true, reason: 'allowed', query: null, fields: { ...listFields, writableFields: ['name', 'state', 'priority'], readOnly: false }, obligations: ['require_approval', 'audit'], requiresApproval: true, fourEyes: false, auditRequired: true, action: { placement: 'global', label: 'New item', labelKey: '' }, ui: {} },
          update: { id: 'app:demo:item:update', operation: 'update', httpMethod: 'PATCH', path: '/api/demo/items/{id}', classification: 'method', allowed: true, reason: 'allowed', query: null, fields: { ...listFields, writableFields: ['name', 'state', 'priority'], readOnly: false }, obligations: ['audit'], requiresApproval: false, fourEyes: false, auditRequired: true, action: { placement: 'detail', label: 'Edit', labelKey: '' }, ui: {} },
          delete: { id: 'app:demo:item:delete', operation: 'delete', httpMethod: 'DELETE', path: '/api/demo/items/{id}', classification: 'method', allowed: false, reason: 'denied_capability_not_granted', query: null, fields: listFields, obligations: ['audit'], requiresApproval: false, fourEyes: false, auditRequired: true, action: { placement: 'row', label: 'Delete', labelKey: '' }, ui: {} },
          run: { id: 'app:demo:item:run', operation: 'run', httpMethod: 'POST', path: '/api/demo/items/{id}/run', classification: 'method', allowed: true, reason: 'allowed', query: null, fields: listFields, obligations: ['four_eyes', 'audit'], requiresApproval: false, fourEyes: true, auditRequired: true, action: { placement: 'detail', label: 'Run', labelKey: '' }, ui: {} },
          freeze: { id: 'app:demo:item:freeze', operation: 'freeze', httpMethod: 'POST', path: '/api/demo/items/{id}/freeze', classification: 'method', allowed: false, reason: 'read_only', query: null, fields: { ...listFields, readOnly: true }, obligations: ['read_only'], requiresApproval: false, fourEyes: false, auditRequired: false, action: { placement: 'detail', label: 'Freeze', labelKey: '' }, ui: {} },
        },
        actions: [
          { operation: 'create', placement: 'global', allowed: true, reason: 'allowed', action: { placement: 'global', label: 'New item', labelKey: '' } },
          { operation: 'update', placement: 'detail', allowed: true, reason: 'allowed', action: { placement: 'detail', label: 'Edit', labelKey: '' } },
          { operation: 'delete', placement: 'row', allowed: false, reason: 'denied_capability_not_granted', action: { placement: 'row', label: 'Delete', labelKey: '' } },
          { operation: 'run', placement: 'detail', allowed: true, reason: 'allowed', action: { placement: 'detail', label: 'Run', labelKey: '' } },
          { operation: 'freeze', placement: 'detail', allowed: false, reason: 'read_only', action: { placement: 'detail', label: 'Freeze', labelKey: '' } },
        ],
      },
    },
    screens: {
      'app:demo:screen.items': { id: 'app:demo:screen.items', object: 'app:demo:item', kind: 'list', title: 'Items', subtitle: 'All items', form: null, template: null, slots: [{ id: 'list_toolbar', region: 'toolbar', component: 'demo-widget', kind: 'custom', label: 'Demo widget', metadata: {} }], metadata: { route: '/demo/items' }, route: '/demo/items', operation: 'list', allowed: true, reason: 'allowed', navigation: { group: 'main', key: 'items', label: 'Items', icon: 'bi-list', order: 10 } },
      'app:demo:screen.detail': { id: 'app:demo:screen.detail', object: 'app:demo:item', kind: 'detail', title: 'Item detail', subtitle: 'Item record', form: null, template: null, slots: [{ id: 'item_widget', region: 'main', component: 'demo-widget', kind: 'custom', label: 'Item widget', metadata: { mode: 'detail' } }], metadata: { route: '/demo/items/:id' }, route: '/demo/items/:id', operation: 'read', allowed: true, reason: 'allowed', navigation: null },
      'app:demo:screen.create': { id: 'app:demo:screen.create', object: 'app:demo:item', kind: 'create', title: 'New item', subtitle: '', form: 'demo_item', template: null, slots: [], metadata: { route: '/demo/items/new' }, route: '/demo/items/new', operation: 'create', allowed: true, reason: 'allowed', navigation: null },
      'app:demo:screen.edit': { id: 'app:demo:screen.edit', object: 'app:demo:item', kind: 'edit', title: 'Edit item', subtitle: '', form: 'demo_item', template: null, slots: [], metadata: { route: '/demo/items/:id/edit' }, route: '/demo/items/:id/edit', operation: 'update', allowed: true, reason: 'allowed', navigation: null },
      'app:demo:screen.action': { id: 'app:demo:screen.action', object: 'app:demo:item', kind: 'action', title: 'Run action', subtitle: '', form: null, template: null, slots: [], metadata: { route: '/demo/items/:id/run' }, route: '/demo/items/:id/run', operation: 'run', allowed: true, reason: 'allowed', navigation: null },
      'app:demo:screen.freeze': { id: 'app:demo:screen.freeze', object: 'app:demo:item', kind: 'action', title: 'Freeze item', subtitle: '', form: null, template: null, slots: [], metadata: { route: '/demo/items/:id/freeze' }, route: '/demo/items/:id/freeze', operation: 'freeze', allowed: true, reason: 'allowed', navigation: null },
      'app:demo:screen.admin': { id: 'app:demo:screen.admin', object: 'app:demo:item', kind: 'list', title: 'Admin', subtitle: '', form: null, template: null, slots: [], metadata: { route: '/demo/admin' }, route: '/demo/admin', operation: 'list', allowed: false, reason: 'denied_capability_not_granted', navigation: null },
    },
  };
  return {
    schema: 'tiny-tickets-effective-access-v1',
    schemaVersion: 1,
    contextFingerprint: 'fp-default',
    etag: 'etag-default',
    actor: { id: 'usr_demo', kind: 'user', actorless: false, tenantId: 'ten_demo', tenantSlug: 'northwind', teamIds: ['team_a', 'team_b'], memberTeamIds: ['team_a', 'team_b'], managerTeamIds: [], managedTeamIds: [], teamSubtreeIds: ['team_a', 'team_b'], activeTeamId: null, workspaceId: null, workspaceType: null, callingApp: null, onBehalfOf: null },
    context: { app: 'demo', workspaceId: null, workspaceType: null, objectType: null, objectId: null, screen: null, operation: null, activeTeamId: null, scope: {}, hasQuery: false, hasInput: false, fingerprint: 'fp-default' },
    cache: { key: 'cache-default', hit: false, epoch: 1, ttlSeconds: 60, dependencies: [], versions: {} },
    apps: { demo: app },
    routes: {},
    ...overrides,
  };
}

function makeTeamBProjection() {
  const projection = makeProjection({
    contextFingerprint: 'fp-team-b',
    etag: 'etag-team-b',
    cache: { key: 'cache-team-b', hit: false, epoch: 2, ttlSeconds: 60, dependencies: [], versions: {} },
  });
  projection.actor = { ...projection.actor, activeTeamId: 'team_b' };
  const app = projection.apps.demo;
  app.navigation = [];
  app.objects['app:demo:item'].methods.update = { ...app.objects['app:demo:item'].methods.update, allowed: false, reason: 'denied_scope_mismatch' };
  app.objects['app:demo:item'].methods.create = { ...app.objects['app:demo:item'].methods.create, allowed: false, reason: 'denied_scope_mismatch' };
  app.objects['app:demo:item'].methods.read = { ...app.objects['app:demo:item'].methods.read, allowed: true };
  app.objects['app:demo:item'].actions = app.objects['app:demo:item'].actions.map((action) => (['update', 'create'].includes(action.operation) ? { ...action, allowed: false, reason: 'denied_scope_mismatch' } : action));
  return projection;
}

let repository = null;
let stub = null;
let router = null;
let runtime = null;

function makeStub() {
  const state = { projection: makeProjection(), calls: [], accessCalls: [], rows: [
    { id: 'item_1', name: 'Alpha', state: 'open', priority: 2, secretNote: 'TOP_SECRET' },
    { id: 'item_2', name: 'Beta', state: 'closed', priority: 1, secretNote: 'HIDDEN' },
  ], forms: { demo_item: { fields: [{ name: 'name', type: 'text', required: true, label: { en: 'Name' } }, { name: 'state', type: 'select', options: ['open', 'closed'], label: { en: 'State' } }], submitLabel: { en: 'Save' } } } };
  repository = state;
  return {
    async getEffectiveAccess(context = {}) {
      state.accessCalls.push({ ...context });
      if (context.activeTeamId === 'team_b') return makeTeamBProjection();
      return state.projection;
    },
    async callAppMethod(args) {
      state.calls.push(args);
      const { httpMethod, path, params, query, body } = args;
      if (httpMethod === 'GET' && path === '/api/demo/items') {
        if (query?.search === 'boom') {
          const error = new Error('List failed');
          error.status = 500;
          throw error;
        }
        let rows = state.rows.slice();
        if (query?.state) rows = rows.filter((row) => row.state === query.state);
        if (query?.search) rows = rows.filter((row) => row.name.toLowerCase().includes(String(query.search).toLowerCase()));
        return { rows, total: rows.length, limit: 2, offset: 0, meta: { obligations: ['audit'] } };
      }
      const itemMatch = /^\/api\/demo\/items\/([^/]+)$/.exec(path);
      if (httpMethod === 'GET' && itemMatch) {
        const row = state.rows.find((entry) => entry.id === itemMatch[1]);
        if (!row) throw new Error('Record not found.');
        return { data: row, meta: { obligations: ['redact_fields', 'audit'] } };
      }
      if (httpMethod === 'POST' && path === '/api/demo/items') return { data: { id: 'item_new', ...(body || {}) } };
      if (httpMethod === 'PATCH' && itemMatch) return { data: { id: itemMatch[1], ...(body || {}) } };
      const runMatch = /^\/api\/demo\/items\/([^/]+)\/run$/.exec(path);
      if (httpMethod === 'POST' && runMatch) return { data: { ran: true, id: runMatch[1] } };
      return { data: { ok: true } };
    },
    async getForm(name) {
      return state.forms[name] || { fields: [] };
    },
  };
}

async function navigate(path) {
  window.location.hash = `#${path}`;
  await router.resolve();
  await waitFor(() => document.querySelector('[data-framework-shell]'));
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = { app: { name: 'Tiny Tickets', version: '1.0.0' }, roles: [], groups: [], workspacePlugins: { available: {}, enabled: [] } };
  clearFrameworkSlots();
  stub = makeStub();
  router = new Router();
  runtime = createFrameworkRuntime({ router, dataSource: stub });
});

afterEach(() => {
  clearFrameworkSlots();
});

test('framework runtime renders shell, app rail, object tree, breadcrumbs, navigation and generic list from projection', async () => {
  globalThis.__frameworkSlotContexts = [];
  registerFrameworkSlot('demo-widget', (context) => {
    globalThis.__frameworkSlotContexts.push(context);
    const node = document.createElement('div');
    node.setAttribute('data-demo-widget', context.slot.id);
    return node;
  });
  await runtime.bootstrap(router);
  await navigate('/demo/items');
  await waitFor(() => document.querySelector('[data-framework-table]'));
  assert.equal(repository.accessCalls.length, 1, 'boot projection is reused for the first route instead of refetching');
  const shell = document.querySelector('[data-framework-shell]');
  assert.equal(shell.getAttribute('data-framework-projection-etag'), 'etag-default');
  assert.ok(document.querySelector('[data-framework-app="demo"]'), 'app rail rendered from projection');
  assert.ok(document.querySelector('[data-framework-tree-node="app:demo:item"]'), 'object tree rendered');
  assert.ok(document.querySelector('[data-framework-nav="items"]'), 'navigation link rendered');
  assert.equal(document.querySelector('[data-framework-breadcrumb="app"]').textContent.trim(), 'Demo App');
  assert.equal(document.querySelector('[data-framework-breadcrumb="object"]').textContent.trim(), 'Item');
  assert.equal(document.querySelector('[data-framework-breadcrumb="screen"]').textContent.trim(), 'Items');
  assert.ok(document.querySelector('[data-framework-filter="state"]'), 'projected query filter rendered');
  assert.ok(document.querySelector('[data-framework-search]'), 'projected search rendered');
  assert.equal(document.querySelector('[data-framework-sort]').options.length, 2, 'projected sorts rendered');
  const headers = Array.from(document.querySelectorAll('[data-framework-table] th')).map((th) => th.textContent.trim());
  assert.ok(headers.includes('Name') && !headers.includes('Secret note'), 'list renders only projected readable columns');
  assert.equal(document.querySelectorAll('[data-framework-table] tbody tr').length, 2);
  assert.equal(document.querySelector('[data-framework-total]').getAttribute('data-total'), '2');
  assert.ok(!document.body.innerHTML.includes('TOP_SECRET'), 'redacted field values never enter list DOM');
  const slot = document.querySelector('[data-framework-slot="list_toolbar"]');
  assert.ok(slot && slot.getAttribute('data-framework-slot-mounted') === 'true', 'custom slot mounted');
  const listSlotContext = globalThis.__frameworkSlotContexts?.at(-1);
  assert.ok(listSlotContext && Object.isFrozen(listSlotContext), 'custom slot receives frozen restricted context');
  assert.equal(listSlotContext.query.defaultSort, 'name', 'custom slot receives projected query contract');
  assert.ok(listSlotContext.obligations.includes('audit'), 'custom slot receives obligations');
  assert.equal(listSlotContext.projection.schema, 'tiny-tickets-effective-access-v1');
  assert.equal('router' in listSlotContext, false, 'custom slot cannot receive router internals');
  assert.equal('store' in listSlotContext, false, 'custom slot cannot receive store internals');
});

test('framework runtime query filtering, validation errors, empty and error states use projected contracts', async () => {
  await runtime.bootstrap(router);
  await navigate('/demo/items');
  await waitFor(() => document.querySelector('[data-framework-table]'));
  const form = document.querySelector('[data-framework-query-form]');
  document.querySelector('[data-framework-filter="state"]').value = 'open';
  form.dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => document.querySelectorAll('[data-framework-table] tbody tr').length === 1 && document.querySelector('[data-framework-table] tbody tr')?.textContent.includes('Alpha'));
  const lastListCall = [...repository.calls].reverse().find((call) => call.path === '/api/demo/items');
  assert.equal(lastListCall.query.state, 'open');
  assert.equal(document.querySelectorAll('[data-framework-table] tbody tr').length, 1);
  assert.equal(document.querySelector('[data-framework-filter="state"]').value, 'open');
  // Projected limit/scope validation renders field errors and does not call the API.
  const callsBeforeInvalid = repository.calls.length;
  await navigate('/demo/items?limit=999');
  await waitFor(() => document.querySelector('[data-framework-query-errors]'));
  assert.match(document.querySelector('[data-framework-query-errors]').textContent, /limit/i);
  assert.equal(repository.calls.length, callsBeforeInvalid, 'invalid projected query is blocked before API call');
  await navigate('/demo/items?scopeType=team&scopeId=team_z');
  await waitFor(() => document.querySelector('[data-framework-query-errors]'));
  assert.match(document.querySelector('[data-framework-query-errors]').textContent, /scope/i);
  // Empty state.
  await navigate('/demo/items');
  await waitFor(() => document.querySelector('[data-framework-table]'));
  document.querySelector('[data-framework-search]').value = 'no-match';
  document.querySelector('[data-framework-query-form]').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => document.querySelector('[data-framework-list-host] [data-error-page], [data-framework-list-host] .tt-empty-state, [data-framework-list-host]') && !document.querySelector('[data-framework-table]'));
  assert.ok(document.querySelector('[data-framework-list-host]').textContent.match(/No records|No records match/i), 'empty state rendered');
  // Error state from method failure.
  document.querySelector('[data-framework-search]').value = 'boom';
  document.querySelector('[data-framework-query-form]').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => document.querySelector('[data-framework-list-host]').textContent.includes('List failed'));
  assert.ok(document.querySelector('[data-framework-list-host] .alert-danger, [data-framework-list-host] .text-danger, [data-framework-list-host]'), 'error state rendered');
});

test('framework runtime renders detail, custom slot, form, action and denied screens with projected obligations', async () => {
  globalThis.__frameworkSlotContexts = [];
  registerFrameworkSlot('demo-widget', (context) => {
    globalThis.__frameworkSlotContexts.push(context);
    const node = document.createElement('div');
    node.setAttribute('data-demo-widget', context.slot.id);
    node.textContent = `widget:${context.method?.obligations?.join(',') || ''}:${Object.isFrozen(context)}`;
    return node;
  });
  await runtime.bootstrap(router);
  await navigate('/demo/items/item_1');
  await waitFor(() => document.querySelector('[data-framework-record]'));
  assert.match(document.querySelector('[data-framework-record]').textContent, /Alpha/);
  assert.ok(!document.body.innerHTML.includes('TOP_SECRET'), 'redacted detail value masked');
  assert.ok(document.querySelector('[data-framework-obligations] [data-framework-obligation="redact_fields"]'), 'redaction obligation displayed');
  assert.ok(document.querySelector('[data-framework-edit]'), 'allowed edit action rendered');
  assert.equal(document.querySelector('[data-framework-action="delete"]'), null, 'denied action absent');
  assert.equal(document.querySelector('[data-framework-action="freeze"]'), null, 'read-only/denied action absent');
  const detailContext = globalThis.__frameworkSlotContexts.at(-1);
  assert.equal(detailContext.slot.id, 'item_widget');
  assert.ok(Object.isFrozen(detailContext) && Object.isFrozen(detailContext.method));
  assert.ok(detailContext.method.obligations.includes('redact_fields'));
  assert.ok(document.querySelector('[data-demo-widget="item_widget"]'), 'custom slot DOM mounted');

  // Create form screen (static route must win over :id dynamic detail route).
  await navigate('/demo/items/new');
  await waitFor(() => document.querySelector('[data-framework-form-host] form'));
  assert.equal(document.querySelector('[data-framework-screen]').getAttribute('data-screen-kind'), 'create');
  const nameInput = document.querySelector('[data-framework-form-host] [name="name"]');
  const stateInput = document.querySelector('[data-framework-form-host] [name="state"]');
  assert.ok(nameInput && stateInput, 'form template fields rendered by FormRenderer');
  nameInput.value = 'Gamma';
  nameInput.dispatchEvent(new window.Event('input', { bubbles: true }));
  stateInput.value = 'open';
  stateInput.dispatchEvent(new window.Event('change', { bubbles: true }));
  document.querySelector('[data-framework-form-host] form').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => document.querySelector('[data-framework-saved-record]'));
  const createCall = repository.calls.find((call) => call.httpMethod === 'POST' && call.path === '/api/demo/items');
  assert.ok(createCall && createCall.body.name === 'Gamma', 'create method called with form values');
  assert.ok(document.querySelector('[data-framework-obligations] [data-framework-obligation="require_approval"]'), 'create approval obligation visible');

  // Edit form screen fetches current record and updates through projected method path.
  await navigate('/demo/items/item_1/edit');
  await waitFor(() => document.querySelector('[data-framework-form-host] [name="name"]'));
  const editName = document.querySelector('[data-framework-form-host] [name="name"]');
  assert.equal(editName.value, 'Alpha', 'edit form prefilled from projected read method');
  editName.value = 'Alpha Updated';
  editName.dispatchEvent(new window.Event('input', { bubbles: true }));
  document.querySelector('[data-framework-form-host] form').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => document.querySelector('[data-framework-saved-record]'));
  const updateCall = repository.calls.find((call) => call.httpMethod === 'PATCH' && call.path === '/api/demo/items/item_1');
  assert.ok(updateCall && updateCall.body.name === 'Alpha Updated', 'update method called with params/body');

  // Action screen consumes projected operation/obligations and invokes generic method client.
  await navigate('/demo/items/item_1/run');
  await waitFor(() => document.querySelector('[data-framework-action-run]'));
  assert.ok(document.querySelector('[data-framework-obligation="four_eyes"]'));
  document.querySelector('[data-framework-action-run]').click();
  await waitFor(() => !document.querySelector('[data-framework-action-result]').classList.contains('d-none'));
  assert.match(document.querySelector('[data-framework-action-result]').textContent, /"ran": true/);
  const runCall = repository.calls.find((call) => call.path === '/api/demo/items/item_1/run');
  assert.ok(runCall);

  // Read-only action screen shows read-only state/reason with no active run control.
  await navigate('/demo/items/item_1/freeze');
  await waitFor(() => document.querySelector('[data-framework-denied]'));
  assert.equal(document.querySelector('[data-framework-read-only]')?.textContent, 'Read-only');
  assert.equal(document.querySelector('[data-framework-denied]').getAttribute('data-framework-reason'), 'read_only');
  assert.equal(document.querySelector('[data-framework-action-run]'), null);

  // Denied screen renders stable denial reason and no hidden nav link.
  await navigate('/demo/admin');
  await waitFor(() => document.querySelector('[data-framework-denied]'));
  assert.equal(document.querySelector('[data-framework-denied]').getAttribute('data-framework-reason'), 'denied_capability_not_granted');
  assert.equal(document.querySelector('[data-framework-nav="admin"]'), null);
});

test('framework runtime context switch updates URL and re-evaluates navigation/actions; refresh removes stale menu/actions', async () => {
  await runtime.bootstrap(router);
  await navigate('/demo/items/item_1');
  await waitFor(() => document.querySelector('[data-framework-edit]'));
  assert.ok(document.querySelector('[data-framework-nav="items"]'), 'default menu present');
  const teamSelect = document.querySelector('[data-framework-context-team]');
  assert.ok(teamSelect && teamSelect.options.length >= 3, 'team context selector rendered from projection actor teams');
  teamSelect.value = 'team_b';
  teamSelect.dispatchEvent(new window.Event('change', { bubbles: true }));
  await waitFor(() => document.querySelector('[data-framework-projection-etag="etag-team-b"]'));
  assert.ok(repository.accessCalls.some((call) => call.activeTeamId === 'team_b'), 'effective access re-evaluated with active team context');
  assert.ok(window.location.hash.includes('activeTeamId=team_b'), 'context switch reflected in URL');
  assert.equal(document.querySelector('[data-framework-edit]'), null, 'action removed when projection denies update');
  assert.equal(document.querySelector('[data-framework-nav="items"]'), null, 'menu removed when updated projection omits navigation');
  assert.equal(document.querySelector('[data-framework-shell]').getAttribute('data-framework-context').includes('team_b'), true);

  // Cache/version revalidation: changed projection on refresh removes previously allowed method/nav.
  const changed = makeProjection({
    contextFingerprint: 'fp-changed',
    etag: 'etag-changed',
    cache: { key: 'cache-changed', hit: false, epoch: 3, ttlSeconds: 60, dependencies: ['method:list'], versions: {} },
  });
  changed.apps.demo.objects['app:demo:item'].methods.list = { ...changed.apps.demo.objects['app:demo:item'].methods.list, allowed: false, reason: 'denied_policy_changed' };
  changed.apps.demo.objects['app:demo:item'].methods.read = { ...changed.apps.demo.objects['app:demo:item'].methods.read, allowed: false, reason: 'denied_policy_changed' };
  changed.apps.demo.navigation = [];
  repository.projection = changed;
  await runtime.switchContext({ activeTeamId: null });
  await waitFor(() => document.querySelector('[data-framework-projection-etag="etag-changed"]'));
  await waitFor(() => document.querySelector('[data-framework-denied]'));
  assert.equal(document.querySelector('[data-framework-denied]').getAttribute('data-framework-reason'), 'denied_policy_changed');
  assert.equal(document.querySelector('[data-framework-nav="items"]'), null, 'updated projection removes menu entry after version invalidation');
  assert.ok(repository.accessCalls.length >= 2, 'projection re-fetched rather than trusted from stale client state');
});

test('framework runtime bootstraps from a shell projection, lazily loads one app detail and reuses it across routes', async () => {
  const compact = JSON.parse(JSON.stringify(makeProjection()));
  for (const app of Object.values(compact.apps)) {
    for (const object of Object.values(app.objects || {})) {
      for (const method of Object.values(object.methods || {})) {
        if (method.fields && typeof method.fields === 'object') delete method.fields.fields;
      }
    }
  }
  const shell = {
    ...compact,
    view: 'shell',
    routes: {},
    apps: {
      demo: {
        ...compact.apps.demo,
        objects: {},
        tree: [],
        navigation: [],
      },
    },
  };
  const requests = [];
  stub.getEffectiveAccess = async (context = {}) => {
    requests.push({ ...context });
    if (context.app === 'demo') return compact;
    if (context.view === 'shell') return shell;
    return compact;
  };
  await runtime.bootstrap(router);
  assert.equal(requests.length, 1, 'boot requests only the shell projection');
  assert.equal(requests[0].view, 'shell');
  await navigate('/demo/items');
  await waitFor(() => document.querySelector('[data-framework-table]'));
  assert.equal(requests.length, 2, 'first route loads exactly one app detail');
  assert.equal(requests[1].app, 'demo');
  const headers = Array.from(document.querySelectorAll('[data-framework-table] th')).map((th) => th.textContent.trim());
  assert.ok(headers.includes('Name') && headers.includes('State'), 'compact method field contracts render columns from object fields');
  await navigate('/demo/items/item_1');
  await waitFor(() => document.querySelector('[data-framework-record]'));
  assert.equal(requests.length, 2, 'same-app navigation reuses the loaded app projection');
  await navigate('/demo/admin');
  await waitFor(() => document.querySelector('[data-framework-denied]'));
  assert.equal(requests.length, 2, 'denied routes in the same app still reuse the loaded projection');
});

test('framework runtime uses the full authenticated shell chrome, user menu, tenant switcher and link navigation without dead object-tree nodes', async () => {
  store.state.masterAdmin = true;
  store.state.platformAdmin = true;
  store.state.permissions = ['*'];
  store.state.user = { id: 'usr_admin', name: 'Ada Admin', email: 'ada@example.test', roles: ['core:master_administrator'] };
  store.state.tenant = { id: 'ten_demo', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC' };
  store.state.tenants = [
    { id: 'ten_demo', name: 'Northwind Demo' },
    { id: 'ten_other', name: 'Other Workspace' },
  ];
  store.state.meta = {
    app: { name: 'Tiny Tickets', version: '1.0.0' },
    roles: [], groups: [],
    workspacePlugins: {
      available: {
        demo: {
          id: 'demo', label: 'Demo App', brand: 'Demo App', enabled: true,
          railIcon: 'bi-box', railShortLabel: 'DA', entryRoute: '/demo/items',
          primaryAction: { id: 'new-item', label: 'New item', icon: 'bi-plus-lg', href: '/demo/items/new' },
        },
      },
      enabled: ['demo'],
    },
    platform: {
      canAccessSetup: true,
      mainApp: { current: 'demo', options: [{ id: 'demo', label: 'Demo App' }, { id: 'tiny_tickets', label: 'Tiny Tickets' }] },
      adminSections: [],
    },
  };
  await runtime.bootstrap(router);
  await navigate('/demo/items');
  await waitFor(() => document.querySelector('[data-framework-table]'));
  const shell = document.querySelector('[data-framework-shell]');
  assert.ok(shell.classList.contains('tt-framework-shell'));
  assert.ok(document.querySelector('.tt-topbar'));
  assert.ok(document.querySelector('#tt-tenant-select'), 'master tenant switcher restored');
  assert.ok(document.querySelector('.tt-notification-menu [data-notification-toggle]'), 'notification inbox restored');
  assert.ok(document.querySelector('.tt-user-menu a[href="#/account/security"]'), 'account security menu link restored');
  assert.ok(document.querySelector('.tt-user-menu a[href="#/privacy"]'), 'privacy menu link restored');
  assert.ok(document.querySelector('.tt-user-menu [data-action="logout"]'), 'logout menu item restored');
  assert.ok(document.querySelector('.tt-user-menu [data-theme-toggle]'), 'theme control restored');
  assert.ok(document.querySelector('#tt-sidebar-toggle'), 'mobile sidebar toggle restored');
  assert.ok(document.querySelector('#tt-sidebar-backdrop'), 'mobile sidebar backdrop restored');
  assert.ok(document.querySelector('.tt-sidebar-foot'), 'sidebar footer restored');
  assert.ok(document.querySelector('.tt-new-btn[data-plugin-primary-action="new-item"]'), 'primary action restored');
  assert.equal(document.querySelector('[data-framework-object-tree]'), null, 'raw object tree removed');
  assert.equal(document.querySelectorAll('span[data-framework-tree-node]').length, 0, 'no inert tree nodes remain');
  const navLink = document.querySelector('a[data-framework-nav="items"]');
  assert.ok(navLink, 'projected navigation is an anchor');
  assert.equal(navLink.getAttribute('href'), '#/demo/items');
  assert.equal(navLink.getAttribute('data-framework-tree-node'), 'app:demo:item');
});

test('Tiny Tickets framework navigation restores data management and teams links in old group order', async () => {
  store.state.permissions = ['*'];
  store.state.user = { id: 'usr_admin', name: 'Ada Admin', email: 'ada@example.test', roles: ['core:master_administrator'] };
  store.state.tenant = { id: 'ten_demo', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC' };
  store.state.meta = {
    app: { name: 'Tiny Tickets', version: '1.0.0' },
    roles: [], groups: [],
    workspacePlugins: { available: { tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: true, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' } }, enabled: ['tiny_tickets'] },
    platform: { canAccessSetup: true, adminSections: [] },
  };
  const base = makeProjection();
  const tiny = base.apps.demo;
  tiny.id = 'tiny_tickets';
  tiny.label = 'Tiny Tickets';
  tiny.brand = 'Tiny Tickets';
  tiny.icon = 'bi-ticket-perforated-fill';
  tiny.landing = { screen: 'app:demo:screen.items', route: '/dashboard' };
  for (const screen of Object.values(tiny.screens)) screen.route = screen.route.replace('/demo/items', '/dashboard');
  tiny.navigation = [
    { id: 'service_desk', label: 'Service desk', labelKey: '', icon: 'bi-ticket-perforated-fill', links: [{ screen: 'app:demo:screen.items', key: 'dashboard', route: '/dashboard', href: '#/dashboard', label: 'Dashboard', labelKey: '', icon: 'bi-grid' }] },
    { id: 'service_management', label: 'Service management', labelKey: '', icon: 'bi-diagram-3', links: [{ screen: 'app:demo:screen.items', key: 'services', route: '/services', href: '#/services', label: 'Services', labelKey: '', icon: 'bi-diagram-3' }] },
    { id: 'data', label: 'Data', labelKey: '', icon: 'bi-database', links: [
      { screen: 'app:demo:screen.items', key: 'routing_rules', route: '/data/routing', href: '#/data/routing', label: 'Routing rules', labelKey: '', icon: 'bi-signpost-split' },
      { screen: 'app:demo:screen.items', key: 'customers', route: '/customers', href: '#/customers', label: 'Customers', labelKey: '', icon: 'bi-buildings' },
    ] },
    { id: 'reports', label: 'Reports', labelKey: '', icon: 'bi-graph-up-arrow', links: [{ screen: 'app:demo:screen.items', key: 'reports', route: '/reports', href: '#/reports', label: 'Reports', labelKey: '', icon: 'bi-graph-up-arrow' }] },
  ];
  const projection = {
    ...base,
    context: { ...base.context, app: 'tiny_tickets' },
    apps: { tiny_tickets: tiny },
  };
  stub.getEffectiveAccess = async () => projection;
  await runtime.bootstrap(router);
  await navigate('/dashboard');
  await waitFor(() => document.querySelector('[data-framework-table]'));
  const links = Array.from(document.querySelectorAll('.tt-framework-sidebar a[data-framework-nav]')).map((link) => ({
    key: link.getAttribute('data-framework-nav'),
    href: link.getAttribute('href'),
    text: link.textContent.trim(),
  }));
  assert.ok(links.some((link) => link.key === 'data' && link.href === '#/data' && /Data management/.test(link.text)), 'Data management nav restored');
  assert.ok(links.some((link) => link.key === 'groups' && link.href === '#/data/groups' && /Teams & groups/.test(link.text)), 'Teams & groups nav restored');
  const groupOrder = Array.from(document.querySelectorAll('.tt-framework-sidebar [data-framework-nav-group]')).map((group) => group.getAttribute('data-framework-nav-group'));
  assert.deepEqual(groupOrder, ['service_desk', 'service_management', 'data', 'reports']);
});
