import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderTicketDetailPage } = await import('../../public/assets/js/ui/tiny-tickets/ticket-detail.js');
const { renderDashboardPage } = await import('../../public/assets/js/ui/tiny-tickets/dashboard.js');

const commandForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/major_incident_command.json', import.meta.url), 'utf8'));
const updateForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/major_incident_update.json', import.meta.url), 'utf8'));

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
      },
      enabled: ['tiny_tickets'], canManage: true,
    },
    platform: { canAccessSetup: true, mainApp: { current: 'tiny_tickets', entryRoute: '/dashboard', label: 'Tiny Tickets', options: [] } },
    roles: [], groups: [{ id: 'grp_1', name: 'Service Desk', code: 'SERVICE-DESK', active: true }],
    assignableUsers: [],
    majorIncidentUsers: [
      { id: 'usr_demo', label: 'Dana Demo', name: 'Dana Demo', email: 'demo@example.test', active: true },
      { id: 'usr_alex', label: 'Alex Morgan', name: 'Alex Morgan', email: 'alex@example.test', active: true },
      { id: 'usr_sofia', label: 'Sofia Rossi', name: 'Sofia Rossi', email: 'sofia@example.test', active: true },
    ],
    assets: [], ownedAssets: [], timezones: ['UTC'], assetTypes: [], categories: [], complianceStatuses: [],
    activeStatuses: ['new', 'assigned', 'in_progress', 'on_hold'],
    priorities: [{ id: 'high', label: 'High' }, { id: 'critical', label: 'Critical' }],
  };
}

function ticketPayload(overrides = {}) {
  return {
    id: 'tkt_major', number: 'INC-000777', title: 'Customer portal outage', description: 'The customer portal is unavailable for all users.',
    status: 'new', statusLabel: 'New', statusColor: 'info', statusIcon: 'bi-circle',
    priority: 'high', priorityLabel: 'High', priorityShortLabel: 'High', priorityColor: 'warning', priorityIcon: 'bi-flag',
    impact: 'high', urgency: 'high', impactLabel: 'High', urgencyLabel: 'High',
    majorIncident: false, majorStatus: null,
    category: 'network', categoryLabel: 'Network', subcategory: null, subcategoryLabel: null,
    channel: 'phone', channelLabel: 'Phone',
    requesterName: 'Rita Requester', requesterEmail: 'rita@example.test', requesterUserId: 'usr_rita',
    assetIds: [], assets: [], assetCount: 0,
    groupId: 'grp_1', groupName: 'Service Desk', assigneeId: 'usr_demo', assigneeName: 'Dana Demo', assigneeEmail: 'demo@example.test',
    createdAt: '2026-12-19T09:00:00.000Z', updatedAt: '2026-12-19T09:00:00.000Z', resolvedAt: null, closedAt: null, version: 1, archived: false,
    sla: null, timeline: [], events: [], comments: [], allowedTransitions: ['in_progress'], statusOptions: ['new', 'in_progress'],
    resolutionCode: null, resolutionCodeLabel: null, resolutionNotes: null,
    requester: { name: 'Rita Requester', email: 'rita@example.test', userId: 'usr_rita', notifyRequester: true, emailPreferenceUpdatedAt: null, emailPreferenceSource: null },
    permissions: { canUpdate: true, canComment: true, canCommentInternal: true, canAssign: true },
    access: { read: true, update: true, comment: true, comment_internal: true, assign: true, major_manage: true },
    ...overrides,
  };
}

function undeclaredPanel() {
  return {
    ticketId: 'tkt_major', reference: 'INC-000777', title: 'Customer portal outage', status: 'new', priority: 'critical',
    majorIncident: false, majorStatus: null, majorStatusLabel: null, majorIncidentDeclaredAt: null, majorIncidentDeclaredById: null,
    majorticket: undefined, stakeholderSummary: '', nextUpdateDueAt: null, updates: [],
    permissions: { canManage: true, canPostUpdate: false, canPostInternal: false },
    access: { read: true, manage: true, post_update: false, post_internal: false },
    links: { problems: [], knownErrors: [], changes: [], changeFreezes: [], cis: [], children: [] },
    availableChildIncidents: [], pir: null,
  };
}

function declaredPanel(updates = []) {
  return {
    ticketId: 'tkt_major', reference: 'INC-000777', title: 'Customer portal outage', status: 'new', priority: 'critical',
    majorIncident: true, majorStatus: 'monitoring', majorStatusLabel: 'Monitoring',
    majorIncidentDeclaredAt: '2026-12-19T09:05:00.000Z', majorIncidentDeclaredById: 'usr_demo', majorIncidentDeclaredByName: 'Dana Demo',
    incidentCommanderId: 'usr_alex', incidentCommanderName: 'Alex Morgan',
    commsLeadId: 'usr_sofia', commsLeadName: 'Sofia Rossi', scribeId: 'usr_demo', scribeName: 'Dana Demo',
    stakeholderSummary: 'Portal unavailable; mitigation in progress.', nextUpdateDueAt: '2026-12-19T10:00:00.000Z',
    updates,
    permissions: { canManage: true, canPostUpdate: true, canPostInternal: true },
    access: { read: true, manage: true, post_update: true, post_internal: true },
    links: {
      problems: [{ id: 'prb_1', reference: 'PRB-000001', title: 'Portal outage root cause', status: 'known_error', statusLabel: 'Known error', isKnownError: true, workaround: 'Use backup path.' }],
      knownErrors: [{ id: 'prb_1', reference: 'PRB-000001', title: 'Portal outage root cause', status: 'known_error', statusLabel: 'Known error', isKnownError: true, workaround: 'Use backup path.' }],
      changes: [{ id: 'chg_1', reference: 'CHG-000001', title: 'Portal rollback change', status: 'approved', statusLabel: 'Approved', type: 'emergency', typeLabel: 'Emergency', risk: 'high', riskLabel: 'High', plannedStart: '2026-12-19T10:00:00.000Z', plannedEnd: '2026-12-19T11:00:00.000Z', freezeConflicts: [] }],
      changeFreezes: [],
      cis: [{ id: 'ast_1', ciNumber: 'CI-000001', name: 'Customer Portal', type: 'service' }],
      children: [{ id: 'tkt_child', number: 'INC-000778', reference: 'INC-000778', title: 'Duplicate portal report', status: 'new', statusLabel: 'New' }],
    },
    availableChildIncidents: [{ id: 'tkt_child2', reference: 'INC-000779', title: 'Another duplicate report', status: 'new' }],
    pir: { id: 'pir_1', status: 'draft', title: 'Post-incident review - Customer portal outage' },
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

test('incident detail declares a major incident with command roles, posts a stakeholder update and shows linked records and PIR', async () => {
  const ticket = ticketPayload();
  let panel = undeclaredPanel();
  const declaredPayloads = [];
  const postedUpdates = [];

  stubDataSource({
    getForm: async (name) => {
      if (name === 'major_incident_command') return commandForm;
      if (name === 'major_incident_update') return updateForm;
      throw new Error(`Unexpected form ${name}`);
    },
    getTicket: async () => ticket,
    getMajorIncident: async () => panel,
    declareMajorIncident: async (id, payload) => {
      declaredPayloads.push({ id, payload });
      ticket.majorIncident = true;
      panel = declaredPanel([]);
      return panel;
    },
    addMajorIncidentUpdate: async (id, payload) => {
      postedUpdates.push({ id, payload });
      const update = {
        id: 'miu_1', tenantId: 'ten_1', ticketId: id, title: payload.title, body: payload.body,
        visibility: payload.visibility, visibilityLabel: payload.visibility === 'internal' ? 'Internal only' : 'Stakeholder',
        channel: payload.channel, channelLabel: payload.channel === 'email' ? 'Email' : 'Self-service portal',
        nextUpdateDueAt: payload.nextUpdateDueAt || null, authorId: 'usr_demo', authorName: 'Dana Demo', createdAt: '2026-12-19T09:20:00.000Z',
      };
      panel = declaredPanel([update]);
      return panel;
    },
    listAttachments: async () => ({ items: [], limits: { maxBytes: 1024, maxPerEntity: 5 } }),
    listTasks: async () => ({ parent: { type: 'ticket', id: 'tkt_major' }, tasks: [], total: 0, permissions: { canManage: true } }),
    listApprovals: async () => ({ parent: { type: 'ticket', id: 'tkt_major' }, approvals: [], total: 0, permissions: { canRequest: true } }),
  });

  await renderTicketDetailPage({ params: { id: 'tkt_major' }, path: '/tickets/tkt_major', query: {}, isCurrent: () => true });
  const declareButton = await waitFor(() => document.querySelector('[data-action="declare-major"]'));
  declareButton.click();
  let modal = await waitFor(() => document.querySelector('.modal.show'));
  assert.match(modal.querySelector('.modal-title').textContent, /Declare major incident/);
  modal.querySelector('select[name="incidentCommanderId"]').value = 'usr_alex';
  modal.querySelector('select[name="commsLeadId"]').value = 'usr_sofia';
  modal.querySelector('select[name="scribeId"]').value = 'usr_demo';
  modal.querySelector('select[name="majorStatus"]').value = 'monitoring';
  modal.querySelector('textarea[name="stakeholderSummary"]').value = 'Portal unavailable; mitigation in progress.';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => declaredPayloads.length === 1);
  assert.equal(declaredPayloads[0].id, 'tkt_major');
  assert.equal(declaredPayloads[0].payload.incidentCommanderId, 'usr_alex');
  assert.equal(declaredPayloads[0].payload.commsLeadId, 'usr_sofia');
  assert.equal(declaredPayloads[0].payload.majorStatus, 'monitoring');

  const panelEl = await waitFor(() => document.querySelector('[data-major-incident-panel][data-major-declared="true"]'));
  assert.match(panelEl.textContent, /Alex Morgan/);
  assert.match(panelEl.textContent, /Monitoring/);
  assert.ok(panelEl.querySelector('a[href="#/problems/prb_1"]'), 'linked problem link rendered');
  assert.ok(panelEl.querySelector('a[href="#/changes/chg_1"]'), 'linked change link rendered');
  assert.ok(panelEl.querySelector('a[href="#/configuration?view=ast_1"]'), 'linked CI rendered');
  assert.ok(panelEl.querySelector('[data-major-child="tkt_child"]'), 'linked child incident rendered');
  assert.match(panelEl.querySelector('[data-major-pir]').textContent, /Post-incident review/);

  const postButton = await waitFor(() => panelEl.querySelector('[data-action="post-major-update"]'));
  postButton.click();
  modal = await waitFor(() => document.querySelector('.modal.show'));
  modal.querySelector('input[name="title"]').value = 'Stakeholder mitigation update';
  modal.querySelector('textarea[name="body"]').value = 'Mitigation is in progress and restoration is being verified.';
  modal.querySelector('select[name="visibility"]').value = 'stakeholder';
  modal.querySelector('select[name="channel"]').value = 'email';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => postedUpdates.length === 1);
  assert.equal(postedUpdates[0].id, 'tkt_major');
  assert.equal(postedUpdates[0].payload.title, 'Stakeholder mitigation update');
  assert.equal(postedUpdates[0].payload.visibility, 'stakeholder');
  assert.equal(postedUpdates[0].payload.channel, 'email');
  const updateEl = await waitFor(() => document.querySelector('[data-major-update="miu_1"]'));
  assert.equal(updateEl.dataset.updateVisibility, 'stakeholder');
  assert.match(updateEl.textContent, /Mitigation is in progress and restoration is being verified/);
  assert.match(updateEl.textContent, /Stakeholder/);
  assert.match(updateEl.textContent, /Dana Demo/);
});

test('dashboard lists open major incidents with command status and next update', async () => {
  stubDataSource({
    getDashboard: async () => ({
      stats: { open: 3, unassigned: 1, breached: 0, atRisk: 0, resolvedToday: 0, majorOpen: 1, myOpen: 0, byStatus: {}, byPriority: {} },
      recent: [],
      attention: [],
      myOpen: [],
      majorIncidents: [ticketPayload({
        majorIncident: true, majorStatus: 'monitoring', priority: 'critical', priorityLabel: 'Critical', priorityShortLabel: 'Critical',
        incidentCommanderName: 'Alex Morgan', nextUpdateDueAt: '2026-12-19T10:00:00.000Z', updatedAt: '2026-12-19T09:05:00.000Z',
      })],
    }),
  });
  await renderDashboardPage({ query: {}, params: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-dashboard-major-incidents]'));
  const item = card.querySelector('[data-dashboard-major="tkt_major"]');
  assert.ok(item, 'major incident row rendered on dashboard');
  assert.equal(item.getAttribute('href'), '#/tickets/tkt_major');
  assert.match(item.textContent, /INC-000777/);
  assert.match(item.textContent, /monitoring/);
  assert.match(item.textContent, /Alex Morgan/);
  assert.match(card.textContent, /1 open/);
});
