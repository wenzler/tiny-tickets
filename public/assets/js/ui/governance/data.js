/**
 * Data adapter for Governance slot components. Every call routes through the
 * framework projected method client; legacy Governance dataSource methods are
 * removed. Public privacy trust-centre calls remain plain public dataSource
 * methods in privacy.js (no authenticated app projection is required).
 */
export const GOVERNANCE_DATA_CALLS = {
  getGovernanceLifecycle: { verb: 'GET', path: '/governance/lifecycle', args: [] },
  updateGovernanceLifecyclePolicy: { verb: 'PATCH', path: '/governance/lifecycle/policies/{objectType}', args: ['objectType', 'payload'] },
  runGovernanceLifecycle: { verb: 'POST', path: '/governance/lifecycle/run', args: ['payload'] },
  restoreGovernanceDrawer: { verb: 'POST', path: '/governance/lifecycle/drawers/{id}/restore', args: ['id', 'payload'] },
  restoreGovernanceStage1: { verb: 'POST', path: '/governance/lifecycle/stage1/{objectType}/{id}/restore', args: ['objectType', 'id', 'payload'] },
  restoreGovernanceStage2: { verb: 'POST', path: '/governance/lifecycle/stage2/{id}/restore', args: ['id', 'payload'] },
  requestGovernanceLifecycleApproval: { verb: 'POST', path: '/governance/lifecycle/approvals', args: ['payload'] },
  decideGovernanceLifecycleApproval: { verb: 'POST', path: '/governance/lifecycle/approvals/{id}/decision', args: ['id', 'payload'] },
  createGovernanceHold: { verb: 'POST', path: '/governance/lifecycle/holds', args: ['payload'] },
  releaseGovernanceHold: { verb: 'POST', path: '/governance/lifecycle/holds/{id}/release', args: ['id', 'payload'] },
  getGovernanceCompliance: { verb: 'GET', path: '/governance/compliance', args: ['params'] },
  updateGovernanceComplianceSettings: { verb: 'PATCH', path: '/governance/compliance/settings', args: ['payload'] },
  getGovernanceComplianceTemplates: { verb: 'GET', path: '/governance/compliance/templates', args: ['params'] },
  getGovernanceComplianceMappings: { verb: 'GET', path: '/governance/compliance/mappings', args: ['params'] },
  listGovernanceObligations: { verb: 'GET', path: '/governance/compliance/obligations', args: ['params'] },
  createGovernanceObligation: { verb: 'POST', path: '/governance/compliance/obligations', args: ['payload'] },
  updateGovernanceObligation: { verb: 'PATCH', path: '/governance/compliance/obligations/{id}', args: ['id', 'payload'] },
  deleteGovernanceObligation: { verb: 'DELETE', path: '/governance/compliance/obligations/{id}', args: ['id'] },
  getGovernanceObligationClocks: { verb: 'GET', path: '/governance/compliance/obligations/{id}/clocks', args: ['id', 'params'] },
  acknowledgeGovernanceObligation: { verb: 'POST', path: '/governance/compliance/obligations/{id}/acknowledge', args: ['id', 'payload'] },
  getGovernanceManagementReviewPack: { verb: 'GET', path: '/governance/compliance/services/{id}/management-review-pack', args: ['id'] },
  downloadGovernanceManagementReviewPack: { verb: 'GET', path: '/governance/compliance/services/{id}/management-review-pack/pdf', args: ['id'], download: true },
  migrateGovernanceAssessment2022: { verb: 'POST', path: '/governance/compliance/assessments/{id}/migrate-2022', args: ['id', 'payload'] },
  createGovernanceComplianceTemplate: { verb: 'POST', path: '/governance/compliance/templates', args: ['payload'] },
  createGovernanceComplianceTemplateVersion: { verb: 'POST', path: '/governance/compliance/templates/{id}/versions', args: ['id', 'payload'] },
  listGovernanceAssessments: { verb: 'GET', path: '/governance/compliance/assessments', args: ['params'] },
  createGovernanceAssessment: { verb: 'POST', path: '/governance/compliance/assessments', args: ['payload'] },
  getGovernanceAssessment: { verb: 'GET', path: '/governance/compliance/assessments/{id}', args: ['id'] },
  saveGovernanceAssessmentAnswers: { verb: 'PATCH', path: '/governance/compliance/assessments/{id}/answers', args: ['id', 'answers'], wrapAnswers: true },
  submitGovernanceAssessment: { verb: 'POST', path: '/governance/compliance/assessments/{id}/submit', args: ['id'] },
  reviewGovernanceAssessment: { verb: 'POST', path: '/governance/compliance/assessments/{id}/review', args: ['id', 'payload'] },
  withdrawGovernanceAssessment: { verb: 'POST', path: '/governance/compliance/assessments/{id}/withdraw', args: ['id', 'payload'] },
  extendGovernanceAssessment: { verb: 'POST', path: '/governance/compliance/assessments/{id}/extend', args: ['id', 'payload'] },
  assignGovernanceAssessment: { verb: 'POST', path: '/governance/compliance/assessments/{id}/assign', args: ['id', 'payload'] },
  uploadGovernanceAssessmentEvidence: { verb: 'POST', path: '/governance/compliance/assessments/{id}/evidence', args: ['id', 'file', 'title'], form: true },
  listGovernanceFindings: { verb: 'GET', path: '/governance/compliance/findings', args: ['params'] },
  createGovernanceFinding: { verb: 'POST', path: '/governance/compliance/findings', args: ['payload'] },
  updateGovernanceFinding: { verb: 'PATCH', path: '/governance/compliance/findings/{id}', args: ['id', 'payload'] },
  createGovernanceFindingImprovement: { verb: 'POST', path: '/governance/compliance/findings/{id}/improvement-action', args: ['id'] },
  createGovernanceFindingTask: { verb: 'POST', path: '/governance/compliance/findings/{id}/task', args: ['id', 'payload'] },
  listGovernanceSchedules: { verb: 'GET', path: '/governance/compliance/schedules', args: [] },
  createGovernanceSchedule: { verb: 'POST', path: '/governance/compliance/schedules', args: ['payload'] },
  updateGovernanceSchedule: { verb: 'PATCH', path: '/governance/compliance/schedules/{id}', args: ['id', 'payload'] },
  runGovernanceSchedules: { verb: 'POST', path: '/governance/compliance/schedules/run', args: [] },
  getGovernanceSchedulePresets: { verb: 'GET', path: '/governance/compliance/schedules/presets', args: [] },
  applyGovernanceSchedulePreset: { verb: 'POST', path: '/governance/compliance/schedules/presets/{id}/apply', args: ['id', 'payload'] },
  getGovernanceServiceDossiers: { verb: 'GET', path: '/governance/compliance/services', args: [] },
  getGovernanceServiceDossier: { verb: 'GET', path: '/governance/compliance/services/{id}', args: ['id'] },
  getGovernanceEvidenceManifest: { verb: 'GET', path: '/governance/compliance/evidence/{id}', args: ['id'] },
  downloadGovernanceEvidenceBundle: { verb: 'GET', path: '/governance/compliance/evidence/{id}/bundle', args: ['id'], download: true },
  getGovernanceAudit: { verb: 'GET', path: '/governance/compliance/audit', args: ['params'] },
  getGovernanceAuditLedger: { verb: 'GET', path: '/governance/audit', args: ['params'] },
  downloadGovernanceAuditExport: { verb: 'GET', path: '/governance/audit/export', args: ['params'], download: true },
  listPrivacyRequests: { verb: 'GET', path: '/governance/privacy/requests', args: ['params'] },
  getPrivacyRequest: { verb: 'GET', path: '/governance/privacy/requests/{id}', args: ['id'] },
  updatePrivacyRequest: { verb: 'PATCH', path: '/governance/privacy/requests/{id}', args: ['id', 'payload'] },
  verifyPrivacyRequestStaff: { verb: 'POST', path: '/governance/privacy/requests/{id}/verify', args: ['id', 'payload'] },
  preparePrivacyExport: { verb: 'POST', path: '/governance/privacy/requests/{id}/export', args: ['id', 'payload'] },
  downloadPrivacyExport: { verb: 'GET', path: '/governance/privacy/requests/{id}/export', args: ['id'], download: true },
  previewPrivacyErasure: { verb: 'POST', path: '/governance/privacy/requests/{id}/erasure/preview', args: ['id'] },
  executePrivacyErasure: { verb: 'POST', path: '/governance/privacy/requests/{id}/erasure/execute', args: ['id', 'payload'] },
  getPrivacyRequestLinks: { verb: 'GET', path: '/governance/privacy/requests/{id}/links', args: ['id'] },
};

let activeApi = null;
export function setGovernanceDataContext(api) { activeApi = api || null; }
export function clearGovernanceDataContext() { activeApi = null; }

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
  const app = api?.methodClient?.projection?.apps?.governance;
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
  if (name === 'uploadGovernanceAssessmentEvidence') {
    if (argsObj.title) fd.append('title', String(argsObj.title));
    if (argsObj.file) fd.append('file', argsObj.file, argsObj.file.name || 'evidence');
  }
  return fd;
}
async function invokeProjected(api, name, args) {
  const call = GOVERNANCE_DATA_CALLS[name];
  if (!call) return { handled: false };
  const argsObj = {};
  (call.args || []).forEach((argName, index) => { argsObj[argName] = args[index]; });
  let path = '/api' + String(call.path || '').replace(/^\/api/, '');
  path = path.replace(/\{([A-Za-z0-9_]+)\}/g, (_, key) => encodeURIComponent(String(argsObj[key] ?? '')));
  const query = call.args?.includes('params') ? (argsObj.params || {}) : {};
  let body;
  if (call.form) body = buildFormData(name, argsObj);
  else if (call.verb !== 'GET' && call.verb !== 'HEAD') {
    if (call.wrapAnswers) body = { answers: argsObj.answers ?? {} };
    else if (call.args?.includes('payload')) body = argsObj.payload === undefined ? {} : argsObj.payload;
    else body = {};
  }
  const resolved = resolveProjectedMethod(api, call.verb, path);
  if (!resolved) return { handled: false };
  const payload = await api.methodClient.invoke('governance', resolved.objectId, resolved.method.operation, {
    params: resolved.params,
    query,
    ...(body !== undefined ? { body } : {}),
    ...(call.download ? { download: true } : {}),
  });
  const data = payload && typeof payload === 'object' && Object.prototype.hasOwnProperty.call(payload, 'data') ? payload.data : payload;
  return { handled: true, data };
}
export const governanceDataSource = new Proxy({}, {
  get(_target, prop) {
    if (typeof prop !== 'string') return undefined;
    return async (...args) => {
      if (!activeApi || !GOVERNANCE_DATA_CALLS[prop]) throw new Error('Unknown Governance data source method: ' + prop);
      const result = await invokeProjected(activeApi, prop, args);
      if (!result.handled) return undefined;
      return result.data;
    };
  },
});
