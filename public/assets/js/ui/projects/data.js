/**
 * Data adapter for Scope Crepe slot components. Every call is routed through
 * the framework projected method client; no legacy dataSource methods remain.
 */
export const PROJECT_DATA_CALLS = {
  listProjects: { verb: 'GET', path: '/projects', args: ['params'] },
  getProject: { verb: 'GET', path: '/projects/{id}', args: ['id'] },
  createProject: { verb: 'POST', path: '/projects', args: ['payload'] },
  updateProject: { verb: 'PATCH', path: '/projects/{id}', args: ['id', 'payload'] },
  archiveProject: { verb: 'POST', path: '/projects/{id}/archive', args: ['id'] },
  restoreProject: { verb: 'POST', path: '/projects/{id}/restore', args: ['id'] },
  getProjectAccess: { verb: 'GET', path: '/projects/{id}/access', args: ['id'] },
  updateProjectAccess: { verb: 'PATCH', path: '/projects/{id}/access', args: ['id', 'payload'] },
  getProjectForecast: { verb: 'GET', path: '/projects/{id}/forecast', args: ['id'] },
  getProjectForecastSeries: { verb: 'GET', path: '/projects/{id}/forecast-series', args: ['id', 'params'] },
  getProjectBoard: { verb: 'GET', path: '/projects/{id}/board', args: ['id'] },
  getProjectBacklog: { verb: 'GET', path: '/projects/{id}/backlog', args: ['id'] },
  listWorkItems: { verb: 'GET', path: '/work-items', args: ['params'] },
  createWorkItem: { verb: 'POST', path: '/projects/{id}/work-items', args: ['id', 'payload'] },
  getWorkItem: { verb: 'GET', path: '/work-items/{id}', args: ['id'] },
  updateWorkItem: { verb: 'PATCH', path: '/work-items/{id}', args: ['id', 'payload'] },
  moveWorkItem: { verb: 'POST', path: '/work-items/{id}/move', args: ['id', 'payload'] },
  addWorkItemComment: { verb: 'POST', path: '/work-items/{id}/comments', args: ['id', 'payload'] },
  deleteWorkItem: { verb: 'DELETE', path: '/work-items/{id}', args: ['id'] },
  listProjectSprints: { verb: 'GET', path: '/projects/{id}/sprints', args: ['id'] },
  getPlanning: { verb: 'GET', path: '/projects/{id}/planning', args: ['id'] },
  createSprint: { verb: 'POST', path: '/projects/{id}/sprints', args: ['id', 'payload'] },
  updateSprint: { verb: 'PATCH', path: '/sprints/{id}', args: ['id', 'payload'] },
  startSprint: { verb: 'POST', path: '/sprints/{id}/start', args: ['id'] },
  completeSprint: { verb: 'POST', path: '/sprints/{id}/complete', args: ['id', 'payload'] },
  getSprintReview: { verb: 'GET', path: '/sprints/{id}/review', args: ['id'] },
  getSprintBurndown: { verb: 'GET', path: '/sprints/{id}/burndown', args: ['id', 'params'] },
  deleteSprint: { verb: 'DELETE', path: '/sprints/{id}', args: ['id'] },
  getStandupBoard: { verb: 'GET', path: '/projects/{id}/standup', args: ['id', 'params'] },
  saveStandup: { verb: 'POST', path: '/projects/{id}/standup', args: ['id', 'payload'] },
  setStandupOrder: { verb: 'POST', path: '/projects/{id}/standup/order', args: ['id', 'payload'] },
  standupSession: { verb: 'POST', path: '/projects/{id}/standup/session', args: ['id', 'payload'] },
  getCeremonies: { verb: 'GET', path: '/projects/{id}/ceremonies', args: ['id', 'params'] },
  ceremonyAction: { verb: 'POST', path: '/projects/{id}/ceremonies/{ceremonyId}', args: ['id', 'ceremonyId', 'payload'] },
  getCeremonyRecords: { verb: 'GET', path: '/projects/{id}/ceremonies/records', args: ['id', 'params'] },
  getCeremonyRecord: { verb: 'GET', path: '/projects/{id}/ceremonies/records/{recordId}', args: ['id', 'recordId'] },
  getRoadmap: { verb: 'GET', path: '/projects/roadmap', args: ['params'] },
  getPortfolioReport: { verb: 'GET', path: '/projects/report', args: ['params'] },
  getPrince2Governance: { verb: 'GET', path: '/projects/{id}/prince2', args: ['id'] },
  updatePrince2Settings: { verb: 'PATCH', path: '/projects/{id}/prince2', args: ['id', 'payload'] },
  createPrince2Product: { verb: 'POST', path: '/projects/{id}/prince2/products', args: ['id', 'payload'] },
  updatePrince2Product: { verb: 'PATCH', path: '/projects/{id}/prince2/products/{productId}', args: ['id', 'productId', 'payload'] },
  deletePrince2Product: { verb: 'DELETE', path: '/projects/{id}/prince2/products/{productId}', args: ['id', 'productId'] },
  createPrince2RegisterEntry: { verb: 'POST', path: '/projects/{id}/prince2/registers', args: ['id', 'payload'] },
  updatePrince2RegisterEntry: { verb: 'PATCH', path: '/projects/{id}/prince2/registers/{registerId}', args: ['id', 'registerId', 'payload'] },
  deletePrince2RegisterEntry: { verb: 'DELETE', path: '/projects/{id}/prince2/registers/{registerId}', args: ['id', 'registerId'] },
  createPrince2Decision: { verb: 'POST', path: '/projects/{id}/prince2/decisions', args: ['id', 'payload'] },
  decidePrince2Decision: { verb: 'POST', path: '/projects/{id}/prince2/decisions/{decisionId}/decide', args: ['id', 'decisionId', 'payload'] },
};

let activeApi = null;

export function setProjectDataContext(api) {
  activeApi = api || null;
}

export function clearProjectDataContext() {
  activeApi = null;
}

function escapeRegExp(value) {
  return String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
}

function methodRegex(path) {
  const names = [];
  const source = String(path || '').split('/').map((part) => {
    const match = /^\{([A-Za-z0-9_]+)\}$/.exec(part);
    if (match) {
      names.push(match[1]);
      return '([^/]+)';
    }
    return escapeRegExp(part);
  }).join('/');
  return { regex: new RegExp('^' + source + '$'), names };
}

function pathSpecificity(path) {
  return String(path || '').split('/').filter(Boolean).reduce((score, part) => score + (part.startsWith('{') ? 1 : 10), 0);
}

function resolveProjectedMethod(api, verb, path) {
  const app = api?.methodClient?.projection?.apps?.scope_crepe;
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

async function invokeProjected(api, name, args) {
  const call = PROJECT_DATA_CALLS[name];
  if (!call) return { handled: false };
  const argsObj = {};
  (call.args || []).forEach((argName, index) => { argsObj[argName] = args[index]; });
  let path = '/api' + String(call.path || '').replace(/^\/api/, '');
  path = path.replace(/\{([A-Za-z0-9_]+)\}/g, (_, key) => encodeURIComponent(String(argsObj[key] ?? '')));
  const query = call.verb === 'GET' && Array.isArray(call.args) && call.args.includes('params') ? (argsObj.params || {}) : {};
  let body;
  if (call.verb !== 'GET' && call.verb !== 'HEAD') {
    if (Array.isArray(call.args) && call.args.includes('payload')) {
      body = argsObj.payload === undefined ? {} : argsObj.payload;
    } else {
      body = {};
    }
  }
  const resolved = resolveProjectedMethod(api, call.verb, path);
  if (!resolved) return { handled: false };
  const payload = await api.methodClient.invoke('scope_crepe', resolved.objectId, resolved.method.operation, {
    params: resolved.params,
    query,
    ...(body !== undefined ? { body } : {}),
  });
  const data = payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data') ? payload.data : payload;
  return { handled: true, data };
}

export const projectDataSource = new Proxy({}, {
  get(_target, prop) {
    if (typeof prop !== 'string') return undefined;
    return async (...args) => {
      if (!activeApi || !PROJECT_DATA_CALLS[prop]) {
        throw new Error('Unknown Scope Crepe data source method: ' + prop);
      }
      const result = await invokeProjected(activeApi, prop, args);
      if (!result.handled) return undefined;
      return result.data;
    };
  },
});
