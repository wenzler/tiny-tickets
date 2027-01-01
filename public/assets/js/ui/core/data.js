/**
 * Projected data adapter for core identity/admin/platform/integration screens
 * and shared widgets. Calls resolve through the framework method client when a
 * projection is available, otherwise directly through the AppModel route
 * boundary. Legacy convenience methods are removed from HttpDataSource;
 * public/auth/setup boot flows remain on the plain data boundary.
 */
import { dataSource } from '../../data/index.js';

export const CORE_DATA_CALLS = {
  // Personal account security and authentication events.
  getMfaStatus: { verb: 'GET', path: '/auth/mfa/status', args: [] },
  beginMfa: { verb: 'POST', path: '/auth/mfa/begin', args: [] },
  confirmMfa: { verb: 'POST', path: '/auth/mfa/confirm', args: ['code'], body: { code: 'code' } },
  disableMfa: { verb: 'POST', path: '/auth/mfa/disable', args: ['payload'], bodyArg: 'payload' },
  listAuthSessions: { verb: 'GET', path: '/auth/sessions', args: [] },
  revokeAuthSession: { verb: 'DELETE', path: '/auth/sessions/{id}', args: ['id'] },
  revokeOtherAuthSessions: { verb: 'POST', path: '/auth/sessions/revoke-others', args: [] },
  listAuthEvents: { verb: 'GET', path: '/auth/events', args: ['params'], query: ['params'] },
  inviteUser: { verb: 'POST', path: '/users/{id}/invite', args: ['id'] },

  // Platform overview, apps, credentials, endpoints, federation and i18n.
  getPlatformOverview: { verb: 'GET', path: '/platform/overview', args: [] },
  updatePlatformAppGrants: { verb: 'PATCH', path: '/platform/apps/{id}/grants', args: ['id', 'payload'], bodyArg: 'payload' },
  createPlatformAppCredential: { verb: 'POST', path: '/platform/apps/{id}/credentials', args: ['id', 'payload'], bodyArg: 'payload' },
  rotatePlatformAppCredential: { verb: 'POST', path: '/platform/apps/{id}/credentials/{credentialId}/rotate', args: ['id', 'credentialId'] },
  revokePlatformAppCredential: { verb: 'POST', path: '/platform/apps/{id}/credentials/{credentialId}/revoke', args: ['id', 'credentialId'] },
  createPlatformProviderEndpoint: { verb: 'POST', path: '/platform/apps/{id}/provider-endpoints', args: ['id', 'payload'], bodyArg: 'payload' },
  updatePlatformProviderEndpoint: { verb: 'PATCH', path: '/platform/apps/{id}/provider-endpoints/{endpointId}', args: ['id', 'endpointId', 'payload'], bodyArg: 'payload' },
  deletePlatformProviderEndpoint: { verb: 'DELETE', path: '/platform/apps/{id}/provider-endpoints/{endpointId}', args: ['id', 'endpointId'] },
  createFederationPeer: { verb: 'POST', path: '/federation/peers', args: ['payload'], bodyArg: 'payload' },
  updateFederationPeer: { verb: 'PATCH', path: '/federation/peers/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  deleteFederationPeer: { verb: 'DELETE', path: '/federation/peers/{id}', args: ['id'] },
  handshakeFederationPeer: { verb: 'POST', path: '/federation/peers/{id}/handshake', args: ['id'] },
  rotateFederationPeerCredential: { verb: 'POST', path: '/federation/peers/{id}/rotate-credential', args: ['id', 'payload'], bodyArg: 'payload' },
  revokeFederationPeerCredential: { verb: 'POST', path: '/federation/peers/{id}/revoke-credential', args: ['id'] },
  callFederationPeer: { verb: 'POST', path: '/federation/peers/{id}/call', args: ['id', 'payload'], bodyArg: 'payload' },
  setPlatformMainApp: { verb: 'PATCH', path: '/platform/main-app', args: ['appId'], body: { appId: 'appId' } },
  getI18nCatalog: { verb: 'GET', path: '/admin/i18n', args: [] },
  updateI18nLocale: { verb: 'PATCH', path: '/admin/i18n/{locale}', args: ['locale', 'translations'], body: { translations: 'translations' } },

  // Integrations and outbound webhooks.
  getWebhooksOverview: { verb: 'GET', path: '/webhooks', args: [] },
  listWebhookSubscriptions: { verb: 'GET', path: '/webhooks/subscriptions', args: [] },
  createWebhookSubscription: { verb: 'POST', path: '/webhooks/subscriptions', args: ['payload'], bodyArg: 'payload' },
  updateWebhookSubscription: { verb: 'PATCH', path: '/webhooks/subscriptions/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  deleteWebhookSubscription: { verb: 'DELETE', path: '/webhooks/subscriptions/{id}', args: ['id'] },
  testWebhookSubscription: { verb: 'POST', path: '/webhooks/subscriptions/{id}/test', args: ['id'] },
  listWebhookDeliveries: { verb: 'GET', path: '/webhooks/deliveries', args: ['params'], query: ['params'] },
  retryWebhookDelivery: { verb: 'POST', path: '/webhooks/deliveries/{id}/retry', args: ['id'] },
  listWebhookEvents: { verb: 'GET', path: '/webhooks/events', args: ['params'], query: ['params'] },
  replayWebhookEvent: { verb: 'POST', path: '/webhooks/events/{eventId}/replay', args: ['eventId', 'payload'], bodyArg: 'payload' },

  // Teams/groups.
  listGroups: { verb: 'GET', path: '/groups', args: [] },
  createGroup: { verb: 'POST', path: '/groups', args: ['payload'], bodyArg: 'payload' },
  updateGroup: { verb: 'PATCH', path: '/groups/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  deactivateGroup: { verb: 'DELETE', path: '/groups/{id}', args: ['id'] },

  // Users, contacts and API tokens.
  lookupContacts: { verb: 'GET', path: '/users/lookup', args: ['query'], query: { search: 'query' } },
  getContact: { verb: 'GET', path: '/users/{id}/contact', args: ['id'] },
  listUsers: { verb: 'GET', path: '/users', args: [] },
  createUser: { verb: 'POST', path: '/users', args: ['payload'], bodyArg: 'payload' },
  updateUser: { verb: 'PATCH', path: '/users/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  deactivateUser: { verb: 'DELETE', path: '/users/{id}', args: ['id'] },
  listUserTokens: { verb: 'GET', path: '/users/{id}/tokens', args: ['id'] },
  createUserToken: { verb: 'POST', path: '/users/{id}/tokens', args: ['id', 'payload'], bodyArg: 'payload' },
  revokeUserToken: { verb: 'DELETE', path: '/users/{id}/tokens/{tokenId}', args: ['id', 'tokenId'] },

  // Tenant directory, auth config, quotas and storage.
  getTenantAuthConfig: { verb: 'GET', path: '/tenants/{id}/auth-config', args: ['id'] },
  saveTenantAuthConfig: { verb: 'PUT', path: '/tenants/{id}/auth-config', args: ['id', 'payload'], bodyArg: 'payload' },
  getTenantQuotas: { verb: 'GET', path: '/tenants/{id}/quotas', args: ['id'] },
  saveTenantQuotas: { verb: 'PUT', path: '/tenants/{id}/quotas', args: ['id', 'payload'], bodyArg: 'payload' },
  getTenantDirectory: { verb: 'GET', path: '/tenants/{id}/directory', args: ['id'] },
  saveTenantDirectory: { verb: 'PUT', path: '/tenants/{id}/directory', args: ['id', 'payload'], bodyArg: 'payload' },
  testTenantDirectory: { verb: 'POST', path: '/tenants/{id}/directory/test', args: ['id', 'payload'], bodyArg: 'payload', defaultBody: {} },
  syncTenantDirectoryGroups: { verb: 'POST', path: '/tenants/{id}/directory/sync-groups', args: ['id'] },
  switchTenantAuthBackend: { verb: 'POST', path: '/tenants/{id}/directory/backend', args: ['id', 'payload'], bodyArg: 'payload' },
  saveTenantDirectoryRoleMappings: { verb: 'PUT', path: '/tenants/{id}/directory/role-mappings', args: ['id', 'roleMappings'], body: { roleMappings: 'roleMappings' } },
  searchDirectoryUsers: { verb: 'GET', path: '/directory/users', args: ['query'], query: { search: 'query' } },
  getTenantStorage: { verb: 'GET', path: '/tenants/{id}/storage', args: ['id'] },
  saveTenantStorage: { verb: 'PUT', path: '/tenants/{id}/storage', args: ['id', 'payload'], bodyArg: 'payload' },
  testTenantStorage: { verb: 'POST', path: '/tenants/{id}/storage/test', args: ['id', 'payload'], bodyArg: 'payload' },

  // Mail accounts, agents, notification settings and outbox.
  listMailQueues: { verb: 'GET', path: '/mail-queues', args: [] },
  createMailQueue: { verb: 'POST', path: '/mail-queues', args: ['payload'], bodyArg: 'payload' },
  updateMailQueue: { verb: 'PATCH', path: '/mail-queues/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  exportMailAccounts: { verb: 'GET', path: '/mail-accounts/export', args: ['format'], query: { format: 'format' }, download: true },
  importMailAccounts: { verb: 'POST', path: '/mail-accounts/import', args: ['file'], special: 'mailImport' },
  listMailAgents: { verb: 'GET', path: '/mail-agents', args: [] },
  getMailAgentSetup: { verb: 'GET', path: '/mail-agent/setup', args: ['profile'], query: { profile: 'profile' } },
  getNotificationSettings: { verb: 'GET', path: '/notifications/settings', args: [] },
  updateNotificationSettings: { verb: 'PATCH', path: '/notifications/settings', args: ['payload'], bodyArg: 'payload' },

  // Tenant lifecycle.
  listTenants: { verb: 'GET', path: '/tenants', args: [] },
  createTenant: { verb: 'POST', path: '/tenants', args: ['payload'], bodyArg: 'payload' },
  updateTenant: { verb: 'PATCH', path: '/tenants/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  createDemoTenant: { verb: 'POST', path: '/tenants/demo', args: [] },
  deleteTenant: { verb: 'POST', path: '/tenants/{id}/delete', args: ['id', 'payload'], bodyArg: 'payload' },
  exportTenant: { verb: 'GET', path: '/tenants/{id}/export', args: ['id', 'params'], query: ['params'] },
  importTenant: { verb: 'POST', path: '/tenants/{id}/import', args: ['id', 'payload'], bodyArg: 'payload' },
  cloneTenant: { verb: 'POST', path: '/tenants/clone', args: ['payload'], bodyArg: 'payload' },
  backupTenant: { verb: 'POST', path: '/tenants/{id}/backup', args: ['id'] },
  restoreTenant: { verb: 'POST', path: '/control/tenants/restore', args: ['packageData', 'options'], special: 'restoreTenant' },

  // Personal notification inbox.
  listMyNotifications: { verb: 'GET', path: '/me/notifications', args: ['params'], query: ['params'] },
  markMyNotificationRead: { verb: 'POST', path: '/me/notifications/{id}/read', args: ['id'] },
  markAllMyNotificationsRead: { verb: 'POST', path: '/me/notifications/read-all', args: [] },

  // Email outbox.
  listNotifications: { verb: 'GET', path: '/notifications', args: ['params'], query: ['params'] },
  retryNotification: { verb: 'POST', path: '/notifications/{id}/retry', args: ['id'] },

  // Workspace plugins.
  listWorkspacePlugins: { verb: 'GET', path: '/workspace/plugins', args: [] },
  updateWorkspacePlugin: { verb: 'PATCH', path: '/workspace/plugins/{id}', args: ['id', 'enabled'], body: { enabled: 'enabled' } },

  // Categories.
  listCategories: { verb: 'GET', path: '/categories', args: ['objectType'], query: { objectType: 'objectType' } },
  createCategory: { verb: 'POST', path: '/categories', args: ['payload'], bodyArg: 'payload' },
  updateCategory: { verb: 'PATCH', path: '/categories/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  deactivateCategory: { verb: 'DELETE', path: '/categories/{id}', args: ['id'] },

  // Data administration catalog, option lists and maker-checker changes.
  getDataAdminCatalog: { verb: 'GET', path: '/data-admin/catalog', args: ['params'], query: ['params'] },
  listDataLists: { verb: 'GET', path: '/lists', args: ['listKey'], query: { listKey: 'listKey' } },
  createDataListEntry: { verb: 'POST', path: '/lists', args: ['payload'], bodyArg: 'payload' },
  updateDataListEntry: { verb: 'PATCH', path: '/lists/{listKey}/{id}', args: ['listKey', 'id', 'payload'], bodyArg: 'payload' },
  deactivateDataListEntry: { verb: 'DELETE', path: '/lists/{listKey}/{id}', args: ['listKey', 'id'] },
  listDataChanges: { verb: 'GET', path: '/data-changes', args: [] },
  getDataManagementLog: { verb: 'GET', path: '/data-management-log', args: [] },
  approveDataChange: { verb: 'POST', path: '/data-changes/{id}/approve', args: ['id', 'payload'], bodyArg: 'payload' },
  rejectDataChange: { verb: 'POST', path: '/data-changes/{id}/reject', args: ['id', 'payload'], bodyArg: 'payload' },
};

let activeApi = null;
export function setCoreDataContext(api) { activeApi = api || null; }
export function clearCoreDataContext() { activeApi = null; }

const TABLE_TRANSPORT_KEYS = new Set(['searchable', 'sortName', 'sortOrder', 'pageNumber', 'pageSize', 'total', 'visible', 'init']);
function escapeRegExp(value) { return String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }
function methodRegex(path) {
  const names = [];
  const source = String(path || '').split('/').map((part) => {
    const match = /^\{([A-Za-z0-9_]+)\}$/.exec(part);
    if (match) { names.push(match[1]); return '([^/]+)'; }
    return escapeRegExp(part);
  }).join('/');
  return { regex: new RegExp('^' + source + '$'), names };
}
function pathSpecificity(path) {
  return String(path || '').split('/').filter(Boolean).reduce((score, part) => score + (part.startsWith('{') ? 1 : 10), 0);
}
function resolveProjectedMethod(api, verb, path) {
  const apps = api?.methodClient?.projection?.apps;
  if (!apps || typeof apps !== 'object') return null;
  let best = null;
  for (const [appId, app] of Object.entries(apps)) {
    if (!app || !app.objects) continue;
    for (const object of Object.values(app.objects)) {
      for (const method of Object.values(object?.methods || {})) {
        if (String(method?.httpMethod || '').toUpperCase() !== verb) continue;
        const matcher = methodRegex(method.path);
        const match = matcher.regex.exec(path);
        if (!match) continue;
        const score = pathSpecificity(method.path);
        if (best && best.score >= score) continue;
        const params = {};
        matcher.names.forEach((name, index) => { params[name] = decodeURIComponent(match[index + 1] || ''); });
        best = { appId, objectId: object.id, operation: method.operation, method, params, score };
      }
    }
  }
  return best;
}
function addQueryValue(query, name, value) {
  if (value === undefined || value === null || value === '') return;
  if (value && typeof value === 'object' && !Array.isArray(value)) {
    for (const [key, entry] of Object.entries(value)) {
      if (TABLE_TRANSPORT_KEYS.has(key) || entry === undefined || entry === null || entry === '') continue;
      query[key] = entry;
    }
  } else {
    query[name] = value;
  }
}
function buildFormData(argsObj) {
  const fd = new FormData();
  if (argsObj.file) fd.append('file', argsObj.file, argsObj.file.name || 'mail-accounts.csv');
  return fd;
}
function buildRequest(call, argsObj) {
  let path = '/api' + String(call.path || '').replace(/^\/api/, '');
  path = path.replace(/\{([A-Za-z0-9_]+)\}/g, (_, key) => encodeURIComponent(String(argsObj[key] ?? '')));
  const query = {};
  if (Array.isArray(call.query)) {
    for (const name of call.query) addQueryValue(query, name, argsObj[name]);
  } else if (call.query && typeof call.query === 'object') {
    for (const [param, argName] of Object.entries(call.query)) {
      const value = argsObj[argName];
      if (value !== undefined && value !== null && value !== '') query[param] = value;
    }
  }
  let body;
  if (call.special === 'mailImport') {
    body = buildFormData(argsObj);
  } else if (call.special === 'restoreTenant') {
    body = { package: argsObj.packageData, options: argsObj.options && typeof argsObj.options === 'object' ? argsObj.options : {} };
  } else if (call.body && typeof call.body === 'object') {
    body = {};
    for (const [key, argName] of Object.entries(call.body)) {
      if (argsObj[argName] !== undefined) body[key] = argsObj[argName];
    }
  } else if (!['GET', 'HEAD'].includes(call.verb)) {
    body = call.bodyArg && argsObj[call.bodyArg] !== undefined
      ? argsObj[call.bodyArg]
      : (call.defaultBody && typeof call.defaultBody === 'object' ? { ...call.defaultBody } : {});
  }
  return { path, query, body };
}
function extractPayload(payload) {
  if (payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data')) return payload.data;
  return payload;
}
async function invokeProjected(api, call, args) {
  const argsObj = {};
  (call.args || []).forEach((argName, index) => { argsObj[argName] = args[index]; });
  const { path, query, body } = buildRequest(call, argsObj);
  const resolved = resolveProjectedMethod(api, call.verb, path);
  if (!resolved) return { handled: false };
  const payload = await api.methodClient.invoke(resolved.appId, resolved.objectId, resolved.operation, {
    params: resolved.params,
    query,
    ...(body !== undefined ? { body } : {}),
    ...(call.download ? { download: true } : {}),
  });
  return { handled: true, data: extractPayload(payload) };
}
async function invokeDirect(call, args) {
  const argsObj = {};
  (call.args || []).forEach((argName, index) => { argsObj[argName] = args[index]; });
  const { path, query, body } = buildRequest(call, argsObj);
  const payload = await dataSource.callAppMethod({
    httpMethod: call.verb,
    path,
    query,
    ...(body !== undefined ? { body } : {}),
    ...(call.download ? { responseType: 'download' } : {}),
  });
  return extractPayload(payload);
}
export const coreDataSource = new Proxy({}, {
  get(_target, prop) {
    if (typeof prop !== 'string') return undefined;
    const call = CORE_DATA_CALLS[prop];
    return async (...args) => {
      if (call && activeApi) {
        const result = await invokeProjected(activeApi, call, args);
        if (result.handled) return result.data;
      }
      if (typeof dataSource[prop] === 'function') {
        return dataSource[prop](...args);
      }
      if (call) return invokeDirect(call, args);
      throw new Error('Unknown core data source method: ' + prop);
    };
  },
});
export { coreDataSource as adminDataSource };
