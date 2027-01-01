import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { Router } = await import('../../public/assets/js/core/router.js');
const { createFrameworkRuntime } = await import('../../public/assets/js/framework/index.js');
const { clearFrameworkSlots, hasFrameworkSlot } = await import('../../public/assets/js/framework/slots.js');
const { registerCoreSlots } = await import('../../public/assets/js/ui/core/slots.js');
const { CORE_DATA_CALLS, coreDataSource, setCoreDataContext, clearCoreDataContext } = await import('../../public/assets/js/ui/core/data.js');

const originalCallAppMethod = dataSource.callAppMethod;
const originalGetForm = dataSource.getForm;
const originalGetContext = dataSource.getContext;

function field(name, extra = {}) {
  return { name, type: 'string', source: 'stored', readable: true, writable: false, redacted: false, projected: true, deniedWrite: false, ...extra };
}
function method(operation, httpMethod, path, query = null) {
  return {
    id: operation, operation, httpMethod, path, classification: 'method', allowed: true, reason: 'allowed', query,
    fields: { fields: { id: field('id') }, readableFields: ['id'], writableFields: [], redactedFields: [], deniedWriteFields: [], projectedFields: [] },
    obligations: [], requiresApproval: false, fourEyes: false, auditRequired: false, action: null, ui: {},
  };
}
function makeProjection() {
  const objects = {};
  for (const [name, call] of Object.entries(CORE_DATA_CALLS)) {
    objects[name] = {
      id: name, label: name, fields: { id: field('id') }, access: {}, actions: [],
      methods: { [name]: method(name, call.verb, '/api' + call.path) },
    };
  }
  const screens = {
    'app:core:screen.admin_users': {
      id: 'app:core:screen.admin_users', object: 'app:core:user', kind: 'custom', title: 'Users & roles', subtitle: '', form: null, template: null,
      slots: [{ id: 'core_admin_users_page', region: 'main', component: 'core-admin-users', kind: 'custom', label: 'User administration', metadata: {} }],
      metadata: { route: '/admin/users', operation: 'browse' }, route: '/admin/users', operation: 'browse', allowed: true, reason: 'allowed', navigation: null,
    },
  };
  objects['app:core:user'] = {
    id: 'app:core:user', label: 'User', fields: { id: field('id') }, access: {}, actions: [],
    methods: { browse: method('browse', 'GET', '/api/users') },
  };
  return {
    schema: 'tiny-tickets-effective-access-v1', schemaVersion: 1, contextFingerprint: 'fp-core', etag: 'etag-core',
    actor: { id: 'usr_admin', kind: 'user', actorless: false, tenantId: 'ten_1', tenantSlug: 'northwind', teamIds: [], memberTeamIds: [], managerTeamIds: [], managedTeamIds: [], teamSubtreeIds: [], activeTeamId: null },
    context: { app: 'core', workspaceId: null, workspaceType: null, objectType: null, objectId: null, screen: null, operation: null, activeTeamId: null, scope: {}, hasQuery: false, hasInput: false, fingerprint: 'fp-core' },
    cache: { key: 'cache-core', hit: false, epoch: 1, ttlSeconds: 60, dependencies: [], versions: {} },
    apps: {
      core: {
        id: 'core', label: 'Administration', brand: 'Administration', icon: 'bi-gear-wide-connected', enabled: true, schemaVersion: 1, modelVersion: '2027.01',
        landing: { screen: 'app:core:screen.admin_users', route: '/admin/users' },
        tree: [{ id: 'app:core:user', label: 'User', icon: 'bi-people-fill', scope: 'tenant', children: [] }],
        navigation: [], objects, screens,
      },
    },
    routes: {},
  };
}

let router = null;
let runtime = null;
const calls = [];

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.authenticated = true;
  store.state.meta = {
    app: { name: 'Tiny Tickets', version: '1.13.0' },
    workspacePlugins: { available: { tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: true, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' }, core: { id: 'core', label: 'Administration', brand: 'Administration', enabled: true, railIcon: 'bi-gear-wide-connected', railShortLabel: 'AD', entryRoute: '/admin/overview' } }, enabled: ['tiny_tickets'], canManage: true },
    platform: { canAccessSetup: true, mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', options: [] }, adminSections: [] },
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], categories: [],
  };
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC' };
  store.state.user = { id: 'usr_admin', name: 'Ada Admin', email: 'ada@example.test', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
  clearFrameworkSlots();
  registerCoreSlots();
  calls.length = 0;
  dataSource.getEffectiveAccess = async () => makeProjection();
  dataSource.callAppMethod = async (args) => {
    calls.push(args);
    if (args.path === '/api/users') return { total: 0, rows: [] };
    return { data: {} };
  };
  dataSource.getForm = async (name) => ({ id: name, fields: [] });
  dataSource.getContext = async () => ({ user: store.state.user, tenant: store.state.tenant, permissions: store.state.permissions, meta: store.state.meta, csrfToken: 'csrf-test' });
  router = new Router();
  runtime = createFrameworkRuntime({ router, dataSource });
});

afterEach(() => {
  dataSource.callAppMethod = originalCallAppMethod;
  dataSource.getForm = originalGetForm;
  dataSource.getContext = originalGetContext;
  delete dataSource.getEffectiveAccess;
  delete dataSource.getContext;
  clearFrameworkSlots();
  clearCoreDataContext();
});

test('Core administration screens register framework slots and mount the users screen through the framework shell', async () => {
  for (const id of ['core-admin-overview', 'core-admin-auth', 'core-admin-apps', 'core-admin-tenants', 'core-admin-users', 'core-admin-storage', 'core-admin-integrations', 'core-admin-mail', 'core-admin-notifications', 'core-admin-notification-settings', 'core-admin-i18n', 'core-data-categories', 'core-data-groups', 'core-account-security', 'core-privacy']) {
    assert.equal(hasFrameworkSlot(id), true, `Core slot registered: ${id}`);
  }
  await runtime.bootstrap(router);
  window.location.hash = '#/admin/users';
  await router.resolve();
  await waitFor(() => document.querySelector('[data-framework-shell] [data-page-body]'));
  assert.ok(document.querySelector('[data-framework-shell]'), 'mounted inside framework-owned shell');
  assert.match(document.querySelector('[data-framework-title]').textContent, /Users & roles/);
  await waitFor(() => calls.some((call) => call.path === '/api/users'));
  assert.equal(document.querySelector('.tt-framework-shell #tt-sidebar .tt-admin-sidebar'), null, 'legacy admin sidebar is not nested inside the framework shell');
});

test('Core projected data adapter maps projected methods, direct fallback, form upload and download while legacy dataSource methods are removed', async () => {
  for (const name of ['getMfaStatus', 'beginMfa', 'confirmMfa', 'disableMfa', 'listAuthSessions', 'revokeAuthSession', 'revokeOtherAuthSessions', 'listAuthEvents', 'inviteUser', 'getPlatformOverview', 'updatePlatformAppGrants', 'createPlatformAppCredential', 'createFederationPeer', 'getI18nCatalog', 'getWebhooksOverview', 'createWebhookSubscription', 'listGroups', 'createGroup', 'listUsers', 'createUser', 'lookupContacts', 'getContact', 'listUserTokens', 'createUserToken', 'getTenantDirectory', 'getTenantAuthConfig', 'getTenantQuotas', 'getTenantStorage', 'listMailQueues', 'listMyNotifications', 'markMyNotificationRead', 'listNotifications', 'listWorkspacePlugins', 'updateWorkspacePlugin', 'listCategories', 'createCategory', 'getDataAdminCatalog', 'listDataLists', 'listDataChanges', 'approveDataChange']) {
    assert.equal(typeof dataSource[name], 'undefined', `legacy dataSource method removed: ${name}`);
  }
  assert.equal(typeof dataSource.getPublicKnowledgeFeedback, 'function', 'public knowledge feedback method remains on public dataSource');
  assert.equal(typeof dataSource.getPrivacyRequestOptions, 'function', 'public privacy trust-centre method remains on public dataSource');
  assert.equal(typeof dataSource.session, 'function', 'public session bootstrap remains on public dataSource');
  assert.equal(typeof dataSource.callAppMethod, 'function', 'generic framework method transport remains');
  for (const file of ['admin', 'categories', 'integrations', 'notification-settings', 'platform', 'privacy']) {
    assert.equal(fs.existsSync(new URL(`../../public/assets/js/modules/${file}.js`, import.meta.url)), false, `legacy frontend module removed: ${file}`);
  }

  const objects = {};
  for (const [name, call] of Object.entries(CORE_DATA_CALLS)) {
    objects[name] = { id: name, methods: { [name]: { operation: name, httpMethod: call.verb, path: '/api' + call.path, allowed: true } } };
  }
  const projected = [];
  const direct = [];
  setCoreDataContext({
    methodClient: {
      projection: { apps: { core: { objects } } },
      invoke: async (appId, objectId, operation, options = {}) => { projected.push({ appId, objectId, operation, options }); return { data: { ok: true } }; },
    },
  });
  dataSource.callAppMethod = async (args) => { direct.push(args); return { data: { path: args.path } }; };
  const file = new File(['a,b'], 'mail-accounts.csv', { type: 'text/csv' });
  await coreDataSource.listUsers();
  await coreDataSource.importMailAccounts(file);
  await coreDataSource.exportMailAccounts('json');
  await coreDataSource.saveTenantDirectoryRoleMappings('ten_1', [{ group: 'Admins', role: 'core:tenant_administrator' }]);
  await coreDataSource.updateWorkspacePlugin('tiny_tickets', false);
  await coreDataSource.listCategories('incident');
  await coreDataSource.listAuthEvents({ limit: 50 });
  assert.equal(projected[0].operation, 'listUsers');
  assert.equal(projected[1].options.body instanceof FormData, true);
  assert.equal(projected[1].options.body.get('file').name, 'mail-accounts.csv');
  assert.equal(projected[2].options.download, true);
  assert.deepEqual(projected[2].options.query, { format: 'json' });
  assert.deepEqual(projected[3].options.body, { roleMappings: [{ group: 'Admins', role: 'core:tenant_administrator' }] });
  assert.deepEqual(projected[4].options.body, { enabled: false });
  assert.deepEqual(projected[5].options.query, { objectType: 'incident' });
  assert.deepEqual(projected[6].options.query, { limit: 50 });

  clearCoreDataContext();
  const fallback = await coreDataSource.listUsers();
  assert.equal(fallback.path, '/api/users');
  assert.equal(direct[0].httpMethod, 'GET');
  await coreDataSource.exportMailAccounts('csv');
  assert.equal(direct[1].responseType, 'download');
});
