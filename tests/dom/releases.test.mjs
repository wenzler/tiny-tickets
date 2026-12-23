import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderReleasesPage } = await import('../../public/assets/js/pages/releases.js');
const { renderReleaseDetailPage } = await import('../../public/assets/js/pages/release-detail.js');
const { renderChangeCalendarPage } = await import('../../public/assets/js/pages/change-calendar.js');
const releasesModule = (await import('../../public/assets/js/modules/releases.js')).default;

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
    roles: [], groups: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
    releaseOwners: [{ id: 'usr_tom', label: 'Tom Becker - tom@example.test', name: 'Tom Becker', active: true }],
    releaseSupportGroups: [{ id: 'grp_infra', label: 'Infrastructure', name: 'Infrastructure', active: true }],
    releaseChanges: [
      { id: 'chg_1', label: 'CHG-000001 - Payroll upgrade (Approved)', reference: 'CHG-000001', title: 'Payroll upgrade', status: 'approved' },
      { id: 'chg_2', label: 'CHG-000002 - Portal certificate (Approved)', reference: 'CHG-000002', title: 'Portal certificate', status: 'approved' },
    ],
    releaseMaintenanceWindows: [{ id: 'cw_mw', label: 'Sunday maintenance - 2030-06-10 09:00 -> 18:00 UTC', name: 'Sunday maintenance' }],
    releaseIncidents: [
      { id: 'tkt_1', label: 'INC-000001 - Post-release outage (Resolved)', number: 'INC-000001', title: 'Post-release outage', status: 'resolved' },
      { id: 'tkt_2', label: 'INC-000002 - Portal slow (Closed)', number: 'INC-000002', title: 'Portal slow', status: 'closed' },
    ],
  };
}

const releaseForm = {
  id: 'release',
  fields: [
    { name: 'name', label: 'Release name', type: 'text', col: 8, required: true, minLength: 3, maxLength: 160 },
    { name: 'version', label: 'Version', type: 'text', col: 4 },
    { name: 'description', label: 'Description', type: 'textarea', col: 12 },
    { name: 'ownerId', label: 'Release owner', type: 'select', col: 6, optionsSource: 'releaseOwners', required: true },
    { name: 'supportGroupId', label: 'Support group', type: 'select', col: 6, optionsSource: 'releaseSupportGroups', emptyOption: 'No support group' },
    { name: 'plannedStart', label: 'Planned start (UTC)', type: 'datetime-local', col: 6, required: true },
    { name: 'plannedEnd', label: 'Planned end (UTC)', type: 'datetime-local', col: 6, required: true },
    { name: 'maintenanceWindowId', label: 'Maintenance window', type: 'select', col: 12, optionsSource: 'releaseMaintenanceWindows', emptyOption: 'No linked maintenance window' },
    { name: 'changeIds', label: 'Linked changes', type: 'checkbox-group', col: 12, optionsSource: 'releaseChanges' },
    { name: 'goNoGo', label: 'Go/no-go checklist (one per line)', type: 'textarea', col: 12 },
  ],
};

const outcomeForm = {
  id: 'release_outcome',
  fields: [
    { name: 'outcome', label: 'Deployment outcome', type: 'select', col: 12, required: true, options: [{ value: 'deployed', label: 'Deployed successfully' }, { value: 'rolled_back', label: 'Rolled back' }, { value: 'failed', label: 'Failed and rolled back' }] },
    { name: 'verificationResult', label: 'Verification result', type: 'select', col: 12, default: 'verified', options: [{ value: 'verified', label: 'Verified' }, { value: 'failed', label: 'Failed' }, { value: 'not_verified', label: 'Not verified' }] },
    { name: 'outcomeNotes', label: 'Outcome notes', type: 'textarea', col: 12 },
    { name: 'rollbackReason', label: 'Rollback reason', type: 'textarea', col: 12 },
    { name: 'incidentIds', label: 'Linked incidents', type: 'checkbox-group', col: 12, optionsSource: 'releaseIncidents' },
  ],
};

const actionForm = {
  id: 'improvement_action',
  fields: [
    { name: 'title', label: 'Action title', type: 'text', col: 8, required: true, minLength: 5, maxLength: 160 },
    { name: 'sourceType', label: 'Source', type: 'select', col: 4, options: [{ value: 'release_failure', label: 'Failed / rolled-back release' }, { value: 'other', label: 'Other' }] },
    { name: 'sourceId', label: 'Source record id', type: 'text', col: 6 },
    { name: 'sourceLabel', label: 'Source reference', type: 'text', col: 6 },
    { name: 'priority', label: 'Priority', type: 'select', col: 4, options: [{ value: 'low', label: 'Low' }, { value: 'medium', label: 'Medium' }, { value: 'high', label: 'High' }] },
    { name: 'status', label: 'Status', type: 'select', col: 4, options: [{ value: 'open', label: 'Open' }] },
    { name: 'ownerId', label: 'Owner', type: 'select', col: 4, optionsSource: 'releaseOwners', emptyOption: 'Unassigned' },
    { name: 'dueDate', label: 'Due date', type: 'date', col: 4 },
    { name: 'description', label: 'Description', type: 'textarea', col: 12 },
    { name: 'benefit', label: 'Benefit', type: 'text', col: 8 },
    { name: 'progressNotes', label: 'Progress notes', type: 'textarea', col: 12 },
  ],
};

function listItem(overrides = {}) {
  return {
    id: 'rel_1', reference: 'REL-000001', name: 'December service pack', description: 'Grouped payrol and portal changes.',
    version: '2026.12', status: 'planned', statusLabel: 'Planned', statusColor: 'secondary', statusIcon: 'bi-calendar2-plus',
    plannedStart: '2030-06-10T10:00:00.000Z', plannedEnd: '2030-06-10T14:00:00.000Z',
    ownerId: 'usr_tom', ownerName: 'Tom Becker', supportGroupId: 'grp_infra', supportGroupName: 'Infrastructure',
    changeIds: ['chg_1', 'chg_2'], changeCount: 2, linkedChangeCount: 2, linkedChanges: [],
    goNoGoTotal: 2, goNoGoCompleted: 1, goNoGoAllDone: false,
    hasCollisions: false, collisionCount: 0, hasFreezeConflict: false, freezeCount: 0,
    outcome: null, outcomeLabel: null, verificationResult: null, verificationResultLabel: null, incidentCount: 0,
    createdAt: '2026-12-01T09:00:00.000Z', updatedAt: '2026-12-19T09:00:00.000Z',
    access: { read: true, update: true, mark_ready: true, start: false, record_outcome: false, cancel: true, link_pir: true, link_improvement: true },
    ...overrides,
  };
}

function detailRelease(overrides = {}) {
  const detail = {
    ...listItem(),
    maintenanceWindowId: 'cw_mw',
    maintenanceWindow: { id: 'cw_mw', name: 'Sunday maintenance', start: '2030-06-10T09:00:00.000Z', end: '2030-06-10T18:00:00.000Z' },
    goNoGo: [{ id: 'gng_1', label: 'Release notes reviewed', done: true, notes: '' }, { id: 'gng_2', label: 'Go/no-go meeting complete', done: false, notes: '' }],
    actualStart: null, actualEnd: null, outcome: null, outcomeNotes: '', rollbackReason: null, verificationResult: null,
    incidentIds: [], incidents: [], assets: [], collisions: [], freezeConflicts: [], linkedPirs: [], improvementActions: [],
    linkedChanges: [
      { id: 'chg_1', reference: 'CHG-000001', title: 'Payroll upgrade', status: 'approved', statusLabel: 'Approved', statusColor: 'success', statusIcon: 'bi-check-circle-fill', plannedStart: '2030-06-10T10:00:00.000Z', plannedEnd: '2030-06-10T12:00:00.000Z', assets: [{ id: 'ast_1', ciNumber: 'CI-000001', name: 'Payroll' }] },
      { id: 'chg_2', reference: 'CHG-000002', title: 'Portal certificate', status: 'approved', statusLabel: 'Approved', statusColor: 'success', statusIcon: 'bi-check-circle-fill', plannedStart: '2030-06-10T12:00:00.000Z', plannedEnd: '2030-06-10T14:00:00.000Z', assets: [{ id: 'ast_2', ciNumber: 'CI-000002', name: 'Portal' }] },
    ],
    events: [{ id: 'evt_1', type: 'release_created', at: '2026-12-01T09:00:00.000Z', actorName: 'Tom Becker', message: 'Release planned with 2 linked changes.', meta: {} }],
    readiness: { hasChanges: true, unapprovedChangeCount: 0, unapprovedChanges: [], goNoGoComplete: false, goNoGoRemaining: 1, collisionCount: 0, freezeConflictCount: 0, canDeploy: false },
    permissions: { canEdit: true, canMarkReady: true, canStart: false, canRecordOutcome: false, canCancel: true, canManage: true, canLinkPir: true, canLinkImprovement: true },
    ...overrides,
  };
  if (!Object.prototype.hasOwnProperty.call(overrides, 'access')) {
    const perms = detail.permissions || {};
    detail.access = {
      read: true,
      update: Boolean(perms.canEdit),
      mark_ready: Boolean(perms.canMarkReady),
      start: Boolean(perms.canStart),
      record_outcome: Boolean(perms.canRecordOutcome),
      cancel: Boolean(perms.canCancel),
      link_pir: Boolean(perms.canLinkPir),
      link_improvement: Boolean(perms.canLinkImprovement),
    };
  }
  return detail;
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC', brandColor: '#4f8cff' };
  store.state.user = { id: 'usr_tom', name: 'Tom Becker', email: 'tom@example.test', roles: ['app:tiny_tickets:change_coordinator'], roleLabel: 'Change Coordinator', assignments: [] };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('release module descriptor and list page create a planned release via the release form', async () => {
  assert.equal(releasesModule.id, 'releases');
  assert.ok(releasesModule.routes.some((route) => route.path === '/releases'));
  assert.ok(releasesModule.routes.some((route) => route.path === '/releases/:id'));
  assert.ok(releasesModule.nav.some((entry) => entry.item.route === '/releases'));
  assert.equal(typeof dataSource.listReleases, 'function');
  assert.equal(typeof dataSource.recordReleaseOutcome, 'function');
  const createdPayloads = [];
  const items = [listItem()];
  stubDataSource({
    listReleases: async () => ({ items, counts: { total: 1, planned: 1, ready: 0, deploying: 0, deployed: 0, rolledBack: 0, failed: 0, cancelled: 0 } }),
    getForm: async (name) => {
      assert.equal(name, 'release');
      return releaseForm;
    },
    createRelease: async (payload) => {
      createdPayloads.push(payload);
      return detailRelease({ id: 'rel_new', reference: 'REL-000009', name: payload.name });
    },
  });
  await renderReleasesPage({ query: {}, params: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-release-card="rel_1"]'));
  assert.match(card.textContent, /REL-000001/);
  assert.match(card.textContent, /December service pack/);
  assert.match(card.textContent, /2 changes/);
  assert.match(card.textContent, /1\/2 go\/no-go/);
  assert.ok(document.querySelector('#releases-table').closest('.bootstrap-table'));
  assert.ok(document.querySelector('#releases-table').classList.contains('tt-table-stack'));
  assert.ok(card.matches('tr[data-release-card="rel_1"]'));
  assert.ok(card.classList.contains('tt-row-clickable'));
  assert.equal(card.dataset.rowHref, '#/releases/rel_1');
  assert.ok(document.querySelector('[data-release-edit="rel_1"]'));
  assert.equal(document.querySelector('#releases-table [aria-label="Open release REL-000001"]'), null);
  assert.match(document.querySelector('.tt-sidebar').textContent, /Releases/);

  document.querySelector('[data-action="new-release"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('input[name="name"]').value = 'January platform release';
  modal.querySelector('input[name="version"]').value = '2027.01';
  modal.querySelector('select[name="ownerId"]').value = 'usr_tom';
  modal.querySelector('select[name="supportGroupId"]').value = 'grp_infra';
  modal.querySelector('input[name="plannedStart"]').value = '2030-06-11T10:00';
  modal.querySelector('input[name="plannedEnd"]').value = '2030-06-11T12:00';
  modal.querySelector('select[name="maintenanceWindowId"]').value = 'cw_mw';
  const changeBoxes = modal.querySelectorAll('input[name="changeIds"]');
  changeBoxes[0].checked = true;
  modal.querySelector('textarea[name="goNoGo"]').value = '[x] Release notes reviewed\n[ ] Go/no-go meeting complete';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => createdPayloads.length === 1);
  const payload = createdPayloads[0];
  assert.equal(payload.name, 'January platform release');
  assert.equal(payload.version, '2027.01');
  assert.equal(payload.ownerId, 'usr_tom');
  assert.equal(payload.supportGroupId, 'grp_infra');
  assert.deepEqual(payload.changeIds, ['chg_1']);
  assert.deepEqual(payload.goNoGo, [
    { label: 'Release notes reviewed', done: true, notes: '' },
    { label: 'Go/no-go meeting complete', done: false, notes: '' },
  ]);
  assert.equal(payload.plannedStart, '2030-06-11T10:00:00.000Z');
  await waitFor(() => dom.window.location.hash === '#/releases/rel_new');
  assert.equal(dom.window.location.hash, '#/releases/rel_new');
});

test('release detail toggles go/no-go, edits, marks ready, starts deployment and records deployed outcome', async () => {
  let detail = detailRelease();
  const updates = [];
  const outcomes = [];
  const readyCalls = [];
  const startCalls = [];
  stubDataSource({
    getRelease: async (id) => { assert.equal(id, 'rel_1'); return detail; },
    getForm: async (name) => (name === 'release' ? releaseForm : outcomeForm),
    updateRelease: async (id, payload) => {
      updates.push({ id, payload });
      const nextGoNoGo = Array.isArray(payload.goNoGo)
        ? payload.goNoGo.map((item, index) => ({ ...item, id: detail.goNoGo[index]?.id || `gng_${index + 1}` }))
        : detail.goNoGo;
      detail = { ...detail, ...payload, goNoGo: nextGoNoGo };
      const done = detail.goNoGo.filter((item) => item.done).length;
      detail = {
        ...detail,
        goNoGoCompleted: done,
        goNoGoAllDone: detail.goNoGo.length > 0 && done === detail.goNoGo.length,
        readiness: { ...detail.readiness, goNoGoComplete: done === detail.goNoGo.length, goNoGoRemaining: detail.goNoGo.length - done },
      };
      return detail;
    },
    markReleaseReady: async (id) => {
      readyCalls.push(id);
      detail = detailRelease({
        status: 'ready', statusLabel: 'Ready for deployment', statusColor: 'info', statusIcon: 'bi-clipboard-check',
        goNoGo: detail.goNoGo.map((item) => ({ ...item, done: true })), goNoGoCompleted: 2, goNoGoAllDone: true,
        readiness: { ...detail.readiness, goNoGoComplete: true, goNoGoRemaining: 0, canDeploy: true },
        permissions: { ...detail.permissions, canEdit: true, canMarkReady: false, canStart: true, canRecordOutcome: false },
      });
      return detail;
    },
    startRelease: async (id) => {
      startCalls.push(id);
      detail = detailRelease({
        status: 'deploying', statusLabel: 'Deploying', statusColor: 'warning', statusIcon: 'bi-rocket-takeoff',
        actualStart: '2026-12-19T10:00:00.000Z', goNoGo: detail.goNoGo, goNoGoCompleted: 2, goNoGoAllDone: true,
        permissions: { ...detail.permissions, canEdit: false, canMarkReady: false, canStart: false, canRecordOutcome: true },
        readiness: { ...detail.readiness, goNoGoComplete: true, canDeploy: false },
      });
      return detail;
    },
    recordReleaseOutcome: async (id, payload) => {
      outcomes.push({ id, payload });
      detail = detailRelease({
        status: 'deployed', statusLabel: 'Deployed', statusColor: 'success', statusIcon: 'bi-check2-circle',
        outcome: 'deployed', outcomeLabel: 'Deployed', outcomeNotes: payload.outcomeNotes,
        verificationResult: payload.verificationResult, verificationResultLabel: 'Verified',
        incidentIds: payload.incidentIds, incidents: [{ id: 'tkt_1', number: 'INC-000001', title: 'Post-release outage', status: 'resolved', statusLabel: 'Resolved', statusColor: 'success' }],
        actualEnd: '2026-12-19T11:00:00.000Z', goNoGo: detail.goNoGo, goNoGoCompleted: 2, goNoGoAllDone: true,
        permissions: { ...detail.permissions, canEdit: false, canMarkReady: false, canStart: false, canRecordOutcome: false, canCancel: false },
      });
      return detail;
    },
  });
  await renderReleaseDetailPage({ path: '/releases/rel_1', params: { id: 'rel_1' }, query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('#release-summary-title'));
  assert.match(document.querySelector('[data-release-change="chg_1"]').textContent, /CHG-000001/);
  assert.match(document.querySelector('[data-release-gonogo]').textContent, /Go\/no-go meeting complete/);
  assert.match(document.querySelector('[aria-labelledby="release-gonogo-title"]').textContent, /1 of 2 complete/);

  // Toggle the second go/no-go check through the detail API.
  const secondCheck = document.querySelector('[data-go-no-go-item="gng_2"]');
  secondCheck.checked = true;
  secondCheck.dispatchEvent(new Event('change', { bubbles: true }));
  await waitFor(() => updates.length === 1);
  assert.equal(updates[0].id, 'rel_1');
  assert.deepEqual(updates[0].payload.goNoGo.map((item) => item.done), [true, true]);
  await waitFor(() => document.querySelector('[aria-labelledby="release-gonogo-title"]').textContent.includes('2 of 2 complete'));

  // Edit modal prefilled with checklist lines; saves parsed checklist.
  document.querySelector('[data-action="edit-release"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('input[name="name"]').value, 'December service pack');
  assert.equal(modal.querySelector('select[name="ownerId"]').value, 'usr_tom');
  assert.match(modal.querySelector('textarea[name="goNoGo"]').value, /\[x\] Release notes reviewed/);
  modal.querySelector('input[name="name"]').value = 'December service pack (updated)';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => updates.length === 2);
  assert.equal(updates[1].payload.name, 'December service pack (updated)');
  assert.deepEqual(updates[1].payload.goNoGo.map((item) => item.done), [true, true]);
  await waitFor(() => document.querySelector('.modal.show') === null || !document.querySelector('.modal.show'));
  await waitFor(() => document.querySelector('.tt-topbar') !== null && document.body.textContent.includes('December service pack (updated)'));

  // Mark ready and start deployment.
  document.querySelector('[data-action="ready-release"]').click();
  await waitFor(() => readyCalls.length === 1);
  await waitFor(() => document.querySelector('[data-action="start-release"]'));
  document.querySelector('[data-action="start-release"]').click();
  await waitFor(() => startCalls.length === 1);
  await waitFor(() => document.querySelector('[data-action="outcome-release"]'));

  // Record deployed outcome with linked incident.
  document.querySelector('[data-action="outcome-release"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('select[name="outcome"]').value = 'deployed';
  modal.querySelector('select[name="verificationResult"]').value = 'verified';
  modal.querySelector('textarea[name="outcomeNotes"]').value = 'Deployment completed and smoke tests passed.';
  modal.querySelector('input[name="incidentIds"]').checked = true;
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => outcomes.length === 1);
  assert.equal(outcomes[0].id, 'rel_1');
  assert.equal(outcomes[0].payload.outcome, 'deployed');
  assert.equal(outcomes[0].payload.verificationResult, 'verified');
  assert.equal(outcomes[0].payload.outcomeNotes, 'Deployment completed and smoke tests passed.');
  assert.deepEqual(outcomes[0].payload.incidentIds, ['tkt_1']);
  await waitFor(() => document.querySelector('[data-release-incident="tkt_1"]'));
  assert.match(document.body.textContent, /Deployment completed/);
});

test('release detail creates linked draft PIR and improvement action for failed release and renders warning blockers', async () => {
  let detail = detailRelease({
    status: 'rolled_back', statusLabel: 'Rolled back', statusColor: 'danger', statusIcon: 'bi-arrow-counterclockwise',
    outcome: 'failed', outcomeLabel: 'Failed and rolled back', outcomeNotes: 'Verification failed after rollout; rollback executed.',
    rollbackReason: 'Connectivity checks failed.', verificationResult: 'failed', verificationResultLabel: 'Verification failed',
    incidentIds: ['tkt_1'], incidents: [{ id: 'tkt_1', number: 'INC-000001', title: 'Post-release outage', status: 'resolved', statusLabel: 'Resolved', statusColor: 'success' }],
    hasCollisions: true, collisionCount: 1, hasFreezeConflict: true, freezeCount: 1,
    collisions: [{ changeId: 'chg_other', reference: 'CHG-000099', title: 'Other overlapping change', reasonLabel: 'Planned windows overlap on this CI' }],
    freezeConflicts: [{ id: 'cw_freeze', name: 'Year-end freeze', start: '2030-06-10T13:00:00.000Z', end: '2030-06-10T15:00:00.000Z', description: 'No production changes.' }],
    permissions: { canEdit: false, canMarkReady: false, canStart: false, canRecordOutcome: false, canCancel: false, canManage: true, canLinkPir: true, canLinkImprovement: true },
    goNoGo: [{ id: 'gng_1', label: 'Release notes reviewed', done: true, notes: '' }], goNoGoCompleted: 1, goNoGoAllDone: true,
  });
  const pirs = [];
  const actions = [];
  stubDataSource({
    getRelease: async () => detail,
    getForm: async (name) => {
      assert.equal(name, 'improvement_action');
      return actionForm;
    },
    createPir: async (payload) => {
      pirs.push(payload);
      detail = { ...detail, linkedPirs: [{ id: 'pir_1', title: payload.title, status: 'draft', statusLabel: 'Draft', ticketNumber: 'INC-000001', releaseId: 'rel_1', changeId: 'chg_1' }] };
      return { id: 'pir_1', ...payload };
    },
    createImprovementAction: async (payload) => {
      actions.push(payload);
      detail = { ...detail, improvementActions: [{ id: 'imp_1', title: payload.title, status: 'open', ownerName: 'Tom Becker', sourceType: 'release_failure', sourceId: 'rel_1' }] };
      return { id: 'imp_1', ...payload };
    },
  });
  await renderReleaseDetailPage({ path: '/releases/rel_1', params: { id: 'rel_1' }, query: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('#release-warnings-title'));
  assert.match(document.body.textContent, /Failed and rolled back/);
  assert.match(document.body.textContent, /Connectivity checks failed/);
  assert.match(document.body.textContent, /Year-end freeze/);
  assert.match(document.body.textContent, /Other overlapping change/);
  assert.match(document.querySelector('[data-release-incident="tkt_1"]').textContent, /INC-000001/);

  document.querySelector('[data-action="release-create-pir"]').click();
  await waitFor(() => pirs.length === 1);
  assert.equal(pirs[0].releaseId, 'rel_1');
  assert.equal(pirs[0].changeId, 'chg_1');
  assert.equal(pirs[0].ticketId, 'tkt_1');
  assert.equal(pirs[0].status, 'draft');
  assert.match(pirs[0].title, /Post-incident review - December service pack/);
  await waitFor(() => document.querySelector('[data-release-pir="pir_1"]'));

  document.querySelector('[data-action="release-create-action"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.equal(modal.querySelector('select[name="sourceType"]').value, 'release_failure');
  assert.equal(modal.querySelector('input[name="sourceId"]').value, 'rel_1');
  assert.equal(modal.querySelector('input[name="sourceLabel"]').value, 'REL-000001 - December service pack');
  modal.querySelector('input[name="title"]').value = 'Add connectivity verification to go/no-go';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => actions.length === 1);
  assert.equal(actions[0].sourceType, 'release_failure');
  assert.equal(actions[0].sourceId, 'rel_1');
  assert.equal(actions[0].title, 'Add connectivity verification to go/no-go');
  assert.equal(actions[0].priority, 'high');
  await waitFor(() => document.querySelector('[data-release-action="imp_1"]'));
});

test('change calendar shows release markers and release window warnings without breaking change and window feeds', async () => {
  const calls = [];
  const changes = [{ id: 'chg_1', reference: 'CHG-000001', title: 'Payroll upgrade', status: 'approved', statusLabel: 'Approved', statusColor: 'success', plannedStart: '2028-03-02T10:00:00.000Z', plannedEnd: '2028-03-02T12:00:00.000Z', hasFreezeConflict: false, hasCollisions: false }];
  const windows = [{ id: 'cw_1', name: 'Year-end change freeze', type: 'freeze', typeLabel: 'Change freeze', start: '2028-03-01T00:00:00.000Z', end: '2028-03-05T00:00:00.000Z', description: 'No production changes.', assetIds: [], assets: [], appliesToAll: true, active: true }];
  const releases = [{
    id: 'rel_1', reference: 'REL-000001', name: 'March service pack', version: '2028.03', status: 'planned', statusLabel: 'Planned', statusColor: 'secondary', statusIcon: 'bi-calendar2-plus',
    plannedStart: '2028-03-02T09:00:00.000Z', plannedEnd: '2028-03-02T17:00:00.000Z', changeCount: 2, linkedChangeCount: 2,
    hasFreezeConflict: true, freezeCount: 1, hasCollisions: true, collisionCount: 1,
  }];
  stubDataSource({
    getChangeCalendar: async (from, to) => { calls.push({ from, to }); return { from, to, changes, windows, releases }; },
  });
  await renderChangeCalendarPage({ query: { month: '2028-03' }, params: {}, isCurrent: () => true });
  const releaseDay = document.querySelector('[data-cal-day="2028-03-02"]');
  assert.ok(releaseDay.querySelector('a[data-cal-release="rel_1"][href="#/releases/rel_1"]'));
  assert.match(releaseDay.textContent, /REL-000001/);
  assert.match(releaseDay.textContent, /2 chg/);
  assert.match(releaseDay.textContent, /CHG-000001/);
  assert.match(releaseDay.textContent, /Year-end change freeze/);
  const section = document.querySelector('[data-calendar-releases]');
  assert.ok(section);
  assert.match(section.textContent, /March service pack/);
  assert.match(section.textContent, /2 linked changes/);
  assert.match(section.textContent, /freeze conflict/);
  assert.match(section.textContent, /collision/);
  assert.ok(section.querySelector('a[href="#/releases/rel_1"]'));
  assert.match(document.querySelector('[data-calendar-windows]').textContent, /Applies to every CI/);
});
