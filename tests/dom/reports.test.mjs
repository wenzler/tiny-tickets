import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderKpiReportPage } = await import('../../public/assets/js/ui/tiny-tickets/report-kpis.js');
const reportForm = JSON.parse(fs.readFileSync(new URL('../../config/forms/report_subscription.json', import.meta.url), 'utf8'));

const originalMethods = {};
function stubDataSource(methods) {
  for (const [name, impl] of Object.entries(methods)) {
    if (!(name in originalMethods)) originalMethods[name] = dataSource[name];
    dataSource[name] = impl;
  }
}

beforeEach(() => {
  dom.window.close();
  dom = createDom();
  installGlobals(dom);
  resetDomState(dom, store);
  store.state.permissions = ['app:tiny_tickets:reports.view'];
  store.state.meta = {
    app: { name: 'Tiny Tickets', version: '1.0.0' },
    roles: [], groups: [{ id: 'grp_1', name: 'Service Desk', active: true }],
    priorities: [], categories: [], timezones: ['UTC'],
    reportCustomerOrganisations: [{ id: 'org_1', name: 'Acme Ltd', code: 'ACME' }],
    reportContracts: [{ id: 'ctr_1', name: 'Care Plan', reference: 'CTR-1', organisationId: 'org_1' }],
    reportServices: [{ id: 'ast_1', name: 'Payments', ciNumber: 'CI-0001' }],
  };
  store.state.tenant = { id: 'ten_1', name: 'Northwind Demo', slug: 'northwind-demo', timezone: 'UTC' };
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

function reportFixture(params = {}) {
  return {
    generatedAt: '2026-12-24T10:00:00Z',
    filters: { ...params, from: '2026-12-01', to: '2026-12-24', timezone: 'UTC', limit: 2000 },
    scope: { driver: 'json', bounded: true, rowLimit: 2000, truncated: false, datasets: {} },
    definitions: [],
    metricFormats: { volume: { label: 'Volume', unit: 'count', precision: 0 } },
    filterOptions: {
      customerOrganisations: [{ id: 'org_1', name: 'Acme Ltd', code: 'ACME' }],
      contracts: [{ id: 'ctr_1', name: 'Care Plan', reference: 'CTR-1', organisationId: 'org_1' }],
    },
    customerDetails: {
      organisations: [{ id: 'org_1', name: 'Acme Ltd', code: 'ACME', status: 'active', contracts: 1, activeContracts: 1, expiringWithin90Days: 0, incidents: 3, openIncidents: 1, majorIncidents: 0, serviceRequests: 2, openServiceRequests: 1, satisfactionPercent: 80 }],
      contracts: [{ id: 'ctr_1', reference: 'CTR-1', name: 'Care Plan', organisationName: 'Acme Ltd', status: 'active', endDate: '2027-01-01', incidents: 3, openIncidents: 1, serviceRequests: 2, openServiceRequests: 1, satisfactionPercent: 80 }],
    },
    kpis: {
      incidents: { volume: 3, open: 1 },
      service_requests: { volume: 2 }, changes: {}, releases: {}, problems: {}, knowledge: {}, improvement: {},
      customers: { organisations: 1, activeOrganisations: 1, contracts: 1, activeContracts: 1, expiringWithin90Days: 0, affectedIncidents: 3 },
    },
  };
}

test('KPI report renders customer/contract dashboard rows and filters, with scheduled report controls', async () => {
  const calls = [];
  stubDataSource({
    getKpiReport: async (params) => { calls.push(params); return reportFixture(params); },
    listServiceProfiles: async () => ({ items: [{ id: 'ast_1', ciNumber: 'CI-0001', name: 'Payments' }] }),
    getReportSubscriptionsOverview: async () => ({ items: [{
      id: 'rptsub_1', name: 'Weekly ops', recipients: ['ops@example.test'], schedule: 'weekly', dayOfWeek: 1,
      hourUtc: 7, minuteUtc: 0, timezone: 'UTC', windowDays: 30, enabled: true, filters: { customerOrganisationId: 'org_1' },
      lastRunStatus: 'queued', lastError: null,
    }], total: 1 }),
    listReportRuns: async () => ({ items: [{
      id: 'rptrun_1', subscriptionId: 'rptsub_1', subscriptionName: 'Weekly ops', status: 'queued',
      recipients: ['ops@example.test'], messageIds: ['msg_1'], filters: { from: '2026-12-01', to: '2026-12-24' }, createdAt: '2026-12-24T07:00:00Z', error: null,
    }], total: 1 }),
  });
  await renderKpiReportPage({ query: { customerOrganisationId: 'org_1', contractId: 'ctr_1' }, params: {}, isCurrent: () => true });
  const body = await waitFor(() => document.querySelector('[data-page-body]'));
  await waitFor(() => body.querySelector('[data-customer-dashboard-org="org_1"]'));
  assert.equal(calls[0].customerOrganisationId, 'org_1');
  assert.equal(calls[0].contractId, 'ctr_1');
  assert.equal(body.querySelector('#kpi-customer').value, 'org_1');
  assert.equal(body.querySelector('#kpi-contract').value, 'ctr_1');
  assert.match(body.querySelector('[data-customer-dashboard-org="org_1"]').textContent, /Acme Ltd/);
  assert.match(body.querySelector('[data-customer-dashboard-org="org_1"]').textContent, /1\/1/);
  assert.match(body.querySelector('[data-contract-dashboard-row="ctr_1"]').textContent, /Care Plan/);
  assert.ok(body.querySelector('[data-report-subscription-id="rptsub_1"]'));
  assert.match(body.querySelector('[data-report-subscription-id="rptsub_1"]').textContent, /Weekly ops/);
  assert.ok(body.querySelector('[data-report-run-id="rptrun_1"]'));
  for (const table of body.querySelectorAll('[data-customer-dashboard-table], [data-contract-dashboard-table], [data-report-run-log]')) {
    assert.ok(table.classList.contains('tt-table'), `KPI plain table ${table.dataset ? Object.keys(table.dataset).join(',') : ''} uses tt-table`);
    const tableBody = table.closest('.tt-card-body');
    assert.ok(tableBody && !tableBody.classList.contains('tt-card-body-flush'), 'KPI plain tables stay inside padded card bodies');
  }
});

test('KPI report page creates and runs scheduled report subscriptions through the data-driven form', async () => {
  const subscriptions = [];
  let createdPayload = null;
  const runIds = [];
  stubDataSource({
    getKpiReport: async (params) => reportFixture(params),
    listServiceProfiles: async () => ({ items: [] }),
    getForm: async (name) => {
      if (name !== 'report_subscription') throw new Error('unexpected form ' + name);
      return reportForm;
    },
    getReportSubscriptionsOverview: async () => ({ items: subscriptions, total: subscriptions.length }),
    listReportRuns: async () => ({ items: [], total: 0 }),
    createReportSubscription: async (payload) => {
      createdPayload = payload;
      const created = { ...payload, id: 'rptsub_new', recipients: String(payload.recipients || '').split(/[\s,;]+/).map((v) => v.trim()).filter(Boolean), lastRunStatus: null, lastError: null };
      subscriptions.push(created);
      return created;
    },
    runReportSubscription: async (id) => { runIds.push(id); return { jobId: 'job_1', subscriptionId: id, status: 'queued' }; },
  });
  await renderKpiReportPage({ query: {}, params: {}, isCurrent: () => true });
  await waitFor(() => document.querySelector('[data-action="new-report-subscription"]'));
  document.querySelector('[data-action="new-report-subscription"]').click();
  const modal = await waitFor(() => document.querySelector('.modal.show'));
  await waitFor(() => modal.querySelector('input[name="name"]'));
  modal.querySelector('input[name="name"]').value = 'Daily service report';
  modal.querySelector('textarea[name="recipients"]').value = 'ops@example.test, manager@example.test';
  modal.querySelector('select[name="schedule"]').value = 'daily';
  modal.querySelector('select[name="schedule"]').dispatchEvent(new Event('change', { bubbles: true }));
  modal.querySelector('input[name="hourUtc"]').value = '6';
  modal.querySelector('input[name="minuteUtc"]').value = '30';
  modal.querySelector('input[name="windowDays"]').value = '14';
  modal.querySelector('select[name="filterCustomerOrganisationId"]').value = 'org_1';
  modal.querySelector('[data-modal-submit]').click();
  await waitFor(() => createdPayload !== null && !document.querySelector('.modal.show'));
  assert.equal(createdPayload.name, 'Daily service report');
  assert.deepEqual(createdPayload.recipients, 'ops@example.test, manager@example.test');
  assert.equal(createdPayload.schedule, 'daily');
  assert.equal(createdPayload.dayOfWeek, null);
  assert.equal(createdPayload.hourUtc, 6);
  assert.equal(createdPayload.minuteUtc, 30);
  assert.equal(createdPayload.windowDays, 14);
  assert.deepEqual(createdPayload.filters, { customerOrganisationId: 'org_1' });
  await waitFor(() => document.querySelector('[data-report-subscription-id="rptsub_new"]'));

  document.querySelector('[data-action="run-report-subscription"]').click();
  await waitFor(() => runIds.length === 1);
  assert.deepEqual(runIds, ['rptsub_new']);
});
