import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderWorkPlazaPage } = await import('../../public/assets/js/pages/work-plaza.js');
const { renderShell } = await import('../../public/assets/js/ui/shell.js');
const { renderWorkPlazaSidebar } = await import('../../public/assets/js/ui/plugin-sidebar.js');
const workPlazaModule = (await import('../../public/assets/js/modules/work-plaza.js')).default;

const pluginsJson = JSON.parse(fs.readFileSync(new URL('../../config/plugins.json', import.meta.url), 'utf8'));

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
      available: {
        tiny_tickets: { id: 'tiny_tickets', label: 'Tiny Tickets', brand: 'Tiny Tickets', enabled: true, railIcon: 'bi-ticket-perforated-fill', railShortLabel: 'TT', entryRoute: '/dashboard' },
        work_plaza: { id: 'work_plaza', label: 'Work Plaza', brand: 'Work Plaza', enabled: true, railIcon: 'bi-shop-window', railShortLabel: 'WP', entryRoute: '/plaza', sidebarNote: 'Self-service portal and approvals' },
      },
      enabled: ['tiny_tickets', 'work_plaza'], canManage: true,
    },
    platform: { canAccessSetup: true, mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] } },
    roles: [], groups: [], assignableUsers: [], assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
  };
}

function overview(overrides = {}) {
  return {
    portal: { name: 'Work Plaza', tenantName: 'Northwind Demo', brandColor: '#4f8cff', userName: 'Dana Demo', userEmail: 'demo@example.test' },
    permissions: { canSubmitRequests: true, canViewApprovals: true, canDecideApprovals: true, canReplyIncidents: true },
    counts: { offerings: 1, myRequests: 1, openIncidents: 1, pendingApprovals: 1, feedback: 1, help: 1 },
    ...overrides,
  };
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.meta = baseMeta();
  store.state.permissions = ['*'];
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC', brandColor: '#4f8cff' };
  store.state.user = { id: 'usr_demo', name: 'Dana Demo', email: 'demo@example.test', roles: ['core:tenant_administrator'], roleLabel: 'Tenant Administrator', assignments: [] };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

test('Work Plaza is a manifest plugin app with its own frontend module and sidebar tree', async () => {
  const manifest = pluginsJson.apps.find((app) => app.id === 'work_plaza');
  assert.ok(manifest, 'work_plaza manifest app exists');
  assert.equal(manifest.kind, 'app');
  assert.deepEqual(manifest.moduleIds, ['work_plaza']);
  assert.deepEqual(manifest.apiPrefixes, ['/api/plaza']);
  assert.equal(manifest.entryRoute, '/plaza');
  assert.equal(workPlazaModule.id, 'work_plaza');
  assert.equal(workPlazaModule.plugin, 'work_plaza');
  assert.ok(workPlazaModule.routes.some((route) => route.path === '/plaza'));
  const shell = renderShell({ path: '/plaza', title: 'Work Plaza', subtitle: '', contentHtml: '' });
  assert.equal(document.querySelector('[data-context-brand]').textContent.trim(), 'Work Plaza');
  assert.ok(document.querySelector('.tt-app-rail a[href="#/plaza"]'));
  renderWorkPlazaSidebar(shell, 'requests');
  const sidebar = document.querySelector('.tt-sidebar');
  assert.equal(sidebar.querySelector('[data-plugin-sidebar-loading]'), null);
  assert.ok(sidebar.querySelector('[data-work-plaza-nav="requests"].active'));
  assert.ok(sidebar.querySelector('a[href="#/plaza?tab=approvals"]'));
});

test('Work Plaza offerings search and dynamic per-item request form submit through createPlazaRequest', async () => {
  const created = [];
  const requests = [];
  const offering = {
    id: 'cat_laptop', code: 'laptop', name: 'Standard laptop', description: 'Order a standard laptop.', category: 'hardware', icon: 'bi-laptop', color: 'primary', version: 1,
    cost: 900, currency: 'GBP', approvalRequired: true, approverType: 'manager', fulfilmentDurationMinutes: 120,
    formFields: [
      { name: 'title', label: 'Request summary', type: 'text', required: true, col: 12 },
      { name: 'description', label: 'Details', type: 'textarea', required: true, col: 12, rows: 3 },
    ],
  };
  const other = { ...offering, id: 'cat_access', code: 'access', name: 'Access pass', description: 'Building access.', category: 'access' };
  stubDataSource({
    getPlazaOverview: async () => overview(),
    listPlazaCatalogue: async () => ({ items: [offering, other], total: 2 }),
    listPlazaRequests: async () => ({ items: requests, counts: { total: requests.length } }),
    createPlazaRequest: async (payload) => {
      created.push(payload);
      const request = { id: 'srv_1', reference: 'SR-000101', title: payload.formData.title, description: payload.formData.description, status: 'new', statusLabel: 'Awaiting approval', approvalPending: true, catalogueItemName: offering.name, updatedAt: '2026-12-19T10:00:00Z' };
      requests.push(request);
      return request;
    },
  });
  await renderWorkPlazaPage({ path: '/plaza', query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-plaza-offering="cat_laptop"]'));
  assert.match(document.querySelector('[data-work-plaza-sidebar] [data-work-plaza-nav="offerings"].active').textContent, /Offerings/);
  assert.match(document.querySelector('#cat-host, [data-work-plaza-tab]').textContent, /Offerings/);
  const search = document.querySelector('#plaza-offering-search');
  search.value = 'access';
  search.dispatchEvent(new Event('input', { bubbles: true }));
  assert.equal(document.querySelectorAll('[data-plaza-offering]').length, 1);
  assert.ok(document.querySelector('[data-plaza-offering="cat_access"]'));
  search.value = '';
  search.dispatchEvent(new Event('input', { bubbles: true }));
  document.querySelector('[data-plaza-request-offering="cat_laptop"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Request Standard laptop/);
  modal.querySelector('input[name="title"]').value = 'New starter laptop';
  modal.querySelector('textarea[name="description"]').value = 'Please prepare a laptop for the new starter.';
  modal.querySelector('form').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
  await waitFor(() => created.length === 1);
  assert.equal(created[0].catalogueItemId, 'cat_laptop');
  assert.equal(created[0].formData.title, 'New starter laptop');
  assert.equal(created[0].formData.description, 'Please prepare a laptop for the new starter.');
  assert.equal(window.location.hash, '#/plaza?tab=requests');
});

test('Work Plaza renders my requests/incidents, sends a follow-up and replies to a public incident timeline', async () => {
  const messages = [];
  const replies = [];
  const requests = [{
    id: 'srv_1', reference: 'SR-000101', title: 'New starter laptop', description: 'Please prepare a laptop.', status: 'new', statusLabel: 'Awaiting approval', approvalPending: true,
    catalogueItemName: 'Standard laptop', estimatedCost: 900, currency: 'GBP', requesterName: 'Dana Demo', requesterEmail: 'demo@example.test',
    formData: { title: 'New starter laptop', equipment: 'laptop', accessories: ['dock'] }, events: [{ id: 'evt_1', type: 'service_request_created', at: '2026-12-19T09:00:00Z', actorName: 'Dana Demo', message: 'Service request created from catalogue item “Standard laptop”.' }],
    createdAt: '2026-12-19T09:00:00Z', updatedAt: '2026-12-19T09:00:00Z', permissions: { canCancel: true, canReopen: false, canMessage: true },
  }];
  const incident = {
    id: 'tkt_1', number: 'INC-000001', title: 'Printer jamming', description: 'The third-floor printer jams.', status: 'resolved', statusLabel: 'Resolved', statusIcon: 'bi-check-circle', priority: 'low', priorityLabel: 'Low',
    categoryLabel: 'Hardware', createdAt: '2026-12-18T09:00:00Z', updatedAt: '2026-12-18T12:00:00Z', resolvedAt: '2026-12-18T12:00:00Z', closedAt: null,
    expectedResolutionAt: null, requesterName: 'Dana Demo', requesterEmail: 'demo@example.test',
    timeline: [{ id: 'cmt_1', kind: 'reply', at: '2026-12-18T10:00:00Z', authorName: 'Alex Morgan', body: 'We cleared the paper jam.', message: null }],
    permissions: { canReply: true, replyReopens: true }, feedback: { id: 'fbk_1', status: 'pending', url: '#/feedback?token=abc', expired: false },
  };
  let requestsData = requests;
  stubDataSource({
    getPlazaOverview: async () => overview(),
    listPlazaRequests: async () => ({ items: requestsData, counts: { total: requestsData.length } }),
    getPlazaRequest: async () => requests[0],
    messagePlazaRequest: async (id, payload) => {
      messages.push({ id, payload });
      requests[0].events.push({ id: 'evt_2', type: 'service_request_message', at: '2026-12-19T10:00:00Z', actorName: 'Dana Demo', message: `Requester follow-up: ${payload.body}` });
      requests[0].statusLabel = 'Awaiting approval';
      return requests[0];
    },
    listPlazaIncidents: async () => ({ items: [incident], counts: { total: 1, open: 0 } }),
    getPlazaIncident: async () => incident,
    replyPlazaIncident: async (id, payload) => {
      replies.push({ id, payload });
      return { ...incident, status: 'in_progress', statusLabel: 'In progress', permissions: { canReply: true, replyReopens: false }, timeline: [...incident.timeline, { id: 'cmt_2', kind: 'reply', at: '2026-12-19T11:00:00Z', authorName: 'Dana Demo', body: payload.body, message: null }] };
    },
  });
  await renderWorkPlazaPage({ path: '/plaza', query: { tab: 'requests' }, params: {}, isCurrent: () => true });
  const requestCard = await waitFor(() => document.querySelector('[data-plaza-request-card="srv_1"]'));
  assert.match(requestCard.textContent, /SR-000101/);
  assert.match(requestCard.textContent, /Awaiting manager approval/);
  requestCard.querySelector('[data-plaza-open-request="srv_1"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /Submitted details/);
  assert.match(modal.textContent, /Accessories/);
  modal.querySelector('#plaza-request-message').value = 'Please confirm delivery day.';
  modal.querySelector('[data-plaza-send-request-message]').click();
  await waitFor(() => messages.length === 1);
  assert.equal(messages[0].id, 'srv_1');
  assert.equal(messages[0].payload.body, 'Please confirm delivery day.');
  await waitFor(() => !document.querySelector('.modal.show'));

  await renderWorkPlazaPage({ path: '/plaza', query: { tab: 'incidents' }, params: {}, isCurrent: () => true });
  const incidentCard = await waitFor(() => document.querySelector('[data-plaza-incident-card="tkt_1"]'));
  assert.match(incidentCard.textContent, /INC-000001/);
  incidentCard.querySelector('[data-plaza-open-incident="tkt_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /We cleared the paper jam/);
  assert.match(modal.textContent, /reopens it automatically/);
  modal.querySelector('#plaza-incident-reply').value = 'The printer is jamming again.';
  modal.querySelector('[data-plaza-send-incident-reply]').click();
  await waitFor(() => replies.length === 1);
  assert.equal(replies[0].id, 'tkt_1');
  assert.equal(replies[0].payload.body, 'The printer is jamming again.');
  await waitFor(() => !document.querySelector('.modal.show'));
});

test('Work Plaza approval inbox rejects with a reason and calls decision API; feedback and help surfaces render', async () => {
  const decisions = [];
  let approvalRows = [{
    approval: { id: 'apr_1', parentType: 'service_request', parentId: 'srv_1', title: 'SR-000101 — Standard laptop', chainName: 'Service request approval', status: 'pending', statusLabel: 'Pending', permissions: { canDecide: true } },
    request: { id: 'srv_1', reference: 'SR-000101', title: 'New starter laptop', description: 'Please prepare a laptop.', catalogueItemName: 'Standard laptop', requesterName: 'Dana Demo', createdAt: '2026-12-19T09:00:00Z', estimatedCost: 900, currency: 'GBP', formData: { title: 'New starter laptop', equipment: 'laptop' } },
  }];
  stubDataSource({
    getPlazaOverview: async () => overview(),
    listPlazaApprovals: async () => ({ items: approvalRows, counts: { total: approvalRows.length } }),
    decidePlazaApproval: async (id, payload) => {
      decisions.push({ id, payload });
      approvalRows = [];
      return { approval: { id, status: payload.action === 'reject' ? 'rejected' : 'approved' }, request: { id: 'srv_1', reference: 'SR-000101', status: 'rejected' } };
    },
    listPlazaFeedback: async () => ({ items: [
      { id: 'fbk_1', ticketId: 'tkt_1', ticketNumber: 'INC-000001', ticketTitle: 'Printer jamming', status: 'pending', expired: false, expiresAt: '2027-01-18T00:00:00Z', url: '#/feedback?token=abc123' },
      { id: 'fbk_2', ticketId: 'tkt_2', ticketNumber: 'INC-000002', ticketTitle: 'VPN drop', status: 'submitted', score: 5, comment: 'Quick fix.', submittedAt: '2026-12-18T12:00:00Z', expired: false, url: null },
    ], counts: { total: 2, pending: 1, submitted: 1 } }),
    listPlazaHelp: async () => ({ items: [{ id: 'kb_1', reference: 'KB-000001', title: 'Reconnect VPN', summary: 'Steps to reconnect the VPN client.', category: 'howto', tags: ['vpn'] }], counts: { total: 1 } }),
    getPlazaHelp: async () => ({ id: 'kb_1', reference: 'KB-000001', title: 'Reconnect VPN', summary: 'Steps to reconnect the VPN client.', category: 'howto', body: 'Open the VPN client and choose the backup gateway.', tags: ['vpn'] }),
  });
  await renderWorkPlazaPage({ path: '/plaza', query: { tab: 'approvals' }, params: {}, isCurrent: () => true });
  const approvalCard = await waitFor(() => document.querySelector('[data-plaza-approval-card="apr_1"]'));
  assert.match(approvalCard.textContent, /New starter laptop/);
  approvalCard.querySelector('[data-plaza-reject="apr_1"]').click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('[data-plaza-save-decision]').click();
  assert.match(modal.querySelector('[data-plaza-modal-error]').textContent, /rejection reason/);
  assert.equal(decisions.length, 0);
  modal.querySelector('#plaza-decision-note').value = 'Not approved this quarter.';
  modal.querySelector('[data-plaza-save-decision]').click();
  await waitFor(() => decisions.length === 1);
  assert.deepEqual(decisions[0], { id: 'apr_1', payload: { action: 'reject', note: 'Not approved this quarter.' } });
  await waitFor(() => !document.querySelector('.modal.show'));

  await renderWorkPlazaPage({ path: '/plaza', query: { tab: 'feedback' }, params: {}, isCurrent: () => true });
  const feedbackCards = await waitFor(() => document.querySelectorAll('[data-plaza-feedback-card]'));
  assert.equal(feedbackCards.length, 2);
  assert.ok(document.querySelector('[data-plaza-feedback-card="fbk_1"] a[href="#/feedback?token=abc123"]'));
  assert.match(document.querySelector('[data-plaza-feedback-card="fbk_2"]').textContent, /5 \/ 5/);

  await renderWorkPlazaPage({ path: '/plaza', query: { tab: 'help' }, params: {}, isCurrent: () => true });
  const helpCard = await waitFor(() => document.querySelector('[data-plaza-help-card="kb_1"]'));
  assert.match(helpCard.textContent, /Reconnect VPN/);
  helpCard.querySelector('[data-plaza-help-open="kb_1"]').click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.textContent, /Open the VPN client and choose the backup gateway/);
  await waitFor(() => !document.querySelector('.modal.show') || document.querySelector('.modal.show').textContent.includes('Reconnect VPN'));
});
