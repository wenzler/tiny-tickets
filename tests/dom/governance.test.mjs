import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { GOVERNANCE_DATA_CALLS, setGovernanceDataContext, clearGovernanceDataContext } = await import('../../public/assets/js/ui/governance/data.js');
const { renderGovernancePage } = await import('../../public/assets/js/ui/governance/lifecycle.js');
const { renderGovernanceCompliancePage } = await import('../../public/assets/js/ui/governance/compliance.js');
const { renderGovernanceServiceDossiersPage, renderGovernanceServiceDossierPage } = await import('../../public/assets/js/ui/governance/service-dossier.js');
const { renderGovernanceAuditPage } = await import('../../public/assets/js/ui/governance/audit.js');
const { renderForbiddenPage } = await import('../../public/assets/js/pages/not-found.js');
const policyForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_lifecycle_policy.json', import.meta.url), 'utf8'));
const approvalForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_lifecycle_approval.json', import.meta.url), 'utf8'));
const decisionForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_lifecycle_decision.json', import.meta.url), 'utf8'));
const obligationForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_obligation.json', import.meta.url), 'utf8'));
const obligationEvidenceForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_obligation_evidence.json', import.meta.url), 'utf8'));
const findingAcceptanceForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_finding_acceptance.json', import.meta.url), 'utf8'));
const assessmentCreateForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_assessment_create.json', import.meta.url), 'utf8'));
const findingForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_finding.json', import.meta.url), 'utf8'));
const schedulePresetForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_schedule_preset.json', import.meta.url), 'utf8'));

const originalMethods = {};
function directGovernanceApi() {
  const objects = {};
  for (const [name, call] of Object.entries(GOVERNANCE_DATA_CALLS)) {
    objects[name] = { id: name, methods: { [name]: { operation: name, httpMethod: call.verb, path: '/api' + call.path } } };
  }
  return {
    methodClient: {
      projection: { apps: { governance: { objects } } },
      invoke: async (_appId, _objectId, operation, options = {}) => {
        const call = GOVERNANCE_DATA_CALLS[operation];
        if (!call) throw new Error('Unknown Governance projected method: ' + operation);
        const body = options.body;
        const isForm = typeof FormData !== 'undefined' && body instanceof FormData;
        const args = [];
        for (const arg of call.args || []) {
          if (arg === 'params') args.push(options.query || {});
          else if (arg === 'payload') args.push(body === undefined ? {} : body);
          else if (arg === 'answers') args.push(body?.answers || {});
          else if (arg === 'file') args.push(isForm ? body.get('file') : body?.file);
          else if (arg === 'title') args.push(isForm ? (body.get('title') || '') : (body?.title || ''));
          else args.push(options.params?.[arg] ?? '');
        }
        const impl = dataSource[operation];
        if (typeof impl !== 'function') throw new Error('Missing Governance test data-source stub: ' + operation);
        return { data: await impl(...args) };
      },
    },
  };
}
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

async function chooseAutocomplete(root, value) {
  const input = root.querySelector('[data-autocomplete-input]');
  assert.ok(input, 'autocomplete visible input exists');
  input.focus();
  input.value = '';
  input.dispatchEvent(new Event('input', { bubbles: true }));
  const option = await waitFor(() => root.querySelector(`[data-autocomplete-option-value="${value}"]`));
  option.click();
  assert.equal(root.querySelector('[data-autocomplete-value]').value, value);
  assert.equal(root.querySelector('[data-autocomplete-input]').getAttribute('aria-expanded'), 'false');
}

function baseMeta() {
  return {
    app: { name: 'Tiny Tickets', version: '1.6.0' },
    workspacePlugins: {
      available: {
        governance: {
          id: 'governance', label: 'Governance', brand: 'Governance', enabled: true, alwaysEnabled: true,
          railIcon: 'bi-shield-check', railShortLabel: 'GV', entryRoute: '/governance', sidebarNote: 'Records and data lifecycle governance',
        },
      },
      enabled: ['governance'], canManage: true,
    },
    governance: { permissions: { canView: true, canManage: true, canApprove: true }, compliancePermissions: { canView: true, canManage: true, canRespond: true, canReview: true, canApprove: true, canAudit: true } },
    governanceFrameworks: [
      { id: 'gdpr', label: 'GDPR & ePrivacy (2016/679 + ePrivacy)' },
      { id: 'iso27001', label: 'ISO/IEC 27001:2013 (2013)' },
      { id: 'iso27001_2022', label: 'ISO/IEC 27001:2022 (2022)' },
      { id: 'nis2', label: 'NIS2 readiness (2022/2555)' },
    ],
    governanceTemplates: [], governanceSubjectTypes: [
      { id: 'service', label: 'Service' }, { id: 'tenant', label: 'Tenant' },
      { id: 'asset', label: 'Configuration item' }, { id: 'application', label: 'Application' },
      { id: 'customer', label: 'Customer organisation' }, { id: 'contract', label: 'Contract' },
      { id: 'supplier', label: 'Supplier' }, { id: 'project', label: 'Project' },
      { id: 'practice', label: 'Practice / process' }, { id: 'custom', label: 'Custom subject' },
    ], governanceIntervals: [], governanceFindingSeverities: [], governanceTreatmentOptions: [], governanceFindingStatuses: [{ id: 'open', label: 'Open' }, { id: 'in_treatment', label: 'In treatment' }, { id: 'pending_board_approval', label: 'Pending board approval' }, { id: 'accepted', label: 'Accepted' }, { id: 'closed', label: 'Closed' }], governanceReviewActions: [], governanceControlStatuses: [],
    governanceRespondentUsers: [{ id: 'usr_1', name: 'Demo Service Owner', email: 'owner@example.test' }, { id: 'usr_gov', name: 'Greta Governance', email: 'gov@example.test' }, { id: 'usr_2', name: 'Other Service Owner', email: 'other@example.test' }],
    governanceSubjectOptions: [
      { id: 'ast_1', label: 'CI-001 - Payments & Payroll', subjectType: 'service', ownerId: 'usr_1' },
      { id: 'ast_1', label: 'CI-001 - Payments & Payroll', subjectType: 'asset', ownerId: 'usr_1' },
      { id: 'ast_2', label: 'CI-002 - Service Portal', subjectType: 'service', ownerId: 'usr_2' },
      { id: 'ast_3', label: 'APP-003 - Billing App', subjectType: 'application', ownerId: 'usr_1' },
      { id: 'cust_1', label: 'Acme Ltd - ACME', subjectType: 'customer', ownerId: 'usr_1' },
      { id: 'con_1', label: 'CON-1 - Support contract', subjectType: 'contract', ownerId: 'usr_1' },
      { id: 'prj_1', label: 'PRJ - Portal project', subjectType: 'project', ownerId: 'usr_2' },
      { id: 'Microsoft', label: 'Microsoft', subjectType: 'supplier' },
    ],
    governanceAssessmentOptions: [
      { id: 'gas_1', reference: 'GAS-1', title: 'Annual ITIL 4 review', status: 'approved' },
      { id: 'gas_2', reference: 'GAS-2', title: 'Quarterly pre-PIA screening', status: 'draft' },
    ],
    governanceHoldRecordOptions: [
      { id: 'tkt_archived_1', label: 'Incidents - INC-100 Archived ticket', objectType: 'tickets' },
      { id: 'prj_1', label: 'Scope Crepe projects - AG - Archived project', objectType: 'projects' },
    ],
    governanceObligationRecurrences: [
      { id: 'ongoing', label: 'Ongoing' }, { id: 'event', label: 'Event-driven' }, { id: 'monthly', label: 'Monthly' },
      { id: 'quarterly', label: 'Quarterly' }, { id: 'annual', label: 'Annual' },
      { id: 'annual / change', label: 'Annual and on change' }, { id: 'event / annual', label: 'Event-driven and annual' },
      { id: 'per processing / change', label: 'Per processing activity / change' },
    ],
    governanceClockAnchors: [{ id: 'awareness', label: 'Awareness / detection' }, { id: 'confirmation', label: 'Internal confirmation' }],
    governanceClockStages: [{ id: 'early_warning', label: 'Early warning' }, { id: 'incident_notification', label: 'Incident notification' }, { id: 'final_report', label: 'Final report' }, { id: 'supervisory_authority', label: 'Supervisory authority notification' }, { id: 'custom', label: 'Custom' }],
    governanceServiceOptions: [{ id: 'ast_1', label: 'CI-001 - Payments & Payroll' }, { id: 'ast_2', label: 'CI-002 - Service Portal' }],
    governanceEvidenceLinks: [{ id: 'node_ev', label: 'Governance evidence page', link: '#/drawer/drawers/drw_gov/pages/node_ev' }],
    governanceQuestionTypes: ['boolean', 'single_select', 'multi_select', 'text', 'textarea', 'rich_text', 'date', 'number', 'rating', 'risk', 'control_status', 'owner', 'service', 'evidence_link', 'follow_up'].map((id) => ({ id, label: id.replace(/_/g, ' ') })),
    governanceTemplateTypes: [{ id: 'screening', label: 'Screening / threshold' }, { id: 'impact_assessment', label: 'Impact assessment' }, { id: 'risk_assessment', label: 'Risk assessment' }, { id: 'control_self_assessment', label: 'Control self-assessment' }],
    governanceFollowUpStatuses: [{ id: 'open', label: 'Open' }, { id: 'in_progress', label: 'In progress' }, { id: 'done', label: 'Done' }],
    governanceObligationEvidenceStatuses: [{ id: 'pending', label: 'Pending evidence' }, { id: 'in_progress', label: 'Evidence in progress' }, { id: 'provided', label: 'Evidence provided' }, { id: 'verified', label: 'Evidence verified' }, { id: 'rejected', label: 'Evidence rejected' }, { id: 'not_applicable', label: 'Not applicable' }],
    governanceSchedulePresets: [{ id: 'service_owner_yearly', label: 'Service-owner yearly compliance checklist', description: 'Yearly pre-PIA, CIA and ITIL review schedules.', templateIds: ['gdpr_pre_pia', 'gdpr_cia', 'itil4_governance_review'], scopeTypes: ['service'], interval: 'yearly', dueInDays: 30 }],
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
    governanceStage1NextActions: [
      { id: 'stage2', label: 'Move to long-term stage 2' },
      { id: 'expire', label: 'Expire after stage-1 retention' },
      { id: 'retain', label: 'Retain indefinitely in stage 1' },
      { id: 'review', label: 'Flag for governance review' },
      { id: 'anonymize', label: 'Anonymise in place' },
    ],
    governanceStage2NextActions: [
      { id: 'retain', label: 'Retain in long-term storage' },
      { id: 'expire', label: 'Expire after stage-2 retention' },
      { id: 'review', label: 'Flag for governance review' },
      { id: 'anonymize', label: 'Anonymise in place' },
    ],
    governanceHoldObjectTypes: [
      { id: 'all', label: 'All record types' },
      { id: 'tickets', label: 'Incidents' },
      { id: 'drawers', label: 'Doc Drawer spaces' },
      { id: 'projects', label: 'Scope Crepe projects' },
    ],
    governanceLifecycleObjectTypes: [
      { id: 'tickets', label: 'Incidents' },
      { id: 'projects', label: 'Scope Crepe projects' },
    ],
    governanceExpireModes: [
      { id: 'purge', label: 'Purge package and leave ledger entry' },
      { id: 'tombstone', label: 'Tombstone (purge payload, keep minimal audit record)' },
      { id: 'anonymize', label: 'Anonymise payload and retain anonymised record' },
    ],
    governanceLifecycleApprovalActions: [
      { id: 'early_expire', label: 'Early expire archive entry' },
      { id: 'early_anonymise', label: 'Early anonymise archive entry' },
      { id: 'hold_release', label: 'Release legal hold (four-eyes)' },
    ],
    governanceLifecycleEarlyActions: [
      { id: 'early_expire', label: 'Early expire archive entry' },
      { id: 'early_anonymise', label: 'Early anonymise archive entry' },
    ],
  };
}

function lifecyclePayload(overrides = {}) {
  return {
    policyRevision: 3,
    policies: [
      { objectType: 'tickets', label: 'Incidents', description: 'Closed incidents archive.', enabled: true, ageDays: 90, stage1RetainDays: 365, stage1Next: 'stage2', stage2RetainDays: 1825, stage2Next: 'retain', expireMode: 'purge', provider: 'records' },
      { objectType: 'changes', label: 'Changes', description: 'Closed changes archive.', enabled: true, ageDays: 90, stage1RetainDays: 365, stage1Next: 'stage2', stage2RetainDays: 1825, stage2Next: 'retain', expireMode: 'purge', provider: 'records' },
      { objectType: 'problems', label: 'Problems', description: 'Closed problems archive.', enabled: true, ageDays: 90, stage1RetainDays: 365, stage1Next: 'stage2', stage2RetainDays: 1825, stage2Next: 'retain', expireMode: 'purge', provider: 'records' },
      { objectType: 'service_requests', label: 'Service requests', description: 'Closed requests archive.', enabled: true, ageDays: 90, stage1RetainDays: 365, stage1Next: 'stage2', stage2RetainDays: 1825, stage2Next: 'retain', expireMode: 'purge', provider: 'records' },
      { objectType: 'drawers', label: 'Doc Drawer spaces', description: 'Archived drawers package into near-line.', enabled: true, ageDays: 90, stage1RetainDays: 365, stage1Next: 'stage2', stage2RetainDays: 1825, stage2Next: 'retain', expireMode: 'purge', provider: 'doc_drawer' },
    ],
    ledger: [
      { id: 'glg_1', at: '2026-02-10T10:00:00Z', action: 'archive', objectType: 'tickets', actorName: 'Greta Governance', details: { ageDays: 90, moved: 2 } },
      { id: 'glg_2', at: '2026-02-10T11:00:00Z', action: 'policy_updated', objectType: 'drawers', actorName: 'Greta Governance', details: { ageDays: 120, enabled: true } },
    ],
    drawerArchives: [
      { id: 'drw_old', drawerId: 'drw_old', key: 'OLD', name: 'Old service docs', archivedAt: '2026-01-15T09:00:00Z', archiveYear: '2026', archiveEntryId: 'darc_1', checksum: 'a'.repeat(64), counts: { pages: 3, files: 2, blobs: 2 } },
    ],
    stage2Entries: [
      { id: 'gle_1', objectType: 'tickets', objectId: 'tkt_1', label: 'INC-1', provider: 'local_cold_directory', storageKey: 'ten_a/pkg_1.json', checksum: 'b'.repeat(64), stage2EnteredAt: '2026-01-20T10:00:00Z' },
    ],
    holds: [
      { id: 'ahl_1', objectType: 'all', subjectEmail: 'hold@example.test', subjectName: 'Hold Subject', reason: 'Litigation hold', reference: 'CASE-7', createdAt: '2026-02-05T10:00:00Z', createdByName: 'Greta Governance' },
    ],
    tombstones: [],
    storageProvider: { id: 'local_cold_directory', label: 'Local cold archive directory' },
    counts: { active: { tickets: 12, changes: 3, problems: 1, service_requests: 4, drawers: 2 }, archived: { tickets: 5, changes: 2, problems: 1, service_requests: 1, drawers: 1, stage2: 1, tombstones: 0 } },
    permissions: { canView: true, canManage: true },
    ...overrides,
  };
}

function compliancePayload(overrides = {}) {
  return {
    frameworks: [
      { id: 'gdpr', label: 'GDPR & ePrivacy', version: '2016/679 + ePrivacy', category: 'privacy', optional: false, active: true, baselineNote: 'Primary privacy pack.', obligations: [{ id: 'o1', title: 'DSR workflow', reference: 'Art. 12-22', recurrence: 'event' }] },
      { id: 'iso27001', label: 'ISO/IEC 27001:2013', version: '2013', category: 'security', optional: false, active: true, baselineNote: 'Available baseline; 2022 future slot.', obligations: [] },
      { id: 'nis2', label: 'NIS2 readiness', version: '2022/2555', category: 'legal', optional: true, active: false, baselineNote: 'Optional pack.', obligations: [] },
    ],
    templates: [
      { id: 'gdpr_pre_pia', version: 1, frameworkId: 'gdpr', frameworkLabel: 'GDPR & ePrivacy', frameworkVersion: '2016/679 + ePrivacy', title: 'Pre-PIA / PTA screening', description: 'Screening', type: 'screening', questionCount: 5, defaultIntervalMonths: 12, builtIn: true, frameworkActive: true },
      { id: 'itil4_governance_review', version: 1, frameworkId: 'itil4', frameworkLabel: 'ITIL 4', frameworkVersion: '4', title: 'ITIL 4 governance review', description: 'Review', type: 'maturity_review', questionCount: 12, defaultIntervalMonths: 12, builtIn: true, frameworkActive: true },
    ],
    settings: { enabledOptionalFrameworks: [] },
    mappings: [{ id: 'm1', sourceFramework: 'gdpr', sourceRef: 'gdpr.dsr', sourceLabel: 'DSR workflow', targetFramework: 'iso27001', targetRef: 'A.9', targetLabel: 'Access control', relationship: 'supports', note: 'Shared identity/access evidence.' }],
    obligations: [],
    assessments: { total: 2, items: [
      { id: 'gas_1', reference: 'GAS-1', title: 'Annual ITIL 4 review', status: 'approved', frameworkId: 'itil4', frameworkLabel: 'ITIL 4', templateTitle: 'ITIL 4 governance review', templateVersion: 1, subject: { type: 'service', id: 'ast_1', name: 'Payments & Payroll' }, assignedToName: 'Demo Service Owner', dueAt: '2026-12-01T00:00:00Z', riskScore: 8, riskLevel: 'medium', overdue: false, evidence: { nodeId: 'node_1', manifestId: 'dman_1', verified: true, drawerLink: '/drawer/drawers/drw_gov' } },
      { id: 'gas_2', reference: 'GAS-2', title: 'Quarterly pre-PIA screening', status: 'draft', frameworkId: 'gdpr', frameworkLabel: 'GDPR & ePrivacy', templateTitle: 'Pre-PIA / PTA screening', templateVersion: 1, subject: { type: 'service', id: 'ast_1', name: 'Payments & Payroll' }, assignedToName: 'Demo Service Owner', dueAt: '2026-01-01T00:00:00Z', riskScore: null, overdue: true, evidence: {} },
    ] },
    myAssessments: [{ id: 'gas_2', reference: 'GAS-2', title: 'Quarterly pre-PIA screening', status: 'draft', overdue: true }],
    reviewQueue: [{ id: 'gas_1', reference: 'GAS-1', title: 'Annual ITIL 4 review', status: 'submitted' }],
    findings: { total: 1, items: [{ id: 'gof_1', reference: 'FND-1', title: 'Refresh DR evidence', status: 'open', severity: 'high', ownerId: 'usr_1', ownerName: 'Demo Service Owner', dueDate: '2026-01-10', overdue: true, riskScore: 20, subject: { name: 'Payments & Payroll' }, capabilities: { canEdit: true, canAccept: true, canCreateImprovement: true, canCreateTask: true }, access: { read: true, update: true, accept: true, create_improvement: true, create_task: true } }] },
    schedules: [{ id: 'gsc_1', title: 'Annual ITIL review', templateTitle: 'ITIL 4 governance review', subject: { name: 'Payments & Payroll' }, interval: 'yearly', nextDueAt: '2027-01-01T00:00:00Z', active: true, presetId: 'service_owner_yearly' }],
    schedulePresets: [{ id: 'service_owner_yearly', label: 'Service-owner yearly compliance checklist', description: 'Yearly pre-PIA, CIA and ITIL review schedules.', templateIds: ['gdpr_pre_pia', 'gdpr_cia', 'itil4_governance_review'], scopeTypes: ['service', 'application'], interval: 'yearly', dueInDays: 30 }],
    counts: { total: 2, draft: 1, submitted: 0, in_review: 0, changes_requested: 0, approved: 1, rejected: 0, expired: 0, withdrawn: 0, overdue: 1 },
    findingCounts: { open: 1, overdue: 1, pending_board: 0 },
    serviceDossiers: { total: 1, services: [{ id: 'ast_1', ciNumber: 'CI-001', name: 'Payments & Payroll', criticality: 'critical', environment: 'production', ownerName: 'Demo Service Owner', unowned: false, assessmentCount: 2, openAssessmentCount: 1, overdueAssessmentCount: 1, openFindingCount: 1, nextDueAt: '2026-01-01T00:00:00Z' }], exceptions: [] },
    permissions: { canView: true, canManage: true, canManageRisk: true, canRespond: true, canReview: true, canApprove: true, canAudit: true },
    ...overrides,
  };
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['app:governance:view', 'app:governance:manage'];
  store.state.user = { id: 'usr_gov', name: 'Greta Governance', email: 'gov@example.test', roles: ['app:governance:manager'], roleLabel: 'Governance Manager', assignments: [] };
  setGovernanceDataContext(directGovernanceApi());
});

afterEach(() => {
  clearGovernanceDataContext();
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('Governance legacy module/page shells and dataSource methods are removed; projected calls remain', async () => {
  assert.equal(fs.existsSync(new URL('../../public/assets/js/modules/governance.js', import.meta.url)), false, 'legacy Governance module descriptor deleted');
  for (const page of ['governance', 'governance-compliance', 'governance-service-dossier', 'governance-audit', 'privacy']) {
    assert.equal(fs.existsSync(new URL(`../../public/assets/js/pages/${page}.js`, import.meta.url)), false, `legacy page shell deleted: ${page}`);
  }
  const manifest = JSON.parse(fs.readFileSync(new URL('../../config/plugins.json', import.meta.url), 'utf8')).apps.find((app) => app.id === 'governance');
  assert.ok(manifest, 'governance manifest present');
  assert.equal(Object.hasOwn(manifest, 'moduleIds'), false);
  assert.equal(Object.hasOwn(manifest, 'frontendModules'), false);
  assert.equal(Object.hasOwn(manifest.manifest, 'moduleIds'), false);
  assert.equal(Object.hasOwn(manifest.manifest, 'frontendModules'), false);
  assert.equal(fs.existsSync(new URL('../../public/assets/js/modules/index.js', import.meta.url)), false, 'legacy frontend module registry deleted');
  assert.equal(fs.existsSync(new URL('../../public/assets/js/ui/plugin-sidebar.js', import.meta.url)), false, 'legacy plugin sidebar deleted');
  for (const name of ['getGovernanceLifecycle', 'updateGovernanceLifecyclePolicy', 'runGovernanceLifecycle', 'restoreGovernanceDrawer', 'restoreGovernanceStage1', 'restoreGovernanceStage2', 'requestGovernanceLifecycleApproval', 'decideGovernanceLifecycleApproval', 'createGovernanceHold', 'releaseGovernanceHold', 'getGovernanceCompliance', 'listGovernanceObligations', 'createGovernanceObligation', 'updateGovernanceObligation', 'deleteGovernanceObligation', 'getGovernanceObligationClocks', 'migrateGovernanceAssessment2022', 'createGovernanceAssessment', 'submitGovernanceAssessment', 'reviewGovernanceAssessment', 'createGovernanceFinding', 'createGovernanceSchedule', 'getGovernanceServiceDossier', 'acknowledgeGovernanceObligation', 'getGovernanceManagementReviewPack', 'downloadGovernanceManagementReviewPack', 'createGovernanceComplianceTemplate', 'createGovernanceComplianceTemplateVersion', 'getGovernanceAuditLedger', 'downloadGovernanceAuditExport', 'listPrivacyRequests', 'downloadPrivacyExport']) {
    assert.equal(typeof dataSource[name], 'undefined', `legacy dataSource.${name} removed`);
    assert.ok(GOVERNANCE_DATA_CALLS[name], `projected Governance data call exists for ${name}`);
  }
  assert.equal(typeof dataSource.getPrivacyRequestOptions, 'function', 'public privacy trust-centre data method remains');
  assert.equal(typeof renderGovernancePage, 'function');
});

test('Governance page renders lifecycle policies, near-line drawer archives and ledger', async () => {
  stubDataSource({ getGovernanceLifecycle: async () => lifecyclePayload() });
  await renderGovernancePage({ path: '/governance', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-lifecycle-policy="drawers"]'));
  assert.match(document.body.textContent, /Governance/);
  assert.ok(document.querySelector('[data-governance-sidebar] a[href="#/governance"]'));
  assert.match(body.querySelector('[data-lifecycle-policy="drawers"]').textContent, /Doc Drawer spaces/);
  assert.match(body.querySelector('[data-lifecycle-policy="drawers"]').textContent, /After 90 days/);
  const lifecycleCardIds = [
    'governance-policies-title', 'governance-stage1-entries-title', 'governance-drawer-archives-title',
    'governance-pending-destruction-title', 'governance-stage2-title', 'governance-reviews-title',
    'governance-approvals-title', 'governance-holds-title', 'governance-ledger-title',
  ];
  for (const cardId of lifecycleCardIds) {
    const card = body.querySelector(`[aria-labelledby="${cardId}"]`);
    assert.ok(card, `governance card ${cardId} exists`);
    assert.ok(card.classList.contains('tt-table-card'), `governance card ${cardId} clips rounded corners`);
    assert.equal(card.querySelector('.tt-card-body-flush'), null, `governance card ${cardId} keeps table padding`);
    assert.ok(card.querySelector('.tt-card-body .table-responsive table'));
  }
  const archiveRow = body.querySelector('[data-governance-drawer-archive="drw_old"]');
  assert.ok(archiveRow);
  assert.match(archiveRow.textContent, /OLD/);
  assert.match(archiveRow.textContent, /Old service docs/);
  assert.match(archiveRow.textContent, /3 pages/);
  assert.ok(archiveRow.querySelector('[data-governance-action="restore-drawer"][data-drawer-id="drw_old"]'));
  assert.ok(body.querySelector('[data-governance-stage2-entry="gle_1"]'));
  assert.ok(body.querySelector('[data-governance-action="restore-stage2"][data-entry-id="gle_1"]'));
  assert.ok(body.querySelector('[data-governance-hold="ahl_1"]'));
  assert.ok(body.querySelector('[data-governance-action="release-hold"][data-hold-id="ahl_1"]'));
  assert.ok(document.querySelector('[data-page-actions] [data-governance-action="create-hold"]'));
  assert.ok(body.querySelector('[data-governance-ledger-entry="glg_1"]'));
  assert.match(body.querySelector('[data-governance-ledger-entry="glg_1"]').textContent, /Archived/);
  assert.ok(document.querySelector('[data-page-actions] [data-governance-action="dry-run"]'));
  assert.ok(document.querySelector('[data-page-actions] [data-governance-action="run"]'));
});

test('Governance page edits retention policy, previews/runs archive and restores a near-line drawer', async () => {
  const updates = [];
  const runs = [];
  const restores = [];
  let current = lifecyclePayload();
  stubDataSource({
    getGovernanceLifecycle: async () => current,
    getForm: async (name) => { assert.equal(name, 'governance_lifecycle_policy'); return policyForm; },
    updateGovernanceLifecyclePolicy: async (objectType, payload) => {
      updates.push({ objectType, payload });
      current = lifecyclePayload();
      current.policies = current.policies.map((row) => row.objectType === objectType ? { ...row, ...payload } : row);
      return { policy: { objectType, ...payload }, policies: current.policies };
    },
    runGovernanceLifecycle: async (payload) => {
      runs.push(payload);
      return { dryRun: Boolean(payload.dryRun), moved: { tickets: 1, changes: 0, problems: 0, service_requests: 0, drawers: 1 }, archivedYears: ['2026'], drawerEntries: [{ drawerId: 'drw_old', key: 'OLD', name: 'Old service docs', archiveEntryId: 'darc_1', checksum: 'a'.repeat(64) }], errors: [] };
    },
    restoreGovernanceDrawer: async (id) => { restores.push(id); return { drawerId: id, key: 'OLD', name: 'Old service docs' }; },
  });
  await renderGovernancePage({ path: '/governance', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-lifecycle-policy="drawers"]'));

  // Edit policy through the data-driven form.
  body.querySelector('[data-governance-action="edit-policy"][data-object-type="drawers"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  const ageInput = modal.querySelector('input[name="ageDays"]');
  assert.ok(ageInput);
  ageInput.value = '120';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => updates.length === 1);
  assert.deepEqual(updates[0], { objectType: 'drawers', payload: { enabled: true, ageDays: 120, stage1RetainDays: 365, stage1Next: 'stage2', stage2RetainDays: 1825, stage2Next: 'retain', expireMode: 'purge' } });
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => body.querySelector('[data-lifecycle-policy="drawers"]').textContent.includes('After 120 days'));

  // Preview and real archive sweeps.
  document.querySelector('[data-page-actions] [data-governance-action="dry-run"]').click();
  await waitFor(() => runs.length === 1);
  assert.deepEqual(runs[0], { dryRun: true });
  await waitFor(() => body.textContent.includes('Archive preview'));
  document.querySelector('[data-page-actions] [data-governance-action="run"]').click();
  const runConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  runConfirm.click();
  await waitFor(() => runs.length === 2);
  assert.deepEqual(runs[1], { dryRun: false });
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => body.textContent.includes('Archive run completed'));

  // Restore a near-line drawer.
  body.querySelector('[data-governance-action="restore-drawer"][data-drawer-id="drw_old"]').click();
  const restoreConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  restoreConfirm.click();
  await waitFor(() => restores.length === 1);
  assert.deepEqual(restores, ['drw_old']);
});

test('Governance page restores stage-2 packages, creates and releases legal holds through data-driven forms', async () => {
  const holdFinal = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_archive_hold.json', import.meta.url), 'utf8'));
  const releaseForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/governance_hold_release.json', import.meta.url), 'utf8'));
  const stage2Restores = [];
  const holdCreates = [];
  const holdReleases = [];
  let current = lifecyclePayload();
  stubDataSource({
    getGovernanceLifecycle: async () => current,
    getForm: async (name) => {
      if (name === 'governance_archive_hold') return holdFinal;
      if (name === 'governance_hold_release') return releaseForm;
      return policyForm;
    },
    restoreGovernanceStage2: async (id) => {
      stage2Restores.push(id);
      current = lifecyclePayload({ stage2Entries: [] });
      return { entryId: id, label: 'INC-1', stage: 'stage1' };
    },
    createGovernanceHold: async (payload) => {
      holdCreates.push(payload);
      current = lifecyclePayload();
      current.holds = [...current.holds, { id: 'ahl_2', objectType: payload.objectType, subjectEmail: payload.subjectEmail, reason: payload.reason, reference: payload.reference, createdAt: '2026-02-06T10:00:00Z', createdByName: 'Greta Governance' }];
      return { hold: current.holds.at(-1), holds: current.holds };
    },
    releaseGovernanceHold: async (id, payload) => {
      holdReleases.push({ id, payload });
      current = lifecyclePayload({ holds: [] });
      return { hold: { id, releasedAt: '2026-02-07T10:00:00Z' }, holds: [] };
    },
  });
  await renderGovernancePage({ path: '/governance', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-governance-stage2-entry="gle_1"]'));

  // Restore stage-2 package to stage 1 with confirmation.
  body.querySelector('[data-governance-action="restore-stage2"][data-entry-id="gle_1"]').click();
  const restoreConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  restoreConfirm.click();
  await waitFor(() => stage2Restores.length === 1);
  assert.deepEqual(stage2Restores, ['gle_1']);

  // Create hold via data-driven form.
  document.querySelector('[data-page-actions] [data-governance-action="create-hold"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  const emailInput = modal.querySelector('input[name="subjectEmail"]');
  assert.ok(emailInput);
  const holdTypeSelect = modal.querySelector('.tt-field[data-field="objectType"] select');
  holdTypeSelect.value = 'tickets';
  holdTypeSelect.dispatchEvent(new Event('change', { bubbles: true }));
  const holdRecordField = modal.querySelector('.tt-field[data-field="objectId"]');
  assert.ok(holdRecordField.querySelector('[data-autocomplete]'), 'hold record uses searchable autocomplete');
  await chooseAutocomplete(holdRecordField, 'tkt_archived_1');
  assert.equal(holdRecordField.querySelector('[data-autocomplete-input]').value, 'Incidents - INC-100 Archived ticket');
  emailInput.value = 'new.hold@example.test';
  modal.querySelector('textarea[name="reason"]').value = 'Pending investigation';
  modal.querySelector('input[name="reference"]').value = 'CASE-8';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => holdCreates.length === 1);
  assert.deepEqual(holdCreates[0], { objectType: 'tickets', objectId: 'tkt_archived_1', subjectEmail: 'new.hold@example.test', subjectName: '', reason: 'Pending investigation', reference: 'CASE-8' });
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => body.querySelector('[data-governance-hold="ahl_2"]'));

  // Release hold with mandatory reason.
  body.querySelector('[data-governance-action="release-hold"][data-hold-id="ahl_2"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('textarea[name="reason"]').value = 'Investigation closed';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => holdReleases.length === 1);
  assert.deepEqual(holdReleases[0], { id: 'ahl_2', payload: { reason: 'Investigation closed' } });
});

test('Governance page renders cross-app stage-1 entries, pending destruction workflow, reviews and four-eyes approvals', async () => {
  const payload = lifecyclePayload({
    stage1Entries: [
      { id: 'prj_1', objectType: 'projects', objectId: 'prj_1', label: 'AG - Archived project', provider: 'scope_crepe', archivedAt: '2025-03-01T10:00:00Z', stage1EnteredAt: '2025-03-01T10:00:00Z', archiveYear: '2025', checksum: 'c'.repeat(64) },
      { id: 'drw_old', objectType: 'drawers', objectId: 'drw_old', label: 'OLD - Old service docs', provider: 'doc_drawer', archivedAt: '2026-01-15T09:00:00Z', stage1EnteredAt: '2026-01-15T09:00:00Z', archiveYear: '2026', checksum: 'd'.repeat(64) },
    ],
    stage2Entries: [
      { id: 'gle_1', objectType: 'tickets', objectId: 'tkt_1', label: 'INC-1', provider: 'local_cold_directory', storageKey: 'ten_a/pkg_1.json', checksum: 'b'.repeat(64), stage2EnteredAt: '2026-01-20T10:00:00Z', destructionStatus: 'retained' },
      { id: 'gle_2', objectType: 'projects', objectId: 'prj_2', label: 'AG - Retained project', provider: 'local_cold_directory', storageKey: 'ten_a/pkg_2.json', checksum: 'e'.repeat(64), stage2EnteredAt: '2024-01-20T10:00:00Z', destructionStatus: 'blocked', blockedByHolds: ['CASE-9'] },
    ],
    pendingDestruction: [
      { id: 'gle_2', objectType: 'projects', objectId: 'prj_2', label: 'AG - Retained project', provider: 'local_cold_directory', storageKey: 'ten_a/pkg_2.json', checksum: 'e'.repeat(64), stage2EnteredAt: '2024-01-20T10:00:00Z', destructionStatus: 'blocked', blockedByHolds: ['CASE-9'], pendingDestruction: true },
    ],
    reviews: [
      { id: 'glr_1', objectType: 'projects', objectId: 'prj_1', entryId: 'prj_1', stage: 'stage1', label: 'AG - Archived project', status: 'pending', requestedAt: '2026-02-01T10:00:00Z', requestedByName: 'Greta Governance' },
      { id: 'glr_0', objectType: 'tickets', objectId: 'tkt_9', entryId: 'tkt_9', stage: 'stage1', label: 'INC-9', status: 'resolved', resolution: 'restored_to_production', requestedAt: '2026-01-01T10:00:00Z', resolvedByName: 'Greta Governance' },
    ],
    approvals: [
      { id: 'gla_other', action: 'early_expire', objectType: 'projects', objectId: 'prj_2', entryId: 'gle_2', stage: 'stage2', mode: 'purge', overrideHold: true, label: 'AG - Retained project', reason: 'Dispose early', status: 'pending', requestedBy: 'usr_other', requestedByName: 'Other Manager', requestedAt: '2026-02-02T10:00:00Z' },
      { id: 'gla_self', action: 'early_anonymise', objectType: 'tickets', objectId: 'tkt_1', entryId: 'gle_1', stage: 'stage2', mode: 'anonymize', label: 'INC-1', reason: 'Self request', status: 'pending', requestedBy: 'usr_gov', requestedByName: 'Greta Governance', requestedAt: '2026-02-02T11:00:00Z' },
      { id: 'gla_done', action: 'hold_release', objectType: 'all', objectId: 'ahl_1', stage: 'hold', label: 'CASE-7', reason: 'Matter closed', status: 'approved', requestedBy: 'usr_other', requestedByName: 'Other Manager', requestedAt: '2026-02-01T09:00:00Z', approvedAt: '2026-02-01T12:00:00Z', approvedByName: 'Boris Board' },
    ],
    permissions: { canView: true, canManage: true, canApprove: true },
  });
  stubDataSource({ getGovernanceLifecycle: async () => payload });
  await renderGovernancePage({ path: '/governance', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-governance-stage1-entry="projects:prj_1"]'));

  const stage1Row = body.querySelector('[data-governance-stage1-entry="projects:prj_1"]');
  assert.match(stage1Row.textContent, /Scope Crepe projects/);
  assert.ok(stage1Row.querySelector('[data-governance-action="restore-stage1"][data-object-type="projects"][data-entry-id="prj_1"]'));
  assert.ok(stage1Row.querySelector('[data-governance-action="request-early-action"][data-stage="stage1"][data-object-type="projects"]'));
  assert.equal(body.querySelector('[data-governance-stage1-entry="drawers:drw_old"]'), null, 'drawers remain in the dedicated drawer archive section');

  const pendingRow = body.querySelector('[data-governance-pending-destruction="gle_2"]');
  assert.ok(pendingRow);
  assert.match(pendingRow.textContent, /Blocked by hold/);
  assert.match(pendingRow.textContent, /CASE-9/);
  assert.ok(pendingRow.querySelector('[data-governance-action="request-early-action"][data-stage="stage2"]'));

  const stage2Row = body.querySelector('[data-governance-stage2-entry="gle_2"]');
  assert.ok(stage2Row);
  assert.match(stage2Row.textContent, /Blocked by hold/);
  assert.ok(stage2Row.querySelector('[data-governance-action="request-early-action"][data-stage="stage2"][data-object-type="projects"][data-entry-id="gle_2"]'));
  assert.ok(stage2Row.querySelector('[data-governance-action="restore-stage2"][data-entry-id="gle_2"]'));

  assert.ok(body.querySelector('[data-governance-review="glr_1"]'));
  assert.match(body.querySelector('[data-governance-review="glr_1"]').textContent, /Review required/);
  assert.match(body.querySelector('[data-governance-review="glr_0"]').textContent, /Review resolved/);

  const otherApproval = body.querySelector('[data-governance-approval="gla_other"]');
  assert.ok(otherApproval);
  assert.ok(otherApproval.querySelector('[data-governance-action="approve-approval"][data-approval-id="gla_other"]'));
  assert.ok(otherApproval.querySelector('[data-governance-action="reject-approval"][data-approval-id="gla_other"]'));
  assert.match(otherApproval.textContent, /hold override/);
  const selfApproval = body.querySelector('[data-governance-approval="gla_self"]');
  assert.match(selfApproval.textContent, /Awaiting another approver/);
  assert.equal(selfApproval.querySelector('[data-governance-action="approve-approval"]'), null);
  assert.match(body.querySelector('[data-governance-approval="gla_done"]').textContent, /Approved/);
});

test('Governance page restores provider stage-1 entries and submits four-eyes lifecycle approval actions', async () => {
  const stage1Restores = [];
  const approvalRequests = [];
  const approvalDecisions = [];
  const blockedStage2 = { id: 'gle_2', objectType: 'projects', objectId: 'prj_2', label: 'AG - Retained project', provider: 'local_cold_directory', storageKey: 'ten_a/pkg_2.json', checksum: 'e'.repeat(64), stage2EnteredAt: '2024-01-20T10:00:00Z', destructionStatus: 'blocked', blockedByHolds: ['CASE-9'], pendingDestruction: true };
  let current = lifecyclePayload({
    stage1Entries: [
      { id: 'prj_1', objectType: 'projects', objectId: 'prj_1', label: 'AG - Archived project', provider: 'scope_crepe', archivedAt: '2025-03-01T10:00:00Z', stage1EnteredAt: '2025-03-01T10:00:00Z', archiveYear: '2025', checksum: 'c'.repeat(64) },
    ],
    stage2Entries: [blockedStage2],
    pendingDestruction: [blockedStage2],
    approvals: [
      { id: 'gla_other', action: 'early_expire', objectType: 'projects', objectId: 'prj_2', entryId: 'gle_2', stage: 'stage2', mode: 'purge', overrideHold: true, label: 'AG - Retained project', reason: 'Dispose early', status: 'pending', requestedBy: 'usr_other', requestedByName: 'Other Manager', requestedAt: '2026-02-02T10:00:00Z' },
    ],
    permissions: { canView: true, canManage: true, canApprove: true },
  });
  stubDataSource({
    getGovernanceLifecycle: async () => current,
    getForm: async (name) => {
      if (name === 'governance_lifecycle_approval') return approvalForm;
      if (name === 'governance_lifecycle_decision') return decisionForm;
      return policyForm;
    },
    restoreGovernanceStage1: async (objectType, id) => {
      stage1Restores.push({ objectType, id });
      current = lifecyclePayload({ stage1Entries: [], stage2Entries: [blockedStage2], pendingDestruction: [blockedStage2], approvals: current.approvals, permissions: { canView: true, canManage: true, canApprove: true } });
      return { objectType, objectId: id, label: 'AG - Archived project', dryRun: false };
    },
    requestGovernanceLifecycleApproval: async (payload) => {
      approvalRequests.push(payload);
      return { approval: { id: 'gla_new', ...payload, status: 'pending' }, approvals: current.approvals };
    },
    decideGovernanceLifecycleApproval: async (id, payload) => {
      approvalDecisions.push({ id, payload });
      return { approval: { id, status: 'approved' }, approvals: [] };
    },
  });
  await renderGovernancePage({ path: '/governance', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-governance-stage1-entry="projects:prj_1"]'));

  // Restore a non-drawer stage-1 provider entry with confirmation.
  body.querySelector('[data-governance-action="restore-stage1"][data-object-type="projects"][data-entry-id="prj_1"]').click();
  const restoreConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  restoreConfirm.click();
  await waitFor(() => stage1Restores.length === 1);
  assert.deepEqual(stage1Restores, [{ objectType: 'projects', id: 'prj_1' }]);
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => body.querySelector('[data-governance-stage1-entry="projects:prj_1"]') === null);

  // Request an early action with hold override through the data-driven approval form.
  body.querySelector('[data-governance-stage2-entry="gle_2"] [data-governance-action="request-early-action"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.ok(modal.querySelector('select[name="action"]'));
  assert.ok(modal.querySelector('select[name="mode"]'));
  modal.querySelector('select[name="action"]').value = 'early_expire';
  modal.querySelector('select[name="mode"]').value = 'tombstone';
  modal.querySelector('input[name="overrideHold"]').checked = true;
  modal.querySelector('textarea[name="reason"]').value = 'Approved disposal after matter close';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => approvalRequests.length === 1);
  assert.deepEqual(approvalRequests[0], {
    action: 'early_expire', mode: 'tombstone', overrideHold: true, reason: 'Approved disposal after matter close',
    objectType: 'projects', entryId: 'gle_2', objectId: 'prj_2', stage: 'stage2',
  });
  await waitFor(() => !document.querySelector('.modal.show'));

  // Approve another user's pending request through the decision form.
  current = lifecyclePayload({
    stage2Entries: [blockedStage2],
    pendingDestruction: [blockedStage2],
    approvals: [
      { id: 'gla_other', action: 'early_expire', objectType: 'projects', objectId: 'prj_2', entryId: 'gle_2', stage: 'stage2', mode: 'purge', overrideHold: true, label: 'AG - Retained project', reason: 'Dispose early', status: 'pending', requestedBy: 'usr_other', requestedByName: 'Other Manager', requestedAt: '2026-02-02T10:00:00Z' },
    ],
    permissions: { canView: true, canManage: true, canApprove: true },
  });
  document.querySelector('[data-governance-action="approve-approval"][data-approval-id="gla_other"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('textarea[name="note"]').value = 'Approved by second controller';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => approvalDecisions.length === 1);
  assert.deepEqual(approvalDecisions[0], { id: 'gla_other', payload: { decision: 'approve', note: 'Approved by second controller' } });
  await waitFor(() => !document.querySelector('.modal.show'));
});

test('Governance compliance page renders assessments, findings, schedules, frameworks, templates and service dossiers', async () => {
  const assessmentDetail = {
    id: 'gas_2', reference: 'GAS-2', title: 'Quarterly pre-PIA screening', status: 'draft', frameworkLabel: 'GDPR & ePrivacy', frameworkVersion: '2016/679', templateTitle: 'Pre-PIA / PTA screening', templateVersion: 1,
    subject: { type: 'service', id: 'ast_1', name: 'Payments & Payroll' }, dueAt: '2026-01-01T00:00:00Z', riskScore: null, answers: { activity_name: 'Payroll', screening_trigger: true },
    template: { sections: [{ id: 'context', title: 'Processing context', questions: [
      { id: 'activity_name', label: 'Processing activity', type: 'text', required: true },
      { id: 'screening_trigger', label: 'High-risk trigger?', type: 'boolean', required: true },
      { id: 'risk_residual', label: 'Residual risk', type: 'risk', required: true },
      { id: 'screening_notes', label: 'Notes', type: 'textarea', required: true },
    ] }] },
    evidence: { nodeId: 'node_2', drawerLink: '/drawer/drawers/drw_gov' }, events: [], findings: [], linkedAssessmentIds: [], capabilities: { canEdit: true, canSubmit: true, canWithdraw: true, canReview: false, canApprove: false, canExtend: true, canManageFindings: true },
  };
  const saves = [];
  const improvements = [];
  const tasks = [];
  stubDataSource({
    getGovernanceCompliance: async () => compliancePayload(),
    getGovernanceAssessment: async () => assessmentDetail,
    saveGovernanceAssessmentAnswers: async (id, answers) => { saves.push({ id, answers }); return assessmentDetail; },
    submitGovernanceAssessment: async () => ({ ...assessmentDetail, status: 'submitted', reference: 'GAS-2' }),
    createGovernanceFindingImprovement: async (id) => { improvements.push(id); return { finding: { id }, improvementAction: { id: 'imp_1' } }; },
    createGovernanceFindingTask: async (id) => { tasks.push(id); return { finding: { id }, task: { id: 'tsk_1' } }; },
    getForm: async () => policyForm,
  });
  await renderGovernanceCompliancePage({ path: '/governance/compliance', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-governance-assessment="gas_1"]'));
  assert.ok(document.querySelector('[data-governance-sidebar] a[href="#/governance/compliance"]'));
  assert.ok(body.querySelector('[data-governance-assessment="gas_1"]'));
  assert.ok(body.querySelector('[data-governance-assessment="gas_2"]').textContent.includes('Overdue'));
  assert.ok(body.querySelector('[data-governance-finding="gof_1"]'));
  assert.ok(body.querySelector('[data-governance-schedule="gsc_1"]'));
  assert.ok(body.querySelector('[data-governance-framework="nis2"]'));
  assert.ok(body.querySelector('[data-governance-mapping="m1"]'));
  assert.ok(body.querySelector('[data-governance-template="gdpr_pre_pia"]'));
  assert.ok(body.querySelector('[data-governance-compliance-action="finding-improvement"][data-id="gof_1"]'));
  assert.ok(body.querySelector('[data-governance-compliance-action="finding-task"][data-id="gof_1"]'));
  assert.ok(body.querySelector('[data-governance-service="ast_1"]'));
  for (const id of ['governance-assessments-table', 'governance-findings-table', 'governance-schedules-table', 'governance-dossiers-table', 'governance-obligations-table', 'governance-mappings-table', 'governance-templates-table']) {
    assert.ok(body.querySelector(`#${id}`)?.closest('.bootstrap-table'), `${id} uses Bootstrap Table`);
  }
  const frameworksSection = body.querySelector('[data-governance-framework="nis2"]')?.closest('section');
  const mappingsSection = body.querySelector('#governance-mappings-table')?.closest('section');
  assert.ok(frameworksSection && mappingsSection && frameworksSection !== mappingsSection, 'frameworks and cross-framework mappings render in separate cards');
  assert.ok(document.querySelector('[data-page-actions] [data-governance-compliance-action="new-assessment"]'));
  assert.ok(document.querySelector('[data-page-actions] [data-governance-compliance-action="new-schedule"]'));
  assert.ok(document.querySelector('[data-page-actions] [data-governance-compliance-action="apply-schedule-preset"]'));
  assert.ok(document.querySelector('[data-page-actions] [data-governance-compliance-action="run-schedules"]'));

  // Promote a finding to a linked continual improvement action.
  body.querySelector('[data-governance-compliance-action="finding-improvement"][data-id="gof_1"]').click();
  const improveConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  improveConfirm.click();
  await waitFor(() => improvements.length === 1);
  assert.deepEqual(improvements, ['gof_1']);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Create a remediation task under the governance finding parent.
  body.querySelector('[data-governance-compliance-action="finding-task"][data-id="gof_1"]').click();
  const taskConfirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  taskConfirm.click();
  await waitFor(() => tasks.length === 1);
  assert.deepEqual(tasks, ['gof_1']);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Open assessment detail and save draft answers through the dynamic question form.
  body.querySelector('[data-governance-compliance-action="open-assessment"][data-id="gas_2"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('[data-governance-assessment-detail="gas_2"]'));
  assert.equal(modal.querySelector('input[data-answer="activity_name"]').value, 'Payroll');
  assert.equal(modal.querySelector('input[data-answer="screening_trigger"]').checked, true);
  modal.querySelector('input[data-answer-risk="risk_residual"][data-risk-part="likelihood"]').value = '4';
  modal.querySelector('input[data-answer-risk="risk_residual"][data-risk-part="impact"]').value = '5';
  modal.querySelector('textarea[data-answer="screening_notes"]').value = 'Updated notes';
  modal.querySelector('[data-governance-compliance-action="save-answers"]').click();
  await waitFor(() => saves.length === 1);
  assert.deepEqual(saves[0], { id: 'gas_2', answers: { activity_name: 'Payroll', screening_trigger: true, screening_notes: 'Updated notes', risk_residual: { likelihood: 4, impact: 5 } } });
});

test('Governance service dossiers list uses a searchable Bootstrap Table', async () => {
  stubDataSource({
    getGovernanceServiceDossiers: async () => ({
      services: [{
        id: 'ast_1', name: 'Payments & Payroll', ciNumber: 'CI-001', criticality: 'critical', environment: 'production',
        ownerName: 'Demo Service Owner', unowned: false, ownerChanged: false,
        assessmentCount: 2, openAssessmentCount: 1, overdueAssessmentCount: 0, openFindingCount: 1,
        maxRiskScore: 8, nextDueAt: '2027-01-01T00:00:00Z',
      }],
      exceptions: [],
    }),
  });
  await renderGovernanceServiceDossiersPage({ path: '/governance/services', params: {}, query: {}, isCurrent: () => true });
  const row = await waitFor(() => document.querySelector('[data-governance-service-row="ast_1"]'));
  assert.ok(document.querySelector('#governance-services-table')?.closest('.bootstrap-table'));
  assert.match(row.textContent, /Payments & Payroll[\s\S]*Demo Service Owner/);
  assert.ok(row.querySelector('[data-governance-open-service="ast_1"]'));
});

test('Governance service dossier page renders live ownership, obligations, assessments, evidence and history', async () => {
  const dossier = {
    service: { id: 'ast_1', ciNumber: 'CI-001', name: 'Payments & Payroll', ownerId: 'usr_1', ownerName: 'Demo Service Owner', unowned: false, criticality: 'critical', environment: 'production' },
    operations: { openIncidents: 2, activeChanges: 1, openProblems: 0, openRequests: 3, publishedKnowledge: 4, vulnerabilities: { total: 2 }, satisfaction: {} },
    frameworks: [{ id: 'gdpr', label: 'GDPR & ePrivacy', version: '2016/679 + ePrivacy', obligations: [{ id: 'o1', title: 'DSR workflow', reference: 'Art. 12-22', recurrence: 'event', regulator: 'EU supervisory authority', evidenceOwnerName: 'Demo Service Owner', evidence: 'DSR queue export', notificationClocks: [{ id: 'clk_72', label: 'Notify authority', hours: 72, recipient: 'Supervisory authority' }] }], baselineNote: 'Primary pack.' }],
    assessments: [{ id: 'gas_1', reference: 'GAS-1', title: 'Annual review', frameworkLabel: 'ITIL 4', templateTitle: 'ITIL 4 governance review', templateVersion: 1, status: 'approved', dueAt: '2026-12-01T00:00:00Z', riskScore: 8, riskLevel: 'medium', overdue: false, evidence: { manifestId: 'dman_1' } }],
    findings: [{ id: 'gof_1', reference: 'FND-1', title: 'Refresh DR evidence', status: 'open', ownerName: 'Demo Service Owner', dueDate: '2026-01-10', overdue: true, riskScore: 20 }],
    schedules: [
      { id: 'gsc_1', title: 'Service-owner yearly compliance checklist - Pre-PIA', templateTitle: 'Pre-PIA / PTA screening', interval: 'yearly', nextDueAt: '2027-01-01T00:00:00Z', active: true, presetId: 'service_owner_yearly', nextScheduleAt: '2027-01-01T00:00:00Z' },
      { id: 'gsc_2', title: 'Service-owner yearly compliance checklist - CIA', templateTitle: 'CIA impact classification', interval: 'yearly', nextDueAt: '2027-01-01T00:00:00Z', active: true, presetId: 'service_owner_yearly' },
    ],
    nextScheduleAt: '2027-01-01T00:00:00Z',
    evidence: [{ assessmentId: 'gas_1', reference: 'GAS-1', status: 'approved', manifestId: 'dman_1', verified: true }],
    exceptions: [{ type: 'overdue_findings', message: '1 overdue finding(s).' }],
    history: [{ at: '2026-02-01T10:00:00Z', byName: 'Demo Governance Reviewer', type: 'approved', summary: 'Assessment approved', reference: 'GAS-1' }],
    permissions: { canView: true, canManage: true, canRespond: true, canReview: true, canApprove: true, canAudit: true },
  };
  const packDownloads = [];
  const presetApplies = [];
  stubDataSource({
    getGovernanceServiceDossier: async () => dossier,
    getForm: async (name) => (name === 'governance_schedule_preset' ? schedulePresetForm : policyForm),
    applyGovernanceSchedulePreset: async (presetId, payload) => { presetApplies.push({ presetId, payload }); return null; },
    downloadGovernanceManagementReviewPack: async (id) => { packDownloads.push(id); return { blob: new Blob(['%PDF-1.4 review pack']), filename: 'management-review-pack-CI-001.pdf' }; },
  });
  await renderGovernanceServiceDossierPage({ path: '/governance/services/ast_1', params: { id: 'ast_1' }, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-governance-dossier-assessment="gas_1"]'));
  for (const id of ['governance-dossier-frameworks-table', 'governance-dossier-schedules-table', 'governance-dossier-assessments-table', 'governance-dossier-findings-table', 'governance-dossier-evidence-table']) {
    assert.ok(body.querySelector(`#${id}`)?.closest('.bootstrap-table'), `${id} uses Bootstrap Table`);
  }
  assert.ok(body.querySelector('[data-governance-dossier-framework="gdpr"]').textContent.includes('DSR workflow'));
  assert.match(body.querySelector('[data-governance-dossier-obligation="o1"]').textContent, /EU supervisory authority/);
  assert.match(body.querySelector('[data-governance-dossier-obligation="o1"]').textContent, /Demo Service Owner/);
  assert.match(body.querySelector('[data-governance-dossier-obligation="o1"] [data-governance-dossier-clock="clk_72"]').textContent, /Notify authority - 72h/);
  assert.ok(body.querySelector('[data-governance-dossier-schedule="gsc_1"]').textContent.includes('Pre-PIA'));
  assert.ok(document.querySelector('[data-page-actions] [data-governance-dossier-action="apply-preset"]'));
  assert.ok(body.querySelector('[data-governance-dossier-evidence="dman_1"]'));
  assert.match(body.textContent, /1 overdue finding/);
  assert.match(body.textContent, /Assessment approved/);
  assert.match(body.textContent, /Refresh DR evidence/);
  assert.ok(document.querySelector('[data-page-actions] [data-governance-dossier-action="download-review-pack"]'));
  document.querySelector('[data-page-actions] [data-governance-dossier-action="download-review-pack"]').click();
  await waitFor(() => packDownloads.length === 1);
  assert.deepEqual(packDownloads, ['ast_1']);

  // Applying the dossier preset resolves the existing service id to its label and keeps lookup selection searchable.
  document.querySelector('[data-page-actions] [data-governance-dossier-action="apply-preset"]').click();
  const presetModal = await waitFor(() => document.querySelector('.modal.show'));
  const presetSubjectField = presetModal.querySelector('.tt-field[data-field="subjectId"]');
  assert.equal(presetSubjectField.querySelector('[data-autocomplete-value]').value, 'ast_1');
  assert.equal(presetSubjectField.querySelector('[data-autocomplete-input]').value, 'CI-001 - Payments & Payroll');
  const presetAssigneeField = presetModal.querySelector('.tt-field[data-field="assignedUserId"]');
  assert.equal(presetAssigneeField.querySelector('[data-autocomplete-input]').value, 'Demo Service Owner');
  const presetType = presetModal.querySelector('.tt-field[data-field="subjectType"] select');
  presetType.value = 'application';
  presetType.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(presetSubjectField.querySelector('[data-autocomplete-value]').value, '', 'switching subject type clears the service selection');
  await chooseAutocomplete(presetSubjectField, 'ast_3');
  assert.equal(presetSubjectField.querySelector('[data-autocomplete-input]').value, 'APP-003 - Billing App');
  presetModal.querySelector('.tt-field[data-field="nextDueAt"] input').value = '2027-02-01';
  presetModal.querySelector('[data-modal-submit]').click();
  await waitFor(() => presetApplies.length === 1);
  assert.equal(presetApplies[0].presetId, 'service_owner_yearly');
  assert.equal(presetApplies[0].payload.subjectType, 'application');
  assert.equal(presetApplies[0].payload.subjectId, 'ast_3');
  assert.equal(presetApplies[0].payload.assignedUserId, 'usr_1');
  assert.equal(presetApplies[0].payload.nextDueAt, '2027-02-01');
});

test('Governance forms use searchable autocomplete lookups for subjects, assessments and assignees', async () => {
  const assessmentCreates = [];
  const findingCreates = [];
  store.state.meta.governanceTemplates = [{ id: 'gdpr_pre_pia', label: 'Pre-PIA / PTA screening' }];
  stubDataSource({
    getGovernanceCompliance: async () => compliancePayload({ permissions: { canView: true, canManage: true, canManageRisk: true, canRespond: true, canReview: true, canApprove: true, canAudit: true } }),
    getForm: async (name) => {
      if (name === 'governance_assessment_create') return assessmentCreateForm;
      if (name === 'governance_finding') return findingForm;
      return policyForm;
    },
    createGovernanceAssessment: async (payload) => { assessmentCreates.push(payload); return null; },
    createGovernanceFinding: async (payload) => { findingCreates.push(payload); return null; },
  });
  await renderGovernanceCompliancePage({ path: '/governance/compliance', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  const newAssessment = await waitFor(() => document.querySelector('[data-page-actions] [data-governance-compliance-action="new-assessment"]'));
  assert.ok(body.querySelector('[data-governance-compliance-action="open-assessment"]'));
  newAssessment.click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  const field = (name) => modal.querySelector(`.tt-field[data-field="${name}"]`);
  const templateSelect = field('templateId').querySelector('select');
  templateSelect.value = 'gdpr_pre_pia';
  const subjectTypeSelect = field('subjectType').querySelector('select');
  assert.equal(field('subjectName').classList.contains('d-none'), true, 'custom subject name hidden for service scope');
  assert.ok(field('subjectId').querySelector('[data-autocomplete-option-value="ast_1"]') || !field('subjectId').classList.contains('d-none'));

  subjectTypeSelect.value = 'customer';
  subjectTypeSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(field('subjectId').classList.contains('d-none'), false, 'subject autocomplete shown for customer type');
  assert.equal(field('subjectName').classList.contains('d-none'), true);
  const subjectField = field('subjectId');
  const subjectInput = subjectField.querySelector('[data-autocomplete-input]');
  subjectInput.focus();
  subjectInput.value = 'Acme';
  subjectInput.dispatchEvent(new Event('input', { bubbles: true }));
  assert.ok(subjectField.querySelector('[data-autocomplete-option-value="cust_1"]'), 'customer subject search matches by name/code');
  assert.equal(subjectField.querySelector('[data-autocomplete-option-value="ast_1"]'), null, 'subject autocomplete is filtered by subject type');
  assert.equal(subjectField.querySelector('[data-autocomplete-value]').value, '', 'free text does not set a canonical subject id');
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => /Select an option from the list/.test(subjectField.querySelector('[data-error]').textContent));
  assert.equal(assessmentCreates.length, 0, 'unlisted free text blocks form submission');
  subjectField.querySelector('[data-autocomplete-option-value="cust_1"]').click();
  assert.equal(subjectField.querySelector('[data-autocomplete-value]').value, 'cust_1');
  assert.equal(subjectInput.value, 'Acme Ltd - ACME');

  subjectTypeSelect.value = 'custom';
  subjectTypeSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(field('subjectId').classList.contains('d-none'), true, 'subject lookup hidden for custom subjects');
  assert.equal(field('subjectName').classList.contains('d-none'), false, 'custom subject name shown for custom subjects');
  subjectTypeSelect.value = 'customer';
  subjectTypeSelect.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(subjectField.querySelector('[data-autocomplete-value]').value, '', 'changing subject type clears incompatible selected record');
  await chooseAutocomplete(subjectField, 'cust_1');

  const assigneeField = field('assignedUserId');
  const assigneeInput = assigneeField.querySelector('[data-autocomplete-input]');
  assigneeInput.focus();
  assigneeInput.value = 'other@example.test';
  assigneeInput.dispatchEvent(new Event('input', { bubbles: true }));
  assert.ok(assigneeField.querySelector('[data-autocomplete-option-value="usr_2"]'), 'assignee search matches email');
  assigneeField.querySelector('[data-autocomplete-option-value="usr_2"]').click();
  assert.equal(assigneeField.querySelector('[data-autocomplete-value]').value, 'usr_2');
  assert.equal(assigneeInput.value, 'Other Service Owner');
  field('title').querySelector('input').value = 'Customer compliance review';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => assessmentCreates.length === 1);
  assert.equal(assessmentCreates[0].subjectType, 'customer');
  assert.equal(assessmentCreates[0].subjectId, 'cust_1');
  assert.equal(assessmentCreates[0].subjectName, '');
  assert.equal(assessmentCreates[0].assignedUserId, 'usr_2');
  assert.equal(assessmentCreates[0].templateId, 'gdpr_pre_pia');
  assert.equal(assessmentCreates[0].title, 'Customer compliance review');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Finding form links either an accessible assessment or a standalone canonical subject.
  (await waitFor(() => document.querySelector('[data-page-actions] [data-governance-compliance-action="new-finding"]'))).click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  const findingField = (name) => modal.querySelector(`.tt-field[data-field="${name}"]`);
  assert.equal(findingField('subjectType').classList.contains('d-none'), false, 'standalone finding shows subject type');
  await chooseAutocomplete(findingField('assessmentId'), 'gas_1');
  assert.equal(findingField('assessmentId').querySelector('[data-autocomplete-input]').value, 'GAS-1 - Annual ITIL 4 review');
  assert.equal(findingField('subjectType').classList.contains('d-none'), true, 'assessment-linked finding hides subject type');
  assert.equal(findingField('subjectId').classList.contains('d-none'), true, 'assessment-linked finding hides subject lookup');
  assert.equal(findingField('subjectName').classList.contains('d-none'), true, 'assessment-linked finding hides custom subject name');
  await chooseAutocomplete(findingField('ownerId'), 'usr_1');
  findingField('title').querySelector('input').value = 'Finding linked to assessment';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => findingCreates.length === 1);
  assert.equal(findingCreates[0].assessmentId, 'gas_1');
  assert.equal(findingCreates[0].ownerId, 'usr_1');
  assert.equal(findingCreates[0].title, 'Finding linked to assessment');
  await waitFor(() => !document.querySelector('.modal.show'));

  (await waitFor(() => document.querySelector('[data-page-actions] [data-governance-compliance-action="new-finding"]'))).click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  const standaloneField = (name) => modal.querySelector(`.tt-field[data-field="${name}"]`);
  assert.equal(standaloneField('assessmentId').querySelector('[data-autocomplete-input]').value, '');
  const findingType = standaloneField('subjectType').querySelector('select');
  findingType.value = 'project';
  findingType.dispatchEvent(new Event('change', { bubbles: true }));
  await chooseAutocomplete(standaloneField('subjectId'), 'prj_1');
  assert.equal(standaloneField('subjectId').querySelector('[data-autocomplete-input]').value, 'PRJ - Portal project');
  standaloneField('title').querySelector('input').value = 'Standalone project finding';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => findingCreates.length === 2);
  assert.equal(findingCreates[1].assessmentId, '');
  assert.equal(findingCreates[1].subjectType, 'project');
  assert.equal(findingCreates[1].subjectId, 'prj_1');
  assert.ok(!findingCreates[1].subjectName, 'hidden custom subject name is omitted from submitted values');
});

test('Governance assessment form supports tenant-defined subject types with custom-name fallback', async () => {
  const assessmentCreates = [];
  store.state.meta.governanceTemplates = [{ id: 'gdpr_pre_pia', label: 'Pre-PIA / PTA screening' }];
  store.state.meta.governanceSubjectTypes = [...baseMeta().governanceSubjectTypes, { id: 'team', label: 'Team' }];
  stubDataSource({
    getGovernanceCompliance: async () => compliancePayload(),
    getForm: async (name) => (name === 'governance_assessment_create' ? assessmentCreateForm : policyForm),
    createGovernanceAssessment: async (payload) => { assessmentCreates.push(payload); return null; },
  });
  await renderGovernanceCompliancePage({ path: '/governance/compliance', params: {}, query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-page-actions] [data-governance-compliance-action="new-assessment"]'));
  document.querySelector('[data-page-actions] [data-governance-compliance-action="new-assessment"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  const field = (name) => modal.querySelector(`.tt-field[data-field="${name}"]`);
  field('templateId').querySelector('select').value = 'gdpr_pre_pia';
  const subjectType = field('subjectType').querySelector('select');
  assert.ok([...subjectType.options].some((option) => option.value === 'team'), 'tenant-defined subject type is offered');
  subjectType.value = 'team';
  subjectType.dispatchEvent(new Event('change', { bubbles: true }));
  assert.equal(field('subjectId').classList.contains('d-none'), true, 'tenant-defined type hides canonical record lookup');
  assert.equal(field('subjectName').classList.contains('d-none'), false, 'tenant-defined type uses custom name fallback');
  field('subjectName').querySelector('input').value = 'Platform team';
  field('title').querySelector('input').value = 'Tenant team review';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => assessmentCreates.length === 1);
  assert.equal(assessmentCreates[0].subjectType, 'team');
  assert.equal(assessmentCreates[0].subjectId, '');
  assert.equal(assessmentCreates[0].subjectName, 'Platform team');
});

test('Governance compliance page renders and edits the tenant obligation register with per-service scope and notification clocks', async () => {
  const creates = [];
  const updates = [];
  const deletes = [];
  let current = compliancePayload({
    obligations: [
      { id: 'gdpr.breach', title: 'Personal-data breach readiness', reference: 'GDPR Art. 33-34', frameworkId: 'gdpr', frameworkLabel: 'GDPR & ePrivacy', frameworkVersion: '2016/679 + ePrivacy', regulator: 'EU/EEA supervisory authority', recurrence: 'event', evidenceOwnerId: 'usr_1', evidenceOwnerName: 'Demo Service Owner', evidence: 'Incident timeline and notification receipt', serviceIds: ['ast_1'], serviceNames: ['Payments & Payroll'], notificationClocks: [{ id: 'gdpr72', stage: 'supervisory_authority', label: 'Notify authority', hours: 72, anchor: 'awareness', recipient: 'Supervisory authority' }], active: true, builtIn: true, overridden: false },
      { id: 'gob_1', title: 'Custom service clock obligation', reference: 'NIS2 Art. 23', frameworkId: 'nis2', frameworkLabel: 'NIS2 readiness', frameworkVersion: '2022/2555', regulator: 'National CSIRT', recurrence: 'event', evidenceOwnerId: 'usr_1', evidenceOwnerName: 'Demo Service Owner', evidence: 'Runbook', serviceIds: ['ast_2'], serviceNames: ['Service Portal'], notificationClocks: [{ id: 'clk12', stage: 'early_warning', label: 'Local early warning', hours: 12, anchor: 'awareness', recipient: 'Local CSIRT' }], active: true, builtIn: false, overridden: false },
    ],
    obligationCounts: { total: 2, active: 2, withClocks: 2 },
  });
  stubDataSource({
    getGovernanceCompliance: async () => current,
    getForm: async (name) => {
      if (name === 'governance_obligation') return obligationForm;
      return policyForm;
    },
    createGovernanceObligation: async (payload) => { creates.push(payload); return { obligation: { id: 'gob_new', ...payload }, obligations: current.obligations }; },
    updateGovernanceObligation: async (id, payload) => { updates.push({ id, payload }); return { obligation: { id, ...payload }, obligations: current.obligations }; },
    deleteGovernanceObligation: async (id) => { deletes.push(id); return { deleted: true, reset: false, obligation: null, obligations: current.obligations }; },
  });
  await renderGovernanceCompliancePage({ path: '/governance/compliance', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-governance-obligation="gdpr.breach"]'));

  const breachRow = body.querySelector('[data-governance-obligation="gdpr.breach"]');
  assert.match(breachRow.textContent, /Personal-data breach readiness/);
  assert.match(breachRow.textContent, /EU\/EEA supervisory authority/);
  assert.match(breachRow.textContent, /Demo Service Owner/);
  assert.match(breachRow.textContent, /Payments & Payroll/);
  assert.match(breachRow.textContent, /Notify authority - 72h - Supervisory authority/);
  assert.ok(breachRow.querySelector('[data-governance-action="x"]') === null);
  assert.ok(breachRow.querySelector('[data-governance-compliance-action="edit-obligation"][data-id="gdpr.breach"]'));
  assert.ok(breachRow.querySelector('[data-governance-compliance-action="delete-obligation"][data-id="gdpr.breach"]'));
  assert.ok(document.querySelector('[data-page-actions] [data-governance-compliance-action="new-obligation"]'));

  // Create a custom obligation with per-service applicability and a clock row.
  document.querySelector('[data-page-actions] [data-governance-compliance-action="new-obligation"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('.tt-field[data-field="title"] input').value = 'New tenant clock obligation';
  modal.querySelector('.tt-field[data-field="frameworkId"] select').value = 'nis2';
  modal.querySelector('.tt-field[data-field="reference"] input').value = 'NIS2 Art. 23';
  modal.querySelector('.tt-field[data-field="regulator"] input').value = 'National CSIRT';
  modal.querySelector('.tt-field[data-field="recurrence"] select').value = 'event';
  await chooseAutocomplete(modal.querySelector('.tt-field[data-field="evidenceOwnerId"]'), 'usr_1');
  modal.querySelector('.tt-field[data-field="evidence"] textarea').value = 'Notification receipt';
  const scopeField = modal.querySelector('.tt-field[data-field="serviceIds"]');
  assert.ok(scopeField.querySelector('[data-multiselect-table]'), 'obligation service scope uses searchable table picker');
  const scopeCheckbox = await waitFor(() => scopeField.querySelector('tr[data-multiselect-value="ast_1"] input[type="checkbox"]'));
  scopeCheckbox.click();
  const clockField = modal.querySelector('.tt-field[data-field="notificationClocks"]');
  clockField.querySelector('[data-list-add]').click();
  const clockRow = clockField.querySelector('[data-list-row]');
  clockRow.querySelector('[data-list-field="stage"]').value = 'early_warning';
  clockRow.querySelector('[data-list-field="label"]').value = 'Tenant early warning';
  clockRow.querySelector('[data-list-field="hours"]').value = '24';
  clockRow.querySelector('[data-list-field="anchor"]').value = 'awareness';
  clockRow.querySelector('[data-list-field="recipient"]').value = 'National CSIRT';
  clockRow.querySelector('[data-list-field="notes"]').value = 'Tenant configured';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => creates.length === 1);
  assert.deepEqual(creates[0], {
    title: 'New tenant clock obligation', frameworkId: 'nis2', reference: 'NIS2 Art. 23', regulator: 'National CSIRT',
    recurrence: 'event', evidenceOwnerId: 'usr_1', description: '', evidence: 'Notification receipt',
    serviceIds: ['ast_1'], notificationClocks: [{ stage: 'early_warning', label: 'Tenant early warning', hours: 24, anchor: 'awareness', recipient: 'National CSIRT', notes: 'Tenant configured' }],
    active: true,
  });
  await waitFor(() => !document.querySelector('.modal.show'));

  // Edit the baseline override and its clock.
  body.querySelector('[data-governance-compliance-action="edit-obligation"][data-id="gdpr.breach"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('.tt-field[data-field="regulator"] input').value = 'Tenant DPA authority';
  const editClockField = modal.querySelector('.tt-field[data-field="notificationClocks"]');
  assert.equal(editClockField.querySelectorAll('[data-list-row]').length, 1);
  editClockField.querySelector('[data-list-field="hours"]').value = '48';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => updates.length === 1);
  assert.equal(updates[0].id, 'gdpr.breach');
  assert.equal(updates[0].payload.regulator, 'Tenant DPA authority');
  assert.equal(updates[0].payload.notificationClocks[0].hours, 48);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Delete a custom obligation after confirmation.
  body.querySelector('[data-governance-compliance-action="delete-obligation"][data-id="gob_1"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => deletes.length === 1);
  assert.deepEqual(deletes, ['gob_1']);
});

test('Governance assessment modal offers and calls the ISO/IEC 27001:2022 migration action', async () => {
  const migrations = [];
  const assessmentDetail = {
    id: 'gas_2013', reference: 'GAS-2013', title: 'Annex A review', status: 'draft',
    frameworkId: 'iso27001', frameworkLabel: 'ISO/IEC 27001:2013', frameworkVersion: '2013',
    templateId: 'iso27001_2013_annex_a_full', templateTitle: 'Full 2013 Annex A', templateVersion: 1,
    subject: { type: 'service', id: 'ast_1', name: 'Payments & Payroll' }, dueAt: '2026-12-01T00:00:00Z',
    answers: {}, template: { sections: [{ id: 's', title: 'A.5', questions: [{ id: 'iso13_a_5_1_1', label: 'A.5.1.1 Policies', type: 'control_status', reference: 'A.5.1.1' }] }] },
    evidence: {}, events: [], findings: [], linkedAssessmentIds: [],
    capabilities: { canEdit: true, canSubmit: true, canWithdraw: true, canReview: false, canApprove: false, canExtend: true, canManageFindings: true, canMigrate2022: true },
  };
  stubDataSource({
    getGovernanceCompliance: async () => compliancePayload({
      assessments: { total: 1, items: [{ ...assessmentDetail, evidence: {} }] },
      myAssessments: [], reviewQueue: [],
    }),
    getGovernanceAssessment: async () => assessmentDetail,
    migrateGovernanceAssessment2022: async (id, payload) => {
      migrations.push({ id, payload });
      return { assessment: { id: 'gas_2022', reference: 'GAS-2022' }, mappedAnswers: 3, unmappedQuestions: 90 };
    },
  });
  await renderGovernanceCompliancePage({ path: '/governance/compliance', params: {}, query: {}, isCurrent: () => true });
  const body2 = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => document.querySelector('[data-page-actions] [data-governance-compliance-action="new-assessment"]'));
  await waitFor(() => body2.querySelector('[data-governance-compliance-action="open-assessment"][data-id="gas_2013"]'));
  body2.querySelector('[data-governance-compliance-action="open-assessment"][data-id="gas_2013"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  const migrateButton = await waitFor(() => modal.querySelector('[data-governance-compliance-action="migrate-2022"][data-id="gas_2013"]'));
  migrateButton.click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => migrations.length === 1);
  assert.deepEqual(migrations[0], { id: 'gas_2013', payload: {} });
});

test('Governance compliance page renders rich question widgets, shared workflow panel, template authoring, obligation evidence and board acceptance', async () => {
  const customTemplate = {
    id: 'ctpl_custom', version: 1, frameworkId: 'gdpr', frameworkLabel: 'GDPR & ePrivacy', frameworkVersion: '2016/679 + ePrivacy',
    title: 'Custom widget template', description: 'Custom template', type: 'risk_assessment', builtIn: false, frameworkActive: true,
    defaultIntervalMonths: 6, riskScale: 5, riskBoardThreshold: 16, scopeTypes: ['service'], questionCount: 1,
    sections: [{ id: 's1', title: 'Risk section', questions: [{ id: 'q1', label: 'Risk narrative', type: 'rich_text', required: true, reference: 'R1', help: 'Describe risk' }] }],
  };
  const richAssessment = {
    id: 'gas_rich', reference: 'GAS-RICH', title: 'Rich assessment cycle', status: 'draft', frameworkId: 'gdpr',
    frameworkLabel: 'GDPR & ePrivacy', frameworkVersion: '2016/679 + ePrivacy', templateTitle: 'Rich template', templateVersion: 1,
    subject: { type: 'service', id: 'ast_1', name: 'Payments & Payroll' }, dueAt: '2026-12-01T00:00:00Z', riskScore: null,
    answers: { narrative: 'Initial **draft**', gate: false },
    template: { sections: [{ id: 'context', title: 'Assessment context', questions: [
      { id: 'narrative', label: 'Narrative', type: 'rich_text', required: false },
      { id: 'accountable', label: 'Accountable owner', type: 'owner', required: false },
      { id: 'affected_service', label: 'Affected service', type: 'service', required: false },
      { id: 'evidence_link', label: 'Evidence link', type: 'evidence_link', required: false },
      { id: 'follow_up', label: 'Follow-up action', type: 'follow_up', required: false, options: ['Verify control'] },
      { id: 'gate', label: 'Ready?', type: 'boolean', required: true },
    ] }] },
    evidence: { nodeId: 'node_ev', drawerLink: '/drawer/drawers/drw_gov' }, events: [], findings: [], linkedAssessmentIds: [],
    capabilities: { canEdit: true, canSubmit: true, canWithdraw: true, canReview: false, canApprove: false, canExtend: false, canManageFindings: true },
  };
  let current = compliancePayload({
    templates: [...compliancePayload().templates, customTemplate],
    assessments: { total: 3, items: [
      ...compliancePayload().assessments.items,
      { id: 'gas_rich', reference: 'GAS-RICH', title: 'Rich assessment cycle', status: 'draft', frameworkId: 'gdpr', frameworkLabel: 'GDPR & ePrivacy', templateTitle: 'Rich template', templateVersion: 1, subject: { type: 'service', id: 'ast_1', name: 'Payments & Payroll' }, assignedToName: 'Demo Service Owner', dueAt: '2026-12-01T00:00:00Z', riskScore: null, overdue: false, evidence: { nodeId: 'node_ev', drawerLink: '/drawer/drawers/drw_gov' } },
    ] },
    obligations: [{ id: 'gob_mine', title: 'Owner evidence obligation', reference: 'GDPR Art. 33', frameworkId: 'gdpr', frameworkLabel: 'GDPR & ePrivacy', regulator: 'ICO', recurrence: 'event', evidenceOwnerId: 'usr_gov', evidenceOwnerName: 'Greta Governance', evidenceStatus: 'pending', evidenceNotes: '', serviceIds: ['ast_1'], serviceNames: ['Payments & Payroll'], notificationClocks: [{ id: 'clk_72', label: 'Notify authority', hours: 72, recipient: 'ICO' }], active: true }],
    findings: { total: 1, items: [{ id: 'gof_board', reference: 'FND-B', title: 'Board acceptance finding', status: 'pending_board_approval', severity: 'high', ownerName: 'Demo Service Owner', dueDate: '2027-01-10', riskScore: 20, residualScore: 12, subject: { name: 'Payments & Payroll' }, capabilities: { canEdit: false, canAccept: true, canCreateImprovement: false, canCreateTask: false }, access: { read: true, update: false, accept: true, create_improvement: false, create_task: false } }] },
  });
  store.state.meta.approvalPermissions = { view: true, request: true, decide: true, manage: true };
  store.state.meta.taskPermissions = { view: true, manage: true };
  const saves = [];
  const acknowledgements = [];
  const templateCreates = [];
  const templateVersionCreates = [];
  const findingUpdates = [];
  let workflowLoaded = false;
  stubDataSource({
    getGovernanceCompliance: async () => current,
    getGovernanceAssessment: async () => richAssessment,
    getForm: async (name) => {
      if (name === 'governance_obligation_evidence') return obligationEvidenceForm;
      if (name === 'governance_finding_acceptance') return findingAcceptanceForm;
      return policyForm;
    },
    listTasks: async () => { workflowLoaded = true; return { parent: { type: 'governance_assessment', id: 'gas_rich' }, tasks: [], total: 0, permissions: { canManage: true } }; },
    listApprovals: async () => ({ parent: { type: 'governance_assessment', id: 'gas_rich' }, approvals: [], total: 0, permissions: { canRequest: true } }),
    saveGovernanceAssessmentAnswers: async (id, answers) => { saves.push({ id, answers }); return richAssessment; },
    acknowledgeGovernanceObligation: async (id, payload) => {
      acknowledgements.push({ id, payload });
      current = compliancePayload({
        ...current,
        obligations: [{ ...current.obligations[0], evidenceStatus: payload.evidenceStatus, evidenceNotes: payload.evidenceNotes }],
      });
      return { obligation: { id, ...payload }, obligations: current.obligations };
    },
    createGovernanceComplianceTemplate: async (payload) => {
      templateCreates.push(payload);
      current = compliancePayload({
        ...current,
        templates: [...current.templates, { ...customTemplate, id: 'ctpl_new', ...payload, builtIn: false }],
      });
      return { template: { id: 'ctpl_new', ...payload } };
    },
    createGovernanceComplianceTemplateVersion: async (id, payload) => {
      templateVersionCreates.push({ id, payload });
      return { template: { ...customTemplate, ...payload, id, version: 2 } };
    },
    updateGovernanceFinding: async (id, payload) => {
      findingUpdates.push({ id, payload });
      return { id, ...current.findings.items[0], ...payload, capabilities: { canEdit: false, canAccept: true } };
    },
  });
  await renderGovernanceCompliancePage({ path: '/governance/compliance', params: {}, query: {}, isCurrent: () => true });
  let body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-governance-obligation="gob_mine"]'));

  // Open the assessment modal and exercise rich/owner/service/evidence/follow-up widgets.
  body.querySelector('[data-governance-compliance-action="open-assessment"][data-id="gas_rich"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('[data-governance-assessment-detail="gas_rich"]'));
  assert.ok(modal.querySelector('[data-richtext-wrapper] [role="toolbar"]'));
  const narrative = modal.querySelector('[data-richtext-input="narrative"]');
  narrative.value = '**Updated** narrative [evidence](https://example.test/doc)';
  narrative.dispatchEvent(new Event('input', { bubbles: true }));
  assert.match(modal.querySelector('[data-richtext-preview="narrative"]').innerHTML, /<strong>Updated<\/strong>/);
  assert.ok(modal.querySelector('[data-question="accountable"] [data-autocomplete]'));
  assert.ok(modal.querySelector('[data-question="affected_service"] [data-autocomplete]'));
  assert.equal(modal.querySelector('[data-answer="accountable"]').value, '');
  assert.equal(modal.querySelector('[data-answer="affected_service"]').value, '');
  assert.ok(modal.querySelector('input[list="gov-evidence-links-evidence_link"]'));
  assert.ok(modal.querySelector('datalist#gov-evidence-links-evidence_link option[value="#/drawer/drawers/drw_gov"]'));
  assert.ok(modal.querySelector('[data-followup-widget="follow_up"]'));
  await chooseAutocomplete(modal.querySelector('[data-question="accountable"] [data-autocomplete]'), 'usr_1');
  await chooseAutocomplete(modal.querySelector('[data-question="affected_service"] [data-autocomplete]'), 'ast_1');
  modal.querySelector('input[data-answer="evidence_link"]').value = '#/drawer/drawers/drw_gov';
  modal.querySelector('[data-answer-followup="follow_up"][data-followup-field="note"]').value = 'Verify retention schedule';
  await chooseAutocomplete(modal.querySelector('[data-followup-widget="follow_up"] [data-autocomplete]'), 'usr_1');
  modal.querySelector('[data-answer-followup="follow_up"][data-followup-field="dueDate"]').value = '2026-12-31';
  modal.querySelector('[data-answer-followup="follow_up"][data-followup-field="status"]').value = 'in_progress';
  modal.querySelector('input[data-answer="gate"]').checked = true;
  modal.querySelector('[data-governance-compliance-action="save-answers"]').click();
  await waitFor(() => saves.length === 1);
  assert.deepEqual(saves[0], {
    id: 'gas_rich',
    answers: {
      narrative: '**Updated** narrative [evidence](https://example.test/doc)',
      accountable: 'usr_1', affected_service: 'ast_1', evidence_link: '#/drawer/drawers/drw_gov',
      follow_up: { note: 'Verify retention schedule', ownerId: 'usr_1', dueDate: '2026-12-31', status: 'in_progress' },
      gate: true,
    },
  });
  await waitFor(() => modal.querySelector('[data-workflow-panel="governance_assessment:gas_rich"]'));
  assert.equal(workflowLoaded, true);
  modal.querySelector('.btn-close').click();
  await waitFor(() => !document.querySelector('.modal.show'));

  // Template authoring modal creates a custom template with a rich_text question.
  document.querySelector('[data-page-actions] [data-governance-compliance-action="new-template"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('[data-tpl-title]').value = 'DOM authored template';
  modal.querySelector('[data-tpl-framework]').value = 'gdpr';
  modal.querySelector('[data-tpl-type]').value = 'risk_assessment';
  modal.querySelector('[data-tpl-description]').value = 'Authored in the browser';
  modal.querySelector('[data-tpl-interval]').value = '6';
  modal.querySelector('[data-tpl-risk-scale]').value = '5';
  modal.querySelector('[data-tpl-board-threshold]').value = '16';
  const tplSection = modal.querySelector('[data-tpl-section]');
  tplSection.querySelector('[data-tpl-section-id]').value = 's1';
  tplSection.querySelector('[data-tpl-section-title]').value = 'Risk section';
  const tplQuestion = tplSection.querySelector('[data-tpl-question]');
  tplQuestion.querySelector('[data-tpl-question-id]').value = 'q1';
  tplQuestion.querySelector('[data-tpl-question-label]').value = 'Risk narrative';
  tplQuestion.querySelector('[data-tpl-question-type]').value = 'rich_text';
  tplQuestion.querySelector('[data-tpl-question-reference]').value = 'R1';
  tplQuestion.querySelector('[data-tpl-question-required]').checked = true;
  tplQuestion.querySelector('[data-tpl-question-help]').value = 'Describe the risk';
  modal.querySelector('[data-template-submit]').click();
  await waitFor(() => templateCreates.length === 1);
  assert.equal(templateCreates[0].title, 'DOM authored template');
  assert.equal(templateCreates[0].frameworkId, 'gdpr');
  assert.equal(templateCreates[0].type, 'risk_assessment');
  assert.deepEqual(templateCreates[0].scopeTypes, ['service', 'tenant']);
  assert.equal(templateCreates[0].sections[0].id, 's1');
  assert.equal(templateCreates[0].sections[0].questions[0].type, 'rich_text');
  assert.equal(templateCreates[0].sections[0].questions[0].required, true);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Custom template version action reuses the authoring modal.
  body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-governance-compliance-action="new-template-version"][data-id="ctpl_custom"]'));
  body.querySelector('[data-governance-compliance-action="new-template-version"][data-id="ctpl_custom"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('[data-tpl-title]').value, 'Custom widget template');
  modal.querySelector('[data-tpl-title]').value = 'Custom widget template v2';
  modal.querySelector('[data-template-submit]').click();
  await waitFor(() => templateVersionCreates.length === 1);
  assert.equal(templateVersionCreates[0].id, 'ctpl_custom');
  assert.equal(templateVersionCreates[0].payload.title, 'Custom widget template v2');
  assert.equal(templateVersionCreates[0].payload.sections[0].questions[0].type, 'rich_text');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Obligation evidence acknowledgement through the data-driven form.
  body = await waitFor(() => document.querySelector('[data-page-body]'));
  assert.ok(body.querySelector('[data-governance-my-obligation="gob_mine"]'));
  body.querySelector('[data-governance-compliance-action="acknowledge-obligation"][data-id="gob_mine"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('select[name="evidenceStatus"]').value = 'provided';
  modal.querySelector('textarea[name="evidenceNotes"]').value = 'Evidence uploaded to shared drive';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => acknowledgements.length === 1);
  assert.deepEqual(acknowledgements[0], { id: 'gob_mine', payload: { evidenceStatus: 'provided', evidenceNotes: 'Evidence uploaded to shared drive' } });
  await waitFor(() => !document.querySelector('.modal.show'));

  // Board acceptance button is offered without generic edit capability.
  const boardRow = await waitFor(() => document.querySelector('[data-page-body] [data-governance-finding="gof_board"]'));
  assert.ok(boardRow.querySelector('[data-governance-compliance-action="accept-finding"][data-id="gof_board"]'));
  assert.equal(boardRow.querySelector('[data-governance-compliance-action="edit-finding"]'), null);
  boardRow.querySelector('[data-governance-compliance-action="accept-finding"][data-id="gof_board"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('select[name="status"]').value = 'accepted';
  modal.querySelector('input[name="residualScore"]').value = '9';
  modal.querySelector('textarea[name="note"]').value = 'Board accepted residual risk';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => findingUpdates.length === 1);
  assert.deepEqual(findingUpdates[0], { id: 'gof_board', payload: { status: 'accepted', residualScore: 9, note: 'Board accepted residual risk' } });
});

test('Governance audit page renders unified events, KPIs, exceptions, evidence index and filters/exports', async () => {
  const overview = {
    schema: 'tiny-tickets-governance-audit-v1',
    generatedAt: '2026-02-03T09:00:00Z',
    tenant: { id: 'ten_demo', name: 'Northwind Technology Group', slug: 'northwind-tech' },
    filters: {},
    sources: [
      { id: 'lifecycle', label: 'Data lifecycle ledger', category: 'retention', app: 'governance', eventCount: 1 },
      { id: 'privacy', label: 'Privacy request events', category: 'privacy', app: 'governance', eventCount: 1 },
    ],
    evidenceSources: [
      { id: 'drawer_manifests', label: 'Doc Drawer signed manifests', app: 'doc_drawer', category: 'evidence', evidenceCount: 1 },
      { id: 'privacy_exports', label: 'Privacy subject exports', app: 'governance', category: 'privacy', evidenceCount: 1 },
    ],
    kpis: {
      activeRecords: 12, policiesEnabled: 5, policiesTotal: 6, policyCoveragePercent: 83,
      stage1Entries: 2, stage2Packages: 1, anonymisedPackages: 0, tombstones: 1, activeHolds: 1,
      pendingDestruction: 1, blockedDestruction: 1, pendingApprovals: 0, pendingReviews: 0,
      ledgerEntries: 2, lastArchiveAt: '2026-02-01T00:00:00Z', lastPolicyUpdatedAt: '2026-01-30T00:00:00Z',
      evidenceTotal: 2, evidenceVerified: 2, evidencePending: 0, evidenceRevoked: 0,
    },
    exceptions: [
      { code: 'overdue_assessments', category: 'compliance', severity: 'high', source: 'compliance', count: 1, message: '1 overdue assessment cycle(s).', items: [{ id: 'gas_1', reference: 'GAS-1', title: 'Annual review', status: 'draft', dueAt: '2026-01-01T00:00:00Z', link: '#/governance/compliance' }] },
      { code: 'active_legal_holds', category: 'retention', severity: 'info', source: 'lifecycle', count: 1, message: '1 active legal/retention hold(s) apply.', items: [{ id: 'ahl_1', label: 'Litigation hold', reference: 'CASE-7', link: '#/governance' }] },
    ],
    exceptionCounts: { total: 2, rows: 2, critical: 0, high: 1, medium: 0, low: 0, info: 1 },
    counts: {
      eventsTotal: 2, eventsFiltered: 2, evidenceTotal: 2, evidenceFiltered: 2,
      bySource: { lifecycle: 1, privacy: 1 }, byCategory: { retention: 1, privacy: 1 }, byOutcome: { warning: 1, success: 1 },
      evidenceBySource: { drawer_manifests: 1, privacy_exports: 1 }, evidenceByApp: { doc_drawer: 1, governance: 1 },
      evidenceByStatus: { verified: 1, released: 1 },
    },
    events: [
      { id: 'lifecycle:glg_1', at: '2026-02-01T00:00:00Z', source: 'lifecycle', sourceLabel: 'Data lifecycle ledger', category: 'retention', app: 'governance', action: 'lifecycle.hold_created', outcome: 'warning', actorName: 'Greta Governance', targetType: 'archive_hold', targetId: 'ahl_1', targetLabel: 'CASE-7', summary: 'Legal/retention hold created: CASE-7', details: { reference: 'CASE-7' } },
      { id: 'privacy:prve_1', at: '2026-02-02T00:00:00Z', source: 'privacy', sourceLabel: 'Privacy request events', category: 'privacy', app: 'governance', action: 'privacy.identity_verified', outcome: 'success', actorName: 'Demo Privacy Officer', targetType: 'privacy_request', targetId: 'prv_1', targetLabel: 'PRV-1 - access', summary: 'Identity verified manually (manual).', details: { method: 'manual' } },
    ],
    evidence: [
      { id: 'drawer_manifests:dman_1', at: '2026-02-01T00:00:00Z', source: 'drawer_manifests', sourceLabel: 'Doc Drawer signed manifests', category: 'evidence', app: 'doc_drawer', evidenceType: 'manifest', reference: 'rev_1', title: 'Signed snapshot', status: 'verified', verified: true, targetType: 'drawer_manifest', targetId: 'dman_1', targetLabel: 'GOV - Page - Signed snapshot', manifestId: 'dman_1', hash: 'a'.repeat(64), expiresAt: null, link: '#/drawer/pages/node_1', details: {} },
      { id: 'privacy_exports:prvx_1', at: '2026-02-02T00:00:00Z', source: 'privacy_exports', sourceLabel: 'Privacy subject exports', category: 'privacy', app: 'governance', evidenceType: 'export_bundle', reference: 'PRV-1', title: 'Privacy subject export - access', status: 'released', verified: true, targetType: 'privacy_request', targetId: 'prv_1', targetLabel: 'PRV-1', manifestId: null, hash: null, expiresAt: '2026-03-01T00:00:00Z', link: '#/governance/privacy', details: {} },
    ],
    permissions: { canView: true, canExport: true },
  };
  const filterCalls = [];
  const exports = [];
  stubDataSource({
    getGovernanceAuditLedger: async (params) => { filterCalls.push(params); return { ...overview, filters: params }; },
    downloadGovernanceAuditExport: async (params) => { exports.push(params); return { blob: new Blob(['{}']), filename: params?.format === 'csv' ? 'governance-audit-events.csv' : 'governance-audit-bundle.json' }; },
  });
  await renderGovernanceAuditPage({ path: '/governance/audit', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-governance-event="privacy:prve_1"]'));
  assert.deepEqual(filterCalls[0], {});
  assert.ok(document.querySelector('[data-governance-sidebar] a[href="#/governance/audit"].active'));
  assert.ok(document.querySelector('[data-page-actions] [data-governance-audit-action="export-bundle"]'));
  assert.ok(document.querySelector('[data-page-actions] [data-governance-audit-action="export-events-csv"]'));
  assert.ok(document.querySelector('[data-page-actions] [data-governance-audit-action="export-evidence-csv"]'));
  assert.equal(body.querySelector('[data-governance-kpi="activeRecords"]').textContent.includes('12'), true);
  assert.equal(body.querySelector('[data-governance-kpi="policies"]').textContent.includes('5/6'), true);
  assert.equal(body.querySelector('[data-governance-kpi="blockedDestruction"]').textContent.includes('1'), true);
  assert.match(body.querySelector('[data-governance-exception="overdue_assessments"]').textContent, /Overdue assessment cycles/);
  assert.ok(body.querySelector('[data-governance-exception="overdue_assessments"] a[href="#/governance/compliance"]'));
  assert.match(body.querySelector('[data-governance-exception="active_legal_holds"]').textContent, /Active legal\/retention holds/);
  const evidenceSection = body.querySelector('[aria-labelledby="governance-audit-evidence-title"]');
  const eventsSection = body.querySelector('[aria-labelledby="governance-audit-events-title"]');
  assert.ok(evidenceSection.classList.contains('tt-table-card'));
  assert.ok(eventsSection.classList.contains('tt-table-card'));
  assert.ok(evidenceSection.querySelector('.tt-card-body-flush'), 'evidence index uses a flush Bootstrap Table body');
  assert.ok(eventsSection.querySelector('.tt-card-body-flush'), 'audit ledger uses a flush Bootstrap Table body');
  assert.ok(evidenceSection.querySelector('#governance-evidence-table')?.closest('.bootstrap-table'), 'evidence index uses Bootstrap Table');
  assert.ok(eventsSection.querySelector('#governance-events-table')?.closest('.bootstrap-table'), 'audit ledger uses Bootstrap Table');
  assert.ok(evidenceSection.querySelector('.bootstrap-table .fixed-table-toolbar input'), 'evidence index is searchable');
  assert.ok(eventsSection.querySelector('.bootstrap-table .fixed-table-toolbar input'), 'audit ledger is searchable');
  const exceptionsSection = body.querySelector('[aria-labelledby="governance-audit-exceptions-title"]');
  assert.ok(exceptionsSection.querySelector('#governance-exceptions-table')?.closest('.bootstrap-table'), 'compliance exceptions use Bootstrap Table');
  assert.ok(body.querySelector('[data-governance-evidence-item="drawer_manifests:dman_1"]').textContent.includes('dman_1'));
  assert.ok(body.querySelector('[data-governance-evidence-item="drawer_manifests:dman_1"] [href="#/drawer/pages/node_1"]'));
  assert.match(body.querySelector('[data-governance-evidence-item="privacy_exports:prvx_1"]').textContent, /Released/);
  assert.ok(body.querySelector('[data-governance-event="lifecycle:glg_1"]').textContent.includes('Legal/retention hold created'));
  assert.ok(body.querySelector('[data-governance-event="privacy:prve_1"]').textContent.includes('Identity verified'));
  const sourceSelect = body.querySelector('select[name="source"]');
  assert.ok(sourceSelect.querySelector('option[value="privacy"]'));
  const evidenceSourceSelect = body.querySelector('select[name="evidenceSource"]');
  assert.ok(evidenceSourceSelect.querySelector('option[value="drawer_manifests"]'));

  // Apply filters through the form.
  body.querySelector('input[name="q"]').value = 'evidence';
  sourceSelect.value = 'privacy';
  evidenceSourceSelect.value = 'privacy_exports';
  body.querySelector('form[data-governance-audit-filters]').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => filterCalls.length === 2);
  assert.deepEqual(filterCalls[1], { q: 'evidence', source: 'privacy', evidenceSource: 'privacy_exports' });
  await waitFor(() => body.querySelector('input[name="q"]').value === 'evidence');

  // Clear filters then export bundle + CSV through dataSource.
  document.querySelector('[data-governance-audit-action="clear-filters"]').click();
  await waitFor(() => filterCalls.length === 3);
  assert.deepEqual(filterCalls[2], {});
  document.querySelector('[data-page-actions] [data-governance-audit-action="export-bundle"]').click();
  document.querySelector('[data-page-actions] [data-governance-audit-action="export-events-csv"]').click();
  document.querySelector('[data-page-actions] [data-governance-audit-action="export-evidence-csv"]').click();
  await waitFor(() => exports.length === 3);
  assert.deepEqual(exports[0], { format: 'json' });
  assert.deepEqual(exports[1], { format: 'csv', entity: 'events' });
  assert.deepEqual(exports[2], { format: 'csv', entity: 'evidence' });
});

test('403 pages omit plugin sidebars (no leaked names) while other plugin error pages hydrate safely', async () => {
  const pluginDefs = {
    governance: { id: 'governance', label: 'Governance', brand: 'Governance', enabled: true, alwaysEnabled: true, railIcon: 'bi-shield-check', railShortLabel: 'GV', entryRoute: '/governance', sidebarNote: 'Records and data lifecycle governance' },
    scope_crepe: { id: 'scope_crepe', label: 'Scope Crepe', brand: 'Scope Crepe', enabled: true, railIcon: 'bi-kanban-fill', railShortLabel: 'SC', entryRoute: '/projects', sidebarNote: 'Project delivery workspace' },
    doc_drawer: { id: 'doc_drawer', label: 'Doc Drawer', brand: 'Doc Drawer', enabled: true, railIcon: 'bi-journal-richtext', railShortLabel: 'DD', entryRoute: '/drawer', sidebarNote: 'Documentation workspace' },
    work_plaza: { id: 'work_plaza', label: 'Work Plaza', brand: 'Work Plaza', enabled: true, railIcon: 'bi-shop-window', railShortLabel: 'WP', entryRoute: '/plaza', sidebarNote: 'Self-service workspace' },
    sale_sail: { id: 'sale_sail', label: 'Sale Sail', brand: 'Sale Sail', enabled: true, railIcon: 'bi-briefcase-fill', railShortLabel: 'SS', entryRoute: '/sale-sail', sidebarNote: 'CRM pipeline' },
  };
  store.state.meta = {
    ...baseMeta(),
    workspacePlugins: { available: pluginDefs, enabled: Object.keys(pluginDefs), canManage: true },
    platform: { canAccessSetup: true, mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] } },
    projects: [],
    drawers: [],
    saleSailLeads: [],
  };
  store.state.permissions = ['app:governance:view'];

  // Plugin-app 403 pages must not render any sidebar/tree (no project, drawer or lead names leaked).
  for (const [pluginId, path] of Object.entries({ governance: '/governance', scope_crepe: '/projects', doc_drawer: '/drawer', work_plaza: '/plaza', sale_sail: '/sale-sail' })) {
    renderForbiddenPage({ path, pluginId, message: 'Forbidden' });
    assert.equal(document.querySelector('[data-context-brand]').textContent.trim(), pluginDefs[pluginId].brand, `${pluginId} brand`);
    assert.equal(document.querySelector('.tt-sidebar'), null, `${pluginId} 403 renders no sidebar`);
    assert.equal(document.querySelector('[data-plugin-sidebar-loading]'), null, `${pluginId} has no loading placeholder`);
    assert.equal(document.querySelector('#tt-sidebar-toggle'), null, `${pluginId} has no sidebar toggle`);
    assert.ok(document.querySelector('.tt-app-rail'), `${pluginId} keeps the app rail`);
    assert.ok(document.querySelector('[data-error-page][data-error-code="403"]'), `${pluginId} 403 card`);
    assert.doesNotMatch(document.querySelector('.tt-main').textContent, /Service Docs|Feature verification|Runbooks|Projects|Drawers/);
  }
  assert.equal(document.querySelector('[data-error-main-app]').getAttribute('href'), '#/dashboard');

  // A server 403 while loading Governance also renders the shared error page with no sidebar.
  stubDataSource({ getGovernanceLifecycle: async () => { const error = new Error('Forbidden'); error.status = 403; throw error; } });
  await renderGovernancePage({ path: '/governance', params: {}, query: {}, isCurrent: () => true });
  assert.equal(document.querySelector('.tt-sidebar'), null);
  assert.equal(document.querySelector('[data-plugin-sidebar-loading]'), null);
  assert.equal(document.querySelector('[data-error-page]')?.dataset.errorCode, '403');
  assert.match(document.querySelector('[data-error-page]').textContent, /Forbidden/);
});

test('Governance lifecycle controls consume standard access maps over legacy permissions', async () => {
  const base = lifecyclePayload();
  const payload = lifecyclePayload({
    permissions: { canView: true, canManage: true, canApprove: true },
    access: { read: true, manage: false, approve: false, preview: false, run: false, restore: false, create_hold: false, release_hold: false, request_approval: false, decide_approval: false },
    policies: [{ ...base.policies[0], access: { read: true, update: false } }],
    stage1Entries: [{ id: 'gle_s1', objectType: 'tickets', objectId: 'tkt_s1', label: 'INC-S1', provider: 'records', archivedAt: '2026-02-01T00:00:00Z', access: { read: true, restore: false, expire: false, anonymise: false, review: false } }],
    stage2Entries: [{ id: 'gle_s2', objectType: 'tickets', objectId: 'tkt_s2', label: 'INC-S2', provider: 'local_cold_directory', storageKey: 'x', checksum: 'c'.repeat(64), stage2EnteredAt: '2026-01-01T00:00:00Z', access: { read: true, restore: false, expire: false, anonymise: false, review: false } }],
    pendingDestruction: [{ id: 'gle_s2', objectType: 'tickets', objectId: 'tkt_s2', label: 'INC-S2', stage2EnteredAt: '2026-01-01T00:00:00Z', destructionStatus: 'blocked', blockedByHolds: ['CASE-1'], access: { read: true, restore: false, expire: false } }],
    holds: [{ id: 'ahl_strict', objectType: 'all', subjectName: 'Strict Hold', reason: 'Litigation', reference: 'CASE-1', createdAt: '2026-02-01T00:00:00Z', createdByName: 'Greta Governance', access: { read: true, create: false, release: false } }],
    approvals: [{ id: 'gla_strict', action: 'early_expire', objectType: 'tickets', label: 'INC-S2', status: 'pending', requestedBy: 'usr_1', requestedByName: 'Other User', requestedAt: '2026-02-01T00:00:00Z', reason: 'Early disposal', access: { read: true, request: false, decide: false } }],
  });
  payload.drawerArchives[0].access = { read: true, restore: false };
  stubDataSource({ getGovernanceLifecycle: async () => payload });
  await renderGovernancePage({ path: '/governance', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-governance-approval="gla_strict"]'));
  assert.equal(document.querySelector('[data-page-actions] [data-governance-action="create-hold"]'), null, 'access manage=false hides hold creation');
  assert.equal(document.querySelector('[data-page-actions] [data-governance-action="dry-run"]'), null);
  assert.equal(document.querySelector('[data-page-actions] [data-governance-action="run"]'), null);
  assert.equal(body.querySelector('[data-governance-action="edit-policy"]'), null, 'policy row access update=false hides edit');
  assert.equal(body.querySelector('[data-governance-action="request-early-action"][data-stage="stage1"]'), null, 'stage-1 access restore=false hides early action');
  assert.equal(body.querySelector('[data-governance-action="restore-stage1"]'), null);
  assert.equal(body.querySelector('[data-governance-stage2-entry] [data-governance-action="restore-stage2"]'), null, 'stage-2 access restore=false hides restore');
  assert.equal(body.querySelector('[data-governance-hold="ahl_strict"] [data-governance-action="release-hold"]'), null, 'hold access release=false hides release');
  assert.equal(body.querySelector('[data-governance-approval="gla_strict"] [data-governance-action="approve-approval"]'), null, 'approval access decide=false hides approve');
  assert.equal(body.querySelector('[data-governance-approval="gla_strict"] [data-governance-action="reject-approval"]'), null);
});

test('Governance compliance pages consume object access maps over legacy capabilities', async () => {
  const strictAssessment = {
    id: 'gas_strict', reference: 'GAS-S', title: 'Strict assessment', status: 'draft', frameworkId: 'gdpr', frameworkLabel: 'GDPR & ePrivacy',
    templateTitle: 'Strict template', templateVersion: 1, subject: { type: 'service', id: 'ast_1', name: 'Payments & Payroll' },
    dueAt: '2026-12-01T00:00:00Z', overdue: false, evidence: {}, events: [], findings: [], linkedAssessmentIds: [], answers: {}, template: { sections: [] },
    capabilities: { canEdit: true, canSubmit: true, canWithdraw: true, canReview: true, canApprove: true, canExtend: true, canManageFindings: true, canMigrate2022: true },
    access: { read: true, update: false, submit: false, upload_evidence: false, withdraw: false, review: false, approve: false, extend: false, assign: false, migrate: false, manage_findings: false },
  };
  const strictFinding = {
    id: 'gof_strict', reference: 'FND-S', title: 'Strict finding', status: 'open', severity: 'high', ownerName: 'Demo Service Owner',
    dueDate: '2027-01-10', riskScore: 20, subject: { name: 'Payments & Payroll' },
    capabilities: { canEdit: true, canAccept: true, canCreateImprovement: true, canCreateTask: true },
    access: { read: true, update: false, accept: false, create_improvement: false, create_task: false },
  };
  const strictObligation = {
    id: 'gob_strict', title: 'Strict obligation', reference: 'GDPR Art. 33', frameworkId: 'gdpr', frameworkLabel: 'GDPR & ePrivacy',
    regulator: 'ICO', recurrence: 'event', evidenceOwnerId: 'usr_gov', evidenceOwnerName: 'Greta Governance',
    evidenceStatus: 'pending', evidenceNotes: '', serviceIds: ['ast_1'], serviceNames: ['Payments & Payroll'], notificationClocks: [], active: true,
    access: { read: true, clocks: true, create: false, update: false, delete: false, acknowledge: false },
  };
  stubDataSource({
    getGovernanceCompliance: async () => compliancePayload({
      permissions: { canView: true, canManage: true, canManageRisk: true, canRespond: true, canReview: true, canApprove: true, canAudit: true },
      access: { read: true, manage: false, manage_risk: false, respond: false, review: false, approve: false, audit: false },
      assessments: { total: 1, items: [strictAssessment] },
      myAssessments: [], reviewQueue: [],
      findings: { total: 1, items: [strictFinding] },
      obligations: [strictObligation],
      schedules: [{ id: 'gsc_strict', title: 'Strict schedule', templateTitle: 'Strict template', subject: { name: 'Payments & Payroll' }, interval: 'yearly', nextDueAt: '2027-01-01T00:00:00Z', active: true, access: { read: true, create: false, update: false, apply_preset: false, run: false } }],
    }),
    getGovernanceAssessment: async () => strictAssessment,
  });
  await renderGovernanceCompliancePage({ path: '/governance/compliance', params: {}, query: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-governance-finding="gof_strict"]'));
  await waitFor(() => body.querySelector('[data-governance-obligation="gob_strict"]'));
  for (const action of ['new-assessment', 'new-finding', 'new-obligation', 'new-schedule', 'new-template', 'run-schedules', 'apply-schedule-preset', 'settings']) {
    assert.equal(document.querySelector(`[data-page-actions] [data-governance-compliance-action="${action}"]`), null, `access map hides header action ${action}`);
  }
  const findingRow = body.querySelector('[data-governance-finding="gof_strict"]');
  for (const action of ['edit-finding', 'accept-finding', 'finding-improvement', 'finding-task']) {
    assert.equal(findingRow.querySelector(`[data-governance-compliance-action="${action}"]`), null, `finding access map hides ${action}`);
  }
  const obligationRow = body.querySelector('[data-governance-obligation="gob_strict"]');
  for (const action of ['acknowledge-obligation', 'edit-obligation', 'delete-obligation']) {
    assert.equal(obligationRow.querySelector(`[data-governance-compliance-action="${action}"]`), null, `obligation access map hides ${action}`);
  }
  assert.equal(body.querySelector('[data-governance-schedule="gsc_strict"] [data-governance-compliance-action="toggle-schedule"]'), null);
  body.querySelector('[data-governance-compliance-action="open-assessment"][data-id="gas_strict"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('[data-governance-assessment-detail="gas_strict"]'));
  for (const action of ['save-answers', 'submit-assessment', 'withdraw-assessment', 'assign-assessment', 'extend-assessment', 'finding-from-assessment', 'migrate-2022', 'review-assessment', 'upload-evidence']) {
    assert.equal(modal.querySelector(`[data-governance-compliance-action="${action}"]`), null, `assessment access map hides ${action}`);
  }
});

test('Governance audit and dossier pages consume standard access maps over legacy permissions', async () => {
  stubDataSource({
    getGovernanceAuditLedger: async () => ({
      schema: 'tiny-tickets-governance-audit-v1', generatedAt: '2026-02-03T09:00:00Z', tenant: { id: 'ten_demo', name: 'Northwind' },
      filters: {}, sources: [], evidenceSources: [], kpis: {}, exceptions: [], exceptionCounts: {},
      counts: { eventsTotal: 0, eventsFiltered: 0, evidenceTotal: 0, evidenceFiltered: 0 }, events: [], evidence: [],
      permissions: { canView: true, canExport: true },
      access: { read: true, export: false },
    }),
  });
  await renderGovernanceAuditPage({ path: '/governance/audit', params: {}, query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-page-body]'));
  assert.equal(document.querySelector('[data-page-actions] [data-governance-audit-action="export-bundle"]'), null, 'audit access export=false hides bundle export');
  assert.equal(document.querySelector('[data-page-actions] [data-governance-audit-action="export-events-csv"]'), null);
  assert.equal(document.querySelector('[data-page-actions] [data-governance-audit-action="export-evidence-csv"]'), null);

  const dossier = {
    service: { id: 'ast_1', ciNumber: 'CI-001', name: 'Payments & Payroll', ownerId: 'usr_1', ownerName: 'Demo Service Owner', unowned: false },
    operations: {}, frameworks: [], assessments: [], findings: [], schedules: [], evidence: [], exceptions: [], history: [],
    permissions: { canView: true, canManage: true },
    access: { read: true, manage: false, review_pack: false },
  };
  stubDataSource({ getGovernanceServiceDossier: async () => dossier });
  await renderGovernanceServiceDossierPage({ path: '/governance/services/ast_1', params: { id: 'ast_1' }, query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-page-body]'));
  assert.equal(document.querySelector('[data-page-actions] [data-governance-dossier-action="apply-preset"]'), null, 'dossier access manage=false hides preset');
  assert.equal(document.querySelector('[data-page-actions] [data-governance-dossier-action="download-review-pack"]'), null, 'dossier access review_pack=false hides review pack');
});
