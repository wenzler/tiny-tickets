import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { reportsTreeHtml } from '../ui/reports-tree.js';
import { initDataTable } from '../ui/table.js';

export async function renderReportsPage(navCtx) {
  const serviceId = navCtx.query?.serviceId || '';
  const shell = renderShell({ path: '/reports', title: 'Reports', subtitle: 'Service reports, operations and improvement - select a service to inspect detailed performance.', contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading report...</div></div>' });
  let r;
  let profileData = { items: [] };
  try {
    const [report, profiles] = await Promise.all([dataSource.getServiceOwnerReport(serviceId), dataSource.listServiceProfiles().catch(() => ({ items: [] }))]);
    r = report;
    profileData = profiles || { items: [] };
  } catch (e) { if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(e, 'Unable to load report'); return; }
  if (!navCtx.isCurrent()) return;
  const assetHref = (id) => `#/${store.can('app:tiny_tickets:assets.view') ? 'configuration' : 'my-cis'}?view=${encodeURIComponent(id)}`;
  const health = r.cmdbHealth || {};
  const services = Array.isArray(r.services) ? r.services : [];
  const findings = Array.isArray(r.vulnerabilities?.findings) ? r.vulnerabilities.findings : [];
  const backlog = r.backlog || {};
  const sevTone = (sev) => ({ critical: 'danger', high: 'danger', medium: 'warning', low: 'info', unknown: 'secondary' }[sev] || 'secondary');
  const sevIcon = (sev) => (sev === 'critical' ? 'bi-exclamation-octagon-fill' : sev === 'high' ? 'bi-exclamation-triangle-fill' : sev === 'medium' ? 'bi-exclamation-triangle' : 'bi-info-circle');
  const vulnSummary = (sum) => {
    const c = sum?.bySeverity || {};
    return `<span class="tt-chip me-1"><i class="bi bi-shield-exclamation" aria-hidden="true"></i>${sum?.total || 0} finding${(sum?.total || 0) === 1 ? '' : 's'}</span>` +
      (c.critical ? ' ' + badge(`Critical ${c.critical}`, 'danger', 'bi-exclamation-octagon-fill') : '') +
      (c.high ? ' ' + badge(`High ${c.high}`, 'danger', 'bi-exclamation-triangle-fill') : '') +
      (c.medium ? ' ' + badge(`Medium ${c.medium}`, 'warning', 'bi-exclamation-triangle') : '') +
      (c.low ? ' ' + badge(`Low ${c.low}`, 'info', 'bi-info-circle') : '');
  };
  const csatLine = (sat) => {
    if (!sat || !sat.responses) return '<span class="text-body-secondary">No feedback responses yet' + (sat?.pending ? ` (${escapeHtml(String(sat.pending))} awaiting)` : '') + '</span>';
    const tone = sat.satisfactionPercent >= 80 ? 'success' : sat.satisfactionPercent >= 60 ? 'warning' : 'danger';
    return `${badge(`${sat.satisfactionPercent}% satisfied`, tone, 'bi-emoji-smile')} <span class="small text-body-secondary">${escapeHtml(String(sat.averageScore))} / 5 avg &middot; ${escapeHtml(String(sat.responses))} response${sat.responses === 1 ? '' : 's'}${sat.pending ? ` &middot; ${escapeHtml(String(sat.pending))} awaiting` : ''}</span>`;
  };
  const reportHref = (key, id) => {
    if (key === 'incidents') return `#/tickets/${encodeURIComponent(id)}`;
    if (key === 'changes') return `#/changes/${encodeURIComponent(id)}`;
    if (key === 'problems') return `#/problems/${encodeURIComponent(id)}`;
    if (key === 'serviceRequests') return `#/service-requests?open=${encodeURIComponent(id)}`;
    return '#/dashboard';
  };
  const serviceOptions = (profileData.items || []).map((item) => `<option value="${escapeHtml(item.id)}"${item.id === serviceId ? ' selected' : ''}>${item.ciNumber ? `${escapeHtml(item.ciNumber)} &middot; ` : ''}${escapeHtml(item.name || '')}</option>`).join('');
  const reportsHeader = `${reportsTreeHtml('service')}
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-4">
      <div><h2 class="h5 fw-bold mb-1">Service reports</h2><p class="small text-body-secondary mb-0">Detailed service performance, SLO trends, CSAT, vulnerabilities and backlog for visible services.</p></div>
      <div class="d-flex align-items-center gap-2"><label class="form-label small fw-semibold mb-0" for="reports-service-select">Service</label>
        <select class="form-select form-select-sm" id="reports-service-select" style="max-width:320px" aria-label="Select service report"><option value="">All visible services</option>${serviceOptions}</select>
      </div>
    </div>`;

  const healthGroups = [
    ['refreshDue', 'Refresh / revalidation due'],
    ['eol', 'End of support / EOL'],
    ['vendorSupport', 'Vendor support ending'],
    ['compliance', 'Compliance flags expiring / issues'],
  ];
  const healthRows = healthGroups.flatMap(([key, label]) => (health[key] || []).map((x, index) => ({
    id: `${key}:${x.id ?? index}`,
    assetId: x.id,
    categoryLabel: label,
    ciNumber: x.ciNumber || '',
    name: x.name || '',
    date: x.date || '-',
    statusText: x.status ? String(x.status).replace(/_/g, ' ') : x.overdue ? 'Overdue' : 'Due within 90 days',
    statusTone: x.status ? 'danger' : x.overdue ? 'danger' : 'warning',
  })));

  const backlogDefs = [
    ['incidents', 'Open incidents'],
    ['changes', 'Active changes'],
    ['problems', 'Open problems'],
    ['serviceRequests', 'Open service requests'],
  ];
  const backlogRows = backlogDefs.flatMap(([key, label]) => (backlog[key] || []).map((x, index) => ({
    id: `${key}:${x.id ?? index}`,
    categoryLabel: label,
    reference: x.reference || '',
    title: x.title || '',
    status: String(x.status || '').replace(/_/g, ' '),
    service: x.service || '',
    href: reportHref(key, x.id),
  })));
  const backlogTotal = Object.values(backlog.counts || {}).reduce((a, b) => a + (Number(b) || 0), 0) || backlogRows.length;

  shell.contentEl.innerHTML = `${reportsHeader}
    <div class="row g-3 mb-4">
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Owned CIs</span><span class="tt-stat-icon"><i class="bi bi-hdd-stack"></i></span></div><div class="tt-stat-value">${r.ownedCiCount}</div></div></div>
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Owned services</span><span class="tt-stat-icon"><i class="bi bi-diagram-3"></i></span></div><div class="tt-stat-value">${r.ownedServiceCount}</div></div></div>
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">KCS gaps</span><span class="tt-stat-icon"><i class="bi bi-journal-bookmark"></i></span></div><div class="tt-stat-value">${r.kcsMissingCoverage?.length || 0}</div></div></div>
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Backlog items</span><span class="tt-stat-icon"><i class="bi bi-list-task"></i></span></div><div class="tt-stat-value">${backlogTotal}</div></div></div>
    </div>
    <h2 class="h5 fw-bold mb-3">Customer satisfaction (CSAT) - owned CIs &amp; services</h2>
    <div class="tt-card mb-4" data-satisfaction-report>
      <div class="tt-card-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">${csatLine(r.satisfaction)}</div>
        ${services.length ? `<div class="small text-body-secondary">${services.map((s) => `${escapeHtml(s.ciNumber)} &middot; ${escapeHtml(s.name)}: ${s.satisfaction?.responses ? `${escapeHtml(String(s.satisfaction.satisfactionPercent))}% (${escapeHtml(String(s.satisfaction.responses))} response${s.satisfaction.responses === 1 ? '' : 's'})` : 'no feedback yet'}`).join(' &middot; ')}</div>` : '<div class="small text-body-secondary">Feedback is tenant-wide on the improvement page; per-service satisfaction appears here for incidents linked to owned services.</div>'}
      </div>
    </div>
    <h2 class="h5 fw-bold mb-3">Owned services &amp; SLO trends</h2>
    ${services.length
      ? `<section class="tt-card tt-table-card mb-4" aria-label="Owned services"><div class="tt-card-body tt-card-body-flush"><table id="report-services-table" aria-label="Owned services and SLO trends"></table></div></section>`
      : '<div class="tt-card mb-4"><div class="tt-card-body tt-empty text-center py-4">You do not own any service CIs yet.</div></div>'}
    <h2 class="h5 fw-bold mb-3">KCS coverage gaps</h2>
    <div class="tt-card mb-4"><div class="tt-card-body">${(r.kcsMissingCoverage || []).length ? r.kcsMissingCoverage.map((s) => `<a class="tt-chip me-1 mb-1" href="${assetHref(s.id)}">${escapeHtml(s.ciNumber)} &middot; ${escapeHtml(s.name)}</a>`).join('') : '<span class="text-body-secondary">All owned services have published knowledge coverage.</span>'}</div></div>
    <h2 class="h5 fw-bold mb-3">Vulnerability management &mdash; NIST NVD findings</h2>
    <div class="tt-card mb-4" data-vulnerability-report>
      <div class="tt-card-body pb-2">
        <div class="d-flex flex-wrap align-items-center gap-2">${vulnSummary(r.vulnerabilities?.summary)}<span class="small text-body-secondary">&middot; ${escapeHtml(String(r.vulnerabilities?.importedCount ?? 0))} CVE definition${(r.vulnerabilities?.importedCount ?? 0) === 1 ? '' : 's'} imported &middot; ${escapeHtml(String(r.vulnerabilities?.summary?.affectedCiCount ?? 0))} affected CI${(r.vulnerabilities?.summary?.affectedCiCount ?? 0) === 1 ? '' : 's'}</span></div>
      </div>
      ${findings.length
        ? `<div class="tt-card-body tt-card-body-flush"><table id="report-vulnerabilities-table" aria-label="Vulnerability findings"></table></div>`
        : '<div class="tt-card-body pt-0"><div class="small text-body-secondary">No imported vulnerabilities match the CIs and service dependencies you own. External integrations can post generic vulnerability objects or a NIST NVD payload via <code>POST /api/vulnerabilities/import</code>.</div></div>'}
    </div>
    <h2 class="h5 fw-bold mb-3">CMDB health - refresh, EOL, vendor support &amp; compliance</h2>
    <div class="tt-card mb-4" data-cmdb-health-report>
      ${healthRows.length
        ? `<div class="tt-card-body tt-card-body-flush"><table id="report-health-table" aria-label="CMDB health items"></table></div>`
        : '<div class="tt-card-body"><span class="text-body-secondary small">Nothing due.</span></div>'}
    </div>
    <h2 class="h5 fw-bold mb-3">Backlog</h2>
    <div class="tt-card mb-4" data-report-backlog>
      ${backlogRows.length
        ? `<div class="tt-card-body tt-card-body-flush"><table id="report-backlog-table" aria-label="Open backlog"></table></div>`
        : '<div class="tt-card-body"><span class="text-body-secondary small">None</span></div>'}
    </div>`;

  if (services.length) {
    initDataTable('#report-services-table', {
      data: services,
      tableClass: 'tt-table-stack',
      entityLabel: 'services',
      searchPlaceholder: 'Search services...',
      pagination: services.length > 10,
      rowAttributes: (row) => ({ 'data-service-row': row.id }),
      columns: [
        {
          field: 'name',
          title: 'Service',
          sortable: true,
          class: 'tt-col-service',
          formatter: (value, row) => {
            const cur = row.years?.[row.trend?.currentYear] || {};
            const last = row.years?.[row.trend?.lastYear] || {};
            const sla = row.slaLevel;
            return `<div data-service-card="${escapeHtml(row.id)}">
              <a class="tt-ticket-link" href="${assetHref(row.id)}">${escapeHtml(row.ciNumber)} &middot; ${escapeHtml(row.name)}</a>
              <span class="tt-cell-sub">${escapeHtml(row.criticality)} &middot; ${escapeHtml(row.environment)} &middot; SLA ${escapeHtml(sla?.name || 'not set')} (${sla?.responseMinutes ?? '-'}m / ${sla?.resolutionMinutes ?? '-'}m)</span>
              <span class="tt-cell-sub">Open incidents ${row.counts?.openIncidents ?? 0} &middot; Active changes ${row.counts?.activeChanges ?? 0} &middot; Open problems ${row.counts?.openProblems ?? 0} &middot; Open service requests ${row.counts?.openServiceRequests ?? 0}</span>
              <span class="tt-cell-sub">Incidents ${row.trend?.currentYear} vs ${row.trend?.lastYear}: ${cur.total ?? 0} vs ${last.total ?? 0}</span>
            </div>`;
          },
        },
        {
          field: 'trend',
          title: 'SLO trends & KCS',
          sortable: false,
          class: 'tt-col-trends',
          formatter: (value, row) => {
            const cur = row.years?.[row.trend?.currentYear] || {};
            const last = row.years?.[row.trend?.lastYear] || {};
            return `<div class="tt-report-metrics">
              <div><span class="tt-cell-sub">Resolution SLO met %</span><strong>${cur.resolutionCompliance ?? '-'}% vs ${last.resolutionCompliance ?? '-'}%</strong></div>
              <div><span class="tt-cell-sub">Response SLO met %</span><strong>${cur.responseCompliance ?? '-'}% vs ${last.responseCompliance ?? '-'}%</strong></div>
              <div><span class="tt-cell-sub">KCS coverage</span><span class="fw-semibold">${row.kcs?.publishedCount ?? 0} published</span> ${row.kcs?.missingCoverage ? badge('Missing coverage', 'danger', 'bi-exclamation-triangle') : badge('Covered', 'success', 'bi-check-circle')}</div>
            </div>`;
          },
        },
        {
          field: 'satisfaction',
          title: 'Satisfaction & risk',
          sortable: false,
          class: 'tt-col-coverage',
          formatter: (value, row) => `<div class="d-flex flex-column gap-2">
            <div class="small d-flex flex-wrap align-items-center gap-1" data-service-satisfaction><span class="text-body-secondary me-1"><i class="bi bi-emoji-smile me-1" aria-hidden="true"></i>Service satisfaction (linked incidents):</span>${csatLine(row.satisfaction)}</div>
            ${row.vulnerabilities ? `<div class="small d-flex flex-wrap align-items-center gap-1"><span class="text-body-secondary me-1"><i class="bi bi-shield-exclamation me-1" aria-hidden="true"></i>Vulnerabilities (service + dependencies):</span>${vulnSummary(row.vulnerabilities.summary)}</div>` : ''}
          </div>`,
        },
        {
          field: 'id',
          title: '',
          sortable: false,
          align: 'right',
          class: 'tt-col-action',
          width: 64,
          formatter: (value, row) => `<a class="btn btn-sm btn-outline-secondary tt-icon-btn" href="${assetHref(row.id)}" aria-label="Open service ${escapeHtml(row.ciNumber)}" title="Open service"><i class="bi bi-arrow-right" aria-hidden="true"></i></a>`,
        },
      ],
    });
  }

  if (findings.length) {
    initDataTable('#report-vulnerabilities-table', {
      data: findings,
      tableClass: 'tt-table-stack',
      entityLabel: 'vulnerabilities',
      searchPlaceholder: 'Search vulnerability findings...',
      pagination: findings.length > 10,
      columns: [
        {
          field: 'cveId',
          title: 'Finding',
          sortable: true,
          class: 'tt-col-cve',
          formatter: (value, row) => {
            const href = `https://nvd.nist.gov/vuln/detail/${encodeURIComponent(row.cveId)}`;
            return `<a class="tt-mono" href="${href}" target="_blank" rel="noopener noreferrer">${escapeHtml(row.cveId)}</a>
              <div class="fw-semibold mt-1">${escapeHtml(row.title)}</div>
              <div class="tt-cell-sub">${escapeHtml(row.description || '')}</div>`;
          },
        },
        {
          field: 'severity',
          title: 'Severity',
          sortable: true,
          class: 'tt-col-severity',
          width: 170,
          formatter: (value, row) => badge(`${String(row.severity || '').charAt(0).toUpperCase()}${String(row.severity || '').slice(1)}${row.cvssScore !== null && row.cvssScore !== undefined ? ` - ${Number(row.cvssScore).toFixed(1)}` : ''}`, sevTone(row.severity), sevIcon(row.severity)),
        },
        {
          field: 'asset',
          title: 'CI',
          sortable: false,
          class: 'tt-col-ci',
          formatter: (value, row) => `<a href="${assetHref(row.asset.id)}"><span class="tt-mono">${escapeHtml(row.asset.ciNumber)}</span> &middot; ${escapeHtml(row.asset.name)}</a>
            <div class="small text-body-secondary">${escapeHtml(row.asset.type)} &middot; ${escapeHtml(row.asset.environment)} &middot; ${escapeHtml(row.asset.criticality)}</div>`,
        },
        {
          field: 'matchedProduct',
          title: 'Matched product / version',
          sortable: true,
          class: 'tt-col-product',
          formatter: (value, row) => `<div class="tt-mono">${escapeHtml(row.matchedProduct)}</div>${row.matchedVersion ? `<div class="text-body-secondary">matched ${escapeHtml(row.matchedVersion)}${row.versionUnknown ? ' (version unknown)' : ''}</div>` : row.versionUnknown ? '<div class="text-warning">version unknown</div>' : ''}`,
        },
        {
          field: 'id',
          title: '',
          sortable: false,
          align: 'right',
          class: 'tt-col-action',
          width: 64,
          formatter: (value, row) => `<a class="btn btn-sm btn-outline-secondary tt-icon-btn" href="https://nvd.nist.gov/vuln/detail/${encodeURIComponent(row.cveId)}" target="_blank" rel="noopener noreferrer" aria-label="Open ${escapeHtml(row.cveId)} on NVD" title="Open on NVD"><i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></a>`,
        },
      ],
    });
  }

  if (healthRows.length) {
    initDataTable('#report-health-table', {
      data: healthRows,
      tableClass: 'tt-table-stack',
      entityLabel: 'CMDB health items',
      searchPlaceholder: 'Search CMDB health...',
      pagination: healthRows.length > 10,
      columns: [
        { field: 'categoryLabel', title: 'Category', sortable: true, class: 'tt-col-category' },
        {
          field: 'ciNumber', title: 'CI', sortable: true, class: 'tt-col-ci',
          formatter: (value, row) => `<a class="tt-mono" href="${assetHref(row.assetId)}">${escapeHtml(row.ciNumber)}</a>`,
        },
        { field: 'name', title: 'Name', sortable: true, class: 'tt-col-name' },
        { field: 'date', title: 'Date', sortable: true, class: 'tt-col-date' },
        {
          field: 'statusText', title: 'Status', sortable: true, class: 'tt-col-status',
          formatter: (value, row) => badge(row.statusText, row.statusTone),
        },
        {
          field: 'id', title: '', sortable: false, align: 'right', class: 'tt-col-action', width: 64,
          formatter: (value, row) => `<a class="btn btn-sm btn-outline-secondary tt-icon-btn" href="${assetHref(row.assetId)}" aria-label="Open CI ${escapeHtml(row.ciNumber)}" title="Open CI"><i class="bi bi-arrow-right" aria-hidden="true"></i></a>`,
        },
      ],
    });
  }

  if (backlogRows.length) {
    initDataTable('#report-backlog-table', {
      data: backlogRows,
      tableClass: 'tt-table-stack',
      entityLabel: 'backlog items',
      searchPlaceholder: 'Search backlog...',
      pagination: backlogRows.length > 10,
      columns: [
        { field: 'categoryLabel', title: 'Type', sortable: true, class: 'tt-col-category', width: 180 },
        {
          field: 'reference', title: 'Item', sortable: true, class: 'tt-col-item',
          formatter: (value, row) => `<a class="tt-ticket-number" href="${row.href}">${escapeHtml(row.reference)}</a>
            <div class="mt-1"><a class="tt-ticket-link" href="${row.href}">${escapeHtml(row.title)}</a></div>
            <span class="tt-cell-sub">${escapeHtml(row.status)}${row.service ? ` &middot; ${escapeHtml(row.service)}` : ''}</span>`,
        },
        {
          field: 'id', title: '', sortable: false, align: 'right', class: 'tt-col-action', width: 64,
          formatter: (value, row) => `<a class="btn btn-sm btn-outline-secondary tt-icon-btn" href="${row.href}" aria-label="Open ${escapeHtml(row.reference)}" title="Open"><i class="bi bi-arrow-right" aria-hidden="true"></i></a>`,
        },
      ],
    });
  }

  const serviceSelect = shell.contentEl.querySelector('#reports-service-select');
  if (serviceSelect) {
    serviceSelect.addEventListener('change', () => {
      window.location.hash = serviceSelect.value ? `#/reports?serviceId=${encodeURIComponent(serviceSelect.value)}` : '#/reports';
    });
  }
}
