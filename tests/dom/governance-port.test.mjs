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
const { registerGovernanceSlots } = await import('../../public/assets/js/ui/governance/slots.js');
const { GOVERNANCE_DATA_CALLS, governanceDataSource, setGovernanceDataContext, clearGovernanceDataContext } = await import('../../public/assets/js/ui/governance/data.js');

function field(name, extra = {}) {
  return { name, type: 'string', source: 'stored', readable: true, writable: false, redacted: false, projected: true, deniedWrite: false, ...extra };
}
function method(operation, httpMethod, path, query = null) {
  return {
    id: operation, operation, httpMethod, path, classification: 'method', allowed: true, reason: 'allowed', query,
    fields: { fields: { id: field('id'), name: field('name'), title: field('title') }, readableFields: ['id', 'name', 'title'], writableFields: [], redactedFields: [], deniedWriteFields: [], projectedFields: [] },
    obligations: [], requiresApproval: false, fourEyes: false, auditRequired: false, action: null, ui: {},
  };
}
function queryContract() {
  return { filters: {}, search: [], sorts: ['updatedAt'], defaultSort: 'updatedAt', defaultOrder: 'desc', defaultLimit: 50, maxLimit: 100, scopeKinds: ['tenant'], scopeValues: {}, expands: [] };
}
function screen(id, object, route, operation, component, nav = null) {
  return {
    id, object, kind: 'custom', title: id, subtitle: '', form: null, template: null,
    slots: [{ id: `${id}_slot`, region: 'main', component, kind: 'custom', label: component, metadata: {} }],
    metadata: { route, operation }, route, operation, allowed: true, reason: 'allowed', navigation: nav,
  };
}
function makeProjection() {
  const objects = {};
  for (const [name, call] of Object.entries(GOVERNANCE_DATA_CALLS)) {
    objects[name] = {
      id: name, label: name, fields: { id: field('id'), name: field('name'), title: field('title'), status: field('status') }, access: {},
      methods: { [name]: method(name, call.verb, '/api' + call.path, call.verb === 'GET' ? queryContract() : null) }, actions: [],
    };
  }
  const ensureObject = (id, methods) => {
    objects[id] = { id, label: id, fields: { id: field('id'), name: field('name'), title: field('title'), status: field('status') }, access: {}, methods, actions: [] };
  };
  ensureObject('app:governance:lifecycle', { read: method('read', 'GET', '/api/governance/lifecycle') });
  ensureObject('app:governance:compliance', { read: method('read', 'GET', '/api/governance/compliance') });
  ensureObject('app:governance:service_dossier', { list: method('list', 'GET', '/api/governance/compliance/services', queryContract()), read: method('read', 'GET', '/api/governance/compliance/services/{id}') });
  ensureObject('app:governance:audit_ledger', { read: method('read', 'GET', '/api/governance/audit', queryContract()) });
  ensureObject('app:governance:privacy_request', { list: method('list', 'GET', '/api/governance/privacy/requests', queryContract()) });
  const screens = {
    'app:governance:screen.lifecycle': screen('app:governance:screen.lifecycle', 'app:governance:lifecycle', '/governance', 'read', 'governance-lifecycle', { group: 'governance', key: 'lifecycle', label: 'Lifecycle', icon: 'bi-archive', order: 10 }),
    'app:governance:screen.compliance': screen('app:governance:screen.compliance', 'app:governance:compliance', '/governance/compliance', 'read', 'governance-compliance', { group: 'governance', key: 'compliance', label: 'Compliance', icon: 'bi-clipboard2-check', order: 20 }),
    'app:governance:screen.services': screen('app:governance:screen.services', 'app:governance:service_dossier', '/governance/services', 'list', 'governance-service-dossiers', { group: 'governance', key: 'services', label: 'Services', icon: 'bi-diagram-3', order: 30 }),
    'app:governance:screen.service_dossier': screen('app:governance:screen.service_dossier', 'app:governance:service_dossier', '/governance/services/:id', 'read', 'governance-service-dossier'),
    'app:governance:screen.audit': screen('app:governance:screen.audit', 'app:governance:audit_ledger', '/governance/audit', 'read', 'governance-audit', { group: 'governance', key: 'audit', label: 'Audit & evidence', icon: 'bi-journal-text', order: 40 }),
    'app:governance:screen.privacy': screen('app:governance:screen.privacy', 'app:governance:privacy_request', '/governance/privacy', 'list', 'governance-privacy', { group: 'governance', key: 'privacy', label: 'Privacy & data rights', icon: 'bi-person-lock', order: 50 }),
  };
  return {
    schema: 'tiny-tickets-effective-access-v1', schemaVersion: 1, contextFingerprint: 'fp-gov', etag: 'etag-gov',
    actor: { id: 'usr_gov', kind: 'user', actorless: false, tenantId: 'ten_1', tenantSlug: 'northwind', teamIds: [], memberTeamIds: [], managerTeamIds: [], managedTeamIds: [], teamSubtreeIds: [], activeTeamId: null },
    context: { app: 'governance', workspaceId: null, workspaceType: null, objectType: null, objectId: null, screen: null, operation: null, activeTeamId: null, scope: {}, hasQuery: false, hasInput: false, fingerprint: 'fp-gov' },
    cache: { key: 'cache-gov', hit: false, epoch: 1, ttlSeconds: 60, dependencies: [], versions: {} },
    apps: {
      governance: {
        id: 'governance', label: 'Governance', brand: 'Governance', icon: 'bi-shield-check', enabled: true, schemaVersion: 1, modelVersion: '2026.12',
        landing: { screen: 'app:governance:screen.lifecycle', route: '/governance' },
        tree: [{ id: 'app:governance:lifecycle', label: 'Data lifecycle', icon: 'bi-archive', scope: 'tenant', children: [] }],
        navigation: [{ id: 'governance', label: 'Governance', labelKey: '', icon: 'bi-shield-check', links: [{ screen: 'app:governance:screen.lifecycle', key: 'lifecycle', route: '/governance', href: '#/governance', label: 'Lifecycle', labelKey: '', icon: 'bi-archive' }] }],
        objects,
        screens,
      },
    },
    routes: {},
  };
}

const callRecords = [];
const originalCallAppMethod = dataSource.callAppMethod;
function minimalLifecycle() {
  return { policyRevision: 1, policies: [], ledger: [], drawerArchives: [], stage1Entries: [], stage2Entries: [], pendingDestruction: [], reviews: [], approvals: [], holds: [], releasedHolds: [], tombstones: [], counts: { active: {}, archived: {} }, storageProvider: {}, permissions: { canView: true, canManage: true, canApprove: true }, access: { read: true, manage: true, approve: true } };
}
function minimalCompliance() {
  return {
    frameworks: [], templates: [], settings: { enabledOptionalFrameworks: [] }, mappings: [], obligations: [], obligationCounts: {},
    assessments: { total: 0, items: [] }, myAssessments: [], reviewQueue: [], findings: { total: 0, items: [] }, schedules: [],
    schedulePresets: [], counts: { total: 0, draft: 0, submitted: 0, in_review: 0, changes_requested: 0, approved: 0, rejected: 0, expired: 0, withdrawn: 0, overdue: 0 },
    findingCounts: {}, serviceDossiers: { total: 0, services: [], exceptions: [] },
    permissions: { canView: true, canManage: true, canManageRisk: true, canRespond: true, canReview: true, canApprove: true, canAudit: true },
    access: { read: true, manage: true, manage_risk: true, respond: true, review: true, approve: true, audit: true },
  };
}
function dispatchGovernanceCall(args = {}) {
  callRecords.push(args);
  const verb = String(args.httpMethod || 'GET').toUpperCase();
  const path = String(args.path || '');
  if (verb === 'GET' && path === '/api/governance/lifecycle') return { data: minimalLifecycle() };
  if (verb === 'GET' && path === '/api/governance/compliance') return { data: minimalCompliance() };
  if (verb === 'GET' && path === '/api/governance/compliance/services') return { data: { total: 0, services: [], exceptions: [] } };
  if (verb === 'GET' && path === '/api/governance/compliance/services/ast_1') return { data: { id: 'ast_1', ciNumber: 'CI-001', name: 'Payments', criticality: 'high', environment: 'production', ownerName: 'Owner', frameworks: [], schedules: [], assessments: [], findings: [], evidence: [], obligations: [], access: { read: true, manage: true, review_pack: true }, permissions: { canManage: true }, summary: {} } };
  if (verb === 'GET' && path === '/api/governance/audit') return { data: { generatedAt: '2026-01-01T00:00:00Z', events: [], evidence: [], sources: [], exceptions: [], kpis: {}, retention: {}, filters: {}, counts: {}, access: { read: true, export: true }, permissions: { canView: true, canExport: true } } };
  if (verb === 'GET' && path === '/api/governance/privacy/requests') return { data: { items: [], total: 0, providers: [], policy: { responseTargetDays: 30, exportExpiryDays: 7 }, permissions: { canManage: true }, access: { manage: true } } };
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
    workspacePlugins: { available: { governance: { id: 'governance', label: 'Governance', brand: 'Governance', enabled: true, alwaysEnabled: true, railIcon: 'bi-shield-check', railShortLabel: 'GV', entryRoute: '/governance' } }, enabled: ['governance'], canManage: true },
    platform: { canAccessSetup: true },
    governance: { permissions: { canView: true, canManage: true, canApprove: true }, compliancePermissions: { canView: true, canManage: true, canRespond: true, canReview: true, canApprove: true, canAudit: true } },
    governanceFrameworks: [], governanceTemplates: [], governanceSubjectTypes: [], governanceIntervals: [], governanceFindingSeverities: [], governanceTreatmentOptions: [], governanceFindingStatuses: [], governanceReviewActions: [], governanceControlStatuses: [],
    governanceObligationRecurrences: [], governanceClockAnchors: [], governanceClockStages: [], governanceObligationEvidenceStatuses: [], governanceFollowUpStatuses: [], governanceServiceOptions: [], governanceEvidenceLinks: [], governanceRespondentUsers: [], governanceSubjectOptions: [], governanceAssessmentOptions: [], governanceHoldRecordOptions: [],
    governanceStage1NextActions: [], governanceStage2NextActions: [], governanceHoldObjectTypes: [], governanceLifecycleObjectTypes: [], governanceExpireModes: [], governanceLifecycleApprovalActions: [], governanceLifecycleEarlyActions: [],
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
  };
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC', brandColor: '#4f8cff' };
  store.state.user = { id: 'usr_gov', name: 'Greta Governance', email: 'gov@example.test', roles: ['app:governance:manager'], roleLabel: 'Governance Manager', assignments: [] };
  clearFrameworkSlots();
  registerGovernanceSlots();
  callRecords.length = 0;
  dataSource.getEffectiveAccess = async () => makeProjection();
  dataSource.callAppMethod = async (args) => dispatchGovernanceCall(args);
  router = new Router();
  runtime = createFrameworkRuntime({ router, dataSource });
});

afterEach(() => {
  dataSource.callAppMethod = originalCallAppMethod;
  delete dataSource.getEffectiveAccess;
  clearFrameworkSlots();
  clearGovernanceDataContext();
});

test('Governance framework slots mount lifecycle, compliance, services, dossier, audit and privacy screens through projected methods', async () => {
  for (const id of ['governance-lifecycle', 'governance-compliance', 'governance-service-dossiers', 'governance-service-dossier', 'governance-audit', 'governance-privacy']) {
    assert.equal(hasFrameworkSlot(id), true, `Governance slot registered: ${id}`);
  }
  await runtime.bootstrap(router);
  await navigate('/governance');
  assert.ok(document.querySelector('[data-framework-shell][data-framework-app="governance"]'));
  assert.ok(document.querySelector('[data-framework-nav="lifecycle"]'));
  await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => document.querySelector('[data-framework-governance-sidebar] [data-governance-sidebar]'));
  assert.ok(callRecords.some((call) => call.path === '/api/governance/lifecycle' && call.httpMethod === 'GET'));

  callRecords.length = 0;
  await navigate('/governance/compliance');
  await waitFor(() => document.querySelector('[data-page-body]'));
  assert.ok(callRecords.some((call) => call.path === '/api/governance/compliance' && call.httpMethod === 'GET'));

  callRecords.length = 0;
  await navigate('/governance/services');
  await waitFor(() => document.querySelector('[data-page-body]'));
  assert.ok(callRecords.some((call) => call.path === '/api/governance/compliance/services' && call.httpMethod === 'GET'));

  callRecords.length = 0;
  await navigate('/governance/services/ast_1');
  await waitFor(() => document.querySelector('[data-page-body]'));
  assert.ok(callRecords.some((call) => call.path === '/api/governance/compliance/services/ast_1' && call.httpMethod === 'GET'));

  callRecords.length = 0;
  await navigate('/governance/audit');
  await waitFor(() => document.querySelector('[data-page-body]'));
  assert.ok(callRecords.some((call) => call.path === '/api/governance/audit' && call.httpMethod === 'GET'));

  callRecords.length = 0;
  await navigate('/governance/privacy');
  await waitFor(() => document.querySelector('[data-page-body]'));
  assert.ok(callRecords.some((call) => call.path === '/api/governance/privacy/requests' && call.httpMethod === 'GET'));
});

test('Governance projected data adapter maps upload FormData, download flags and legacy dataSource methods are removed', async () => {
  assert.equal(typeof dataSource.getGovernanceLifecycle, 'undefined');
  assert.equal(typeof dataSource.listPrivacyRequests, 'undefined');
  assert.equal(typeof dataSource.downloadPrivacyExport, 'undefined');
  assert.equal(typeof dataSource.getPrivacyRequestOptions, 'function', 'public privacy trust-centre method remains');
  const objects = {};
  for (const [name, call] of Object.entries(GOVERNANCE_DATA_CALLS)) {
    objects[name] = { id: name, methods: { [name]: { operation: name, httpMethod: call.verb, path: '/api' + call.path } } };
  }
  const calls = [];
  setGovernanceDataContext({
    methodClient: {
      projection: { apps: { governance: { objects } } },
      invoke: async (appId, objectId, operation, options = {}) => { calls.push({ appId, objectId, operation, options }); return { data: { ok: true } }; },
    },
  });
  const file = new File(['evidence'], 'evidence.txt', { type: 'text/plain' });
  await governanceDataSource.uploadGovernanceAssessmentEvidence('gas_1', file, 'Assessment evidence');
  await governanceDataSource.downloadGovernanceAuditExport({ format: 'csv', entity: 'events' });
  await governanceDataSource.downloadGovernanceManagementReviewPack('ast_1');
  await governanceDataSource.downloadPrivacyExport('prv_1');
  assert.equal(calls[0].operation, 'uploadGovernanceAssessmentEvidence');
  assert.equal(calls[0].options.body instanceof FormData, true);
  assert.equal(calls[0].options.body.get('title'), 'Assessment evidence');
  assert.equal(calls[0].options.body.get('file').name, 'evidence.txt');
  assert.equal(calls[1].operation, 'downloadGovernanceAuditExport');
  assert.equal(calls[1].options.download, true);
  assert.deepEqual(calls[1].options.query, { format: 'csv', entity: 'events' });
  assert.equal(calls[2].operation, 'downloadGovernanceManagementReviewPack');
  assert.equal(calls[2].options.download, true);
  assert.deepEqual(calls[2].options.params, { id: 'ast_1' });
  assert.equal(calls[3].operation, 'downloadPrivacyExport');
  assert.equal(calls[3].options.download, true);
  assert.deepEqual(calls[3].options.params, { id: 'prv_1' });
});
