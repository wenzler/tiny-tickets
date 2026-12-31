import test, { beforeEach, afterEach } from 'node:test';
import assert from 'node:assert/strict';
import { createDom, installGlobals, resetDomState, waitFor } from './setup.mjs';

let dom = createDom();
installGlobals(dom);

const { store } = await import('../../public/assets/js/core/store.js');
const { dataSource } = await import('../../public/assets/js/data/index.js');
const { renderChangesPage } = await import('../../public/assets/js/ui/tiny-tickets/changes.js');
const { renderProblemsPage } = await import('../../public/assets/js/ui/tiny-tickets/problems.js');
const { renderReportsPage } = await import('../../public/assets/js/ui/tiny-tickets/reports.js');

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
  store.state.permissions = ['*'];
});

afterEach(() => {
  for (const [name, impl] of Object.entries(originalMethods)) {
    dataSource[name] = impl;
    delete originalMethods[name];
  }
});

function changeRow(overrides = {}) {
  return {
    id: 'chg_1', reference: 'CHG-000001', title: 'Payroll database upgrade', description: 'Upgrade the payroll database engine.',
    reason: 'Vendor support ends soon.',
    type: 'normal', typeLabel: 'Normal change', typeColor: 'primary', typeIcon: 'bi-arrow-left-right',
    status: 'in_progress', statusLabel: 'In progress', statusColor: 'warning', statusIcon: 'bi-lightning-charge-fill', statusGroup: 'current',
    risk: 'high', riskLabel: 'High', riskColor: 'danger', riskIcon: 'bi-shield-exclamation',
    impact: 'high', impactLabel: 'High', impactShortLabel: 'High',
    plannedStart: '2026-12-19T10:00:00Z', plannedEnd: '2026-12-19T12:00:00Z',
    assets: [{ id: 'ast_1', ciNumber: 'CI-000001', name: 'Payroll', typeIcon: 'bi-hdd-stack' }],
    createdByName: 'Dana Demo', hasCollisions: true, collisionCount: 1, hasFreezeConflict: false, freezeCount: 0,
    createdAt: '2026-12-18T09:00:00Z', updatedAt: '2026-12-19T09:00:00Z',
    ...overrides,
  };
}

test('Changes list uses server-side bootstrap-table with tab buckets, stacked details and consistent open actions', async () => {
  const calls = [];
  const rows = [
    changeRow(),
    changeRow({ id: 'chg_2', reference: 'CHG-000002', title: 'Portal certificate rotation', description: 'Rotate portal TLS certificates.', status: 'approved', statusLabel: 'Approved', statusColor: 'info', statusGroup: 'upcoming', hasCollisions: false, collisionCount: 0 }),
    changeRow({ id: 'chg_3', reference: 'CHG-000003', title: 'Archive server retirement', description: 'Retire the old archive server.', status: 'completed', statusLabel: 'Completed', statusColor: 'success', statusGroup: 'past', hasCollisions: false, collisionCount: 0 }),
  ];
  const counts = { current: 1, upcoming: 1, past: 1 };
  stubDataSource({
    listChanges: async (params) => {
      calls.push(params);
      if (params.table === '1') {
        const bucket = params.bucket || 'all';
        const bucketRows = bucket === 'all' ? rows : rows.filter((row) => row.statusGroup === bucket);
        return { scope: 'full', ownedCiCount: 0, counts, collisionCount: 1, bucket, total: bucketRows.length, rows: bucketRows };
      }
      return { scope: 'full', ownedCiCount: 0, counts, current: [rows[0]], upcoming: [rows[1]], past: [rows[2]] };
    },
  });
  await renderChangesPage({ query: {}, params: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-change-card="chg_1"]'));
  assert.match(card.textContent, /CHG-000001/);
  assert.match(card.textContent, /Payroll database upgrade/);
  assert.match(card.textContent, /CI-000001/);
  assert.ok(document.querySelector('#changes-table').closest('.bootstrap-table'));
  assert.ok(document.querySelector('#changes-table').classList.contains('tt-table-stack'));
  const changeRowEl = document.querySelector('[data-change-row="chg_1"]');
  assert.ok(changeRowEl);
  assert.ok(changeRowEl.classList.contains('tt-row-clickable'));
  assert.equal(changeRowEl.dataset.rowHref, '#/changes/chg_1');
  assert.ok(document.querySelector('a[href="#/changes/chg_1"]'));
  assert.equal(document.querySelector('#changes-table [aria-label="Open change CHG-000001"]'), null);
  changeRowEl.querySelector('td.tt-col-schedule').click();
  assert.equal(window.location.hash, '#/changes/chg_1');
  assert.ok(document.querySelector('.tt-change-tabs [data-change-tab="current"].active'));
  assert.ok(calls.some((params) => params.table === '1' && params.bucket === 'current'));
  assert.ok(document.querySelector('.bootstrap-table .fixed-table-toolbar input'));

  document.querySelector('[data-change-tab="upcoming"]').click();
  const upcomingCard = await waitFor(() => document.querySelector('[data-change-card="chg_2"]'));
  assert.match(upcomingCard.textContent, /Portal certificate rotation/);
  assert.ok(calls.some((params) => params.table === '1' && params.bucket === 'upcoming'));
  assert.equal(document.querySelector('[data-change-card="chg_1"]'), null, 'tab switch replaces rows server-side');
  assert.ok(document.querySelector('[data-change-tab="upcoming"]').classList.contains('active'));
});

test('Problems list uses server-side bootstrap-table buckets with stacked workaround and asset details', async () => {
  const calls = [];
  const openRow = {
    id: 'prb_1', reference: 'PRB-000001', title: 'Recurring batch failure', description: 'Nightly payroll batch stops intermittently.',
    status: 'investigating', priority: 'high', priorityLabel: 'High', ownerName: 'Dana Demo',
    workaround: 'Restart the batch worker before 02:00.', assets: [{ id: 'ast_1', ciNumber: 'CI-000001', name: 'Payroll' }],
    createdAt: '2026-12-18T09:00:00Z', updatedAt: '2026-12-19T09:00:00Z',
  };
  const knownRow = { ...openRow, id: 'prb_2', reference: 'PRB-000002', title: 'Known printer spooler fault', status: 'known_error', workaround: 'Clear the spool queue.' };
  const pastRow = { ...openRow, id: 'prb_3', reference: 'PRB-000003', title: 'Resolved database lock issue', status: 'resolved', workaround: '', updatedAt: '2026-12-10T09:00:00Z' };
  const counts = { open: 2, knownErrors: 1, past: 1 };
  stubDataSource({
    listProblems: async (params) => {
      calls.push(params);
      const bucket = params.bucket || 'open';
      const rows = bucket === 'open' ? [openRow, knownRow] : bucket === 'knownErrors' ? [knownRow] : [pastRow];
      if (params.table === '1') return { counts, bucket, total: rows.length, rows };
      return { counts, open: [openRow, knownRow], knownErrors: [knownRow], past: [pastRow] };
    },
  });
  await renderProblemsPage({ query: {}, params: {}, isCurrent: () => true });
  const card = await waitFor(() => document.querySelector('[data-problem-card="prb_1"]'));
  assert.match(card.textContent, /PRB-000001/);
  assert.match(card.textContent, /Recurring batch failure/);
  assert.match(card.textContent, /Restart the batch worker/);
  assert.match(card.textContent, /CI-000001/);
  assert.ok(document.querySelector('#problems-table').closest('.bootstrap-table'));
  const problemRow = document.querySelector('[data-problem-row="prb_1"]');
  assert.ok(problemRow);
  assert.ok(problemRow.classList.contains('tt-row-clickable'));
  assert.equal(problemRow.dataset.rowHref, '#/problems/prb_1');
  assert.ok(document.querySelector('a[href="#/problems/prb_1"]'));
  assert.equal(document.querySelector('#problems-table [aria-label="Open problem PRB-000001"]'), null);
  problemRow.querySelector('td.tt-col-status').click();
  assert.equal(window.location.hash, '#/problems/prb_1');
  assert.ok(calls.some((params) => params.table === '1' && params.bucket === 'open'));

  document.querySelector('[data-problem-tab="knownErrors"]').click();
  await waitFor(() => calls.some((params) => params.table === '1' && params.bucket === 'knownErrors'));
  await waitFor(() => !document.querySelector('[data-problem-card="prb_1"]'));
  const knownCard = await waitFor(() => document.querySelector('[data-problem-card="prb_2"]'));
  assert.match(knownCard.textContent, /Known printer spooler fault/);
  assert.equal(document.querySelector('[data-problem-card="prb_1"]'), null);
});

test('Service reports render owned services, vulnerabilities, CMDB health and backlog as bootstrap-tables with stacked details', async () => {
  store.state.permissions = ['app:tiny_tickets:reports.view', 'app:tiny_tickets:assets.view'];
  stubDataSource({
    getServiceOwnerReport: async () => ({
      generatedAt: '2026-12-19T10:00:00Z', owner: { id: 'usr_demo', name: 'Dana Demo' },
      ownedCiCount: 2, ownedServiceCount: 1,
      satisfaction: { total: 1, responses: 1, pending: 0, averageScore: 5, satisfactionPercent: 100 },
      services: [{
        id: 'ast_svc', ciNumber: 'CI-000100', name: 'Payroll Service', criticality: 'critical', environment: 'production',
        slaLevel: { name: 'Gold', responseMinutes: 15, resolutionMinutes: 240 },
        years: { 2025: { total: 2, resolutionCompliance: 80, responseCompliance: 85 }, 2026: { total: 4, resolutionCompliance: 95, responseCompliance: 92 } },
        trend: { lastYear: 2025, currentYear: 2026 },
        kcs: { publishedCount: 3, missingCoverage: false },
        counts: { openIncidents: 1, activeChanges: 1, openProblems: 0, openServiceRequests: 2 },
        satisfaction: { total: 1, responses: 1, pending: 0, averageScore: 5, satisfactionPercent: 100 },
        vulnerabilities: { summary: { total: 1, bySeverity: { critical: 1 }, affectedCiCount: 1 } },
      }],
      kcsMissingCoverage: [],
      vulnerabilities: {
        summary: { total: 1, bySeverity: { critical: 1 }, affectedCiCount: 1 }, importedCount: 4,
        findings: [{ cveId: 'CVE-2026-2001', title: 'Payroll web RCE', description: 'Remote code execution flaw.', severity: 'critical', cvssScore: 9.8, matchedProduct: 'payroll:web', matchedVersion: '2.1', versionUnknown: false, asset: { id: 'ast_svc', ciNumber: 'CI-000100', name: 'Payroll Service', type: 'service', environment: 'production', criticality: 'critical' } }],
      },
      cmdbHealth: { refreshDue: [{ id: 'ast_svc', ciNumber: 'CI-000100', name: 'Payroll Service', date: '2026-12-30', overdue: false }], eol: [], vendorSupport: [], compliance: [] },
      backlog: {
        counts: { incidents: 1 },
        incidents: [{ id: 'tkt_1', reference: 'INC-000001', title: 'Payroll outage', status: 'in_progress', service: 'Payroll Service' }],
        changes: [], problems: [], serviceRequests: [],
      },
    }),
    listServiceProfiles: async () => ({ items: [{ id: 'ast_svc', ciNumber: 'CI-000100', name: 'Payroll Service' }] }),
  });
  await renderReportsPage({ query: {}, params: {}, isCurrent: () => true });
  const serviceCard = await waitFor(() => document.querySelector('[data-service-card="ast_svc"]'));
  assert.match(serviceCard.textContent, /CI-000100 - Payroll Service/);
  assert.match(serviceCard.textContent, /Open incidents 1/);
  const serviceRow = document.querySelector('[data-service-row="ast_svc"]');
  const serviceRowText = serviceRow.textContent;
  assert.ok(serviceRow.classList.contains('tt-row-clickable'));
  assert.equal(serviceRow.dataset.rowHref, '#/configuration?view=ast_svc');
  assert.equal(document.querySelector('#report-services-table [aria-label="Open service CI-000100"]'), null);
  assert.match(serviceRowText, /95% vs 80%/);
  assert.match(serviceRowText, /Vulnerabilities \(service \+ dependencies\)/);
  const servicesTable = document.querySelector('#report-services-table');
  assert.ok(servicesTable && servicesTable.closest('.bootstrap-table'));
  assert.ok(servicesTable.classList.contains('tt-table-stack'));

  const findingsTable = await waitFor(() => {
    const table = document.querySelector('#report-vulnerabilities-table');
    return table && table.querySelector('[data-cve-id], tbody td') ? table : null;
  });
  assert.ok(findingsTable.closest('.bootstrap-table'));
  assert.match(document.querySelector('[data-vulnerability-report]').textContent, /CVE-2026-2001/);
  assert.ok(document.querySelector('[data-vulnerability-report] a[href="https://nvd.nist.gov/vuln/detail/CVE-2026-2001"]'));

  const healthTable = document.querySelector('#report-health-table');
  assert.ok(healthTable && healthTable.closest('.bootstrap-table'));
  assert.match(document.querySelector('[data-cmdb-health-report]').textContent, /Refresh \/ revalidation due/);
  assert.match(document.querySelector('[data-cmdb-health-report]').textContent, /CI-000100/);
  const healthRow = document.querySelector('#report-health-table tbody tr[data-index="0"]');
  assert.ok(healthRow.classList.contains('tt-row-clickable'));
  assert.equal(healthRow.dataset.rowHref, '#/configuration?view=ast_svc');

  const backlogTable = document.querySelector('#report-backlog-table');
  assert.ok(backlogTable && backlogTable.closest('.bootstrap-table'));
  const backlogText = document.querySelector('[data-report-backlog]').textContent;
  assert.match(backlogText, /INC-000001/);
  assert.match(backlogText, /Payroll outage/);
  assert.ok(document.querySelector('[data-report-backlog] a[href="#/tickets/tkt_1"]'));
  const backlogRow = document.querySelector('#report-backlog-table tbody tr[data-index="0"]');
  assert.ok(backlogRow.classList.contains('tt-row-clickable'));
  assert.equal(backlogRow.dataset.rowHref, '#/tickets/tkt_1');
});
