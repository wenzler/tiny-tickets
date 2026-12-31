/** Manager KPI report: bounded reporting read model with date/filter controls and CSV export. */
import { tinyTicketsDataSource } from './data.js';
import { humanizeKey } from '../../ui/formatters.js';
import { store } from '../../core/store.js';
import { renderShell } from './shell.js';
import { escapeHtml, badge, toast, confirmDialog, formatDateTime } from '../../core/dom.js';
import { pageErrorHtml } from '../../ui/page-error.js';
import { reportsTreeHtml } from '../../ui/reports-tree.js';
import { initDataTable } from '../../ui/table.js';
import { formatNumber, formatUnitValue } from '../../ui/formatters.js';
import { renderAlert, renderChip, renderCardHead } from '../../ui/components.js';
import { openFormModal } from '../../ui/modal.js';
import { t } from '../../i18n/messages.js';

function metricValue(value) {
  if (value === null || value === undefined) return '-';
  if (Array.isArray(value)) return value.length ? escapeHtml(value.map((item) => (typeof item === 'object' ? item.label || item.name || JSON.stringify(item) : String(item))).join(', ')) : '-';
  if (typeof value === 'object') {
    const entries = Object.entries(value);
    if (!entries.length) return '-';
    return entries.map(([key, item]) => `${escapeHtml(humanizeKey(key))}: ${escapeHtml(displayScalar(item))}`).join(' - ');
  }
  return escapeHtml(displayScalar(value));
}

function displayScalar(value) {
  if (value === null || value === undefined) return '-';
  if (typeof value === 'number') return formatNumber(value, { precision: 2 });
  return String(value);
}

function formatMetricValue(metricKey, value, formats = {}) {
  if (value === null || value === undefined) return '-';
  const format = formats && typeof formats === 'object' ? formats[metricKey] : null;
  if (typeof value === 'number') {
    const unit = format?.unit || 'count';
    const precision = Number.isInteger(format?.precision) ? format.precision : (unit === 'percent' ? 1 : 2);
    return formatUnitValue(value, unit, { precision });
  }
  return displayScalar(value);
}

function kpiMetricLabel(key) {
  switch (key) {
    case 'byPriority': return t('pages.reportKpis.metricByPriority');
    case 'byCategory': return t('pages.reportKpis.metricByCategory');
    case 'byGroup': return t('pages.reportKpis.metricByGroup');
    case 'byStatus': return t('pages.reportKpis.metricByStatus');
    case 'byType': return t('pages.reportKpis.metricByType');
    case 'actionsBySource': return t('pages.reportKpis.metricActionsBySource');
    default: return '';
  }
}

function breakdownLabel(metricKey, rawKey, context = {}) {
  const key = String(rawKey ?? '');
  if (metricKey === 'byGroup') {
    if (key === '' || key === '_unrouted' || key === 'unassigned') return t('pages.tickets.unrouted');
    return context.groups?.get(key) || key;
  }
  if (metricKey === 'byPriority') return context.priorities?.get(key) || humanizeKey(key);
  if (metricKey === 'byCategory') return context.categories?.get(key) || humanizeKey(key);
  return humanizeKey(key);
}

function isBreakdownValue(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function breakdownHtml(metricKey, value, context = {}) {
  const entries = Object.entries(value || {});
  if (!entries.length) return `<span class="text-body-secondary small">${escapeHtml(t('pages.reportKpis.noData'))}</span>`;
  const sorted = entries.slice().sort((a, b) => {
    const diff = Number(b[1]) - Number(a[1]);
    return Number.isFinite(diff) && diff !== 0 ? diff : String(a[0]).localeCompare(String(b[0]));
  });
  return `<div class="d-flex flex-wrap gap-2" data-kpi-breakdown="${escapeHtml(metricKey)}">${sorted.map(([key, count]) => `${renderChip({ dataAttrs: { "data-kpi-breakdown-item": `${escapeHtml(key)}` }, contentHtml: `<span class="text-body-secondary">${escapeHtml(breakdownLabel(metricKey, key, context))}</span> <strong>${metricValue(count)}</strong>` })}`).join('')}</div>`;
}

function scalarMetricRows(metrics, labels = {}, formats = {}) {
  return Object.entries(metrics || {})
    .filter(([, value]) => !isBreakdownValue(value))
    .map(([key, value]) => ({
      id: key,
      label: formats?.[key]?.label || labels[key] || kpiMetricLabel(key) || humanizeKey(key),
      valueHtml: escapeHtml(formatMetricValue(key, value, formats)),
      valueText: Array.isArray(value) ? value.length : value !== null && value !== undefined && typeof value === 'object' ? JSON.stringify(value) : String(value ?? ''),
    }));
}

function metricRows(id, metrics, labels = {}, context = {}, formats = {}) {
  const entries = Object.entries(metrics || {});
  const scalarRows = entries.filter(([, value]) => !isBreakdownValue(value));
  const breakdownRows = entries.filter(([, value]) => isBreakdownValue(value));
  const scalarTable = scalarRows.length
    ? `<table id="kpi-metrics-${escapeHtml(id)}" aria-label="${escapeHtml(t('pages.reportKpis.metricsTableAria', { section: id }))}"></table>`
    : '';
  const breakdowns = breakdownRows.map(([key, value]) => `<div class="p-3 border-top" data-kpi-metric="${escapeHtml(key)}">
      <div class="small fw-semibold text-body-secondary mb-2">${escapeHtml(labels[key] || kpiMetricLabel(key) || humanizeKey(key))}</div>
      ${breakdownHtml(key, value, context)}
    </div>`).join('');
  return `${scalarTable}${breakdowns}`;
}

export async function renderKpiReportPage(navCtx) {
  const query = navCtx.query || {};
  const shell = renderShell({
    path: '/reports/kpis',
    title: t('pages.reportKpis.title'),
    subtitle: t('pages.reportKpis.subtitle'),
    actionsHtml: '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.reportKpis.loading'))}</div></div>`,
  });
  const params = {
    from: query.from || '', to: query.to || '', timezone: query.timezone || store.timezone() || 'UTC',
    serviceId: query.serviceId || '', groupId: query.groupId || '',
    customerOrganisationId: query.customerOrganisationId || '', contractId: query.contractId || '',
    priority: query.priority || '', category: query.category || '',
  };
  let report;
  let profileData = { items: [] };
  let subscriptions = [];
  let reportRuns = [];
  try {
    const [kpiData, profiles, subsData, runsData] = await Promise.all([
      tinyTicketsDataSource.getKpiReport(params),
      tinyTicketsDataSource.listServiceProfiles().catch(() => ({ items: [] })),
      tinyTicketsDataSource.getReportSubscriptionsOverview().catch(() => ({ items: [] })),
      tinyTicketsDataSource.listReportRuns({ limit: 25 }).catch(() => ({ items: [], total: 0 })),
    ]);
    report = kpiData;
    profileData = profiles || { items: [] };
    subscriptions = Array.isArray(subsData?.items) ? subsData.items : [];
    reportRuns = Array.isArray(runsData?.items) ? runsData.items : [];
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.reportKpis.unableLoad'));
    return;
  }
  if (!navCtx.isCurrent()) return;

  const f = report.filters || {};
  const services = profileData.items || [];
  const groups = store.state.meta?.groups || [];
  const priorities = store.state.meta?.priorities || [];
  const categories = store.state.meta?.categories || [];
  const breakdownContext = {
    groups: new Map(groups.map((g) => [String(g.id), g.name || g.label || String(g.id)])),
    priorities: new Map(priorities.map((p) => [String(p.id), p.label || String(p.id)])),
    categories: new Map(categories.map((c) => [String(c.id ?? c.value), c.label || String(c.id ?? c.value)])),
  };
  const k = report.kpis || {};
  const formats = report.metricFormats || {};
  const scope = report.scope || {};
  const exportUrl = tinyTicketsDataSource.kpiReportExportUrl({ ...params, from: f.from || params.from, to: f.to || params.to, timezone: f.timezone || params.timezone });
  const option = (value, label, selected) => `<option value="${escapeHtml(value)}"${String(value) === String(selected || '') ? ' selected' : ''}>${escapeHtml(label)}</option>`;
  const priorityOptions = (priorities.length ? priorities.map((p) => [p.id, p.label || p.id]) : [['low', t('domain.priority.low')], ['medium', t('domain.priority.medium')], ['high', t('domain.priority.high')]]);
  const categoryOptions = Array.from(new Set([...categories.map((c) => c.id || c.value || ''), 'network', 'hardware', 'software', 'other'])).filter(Boolean);
  const reportOrgs = Array.isArray(report.filterOptions?.customerOrganisations) ? report.filterOptions.customerOrganisations : [];
  const reportContracts = Array.isArray(report.filterOptions?.contracts) ? report.filterOptions.contracts : [];
  const customerOrganisationOptions = (reportOrgs.length ? reportOrgs : (store.state.meta?.reportCustomerOrganisations || [])).map((o) => [o.id, o.code ? `${o.code} - ${o.name}` : o.name]);
  const contractOptions = (reportContracts.length ? reportContracts : (store.state.meta?.reportContracts || [])).map((c) => [c.id, `${c.reference || ''} - ${c.name || ''}`]);

  const filterForm = `${reportsTreeHtml('kpis')}
    <div class="tt-card mb-3">
      ${renderCardHead({ titleHtml: `${escapeHtml(t('pages.reportKpis.filtersTitle'))}`, subtitleHtml: `${escapeHtml(t('pages.reportKpis.filtersSubtitle', { rowLimit: scope.rowLimit ?? f.limit ?? '', driver: scope.driver || '' }))}`, actionsHtml: `<div class="d-flex gap-2"><a class="btn btn-outline-secondary btn-sm" data-action="export-kpis" href="${escapeHtml(exportUrl)}"><i class="bi bi-download me-1" aria-hidden="true"></i>${escapeHtml(t('pages.reportKpis.exportCsv'))}</a></div>` })}
      <div class="tt-card-body pt-1">
        <form class="row g-2 align-items-end" data-kpi-filters>
          <div class="col-sm-3"><label class="form-label small" for="kpi-from">${escapeHtml(t('pages.reportKpis.from'))}</label><input class="form-control form-control-sm" type="date" id="kpi-from" name="from" value="${escapeHtml(f.from || params.from)}"></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-to">${escapeHtml(t('pages.reportKpis.to'))}</label><input class="form-control form-control-sm" type="date" id="kpi-to" name="to" value="${escapeHtml(f.to || params.to)}"></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-timezone">${escapeHtml(t('pages.reportKpis.timezone'))}</label><select class="form-select form-select-sm" id="kpi-timezone" name="timezone">${Array.from(new Set([...(store.state.meta?.timezones || []), f.timezone || params.timezone || 'UTC'])).map((tz) => option(tz, tz, f.timezone || params.timezone)).join('')}</select></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-service">${escapeHtml(t('domain.asset.type.service'))}</label><select class="form-select form-select-sm" id="kpi-service" name="serviceId"><option value="">${escapeHtml(t('pages.reportKpis.allServices'))}</option>${services.map((s) => option(s.id, `${s.ciNumber ? `${s.ciNumber} - ` : ''}${s.name}`, params.serviceId)).join('')}</select></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-group">${escapeHtml(t('pages.tickets.supportGroup'))}</label><select class="form-select form-select-sm" id="kpi-group" name="groupId"><option value="">${escapeHtml(t('pages.tickets.allGroups'))}</option>${groups.map((g) => option(g.id, g.name || g.id, params.groupId)).join('')}</select></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-customer">${escapeHtml(t('pages.reportKpis.customerOrganisation'))}</label><select class="form-select form-select-sm" id="kpi-customer" name="customerOrganisationId"><option value="">${escapeHtml(t('pages.reportKpis.allCustomers'))}</option>${customerOrganisationOptions.map(([v, l]) => option(v, l, params.customerOrganisationId)).join('')}</select></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-contract">${escapeHtml(t('pages.reportKpis.contract'))}</label><select class="form-select form-select-sm" id="kpi-contract" name="contractId"><option value="">${escapeHtml(t('pages.reportKpis.allContracts'))}</option>${contractOptions.map(([v, l]) => option(v, l, params.contractId)).join('')}</select></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-priority">${escapeHtml(t('pages.tickets.priority'))}</label><select class="form-select form-select-sm" id="kpi-priority" name="priority"><option value="">${escapeHtml(t('pages.tickets.allPriorities'))}</option>${priorityOptions.map(([v, l]) => option(v, l, params.priority)).join('')}</select></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-category">${escapeHtml(t('pages.problemDetail.category'))}</label><select class="form-select form-select-sm" id="kpi-category" name="category"><option value="">${escapeHtml(t('pages.reportKpis.allCategories'))}</option>${categoryOptions.map((v) => option(v, v, params.category)).join('')}</select></div>
          <div class="col-sm-3 d-flex gap-2"><button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-funnel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.reportKpis.applyFilters'))}</button></div>
        </form>
      </div>
    </div>
    ${scope.truncated ? renderAlert({ tone: "warning", icon: "bi-exclamation-triangle", role: "alert", contentHtml: escapeHtml(t('pages.reportKpis.truncatedAlert')) }) : ''}`;

  const sections = [
    ['incidents', t('nav.incidents'), 'bi-ticket-perforated'],
    ['service_requests', t('nav.serviceRequests'), 'bi-cart-check'],
    ['changes', t('nav.changes'), 'bi-arrow-left-right'],
    ['releases', t('pages.reportKpis.sectionReleases'), 'bi-rocket-takeoff'],
    ['problems', t('nav.problems'), 'bi-life-preserver'],
    ['knowledge', t('nav.knowledge'), 'bi-journal-bookmark'],
    ['improvement', t('pages.reportKpis.sectionImprovement'), 'bi-graph-up-arrow'],
    ['customers', t('pages.reportKpis.sectionCustomers'), 'bi-buildings'],
  ];
  const sectionCard = (id, title, icon, metrics, labels = {}) => `<section class="tt-card tt-table-card mb-3" data-kpi-section="${escapeHtml(id)}">${renderCardHead({ titleHtml: `<i class="bi ${icon} me-1" aria-hidden="true"></i>${escapeHtml(title)}` })}<div class="tt-card-body tt-card-body-flush">${metricRows(id, metrics, labels, breakdownContext, formats)}</div></section>`;
  const detail = report.customerDetails || {};
  const detailOrgs = Array.isArray(detail.organisations) ? detail.organisations : [];
  const detailContracts = Array.isArray(detail.contracts) ? detail.contracts : [];
  const pctValue = (value) => (value === null || value === undefined ? '-' : `${Number(value).toFixed(1)}%`);
  const customerDetailsHtml = `<section class="tt-card tt-table-card mb-3" data-customer-dashboard>
    ${renderCardHead({ titleHtml: `<i class="bi bi-buildings me-1" aria-hidden="true"></i>${escapeHtml(t('pages.reportKpis.customerDetailTitle'))}`, subtitleHtml: escapeHtml(t('pages.reportKpis.customerDetailSubtitle')) })}
    <div class="tt-card-body">
      ${detailOrgs.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-customer-dashboard-table aria-label="${escapeHtml(t('pages.reportKpis.customerDetailTitle'))}"><thead><tr><th>${escapeHtml(t('pages.customers.colOrganisation'))}</th><th>${escapeHtml(t('pages.reportKpis.colContracts'))}</th><th>${escapeHtml(t('pages.reportKpis.colIncidents'))}</th><th>${escapeHtml(t('pages.reportKpis.colOpen'))}</th><th>${escapeHtml(t('pages.reportKpis.colMajor'))}</th><th>${escapeHtml(t('pages.reportKpis.colRequests'))}</th><th>${escapeHtml(t('pages.reportKpis.colCsat'))}</th></tr></thead><tbody>${detailOrgs.map((o) => `<tr data-customer-dashboard-org="${escapeHtml(o.id)}"><td><div class="fw-semibold">${escapeHtml(o.name)}</div><div class="small text-body-secondary">${escapeHtml(o.code || '')} - ${escapeHtml(o.status || '')}</div></td><td>${escapeHtml(String(o.activeContracts ?? 0))}/${escapeHtml(String(o.contracts ?? 0))}${o.expiringWithin90Days ? ` ${badge(t('pages.reportKpis.expiring90', { count: o.expiringWithin90Days }), 'warning', 'bi-calendar-event')}` : ''}</td><td class="text-center">${escapeHtml(String(o.incidents ?? 0))}</td><td class="text-center">${escapeHtml(String(o.openIncidents ?? 0))}</td><td class="text-center">${escapeHtml(String(o.majorIncidents ?? 0))}</td><td class="text-center">${escapeHtml(String(o.openServiceRequests ?? 0))}/${escapeHtml(String(o.serviceRequests ?? 0))}</td><td>${escapeHtml(pctValue(o.satisfactionPercent))}</td></tr>`).join('')}</tbody></table></div>` : `<div class="p-3 small text-body-secondary">${escapeHtml(t('pages.reportKpis.noCustomerDetails'))}</div>`}
    </div>
    ${detailContracts.length ? `<div class="tt-card-body border-top"><div class="small fw-semibold text-body-secondary mb-2">${escapeHtml(t('pages.reportKpis.contractDetailTitle'))}</div><div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-contract-dashboard-table aria-label="${escapeHtml(t('pages.reportKpis.contractDetailTitle'))}"><thead><tr><th>${escapeHtml(t('pages.customers.colContract'))}</th><th>${escapeHtml(t('pages.customers.colOrganisation'))}</th><th>${escapeHtml(t('pages.reportKpis.colStatus'))}</th><th>${escapeHtml(t('pages.reportKpis.colIncidents'))}</th><th>${escapeHtml(t('pages.reportKpis.colOpen'))}</th><th>${escapeHtml(t('pages.reportKpis.colRequests'))}</th><th>${escapeHtml(t('pages.reportKpis.colCsat'))}</th></tr></thead><tbody>${detailContracts.map((c) => `<tr data-contract-dashboard-row="${escapeHtml(c.id)}"><td><div class="fw-semibold">${escapeHtml(c.reference || '')} - ${escapeHtml(c.name || '')}</div><div class="small text-body-secondary">${escapeHtml(c.endDate || '')}</div></td><td>${escapeHtml(c.organisationName || '')}</td><td>${escapeHtml(c.status || '')}</td><td class="text-center">${escapeHtml(String(c.incidents ?? 0))}</td><td class="text-center">${escapeHtml(String(c.openIncidents ?? 0))}</td><td class="text-center">${escapeHtml(String(c.openServiceRequests ?? 0))}/${escapeHtml(String(c.serviceRequests ?? 0))}</td><td>${escapeHtml(pctValue(c.satisfactionPercent))}</td></tr>`).join('')}</tbody></table></div></div>` : ''}
  </section>`;
  const scheduleLabel = (row) => {
    if (row.schedule === 'daily') return t('pages.reportKpis.scheduleDailyAt', { time: `${String(row.hourUtc ?? 0).padStart(2, '0')}:${String(row.minuteUtc ?? 0).padStart(2, '0')}` });
    if (row.schedule === 'monthly') return t('pages.reportKpis.scheduleMonthlyAt', { day: row.dayOfMonth ?? 1, time: `${String(row.hourUtc ?? 0).padStart(2, '0')}:${String(row.minuteUtc ?? 0).padStart(2, '0')}` });
    const days = [null, 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    return t('pages.reportKpis.scheduleWeeklyAt', { day: days[Number(row.dayOfWeek) || 1] || String(row.dayOfWeek || ''), time: `${String(row.hourUtc ?? 0).padStart(2, '0')}:${String(row.minuteUtc ?? 0).padStart(2, '0')}` });
  };
  const subscriptionRows = subscriptions.map((sub) => `<tr data-report-subscription-id="${escapeHtml(sub.id)}">
    <td><div class="fw-semibold">${escapeHtml(sub.name)}</div><div class="small text-body-secondary">${escapeHtml((sub.recipients || []).join(', '))}</div></td>
    <td><span class="small">${escapeHtml(scheduleLabel(sub))}</span><div class="small text-body-secondary">${escapeHtml(t('pages.reportKpis.windowDaysValue', { days: sub.windowDays ?? 30 }))} - ${escapeHtml(sub.timezone || 'UTC')}</div></td>
    <td>${sub.enabled ? badge(t('pages.integrations.activeBadge'), 'success', 'bi-clock') : badge(t('pages.integrations.inactiveBadge'), 'secondary', 'bi-pause-circle')}</td>
    <td>${sub.lastRunStatus ? badge(String(sub.lastRunStatus), sub.lastRunStatus === 'failed' ? 'danger' : 'info', 'bi-envelope') : `<span class="small text-body-secondary">${escapeHtml(t('pages.reportKpis.neverRun'))}</span>`}${sub.lastError ? `<div class="small text-danger">${escapeHtml(sub.lastError)}</div>` : ''}</td>
    <td class="text-end"><span class="tt-row-actions">
      <button type="button" class="btn btn-sm btn-outline-secondary" data-action="run-report-subscription" data-id="${escapeHtml(sub.id)}" title="${escapeHtml(t('pages.reportKpis.runNow'))}"><i class="bi bi-send" aria-hidden="true"></i></button>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-report-subscription" data-id="${escapeHtml(sub.id)}" title="${escapeHtml(t('pages.integrations.edit'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>
      <button type="button" class="btn btn-sm btn-outline-danger" data-action="delete-report-subscription" data-id="${escapeHtml(sub.id)}" title="${escapeHtml(t('pages.integrations.delete'))}"><i class="bi bi-trash" aria-hidden="true"></i></button>
    </span></td>
  </tr>`).join('');
  const runRows = reportRuns.map((run) => `<tr data-report-run-id="${escapeHtml(run.id)}">
    <td><div class="fw-semibold">${escapeHtml(run.subscriptionName || run.subscriptionId || '')}</div><div class="small text-body-secondary">${escapeHtml(run.filters?.from || '')} -> ${escapeHtml(run.filters?.to || '')}</div></td>
    <td>${badge(String(run.status || ''), run.status === 'failed' ? 'danger' : run.status === 'skipped' ? 'secondary' : 'info', 'bi-envelope-check')}</td>
    <td class="small">${escapeHtml((run.recipients || []).join(', '))}</td>
    <td class="small">${escapeHtml(formatDateTime(run.createdAt || run.finishedAt || '', store.timezone()))}</td>
    <td class="small">${run.error ? `<span class="text-danger">${escapeHtml(run.error)}</span>` : escapeHtml(String((run.messageIds || []).length))}</td>
  </tr>`).join('');
  const scheduledHtml = `<section class="tt-card tt-table-card mb-3" data-report-subscriptions>
    ${renderCardHead({ titleHtml: `<i class="bi bi-calendar2-week me-1" aria-hidden="true"></i>${escapeHtml(t('pages.reportKpis.subscriptionsTitle'))}`, subtitleHtml: escapeHtml(t('pages.reportKpis.subscriptionsSubtitle')), actionsHtml: `<button type="button" class="btn btn-primary btn-sm" data-action="new-report-subscription"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.reportKpis.newSubscription'))}</button>` })}
    <div class="tt-card-body">
      ${subscriptions.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" aria-label="${escapeHtml(t('pages.reportKpis.subscriptionsTitle'))}"><thead><tr><th>${escapeHtml(t('pages.integrations.colName'))}</th><th>${escapeHtml(t('pages.reportKpis.colSchedule'))}</th><th>${escapeHtml(t('pages.integrations.colStatus'))}</th><th>${escapeHtml(t('pages.reportKpis.colLastRun'))}</th><th></th></tr></thead><tbody>${subscriptionRows}</tbody></table></div>` : `<div class="p-3 small text-body-secondary">${escapeHtml(t('pages.reportKpis.subscriptionsEmpty'))}</div>`}
    </div>
    ${reportRuns.length ? `<div class="tt-card-body border-top"><div class="small fw-semibold text-body-secondary mb-2">${escapeHtml(t('pages.reportKpis.runLogTitle'))}</div><div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-report-run-log aria-label="${escapeHtml(t('pages.reportKpis.runLogTitle'))}"><thead><tr><th>${escapeHtml(t('pages.reportKpis.colSubscription'))}</th><th>${escapeHtml(t('pages.reportKpis.colStatus'))}</th><th>${escapeHtml(t('pages.reportKpis.colRecipients'))}</th><th>${escapeHtml(t('pages.reportKpis.colRunAt'))}</th><th>${escapeHtml(t('pages.reportKpis.colMessages'))}</th></tr></thead><tbody>${runRows}</tbody></table></div></div>` : ''}
  </section>`;

  shell.contentEl.innerHTML = `${filterForm}
    <div class="d-flex flex-wrap gap-2 mb-3">
      ${badge(`${f.from} -> ${f.to} (${f.timezone})`, 'secondary', 'bi-calendar3')}
      ${badge(t('pages.reportKpis.boundedLimit', { limit: scope.rowLimit ?? f.limit ?? '' }), 'info', 'bi-speedometer2')}
      ${badge(String(scope.driver || 'json'), 'secondary', 'bi-database')}
      <span class="small text-body-secondary">${escapeHtml(t('pages.reportKpis.generated', { timestamp: String(report.generatedAt || '').slice(0, 16).replace('T', ' ') }))}</span>
    </div>
    <div class="row g-3">
      ${sections.map(([id, title, icon]) => `<div class="col-xl-6" data-kpi-section="${id}">${sectionCard(id, title, icon, k[id])}</div>`).join('')}
    </div>
    ${customerDetailsHtml}
    ${scheduledHtml}`;

  for (const [id] of sections) {
    const rows = scalarMetricRows(k[id], {}, formats);
    if (!rows.length) continue;
    initDataTable(`#kpi-metrics-${id}`, {
      data: rows,
      entityLabel: t('pages.reportKpis.metricsEntity', { section: id.replace(/_/g, ' ') }),
      pagination: false,
      search: false,
      tableClass: 'tt-kpi-metric-table',
      columns: [
        {
          field: 'label',
          title: t('pages.reportKpis.colMetric'),
          sortable: true,
          formatter: (value) => escapeHtml(String(value)),
        },
        {
          field: 'valueHtml',
          title: t('catalogue.fields.optionValue'),
          sortable: false,
          align: 'right',
          class: 'fw-semibold',
          formatter: (value, row) => row.valueHtml,
        },
      ],
    });
  }

  const form = shell.contentEl.querySelector('[data-kpi-filters]');
  if (form) {
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      const data = new FormData(form);
      const next = new URLSearchParams();
      for (const [key, value] of data.entries()) {
        if (String(value).trim() !== '') next.set(key, String(value).trim());
      }
      window.location.hash = `#/reports/kpis${next.toString() ? `?${next.toString()}` : ''}`;
    });
  }

  function subscriptionValues(existing = null) {
    const filters = existing?.filters || {};
    return existing ? {
      name: existing.name || '',
      enabled: Boolean(existing.enabled),
      recipients: (existing.recipients || []).join(', '),
      schedule: existing.schedule || 'weekly',
      dayOfWeek: String(existing.dayOfWeek ?? 1),
      dayOfMonth: Number(existing.dayOfMonth ?? 1),
      hourUtc: Number(existing.hourUtc ?? 7),
      minuteUtc: Number(existing.minuteUtc ?? 0),
      windowDays: Number(existing.windowDays ?? 30),
      timezone: existing.timezone || store.timezone() || 'UTC',
      filterCustomerOrganisationId: filters.customerOrganisationId || '',
      filterContractId: filters.contractId || '',
      filterServiceId: filters.serviceId || '',
      filterGroupId: filters.groupId || '',
    } : {
      name: '', enabled: true, recipients: '', schedule: 'weekly', dayOfWeek: '1', dayOfMonth: 1,
      hourUtc: 7, minuteUtc: 0, windowDays: 30, timezone: store.timezone() || 'UTC',
      filterCustomerOrganisationId: '', filterContractId: '', filterServiceId: '', filterGroupId: '',
    };
  }

  function subscriptionPayload(values) {
    const filters = {};
    if (values.filterCustomerOrganisationId) filters.customerOrganisationId = values.filterCustomerOrganisationId;
    if (values.filterContractId) filters.contractId = values.filterContractId;
    if (values.filterServiceId) filters.serviceId = values.filterServiceId;
    if (values.filterGroupId) filters.groupId = values.filterGroupId;
    return {
      name: values.name,
      report: 'kpis',
      format: 'csv',
      enabled: Boolean(values.enabled),
      recipients: values.recipients,
      schedule: values.schedule,
      dayOfWeek: values.schedule === 'weekly' ? Number(values.dayOfWeek) : null,
      dayOfMonth: values.schedule === 'monthly' ? Number(values.dayOfMonth) : null,
      hourUtc: Number(values.hourUtc),
      minuteUtc: Number(values.minuteUtc),
      windowDays: Number(values.windowDays),
      timezone: values.timezone,
      filters,
    };
  }

  async function openSubscriptionForm(existing = null) {
    try {
      const saved = await openFormModal({
        title: t(existing ? 'pages.reportKpis.editSubscriptionTitle' : 'pages.reportKpis.newSubscriptionTitle'),
        formName: 'report_subscription',
        values: subscriptionValues(existing),
        submitLabel: t('pages.reportKpis.saveSubscription'),
        busyLabel: t('pages.integrations.saving'),
        onSubmit: async (values) => {
          const payload = subscriptionPayload(values);
          return existing
            ? tinyTicketsDataSource.updateReportSubscription(existing.id, payload)
            : tinyTicketsDataSource.createReportSubscription(payload);
        },
      });
      if (!saved) return;
      toast(t('pages.reportKpis.subscriptionSavedToast'), { type: 'success', title: t('pages.reportKpis.subscriptionsTitle') });
      await renderKpiReportPage(navCtx);
    } catch (error) {
      const fields = error?.fields || {};
      toast(Object.values(fields)[0] || error?.message || t('pages.reportKpis.subscriptionSaveFailed'), { type: 'danger', title: t('pages.reportKpis.subscriptionsTitle') });
    }
  }

  shell.contentEl.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'new-report-subscription') {
      await openSubscriptionForm(null);
      return;
    }
    const id = button.dataset.id || '';
    if (action === 'edit-report-subscription') {
      const existing = subscriptions.find((row) => row.id === id);
      if (existing) await openSubscriptionForm(existing);
      return;
    }
    if (action === 'run-report-subscription') {
      button.disabled = true;
      try {
        await tinyTicketsDataSource.runReportSubscription(id);
        toast(t('pages.reportKpis.subscriptionQueuedToast'), { type: 'success', title: t('pages.reportKpis.subscriptionsTitle') });
        await renderKpiReportPage(navCtx);
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.reportKpis.subscriptionRunFailed'), { type: 'danger' });
      }
      return;
    }
    if (action === 'delete-report-subscription') {
      const existing = subscriptions.find((row) => row.id === id);
      const confirmed = await confirmDialog({
        title: t('pages.reportKpis.deleteSubscriptionTitle'),
        message: t('pages.reportKpis.deleteSubscriptionMessage', { name: existing?.name || id }),
        confirmLabel: t('pages.integrations.delete'),
      });
      if (!confirmed) return;
      try {
        await tinyTicketsDataSource.deleteReportSubscription(id);
        toast(t('pages.reportKpis.subscriptionDeletedToast'), { type: 'success', title: t('pages.reportKpis.subscriptionsTitle') });
        await renderKpiReportPage(navCtx);
      } catch (error) {
        toast(error?.message || t('pages.reportKpis.subscriptionDeleteFailed'), { type: 'danger' });
      }
    }
  });
}
