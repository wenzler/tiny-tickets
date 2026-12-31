/**
 * Data adapter for Tiny Tickets service-desk framework slots and shared
 * widgets. Every ported service-desk call routes through the framework
 * projected method client (or directly through the AppModel route when a
 * shared widget is rendered on an unported page). Legacy dataSource methods
 * for these objects are removed. Public tokenised knowledge feedback remains
 * on the plain public dataSource boundary.
 */
import { dataSource, http } from '../../data/index.js';

export const TINY_TICKETS_DATA_CALLS = {
  // Incidents and major-incident command
  listTickets: { verb: 'GET', path: '/tickets', args: ['params'], query: ['params'] },
  getTicket: { verb: 'GET', path: '/tickets/{id}', args: ['id'] },
  createTicket: { verb: 'POST', path: '/tickets', args: ['payload'], bodyArg: 'payload' },
  updateTicket: { verb: 'PATCH', path: '/tickets/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  addComment: { verb: 'POST', path: '/tickets/{id}/comments', args: ['id', 'payload'], bodyArg: 'payload' },
  getMajorIncident: { verb: 'GET', path: '/tickets/{id}/major-incident', args: ['id'] },
  declareMajorIncident: { verb: 'POST', path: '/tickets/{id}/major-incident/declare', args: ['id', 'payload'], bodyArg: 'payload' },
  undeclareMajorIncident: { verb: 'POST', path: '/tickets/{id}/major-incident/undeclare', args: ['id'] },
  updateMajorIncident: { verb: 'PATCH', path: '/tickets/{id}/major-incident', args: ['id', 'payload'], bodyArg: 'payload' },
  addMajorIncidentUpdate: { verb: 'POST', path: '/tickets/{id}/major-incident/updates', args: ['id', 'payload'], bodyArg: 'payload' },
  linkMajorIncidentChild: { verb: 'POST', path: '/tickets/{id}/major-incident/children', args: ['id', 'childId'], special: 'linkChild' },
  unlinkMajorIncidentChild: { verb: 'DELETE', path: '/tickets/{id}/major-incident/children/{childId}', args: ['id', 'childId'] },
  getDashboard: { verb: 'GET', path: '/tickets/dashboard', args: [] },

  // Shared tasks and approvals
  listTasks: { verb: 'GET', path: '/tasks', args: ['params'], query: ['params'] },
  createTask: { verb: 'POST', path: '/tasks', args: ['payload'], bodyArg: 'payload' },
  updateTask: { verb: 'PATCH', path: '/tasks/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  completeTask: { verb: 'POST', path: '/tasks/{id}/complete', args: ['id'] },
  deleteTask: { verb: 'DELETE', path: '/tasks/{id}', args: ['id'] },
  listApprovals: { verb: 'GET', path: '/approvals', args: ['params'], query: ['params'] },
  createApproval: { verb: 'POST', path: '/approvals', args: ['payload'], bodyArg: 'payload' },
  decideApproval: { verb: 'POST', path: '/approvals/{id}/decide', args: ['id', 'payload'], bodyArg: 'payload' },
  cancelApproval: { verb: 'POST', path: '/approvals/{id}/cancel', args: ['id', 'payload'], bodyArg: 'payload' },

  // Service catalogue and requests
  getServiceCatalog: { verb: 'GET', path: '/service-catalog', args: ['params', 'manage'], special: 'catalogQuery' },
  createServiceCatalogItem: { verb: 'POST', path: '/service-catalog', args: ['payload'], bodyArg: 'payload' },
  updateServiceCatalogItem: { verb: 'PATCH', path: '/service-catalog/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  deactivateServiceCatalogItem: { verb: 'DELETE', path: '/service-catalog/{id}', args: ['id'] },
  listServiceRequests: { verb: 'GET', path: '/service-requests', args: ['params'], query: ['params'] },
  getServiceRequest: { verb: 'GET', path: '/service-requests/{id}', args: ['id'] },
  createServiceRequest: { verb: 'POST', path: '/service-requests', args: ['payload'], bodyArg: 'payload' },
  actionServiceRequest: { verb: 'POST', path: '/service-requests/{id}/action', args: ['id', 'payload'], bodyArg: 'payload' },

  // Support queues and routing rules
  listSupportQueues: { verb: 'GET', path: '/support-queues', args: [] },
  updateSupportQueue: { verb: 'PATCH', path: '/support-queues/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  listRoutingRules: { verb: 'GET', path: '/routing-rules', args: [] },
  createRoutingRule: { verb: 'POST', path: '/routing-rules', args: ['payload'], bodyArg: 'payload' },
  updateRoutingRule: { verb: 'PATCH', path: '/routing-rules/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  deleteRoutingRule: { verb: 'DELETE', path: '/routing-rules/{id}', args: ['id'] },
  testRouting: { verb: 'POST', path: '/routing-rules/test', args: ['payload'], bodyArg: 'payload' },

  // SLA levels, calendars, policy and alerts
  listSlaLevels: { verb: 'GET', path: '/sla-levels', args: [] },
  updateSlaLevel: { verb: 'PATCH', path: '/sla-levels/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  listSlaCalendars: { verb: 'GET', path: '/sla-calendars', args: ['params'], query: ['params'] },
  createSlaCalendar: { verb: 'POST', path: '/sla-calendars', args: ['payload'], bodyArg: 'payload' },
  updateSlaCalendar: { verb: 'PATCH', path: '/sla-calendars/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  deleteSlaCalendar: { verb: 'DELETE', path: '/sla-calendars/{id}', args: ['id'] },
  getSlaPolicy: { verb: 'GET', path: '/sla-policy', args: [] },
  updateSlaPolicy: { verb: 'PATCH', path: '/sla-policy', args: ['payload'], bodyArg: 'payload' },
  listSlaAlerts: { verb: 'GET', path: '/sla-alerts', args: ['params'], query: ['params'] },

  // Service profiles and operations dashboard
  listServiceProfiles: { verb: 'GET', path: '/services', args: [] },
  getServiceProfile: { verb: 'GET', path: '/services/{id}/profile', args: ['id'] },
  getOperationsDashboard: { verb: 'GET', path: '/operations/dashboard', args: [] },

  // Knowledge articles, feedback, versions and suggestions
  listKnowledge: { verb: 'GET', path: '/knowledge', args: ['params'], query: ['params'] },
  getKnowledge: { verb: 'GET', path: '/knowledge/{id}', args: ['id'] },
  createKnowledge: { verb: 'POST', path: '/knowledge', args: ['payload'], bodyArg: 'payload' },
  updateKnowledge: { verb: 'PATCH', path: '/knowledge/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  actionKnowledge: { verb: 'POST', path: '/knowledge/{id}/action', args: ['id', 'payload'], bodyArg: 'payload' },
  getKnowledgeSuggestions: { verb: 'GET', path: '/knowledge/suggestions', args: ['params'], query: ['params'] },
  submitKnowledgeFeedback: { verb: 'POST', path: '/knowledge/{id}/feedback', args: ['id', 'payload'], bodyArg: 'payload' },
  getKnowledgeFeedback: { verb: 'GET', path: '/knowledge/{id}/feedback', args: ['id'] },
  listKnowledgeVersions: { verb: 'GET', path: '/knowledge/{id}/versions', args: ['id'] },
  restoreKnowledgeVersion: { verb: 'POST', path: '/knowledge/{id}/versions/{version}/restore', args: ['id', 'version'] },

  // Saved views
  listViews: { verb: 'GET', path: '/views', args: [] },
  getView: { verb: 'GET', path: '/views/{id}', args: ['id'] },
  getViewResults: { verb: 'GET', path: '/views/{id}/results', args: ['id'] },
  createView: { verb: 'POST', path: '/views', args: ['payload'], bodyArg: 'payload' },
  updateView: { verb: 'PATCH', path: '/views/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  deleteView: { verb: 'DELETE', path: '/views/{id}', args: ['id'] },
  setDefaultView: { verb: 'POST', path: '/views/{id}/default', args: ['id', 'isDefault'], special: 'setDefaultView' },

  // Shared attachments
  listAttachments: { verb: 'GET', path: '/attachments', args: ['entityType', 'entityId'], query: ['entityType', 'entityId'] },
  uploadAttachment: { verb: 'POST', path: '/attachments', args: ['entityType', 'entityId', 'file', 'description'], special: 'attachmentForm' },
  deleteAttachment: { verb: 'DELETE', path: '/attachments/{id}', args: ['id'] },
  downloadAttachment: { verb: 'GET', path: '/attachments/{id}/download', args: ['id'], download: true },
  listAttachmentAudit: { verb: 'GET', path: '/attachments/audit', args: ['params'], query: ['params'] },

  // CMDB configuration items and DCIM
  listAssets: { verb: 'GET', path: '/assets', args: [] },
  getAsset: { verb: 'GET', path: '/assets/{id}', args: ['id'] },
  createAsset: { verb: 'POST', path: '/assets', args: ['payload'], bodyArg: 'payload' },
  updateAsset: { verb: 'PATCH', path: '/assets/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  decommissionAsset: { verb: 'POST', path: '/assets/{id}/decommission', args: ['id', 'payload'], bodyArg: 'payload' },
  reactivateAsset: { verb: 'POST', path: '/assets/{id}/reactivate', args: ['id'] },

  // Change management, templates and calendar windows
  listChanges: { verb: 'GET', path: '/changes', args: ['params'], query: ['params'] },
  getChange: { verb: 'GET', path: '/changes/{id}', args: ['id'] },
  createChange: { verb: 'POST', path: '/changes', args: ['payload'], bodyArg: 'payload' },
  updateChange: { verb: 'PATCH', path: '/changes/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  submitChange: { verb: 'POST', path: '/changes/{id}/submit', args: ['id'] },
  approveChange: { verb: 'POST', path: '/changes/{id}/approve', args: ['id', 'payload'], bodyArg: 'payload' },
  rejectChange: { verb: 'POST', path: '/changes/{id}/reject', args: ['id', 'payload'], bodyArg: 'payload' },
  startChange: { verb: 'POST', path: '/changes/{id}/start', args: ['id'] },
  completeChange: { verb: 'POST', path: '/changes/{id}/complete', args: ['id', 'payload'], bodyArg: 'payload' },
  cancelChange: { verb: 'POST', path: '/changes/{id}/cancel', args: ['id', 'payload'], bodyArg: 'payload' },
  getChangeCalendar: { verb: 'GET', path: '/changes/calendar', args: ['from', 'to'], query: ['from', 'to'] },
  listChangeTemplates: { verb: 'GET', path: '/change-templates', args: ['includeInactive'], flagQuery: ['includeInactive'] },
  createChangeTemplate: { verb: 'POST', path: '/change-templates', args: ['payload'], bodyArg: 'payload' },
  updateChangeTemplate: { verb: 'PATCH', path: '/change-templates/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  deactivateChangeTemplate: { verb: 'DELETE', path: '/change-templates/{id}', args: ['id'] },
  listCalendarWindows: { verb: 'GET', path: '/change-calendar/windows', args: ['params'], query: ['params'] },
  createCalendarWindow: { verb: 'POST', path: '/change-calendar/windows', args: ['payload'], bodyArg: 'payload' },
  updateCalendarWindow: { verb: 'PATCH', path: '/change-calendar/windows/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  deleteCalendarWindow: { verb: 'DELETE', path: '/change-calendar/windows/{id}', args: ['id'] },

  // Releases
  listReleases: { verb: 'GET', path: '/releases', args: ['params'], query: ['params'] },
  getRelease: { verb: 'GET', path: '/releases/{id}', args: ['id'] },
  createRelease: { verb: 'POST', path: '/releases', args: ['payload'], bodyArg: 'payload' },
  updateRelease: { verb: 'PATCH', path: '/releases/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  markReleaseReady: { verb: 'POST', path: '/releases/{id}/ready', args: ['id'] },
  startRelease: { verb: 'POST', path: '/releases/{id}/start', args: ['id'] },
  recordReleaseOutcome: { verb: 'POST', path: '/releases/{id}/outcome', args: ['id', 'payload'], bodyArg: 'payload' },
  cancelRelease: { verb: 'POST', path: '/releases/{id}/cancel', args: ['id', 'payload'], bodyArg: 'payload' },

  // Problems
  listProblems: { verb: 'GET', path: '/problems', args: ['params'], query: ['params'] },
  getProblem: { verb: 'GET', path: '/problems/{id}', args: ['id'] },
  createProblem: { verb: 'POST', path: '/problems', args: ['payload'], bodyArg: 'payload' },
  updateProblem: { verb: 'PATCH', path: '/problems/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  transitionProblem: { verb: 'POST', path: '/problems/{id}/transition', args: ['id', 'payload'], bodyArg: 'payload' },

  // Feedback, PIRs and improvement actions
  listFeedback: { verb: 'GET', path: '/feedback', args: ['params'], query: ['params'] },
  listPirs: { verb: 'GET', path: '/pirs', args: ['params'], query: ['params'] },
  getPir: { verb: 'GET', path: '/pirs/{id}', args: ['id'] },
  createPir: { verb: 'POST', path: '/pirs', args: ['payload'], bodyArg: 'payload' },
  updatePir: { verb: 'PATCH', path: '/pirs/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  listImprovementActions: { verb: 'GET', path: '/improvement-actions', args: ['params'], query: ['params'] },
  createImprovementAction: { verb: 'POST', path: '/improvement-actions', args: ['payload'], bodyArg: 'payload' },
  updateImprovementAction: { verb: 'PATCH', path: '/improvement-actions/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  deleteImprovementAction: { verb: 'DELETE', path: '/improvement-actions/{id}', args: ['id'] },

  // Customers, contacts, sites and contracts
  listCustomerOrganisations: { verb: 'GET', path: '/customers/organisations', args: [] },
  createCustomerOrganisation: { verb: 'POST', path: '/customers/organisations', args: ['payload'], bodyArg: 'payload' },
  updateCustomerOrganisation: { verb: 'PATCH', path: '/customers/organisations/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  listCustomerContacts: { verb: 'GET', path: '/customers/contacts', args: [] },
  createCustomerContact: { verb: 'POST', path: '/customers/contacts', args: ['payload'], bodyArg: 'payload' },
  updateCustomerContact: { verb: 'PATCH', path: '/customers/contacts/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  listCustomerSites: { verb: 'GET', path: '/customers/sites', args: [] },
  createCustomerSite: { verb: 'POST', path: '/customers/sites', args: ['payload'], bodyArg: 'payload' },
  updateCustomerSite: { verb: 'PATCH', path: '/customers/sites/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  listContracts: { verb: 'GET', path: '/customers/contracts', args: [] },
  createContract: { verb: 'POST', path: '/customers/contracts', args: ['payload'], bodyArg: 'payload' },
  updateContract: { verb: 'PATCH', path: '/customers/contracts/{id}', args: ['id', 'payload'], bodyArg: 'payload' },

  // Service-owner reports, KPIs and scheduled report subscriptions
  getServiceOwnerReport: { verb: 'GET', path: '/reports/service-owner', args: ['serviceId'], query: ['serviceId'] },
  getReportDefinitions: { verb: 'GET', path: '/reports/definitions', args: [] },
  getKpiReport: { verb: 'GET', path: '/reports/kpis', args: ['params'], query: ['params'] },
  kpiReportExportUrl: { verb: 'GET', path: '/reports/kpis/export', args: ['params'], query: ['params'], sync: 'exportUrl' },
  getReportSubscriptionsOverview: { verb: 'GET', path: '/reports/subscriptions', args: [] },
  createReportSubscription: { verb: 'POST', path: '/reports/subscriptions', args: ['payload'], bodyArg: 'payload' },
  updateReportSubscription: { verb: 'PATCH', path: '/reports/subscriptions/{id}', args: ['id', 'payload'], bodyArg: 'payload' },
  deleteReportSubscription: { verb: 'DELETE', path: '/reports/subscriptions/{id}', args: ['id'] },
  runReportSubscription: { verb: 'POST', path: '/reports/subscriptions/{id}/run', args: ['id'] },
  listReportRuns: { verb: 'GET', path: '/reports/runs', args: ['params'], query: ['params'] },
};

let activeApi = null;
export function setTinyTicketsDataContext(api) { activeApi = api || null; }
export function clearTinyTicketsDataContext() { activeApi = null; }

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
  const app = api?.methodClient?.projection?.apps?.tiny_tickets;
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
const TABLE_TRANSPORT_KEYS = new Set(['searchable', 'sortName', 'sortOrder', 'pageNumber', 'pageSize', 'total', 'visible', 'init']);
function buildFormData(argsObj) {
  const fd = new FormData();
  if (argsObj.entityType) fd.append('entityType', String(argsObj.entityType));
  if (argsObj.entityId) fd.append('entityId', String(argsObj.entityId));
  if (argsObj.description) fd.append('description', String(argsObj.description));
  if (argsObj.file) fd.append('file', argsObj.file, argsObj.file.name || 'attachment');
  return fd;
}
function buildRequest(call, argsObj) {
  let path = '/api' + String(call.path || '').replace(/^\/api/, '');
  path = path.replace(/\{([A-Za-z0-9_]+)\}/g, (_, key) => encodeURIComponent(String(argsObj[key] ?? '')));
  const query = {};
  for (const name of call.query || []) {
    const value = argsObj[name];
    if (name === 'entityType' || name === 'entityId') {
      if (value !== undefined && value !== null && value !== '') query[name] = value;
    } else if (value && typeof value === 'object') {
      for (const [key, entry] of Object.entries(value)) {
        if (TABLE_TRANSPORT_KEYS.has(key) || entry === undefined || entry === null || entry === '') continue;
        query[key] = entry;
      }
    } else if (value !== undefined && value !== null && value !== '') {
      query[name] = value;
    }
  }
  for (const name of call.flagQuery || []) {
    const value = argsObj[name];
    if (value === true || value === 1 || value === '1' || value === 'true') query[name] = '1';
  }
  let body;
  if (call.special === 'attachmentForm') {
    body = buildFormData(argsObj);
  } else if (call.special === 'linkChild') {
    body = { ticketId: argsObj.childId };
  } else if (call.special === 'setDefaultView') {
    body = { default: argsObj.isDefault === undefined ? true : Boolean(argsObj.isDefault) };
  } else if (call.special === 'catalogQuery') {
    const params = argsObj.params && typeof argsObj.params === 'object' ? argsObj.params : {};
    Object.assign(query, params);
    if (argsObj.manage) query.manage = '1';
  } else if (!['GET', 'HEAD'].includes(call.verb)) {
    body = call.bodyArg && argsObj[call.bodyArg] !== undefined ? argsObj[call.bodyArg] : {};
  }
  return { path, query, body };
}
function extractPayload(payload) {
  if (payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data')) return payload.data;
  return payload;
}
async function invokeProjected(api, name, call, args) {
  const argsObj = {};
  (call.args || []).forEach((argName, index) => { argsObj[argName] = args[index]; });
  const { path, query, body } = buildRequest(call, argsObj);
  const resolved = resolveProjectedMethod(api, call.verb, path);
  if (!resolved) return { handled: false };
  const payload = await api.methodClient.invoke('tiny_tickets', resolved.objectId, resolved.method.operation, {
    params: resolved.params,
    query,
    ...(body !== undefined ? { body } : {}),
    ...(call.download ? { download: true } : {}),
  });
  return { handled: true, data: extractPayload(payload) };
}
async function invokeDirect(name, call, args) {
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
export const tinyTicketsDataSource = new Proxy({}, {
  get(_target, prop) {
    if (typeof prop !== 'string') return undefined;
    const call = TINY_TICKETS_DATA_CALLS[prop];
    if (call && call.sync === 'exportUrl') {
      return (...args) => {
        const argsObj = {};
        (call.args || []).forEach((argName, index) => { argsObj[argName] = args[index]; });
        const params = argsObj.params && typeof argsObj.params === 'object' ? argsObj.params : {};
        return http.buildUrl(call.path, { ...params, format: 'csv' });
      };
    }
    return async (...args) => {
      if (call && activeApi) {
        const result = await invokeProjected(activeApi, prop, call, args);
        if (result.handled) return result.data;
      }
      if (typeof dataSource[prop] === 'function') {
        return dataSource[prop](...args);
      }
      if (call) {
        return invokeDirect(prop, call, args);
      }
      throw new Error('Unknown Tiny Tickets data source method: ' + prop);
    };
  },
});
export { tinyTicketsDataSource as serviceDeskDataSource };
