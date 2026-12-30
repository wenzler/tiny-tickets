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
const { registerDrawerSlots } = await import('../../public/assets/js/ui/drawer/slots.js');
const { DRAWER_DATA_CALLS, drawerDataSource, setDrawerDataContext, clearDrawerDataContext } = await import('../../public/assets/js/ui/drawer/data.js');

function field(name, extra = {}) {
  return { name, type: 'string', source: 'stored', readable: true, writable: false, redacted: false, projected: true, deniedWrite: false, ...extra };
}
function queryContract(filters = {}, search = [], sorts = ['updatedAt'], scopeKinds = ['tenant']) {
  return { filters: Object.fromEntries(Object.entries(filters).map(([name, fieldName]) => [name, { field: fieldName, operators: ['eq', 'in'] }])), search, sorts, defaultSort: sorts[0] || null, defaultOrder: 'desc', defaultLimit: 50, maxLimit: 100, scopeKinds, scopeValues: {}, expands: [] };
}
function method(operation, httpMethod, path, query = null) {
  return { id: operation, operation, httpMethod, path, classification: 'method', allowed: true, reason: 'allowed', query, fields: { fields: { id: field('id'), name: field('name'), title: field('title'), downloadable: field('download', { type: 'boolean' }) }, readableFields: ['id', 'name', 'title'], writableFields: [], redactedFields: [], deniedWriteFields: [], projectedFields: [] }, obligations: [], requiresApproval: false, fourEyes: false, auditRequired: false, action: null, ui: {} };
}

function makeProjection() {
  const drawerQuery = queryContract({}, [], []);
  const screens = {
    'app:doc_drawer:screen.library': {
      id: 'app:doc_drawer:screen.library', object: 'app:doc_drawer:drawer', kind: 'custom', title: 'Drawer library', subtitle: '', form: null, template: null,
      slots: [{ id: 'drawer_library_page', region: 'main', component: 'drawer-home', kind: 'custom', label: 'Drawer library', metadata: {} }],
      metadata: { route: '/drawer', operation: 'list' }, route: '/drawer', operation: 'list', allowed: true, reason: 'allowed',
      navigation: { group: 'workspace', key: 'drawers', label: 'Library', icon: 'bi-journals', order: 10 },
    },
    'app:doc_drawer:screen.space': {
      id: 'app:doc_drawer:screen.space', object: 'app:doc_drawer:drawer', kind: 'custom', title: 'Drawer space', subtitle: '', form: null, template: null,
      slots: [{ id: 'drawer_space_page', region: 'main', component: 'drawer-space', kind: 'custom', label: 'Drawer space', metadata: {} }],
      metadata: { route: '/drawer/drawers/:id', operation: 'read' }, route: '/drawer/drawers/:id', operation: 'read', allowed: true, reason: 'allowed', navigation: null,
    },
    'app:doc_drawer:screen.page': {
      id: 'app:doc_drawer:screen.page', object: 'app:doc_drawer:node', kind: 'custom', title: 'Document', subtitle: '', form: null, template: null,
      slots: [{ id: 'drawer_page_page', region: 'main', component: 'drawer-page', kind: 'custom', label: 'Document page', metadata: {} }],
      metadata: { route: '/drawer/pages/:id', operation: 'read' }, route: '/drawer/pages/:id', operation: 'read', allowed: true, reason: 'allowed', navigation: null,
    },
    'app:doc_drawer:screen.editor': {
      id: 'app:doc_drawer:screen.editor', object: 'app:doc_drawer:node', kind: 'custom', title: 'Edit document', subtitle: '', form: null, template: null,
      slots: [{ id: 'drawer_editor_page', region: 'main', component: 'drawer-editor', kind: 'custom', label: 'Document editor', metadata: {} }],
      metadata: { route: '/drawer/pages/:id/edit', operation: 'read' }, route: '/drawer/pages/:id/edit', operation: 'read', allowed: true, reason: 'allowed', navigation: null,
    },
    'app:doc_drawer:screen.history': {
      id: 'app:doc_drawer:screen.history', object: 'app:doc_drawer:node', kind: 'custom', title: 'Revision history', subtitle: '', form: null, template: null,
      slots: [{ id: 'drawer_history_page', region: 'main', component: 'drawer-history', kind: 'custom', label: 'Revision history', metadata: {} }],
      metadata: { route: '/drawer/pages/:id/history', operation: 'list' }, route: '/drawer/pages/:id/history', operation: 'list', allowed: true, reason: 'allowed', navigation: null,
    },
    'app:doc_drawer:screen.file': {
      id: 'app:doc_drawer:screen.file', object: 'app:doc_drawer:node', kind: 'custom', title: 'File', subtitle: '', form: null, template: null,
      slots: [{ id: 'drawer_file_page', region: 'main', component: 'drawer-file', kind: 'custom', label: 'Drawer file', metadata: {} }],
      metadata: { route: '/drawer/files/:id', operation: 'read' }, route: '/drawer/files/:id', operation: 'read', allowed: true, reason: 'allowed', navigation: null,
    },
  };
  const drawerMethods = {
    list: method('list', 'GET', '/api/drawer/drawers', drawerQuery),
    read: method('read', 'GET', '/api/drawer/drawers/{id}'),
    create_node: method('create_node', 'POST', '/api/drawer/drawers/{id}/nodes'),
  };
  const nodeMethods = {
    read: method('read', 'GET', '/api/drawer/nodes/{id}'),
  };
  const commentMethods = { list: method('list', 'GET', '/api/drawer/nodes/{id}/comments', queryContract({}, [], [])) };
  const manifestMethods = { list: method('list', 'GET', '/api/drawer/nodes/{id}/manifests', queryContract({}, [], [])) };
  const fileMethods = {
    content: method('content', 'GET', '/api/drawer/files/{id}/content', queryContract({ download: 'download' }, [], [])),
    diagram: method('diagram', 'GET', '/api/drawer/files/{id}/diagram'),
  };
  const connectorMethods = { options: method('options', 'GET', '/api/drawer/connectors/options') };
  return {
    schema: 'tiny-tickets-effective-access-v1', schemaVersion: 1, contextFingerprint: 'fp-drawer', etag: 'etag-drawer',
    actor: { id: 'usr_demo', kind: 'user', actorless: false, tenantId: 'ten_1', tenantSlug: 'northwind', teamIds: [], memberTeamIds: [], managerTeamIds: [], managedTeamIds: [], teamSubtreeIds: [], activeTeamId: null },
    context: { app: 'doc_drawer', workspaceId: null, workspaceType: null, objectType: null, objectId: null, screen: null, operation: null, activeTeamId: null, scope: {}, hasQuery: false, hasInput: false, fingerprint: 'fp-drawer' },
    cache: { key: 'cache-drawer', hit: false, epoch: 1, ttlSeconds: 60, dependencies: [], versions: {} },
    apps: {
      doc_drawer: {
        id: 'doc_drawer', label: 'Doc Drawer', brand: 'Doc Drawer', icon: 'bi-journal-richtext', enabled: true, schemaVersion: 1, modelVersion: '2026.12',
        landing: { screen: 'app:doc_drawer:screen.library', route: '/drawer' },
        tree: [
          { id: 'app:doc_drawer:drawer', label: 'Drawer', icon: 'bi-journals', scope: 'tenant', children: [{ id: 'app:doc_drawer:node', label: 'Document node', icon: 'bi-file-earmark-richtext', scope: 'tenant', children: [] }] },
          { id: 'app:doc_drawer:connector', label: 'Drawer connector', icon: 'bi-plug', scope: 'tenant', children: [] },
        ],
        navigation: [{ id: 'workspace', label: 'Documentation', labelKey: '', icon: 'bi-journals', links: [{ screen: 'app:doc_drawer:screen.library', key: 'drawers', route: '/drawer', href: '#/drawer', label: 'Library', labelKey: '', icon: 'bi-journals' }] }],
        objects: {
          'app:doc_drawer:drawer': { id: 'app:doc_drawer:drawer', label: 'Drawer', fields: { id: field('id'), name: field('name'), key: field('key'), visibility: field('visibility'), archived: field('archived') }, access: { list: true, read: true }, methods: drawerMethods, actions: [] },
          'app:doc_drawer:node': { id: 'app:doc_drawer:node', label: 'Document node', fields: { id: field('id'), title: field('title'), type: field('type') }, access: { read: true }, methods: nodeMethods, actions: [] },
          'app:doc_drawer:revision': { id: 'app:doc_drawer:revision', label: 'Page revision', fields: { id: field('id'), title: field('title') }, access: {}, methods: {}, actions: [] },
          'app:doc_drawer:comment': { id: 'app:doc_drawer:comment', label: 'Page comment', fields: { id: field('id') }, access: {}, methods: commentMethods, actions: [] },
          'app:doc_drawer:manifest': { id: 'app:doc_drawer:manifest', label: 'Snapshot manifest', fields: { id: field('id') }, access: {}, methods: manifestMethods, actions: [] },
          'app:doc_drawer:file': { id: 'app:doc_drawer:file', label: 'Drawer file', fields: { id: field('id'), filename: field('filename') }, access: {}, methods: fileMethods, actions: [] },
          'app:doc_drawer:connector': { id: 'app:doc_drawer:connector', label: 'Drawer connector', fields: { id: field('id'), name: field('name') }, access: {}, methods: connectorMethods, actions: [] },
        },
        screens,
      },
    },
    routes: {},
  };
}

const callRecords = [];
const originalCallAppMethod = dataSource.callAppMethod;

const drawerSummary = {
  id: 'drw_1', key: 'OPS', name: 'Service Docs', description: 'Operational documentation.', visibility: 'restricted', archived: false, isOwner: true, isMember: true,
  counts: { pages: 1, folders: 0, files: 0 }, permissions: { canEdit: true, canManage: true, canReview: true, canPublish: true, canViewRestricted: true },
  accessMap: { view: true, edit: true, review: true, publish: true, manage: true, restore: true, comment: true },
  access: [{ principalType: 'user', principalId: 'usr_demo', role: 'app:doc_drawer:drawer_admin' }], accessEvents: [], warnings: [], adminCoverage: { activeDrawerAdmins: 1, tenantAdminBreakGlass: true },
  effectiveAccess: [], tree: [{ id: 'drn_page', drawerId: 'drw_1', parentId: null, type: 'page', title: 'VPN runbook', position: 1, restricted: false, updatedAt: '2026-02-10T10:00:00Z', currentRevisionId: 'drev_1', publishedRevisionId: 'drev_1', children: [] }],
  nodes: [{ id: 'drn_page', drawerId: 'drw_1', parentId: null, type: 'page', title: 'VPN runbook', position: 1, restricted: false, updatedAt: '2026-02-10T10:00:00Z', inheritAccess: true, accessMap: { view: true, edit: true } }],
  recentPages: [{ id: 'drn_page', type: 'page', title: 'VPN runbook', updatedAt: '2026-02-10T10:00:00Z' }],
};
const drawerDetail = { ...drawerSummary, tree: drawerSummary.tree, nodes: drawerSummary.nodes };
const pageDetail = {
  node: { id: 'drn_page', drawerId: 'drw_1', parentId: null, type: 'page', title: 'VPN runbook', position: 1, restricted: false, currentRevisionId: 'drev_1', publishedRevisionId: 'drev_1', breadcrumbs: [], children: [], updatedAt: '2026-02-10T10:00:00Z' },
  drawer: { id: 'drw_1', key: 'OPS', name: 'Service Docs', visibility: 'restricted', archived: false },
  permissions: { canEdit: true, canManage: true, canReview: true, canPublish: true, canSubmit: false, canWithdraw: false, canApprove: false, canReject: false },
  canSave: true, workflow: { status: 'published', canSubmit: false, canWithdraw: false, canApprove: false, canReject: false, canPublish: false },
  publishedRevision: { id: 'drev_1', revisionNumber: 1, title: 'VPN runbook' },
  limits: { effectiveMaxBytes: 1048576 },
  revision: { id: 'drev_1', nodeId: 'drn_page', revisionNumber: 1, hash: 'abcdef1234567890', title: 'VPN runbook', message: 'Published', markdown: '# VPN runbook\n\n## Restore steps\n\nRestart the tunnel.', authorName: 'Dana Demo', createdAt: '2026-02-10T10:00:00Z', status: 'published', attachments: [], workflow: [], connectorSnapshots: [] },
  revisions: [{ id: 'drev_1', revisionNumber: 1, title: 'VPN runbook', message: 'Published', authorName: 'Dana Demo', createdAt: '2026-02-10T10:00:00Z', status: 'published', isCurrent: true }],
  accessMap: { view: true, edit: true, manage: true, review: true, publish: true, comment: true, resolve: true, manifest_create: true, manifest_sign: true, manifest_revoke: true, manifest_verify: true, download: true },
};

async function dispatchDrawerCall(args = {}) {
  callRecords.push(args);
  const verb = String(args.httpMethod || 'GET').toUpperCase();
  const path = args.path || '';
  if (verb === 'GET' && path === '/api/drawer/drawers') return { data: { drawers: [drawerSummary], total: 1, permissions: { canManage: true, canEditAny: true }, accessMap: { manage_drawers: true, edit_any: true }, limits: { effectiveMaxBytes: 1048576 } } };
  if (verb === 'GET' && path === '/api/drawer/drawers/drw_1') return { data: drawerDetail };
  if (verb === 'GET' && path === '/api/drawer/nodes/drn_page') return { data: pageDetail };
  if (verb === 'GET' && path === '/api/drawer/nodes/drn_page/comments') return { data: { nodeId: 'drn_page', drawerId: 'drw_1', revisionId: 'drev_1', comments: [{ id: 'dcm_1', body: 'Looks good', authorName: 'Dana Demo', createdAt: '2026-02-10T10:00:00Z', events: [] }], total: 1, permissions: { canComment: true, canResolve: true, canSeeDrafts: true }, accessMap: { view: true, comment: true, resolve: true } } };
  if (verb === 'GET' && path === '/api/drawer/nodes/drn_page/manifests') return { data: { nodeId: 'drn_page', drawerId: 'drw_1', revisionId: 'drev_1', manifests: [], total: 0, permissions: { canCreate: true, canSign: true, canManage: true, canSeeDrafts: true } } };
  if (verb === 'GET' && path === '/api/drawer/connectors/options') return { data: { connectors: [] } };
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
    workspacePlugins: { available: { doc_drawer: { id: 'doc_drawer', label: 'Doc Drawer', brand: 'Doc Drawer', enabled: true, railIcon: 'bi-journal-richtext', railShortLabel: 'DD', entryRoute: '/drawer' } }, enabled: ['doc_drawer'], canManage: true },
    platform: { canAccessSetup: true },
    drawerPermissions: { canManage: true, canEditAnyDrawer: true, canEdit: true, accessMap: { manage_drawers: true, edit_any: true } },
    drawerTemplates: [{ id: 'builtin_runbook', label: 'Runbook', titlePrefix: 'Runbook', active: true, builtIn: true }],
    drawerLimits: { maxBytes: 10485760, effectiveMaxBytes: 2097152, allowed: [{ id: 'txt', label: 'Text', extensions: ['txt'] }] },
    drawerVisibilities: [], drawerRoles: [], drawerUsers: [], drawerGroups: [], drawers: [drawerSummary],
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
  };
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC', brandColor: '#4f8cff' };
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
  clearFrameworkSlots();
  registerDrawerSlots();
  callRecords.length = 0;
  dataSource.getEffectiveAccess = async () => makeProjection();
  dataSource.callAppMethod = async (args) => dispatchDrawerCall(args);
  router = new Router();
  runtime = createFrameworkRuntime({ router, dataSource });
});

afterEach(() => {
  dataSource.callAppMethod = originalCallAppMethod;
  delete dataSource.getEffectiveAccess;
  clearFrameworkSlots();
  clearDrawerDataContext();
});

test('Doc Drawer framework slots mount library, drawer space and page screens through projected methods', async () => {
  for (const id of ['drawer-home', 'drawer-space', 'drawer-page', 'drawer-editor', 'drawer-history', 'drawer-file']) {
    assert.equal(hasFrameworkSlot(id), true, `Doc Drawer slot registered: ${id}`);
  }
  await runtime.bootstrap(router);
  await navigate('/drawer');
  assert.ok(document.querySelector('[data-framework-shell][data-framework-app="doc_drawer"]'));
  assert.ok(document.querySelector('[data-framework-nav="drawers"]'));
  assert.ok(document.querySelector('[data-framework-tree-node="app:doc_drawer:drawer"]'));
  const card = await waitFor(() => document.querySelector('[data-drawer-id="drw_1"]'));
  assert.match(card.textContent, /Service Docs/);
  assert.ok(document.querySelector('#tt-sidebar .tt-drawer-tree a[href="#/drawer/drawers/drw_1"]'), 'drawer root tree renders in framework sidebar');
  assert.ok(callRecords.some((call) => call.path === '/api/drawer/drawers' && call.httpMethod === 'GET'));

  callRecords.length = 0;
  await navigate('/drawer/drawers/drw_1');
  const tree = await waitFor(() => document.querySelector('[data-page-body] .tt-drawer-tree'));
  assert.match(tree.textContent, /VPN runbook/);
  assert.ok(callRecords.some((call) => call.path === '/api/drawer/drawers/drw_1' && call.httpMethod === 'GET'));

  callRecords.length = 0;
  await navigate('/drawer/pages/drn_page');
  const article = await waitFor(() => document.querySelector('[data-drawer-page="drn_page"]'));
  assert.match(article.textContent, /Restore steps/);
  const comment = await waitFor(() => document.querySelector('[data-drawer-comment="dcm_1"]'));
  assert.match(comment.textContent, /Looks good/);
  assert.ok(callRecords.some((call) => call.path === '/api/drawer/nodes/drn_page' && call.httpMethod === 'GET'));
  assert.ok(callRecords.some((call) => call.path === '/api/drawer/nodes/drn_page/comments' && call.httpMethod === 'GET'));
  assert.ok(callRecords.some((call) => call.path === '/api/drawer/nodes/drn_page/manifests' && call.httpMethod === 'GET'));
});

test('Doc Drawer projected data adapter maps upload FormData, download flags and legacy dataSource methods are removed', async () => {
  assert.equal(typeof dataSource.listDrawers, 'undefined');
  assert.equal(typeof dataSource.uploadDrawerFile, 'undefined');
  assert.equal(typeof dataSource.downloadDrawerFile, 'undefined');
  const objects = {};
  for (const [name, call] of Object.entries(DRAWER_DATA_CALLS)) {
    objects[name] = { id: name, methods: { [name]: { operation: name, httpMethod: call.verb, path: '/api' + call.path } } };
  }
  const calls = [];
  setDrawerDataContext({
    methodClient: {
      projection: { apps: { doc_drawer: { objects } } },
      invoke: async (appId, objectId, operation, options = {}) => { calls.push({ appId, objectId, operation, options }); return { data: { ok: true } }; },
    },
  });
  const file = new File(['hello'], 'note.txt', { type: 'text/plain' });
  await drawerDataSource.uploadDrawerFile('drw_1', file, { parentId: 'drn_parent', title: 'Note', restricted: true });
  await drawerDataSource.downloadDrawerFile('drf_1');
  await drawerDataSource.downloadDrawerManifestPdf('dman_1');
  assert.equal(calls[0].operation, 'uploadDrawerFile');
  assert.equal(calls[0].options.body instanceof FormData, true);
  assert.equal(calls[0].options.body.get('parentId'), 'drn_parent');
  assert.equal(calls[0].options.body.get('title'), 'Note');
  assert.equal(calls[0].options.body.get('restricted'), '1');
  assert.equal(calls[0].options.body.get('file').name, 'note.txt');
  assert.equal(calls[1].operation, 'downloadDrawerFile');
  assert.equal(calls[1].options.download, true);
  assert.deepEqual(calls[1].options.params, { id: 'drf_1' });
  assert.deepEqual(calls[1].options.query, { download: '1' });
  assert.equal(calls[2].operation, 'downloadDrawerManifestPdf');
  assert.equal(calls[2].options.download, true);
});
