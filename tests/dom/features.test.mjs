import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor, sleep } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderChangeNewPage } = await import('../../public/assets/js/ui/tiny-tickets/change-new.js');
const { renderChangeTemplatesPage } = await import('../../public/assets/js/ui/tiny-tickets/change-templates.js');
const { renderChangeCalendarPage } = await import('../../public/assets/js/ui/tiny-tickets/change-calendar.js');
const { renderImprovementPage } = await import('../../public/assets/js/ui/tiny-tickets/improvement.js');
const { renderFeedbackPage } = await import('../../public/assets/js/ui/tiny-tickets/feedback.js');
const { renderTenantsPage } = await import('../../public/assets/js/ui/core/tenants.js');
const { renderCustomersPage } = await import('../../public/assets/js/ui/tiny-tickets/customers.js');
const { renderDcimPage } = await import('../../public/assets/js/ui/tiny-tickets/dcim.js');
const { renderViewsPage } = await import('../../public/assets/js/ui/tiny-tickets/views.js');
const { renderReportsPage } = await import('../../public/assets/js/ui/tiny-tickets/reports.js');
const { renderServicesPage, renderServiceProfilePage } = await import('../../public/assets/js/ui/tiny-tickets/services.js');
const { renderOperationsPage } = await import('../../public/assets/js/ui/tiny-tickets/operations.js');
const { renderTicketsPage } = await import('../../public/assets/js/ui/tiny-tickets/tickets.js');

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

function baseMeta() {
  return {
    app: { name: 'Tiny Tickets', version: '1.5.0' },
    roles: [
      { id: 'core:tenant_administrator', label: 'Tenant Administrator' },
      { id: 'app:tiny_tickets:incident_coordinator', label: 'Incident Coordinator' },
      { id: 'app:tiny_tickets:incident_manager', label: 'Incident Manager' },
      { id: 'app:tiny_tickets:change_manager', label: 'Change Manager' },
      { id: 'app:tiny_tickets:service_requester', label: 'Service Requester' },
    ],
    groups: [{ id: 'grp_1', name: 'Service Desk', active: true }],
    assignableUsers: [{ id: 'usr_tessa', name: 'Tessa Admin', active: true }],
    assets: [{ id: 'ast_1', ciNumber: 'CI-000001', name: 'Payroll Service', label: 'CI-000001 - Payroll Service', active: true }],
    ownedAssets: [],
    timezones: ['UTC'],
    assetTypes: [
      { id: 'service', label: 'Service' }, { id: 'server', label: 'Server' },
      { id: 'switch', label: 'Switch' }, { id: 'rack', label: 'Rack' }, { id: 'room', label: 'Room' },
    ],
    assetRacks: [{ id: 'rack_1', label: 'CI-000002 - LDN-A01' }],
    categories: [],
    complianceStatuses: [],
    changeTypes: [
      { id: 'standard', label: 'Standard change', color: 'success', icon: 'bi-check2-circle' },
      { id: 'normal', label: 'Normal change', color: 'primary', icon: 'bi-arrow-left-right' },
      { id: 'emergency', label: 'Emergency change', color: 'danger', icon: 'bi-lightning-charge-fill' },
    ],
    changeRisks: [{ id: 'low', label: 'Low', color: 'success' }, { id: 'medium', label: 'Medium', color: 'info' }, { id: 'high', label: 'High', color: 'warning' }],
    changeImpacts: [{ id: 'low', label: 'Low - minimal', shortLabel: 'Low' }, { id: 'medium', label: 'Medium - noticeable', shortLabel: 'Medium' }],
    changeCategories: [{ id: 'service', label: 'Service / process' }, { id: 'other', label: 'Other' }],
    improvementSources: [],
  };
}

const changeTemplateForm = {
  id: 'change',
  fields: [
    { name: 'title', label: 'Change title', type: 'text', col: 12, required: true, minLength: 5, maxLength: 160 },
    { name: 'type', label: 'Change type', type: 'select', col: 6, optionsSource: 'changeTypes', default: 'normal' },
    { name: 'risk', label: 'Risk level', type: 'select', col: 6, optionsSource: 'changeRisks', default: 'medium' },
    { name: 'impact', label: 'Business impact', type: 'select', col: 6, optionsSource: 'changeImpacts', labelKey: 'shortLabel', default: 'medium' },
    { name: 'category', label: 'Category', type: 'select', col: 6, optionsSource: 'changeCategories', default: 'other' },
    { name: 'description', label: 'What is changing?', type: 'textarea', col: 12 },
    { name: 'reason', label: 'Reason', type: 'textarea', col: 12 },
    { name: 'plannedStart', label: 'Planned start', type: 'datetime-local', col: 6 },
    { name: 'plannedEnd', label: 'Planned end', type: 'datetime-local', col: 6 },
    { name: 'assetIds', label: 'Affected CIs', type: 'checkbox-group', col: 12, optionsSource: 'assets' },
    { name: 'implementationPlan', label: 'Implementation plan', type: 'textarea', col: 12 },
    { name: 'rollbackPlan', label: 'Rollback plan', type: 'textarea', col: 12 },
    { name: 'testPlan', label: 'Test plan', type: 'textarea', col: 12 },
  ],
};

const calendarWindowForm = {
  id: 'change_calendar_window',
  fields: [
    { name: 'name', label: 'Name', type: 'text', col: 8, required: true },
    { name: 'type', label: 'Type', type: 'select', col: 4, default: 'freeze', options: [{ value: 'freeze', label: 'Change freeze' }, { value: 'maintenance', label: 'Maintenance window' }] },
    { name: 'start', label: 'Start (UTC)', type: 'datetime-local', col: 6, required: true },
    { name: 'end', label: 'End (UTC)', type: 'datetime-local', col: 6, required: true },
    { name: 'assetIds', label: 'Applies to CIs', type: 'checkbox-group', col: 12, optionsSource: 'assets' },
    { name: 'description', label: 'Description', type: 'textarea', col: 12 },
  ],
};

const pirForm = {
  id: 'pir',
  fields: [
    { name: 'ticketId', label: 'Linked incident', type: 'select', col: 8 },
    { name: 'status', label: 'Status', type: 'select', col: 4, default: 'draft', options: [{ value: 'draft', label: 'Draft' }, { value: 'published', label: 'Published' }] },
    { name: 'title', label: 'PIR title', type: 'text', col: 8 },
    { name: 'facilitatorId', label: 'Facilitator', type: 'select', col: 4, optionsSource: 'assignableUsers', emptyOption: 'Not assigned' },
    { name: 'summary', label: 'Summary', type: 'textarea', col: 12 },
    { name: 'timelineNotes', label: 'Timeline', type: 'textarea', col: 12 },
    { name: 'rootCause', label: 'Root cause', type: 'textarea', col: 12 },
    { name: 'whatWentWell', label: 'What went well', type: 'textarea', col: 6 },
    { name: 'whatWentPoorly', label: 'What went poorly', type: 'textarea', col: 6 },
    { name: 'lessonsLearned', label: 'Lessons learned', type: 'textarea', col: 12 },
  ],
};

const improvementActionForm = {
  id: 'improvement_action',
  fields: [
    { name: 'title', label: 'Action title', type: 'text', col: 8, required: true, minLength: 5, maxLength: 160 },
    { name: 'sourceType', label: 'Source', type: 'select', col: 4, default: 'other', options: [{ value: 'pir', label: 'Post-incident review' }, { value: 'feedback', label: 'Customer feedback' }, { value: 'other', label: 'Other' }] },
    { name: 'sourceLabel', label: 'Source reference', type: 'text', col: 6 },
    { name: 'sourceId', label: 'Source record id', type: 'text', col: 6 },
    { name: 'priority', label: 'Priority', type: 'select', col: 4, default: 'medium', options: [{ value: 'low', label: 'Low' }, { value: 'medium', label: 'Medium' }, { value: 'high', label: 'High' }] },
    { name: 'status', label: 'Status', type: 'select', col: 4, default: 'open', options: [{ value: 'open', label: 'Open' }, { value: 'in_progress', label: 'In progress' }, { value: 'done', label: 'Done' }] },
    { name: 'ownerId', label: 'Owner', type: 'select', col: 4, optionsSource: 'assignableUsers', emptyOption: 'Unassigned' },
    { name: 'dueDate', label: 'Due date', type: 'date', col: 4 },
    { name: 'benefit', label: 'Expected benefit', type: 'text', col: 8 },
    { name: 'description', label: 'Description', type: 'textarea', col: 12 },
    { name: 'progressNotes', label: 'Progress notes', type: 'textarea', col: 12 },
  ],
};

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator' };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('change creation applies a template: prefilled fields, placeholder replacement, next UTC window and templateId submit', async () => {
  const template = {
    id: 'ctpl_1', name: 'Monthly OS patching', version: 2, active: true, preApproved: true,
    description: 'Standard patching template', changeType: 'standard', risk: 'low', impact: 'low', category: 'service',
    titleTemplate: 'Monthly OS patching - ${service}',
    descriptionTemplate: 'Apply the approved patch baseline on ${date}.',
    reasonTemplate: 'Maintain vendor support compliance.',
    implementationPlan: 'Run the documented patch procedure and verify health.',
    rollbackPlan: 'Restore the pre-patch snapshot if checks fail.',
    testPlan: 'Verify monitoring and application health checks.',
    scheduleDay: 6, scheduleStartTime: '22:00', scheduleDurationMinutes: 240,
  };
  let createdPayload = null;
  let fetchedTemplates = 0;
  stubDataSource({
    getForm: async (name) => (name === 'change' ? changeTemplateForm : { fields: [] }),
    listChangeTemplates: async () => { fetchedTemplates++; return [template]; },
    getChangeCalendar: async () => ({ changes: [], windows: [{ id: 'cw_1', name: 'Year-end freeze', type: 'freeze', typeLabel: 'Change freeze', start: '2020-01-01T00:00:00Z', end: '2030-01-01T00:00:00Z', appliesToAll: true, assets: [] }] }),
    createChange: async (payload) => { createdPayload = payload; return { id: 'chg_new', reference: 'CHG-000042', status: 'approved' }; },
  });
  await renderChangeNewPage({ query: {}, params: {}, isCurrent: () => true });
  const select = await waitFor(() => document.querySelector('#change-template-select'));
  assert.equal(fetchedTemplates, 1);
  assert.match(select.textContent, /Monthly OS patching.*pre-approved standard/);
  assert.equal(document.querySelectorAll('#new-change-card [data-field]').length, 13);

  // Select the template and verify FormRenderer.setValues updated every field.
  select.value = 'ctpl_1';
  select.dispatchEvent(new Event('change', { bubbles: true }));
  const field = (name) => document.querySelector(`[data-field="${name}"]`);
  assert.equal(field('type').querySelector('select').value, 'standard');
  assert.equal(field('risk').querySelector('select').value, 'low');
  assert.match(field('title').querySelector('input').value, /^Monthly OS patching - /);
  assert.match(field('description').querySelector('textarea').value, /Apply the approved patch baseline on \d{4}-\d{2}-\d{2}\./);
  assert.equal(field('reason').querySelector('textarea').value, 'Maintain vendor support compliance.');
  assert.equal(field('implementationPlan').querySelector('textarea').value, 'Run the documented patch procedure and verify health.');
  const start = field('plannedStart').querySelector('input').value;
  const end = field('plannedEnd').querySelector('input').value;
  assert.match(start, /^\d{4}-\d{2}-\d{2}T22:00$/);
  assert.ok(end > start, 'template window end is after start');
  assert.match(document.querySelector('#change-template-notice').textContent, /pre-approved/i);

  // Selecting an affected CI after applying the template updates the placeholder text on re-apply.
  field('assetIds').querySelector('input[type="checkbox"]').checked = true;
  select.value = '';
  select.dispatchEvent(new Event('change', { bubbles: true }));
  select.value = 'ctpl_1';
  select.dispatchEvent(new Event('change', { bubbles: true }));
  assert.match(field('title').querySelector('input').value, /Payroll Service/);

  // Nearby calendar shows the freeze window and warns for that day.
  await waitFor(() => document.querySelector('[data-change-calendar]').textContent.includes('Year-end freeze'));
  assert.ok(document.querySelector('[data-change-calendar]').textContent.includes('Change freeze'));

  document.querySelector('#new-change-card form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdPayload !== null);
  await waitFor(() => dom.window.location.hash === '#/changes/chg_new');
  assert.equal(createdPayload.templateId, 'ctpl_1');
  assert.equal(createdPayload.type, 'standard');
  assert.match(createdPayload.title, /Payroll Service/);
  assert.deepEqual(createdPayload.assetIds, ['ast_1']);
  assert.match(createdPayload.plannedStart, /^\d{4}-\d{2}-\d{2}T22:00:00\.000Z$/);
  assert.equal(dom.window.location.hash, '#/changes/chg_new');
});

test('change templates page lists templates and edits one through the data-driven modal', async () => {
  const templates = [{
    id: 'ctpl_1', name: 'Monthly OS patching', description: 'Standard patching', changeType: 'standard', changeTypeLabel: 'Standard change',
    risk: 'low', riskLabel: 'Low', impact: 'low', impactLabel: 'Low', category: 'service', categoryLabel: 'Service / process',
    preApproved: true, active: true, version: 3, scheduleDay: 6, scheduleStartTime: '22:00', scheduleDurationMinutes: 240,
    scheduleLabel: 'Sat 22:00 UTC - 4h', titleTemplate: 'Monthly OS patching - ${service}',
    descriptionTemplate: 'Apply patch baseline.', reasonTemplate: 'Compliance.', implementationPlan: 'Patch and verify.',
    rollbackPlan: 'Restore snapshot.', testPlan: 'Check monitoring.',
  }];
  const updates = [];
  stubDataSource({
    listChangeTemplates: async () => templates,
    getForm: async (name) => {
      assert.equal(name, 'change_template');
      return { id: 'change_template', fields: [
        { name: 'name', label: 'Template name', type: 'text', col: 6, required: true },
        { name: 'changeType', label: 'Change type', type: 'select', col: 6, optionsSource: 'changeTypes' },
        { name: 'risk', label: 'Risk', type: 'select', col: 6, optionsSource: 'changeRisks' },
        { name: 'impact', label: 'Impact', type: 'select', col: 6, optionsSource: 'changeImpacts', labelKey: 'shortLabel' },
        { name: 'category', label: 'Category', type: 'select', col: 6, optionsSource: 'changeCategories' },
        { name: 'description', label: 'Description', type: 'textarea', col: 12 },
        { name: 'titleTemplate', label: 'Title', type: 'text', col: 12 },
        { name: 'descriptionTemplate', label: 'Description', type: 'textarea', col: 12 },
        { name: 'reasonTemplate', label: 'Reason', type: 'textarea', col: 12 },
        { name: 'implementationPlan', label: 'Implementation', type: 'textarea', col: 12 },
        { name: 'rollbackPlan', label: 'Rollback', type: 'textarea', col: 12 },
        { name: 'testPlan', label: 'Test', type: 'textarea', col: 12 },
        { name: 'preApproved', label: 'Pre-approved', type: 'checkbox', switch: true, col: 12 },
        { name: 'scheduleDay', label: 'Weekday', type: 'select', col: 4, emptyOption: 'No recurring window', options: [{ value: '6', label: 'Saturday' }] },
        { name: 'scheduleStartTime', label: 'Start', type: 'text', col: 4 },
        { name: 'scheduleDurationMinutes', label: 'Duration', type: 'number', col: 4 },
      ] };
    },
    updateChangeTemplate: async (id, payload) => { updates.push({ id, payload }); return { ...templates[0], ...payload, version: 4 }; },
  });
  await renderChangeTemplatesPage({ query: {}, params: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-template-id="ctpl_1"]'));
  assert.match(card.textContent, /Monthly OS patching/);
  assert.match(card.textContent, /Pre-approved/);
  assert.match(card.textContent, /Sat 22:00 UTC - 4h/);
  card.querySelector('[data-action="edit-template"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  const nameInput = modal.querySelector('input[name="name"]');
  assert.equal(nameInput.value, 'Monthly OS patching');
  assert.equal(modal.querySelector('select[name="changeType"]').value, 'standard');
  assert.equal(modal.querySelector('input[name="preApproved"]').checked, true);
  assert.equal(modal.querySelector('select[name="scheduleDay"]').value, '6');
  nameInput.value = 'Monthly OS patching (updated)';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => updates.length === 1);
  assert.equal(updates[0].id, 'ctpl_1');
  assert.equal(updates[0].payload.name, 'Monthly OS patching (updated)');
  assert.equal(updates[0].payload.scheduleDay, 6);
  assert.equal(updates[0].payload.scheduleDurationMinutes, 240);
  assert.equal(updates[0].payload.preApproved, true);
  await waitFor(() => !document.querySelector('.modal.show'));
});

test('change calendar renders a month grid with freeze/maintenance windows and creates a window via modal', async () => {
  const calls = [];
  const windows = [{ id: 'cw_1', name: 'Year-end change freeze', type: 'freeze', typeLabel: 'Change freeze', start: '2028-03-01T00:00:00.000Z', end: '2028-03-05T00:00:00.000Z', description: 'No production changes.', assetIds: [], assets: [], appliesToAll: true, active: true }];
  const changes = [{ id: 'chg_1', reference: 'CHG-000001', title: 'Payroll upgrade', status: 'approved', statusLabel: 'Approved', statusColor: 'success', plannedStart: '2028-03-02T10:00:00.000Z', plannedEnd: '2028-03-02T12:00:00.000Z', hasFreezeConflict: true, hasCollisions: false }];
  stubDataSource({
    getChangeCalendar: async (from, to) => { calls.push({ from, to }); return { from, to, changes, windows }; },
    getForm: async (name) => {
      assert.equal(name, 'change_calendar_window');
      return calendarWindowForm;
    },
    createCalendarWindow: async (payload) => { calls.push({ create: payload }); return { id: 'cw_2', ...payload, name: payload.name, assets: [], appliesToAll: true }; },
  });
  await renderChangeCalendarPage({ query: { month: '2028-03' }, params: {}, isCurrent: () => true });
  assert.match(document.querySelector('[data-calendar-month]').textContent, /March 2028/);
  assert.equal(document.querySelectorAll('.tt-cal-day').length, 42);
  assert.equal(document.querySelectorAll('.tt-cal-day-outside').length, 5 + 3 + 3, 'grid includes adjacent month days'); // grid starts Mon Feb 28 2028; 42 days ends Apr 9
  const freezeDay = document.querySelector('[data-cal-day="2028-03-02"]');
  assert.match(freezeDay.textContent, /Year-end change freeze/);
  assert.match(freezeDay.textContent, /CHG-000001/);
  assert.ok(freezeDay.querySelector('a[href="#/changes/chg_1"]'));
  assert.match(document.querySelector('[data-calendar-windows]').textContent, /Applies to every CI/);
  assert.equal(calls[0].from, '2028-02-28');
  assert.equal(calls[0].to, '2028-04-09');

  document.querySelector('[data-action="new-window"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('input[name="name"]').value = 'Easter maintenance';
  modal.querySelector('select[name="type"]').value = 'maintenance';
  modal.querySelector('input[name="start"]').value = '2028-03-24T22:00';
  modal.querySelector('input[name="end"]').value = '2028-03-25T02:00';
  modal.querySelector('textarea[name="description"]').value = 'Patch window';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => calls.some((c) => c.create));
  const created = calls.find((c) => c.create).create;
  assert.equal(created.name, 'Easter maintenance');
  assert.equal(created.type, 'maintenance');
  assert.equal(created.start, '2028-03-24T22:00:00.000Z');
  assert.equal(created.end, '2028-03-25T02:00:00.000Z');
  assert.equal(created.description, 'Patch window');
});

test('continual improvement page shows CSAT/PIR/actions and edits actions and creates PIRs in modals', async () => {
  const feedback = {
    items: [
      { id: 'fbk_1', ticketId: 'tkt_1', ticketNumber: 'INC-000001', ticketTitle: 'VPN issue', status: 'submitted', score: 5, resolved: true, comment: 'Fast fix', consentContact: true, submittedAt: '2028-03-02T10:00:00.000Z' },
      { id: 'fbk_2', ticketId: 'tkt_2', ticketNumber: 'INC-000002', ticketTitle: 'Printer issue', status: 'pending', expiresAt: '2020-01-01T00:00:00.000Z', expired: true },
    ],
    summary: { total: 2, responses: 1, pending: 1, averageScore: 5, satisfactionPercent: 100, resolvedOnFirstContactPercent: 100, byScore: { 1: 0, 2: 0, 3: 0, 4: 0, 5: 1 } },
  };
  let pirs = [{ id: 'pir_1', ticketId: 'tkt_1', ticketNumber: 'INC-000001', title: 'PIR - core link failure', status: 'draft', statusLabel: 'Draft', rootCause: 'Stale config', facilitatorName: 'Tessa Admin', updatedAt: '2028-03-02T10:00:00.000Z' }];
  let actionsData = {
    items: [{ id: 'imp_1', title: 'Add config validation gate', description: 'Validate config before push', sourceType: 'pir', sourceLabel: 'INC-000001', priority: 'high', status: 'open', ownerName: 'Tessa Admin', dueDate: '2020-01-31', overdue: true, benefit: 'Prevent outages' }],
    summary: { total: 1, open: 1, inProgress: 0, done: 0, overdue: 1, bySource: { pir: 1 } },
  };
  const updates = [];
  const createdPirs = [];
  stubDataSource({
    listFeedback: async () => feedback,
    listPirs: async () => pirs,
    listImprovementActions: async () => actionsData,
    getForm: async (name) => (name === 'pir' ? pirForm : improvementActionForm),
    listTickets: async (params) => (params.status === 'resolved'
      ? { rows: [{ id: 'tkt_1', number: 'INC-000001', title: 'Core link failure', status: 'resolved' }] }
      : { rows: [{ id: 'tkt_2', number: 'INC-000002', title: 'Slow laptop', status: 'closed' }] }),
    updateImprovementAction: async (id, payload) => { updates.push({ id, payload }); actionsData = { ...actionsData, items: actionsData.items.map((a) => a.id === id ? { ...a, ...payload } : a) }; return actionsData.items[0]; },
    createPir: async (payload) => { createdPirs.push(payload); const created = { id: 'pir_2', ...payload, ticketNumber: 'INC-000001', statusLabel: 'Draft', updatedAt: new Date().toISOString() }; pirs = [created, ...pirs]; return created; },
  });
  await renderImprovementPage({ query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-feedback-id="fbk_1"]'));
  assert.match(document.body.textContent, /CSAT average/);
  assert.match(document.body.textContent, /5 \/ 5/);
  assert.match(document.body.textContent, /INC-000001/);
  assert.match(document.body.textContent, /Fast fix/);
  assert.match(document.body.textContent, /Requester consented to follow-up contact/);
  assert.match(document.body.textContent, /PIR - core link failure/);
  assert.match(document.body.textContent, /Add config validation gate/);
  assert.ok(document.querySelector('#improvement-actions-table').closest('.bootstrap-table'), 'improvement register uses bootstrap-table');
  const actionRow = document.querySelector('tr[data-improvement-action-id="imp_1"]');
  assert.ok(actionRow.classList.contains('table-danger'), 'overdue action row is highlighted');
  assert.ok(actionRow.classList.contains('tt-row-clickable'), 'improvement row is clickable');

  // Edit an improvement action.
  document.querySelector('[data-action="edit-action"][data-action-id="imp_1"]').click();
  const actionModal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(actionModal.querySelector('input[name="title"]').value, 'Add config validation gate');
  assert.equal(actionModal.querySelector('select[name="status"]').value, 'open');
  actionModal.querySelector('select[name="status"]').value = 'in_progress';
  actionModal.querySelector('input[name="title"]').value = 'Add config validation gate (phase 2)';
  actionModal.querySelector('[data-modal-submit]').click();
  await waitFor(() => updates.length === 1);
  assert.equal(updates[0].id, 'imp_1');
  assert.equal(updates[0].payload.status, 'in_progress');
  assert.equal(updates[0].payload.title, 'Add config validation gate (phase 2)');
  await waitFor(() => !document.querySelector('.modal.show'));

  // New PIR modal lists resolved and closed incidents and submits.
  document.querySelector('[data-action="new-pir"]').click();
  const pirModal = await waitFor(() => document.querySelector('.modal.show'));
  const ticketSelect = pirModal.querySelector('select[name="ticketId"]');
  await waitFor(() => ticketSelect.options.length >= 2);
  assert.ok(Array.from(ticketSelect.options).some((o) => o.value === 'tkt_1' && /INC-000001/.test(o.textContent)));
  assert.ok(Array.from(ticketSelect.options).some((o) => o.value === 'tkt_2' && /INC-000002/.test(o.textContent)));
  ticketSelect.value = 'tkt_2';
  pirModal.querySelector('input[name="title"]').value = 'PIR - slow laptop';
  pirModal.querySelector('textarea[name="rootCause"]').value = 'Disk encryption overhead';
  pirModal.querySelector('[data-modal-submit]').click();
  await waitFor(() => createdPirs.length === 1);
  assert.equal(createdPirs[0].ticketId, 'tkt_2');
  assert.equal(createdPirs[0].title, 'PIR - slow laptop');
  assert.equal(createdPirs[0].rootCause, 'Disk encryption overhead');
  await waitFor(() => document.body.textContent.includes('PIR - slow laptop'));
});

test('public feedback page validates scores, submits one response and shows already-submitted state', async () => {
  const submissions = [];
  stubDataSource({
    getFeedback: async () => ({ ticketNumber: 'INC-000007', ticketTitle: 'Email delivery issue', alreadySubmitted: false, score: null, comment: null }),
    submitFeedback: async (token, payload) => { submissions.push({ token, payload }); return { submitted: true, score: payload.score, ticketNumber: 'INC-000007' }; },
  });
  renderFeedbackPage({ query: { token: 'signed.token' } });
  const form = await waitFor(() => document.querySelector('#feedback-form'));
  assert.match(document.body.textContent, /INC-000007/);
  assert.match(document.body.textContent, /Email delivery issue/);

  // Missing score is blocked client-side with an inline error.
  form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => !form.querySelector('[data-feedback-error]').classList.contains('d-none'));
  assert.equal(submissions.length, 0);
  assert.match(form.querySelector('[data-feedback-error]').textContent, /score/i);

  form.querySelector('input[name="score"][value="4"]').checked = true;
  form.querySelector('input[name="score"][value="4"]').dispatchEvent(new Event('change', { bubbles: true }));
  form.querySelector('#feedback-resolved').value = 'yes';
  form.querySelector('#feedback-comment').value = 'Quick resolution, thanks.';
  form.querySelector('#feedback-consent').checked = true;
  form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => submissions.length === 1);
  assert.equal(submissions[0].token, 'signed.token');
  assert.deepEqual(submissions[0].payload, { score: 4, resolved: true, comment: 'Quick resolution, thanks.', consentContact: true });
  await waitFor(() => document.body.textContent.includes('Thank you for your feedback'));
  assert.match(document.body.textContent, /INC-000007/);
  assert.match(document.body.textContent, /4 \/ 5/);

  // Already-submitted response cannot be resubmitted.
  stubDataSource({
    getFeedback: async () => ({ ticketNumber: 'INC-000008', ticketTitle: 'VPN issue', alreadySubmitted: true, score: 5, comment: 'Great support' }),
  });
  renderFeedbackPage({ query: { token: 'other.token' } });
  await waitFor(() => document.body.textContent.includes('Thank you for your feedback'));
  assert.match(document.body.textContent, /INC-000008/);
  assert.match(document.body.textContent, /Great support/);
  assert.equal(document.querySelector('#feedback-form'), null);

  // Expired token returns a clean public error state.
  stubDataSource({ getFeedback: async () => { const error = new Error('This feedback link has expired.'); error.status = 410; throw error; } });
  renderFeedbackPage({ query: { token: 'expired.token' } });
  await waitFor(() => document.body.textContent.includes('This feedback link could not be used'));
  assert.match(document.body.textContent, /expired/i);
});

test('tenants page exports bundles and validates/clones a pasted bundle from the transfer modal', async () => {
  store.state.user = { id: 'usr_master', name: 'Master Admin', email: 'master@example.com', roles: ['core:master_administrator'], roleLabel: 'Master Administrator' };
  store.state.permissions = ['*'];
  const exportCalls = [];
  const cloneCalls = [];
  const context = { user: store.state.user, tenant: store.state.tenant, tenants: [], permissions: ['*'], meta: baseMeta(), csrfToken: 'csrf-test' };
  stubDataSource({
    listTenants: async () => ({ total: 1, rows: [{ id: 'ten_demo', name: 'Northwind Demo', slug: 'northwind-demo', isCurrent: true, supportEmail: 'help@example.com', timezone: 'UTC', timezoneLabel: 'UTC', brandColor: '#4f8cff', createdLabel: 'Today' }] }),
    exportTenant: async (id, params) => { exportCalls.push({ id, params }); return { format: 'tiny-tickets-tenant', schemaVersion: 1, sections: {} }; },
    cloneTenant: async (payload) => { cloneCalls.push(payload); return { dryRun: payload.dryRun, tenant: { name: payload.name || 'Northwind (copy)', slug: payload.slug || 'northwind-copy' }, counts: { groups: 2, users: 1, tickets: 3 }, warnings: ['Sample warning'] }; },
    getContext: async () => context,
  });
  await renderTenantsPage({ query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-action="export-tenant"]'));
  assert.match(document.querySelector('[data-page-title]').textContent, /Tenants & workspaces/);
  assert.match(document.querySelector('[data-page-subtitle]').textContent, /Current workspace: Northwind Technology Group \(northwind-tech\)/);
  assert.ok(document.querySelector('[data-action="clone-bundle"]'));
  assert.ok(document.querySelector('[data-action="import-tenant"]'));
  assert.ok(document.querySelector('[data-action="add-demo-tenant"]'));

  // Export blueprint triggers the API and a JSON download (stub anchor click
  // so jsdom does not log an unimplemented blob navigation).
  const anchorClick = dom.window.HTMLAnchorElement.prototype.click;
  dom.window.HTMLAnchorElement.prototype.click = function stubAnchorClick() {};
  try {
    document.querySelector('[data-action="export-tenant"][data-mode="blueprint"]').click();
    await waitFor(() => exportCalls.length === 1);
    assert.equal(exportCalls[0].id, 'ten_demo');
    assert.equal(exportCalls[0].params.mode, 'blueprint');
    await waitFor(() => document.body.textContent.includes('Export ready'));
  } finally {
    dom.window.HTMLAnchorElement.prototype.click = anchorClick;
  }

  // Clone modal: paste a bundle, dry-run validate, then execute with confirmation.
  document.querySelector('[data-action="clone-bundle"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /never contain password hashes/i);
  const bundle = { format: 'tiny-tickets-tenant', schemaVersion: 1, mode: 'blueprint', source: { name: 'Northwind Demo', slug: 'northwind-demo' }, sections: { tenant: { name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC' } } };
  modal.querySelector('#transfer-json').value = JSON.stringify(bundle);
  modal.querySelector('#transfer-name').value = 'Northwind Staging';
  modal.querySelector('#transfer-slug').value = 'northwind-staging';

  // Invalid JSON shows an inline error and does not call the API.
  modal.querySelector('#transfer-json').value = '{not json';
  modal.querySelector('[data-transfer-action="validate"]').click();
  await waitFor(() => modal.querySelector('[data-transfer-result]').textContent.includes('not valid JSON'));
  assert.equal(cloneCalls.length, 0);

  modal.querySelector('#transfer-json').value = JSON.stringify(bundle);
  modal.querySelector('[data-transfer-action="validate"]').click();
  await waitFor(() => cloneCalls.length === 1);
  assert.equal(cloneCalls[0].dryRun, true);
  assert.equal(cloneCalls[0].name, 'Northwind Staging');
  assert.equal(cloneCalls[0].slug, 'northwind-staging');
  assert.equal(cloneCalls[0].includeUsers, true);
  assert.equal(cloneCalls[0].includeTransactions, true);
  assert.equal(cloneCalls[0].bundle.format, 'tiny-tickets-tenant');
  await waitFor(() => modal.querySelector('[data-transfer-result]').textContent.includes('Validation passed'));
  assert.match(modal.querySelector('[data-transfer-result]').textContent, /groups: 2/);
  assert.match(modal.querySelector('[data-transfer-result]').textContent, /Sample warning/);

  modal.querySelector('[data-transfer-action="run"]').click();
  const confirm = await waitFor(() => document.querySelector('.modal.show [data-confirm]'));
  confirm.click();
  await waitFor(() => cloneCalls.length === 2);
  assert.equal(cloneCalls[1].dryRun, false);
  await waitFor(() => modal.querySelector('[data-transfer-result]').textContent.includes('Import completed'));
  await waitFor(() => document.body.textContent.includes('Tenant cloned'));
});


test('customers page lists organisations/contacts/sites/contracts and creates/edits via data-driven modals', async () => {
  store.state.meta = {
    ...baseMeta(),
    customerOrganisations: [{ id: 'org_1', label: 'Contoso Ltd (CONTOSO)' }],
    customerContacts: [{ id: 'ctc_1', label: 'Cora Customer - cora@contoso.example' }],
    customerSites: [{ id: 'site_1', label: 'London HQ - London' }],
    contracts: [{ id: 'ctr_1', label: 'CTR-001 - Premium (active)' }],
    serviceHours: [{ id: '24x7', label: '24x7' }, { id: 'Mon-Fri 08:00-18:00', label: 'Mon-Fri 08:00-18:00' }],
    availabilityTargets: [{ id: '99.9% monthly', label: '99.9% monthly' }, { id: '99.5% monthly', label: '99.5% monthly' }],
  };
  let organisations = [{
    id: 'org_1', name: 'Contoso Ltd', code: 'CONTOSO', status: 'active', accountManagerId: 'usr_tessa', accountManagerName: 'Tessa Admin',
    description: 'Main customer', contactCount: 1, siteCount: 1, contractCount: 1, source: 'ldap', directoryScope: 'dc=contoso,dc=example',
  }];
  let contacts = [{
    id: 'ctc_1', organisationId: 'org_1', organisationName: 'Contoso Ltd', userId: '', userName: null, name: 'Cora Customer',
    email: 'cora@contoso.example', jobTitle: 'Operations Director', phone: '+44 20 1234', location: 'London HQ',
    preferredContactMethod: 'email', vip: true, active: true, source: 'ldap', notes: '',
  }];
  const sites = [{ id: 'site_1', organisationId: 'org_1', organisationName: 'Contoso Ltd', name: 'London HQ', country: 'United Kingdom', location: 'London', timezone: 'Europe/London', serviceHours: '24x7', active: true, address: '1 Street' }];
  const contracts = [{
    id: 'ctr_1', organisationId: 'org_1', organisationName: 'Contoso Ltd', name: 'Premium Support', reference: 'CTR-001',
    status: 'active', startDate: '2026-01-01', endDate: '2026-12-31', serviceHours: '24x7', availabilityTarget: '99.9% monthly',
    incidentResponseMinutes: 15, incidentResolutionMinutes: 120, coveredAssetIds: [], coveredAssetCount: 0,
    ownerId: '', ownerName: 'Unassigned', notes: '',
  }];
  const created = [];
  const updated = [];
  const orgForm = { id: 'customer_organisation', fields: [
    { name: 'name', label: 'Organisation name', type: 'text', col: 8, required: true },
    { name: 'code', label: 'Code', type: 'text', col: 4 },
    { name: 'status', label: 'Status', type: 'select', col: 4, default: 'active', options: [{ value: 'active', label: 'Active' }, { value: 'inactive', label: 'Inactive' }] },
    { name: 'accountManagerId', label: 'Account manager', type: 'select', col: 8, optionsSource: 'assetOwners', emptyOption: 'Unassigned' },
    { name: 'description', label: 'Description', type: 'textarea', col: 12 },
  ] };
  const contractForm = { id: 'customer_contract', fields: [
    { name: 'organisationId', label: 'Organisation', type: 'select', col: 6, required: true, optionsSource: 'customerOrganisations', emptyOption: 'Select...' },
    { name: 'name', label: 'Contract name', type: 'text', col: 6, required: true },
    { name: 'reference', label: 'Reference', type: 'text', col: 6 },
    { name: 'serviceHours', label: 'Support hours', type: 'select', col: 6, optionsSource: 'serviceHours', emptyOption: 'Not set' },
    { name: 'availabilityTarget', label: 'Availability target', type: 'select', col: 6, optionsSource: 'availabilityTargets', emptyOption: 'Not set' },
  ] };
  const contactForm = { id: 'customer_contact', fields: [
    { name: 'organisationId', label: 'Organisation', type: 'select', col: 6, required: true, optionsSource: 'customerOrganisations', emptyOption: 'Select...' },
    { name: 'userId', label: 'Linked tenant user', type: 'select', col: 6, optionsSource: 'assignableUsers', emptyOption: 'Not linked' },
    { name: 'name', label: 'Full name', type: 'text', col: 6, required: true },
    { name: 'email', label: 'Email', type: 'email', col: 6, required: true },
    { name: 'jobTitle', label: 'Job title', type: 'text', col: 4 },
    { name: 'phone', label: 'Phone', type: 'text', col: 4 },
    { name: 'location', label: 'Location', type: 'text', col: 4 },
    { name: 'preferredContactMethod', label: 'Preferred contact', type: 'select', col: 4, default: 'email', options: [{ value: 'email', label: 'Email' }, { value: 'phone', label: 'Phone' }] },
    { name: 'vip', label: 'VIP', type: 'checkbox', switch: true, col: 4 },
    { name: 'active', label: 'Active', type: 'checkbox', switch: true, col: 4 },
    { name: 'notes', label: 'Notes', type: 'textarea', col: 12 },
  ] };
  stubDataSource({
    listCustomerOrganisations: async () => organisations,
    listCustomerContacts: async () => contacts,
    listCustomerSites: async () => sites,
    listContracts: async () => contracts,
    getContext: async () => ({ user: store.state.user, tenant: store.state.tenant, permissions: store.state.permissions, meta: store.state.meta, csrfToken: 'csrf-test' }),
    getForm: async (name) => (name === 'customer_organisation' ? orgForm : name === 'customer_contract' ? contractForm : contactForm),
    createCustomerOrganisation: async (payload) => { created.push(payload); const row = { id: 'org_2', ...payload, status: 'active', accountManagerName: '', contactCount: 0, siteCount: 0, contractCount: 0, source: 'manual' }; organisations = [...organisations, row]; return row; },
    updateCustomerContact: async (id, payload) => { updated.push({ id, payload }); contacts = contacts.map((c) => (c.id === id ? { ...c, ...payload } : c)); return contacts.find((c) => c.id === id); },
  });

  await renderCustomersPage({ query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-customer-org-id="org_1"]'));
  assert.ok(document.querySelector('#customers-organisations-table').closest('.bootstrap-table'));
  assert.ok(document.querySelector('#customers-organisations-table').classList.contains('tt-table-stack'));
  assert.match(document.body.textContent, /Contoso Ltd/);
  assert.match(document.body.textContent, /LDAP scope/i);
  assert.match(document.body.textContent, /Tessa Admin/);
  assert.equal(document.querySelectorAll('[data-customer-tab]').length, 4);

  // New organisation modal -> create call.
  document.querySelector('[data-action="new-organisation"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('input[name="name"]').value = 'Fabrikam Ltd';
  modal.querySelector('input[name="code"]').value = 'FABRIKAM';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => created.length === 1);
  assert.equal(created[0].name, 'Fabrikam Ltd');
  assert.equal(created[0].code, 'FABRIKAM');
  await waitFor(() => !document.querySelector('.modal.show'));
  await waitFor(() => document.querySelector('[data-customer-org-id="org_2"]'));

  // Switch to contacts tab, display LDAP/VIP indicators, edit contact.
  document.querySelector('[data-customer-tab="contacts"]').click();
  await waitFor(() => document.querySelector('[data-customer-contact-id="ctc_1"]'));
  assert.ok(document.querySelector('#customers-contacts-table').closest('.bootstrap-table'));
  assert.match(document.body.textContent, /Cora Customer/);
  assert.match(document.body.textContent, /VIP/);
  assert.match(document.body.textContent, /LDAP/);
  document.querySelector('[data-action="edit-contact"][data-id="ctc_1"]').click();
  const contactModal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(contactModal.querySelector('select[name="organisationId"]').value, 'org_1');
  assert.equal(contactModal.querySelector('input[name="name"]').value, 'Cora Customer');
  assert.equal(contactModal.querySelector('input[name="vip"]').checked, true);
  contactModal.querySelector('input[name="jobTitle"]').value = 'Chief Operating Officer';
  contactModal.querySelector('[data-modal-submit]').click();
  await waitFor(() => updated.length === 1);
  assert.equal(updated[0].id, 'ctc_1');
  assert.equal(updated[0].payload.jobTitle, 'Chief Operating Officer');
  assert.equal(updated[0].payload.organisationId, 'org_1');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Sites and contracts tabs render their data/SLA overrides.
  document.querySelector('[data-customer-tab="sites"]').click();
  await waitFor(() => document.querySelector('[data-customer-site-id="site_1"]'));
  assert.ok(document.querySelector('#customers-sites-table').closest('.bootstrap-table'));
  assert.match(document.body.textContent, /London HQ/);
  document.querySelector('[data-customer-tab="contracts"]').click();
  await waitFor(() => document.querySelector('[data-customer-contract-id="ctr_1"]'));
  assert.ok(document.querySelector('#customers-contracts-table').closest('.bootstrap-table'));
  assert.match(document.body.textContent, /Premium Support/);
  assert.match(document.body.textContent, /Response: 15 min - Resolution: 120 min/);
  assert.match(document.body.textContent, /Covers all CIs/);
  // Support hours and availability targets are data-management selects, not free text.
  document.querySelector('[data-action="edit-contract"][data-id="ctr_1"]').click();
  const contractModal = await waitFor(() => document.querySelector('.modal.show'));
  const hoursSelect = contractModal.querySelector('select[name="serviceHours"]');
  const targetSelect = contractModal.querySelector('select[name="availabilityTarget"]');
  assert.ok(hoursSelect && targetSelect, 'contract hours/target fields are selects');
  assert.equal(hoursSelect.value, '24x7');
  assert.deepEqual(Array.from(hoursSelect.options).map((o) => o.value), ['', '24x7', 'Mon-Fri 08:00-18:00']);
  assert.deepEqual(Array.from(targetSelect.options).map((o) => o.value), ['', '99.9% monthly', '99.5% monthly']);
  assert.equal(targetSelect.value, '99.9% monthly');
  const cancelButtons = contractModal.querySelectorAll('[data-bs-dismiss="modal"]');
  cancelButtons[cancelButtons.length - 1].click();
  await waitFor(() => !document.querySelector('.modal.show'));
});

test('workspace settings page no longer mixes directory or role-mapping controls', async () => {
  store.state.meta = baseMeta();
  store.state.tenant = { id: 'ten_demo', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC', brandColor: '#4f8cff' };
  stubDataSource({
    listTenants: async () => ({ total: 1, rows: [{ id: 'ten_demo', name: 'Northwind Demo', slug: 'northwind-demo', isCurrent: true, supportEmail: '', timezone: 'UTC', timezoneLabel: 'UTC', brandColor: '#4f8cff', createdLabel: 'Today' }] }),
  });
  await renderTenantsPage({ query: {}, params: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('#tenants-table'));
  await sleep(60);
  assert.equal(document.querySelector('[data-action="edit-directory"]'), null, 'directory config lives under Authentication');
  assert.equal(document.querySelector('[data-action="edit-role-mappings"]'), null, 'role mappings live under Authentication');
  assert.match(document.body.textContent, /Authentication/);
});

test('workspace settings strict four-eyes toggle updates the current tenant', async () => {
  store.state.meta = baseMeta();
  store.state.user = { id: 'usr_tessa', name: 'Tessa Admin', email: 'tessa@example.test', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator' };
  store.state.permissions = ['core:admin.tenant'];
  store.state.tenant = { id: 'ten_demo', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC', brandColor: '#4f8cff', strictFourEyes: false };
  let currentTenant = store.state.tenant;
  const updates = [];
  const context = () => ({ user: store.state.user, tenant: currentTenant, tenants: [], permissions: ['core:admin.tenant'], meta: baseMeta(), csrfToken: 'csrf-test' });
  stubDataSource({
    listTenants: async () => ({ total: 1, rows: [{ ...currentTenant, isCurrent: true, supportEmail: '', timezoneLabel: 'UTC', createdLabel: 'Today' }] }),
    updateTenant: async (id, payload) => { updates.push({ id, payload }); currentTenant = { ...currentTenant, ...payload }; return currentTenant; },
    getContext: async () => context(),
    listWorkspacePlugins: async () => ({ canManage: false, plugins: [] }),
  });
  await renderTenantsPage({ query: {}, params: {}, isCurrent: () => true });
  const button = await waitFor(() => document.querySelector('[data-action="toggle-strict-four-eyes"]'));
  assert.match(button.textContent, /Strict four-eyes: Off/);
  assert.equal(button.getAttribute('aria-pressed'), 'false');
  assert.match(document.body.textContent, /When off \(default\), self-approval is blocked whenever another active human approver/);
  button.click();
  await waitFor(() => updates.length === 1);
  assert.deepEqual(updates[0], { id: 'ten_demo', payload: { strictFourEyes: true } });
  await waitFor(() => {
    const next = document.querySelector('[data-action="toggle-strict-four-eyes"]');
    return next && /Strict four-eyes: On/.test(next.textContent);
  });
  const toggled = document.querySelector('[data-action="toggle-strict-four-eyes"]');
  assert.equal(toggled.getAttribute('aria-pressed'), 'true');
  assert.equal(store.state.tenant.strictFourEyes, true);
  toggled.click();
  await waitFor(() => updates.length === 2);
  assert.deepEqual(updates[1], { id: 'ten_demo', payload: { strictFourEyes: false } });
});

test('DCIM empty slots create a new CI or place an existing/unracked CI from outside the rack', async () => {
  const assets = [
    { id: 'room_1', ciNumber: 'CI-000001', name: 'London DC1', type: 'room', country: 'United Kingdom', location: 'London DC1', isDecommissioned: false },
    { id: 'rack_1', ciNumber: 'CI-000002', name: 'LDN-A01', type: 'rack', roomId: 'room_1', rackCapacityU: 10, isDecommissioned: false },
    { id: 'sw_1', ciNumber: 'CI-000003', name: 'sw-a01', type: 'switch', rackId: 'rack_1', rackPositionU: 10, heightU: 1, isDecommissioned: false },
    { id: 'srv_unracked', ciNumber: 'CI-000050', name: 'new-spare-01', type: 'server', rackId: null, heightU: 1, hostname: 'spare-01.example', isDecommissioned: false },
    { id: 'srv_remote', ciNumber: 'CI-000051', name: 'remote-02', type: 'server', rackId: 'rack_other', rackPositionU: 2, heightU: 1, hostname: 'remote-02.example', isDecommissioned: false },
    { id: 'rack_other', ciNumber: 'CI-000004', name: 'MAN-B01', type: 'rack', roomId: 'room_2', rackCapacityU: 10, isDecommissioned: false },
  ];
  const createdPayloads = [];
  const updatePayloads = [];
  const assetForm = { id: 'asset', fields: [
    { name: 'name', label: 'Name', type: 'text', col: 6, required: true },
    { name: 'type', label: 'Type', type: 'select', col: 6, optionsSource: 'assetTypes', default: 'service' },
    { name: 'lifecycleStatus', label: 'Lifecycle', type: 'select', col: 4, default: 'active', options: [{ value: 'active', label: 'Active' }] },
    { name: 'criticality', label: 'Criticality', type: 'select', col: 4, default: 'medium', options: [{ value: 'medium', label: 'Medium' }] },
    { name: 'environment', label: 'Environment', type: 'select', col: 4, default: 'production', options: [{ value: 'production', label: 'Production' }] },
    { name: 'rackId', label: 'Rack', type: 'select', col: 6, optionsSource: 'assetRacks', emptyOption: 'Not racked' },
    { name: 'rackPositionU', label: 'Rack position U', type: 'number', col: 3, min: 1, max: 100 },
    { name: 'heightU', label: 'Height U', type: 'number', col: 3, min: 1, max: 100 },
  ] };
  stubDataSource({
    listAssets: async () => ({ rows: assets.map((a) => ({ ...a })) }),
    getForm: async (name) => { assert.equal(name, 'asset'); return assetForm; },
    createAsset: async (payload) => {
      createdPayloads.push(payload);
      const created = {
        id: 'srv_new', ciNumber: 'CI-000099', name: payload.name, type: payload.type,
        rackId: payload.rackId, rackPositionU: Number(payload.rackPositionU), heightU: Number(payload.heightU || 1), isDecommissioned: false,
      };
      assets.push(created);
      return created;
    },
    updateAsset: async (id, payload) => {
      updatePayloads.push({ id, payload });
      const target = assets.find((a) => a.id === id);
      if (target) Object.assign(target, payload);
      return { ...target };
    },
  });
  await renderDcimPage({ query: { country: 'United Kingdom', location: 'London DC1', room: 'room_1' }, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelectorAll('[data-dcim-rack]').length === 1);
  // Unracked devices are offered as a draggable pool; devices in other racks/rooms can also be placed.
  const unrackedPanel = document.querySelector('[data-dcim-unracked-panel]');
  assert.ok(unrackedPanel);
  assert.match(unrackedPanel.textContent, /new-spare-01/);
  assert.equal(unrackedPanel.querySelector('[data-asset-id="srv_unracked"]').getAttribute('draggable'), 'true');

  // Click an empty slot -> chooser modal with existing CI select + create action.
  const slotU5 = [...document.querySelectorAll('[data-dcim-rack="rack_1"] .tt-rack-slot')].find((s) => s.dataset.dropU === '5');
  assert.ok(slotU5.classList.contains('tt-rack-slot-action'));
  assert.equal(slotU5.querySelector('.tt-rack-slot-add') !== null, true);
  slotU5.click();
  const slotModal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(slotModal.querySelector('.modal-title').textContent, /LDN-A01 - U5/);
  assert.match(slotModal.textContent, /Create new CI in this slot/);
  assert.match(slotModal.textContent, /Unracked/);
  const placeOptions = Array.from(slotModal.querySelectorAll('#dcim-place-asset option')).map((o) => o.value);
  assert.ok(placeOptions.includes('srv_unracked'), 'unracked CI selectable');
  assert.ok(placeOptions.includes('srv_remote'), 'CI from another room/rack can be moved into the slot');

  // Create a new CI directly in the slot with prefilled rack/U values.
  slotModal.querySelector('[data-dcim-create-in-slot]').click();
  const formModal = await waitFor(() => {
    const nameInput = document.querySelector('.modal.show input[name="name"]');
    return nameInput ? nameInput.closest('.modal') : null;
  });
  assert.match(formModal.querySelector('.modal-title').textContent, /New CI in CI-000002 at U5/);
  assert.equal(formModal.querySelector('input[name="name"]').value, '');
  assert.equal(formModal.querySelector('select[name="type"]').value, 'server');
  assert.equal(formModal.querySelector('select[name="rackId"]').value, 'rack_1');
  assert.equal(formModal.querySelector('input[name="rackPositionU"]').value, '5');
  assert.equal(formModal.querySelector('input[name="heightU"]').value, '1');
  formModal.querySelector('input[name="name"]').value = 'new-srv-01';
  formModal.querySelector('[data-modal-submit]').click();
  await waitFor(() => createdPayloads.length === 1);
  assert.equal(createdPayloads[0].name, 'new-srv-01');
  assert.equal(createdPayloads[0].type, 'server');
  assert.equal(createdPayloads[0].rackId, 'rack_1');
  assert.equal(createdPayloads[0].rackPositionU, 5);
  assert.equal(createdPayloads[0].heightU, 1);
  await waitFor(() => document.querySelector('[data-dcim-rack="rack_1"] .tt-rack-node[data-asset-id="srv_new"]'));
  const newNode = document.querySelector('[data-dcim-rack="rack_1"] .tt-rack-node[data-asset-id="srv_new"]');
  assert.equal(newNode.style.gridRow, '6 / span 1'); // 10U rack: U5 is row 6
  assert.ok(newNode.classList.contains('tt-rack-node-moved'));

  // Place the unracked server in U3 through the same slot chooser with confirmation.
  const slotU3 = [...document.querySelectorAll('[data-dcim-rack="rack_1"] .tt-rack-slot')].find((s) => s.dataset.dropU === '3');
  slotU3.click();
  const slotModal2 = await waitFor(() => document.querySelector('.modal.show'));
  slotModal2.querySelector('#dcim-place-asset').value = 'srv_unracked';
  slotModal2.querySelector('[data-dcim-place-selected]').click();
  const confirm = await waitFor(() => {
    const button = document.querySelector('[data-confirm]');
    const parentModal = button?.closest('.modal');
    return parentModal && parentModal.classList.contains('show') ? button : null;
  });
  const confirmModal = confirm.closest('.modal');
  assert.match(confirmModal.querySelector('.modal-title').textContent, /Place CI-000050 in rack\?/);
  assert.match(confirmModal.querySelector('.tt-confirm-message').textContent, /not rack-mounted.*LDN-A01.*U3/s);
  confirm.click();
  await waitFor(() => updatePayloads.length === 1);
  assert.deepEqual(updatePayloads[0], { id: 'srv_unracked', payload: { rackId: 'rack_1', rackPositionU: 3 } });
  await waitFor(() => document.querySelector('[data-dcim-rack="rack_1"] .tt-rack-node[data-asset-id="srv_unracked"]'));
  const placedNode = document.querySelector('[data-dcim-rack="rack_1"] .tt-rack-node[data-asset-id="srv_unracked"]');
  assert.equal(placedNode.style.gridRow, '8 / span 1'); // 10U rack: U3 is row 8
  // Unracked pool refreshed (no longer contains the placed server).
  assert.equal(document.querySelector('[data-dcim-unracked-panel] [data-asset-id="srv_unracked"]'), null);
});


test('views page loads the default cross-entity view, renders grouped results and pins a personal default', async () => {
  const views = [
    { id: 'view_1', name: 'Team watchlist', description: 'Unassigned across groups + awaiting approval', icon: 'bi-collection', visibility: 'shared', isDefault: true, isSharedDefault: true, isPersonalDefault: false, isEffectiveDefault: true, canEdit: true, canDelete: true, sections: [] },
    { id: 'view_2', name: 'My private view', description: '', icon: 'bi-lock', visibility: 'private', isDefault: false, isSharedDefault: false, isPersonalDefault: false, isEffectiveDefault: false, canEdit: true, canDelete: true, sections: [] },
  ];
  store.state.meta = {
    ...baseMeta(),
    categories: [{ id: 'network', label: 'Network', subcategories: [] }],
    statuses: [{ id: 'new', label: 'New', color: 'info', icon: 'bi-circle' }],
    priorities: [{ id: 'high', label: 'High', color: 'warning', icon: 'bi-flag' }, { id: 'medium', label: 'Medium', color: 'secondary', icon: 'bi-flag' }],
    changeStatuses: [{ id: 'submitted', label: 'Submitted', color: 'info', icon: 'bi-circle' }],
  };
  const defaultCalls = [];
  const resultsCalls = [];
  stubDataSource({
    listViews: async () => ({ views, defaultViewId: 'view_1', sharedDefaultViewId: 'view_1' }),
    getViewResults: async (id) => {
      resultsCalls.push(id);
      return {
        view: views[0], total: 2, sections: [
          { entity: 'tickets', label: 'Team inbox', filters: { preset: 'unassigned', groupIds: ['grp_1'] }, total: 1, rows: [{ entity: 'tickets', id: 'tkt_1', reference: 'INC-000123', title: 'VPN drops for remote user', status: 'new', priority: 'high', category: 'network', requesterName: 'Watch User', url: '#/tickets/tkt_1' }] },
          { entity: 'changes', label: 'Awaiting approval', filters: { preset: 'awaiting_approval' }, total: 1, rows: [{ entity: 'changes', id: 'chg_1', reference: 'CHG-000007', title: 'Firewall firmware upgrade', status: 'submitted', priority: 'medium', type: 'normal', url: '#/changes/chg_1' }] },
        ],
      };
    },
    setDefaultView: async (id, isDefault) => { defaultCalls.push({ id, isDefault }); views[0].isPersonalDefault = isDefault; return { views, defaultViewId: id, sharedDefaultViewId: 'view_1' }; },
  });
  await renderViewsPage({ query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-view-section="tickets"]'));
  assert.match(document.body.textContent, /Team watchlist/);
  assert.match(document.body.textContent, /Shared default/);
  assert.match(document.body.textContent, /Team inbox/);
  assert.match(document.body.textContent, /INC-000123/);
  assert.match(document.body.textContent, /CHG-000007/);
  assert.match(document.body.textContent, /Groups: Service Desk/);
  assert.match(document.body.textContent, /Network - Watch User/);
  assert.match(document.body.textContent, /New/);
  assert.match(document.body.textContent, /Submitted/);
  assert.ok(document.querySelector('a[href="#/tickets/tkt_1"]'));
  assert.ok(document.querySelector('a[href="#/changes/chg_1"]'));
  assert.deepEqual(resultsCalls, ['view_1']);
  assert.equal(document.querySelectorAll('.tt-views-sidebar [data-view-id]').length, 2);

  // Pin as personal default.
  document.querySelector('[data-action="set-default"]').click();
  await waitFor(() => defaultCalls.length === 1);
  assert.deepEqual(defaultCalls[0], { id: 'view_1', isDefault: true });

  // Sidebar switch loads the other view's results.
  const sidebarButtons = Array.from(document.querySelectorAll('.tt-views-sidebar [data-view-id]'));
  sidebarButtons.find((b) => b.dataset.viewId === 'view_2').click();
  await waitFor(() => resultsCalls.length === 2);
  assert.equal(resultsCalls[1], 'view_2');
});

test('service report displays NIST NVD vulnerability findings matched to owned CIs and dependencies', async () => {
  stubDataSource({
    getServiceOwnerReport: async () => ({
      generatedAt: '2026-12-17T10:00:00.000Z', owner: { id: 'usr_tessa', name: 'Tessa Admin' },
      ownedCiCount: 1, ownedServiceCount: 1, ownedStuff: [], kcsMissingCoverage: [], cmdbHealth: {},
      services: [{ id: 'ast_svc', ciNumber: 'CI-000001', name: 'Payroll Service', criticality: 'critical', environment: 'production', slaLevel: null, years: {}, trend: { lastYear: 2025, currentYear: 2026 }, kcs: { publishedCount: 1, missingCoverage: false }, counts: { openIncidents: 0, activeChanges: 0, openProblems: 0, openServiceRequests: 0 }, satisfaction: { total: 2, responses: 2, pending: 0, averageScore: 4.5, satisfactionPercent: 100, byScore: { 1: 0, 2: 0, 3: 0, 4: 1, 5: 1 } }, vulnerabilities: { summary: { total: 2, bySeverity: { critical: 1, high: 1, medium: 0, low: 0, unknown: 0 }, affectedCiCount: 1 } } }],
      satisfaction: { total: 2, responses: 2, pending: 0, averageScore: 4.5, satisfactionPercent: 100, byScore: { 1: 0, 2: 0, 3: 0, 4: 1, 5: 1 } },
      backlog: { counts: {}, incidents: [], changes: [], problems: [], serviceRequests: [] },
      vulnerabilities: {
        summary: { total: 2, bySeverity: { critical: 1, high: 1, medium: 0, low: 0, unknown: 0 }, affectedCiCount: 1 },
        importedCount: 7,
        findings: [
          { cveId: 'CVE-2026-1001', title: 'Windows Server 2022 SMB RCE', description: 'Remote code execution issue.', severity: 'critical', cvssScore: 9.8, matchedProduct: 'microsoft:windows_server', matchedVersion: '2022', versionUnknown: false, asset: { id: 'ast_srv', ciNumber: 'CI-000010', name: 'srv-app-01', type: 'server', environment: 'production', criticality: 'high' } },
          { cveId: 'CVE-2026-1005', title: 'PostgreSQL 16 extension issue', description: 'Extension script flaw.', severity: 'high', cvssScore: 7.2, matchedProduct: 'postgresql:postgresql', matchedVersion: '16', versionUnknown: false, asset: { id: 'ast_db', ciNumber: 'CI-000020', name: 'db-payroll-prod', type: 'database', environment: 'production', criticality: 'critical' } },
        ],
      },
    }),
  });
  await renderReportsPage({ query: {}, params: {}, isCurrent: () => true });
  const section = await waitFor(() => {
    const el = document.querySelector('[data-vulnerability-report]');
    return el && el.textContent.includes('CVE-2026-1001') ? el : null;
  });
  assert.match(document.body.textContent, /Vulnerability management - NIST NVD findings/);
  assert.match(section.textContent, /2 findings/);
  assert.match(section.textContent, /7 CVE definitions imported/);
  assert.match(section.textContent, /CVE-2026-1001/);
  assert.match(section.textContent, /CVE-2026-1005/);
  assert.match(section.textContent, /Windows Server 2022 SMB RCE/);
  assert.match(section.textContent, /Critical - 9.8/);
  assert.match(section.textContent, /matched 2022/);
  assert.ok(section.querySelector('a[href="https://nvd.nist.gov/vuln/detail/CVE-2026-1001"]'));
  assert.match(document.body.textContent, /Vulnerabilities \(service \+ dependencies\)/);
  const csatSection = document.querySelector('[data-satisfaction-report]');
  assert.ok(csatSection);
  assert.match(csatSection.textContent, /100% satisfied/);
  assert.match(csatSection.textContent, /4.5 \/ 5 avg/);
  assert.match(csatSection.textContent, /CI-000001 - Payroll Service: 100% \(2 responses\)/);
  assert.match(document.body.textContent, /Service satisfaction \(linked incidents\)/);
});


test('services list and service profile workspace render commitments, risks, dependencies, CSAT and linked actions', async () => {
  store.state.meta = baseMeta();
  const profile = {
    generatedAt: '2026-12-17T10:00:00.000Z',
    service: {
      id: 'ast_svc', ciNumber: 'CI-000100', name: 'Payments & Payroll', description: 'Payments processing and payroll service.',
      criticality: 'critical', environment: 'production', lifecycleStatus: 'active', location: 'London DC1', country: 'United Kingdom', category: 'business-service',
      owner: { id: 'usr_tessa', name: 'Tessa Admin', email: 'tessa@northwind.example' },
      supportGroup: { id: 'grp_1', name: 'Service Desk', code: 'SERVICEDESK' },
      serviceHours: '24x7', serviceHoursLabel: '24x7', availabilityTarget: '99.9% monthly', availabilityTargetLabel: '99.9% monthly',
    },
    commitments: {
      slaLevel: { name: 'Critical - Production', criticality: 'critical', environment: 'production', responseMinutes: 15, resolutionMinutes: 240, availabilityTarget: '99.95% monthly' },
      serviceHoursLabel: '24x7', availabilityTargetLabel: '99.9% monthly',
      customerOrganisation: { id: 'org_1', name: 'Northwind Technology Group', code: 'NORTHWIND' },
      site: { id: 'site_1', name: 'London DC1', location: 'London', country: 'United Kingdom', serviceHours: '24x7' },
      contract: { id: 'ctr_1', name: 'Internal IT Service Agreement', reference: 'NW-IT-2026', status: 'active', serviceHours: '24x7', serviceHoursLabel: '24x7', availabilityTarget: '99.9% monthly', availabilityTargetLabel: '99.9% monthly', incidentResponseMinutes: 60, incidentResolutionMinutes: 480 },
    },
    satisfaction: { total: 2, responses: 2, pending: 0, averageScore: 4.5, satisfactionPercent: 100, byScore: {} },
    years: { 2025: { total: 10, resolutionCompliance: 80 }, 2026: { total: 24, resolutionCompliance: 92 } },
    trend: { lastYear: 2025, currentYear: 2026 },
    kcs: { publishedCount: 1, missingCoverage: false, published: [{ id: 'kb_1', reference: 'KB-000001', title: 'Payroll runbook' }], draft: [] },
    counts: { incidentsTotal: 24, openIncidents: 1, activeChanges: 2, openProblems: 1, openServiceRequests: 1, knowledgePublished: 1, knowledgeDraft: 0 },
    vulnerabilities: {
      summary: { total: 3, bySeverity: { critical: 1, high: 2, medium: 0, low: 0, unknown: 0 }, affectedCiCount: 2 },
      findings: [{ cveId: 'CVE-2026-1001', title: 'Windows Server 2022 SMB RCE', severity: 'critical', cvssScore: 9.8, asset: { id: 'ast_srv', ciNumber: 'CI-000010', name: 'srv-app-01' } }],
    },
    dependencies: {
      dependsOn: [{ id: 'ast_srv', ciNumber: 'CI-000010', name: 'srv-app-01', type: 'server', criticality: 'high', lifecycleStatus: 'active' }],
      dependents: [{ id: 'ast_portal', ciNumber: 'CI-000200', name: 'Customer Portal', type: 'service', criticality: 'critical', lifecycleStatus: 'active' }],
    },
    risks: [
      { type: 'eol', severity: 'high', title: 'End of support approaching', detail: 'srv-app-01 (CI-000010) - 2020-01-01' },
      { type: 'vulnerability', severity: 'high', title: 'Vulnerability exposure', detail: '1 critical and 2 high findings across the service and its dependencies.' },
    ],
    backlog: {
      incidents: [{ id: 'tkt_9', reference: 'INC-000123', title: 'Payroll batch failure', status: 'in_progress', priority: 'critical', majorIncident: true }],
      changes: [{ id: 'chg_1', reference: 'CHG-000007', title: 'Database patch', status: 'approved' }],
      problems: [{ id: 'prb_1', reference: 'PRB-000002', title: 'Recurring batch failure', status: 'known_error' }],
      serviceRequests: [{ id: 'sr_1', reference: 'SR-000004', title: 'Access request', status: 'new' }],
    },
    recent: {
      incidents: [{ id: 'tkt_9', reference: 'INC-000123', title: 'Payroll batch failure', status: 'in_progress', updatedAt: '2026-12-17T09:00:00.000Z' }],
      changes: [], problems: [], serviceRequests: [], pirs: [{ id: 'pir_1', title: 'Payroll failure PIR', status: 'published', ticketNumber: 'INC-000123' }],
    },
    improvementActions: [
      { id: 'imp_1', title: 'Add payroll batch file-lock alert', description: 'Alert on stale lock.', sourceType: 'problem', sourceLabel: 'PRB-000002', priority: 'high', status: 'open', ownerName: 'Tessa Admin', dueDate: '2020-01-31', overdue: true },
    ],
  };
  stubDataSource({
    listServiceProfiles: async () => ({ items: [{
      id: 'ast_svc', ciNumber: 'CI-000100', name: 'Payments & Payroll', criticality: 'critical', environment: 'production', lifecycleStatus: 'active',
      ownerName: 'Tessa Admin', supportGroupName: 'Service Desk', openIncidents: 1, activeChanges: 2, openProblems: 1, openServiceRequests: 1,
      resolutionCompliance: 92, satisfactionPercent: 100, satisfactionResponses: 2, vulnerabilityCount: 3, kcsMissingCoverage: false,
    }] }),
    getServiceProfile: async (id) => { assert.equal(id, 'ast_svc'); return profile; },
  });
  await renderServicesPage({ query: {}, params: {}, isCurrent: () => true });
  const serviceRow = await waitFor(() => document.querySelector('[data-service-row="ast_svc"]'));
  const list = document.querySelector('[data-service-profile-list]');
  assert.ok(list.querySelector('#services-table').closest('.bootstrap-table'));
  assert.ok(serviceRow.classList.contains('tt-row-clickable'));
  assert.equal(serviceRow.dataset.rowHref, '#/services/ast_svc');
  serviceRow.querySelector('td.tt-col-health').click();
  assert.equal(window.location.hash, '#/services/ast_svc');
  assert.match(list.textContent, /Payments & Payroll/);
  assert.match(list.textContent, /92%/);
  assert.match(list.textContent, /3 vulnerability findings/);
  assert.ok(list.querySelector('a[href="#/services/ast_svc"]'));
  assert.equal(list.querySelector('[aria-label="Open Payments & Payroll profile"]'), null);

  await renderServiceProfilePage({ query: {}, params: { id: 'ast_svc' }, isCurrent: () => true });
  const root = await waitFor(() => document.querySelector('[data-service-profile]'));
  assert.match(document.body.textContent, /Payments & Payroll/);
  assert.match(root.textContent, /Tessa Admin/);
  assert.match(root.textContent, /Internal IT Service Agreement/);
  assert.match(root.textContent, /92%/);
  assert.match(root.textContent, /100%/);
  assert.match(root.textContent, /srv-app-01/);
  assert.match(root.textContent, /Customer Portal/);
  assert.match(root.textContent, /End of support approaching/);
  assert.match(root.textContent, /Vulnerability exposure/);
  assert.match(root.textContent, /Add payroll batch file-lock alert/);
  assert.match(root.textContent, /Payroll failure PIR/);
  assert.match(root.textContent, /Payroll batch failure/);
  assert.ok(root.querySelector('a[href="#/services/ast_portal"]'));
  assert.ok(root.querySelector('a[href="#/tickets/tkt_9"]'));
  assert.ok(root.querySelector('a[href="#/improvement"]'));
});


test('incidents table uses whole-row click without a redundant open action button', async () => {
  store.state.meta = {
    ...baseMeta(),
    statuses: [{ id: 'new', label: 'New' }, { id: 'in_progress', label: 'In progress' }],
    priorities: [{ id: 'high', label: 'High' }, { id: 'medium', label: 'Medium' }],
  };
  store.state.permissions = ['app:tiny_tickets:tickets.viewAll'];
  const calls = [];
  stubDataSource({
    listTickets: async (params) => {
      calls.push(params);
      return {
        total: 1,
        rows: [{
          id: 'tkt_1', number: 'INC-000001', title: 'VPN drops for remote user', status: 'new', priority: 'high',
          requesterName: 'Rita Requester', categoryLabel: 'Network', subcategoryLabel: null,
          groupName: 'Service Desk', assigneeName: 'Tessa Admin', majorIncident: false, archived: false,
          createdAt: '2028-03-02T09:00:00.000Z', updatedAt: '2028-03-02T10:00:00.000Z', sla: null, assets: [],
        }],
      };
    },
  });
  await renderTicketsPage({ query: { from: '2028-03-01', to: '2028-03-31' }, params: {}, isCurrent: () => true });
  const table = await waitFor(() => document.querySelector('#tickets-table'));
  const row = await waitFor(() => document.querySelector('#tickets-table tr[data-index="0"]'));
  const fromInput = document.querySelector('#filter-from');
  const toInput = document.querySelector('#filter-to');
  assert.ok(fromInput && toInput, 'incidents page exposes date range filters');
  assert.equal(fromInput.value, '2028-03-01');
  assert.equal(toInput.value, '2028-03-31');
  await waitFor(() => calls.some((c) => c.from === '2028-03-01' && c.to === '2028-03-31'));
  fromInput.value = '2028-02-15';
  fromInput.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => calls.some((c) => c.from === '2028-02-15' && c.to === '2028-03-31'));
  assert.ok(table.closest('.bootstrap-table'), 'incidents table is a bootstrap-table');
  const refreshedRow = await waitFor(() => document.querySelector('#tickets-table tr[data-index="0"]'));
  assert.ok(refreshedRow.classList.contains('tt-row-clickable'));
  assert.equal(refreshedRow.dataset.rowHref, '#/tickets/tkt_1');
  assert.equal(document.querySelector('[aria-label="Open incident INC-000001"]'), null, 'redundant open action button removed');
  assert.equal(refreshedRow.querySelector('.tt-icon-btn'), null, 'no one-trick action button in incidents rows');
  refreshedRow.querySelectorAll('td')[1].click();
  await waitFor(() => window.location.hash === '#/tickets/tkt_1');
  assert.ok(calls.length >= 1);
});

test('operations dashboard renders cross-service metrics, risks, workload, priority incidents and active changes', async () => {
  store.state.meta = baseMeta();
  stubDataSource({
    getOperationsDashboard: async () => ({
      generatedAt: '2026-12-17T10:00:00.000Z',
      scope: { visibleServices: 2, ticketScope: 'tickets linked to visible services' },
      metrics: {
        services: 2, servicesWithRisks: 1, servicesKcsGap: 1, servicesBelowSlo90: 1,
        openIncidents: 4, majorOpenIncidents: 1, breachedOpenIncidents: 1, unassignedOpenIncidents: 2, onHoldIncidents: 1,
        activeChanges: 2, openProblems: 1, openServiceRequests: 1,
        riskCounts: { high: 1, medium: 2, low: 0 },
        sloCurrentYear: { total: 10, resolutionCompliance: 88, responseCompliance: 95 },
      },
      satisfaction: { total: 4, responses: 3, pending: 1, averageScore: 4.33, satisfactionPercent: 100, byScore: {} },
      vulnerabilities: { summary: { total: 5, bySeverity: { critical: 1, high: 2, medium: 2, low: 0, unknown: 0 }, affectedCiCount: 2 }, findings: [] },
      risks: [
        { type: 'vulnerability', severity: 'high', title: 'Vulnerability exposure', detail: '1 critical and 2 high findings.', serviceId: 'ast_svc', serviceName: 'Payments & Payroll' },
        { type: 'kcs', severity: 'medium', title: 'Knowledge coverage gap', detail: 'No published KCS article covers this service.', serviceId: 'ast_portal', serviceName: 'Customer Portal' },
      ],
      serviceHealth: [
        { id: 'ast_svc', ciNumber: 'CI-000100', name: 'Payments & Payroll', criticality: 'critical', environment: 'production', lifecycleStatus: 'active', ownerName: 'Tessa Admin', supportGroupName: 'Service Desk', openIncidents: 2, majorOpenIncidents: 1, breachedOpenIncidents: 1, activeChanges: 2, openProblems: 1, openServiceRequests: 1, resolutionCompliance: 88, responseCompliance: 95, satisfactionPercent: 100, satisfactionResponses: 3, vulnerabilityCount: 5, kcsMissingCoverage: false, riskCounts: { high: 1, medium: 0, low: 0 } },
        { id: 'ast_portal', ciNumber: 'CI-000200', name: 'Customer Portal', criticality: 'critical', environment: 'production', lifecycleStatus: 'active', ownerName: 'Alex Morgan', supportGroupName: 'Service Desk', openIncidents: 2, majorOpenIncidents: 0, breachedOpenIncidents: 0, activeChanges: 0, openProblems: 0, openServiceRequests: 0, resolutionCompliance: 100, responseCompliance: 100, satisfactionPercent: 100, satisfactionResponses: 1, vulnerabilityCount: 0, kcsMissingCoverage: true, riskCounts: { high: 0, medium: 1, low: 0 } },
      ],
      workload: {
        groups: [{ groupId: 'grp_1', groupName: 'Service Desk', open: 4, unassigned: 2, major: 1, onHold: 1 }],
        assignees: [{ userId: 'usr_tessa', name: 'Tessa Admin', open: 2, major: 1 }, { userId: null, name: 'Unassigned', open: 2, major: 0 }],
      },
      priorityIncidents: [
        { id: 'tkt_9', reference: 'INC-000123', title: 'Payroll batch failure', status: 'in_progress', priority: 'critical', majorIncident: true, groupId: 'grp_1', groupName: 'Service Desk', assigneeId: null, assigneeName: null, breached: true },
      ],
      activeChanges: [
        { id: 'chg_1', reference: 'CHG-000007', title: 'Database patch', status: 'approved', plannedStart: '2026-12-18T22:00:00.000Z', plannedEnd: '2026-12-19T01:00:00.000Z' },
      ],
    }),
  });
  await renderOperationsPage({ query: {}, params: {}, isCurrent: () => true });
  const root = await waitFor(() => document.querySelector('[data-operations-dashboard]'));
  assert.match(root.textContent, /Open incidents/);
  assert.match(root.textContent, /1 major - 1 SLA breached - 2 unassigned/);
  assert.match(root.textContent, /88%/);
  assert.match(root.textContent, /Vulnerability exposure/);
  assert.match(root.textContent, /Knowledge coverage gap/);
  assert.match(root.textContent, /Service Desk/);
  assert.match(root.textContent, /Payroll batch failure/);
  assert.match(root.textContent, /Major/);
  assert.match(root.textContent, /SLA breached/);
  assert.match(root.textContent, /Customer Portal/);
  assert.match(root.textContent, /Database patch/);
  assert.ok(root.querySelector('a[href="#/services/ast_svc"]'));
  assert.ok(root.querySelector('a[href="#/tickets/tkt_9"]'));
  assert.ok(root.querySelector('a[href="#/changes/chg_1"]'));
  assert.ok(root.querySelector('#ops-priority-incidents-table').closest('.bootstrap-table'), 'priority incidents use bootstrap-table');
  assert.ok(root.querySelector('#ops-service-health-table').closest('.bootstrap-table'), 'service health uses bootstrap-table');
  const serviceRow = root.querySelector('[data-ops-service="ast_svc"]');
  assert.ok(serviceRow.classList.contains('tt-row-clickable'));
  assert.equal(serviceRow.dataset.rowHref, '#/services/ast_svc');
  serviceRow.querySelectorAll('td')[1].click();
  await waitFor(() => window.location.hash === '#/services/ast_svc');
  const incidentRow = root.querySelector('[data-priority-incident="tkt_9"]');
  assert.ok(incidentRow.classList.contains('tt-row-clickable'));
  assert.ok(incidentRow.classList.contains('table-danger'));
  assert.equal(incidentRow.dataset.rowHref, '#/tickets/tkt_9');
  incidentRow.querySelectorAll('td')[1].click();
  await waitFor(() => window.location.hash === '#/tickets/tkt_9');
});
