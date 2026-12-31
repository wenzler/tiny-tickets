import { dataSource } from '../data/index.js';
import { tinyTicketsDataSource } from '../ui/tiny-tickets/data.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { reportsTreeHtml } from '../ui/reports-tree.js';
import { initDataTable } from '../ui/table.js';
import { renderDecoration } from '../ui/decoration.js';
import { severityBadge } from '../ui/decorators/operations.js';
import { renderEmptyState, renderChip, renderLinkChip } from '../ui/components.js';
import { t } from '../i18n/messages.js';

export async function renderReportsPage(navCtx) {
  const serviceId = navCtx.query?.serviceId || '';
  const shell = renderShell({ path: '/reports', title: t('nav.reports'), subtitle: t('pages.reports.subtitle'), contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.reports.loading'))}</div></div>` });
  let r;
  let profileData = { items: [] };
  try {
    const [report, profiles] = await Promise.all([dataSource.getServiceOwnerReport(serviceId), tinyTicketsDataSource.listServiceProfiles().catch(() => ({ items: [] }))]);
    r = report;
    profileData = profiles || { items: [] };
  } catch (e) { if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(e, t('pages.reports.unableLoad')); return; }
  if (!navCtx.isCurrent()) return;
  const assetHref = (id) => `#/${store.can('app:tiny_tickets:assets.view') ? 'configuration' : 'my-cis'}?view=${encodeURIComponent(id)}`;
  const health = r.cmdbHealth || {};
  const services = Array.isArray(r.services) ? r.services : [];
  const findings = Array.isArray(r.vulnerabilities?.findings) ? r.vulnerabilities.findings : [];
  const backlog = r.backlog || {};
  const vulnSummary = (sum) => {
    const c = sum?.bySeverity || {};
    const total = sum?.total || 0;
    return `${renderChip({ className: "me-1", contentHtml: `<i class="bi bi-shield-exclamation" aria-hidden="true"></i>${escapeHtml(t(total === 1 ? 'pages.reports.findingOne' : 'pages.reports.findingMany', { count: total }))}` })}` +
      (c.critical ? ' ' + badge(t('pages.reports.criticalCount', { count: c.critical }), 'danger', 'bi-exclamation-octagon-fill') : '') +
      (c.high ? ' ' + badge(t('pages.reports.highCount', { count: c.high }), 'danger', 'bi-exclamation-triangle-fill') : '') +
      (c.medium ? ' ' + badge(t('pages.reports.mediumCount', { count: c.medium }), 'warning', 'bi-exclamation-triangle') : '') +
      (c.low ? ' ' + badge(t('pages.reports.lowCount', { count: c.low }), 'info', 'bi-info-circle') : '');
  };
  const csatLine = (sat) => {
    if (!sat || !sat.responses) return `<span class="text-body-secondary">${escapeHtml(t('pages.reports.noFeedback'))}${sat?.pending ? ` ${escapeHtml(t('pages.reports.awaitingParens', { count: sat.pending }))}` : ''}</span>`;
    const tone = sat.satisfactionPercent >= 80 ? 'success' : sat.satisfactionPercent >= 60 ? 'warning' : 'danger';
    const responseKey = sat.responses === 1 ? 'pages.reports.responseOne' : 'pages.reports.responseMany';
    return `${badge(t('pages.reports.satisfied', { percent: sat.satisfactionPercent }), tone, 'bi-emoji-smile')} <span class="small text-body-secondary">${escapeHtml(t('pages.reports.csatAverage', { average: sat.averageScore }))} - ${escapeHtml(t(responseKey, { count: sat.responses }))}${sat.pending ? ` - ${escapeHtml(t('pages.reports.awaitingCount', { count: sat.pending }))}` : ''}</span>`;
  };
  const reportHref = (key, id) => {
    if (key === 'incidents') return `#/tickets/${encodeURIComponent(id)}`;
    if (key === 'changes') return `#/changes/${encodeURIComponent(id)}`;
    if (key === 'problems') return `#/problems/${encodeURIComponent(id)}`;
    if (key === 'serviceRequests') return `#/service-requests?open=${encodeURIComponent(id)}`;
    return '#/dashboard';
  };
  const serviceOptions = (profileData.items || []).map((item) => `<option value="${escapeHtml(item.id)}"${item.id === serviceId ? ' selected' : ''}>${item.ciNumber ? `${escapeHtml(item.ciNumber)} - ` : ''}${escapeHtml(item.name || '')}</option>`).join('');
  const reportsHeader = `${reportsTreeHtml('service')}
    <div class="d-flex flex-wrap justify-content-between align-items-end gap-2 mb-4">
      <div><h2 class="h5 fw-bold mb-1">${escapeHtml(t('pages.reports.serviceReportsHeading'))}</h2><p class="small text-body-secondary mb-0">${escapeHtml(t('pages.reports.serviceReportsSubtitle'))}</p></div>
      <div class="d-flex align-items-center gap-2"><label class="form-label small fw-semibold mb-0" for="reports-service-select">${escapeHtml(t('domain.asset.type.service'))}</label>
        <select class="form-select form-select-sm" id="reports-service-select" class="tt-max-w-320" aria-label="${escapeHtml(t('pages.reports.selectServiceAria'))}"><option value="">${escapeHtml(t('pages.reports.allVisibleServices'))}</option>${serviceOptions}</select>
      </div>
    </div>`;

  const healthGroups = [
    ['refreshDue', t('pages.reports.healthRefresh')],
    ['eol', t('pages.reports.healthEol')],
    ['vendorSupport', t('pages.reports.healthVendor')],
    ['compliance', t('pages.reports.healthCompliance')],
  ];
  const healthRows = healthGroups.flatMap(([key, label]) => (health[key] || []).map((x, index) => ({
    id: `${key}:${x.id ?? index}`,
    assetId: x.id,
    categoryLabel: label,
    ciNumber: x.ciNumber || '',
    name: x.name || '',
    date: x.date || '-',
    statusText: x.status ? String(x.status).replace(/_/g, ' ') : x.overdue ? t('pages.reports.overdue') : t('pages.reports.dueWithin90'),
    statusTone: x.status ? 'danger' : x.overdue ? 'danger' : 'warning',
  })));

  const backlogDefs = [
    ['incidents', t('pages.reports.backlogIncidents')],
    ['changes', t('pages.reports.backlogChanges')],
    ['problems', t('pages.reports.backlogProblems')],
    ['serviceRequests', t('pages.reports.backlogServiceRequests')],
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

  const importedCount = r.vulnerabilities?.importedCount ?? 0;
  const affectedCiCount = r.vulnerabilities?.summary?.affectedCiCount ?? 0;

  shell.contentEl.innerHTML = `${reportsHeader}
    <div class="row g-3 mb-4">
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.reports.ownedCis'))}</span><span class="tt-stat-icon"><i class="bi bi-hdd-stack"></i></span></div><div class="tt-stat-value">${r.ownedCiCount}</div></div></div>
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.reports.ownedServices'))}</span><span class="tt-stat-icon"><i class="bi bi-diagram-3"></i></span></div><div class="tt-stat-value">${r.ownedServiceCount}</div></div></div>
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.reports.kcsGaps'))}</span><span class="tt-stat-icon"><i class="bi bi-journal-bookmark"></i></span></div><div class="tt-stat-value">${r.kcsMissingCoverage?.length || 0}</div></div></div>
      <div class="col-md-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.reports.backlogItems'))}</span><span class="tt-stat-icon"><i class="bi bi-list-task"></i></span></div><div class="tt-stat-value">${backlogTotal}</div></div></div>
    </div>
    <h2 class="h5 fw-bold mb-3">${escapeHtml(t('pages.reports.satisfactionHeading'))}</h2>
    <div class="tt-card mb-4" data-satisfaction-report>
      <div class="tt-card-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">${csatLine(r.satisfaction)}</div>
        ${services.length ? `<div class="small text-body-secondary">${services.map((s) => `${escapeHtml(s.ciNumber)} - ${escapeHtml(s.name)}: ${s.satisfaction?.responses ? `${escapeHtml(String(s.satisfaction.satisfactionPercent))}% (${escapeHtml(t(s.satisfaction.responses === 1 ? 'pages.reports.responseOne' : 'pages.reports.responseMany', { count: s.satisfaction.responses }))})` : escapeHtml(t('pages.reports.noFeedbackYet'))}`).join(' - ')}</div>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.reports.feedbackNote'))}</div>`}
      </div>
    </div>
    <h2 class="h5 fw-bold mb-3">${escapeHtml(t('pages.reports.ownedServicesSloTitle'))}</h2>
    ${services.length
      ? `<section class="tt-card tt-table-card mb-4" aria-label="${escapeHtml(t('pages.reports.ownedServices'))}"><div class="tt-card-body tt-card-body-flush"><table id="report-services-table" aria-label="${escapeHtml(t('pages.reports.servicesTableAria'))}"></table></div></section>`
      : `<div class="tt-card mb-4"><div class="tt-card-body">${renderEmptyState({ title: t('pages.reports.noOwnedServices') })}</div></div>`}
    <h2 class="h5 fw-bold mb-3">${escapeHtml(t('pages.reports.kcsCoverageTitle'))}</h2>
    <div class="tt-card mb-4"><div class="tt-card-body">${(r.kcsMissingCoverage || []).length ? r.kcsMissingCoverage.map((s) => renderLinkChip({ className: 'me-1 mb-1', href: assetHref(s.id), contentHtml: `${escapeHtml(s.ciNumber)} - ${escapeHtml(s.name)}` })).join('') : `<span class="text-body-secondary">${escapeHtml(t('pages.reports.kcsCovered'))}</span>`}</div></div>
    <h2 class="h5 fw-bold mb-3">${escapeHtml(t('pages.reports.vulnerabilityHeading'))}</h2>
    <section class="tt-card tt-table-card mb-4" data-vulnerability-report>
      <div class="tt-card-body pb-2">
        <div class="d-flex flex-wrap align-items-center gap-2">${vulnSummary(r.vulnerabilities?.summary)}<span class="small text-body-secondary">- ${escapeHtml(t(importedCount === 1 ? 'pages.reports.cveDefinitionOne' : 'pages.reports.cveDefinitionMany', { count: importedCount }))} - ${escapeHtml(t(affectedCiCount === 1 ? 'pages.reports.affectedCiOne' : 'pages.reports.affectedCiMany', { count: affectedCiCount }))}</span></div>
      </div>
      ${findings.length
        ? `<div class="tt-card-body tt-card-body-flush"><table id="report-vulnerabilities-table" aria-label="${escapeHtml(t('pages.reports.vulnerabilitiesTableAria'))}"></table></div>`
        : `<div class="tt-card-body pt-0"><div class="small text-body-secondary">${escapeHtml(t('pages.reports.noFindingsBefore'))} <code>POST /api/vulnerabilities/import</code>.</div></div>`}
    </section>
    <h2 class="h5 fw-bold mb-3">${escapeHtml(t('pages.reports.cmdbHealthHeading'))}</h2>
    <section class="tt-card tt-table-card mb-4" data-cmdb-health-report>
      ${healthRows.length
        ? `<div class="tt-card-body tt-card-body-flush"><table id="report-health-table" aria-label="${escapeHtml(t('pages.reports.healthTableAria'))}"></table></div>`
        : `<div class="tt-card-body"><span class="text-body-secondary small">${escapeHtml(t('pages.reports.healthEmpty'))}</span></div>`}
    </section>
    <h2 class="h5 fw-bold mb-3">${escapeHtml(t('pages.reports.backlogTitle'))}</h2>
    <section class="tt-card tt-table-card mb-4" data-report-backlog>
      ${backlogRows.length
        ? `<div class="tt-card-body tt-card-body-flush"><table id="report-backlog-table" aria-label="${escapeHtml(t('pages.reports.backlogTableAria'))}"></table></div>`
        : `<div class="tt-card-body"><span class="text-body-secondary small">${escapeHtml(t('pages.reports.backlogEmpty'))}</span></div>`}
    </section>`;

  if (services.length) {
    initDataTable('#report-services-table', {
      data: services,
      tableClass: 'tt-table-stack',
      entityLabel: t('pages.reports.servicesEntity'),
      searchPlaceholder: t('pages.reports.searchServices'),
      pagination: services.length > 10,
      rowAttributes: (row) => ({ 'data-service-row': row.id }),
      rowHref: (row) => assetHref(row.id),
      columns: [
        {
          field: 'name',
          title: t('domain.asset.type.service'),
          sortable: true,
          class: 'tt-col-service',
          formatter: (value, row) => {
            const cur = row.years?.[row.trend?.currentYear] || {};
            const last = row.years?.[row.trend?.lastYear] || {};
            const sla = row.slaLevel;
            return `<div data-service-card="${escapeHtml(row.id)}">
              <a class="tt-ticket-link" href="${assetHref(row.id)}">${escapeHtml(row.ciNumber)} - ${escapeHtml(row.name)}</a>
              <span class="tt-cell-sub">${escapeHtml(row.criticality)} - ${escapeHtml(row.environment)} - ${escapeHtml(t('pages.tickets.colSla'))} ${escapeHtml(sla?.name || t('pages.reports.slaNotSet'))} (${sla?.responseMinutes ?? '-'}m / ${sla?.resolutionMinutes ?? '-'}m)</span>
              <span class="tt-cell-sub">${escapeHtml(t('pages.reports.serviceCounts', { incidents: row.counts?.openIncidents ?? 0, changes: row.counts?.activeChanges ?? 0, problems: row.counts?.openProblems ?? 0, requests: row.counts?.openServiceRequests ?? 0 }))}</span>
              <span class="tt-cell-sub">${escapeHtml(t('pages.reports.incidentTrend', { currentYear: row.trend?.currentYear, lastYear: row.trend?.lastYear, current: cur.total ?? 0, last: last.total ?? 0 }))}</span>
            </div>`;
          },
        },
        {
          field: 'trend',
          title: t('pages.reports.sloTrendsTitle'),
          sortable: false,
          class: 'tt-col-trends',
          formatter: (value, row) => {
            const cur = row.years?.[row.trend?.currentYear] || {};
            const last = row.years?.[row.trend?.lastYear] || {};
            return `<div class="tt-report-metrics">
              <div><span class="tt-cell-sub">${escapeHtml(t('pages.reports.resolutionSloMet'))}</span><strong>${escapeHtml(t('pages.reports.complianceComparison', { current: cur.resolutionCompliance ?? '-', previous: last.resolutionCompliance ?? '-' }))}</strong></div>
              <div><span class="tt-cell-sub">${escapeHtml(t('pages.reports.responseSloMet'))}</span><strong>${escapeHtml(t('pages.reports.complianceComparison', { current: cur.responseCompliance ?? '-', previous: last.responseCompliance ?? '-' }))}</strong></div>
              <div><span class="tt-cell-sub">${escapeHtml(t('pages.reports.kcsCoverage'))}</span><span class="fw-semibold">${escapeHtml(t('pages.reports.publishedCount', { count: row.kcs?.publishedCount ?? 0 }))}</span> ${row.kcs?.missingCoverage ? badge(t('pages.reports.missingCoverage'), 'danger', 'bi-exclamation-triangle') : badge(t('pages.reports.covered'), 'success', 'bi-check-circle')}</div>
            </div>`;
          },
        },
        {
          field: 'satisfaction',
          title: t('pages.reports.satisfactionRiskTitle'),
          sortable: false,
          class: 'tt-col-coverage',
          formatter: (value, row) => `<div class="d-flex flex-column gap-2">
            <div class="small d-flex flex-wrap align-items-center gap-1" data-service-satisfaction><span class="text-body-secondary me-1"><i class="bi bi-emoji-smile me-1" aria-hidden="true"></i>${escapeHtml(t('pages.reports.serviceSatisfaction'))}</span>${csatLine(row.satisfaction)}</div>
            ${row.vulnerabilities ? `<div class="small d-flex flex-wrap align-items-center gap-1"><span class="text-body-secondary me-1"><i class="bi bi-shield-exclamation me-1" aria-hidden="true"></i>${escapeHtml(t('pages.reports.serviceVulnerabilities'))}</span>${vulnSummary(row.vulnerabilities.summary)}</div>` : ''}
          </div>`,
        },
      ],
    });
  }

  if (findings.length) {
    initDataTable('#report-vulnerabilities-table', {
      data: findings,
      tableClass: 'tt-table-stack',
      entityLabel: t('pages.reports.vulnerabilitiesEntity'),
      searchPlaceholder: t('pages.reports.searchVulnerabilities'),
      pagination: findings.length > 10,
      rowHref: (row) => `https://nvd.nist.gov/vuln/detail/${encodeURIComponent(row.cveId)}`,
      columns: [
        {
          field: 'cveId',
          title: t('pages.reports.colFinding'),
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
          title: t('pages.reports.colSeverity'),
          sortable: true,
          class: 'tt-col-severity',
          width: 170,
          formatter: (value, row) => renderDecoration(severityBadge(row.severity, `${String(row.severity || '').charAt(0).toUpperCase()}${String(row.severity || '').slice(1)}${row.cvssScore !== null && row.cvssScore !== undefined ? ` - ${Number(row.cvssScore).toFixed(1)}` : ''}`)),
        },
        {
          field: 'asset',
          title: t('pages.reports.colCi'),
          sortable: false,
          class: 'tt-col-ci',
          formatter: (value, row) => `<a href="${assetHref(row.asset.id)}"><span class="tt-mono">${escapeHtml(row.asset.ciNumber)}</span> - ${escapeHtml(row.asset.name)}</a>
            <div class="small text-body-secondary">${escapeHtml(row.asset.type)} - ${escapeHtml(row.asset.environment)} - ${escapeHtml(row.asset.criticality)}</div>`,
        },
        {
          field: 'matchedProduct',
          title: t('pages.reports.colMatchedProduct'),
          sortable: true,
          class: 'tt-col-product',
          formatter: (value, row) => `<div class="tt-mono">${escapeHtml(row.matchedProduct)}</div>${row.matchedVersion ? `<div class="text-body-secondary">${escapeHtml(t('pages.reports.matchedVersion', { version: row.matchedVersion }))}${row.versionUnknown ? ` ${escapeHtml(t('pages.reports.versionUnknownParens'))}` : ''}</div>` : row.versionUnknown ? `<div class="text-warning">${escapeHtml(t('pages.reports.versionUnknown'))}</div>` : ''}`,
        },
      ],
    });
  }

  if (healthRows.length) {
    initDataTable('#report-health-table', {
      data: healthRows,
      tableClass: 'tt-table-stack',
      entityLabel: t('pages.reports.healthEntity'),
      searchPlaceholder: t('pages.reports.searchHealth'),
      pagination: healthRows.length > 10,
      rowHref: (row) => assetHref(row.assetId),
      columns: [
        { field: 'categoryLabel', title: t('pages.problemDetail.category'), sortable: true, class: 'tt-col-category' },
        {
          field: 'ciNumber', title: t('pages.reports.colCi'), sortable: true, class: 'tt-col-ci',
          formatter: (value, row) => `<a class="tt-mono" href="${assetHref(row.assetId)}">${escapeHtml(row.ciNumber)}</a>`,
        },
        { field: 'name', title: t('pages.reports.colName'), sortable: true, class: 'tt-col-name' },
        { field: 'date', title: t('catalogue.fields.type.date'), sortable: true, class: 'tt-col-date' },
        {
          field: 'statusText', title: t('pages.tickets.status'), sortable: true, class: 'tt-col-status',
          formatter: (value, row) => badge(row.statusText, row.statusTone),
        },
      ],
    });
  }

  if (backlogRows.length) {
    initDataTable('#report-backlog-table', {
      data: backlogRows,
      tableClass: 'tt-table-stack',
      entityLabel: t('pages.reports.backlogEntity'),
      searchPlaceholder: t('pages.reports.searchBacklog'),
      pagination: backlogRows.length > 10,
      rowHref: (row) => row.href,
      columns: [
        { field: 'categoryLabel', title: t('catalogue.fields.fieldType'), sortable: true, class: 'tt-col-category', width: 180 },
        {
          field: 'reference', title: t('pages.reports.colItem'), sortable: true, class: 'tt-col-item',
          formatter: (value, row) => `<a class="tt-ticket-number" href="${row.href}">${escapeHtml(row.reference)}</a>
            <div class="mt-1"><a class="tt-ticket-link" href="${row.href}">${escapeHtml(row.title)}</a></div>
            <span class="tt-cell-sub">${escapeHtml(row.status)}${row.service ? ` - ${escapeHtml(row.service)}` : ''}</span>`,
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
