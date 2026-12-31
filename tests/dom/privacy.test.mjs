import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { GOVERNANCE_DATA_CALLS, setGovernanceDataContext, clearGovernanceDataContext } = await import('../../public/assets/js/ui/governance/data.js');
const { renderPrivacyPage, renderGovernancePrivacyPage } = await import('../../public/assets/js/ui/governance/privacy.js');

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

const requestOptions = {
  tenant: { slug: 'northwind', name: 'Northwind Technology Group' },
  supportEmail: 'servicedesk@northwind.example',
  contactEmail: 'privacy@northwind.example',
  responseTargetDays: 30,
  exportExpiryDays: 7,
  includeInternalNotes: false,
  requestTypes: [
    { id: 'access', label: 'Access / copy of my data' },
    { id: 'portability', label: 'Data portability export' },
    { id: 'erasure', label: 'Erasure / right to be forgotten' },
    { id: 'rectification', label: 'Rectification / correction' },
    { id: 'restriction', label: 'Restriction of processing' },
    { id: 'objection', label: 'Objection to processing' },
    { id: 'consent_withdrawal', label: 'Withdraw email updates / consent' },
    { id: 'complaint', label: 'Complaint or other privacy enquiry' },
  ],
};

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = { app: { name: 'Tiny Tickets', version: '1.10.0' }, timezone: 'UTC', workspacePlugins: { available: { governance: { id: 'governance', label: 'Governance', brand: 'Governance', enabled: true, alwaysEnabled: true, railIcon: 'bi-shield-check', railShortLabel: 'GV', entryRoute: '/governance' } }, enabled: ['governance'] } };
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Technology Group', slug: 'northwind', supportEmail: 'servicedesk@northwind.example', timezone: 'UTC' };
  store.state.user = { id: 'usr_officer', name: 'Pia Privacy', email: 'pia@northwind.example', roles: ['app:governance:privacy_officer'], roleLabel: 'Privacy Officer' };
  setGovernanceDataContext(directGovernanceApi());
});

afterEach(() => {
  clearGovernanceDataContext();
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('public Privacy & data page renders the request form and submits a generic privacy request', async () => {
  const submitted = [];
  store.state.authenticated = false;
  store.state.permissions = [];
  dom.window.location.hash = '#/privacy?tenant=northwind';
  stubDataSource({
    getPrivacyRequestOptions: async (params) => { assert.deepEqual(params, { tenant: 'northwind' }); return requestOptions; },
    submitPrivacyRequest: async (payload) => {
      submitted.push(payload);
      return { accepted: true, message: 'Your request has been received. Check your email for a signed status and verification link.', reference: 'PRV-12345678' };
    },
  });
  renderPrivacyPage();
  const form = await waitFor(() => document.querySelector('[data-privacy-request-form]'));
  assert.ok(!document.querySelector('[data-privacy-staff-host]'), 'public trust page no longer embeds the staff privacy queue');
  assert.equal(document.querySelector('.tt-shell'), null, 'privacy page is not rendered inside an app shell');
  assert.equal(document.querySelector('.tt-sidebar'), null, 'privacy page has no sidebar');
  assert.equal(document.querySelector('.tt-app-rail'), null, 'privacy page has no app rail');
  assert.ok(document.querySelector('[data-privacy-dedicated-page]'), 'dedicated privacy page container');
  assert.match(document.querySelector('[data-public-brand]').textContent, /Privacy & data/);
  assert.doesNotMatch(document.querySelector('[data-public-brand]').textContent, /Tiny Tickets/);
  assert.ok(document.querySelector('a[href="#/login"]'));
  assert.match(document.querySelector('[data-privacy-request-form-host]').textContent, /Northwind Technology Group/);
  assert.match(document.querySelector('[data-privacy-request-form-host]').textContent, /30 day\(s\)/);
  const typeSelect = form.querySelector('select[name="type"]');
  assert.ok(Array.from(typeSelect.options).some((o) => o.value === 'erasure' && /Erasure/.test(o.textContent)));
  assert.ok(Array.from(typeSelect.options).some((o) => o.value === 'complaint' && /Complaint/.test(o.textContent)));
  assert.ok(form.querySelector('input[name="website"]'), 'honeypot field present');
  form.querySelector('input[name="name"]').value = 'Public Requester';
  form.querySelector('input[name="email"]').value = 'public.requester@example.test';
  typeSelect.value = 'erasure';
  form.querySelector('input[name="incidentReferences"]').value = 'INC-000001, INC-000002';
  form.querySelector('textarea[name="details"]').value = 'Please erase my personal data.';
  form.querySelector('[data-privacy-submit]').click();
  await waitFor(() => submitted.length === 1);
  assert.deepEqual(submitted[0], {
    tenant: 'northwind', name: 'Public Requester', email: 'public.requester@example.test', type: 'erasure',
    preferredContact: 'email', incidentReferences: 'INC-000001, INC-000002', details: 'Please erase my personal data.', website: '',
  });
  const ack = await waitFor(() => document.querySelector('[data-privacy-submit-ack]'));
  assert.match(ack.textContent, /Your request has been received/);
  assert.match(ack.textContent, /PRV-12345678/);
  assert.doesNotMatch(ack.textContent, /public\.requester@example\.test/);
});

test('signed status link renders requester status, verifies email and exposes a ready export download', async () => {
  const verifyCalls = [];
  store.state.authenticated = false;
  store.state.permissions = [];
  dom.window.location.hash = '#/privacy?tenant=northwind&request=PRV-ABCDEF12&token=signed-token';
  const unverified = {
    reference: 'PRV-ABCDEF12', type: 'access', status: 'submitted', submittedAt: '2026-02-01T10:00:00.000Z', dueAt: '2026-03-03T10:00:00.000Z',
    verified: false, verificationState: 'pending_verification', overdue: false, outcomeMessage: null, exportReady: false, downloadPath: null,
    policy: { responseTargetDays: 30, exportExpiryDays: 7 },
    events: [{ type: 'submitted', at: '2026-02-01T10:00:00.000Z', summary: 'Privacy request received. Verify your email address using the signed link in your acknowledgement email.' }],
  };
  const verified = {
    ...unverified, status: 'verified', verified: true, verificationState: 'verified', exportReady: true,
    downloadPath: '/api/privacy/requests/export?token=export-token',
    events: [...unverified.events, { type: 'identity_verified', at: '2026-02-01T10:05:00.000Z', summary: 'Requester email identity verified via signed link.' }],
  };
  stubDataSource({
    getPrivacyRequestOptions: async () => requestOptions,
    getPrivacyRequestStatus: async (token) => { assert.equal(token, 'signed-token'); return unverified; },
    verifyPrivacyRequest: async (token) => { verifyCalls.push(token); return verified; },
  });
  renderPrivacyPage();
  const statusHost = await waitFor(() => document.querySelector('[data-privacy-status-host] [data-privacy-status-reference]'));
  assert.match(statusHost.textContent, /PRV-ABCDEF12/);
  assert.match(document.querySelector('[data-privacy-status-host]').textContent, /Pending verification/);
  assert.match(document.querySelector('[data-privacy-status-host]').textContent, /Privacy request received/);
  const verifyBtn = document.querySelector('[data-privacy-verify-token]');
  assert.ok(verifyBtn);
  verifyBtn.click();
  await waitFor(() => verifyCalls.length === 1);
  assert.equal(verifyCalls[0], 'signed-token');
  await waitFor(() => document.querySelector('[data-privacy-status-host] .bi-person-check'));
  assert.match(document.querySelector('[data-privacy-status-host]').textContent, /Identity verified/);
  const download = document.querySelector('[data-privacy-download-export]');
  assert.ok(download, 'ready export download link shown');
  assert.match(download.getAttribute('href'), /\/api\/privacy\/requests\/export\?token=export-token$/);
});

test('privacy staff queue processes exports and confirmed erasure previews through modals', async () => {
  const prepareCalls = [];
  const updateCalls = [];
  const eraseCalls = [];
  let listCalls = 0;
  let erasureDetailRequested = false;
  const queueRow = (overrides = {}) => ({
    id: 'prv_1', reference: 'PRV-AAA11111', type: 'access', status: 'verified', requesterName: 'Dana Demo', requesterEmail: 'dana@example.test',
    submittedAt: '2026-02-01T10:00:00.000Z', dueAt: '2026-03-03T10:00:00.000Z', verified: true, verificationState: 'verified', overdue: false,
    handlerId: null, hasExport: false, exportReleased: false, restrictionAppliedAt: null, updatedAt: '2026-02-01T10:00:00.000Z', ...overrides,
  });
  const accessRequest = queueRow({ id: 'prv_1', reference: 'PRV-AAA11111' });
  const erasureRequest = queueRow({ id: 'prv_2', reference: 'PRV-BBB22222', type: 'erasure', requesterName: 'Erase Me', requesterEmail: 'erase@example.test' });
  const detail = (row, extra = {}) => ({
    ...row, details: 'Request details for ' + row.requesterEmail, incidentReferences: ['INC-000001'], outcomeMessage: null,
    events: [{ id: 'prve_1', type: 'submitted', at: '2026-02-01T10:00:00.000Z', byName: 'Dana Demo', visibility: 'requester', summary: 'Privacy request received.' }],
    linked: { counts: { tickets: 1, serviceRequests: 0, contacts: 1, attachments: 1, outbox: 1, feedback: 0, users: 1 }, providers: [{ id: 'tiny_tickets', label: 'Tiny Tickets incidents, requests & notifications', counts: { tickets: 1 }, total: 1, holds: 0 }, { id: 'doc_drawer', label: 'Doc Drawer pages, comments & files', counts: { drawerNodes: 1 }, total: 1, holds: 0 }], tickets: [], serviceRequests: [], contacts: [], legalHolds: [], blockedByLegalHold: false },
    export: null, restrictions: [], ...extra,
  });
  const preparedExport = {
    id: 'prvx_1', preparedAt: '2026-02-02T10:00:00.000Z', preparedByName: 'Pia Privacy', expiresAt: '2026-02-09T10:00:00.000Z',
    includeInternalNotes: false, releasedAt: null, releasedBy: null, releasedByName: null, downloadCount: 0, lastDownloadedAt: null, downloadEvents: [], summary: { tickets: 1 },
  };
  stubDataSource({
    getPrivacyRequestOptions: async () => requestOptions,
    listPrivacyRequests: async (params) => {
      listCalls += 1;
      assert.ok(!params.status || params.status === '');
      return {
        requests: [accessRequest, erasureRequest], total: 2, counts: { submitted: 0, identity_pending: 0, verified: 2, in_progress: 0, awaiting_requester: 0, completed: 0, rejected: 0, withdrawn: 0, overdue: 0 },
        policy: { responseTargetDays: 30 }, permissions: { canManage: true },
        providers: [
          { id: 'tiny_tickets', label: 'Tiny Tickets incidents, requests & notifications', capabilities: ['lookup', 'export', 'erase'], counts: { tickets: 1, contacts: 1 }, total: 2, holds: 0 },
          { id: 'doc_drawer', label: 'Doc Drawer pages, comments & files', capabilities: ['lookup', 'export', 'erase'], counts: { drawerNodes: 1 }, total: 1, holds: 0 },
        ],
      };
    },
    getPrivacyRequest: async (id) => {
      if (id === 'prv_2') {
        if (erasureDetailRequested) return detail(erasureRequest);
        erasureDetailRequested = true;
        return detail(erasureRequest);
      }
      if (id === 'prv_1') {
        if (prepareCalls.length > 0) return detail(accessRequest, { hasExport: true, export: updateCalls.some((c) => c.payload.action === 'release_export') ? { ...preparedExport, releasedAt: '2026-02-02T11:00:00.000Z' } : preparedExport });
        return detail(accessRequest);
      }
      throw new Error('unexpected request id');
    },
    previewPrivacyErasure: async (id) => {
      assert.equal(id, 'prv_2');
      return { preview: { counts: { tickets: 1, serviceRequests: 0, contacts: 1, attachments: 1, outbox: 1, feedback: 0, users: 1, drawerNodes: 2 }, providers: [{ id: 'doc_drawer', label: 'Doc Drawer pages, comments & files', counts: { drawerNodes: 2 }, total: 2, holds: 0 }], legalHolds: [{ id: 'tkt_1', reference: 'INC-000009' }], blockedByLegalHold: true, tickets: [], serviceRequests: [], contacts: [] } };
    },
    executePrivacyErasure: async (id, payload) => { eraseCalls.push({ id, payload }); return { counts: { tickets: 1 }, request: {} }; },
    preparePrivacyExport: async (id, payload) => { prepareCalls.push({ id, payload }); return { export: preparedExport }; },
    updatePrivacyRequest: async (id, payload) => { updateCalls.push({ id, payload }); return detail(accessRequest, { export: preparedExport }); },
  });
  await renderGovernancePrivacyPage({ path: '/governance/privacy', params: {}, query: {}, isCurrent: () => true });
  const staffHost = await waitFor(() => document.querySelector('[data-privacy-staff-host] [data-privacy-queue]'));
  assert.match(staffHost.textContent, /PRV-AAA11111/);
  assert.match(staffHost.textContent, /erasure/i);
  assert.ok(document.querySelector('#privacy-requests-table')?.closest('.bootstrap-table'), 'privacy request queue uses Bootstrap Table');
  assert.ok(document.querySelector('#privacy-requests-table')?.closest('.tt-card-body-flush'), 'privacy request queue uses a flush Bootstrap Table body');
  assert.ok(staffHost.querySelector('.bootstrap-table .fixed-table-toolbar input'), 'privacy request queue is searchable');
  assert.ok(document.querySelector('[data-governance-sidebar] a[href="#/privacy"]') === null);
  assert.ok(document.querySelector('[data-governance-sidebar] a[href="#/governance/privacy"]'));
  const providerChip = await waitFor(() => document.querySelector('[data-privacy-providers] [data-privacy-provider="doc_drawer"]'));
  assert.match(providerChip.textContent, /Doc Drawer/);

  // Erasure preview -> mandatory confirmation -> execution.
  document.querySelector('[data-privacy-open="prv_2"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('[data-privacy-detail-modal="prv_2"]'));
  assert.match(modal.textContent, /Request details for erase@example\.test/);
  assert.match(modal.querySelector('[data-privacy-linked-providers] [data-privacy-provider-count="doc_drawer"]').textContent, /1 record/);
  modal.querySelector('[data-privacy-action="erasure-preview"]').click();
  const preview = await waitFor(() => modal.querySelector('[data-privacy-erasure-preview]'));
  assert.match(preview.textContent, /1 ticket\(s\)/);
  assert.match(preview.textContent, /Legal hold\/retention blocks: INC-000009/);
  assert.match(preview.querySelector('[data-privacy-erasure-providers] [data-privacy-provider-count="doc_drawer"]').textContent, /2 record/);
  modal.querySelector('[data-privacy-action="erasure-execute"]').click();
  assert.equal(eraseCalls.length, 0, 'erasure cannot execute without confirmation checkbox');
  modal.querySelector('[data-privacy-erasure-confirm]').click();
  modal.querySelector('[data-privacy-erasure-override]').click();
  modal.querySelector('[data-privacy-erasure-reason]').value = 'Legal counsel approved override';
  modal.querySelector('[data-privacy-action="erasure-execute"]').click();
  await waitFor(() => eraseCalls.length === 1);
  assert.equal(eraseCalls[0].id, 'prv_2');
  assert.equal(eraseCalls[0].payload.confirm, true);
  assert.equal(eraseCalls[0].payload.overrideLegalHold, true);
  assert.equal(eraseCalls[0].payload.overrideReason, 'Legal counsel approved override');
  await waitFor(() => !document.querySelector('.modal.show'));

  // Access request: prepare export (with policy-permitted internal notes option).
  document.querySelector('[data-privacy-open="prv_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('[data-privacy-detail-modal="prv_1"]'));
  modal.querySelector('[data-privacy-export-internal]').click();
  modal.querySelector('[data-privacy-action="prepare-export"]').click();
  await waitFor(() => prepareCalls.length === 1);
  assert.deepEqual(prepareCalls[0], { id: 'prv_1', payload: { includeInternalNotes: true } });
  await waitFor(() => !document.querySelector('.modal.show'));

  // Reopen prepared export: release signed link and verify export metadata is displayed.
  document.querySelector('[data-privacy-open="prv_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('[data-privacy-export-meta]'));
  assert.match(modal.querySelector('[data-privacy-export-meta]').textContent, /Prepared 2026-02-02 10:00 UTC/);
  modal.querySelector('[data-privacy-action="release-export"]').click();
  await waitFor(() => updateCalls.length === 1);
  assert.deepEqual(updateCalls[0], { id: 'prv_1', payload: { action: 'release_export' } });
});


test('privacy audit events localize from structured type/meta with server fallback', async () => {
  const { loadCatalog, setLocale } = await import('../../public/assets/js/i18n/messages.js');
  await loadCatalog('de');
  setLocale('de', { persist: false });
  try {
    store.state.authenticated = false;
    store.state.permissions = [];
    dom.window.location.hash = '#/privacy?tenant=northwind&request=PRV-DE000001&token=signed-token';
    stubDataSource({
      getPrivacyRequestOptions: async () => requestOptions,
      getPrivacyRequestStatus: async () => ({
        reference: 'PRV-DE000001', type: 'access', status: 'in_progress', submittedAt: '2026-02-01T10:00:00.000Z', dueAt: '2026-03-03T10:00:00.000Z',
        verified: true, verificationState: 'verified', overdue: false, outcomeMessage: null, exportReady: false, downloadPath: null,
        policy: { responseTargetDays: 30, exportExpiryDays: 7 },
        events: [
          { type: 'submitted', at: '2026-02-01T10:00:00.000Z', summary: 'Server fallback' },
          { type: 'status_in_progress', meta: { status: 'in_progress' }, at: '2026-02-01T10:05:00.000Z', summary: 'Server fallback' },
        ],
      }),
    });
    renderPrivacyPage();
    await waitFor(() => document.querySelector('[data-privacy-status-host] [data-privacy-status-reference]'));
    const eventsText = document.querySelector('[data-privacy-status-events]').textContent;
    assert.match(eventsText, /Datenschutzanfrage erhalten/);
    assert.match(eventsText, /Status geändert zu In Bearbeitung/);
    assert.doesNotMatch(eventsText, /Server fallback/);
  } finally {
    setLocale('en', { persist: false });
  }
});

test('authenticated privacy trust page links privacy handlers to the Governance queue', async () => {
  store.state.authenticated = true;
  store.state.permissions = ['app:governance:privacy.manage'];
  store.state.meta = { ...store.state.meta, supportEmail: 'servicedesk@northwind.example' };
  store.state.tenant = { ...store.state.tenant, supportEmail: 'servicedesk@northwind.example' };
  dom.window.location.hash = '#/privacy?tenant=northwind';
  stubDataSource({
    getPrivacyRequestOptions: async () => requestOptions,
    listPrivacyRequests: async () => { throw new Error('staff queue must not load on the public trust page'); },
  });
  renderPrivacyPage();
  const link = await waitFor(() => document.querySelector('[data-privacy-governance-link]'));
  assert.equal(link.getAttribute('href'), '#/governance/privacy');
  assert.ok(!document.querySelector('[data-privacy-staff-host]'));
  assert.equal(document.querySelector('.tt-shell'), null, 'authenticated privacy page is not rendered inside an app shell');
  assert.equal(document.querySelector('.tt-sidebar'), null, 'authenticated privacy page has no sidebar');
  assert.equal(document.querySelector('.tt-app-rail'), null, 'authenticated privacy page has no app rail');
  assert.ok(document.querySelector('[data-privacy-back]'), 'authenticated privacy page offers Back to app');
  assert.match(document.querySelector('[data-public-brand]').textContent, /Northwind Technology Group/);
  assert.equal(document.querySelector('.tt-user-menu'), null, 'privacy page is sidebar-free rather than an app shell');
});

test('privacy staff queue honours access manage=false over legacy permissions', async () => {
  let listCalls = 0;
  stubDataSource({
    getPrivacyRequestOptions: async () => requestOptions,
    listPrivacyRequests: async () => {
      listCalls += 1;
      return {
        requests: [{ id: 'prv_strict', reference: 'PRV-STRICT', type: 'access', status: 'verified', requesterName: 'Dana Demo', requesterEmail: 'dana@example.test', submittedAt: '2026-02-01T10:00:00.000Z', dueAt: '2026-03-03T10:00:00.000Z', overdue: false, exportReleased: false, hasExport: false, access: { read: true, manage: false } }],
        total: 1, counts: { overdue: 0 }, policy: { responseTargetDays: 30 },
        permissions: { canManage: true }, access: { read: true, manage: false }, providers: [],
      };
    },
  });
  await renderGovernancePrivacyPage({ path: '/governance/privacy', params: {}, query: {}, isCurrent: () => true });
  await waitFor(() => listCalls === 1);
  const host = await waitFor(() => document.querySelector('[data-privacy-staff-host] .alert-danger'));
  assert.ok(host, 'access manage=false renders forbidden state');
  assert.equal(document.querySelector('[data-privacy-staff-host] [data-privacy-queue]'), null);
  assert.equal(document.querySelector('[data-privacy-open="prv_strict"]'), null);
});

test('privacy request detail hides management actions when access manage=false despite legacy permissions', async () => {
  const row = {
    id: 'prv_strict_detail', reference: 'PRV-STRICT-D', type: 'erasure', status: 'submitted', requesterName: 'Dana Demo', requesterEmail: 'dana@example.test',
    submittedAt: '2026-02-01T10:00:00.000Z', dueAt: '2026-03-03T10:00:00.000Z', verified: false, verificationState: 'pending_verification', overdue: false,
    handlerId: null, hasExport: false, exportReleased: false, restrictionAppliedAt: null, updatedAt: '2026-02-01T10:00:00.000Z',
    access: { read: true, manage: true },
  };
  const detail = {
    ...row,
    details: 'Strict detail request', incidentReferences: [], outcomeMessage: null, events: [], export: null, restrictions: [],
    linked: { counts: {}, providers: [], tickets: [], serviceRequests: [], contacts: [], legalHolds: [], blockedByLegalHold: false },
    permissions: { canManage: true },
    access: { read: true, manage: false, update: false, verify: false, export_prepare: false, export_release: false, erasure_preview: false, erasure_execute: false },
  };
  stubDataSource({
    getPrivacyRequestOptions: async () => requestOptions,
    listPrivacyRequests: async () => ({
      requests: [row], total: 1, counts: { overdue: 0 }, policy: { responseTargetDays: 30 },
      permissions: { canManage: true }, access: { read: true, manage: true }, providers: [],
    }),
    getPrivacyRequest: async (id) => { assert.equal(id, 'prv_strict_detail'); return detail; },
  });
  await renderGovernancePrivacyPage({ path: '/governance/privacy', params: {}, query: {}, isCurrent: () => true });
  const open = await waitFor(() => document.querySelector('[data-privacy-open="prv_strict_detail"]'));
  open.click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('[data-privacy-detail-modal="prv_strict_detail"]'));
  assert.match(modal.textContent, /Strict detail request/);
  for (const action of ['verify-manually', 'update-status', 'prepare-export', 'erasure-preview', 'apply-restriction', 'clock-stop']) {
    assert.equal(modal.querySelector(`[data-privacy-action="${action}"]`), null, `access manage=false hides ${action}`);
  }
  assert.equal(modal.querySelector('[data-privacy-status-update]'), null);
  assert.equal(modal.querySelector('[data-privacy-export-panel]'), null);
});
