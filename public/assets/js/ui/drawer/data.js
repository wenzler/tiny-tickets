/**
 * Data adapter for Doc Drawer slot components. Every call routes through the
 * framework projected method client; no legacy Doc Drawer dataSource methods
 * remain.
 */
export const DRAWER_DATA_CALLS = {
  listDrawerTemplates: { verb: 'GET', path: '/drawer/templates', args: [] },
  createDrawerTemplate: { verb: 'POST', path: '/drawer/templates', args: ['payload'] },
  updateDrawerTemplate: { verb: 'PATCH', path: '/drawer/templates/{id}', args: ['id', 'payload'] },
  deleteDrawerTemplate: { verb: 'DELETE', path: '/drawer/templates/{id}', args: ['id'] },
  listDrawerComments: { verb: 'GET', path: '/drawer/nodes/{id}/comments', args: ['id'] },
  createDrawerComment: { verb: 'POST', path: '/drawer/nodes/{id}/comments', args: ['id', 'payload'] },
  resolveDrawerComment: { verb: 'POST', path: '/drawer/comments/{id}/resolve', args: ['id'] },
  reopenDrawerComment: { verb: 'POST', path: '/drawer/comments/{id}/reopen', args: ['id'] },
  deleteDrawerComment: { verb: 'DELETE', path: '/drawer/comments/{id}', args: ['id'] },
  listDrawers: { verb: 'GET', path: '/drawer/drawers', args: [] },
  getDrawer: { verb: 'GET', path: '/drawer/drawers/{id}', args: ['id'] },
  createDrawer: { verb: 'POST', path: '/drawer/drawers', args: ['payload'] },
  updateDrawer: { verb: 'PATCH', path: '/drawer/drawers/{id}', args: ['id', 'payload'] },
  updateDrawerAccess: { verb: 'PATCH', path: '/drawer/drawers/{id}/access', args: ['id', 'payload'] },
  archiveDrawer: { verb: 'POST', path: '/drawer/drawers/{id}/archive', args: ['id'] },
  restoreDrawer: { verb: 'POST', path: '/drawer/drawers/{id}/restore', args: ['id'] },
  createDrawerNode: { verb: 'POST', path: '/drawer/drawers/{id}/nodes', args: ['id', 'payload'] },
  getDrawerNode: { verb: 'GET', path: '/drawer/nodes/{id}', args: ['id'] },
  updateDrawerNode: { verb: 'PATCH', path: '/drawer/nodes/{id}', args: ['id', 'payload'] },
  getDrawerNodeAccess: { verb: 'GET', path: '/drawer/nodes/{id}/access', args: ['id'] },
  updateDrawerNodeAccess: { verb: 'PATCH', path: '/drawer/nodes/{id}/access', args: ['id', 'payload'] },
  deleteDrawerNode: { verb: 'DELETE', path: '/drawer/nodes/{id}', args: ['id'] },
  archiveDrawerNode: { verb: 'POST', path: '/drawer/nodes/{id}/archive', args: ['id'] },
  restoreDrawerNode: { verb: 'POST', path: '/drawer/nodes/{id}/restore', args: ['id'] },
  saveDrawerPage: { verb: 'POST', path: '/drawer/nodes/{id}/revisions', args: ['id', 'payload'] },
  drawerWorkflow: { verb: 'POST', path: '/drawer/nodes/{id}/workflow', args: ['id', 'payload'] },
  listDrawerRevisions: { verb: 'GET', path: '/drawer/nodes/{id}/revisions', args: ['id'] },
  getDrawerRevision: { verb: 'GET', path: '/drawer/nodes/{id}/revisions/{revId}', args: ['id', 'revId'] },
  uploadDrawerImage: { verb: 'POST', path: '/drawer/drawers/{id}/images', args: ['id', 'file', 'nodeId'], form: true },
  uploadDrawerFile: { verb: 'POST', path: '/drawer/drawers/{id}/files', args: ['id', 'file', 'options'], form: true },
  uploadDrawerFileVersion: { verb: 'POST', path: '/drawer/nodes/{id}/files', args: ['id', 'file'], form: true },
  downloadDrawerFile: { verb: 'GET', path: '/drawer/files/{id}/content', args: ['id'], download: true, query: { download: '1' } },
  getDrawerDiagram: { verb: 'GET', path: '/drawer/files/{id}/diagram', args: ['id'] },
  listDrawerDiagrams: { verb: 'GET', path: '/drawer/drawers/{id}/diagrams', args: ['id'] },
  listDrawerConnectors: { verb: 'GET', path: '/drawer/connectors', args: ['params'] },
  listDrawerConnectorOptions: { verb: 'GET', path: '/drawer/connectors/options', args: [] },
  getDrawerConnector: { verb: 'GET', path: '/drawer/connectors/{id}', args: ['id'] },
  createDrawerConnector: { verb: 'POST', path: '/drawer/connectors', args: ['payload'] },
  updateDrawerConnector: { verb: 'PATCH', path: '/drawer/connectors/{id}', args: ['id', 'payload'] },
  deleteDrawerConnector: { verb: 'DELETE', path: '/drawer/connectors/{id}', args: ['id'] },
  testDrawerConnector: { verb: 'POST', path: '/drawer/connectors/{id}/test', args: ['id', 'payload'] },
  listDrawerConnectorAudit: { verb: 'GET', path: '/drawer/connectors/audit', args: ['params'] },
  invokeDrawerConnector: { verb: 'POST', path: '/drawer/nodes/{id}/connectors/{connectorId}/invoke', args: ['id', 'connectorId', 'payload'] },
  listDrawerManifests: { verb: 'GET', path: '/drawer/nodes/{id}/manifests', args: ['id'] },
  createDrawerManifest: { verb: 'POST', path: '/drawer/nodes/{id}/manifests', args: ['id', 'payload'] },
  getDrawerManifest: { verb: 'GET', path: '/drawer/manifests/{id}', args: ['id'] },
  attachDrawerManifestPdf: { verb: 'POST', path: '/drawer/manifests/{id}/pdf', args: ['id', 'payload'] },
  addDrawerManifestSignature: { verb: 'POST', path: '/drawer/manifests/{id}/signatures', args: ['id', 'payload'] },
  revokeDrawerManifestSignature: { verb: 'POST', path: '/drawer/manifests/{id}/signatures/{sigId}/revoke', args: ['id', 'sigId', 'payload'] },
  revokeDrawerManifest: { verb: 'POST', path: '/drawer/manifests/{id}/revoke', args: ['id', 'payload'] },
  verifyDrawerManifest: { verb: 'GET', path: '/drawer/manifests/{id}/verify', args: ['id'] },
  downloadDrawerManifestPdf: { verb: 'GET', path: '/drawer/manifests/{id}/pdf', args: ['id'], download: true, query: { download: '1' } },
  downloadDrawerManifestBundle: { verb: 'GET', path: '/drawer/manifests/{id}/bundle', args: ['id'], download: true },
};

let activeApi = null;
export function setDrawerDataContext(api) { activeApi = api || null; }
export function clearDrawerDataContext() { activeApi = null; }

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
  const app = api?.methodClient?.projection?.apps?.doc_drawer;
  if (!app || !app.objects) return null;
  let best = null;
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
      best = { objectId: object.id, method, params, score };
    }
  }
  return best ? { objectId: best.objectId, method: best.method, params: best.params } : null;
}
function buildFormData(name, argsObj) {
  const fd = new FormData();
  if (name === 'uploadDrawerImage') {
    if (argsObj.nodeId) fd.append('nodeId', String(argsObj.nodeId));
    if (argsObj.file) fd.append('file', argsObj.file, argsObj.file.name || 'image.png');
    return fd;
  }
  if (name === 'uploadDrawerFile') {
    const options = argsObj.options && typeof argsObj.options === 'object' ? argsObj.options : {};
    if (options.parentId) fd.append('parentId', String(options.parentId));
    if (options.title) fd.append('title', String(options.title));
    if (options.restricted) fd.append('restricted', '1');
    if (argsObj.file) fd.append('file', argsObj.file, argsObj.file.name || 'file');
    return fd;
  }
  if (argsObj.file) fd.append('file', argsObj.file, argsObj.file.name || 'file');
  return fd;
}
async function invokeProjected(api, name, args) {
  const call = DRAWER_DATA_CALLS[name];
  if (!call) return { handled: false };
  const argsObj = {};
  (call.args || []).forEach((argName, index) => { argsObj[argName] = args[index]; });
  let path = '/api' + String(call.path || '').replace(/^\/api/, '');
  path = path.replace(/\{([A-Za-z0-9_]+)\}/g, (_, key) => encodeURIComponent(String(argsObj[key] ?? '')));
  const query = call.query ? { ...call.query } : (call.args?.includes('params') ? (argsObj.params || {}) : {});
  let body;
  if (call.form) body = buildFormData(name, argsObj);
  else if (call.verb !== 'GET' && call.verb !== 'HEAD') body = call.args?.includes('payload') ? (argsObj.payload === undefined ? {} : argsObj.payload) : {};
  const resolved = resolveProjectedMethod(api, call.verb, path);
  if (!resolved) return { handled: false };
  const payload = await api.methodClient.invoke('doc_drawer', resolved.objectId, resolved.method.operation, {
    params: resolved.params,
    query,
    ...(body !== undefined ? { body } : {}),
    ...(call.download ? { download: true } : {}),
  });
  const data = payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data') ? payload.data : payload;
  return { handled: true, data };
}
export const drawerDataSource = new Proxy({}, {
  get(_target, prop) {
    if (typeof prop !== 'string') return undefined;
    return async (...args) => {
      if (!activeApi || !DRAWER_DATA_CALLS[prop]) throw new Error('Unknown Doc Drawer data source method: ' + prop);
      const result = await invokeProjected(activeApi, prop, args);
      if (!result.handled) return undefined;
      return result.data;
    };
  },
});
