/** Manager KPI report: bounded reporting read model with date/filter controls and CSV export. */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { reportsTreeHtml } from '../ui/reports-tree.js';
import { initDataTable } from '../ui/table.js';
import { formatNumber, formatUnitValue } from '../ui/formatters.js';

function metricValue(value) {
  if (value === null || value === undefined) return '-';
  if (Array.isArray(value)) return value.length ? escapeHtml(value.map((item) => (typeof item === 'object' ? item.label || item.name || JSON.stringify(item) : String(item))).join(', ')) : '-';
  if (typeof value === 'object') {
    const entries = Object.entries(value);
    if (!entries.length) return '-';
    return entries.map(([key, item]) => `${escapeHtml(humanizeKey(key))}: ${escapeHtml(displayScalar(item))}`).join(' &middot; ');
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

function humanizeKey(key) {
  return String(key)
    .replace(/_/g, ' ')
    .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
    .replace(/\s+/g, ' ')
    .trim()
    .replace(/^./, (c) => c.toUpperCase());
}

const KPI_METRIC_LABELS = {
  byPriority: 'By priority',
  byCategory: 'By category',
  byGroup: 'By support group',
  byStatus: 'By status',
  byType: 'By type',
  actionsBySource: 'Actions by source',
};

function breakdownLabel(metricKey, rawKey, context = {}) {
  const key = String(rawKey ?? '');
  if (metricKey === 'byGroup') {
    if (key === '' || key === '_unrouted' || key === 'unassigned') return 'Unrouted';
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
  if (!entries.length) return '<span class="text-body-secondary small">No data</span>';
  const sorted = entries.slice().sort((a, b) => {
    const diff = Number(b[1]) - Number(a[1]);
    return Number.isFinite(diff) && diff !== 0 ? diff : String(a[0]).localeCompare(String(b[0]));
  });
  return `<div class="d-flex flex-wrap gap-2" data-kpi-breakdown="${escapeHtml(metricKey)}">${sorted.map(([key, count]) => `<span class="tt-chip" data-kpi-breakdown-item="${escapeHtml(key)}"><span class="text-body-secondary">${escapeHtml(breakdownLabel(metricKey, key, context))}</span> <strong>${metricValue(count)}</strong></span>`).join('')}</div>`;
}

function scalarMetricRows(metrics, labels = {}, formats = {}) {
  return Object.entries(metrics || {})
    .filter(([, value]) => !isBreakdownValue(value))
    .map(([key, value]) => ({
      id: key,
      label: formats?.[key]?.label || labels[key] || KPI_METRIC_LABELS[key] || humanizeKey(key),
      valueHtml: escapeHtml(formatMetricValue(key, value, formats)),
      valueText: Array.isArray(value) ? value.length : value !== null && value !== undefined && typeof value === 'object' ? JSON.stringify(value) : String(value ?? ''),
    }));
}

function metricRows(id, metrics, labels = {}, context = {}, formats = {}) {
  const entries = Object.entries(metrics || {});
  const scalarRows = entries.filter(([, value]) => !isBreakdownValue(value));
  const breakdownRows = entries.filter(([, value]) => isBreakdownValue(value));
  const scalarTable = scalarRows.length
    ? `<table id="kpi-metrics-${escapeHtml(id)}" aria-label="${escapeHtml(id)} metrics"></table>`
    : '';
  const breakdowns = breakdownRows.map(([key, value]) => `<div class="p-3 border-top" data-kpi-metric="${escapeHtml(key)}">
      <div class="small fw-semibold text-body-secondary mb-2">${escapeHtml(labels[key] || KPI_METRIC_LABELS[key] || humanizeKey(key))}</div>
      ${breakdownHtml(key, value, context)}
    </div>`).join('');
  return `${scalarTable}${breakdowns}`;
}

export async function renderKpiReportPage(navCtx) {
  const query = navCtx.query || {};
  const shell = renderShell({
    path: '/reports/kpis',
    title: 'KPI report',
    subtitle: 'Standard incident, request, change, release/deployment, problem, knowledge, improvement and customer KPIs with explicit date range, timezone, filters and bounded read-model queries.',
    actionsHtml: '',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading KPI report...</div></div>',
  });
  const params = {
    from: query.from || '', to: query.to || '', timezone: query.timezone || store.timezone() || 'UTC',
    serviceId: query.serviceId || '', groupId: query.groupId || '',
    priority: query.priority || '', category: query.category || '',
  };
  let report;
  let profileData = { items: [] };
  try {
    const [kpiData, profiles] = await Promise.all([
      dataSource.getKpiReport(params),
      dataSource.listServiceProfiles().catch(() => ({ items: [] })),
    ]);
    report = kpiData;
    profileData = profiles || { items: [] };
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load KPI report');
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
  const exportUrl = dataSource.kpiReportExportUrl({ ...params, from: f.from || params.from, to: f.to || params.to, timezone: f.timezone || params.timezone });
  const option = (value, label, selected) => `<option value="${escapeHtml(value)}"${String(value) === String(selected || '') ? ' selected' : ''}>${escapeHtml(label)}</option>`;
  const priorityOptions = (priorities.length ? priorities.map((p) => [p.id, p.label || p.id]) : [['low', 'Low'], ['medium', 'Medium'], ['high', 'High']]);
  const categoryOptions = Array.from(new Set([...categories.map((c) => c.id || c.value || ''), 'network', 'hardware', 'software', 'other'])).filter(Boolean);

  const filterForm = `${reportsTreeHtml('kpis')}
    <div class="tt-card mb-3">
      <div class="tt-card-head"><div><h2 class="tt-card-title">Report filters</h2><p class="tt-card-subtitle">Dates use the selected timezone; queries are bounded to ${escapeHtml(String(scope.rowLimit ?? f.limit ?? ''))} rows per dataset (${escapeHtml(String(scope.driver || ''))} mode).</p></div><div class="d-flex gap-2"><a class="btn btn-outline-secondary btn-sm" data-action="export-kpis" href="${escapeHtml(exportUrl)}"><i class="bi bi-download me-1" aria-hidden="true"></i>Export CSV</a></div></div>
      <div class="tt-card-body pt-1">
        <form class="row g-2 align-items-end" data-kpi-filters>
          <div class="col-sm-3"><label class="form-label small" for="kpi-from">From</label><input class="form-control form-control-sm" type="date" id="kpi-from" name="from" value="${escapeHtml(f.from || params.from)}"></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-to">To</label><input class="form-control form-control-sm" type="date" id="kpi-to" name="to" value="${escapeHtml(f.to || params.to)}"></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-timezone">Timezone</label><select class="form-select form-select-sm" id="kpi-timezone" name="timezone">${Array.from(new Set([...(store.state.meta?.timezones || []), f.timezone || params.timezone || 'UTC'])).map((tz) => option(tz, tz, f.timezone || params.timezone)).join('')}</select></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-service">Service</label><select class="form-select form-select-sm" id="kpi-service" name="serviceId"><option value="">All services</option>${services.map((s) => option(s.id, `${s.ciNumber ? `${s.ciNumber} - ` : ''}${s.name}`, params.serviceId)).join('')}</select></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-group">Support group</label><select class="form-select form-select-sm" id="kpi-group" name="groupId"><option value="">All groups</option>${groups.map((g) => option(g.id, g.name || g.id, params.groupId)).join('')}</select></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-priority">Priority</label><select class="form-select form-select-sm" id="kpi-priority" name="priority"><option value="">All priorities</option>${priorityOptions.map(([v, l]) => option(v, l, params.priority)).join('')}</select></div>
          <div class="col-sm-3"><label class="form-label small" for="kpi-category">Category</label><select class="form-select form-select-sm" id="kpi-category" name="category"><option value="">All categories</option>${categoryOptions.map((v) => option(v, v, params.category)).join('')}</select></div>
          <div class="col-sm-3 d-flex gap-2"><button class="btn btn-primary btn-sm" type="submit"><i class="bi bi-funnel me-1" aria-hidden="true"></i>Apply filters</button></div>
        </form>
      </div>
    </div>
    ${scope.truncated ? '<div class="alert alert-warning small" role="alert"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>One or more datasets reached the row limit. Narrow the date range or filters for exact totals.</div>' : ''}`;

  const sections = [
    ['incidents', 'Incidents', 'bi-ticket-perforated'],
    ['service_requests', 'Service requests', 'bi-cart-check'],
    ['changes', 'Changes', 'bi-arrow-left-right'],
    ['releases', 'Releases & deployment', 'bi-rocket-takeoff'],
    ['problems', 'Problems', 'bi-life-preserver'],
    ['knowledge', 'Knowledge', 'bi-journal-bookmark'],
    ['improvement', 'Continual improvement', 'bi-graph-up-arrow'],
    ['customers', 'Customers & contracts', 'bi-buildings'],
  ];
  const sectionCard = (id, title, icon, metrics, labels = {}) => `<section class="tt-card mb-3" data-kpi-section="${escapeHtml(id)}"><div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi ${icon} me-1" aria-hidden="true"></i>${escapeHtml(title)}</h2></div></div><div class="tt-card-body tt-card-body-flush">${metricRows(id, metrics, labels, breakdownContext, formats)}</div></section>`;

  shell.contentEl.innerHTML = `${filterForm}
    <div class="d-flex flex-wrap gap-2 mb-3">
      ${badge(`${f.from} -> ${f.to} (${f.timezone})`, 'secondary', 'bi-calendar3')}
      ${badge(`Bounded limit ${scope.rowLimit ?? f.limit ?? ''}`, 'info', 'bi-speedometer2')}
      ${badge(String(scope.driver || 'json'), 'secondary', 'bi-database')}
      <span class="small text-body-secondary">Generated ${escapeHtml(String(report.generatedAt || '').slice(0, 16).replace('T', ' '))} UTC</span>
    </div>
    <div class="row g-3">
      ${sections.map(([id, title, icon]) => `<div class="col-xl-6" data-kpi-section="${id}">${sectionCard(id, title, icon, k[id])}</div>`).join('')}
    </div>`;

  for (const [id] of sections) {
    const rows = scalarMetricRows(k[id], {}, formats);
    if (!rows.length) continue;
    initDataTable(`#kpi-metrics-${id}`, {
      data: rows,
      entityLabel: `${id.replace(/_/g, ' ')} metrics`,
      pagination: false,
      search: false,
      tableClass: 'tt-kpi-metric-table',
      columns: [
        {
          field: 'label',
          title: 'Metric',
          sortable: true,
          formatter: (value) => escapeHtml(String(value)),
        },
        {
          field: 'valueHtml',
          title: 'Value',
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
}
