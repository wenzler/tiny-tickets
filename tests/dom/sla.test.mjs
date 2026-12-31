import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderSlaPage } = await import('../../public/assets/js/ui/tiny-tickets/sla.js');
const { renderTicketDetailPage } = await import('../../public/assets/js/ui/tiny-tickets/ticket-detail.js');
const { renderServiceRequestsPage } = await import('../../public/assets/js/ui/tiny-tickets/service-requests.js');
const { renderChangeDetailPage } = await import('../../public/assets/js/pages/change-detail.js');
const slmModule = (await import('../../public/assets/js/modules/slm.js')).default;

const calendarForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/sla_calendar.json', import.meta.url), 'utf8'));
const policyForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/sla_policy.json', import.meta.url), 'utf8'));

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function baseMeta() {
  return {
    app: { name: 'Tiny Tickets', version: '1.9.0' },
    workspacePlugins: {
      available: { tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: true, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' } },
      enabled: ['tiny_tickets'], canManage: true,
    },
    platform: { canAccessSetup: true, mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] } },
    roles: [], groups: [{ id: 'grp_1', name: 'Service Desk', code: 'SERVICE-DESK', active: true }],
    assignableUsers: [],
    assets: [{ id: 'ast_1', ciNumber: 'CI-000001', name: 'Payroll', label: 'CI-000001 - Payroll', active: true }],
    ownedAssets: [], timezones: ['UTC', 'Europe/London'],
    assetTypes: [], categories: [], complianceStatuses: [],
    activeStatuses: ['new', 'assigned', 'in_progress', 'on_hold'],
    priorities: [{ id: 'high', label: 'High' }, { id: 'critical', label: 'Critical' }, { id: 'medium', label: 'Medium' }, { id: 'low', label: 'Low' }],
    statuses: [{ id: 'new', label: 'New' }, { id: 'assigned', label: 'Assigned' }, { id: 'in_progress', label: 'In progress' }, { id: 'on_hold', label: 'On hold' }, { id: 'resolved', label: 'Resolved' }, { id: 'closed', label: 'Closed' }, { id: 'cancelled', label: 'Cancelled' }],
    changeStatuses: [{ id: 'draft', label: 'Draft' }, { id: 'submitted', label: 'Submitted for approval' }, { id: 'approved', label: 'Approved' }, { id: 'in_progress', label: 'In progress' }, { id: 'completed', label: 'Completed' }, { id: 'failed', label: 'Failed / rolled back' }, { id: 'cancelled', label: 'Cancelled' }, { id: 'rejected', label: 'Rejected' }],
    slaRequestStatuses: ['new', 'approved', 'in_progress', 'fulfilled', 'rejected', 'cancelled'].map((id) => ({ id, label: id })),
    slaSupportGroups: [{ id: 'grp_1', label: 'Service Desk', name: 'Service Desk', active: true }],
    slaAssets: [{ id: 'ast_1', label: 'CI-000001 - Payroll', name: 'Payroll', active: true }],
    slaContracts: [{ id: 'ctr_1', label: 'CTR-001 - Gold contract', name: 'Gold contract' }],
  };
}

function calendarRow(overrides = {}) {
  return {
    id: 'cal_1', name: 'UK business hours', timezone: 'Europe/London', is24x7: false, isDefault: true, active: true,
    intervals: [{ day: 1, start: '09:00', end: '17:00' }, { day: 2, start: '09:00', end: '17:00' }],
    holidays: [{ date: '2026-12-25', label: 'Christmas' }],
    supportGroupIds: ['grp_1'], assetIds: [], contractIds: [],
    supportGroups: [{ id: 'grp_1', label: 'Service Desk' }], assets: [], contracts: [],
    createdAt: '2026-12-01T09:00:00Z', updatedAt: '2026-12-01T09:00:00Z', ...overrides,
  };
}

function policyPayload() {
  return {
    incidentPauseStatuses: ['on_hold'], requestResponseMinutes: { critical: 30, high: 60, medium: 240, low: 480 },
    requestFulfilmentMinutes: { critical: 240, high: 480, medium: 1440, low: 2880 },
    changeImplementationMinutes: { emergency: 240, normal: 4320, standard: 1440 },
    requestPauseStatuses: [], changePauseStatuses: [], nearBreachPercent: 20,
  };
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC' };
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('SLA & calendars page renders calendars, policy and alerts and manages calendars and policy through forms', async () => {
  assert.equal(slmModule.routes.some((route) => route.path === '/sla'), false, 'SLA screen moved to framework projection');
  assert.equal(slmModule.nav.some((entry) => entry.item.route === '/sla'), false, 'SLA nav moved to framework projection');
  assert.equal(typeof dataSource.listSlaCalendars, 'undefined');
  assert.equal(typeof dataSource.updateSlaPolicy, 'undefined');
  const { tinyTicketsDataSource } = await import('../../public/assets/js/ui/tiny-tickets/data.js');
  assert.equal(typeof tinyTicketsDataSource.listSlaCalendars, 'function');
  assert.equal(typeof tinyTicketsDataSource.updateSlaPolicy, 'function');
  const created = [];
  const updated = [];
  const policyUpdates = [];
  const calendars = [calendarRow(), calendarRow({ id: 'cal_2', name: 'Contract 24x7', timezone: 'UTC', is24x7: true, isDefault: false, intervals: [], holidays: [], supportGroupIds: [], supportGroups: [] })];
  const policy = policyPayload();
  const alerts = {
    items: [{ id: 'slaal_1', entityType: 'ticket', entityTypeLabel: 'Incident', reference: 'INC-000123', clock: 'resolution', clockLabel: 'Resolution', threshold: 'breach', thresholdLabel: 'Breach', details: { dueAt: '2026-12-19T09:00:00.000Z', policySource: 'service_ci_matrix', calendarName: 'UK business hours' }, triggeredAt: '2026-12-19T09:05:00.000Z' }],
    total: 1, counts: { total: 1, breach: 1, near_breach: 0 },
  };
  stubDataSource({
    listSlaCalendars: async () => ({ items: calendars }),
    getSlaPolicy: async () => policy,
    listSlaAlerts: async () => alerts,
    listSlaLevels: async () => ({ levels: [{ id: 'sla_1' }, { id: 'sla_2' }] }),
    getForm: async (name) => (name === 'sla_calendar' ? calendarForm : policyForm),
    createSlaCalendar: async (payload) => { created.push(payload); return { id: 'cal_new', ...payload }; },
    updateSlaCalendar: async (id, payload) => { updated.push({ id, payload }); return { ...calendars[0], ...payload }; },
    updateSlaPolicy: async (payload) => { policyUpdates.push(payload); return { ...policy, ...payload }; },
  });
  await renderSlaPage({ query: {}, params: {}, isCurrent: () => true });
  const calCard = await waitFor(() => document.querySelector('[data-sla-calendar-id="cal_1"]'));
  assert.match(calCard.textContent, /UK business hours/);
  assert.match(calCard.textContent, /Default/);
  assert.match(calCard.textContent, /09:00-17:00/);
  assert.match(calCard.textContent, /Europe\/London/);
  assert.match(calCard.textContent, /2026-12-25/);
  assert.match(calCard.textContent, /Group: Service Desk/);
  const policySection = document.querySelector('[data-sla-policy]');
  assert.match(policySection.textContent, /On hold/);
  assert.match(policySection.textContent, /240/);
  assert.match(policySection.textContent, /4320/);
  const alertRow = document.querySelector('[data-sla-alert-id="slaal_1"]');
  assert.match(alertRow.textContent, /INC-000123/);
  assert.match(alertRow.textContent, /Breach/);
  assert.equal(document.querySelector('.tt-sidebar').textContent.includes('SLA & calendars'), false, 'SLA nav moved to framework projection');

  // Edit calendar: prefilled intervals/holidays/assignments and payload conversion.
  calCard.querySelector('[data-action="edit-sla-calendar"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('input[name="name"]').value, 'UK business hours');
  assert.equal(modal.querySelector('select[name="timezone"]').value, 'Europe/London');
  assert.match(modal.querySelector('textarea[name="holidays"]').value, /2026-12-25, Christmas/);
  assert.equal(modal.querySelector('[data-list-row] select[data-list-field="day"]').value, '1');
  assert.equal(modal.querySelector('[data-list-row] input[data-list-field="start"]').value, '09:00');
  const supportField = modal.querySelector('.tt-field[data-field="supportGroupIds"]');
  assert.ok(supportField.querySelector('[data-multiselect-table]'), 'SLA support groups use searchable table picker');
  const supportGroupCheckbox = await waitFor(() => supportField.querySelector('tr[data-multiselect-value="grp_1"] input[type="checkbox"]'));
  assert.equal(supportGroupCheckbox.checked, true);
  modal.querySelector('input[name="name"]').value = 'UK support hours updated';
  modal.querySelector('[data-list-row] input[data-list-field="start"]').value = '08:30';
  modal.querySelector('textarea[name="holidays"]').value = '2026-12-25, Christmas Day\n2027-01-01, New Year';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => updated.length === 1);
  assert.equal(updated[0].id, 'cal_1');
  assert.equal(updated[0].payload.name, 'UK support hours updated');
  assert.equal(updated[0].payload.timezone, 'Europe/London');
  assert.deepEqual(updated[0].payload.intervals.map((row) => row.day), [1, 2]);
  assert.equal(updated[0].payload.intervals[0].start, '08:30');
  assert.deepEqual(updated[0].payload.supportGroupIds, ['grp_1']);
  assert.match(updated[0].payload.holidays, /2027-01-01, New Year/);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Create calendar via New calendar button.
  document.querySelector('[data-action="new-sla-calendar"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('input[name="name"]').value = 'New 24x7 calendar';
  modal.querySelector('select[name="timezone"]').value = 'UTC';
  modal.querySelector('input[name="is24x7"]').checked = true;
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => created.length === 1);
  assert.equal(created[0].name, 'New 24x7 calendar');
  assert.equal(created[0].timezone, 'UTC');
  assert.equal(created[0].is24x7, true);
  assert.deepEqual(created[0].intervals, []);
  await waitFor(() => !document.querySelector('.modal.show'));

  // Edit policy modal converts fixed fields back to nested maps.
  document.querySelector('[data-action="edit-sla-policy"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('input[name="nearBreachPercent"]').value, '20');
  assert.equal(modal.querySelector('input[name="requestResponseMedium"]').value, '240');
  assert.equal(modal.querySelector('input[name="incidentPauseStatuses"][value="on_hold"]').checked, true);
  modal.querySelector('input[name="nearBreachPercent"]').value = '30';
  modal.querySelector('input[name="requestResponseMedium"]').value = '45';
  modal.querySelector('input[name="requestFulfilmentHigh"]').value = '300';
  modal.querySelector('input[name="changeImplementationNormal"]').value = '600';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => policyUpdates.length === 1);
  assert.equal(policyUpdates[0].nearBreachPercent, 30);
  assert.equal(policyUpdates[0].requestResponseMinutes.medium, 45);
  assert.equal(policyUpdates[0].requestFulfilmentMinutes.high, 300);
  assert.equal(policyUpdates[0].changeImplementationMinutes.normal, 600);
  assert.deepEqual(policyUpdates[0].incidentPauseStatuses, ['on_hold']);
});

test('ticket, service request and change detail surfaces show effective SLA basis, calendar, clocks and pause history', async () => {
  const slaTicketState = {
    responseTargetMinutes: 30, resolutionTargetMinutes: 480,
    responseDueAt: '2026-12-19T09:30:00.000Z', resolutionDueAt: '2026-12-19T17:00:00.000Z',
    firstResponseAt: null, resolvedAt: null, pausedAt: '2026-12-19T10:00:00.000Z', pausedMs: 300000, paused: true,
    responseState: 'pending', resolutionState: 'pending', responseBreached: false, resolutionBreached: false, breached: false,
    responseRemainingMs: 1800000, resolutionRemainingMs: 25200000, atRisk: false, nearBreach: false,
    calendarId: 'cal_1', calendarName: 'UK business hours', calendarTimezone: 'Europe/London', policySource: 'service_ci_matrix',
    pauseHistory: [{ status: 'on_hold', pausedAt: '2026-12-19T10:00:00.000Z', resumedAt: null, durationMs: 300000 }],
  };
  const ticket = {
    id: 'tkt_sla', number: 'INC-000900', title: 'SLA calendar incident', description: 'Incident detail SLA display fixture.',
    status: 'on_hold', statusLabel: 'On hold', statusColor: 'secondary', statusIcon: 'bi-pause-circle',
    priority: 'high', priorityLabel: 'High', priorityShortLabel: 'High', priorityColor: 'warning', priorityIcon: 'bi-flag',
    impact: 'high', urgency: 'medium', impactLabel: 'High', urgencyLabel: 'Medium',
    majorIncident: false, majorStatus: null, category: 'network', categoryLabel: 'Network', subcategory: null, subcategoryLabel: null,
    channel: 'portal', channelLabel: 'Portal', requesterName: 'Rita Requester', requesterEmail: 'rita@example.test', requesterUserId: 'usr_rita',
    assetIds: [], assets: [], assetCount: 0, groupId: 'grp_1', groupName: 'Service Desk', assigneeId: 'usr_demo', assigneeName: 'Dana Demo', assigneeEmail: 'demo@example.test',
    createdAt: '2026-12-19T09:00:00.000Z', updatedAt: '2026-12-19T10:00:00.000Z', resolvedAt: null, closedAt: null, version: 2, archived: false,
    sla: slaTicketState, timeline: [], events: [], comments: [], allowedTransitions: ['in_progress', 'resolved', 'cancelled'], statusOptions: ['on_hold', 'in_progress', 'resolved', 'cancelled'],
    resolutionCode: null, resolutionCodeLabel: null, resolutionNotes: null,
    requester: { name: 'Rita Requester', email: 'rita@example.test', userId: 'usr_rita', notifyRequester: true, emailPreferenceUpdatedAt: null, emailPreferenceSource: null },
    permissions: { canUpdate: true, canComment: true, canCommentInternal: true, canAssign: true },
  };
  const panel = {
    ticketId: 'tkt_sla', reference: 'INC-000900', title: 'SLA calendar incident', status: 'on_hold', priority: 'high',
    majorIncident: false, majorStatus: null, majorStatusLabel: null, majorIncidentDeclaredAt: null, majorIncidentDeclaredById: null,
    stakeholderSummary: '', nextUpdateDueAt: null, updates: [], permissions: { canManage: false, canPostUpdate: false, canPostInternal: false },
    links: { problems: [], knownErrors: [], changes: [], changeFreezes: [], cis: [], children: [] }, availableChildIncidents: [], pir: null,
  };
  const sr = {
    id: 'srv_sla', reference: 'SR-000900', title: 'SLA request', description: 'Service request SLA display fixture.', status: 'in_progress',
    priority: 'medium', priorityLabel: 'P3 - Medium', catalogItem: 'other', catalogItemLabel: 'Other request', category: 'other',
    requesterName: 'Rita Requester', requesterEmail: 'rita@example.test', requestedById: 'usr_rita', assetIds: [], assets: [],
    sla: {
      responseTargetMinutes: 45, resolutionTargetMinutes: 180, responseDueAt: '2026-12-19T09:45:00.000Z', resolutionDueAt: '2026-12-19T12:00:00.000Z',
      firstResponseAt: '2026-12-19T09:20:00.000Z', resolvedAt: null, pausedAt: null, pausedMs: 0, paused: false,
      responseState: 'met', resolutionState: 'pending', responseBreached: false, resolutionBreached: false, breached: false,
      responseRemainingMs: 1500000, resolutionRemainingMs: 7200000, atRisk: false, nearBreach: true, responseAtRisk: false, resolutionAtRisk: true,
      calendarId: 'cal_1', calendarName: 'UK business hours', calendarTimezone: 'Europe/London', policySource: 'service_request_policy',
      pauseHistory: [{ status: 'approved', pausedAt: '2026-12-19T09:05:00.000Z', resumedAt: '2026-12-19T09:15:00.000Z', durationMs: 600000 }],
    },
  };
  const change = {
    id: 'chg_sla', reference: 'CHG-000900', title: 'SLA change', description: 'Change detail SLA display fixture.', reason: 'Verify change SLA display.',
    type: 'normal', typeLabel: 'Normal change', typeColor: 'primary', typeIcon: 'bi-arrow-left-right',
    status: 'in_progress', statusLabel: 'In progress', statusColor: 'warning', statusIcon: 'bi-lightning-charge-fill', statusGroup: 'current',
    risk: 'medium', riskLabel: 'Medium', riskColor: 'info', riskIcon: 'bi-shield',
    impact: 'medium', impactLabel: 'Medium', impactShortLabel: 'Medium', category: 'other', categoryLabel: 'Other',
    plannedStart: '2026-12-19T10:00:00Z', plannedEnd: '2026-12-19T12:00:00Z', assetIds: ['ast_1'], assets: [{ id: 'ast_1', ciNumber: 'CI-000001', name: 'Payroll', type: 'service', typeLabel: 'Service', lifecycleLabel: 'Active', lifecycleColor: 'success', lifecycleIcon: 'bi-check-circle' }], assetCount: 1,
    createdById: 'usr_demo', createdByName: 'Dana Demo', submittedAt: null, decidedAt: null, decisionNote: null,
    implementationPlan: 'Implement and verify.', rollbackPlan: 'Rollback and verify.', testPlan: 'Test and verify.',
    collisionCount: 0, hasCollisions: false, freezeCount: 0, hasFreezeConflict: false,
    events: [{ id: 'evt_1', type: 'change_started', at: '2026-12-19T10:00:00Z', actorName: 'Dana Demo', visibility: 'internal', message: 'Change implementation started.', meta: {} }],
    timeline: [], createdAt: '2026-12-19T08:00:00Z', updatedAt: '2026-12-19T10:00:00Z', archived: false,
    permissions: { canEdit: false, canSubmit: false, canApprove: false, canReject: false, canStart: false, canComplete: true, canCancel: false },
    sla: {
      responseTargetMinutes: 0, resolutionTargetMinutes: 360, responseDueAt: '', resolutionDueAt: '2026-12-20T16:00:00.000Z',
      firstResponseAt: '2026-12-19T10:00:00.000Z', resolvedAt: null, pausedAt: null, pausedMs: 600000, paused: false,
      responseState: 'not_applicable', resolutionState: 'pending', responseBreached: false, resolutionBreached: false, breached: false,
      responseRemainingMs: 0, resolutionRemainingMs: 86400000, atRisk: false, nearBreach: false,
      calendarId: 'cal_1', calendarName: 'UK business hours', calendarTimezone: 'Europe/London', policySource: 'change_policy',
      pauseHistory: [{ status: 'submitted', pausedAt: '2026-12-19T08:30:00.000Z', resumedAt: '2026-12-19T08:40:00.000Z', durationMs: 600000 }],
    },
  };
  stubDataSource({
    getTicket: async () => ticket,
    getMajorIncident: async () => panel,
    listAttachments: async () => ({ items: [], limits: { maxBytes: 1024, maxPerEntity: 5 } }),
    listTasks: async () => ({ parent: { type: 'ticket', id: 'tkt_sla' }, tasks: [], total: 0, permissions: { canManage: true } }),
    listApprovals: async () => ({ parent: { type: 'ticket', id: 'tkt_sla' }, approvals: [], total: 0, permissions: { canRequest: true } }),
    listServiceRequests: async () => ({ items: [sr], counts: { total: 1 } }),
    getServiceRequest: async () => sr,
    actionServiceRequest: async () => sr,
    getChange: async () => change,
  });

  await renderTicketDetailPage({ params: { id: 'tkt_sla' }, path: '/tickets/tkt_sla', query: {}, isCurrent: () => true });
  const basis = await waitFor(() => document.querySelector('[data-sla-basis]'));
  assert.match(basis.textContent, /Service \/ CI SLA matrix/);
  assert.match(basis.textContent, /UK business hours/);
  assert.match(basis.textContent, /Europe\/London/);
  assert.match(document.querySelector('[data-sla-pause-history]').textContent, /on hold/);
  assert.match(document.querySelector('[data-sla-pause-history]').textContent, /ongoing/);

  await renderServiceRequestsPage({ query: {}, params: {}, isCurrent: () => true });
  const srCard = await waitFor(() => document.querySelector('[data-action="open-sr"]'));
  srCard.click();
  const srSla = await waitFor(() => document.querySelector('[data-service-request-sla]'));
  assert.match(srSla.textContent, /Response 45 min/);
  assert.match(srSla.textContent, /Fulfilment 180 min/);
  assert.match(srSla.textContent, /Service request policy/);
  assert.match(srSla.textContent, /UK business hours/);
  assert.match(srSla.textContent, /Near breach/);
  assert.match(srSla.textContent, /Pause history/);
  await waitFor(() => !document.querySelector('.modal.show') || document.querySelector('.modal.show').textContent.includes('SR-000900'));

  await renderChangeDetailPage({ params: { id: 'chg_sla' }, path: '/changes/chg_sla', query: {}, isCurrent: () => true });
  const changeSla = await waitFor(() => document.querySelector('[data-change-sla]'));
  assert.match(changeSla.textContent, /Implementation target 360 min/);
  assert.match(changeSla.textContent, /Change policy/);
  assert.match(changeSla.textContent, /UK business hours/);
  assert.match(changeSla.textContent, /Pause history/);
  assert.match(changeSla.textContent, /submitted/);
});
