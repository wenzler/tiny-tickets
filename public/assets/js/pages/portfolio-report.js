/**
 * Portfolio delivery report: aggregated progress, points/hours, forecast vs
 * completed cost grouped by currency, ceremony and decision records, PRINCE2
 * summaries and linked incident/problem risks and blockers for accessible
 * projects. Print-friendly and exportable as JSON or CSV.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderPortfolioSidebar } from '../ui/plugin-sidebar.js';
import {
  projectTypeBadge, projectStatusBadge, progressBarHtml, formatMoney, formatHours, formatDate, emptyBlock,
} from '../ui/project-widgets.js';

function reportDownload(filename, content, type) {
  const blob = new Blob([content], { type });
  const url = URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  document.body.appendChild(link);
  link.click();
  link.remove();
  URL.revokeObjectURL(url);
}

function csvCell(value) {
  const text = value === null || value === undefined ? '' : String(value);
  return /[",\r\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
}

function reportCsv(data) {
  const headers = [
    'project_key', 'project_name', 'methodology', 'status', 'currency', 'progress_percent',
    'items_total', 'items_done', 'points_done', 'points_total', 'total_hours', 'completed_hours', 'remaining_hours',
    'hourly_rate', 'forecast_cost', 'completed_cost', 'remaining_cost',
    'ceremony_records', 'ceremony_decisions', 'ceremony_actions', 'open_ceremony_actions',
    'linked_incidents', 'linked_problems', 'open_risks', 'blockers', 'blocked_items',
    'prince2_enabled', 'prince2_products', 'prince2_decisions', 'prince2_pending_decisions',
  ];
  const lines = [headers.join(',')];
  for (const row of data.projects || []) {
    const p = row.project || {};
    const s = row.stats || {};
    const f = row.forecast || {};
    const c = row.ceremony || {};
    const l = row.linked || {};
    const p2 = row.prince2 || {};
    const values = [
      p.key, p.name, p.type, p.status, f.currency, s.progress,
      s.total, s.done, s.pointsDone, s.pointsTotal, f.totalHours, f.completedHours, f.remainingHours,
      f.hourlyRate, f.forecastCost, f.completedCost, f.remainingCost,
      c.records, c.decisions, c.actions, c.openActions,
      (l.incidents || []).length, (l.problems || []).length, l.openRisks, l.blockers, row.dependencies?.blockedItems,
      p2.enabled ? 'yes' : 'no', p2.products, p2.decisions, p2.pendingDecisions,
    ];
    lines.push(values.map(csvCell).join(','));
  }
  return `${lines.join('\r\n')}\r\n`;
}

function statCard(label, value, hint, iconName) {
  return `<div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(label)}</span><span class="tt-stat-icon"><i class="bi ${escapeHtml(iconName)}" aria-hidden="true"></i></span></div><div class="tt-stat-value">${escapeHtml(String(value))}</div><div class="tt-stat-hint">${escapeHtml(hint)}</div></div>`;
}

function filterOptions(rows, selected, allLabel) {
  return `<option value="">${escapeHtml(allLabel)}</option>${rows.map((row) => {
    const value = String(row.id ?? row.value ?? '');
    const label = String(row.label ?? value);
    return `<option value="${escapeHtml(value)}"${value === selected ? ' selected' : ''}>${escapeHtml(label)}</option>`;
  }).join('')}`;
}

function statusToneClass(row) {
  return row.project?.archived ? 'tt-report-archived' : '';
}

function linkedRisksHtml(row) {
  const linked = row.linked || {};
  const issues = [
    ...(linked.incidents || []).filter((item) => item.open || item.blocker).map((item) => ({ ...item, kind: 'Incident', ref: `INC-${item.number ?? item.id}` })),
    ...(linked.problems || []).filter((item) => item.open || item.blocker).map((item) => ({ ...item, kind: 'Problem', ref: item.reference || item.id })),
  ];
  if (!issues.length) return '<span class="text-body-secondary small">No open linked risks or blockers.</span>';
  return `<ul class="small mb-0 ps-3">${issues.slice(0, 5).map((item) => `<li data-linked-risk>${escapeHtml(item.kind)} <span class="tt-mono">${escapeHtml(item.ref)}</span> - ${escapeHtml(item.title || '')} ${item.blocker ? badge('Blocker', 'danger', 'bi-exclamation-octagon') : badge('Risk', 'warning', 'bi-exclamation-triangle')}</li>`).join('')}</ul>`;
}

function projectReportHtml(row) {
  const p = row.project || {};
  const s = row.stats || {};
  const f = row.forecast || {};
  const c = row.ceremony || {};
  const p2 = row.prince2 || {};
  const linked = row.linked || {};
  const blockedItems = row.dependencies?.blockedItems ?? 0;
  const pointProgress = (s.pointsTotal || 0) > 0 ? Math.round(((s.pointsDone || 0) / s.pointsTotal) * 100) : 0;
  const active = s.activeSprint;
  const currency = f.currency || 'GBP';
  return `<article class="tt-card mb-3 ${statusToneClass(row)}" data-report-project="${escapeHtml(p.id || '')}" data-report-currency="${escapeHtml(currency)}">
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between gap-3 align-items-start mb-3">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <span class="tt-ticket-number">${escapeHtml(p.key || '')}</span>
            ${projectTypeBadge(p)}
            ${projectStatusBadge(p)}
            ${badge(currency, 'secondary', 'bi-cash-coin')}
            ${p.governanceFramework === 'prince2' ? badge('PRINCE2', 'primary', 'bi-shield-check') : ''}
            ${blockedItems > 0 ? badge(`${blockedItems} blocked item${blockedItems === 1 ? '' : 's'}`, 'danger', 'bi-link-45deg') : ''}
          </div>
          <h3 class="h5 fw-bold mb-1"><a class="text-reset text-decoration-none" href="#/projects/${encodeURIComponent(p.id || '')}">${escapeHtml(p.name || '')}</a></h3>
          <div class="small text-body-secondary">
            ${p.leadName ? `<span class="me-3"><i class="bi bi-person-badge me-1" aria-hidden="true"></i>${escapeHtml(p.leadName)}</span>` : ''}
            ${p.targetDate ? `<span class="me-3"><i class="bi bi-calendar-event me-1" aria-hidden="true"></i>Target ${escapeHtml(formatDate(p.targetDate))}</span>` : ''}
            ${active ? `<span><i class="bi bi-lightning-charge me-1" aria-hidden="true"></i>${escapeHtml(active.name)} (${escapeHtml(String(active.doneCount ?? 0))}/${escapeHtml(String(active.itemCount ?? 0))} done)</span>` : ''}
          </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
          <a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(p.id || '')}">Overview</a>
          <a class="btn btn-sm btn-outline-secondary" href="#/roadmap?projectId=${encodeURIComponent(p.id || '')}">Roadmap</a>
          <a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(p.id || '')}/ceremonies/records">Records</a>
        </div>
      </div>
      <div class="row g-3 mb-3">
        <div class="col-md-6 col-xl-3"><div class="border rounded p-2 h-100"><div class="small text-body-secondary">Delivery progress</div><div class="fw-bold mb-1">${escapeHtml(String(s.progress ?? 0))}% - ${escapeHtml(String(s.done ?? 0))}/${escapeHtml(String(s.total ?? 0))} items</div>${progressBarHtml(s.progress ?? 0, (s.progress ?? 0) >= 100 ? 'success' : 'primary', `${p.name || ''} progress`)}</div></div>
        <div class="col-md-6 col-xl-3"><div class="border rounded p-2 h-100"><div class="small text-body-secondary">Points</div><div class="fw-bold">${escapeHtml(String(s.pointsDone ?? 0))}/${escapeHtml(String(s.pointsTotal ?? 0))} pts</div><div class="small text-body-secondary">${escapeHtml(String(pointProgress))}% complete - ${escapeHtml(String(s.todo ?? 0))} to do, ${escapeHtml(String(s.inProgress ?? 0))} in progress</div></div></div>
        <div class="col-md-6 col-xl-3"><div class="border rounded p-2 h-100"><div class="small text-body-secondary">Forecast vs completed cost</div><div class="fw-bold">${escapeHtml(formatMoney(f.forecastCost, currency))}</div><div class="small text-body-secondary">Completed ${escapeHtml(formatMoney(f.completedCost, currency))} - remaining ${escapeHtml(formatMoney(f.remainingCost, currency))} at ${escapeHtml(formatMoney(f.hourlyRate, currency))}/h</div></div></div>
        <div class="col-md-6 col-xl-3"><div class="border rounded p-2 h-100"><div class="small text-body-secondary">Hours</div><div class="fw-bold">${escapeHtml(formatHours(f.completedHours))} / ${escapeHtml(formatHours(f.totalHours))}</div><div class="small text-body-secondary">${escapeHtml(formatHours(f.remainingHours))} remaining${f.unestimatedItems ? ` - ${escapeHtml(String(f.unestimatedItems))} unestimated` : ''}</div></div></div>
      </div>
      <div class="row g-3">
        <div class="col-lg-4">
          <div class="small fw-semibold mb-1"><i class="bi bi-archive me-1" aria-hidden="true"></i>Ceremony and decision records</div>
          <div class="small" data-report-ceremony>${escapeHtml(String(c.records ?? 0))} completed record(s) - ${escapeHtml(String(c.decisions ?? 0))} decision(s) - ${escapeHtml(String(c.actions ?? 0))} action(s), ${escapeHtml(String(c.openActions ?? 0))} open</div>
          ${(c.recent || []).length ? `<div class="small text-body-secondary mt-1">${(c.recent || []).slice(0, 3).map((rec) => `${escapeHtml(rec.ceremonyLabel || rec.ceremonyId)} (${escapeHtml(String(rec.decisions ?? 0))} decisions)`).join('; ')}</div>` : ''}
        </div>
        <div class="col-lg-4">
          <div class="small fw-semibold mb-1"><i class="bi bi-shield-check me-1" aria-hidden="true"></i>Governance</div>
          ${p2.enabled ? `<div class="small" data-report-prince2>${escapeHtml(String(p2.products ?? 0))} management product(s) - ${escapeHtml(String(p2.decisions ?? 0))} decision(s), ${escapeHtml(String(p2.pendingDecisions ?? 0))} pending - ${escapeHtml(String(p2.highRisks ?? 0))} high risk(s), ${escapeHtml(String(p2.openIssues ?? 0))} open issue(s)</div>` : '<div class="small text-body-secondary" data-report-prince2>PRINCE2 overlay not enabled.</div>'}
          ${blockedItems > 0 ? `<div class="small text-danger mt-1">${escapeHtml(String(blockedItems))} item(s) blocked by unresolved dependencies.</div>` : '<div class="small text-body-secondary mt-1">No unresolved dependency blockers.</div>'}
        </div>
        <div class="col-lg-4">
          <div class="small fw-semibold mb-1"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>Linked risks and blockers</div>
          <div class="small mb-1" data-report-linked>${escapeHtml(String(linked.openRisks ?? 0))} open linked risk(s) - ${escapeHtml(String(linked.blockers ?? 0))} blocker(s) from ${escapeHtml(String((linked.incidents || []).length))} incident(s) and ${escapeHtml(String((linked.problems || []).length))} problem(s)</div>
          ${linkedRisksHtml(row)}
        </div>
      </div>
    </div>
  </article>`;
}

export async function renderPortfolioReportPage(navCtx) {
  const query = navCtx.query || {};
  const projectFilter = query.projectId || '';
  const typeFilter = query.type || '';
  const statusFilter = query.status || '';
  const shell = renderShell({
    path: '/portfolio/report',
    title: 'Delivery report',
    subtitle: 'Portfolio rollup of progress, points, forecast vs completed cost, ceremony/decision records, risks and blockers.',
    actionsHtml: `<button type="button" class="btn btn-outline-secondary" data-action="print-report"><i class="bi bi-printer me-1" aria-hidden="true"></i>Print</button>
      <button type="button" class="btn btn-outline-secondary" data-action="export-report-json"><i class="bi bi-filetype-json me-1" aria-hidden="true"></i>Export JSON</button>
      <button type="button" class="btn btn-outline-secondary" data-action="export-report-csv"><i class="bi bi-filetype-csv me-1" aria-hidden="true"></i>Export CSV</button>`,
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading delivery report...</div></div>',
  });

  const params = {};
  if (projectFilter) params.projectId = projectFilter;
  if (typeFilter) params.type = typeFilter;
  if (statusFilter) params.status = statusFilter;
  let data;
  try {
    data = await dataSource.getPortfolioReport(params);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/portfolio/report', title: 'Unable to load delivery report', notFoundLabel: 'Page' });
    return;
  }
  if (!navCtx.isCurrent()) return;

  const projects = data.availableProjects || (data.projects || []).map((row) => row.project || {});
  const rows = data.projects || [];
  const totals = data.totals || {};
  const currencyTotals = data.currencyTotals || [];
  renderPortfolioSidebar(shell, projects, { active: 'report' });

  const typeOptions = (store.list('projectTypes') || []).length
    ? store.list('projectTypes')
    : [{ id: 'scrum', label: 'Scrum' }, { id: 'kanban', label: 'Kanban' }, { id: 'waterfall', label: 'Waterfall' }];
  const statusOptions = (store.list('projectStatuses') || []).length
    ? store.list('projectStatuses')
    : [{ id: 'active', label: 'Active' }, { id: 'on_hold', label: 'On hold' }, { id: 'completed', label: 'Completed' }, { id: 'archived', label: 'Archived' }];
  const itemProgress = Number(totals.total) > 0 ? Math.round((Number(totals.done) / Number(totals.total)) * 100) : 0;
  const currencyCards = currencyTotals.map((bucket) => statCard(
    `Forecast (${bucket.currency})`,
    formatMoney(bucket.forecastCost, bucket.currency),
    `${bucket.projects} project(s) - completed ${formatMoney(bucket.completedCost, bucket.currency)} - remaining ${formatMoney(bucket.remainingCost, bucket.currency)}`,
    'bi-cash-stack',
  )).join('');

  const summaryCards = `<div class="tt-pm-stat-grid mb-3" data-report-summary>
    ${statCard('Projects', totals.projects ?? 0, `${totals.total ?? 0} work items across the accessible portfolio`, 'bi-kanban')}
    ${statCard('Delivery progress', `${itemProgress}%`, `${totals.done ?? 0}/${totals.total ?? 0} items done - ${totals.pointsDone ?? 0}/${totals.pointsTotal ?? 0} pts`, 'bi-graph-up-arrow')}
    ${statCard('Hours', `${formatHours(totals.completedHours ?? 0)} / ${formatHours(totals.totalHours ?? 0)}`, `${formatHours(totals.remainingHours ?? 0)} remaining across projects`, 'bi-clock-history')}
    ${statCard('Ceremony records', totals.ceremonyRecords ?? 0, `${totals.ceremonyDecisions ?? 0} decisions - ${totals.openCeremonyActions ?? 0} open action(s)`, 'bi-archive')}
    ${statCard('Linked risks and blockers', `${totals.openRisks ?? 0} / ${totals.blockers ?? 0}`, `${totals.incidents ?? 0} incident(s), ${totals.problems ?? 0} problem(s), ${totals.blockedItems ?? 0} blocked item(s)`, 'bi-exclamation-triangle')}
    ${statCard('PRINCE2 decisions', totals.prince2Decisions ?? 0, `${totals.pendingPrince2Decisions ?? 0} pending board/stage decision(s)`, 'bi-shield-check')}
    ${currencyCards}
  </div>`;

  const filterBar = `<div class="tt-filter-bar" role="search" aria-label="Filter delivery report">
    <div class="tt-filter">
      <label for="report-project">Project</label>
      <select class="form-select" id="report-project">
        <option value="">All projects</option>
        ${projects.map((p) => `<option value="${escapeHtml(p.id)}"${p.id === projectFilter ? ' selected' : ''}>${escapeHtml(p.key)} - ${escapeHtml(p.name)}</option>`).join('')}
      </select>
    </div>
    <div class="tt-filter">
      <label for="report-type">Methodology</label>
      <select class="form-select" id="report-type">${filterOptions(typeOptions, typeFilter, 'All methodologies')}</select>
    </div>
    <div class="tt-filter">
      <label for="report-status">Project status</label>
      <select class="form-select" id="report-status">${filterOptions(statusOptions, statusFilter, 'All project statuses')}</select>
    </div>
    <div class="tt-filter tt-filter-grow"><label>Views</label><div class="d-flex flex-wrap gap-2 pt-1">
      <a class="tt-chip text-decoration-none" href="#/projects"><i class="bi bi-kanban" aria-hidden="true"></i>Projects</a>
      <a class="tt-chip text-decoration-none" href="#/portfolio/roadmap"><i class="bi bi-signpost-split" aria-hidden="true"></i>Portfolio roadmap</a>
    </div></div>
  </div>`;

  shell.contentEl.innerHTML = `<div class="tt-portfolio-report" data-portfolio-report>
    <div class="tt-breadcrumb"><a href="#/projects"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Projects</a><span aria-hidden="true">/</span><span>Delivery report</span></div>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <div><h2 class="h4 fw-bold mb-0">Portfolio delivery report</h2><p class="text-body-secondary mb-0">Generated ${escapeHtml(String(data.generatedAt || '').replace('T', ' ').slice(0, 19))} UTC. Costs are grouped by project currency and never summed across currencies.</p></div>
      ${badge(`${rows.length} project(s)`, 'primary', 'bi-clipboard-data')}
    </div>
    <div class="tt-report-actions">${filterBar}</div>
    ${summaryCards}
    ${rows.length
      ? `<div data-report-projects>${rows.map(projectReportHtml).join('')}</div>`
      : `<div class="tt-card"><div class="tt-card-body">${emptyBlock('bi-clipboard-data', 'No accessible projects match this report', 'Clear the filters or ask a project manager for access to a delivery project.')}</div></div>`}
  </div>`;

  const navigate = (patch) => {
    const next = { projectId: projectFilter, type: typeFilter, status: statusFilter, ...patch };
    const q = new URLSearchParams();
    if (next.projectId) q.set('projectId', next.projectId);
    if (next.type) q.set('type', next.type);
    if (next.status) q.set('status', next.status);
    window.location.hash = `#/portfolio/report${q.toString() ? `?${q.toString()}` : ''}`;
    window.dispatchEvent(new (window.HashChangeEvent || window.Event)('hashchange'));
  };

  shell.contentEl.addEventListener('change', (event) => {
    if (event.target.id === 'report-project') navigate({ projectId: event.target.value });
    if (event.target.id === 'report-type') navigate({ type: event.target.value });
    if (event.target.id === 'report-status') navigate({ status: event.target.value });
  });

  shell.app.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'print-report') {
      window.print();
      return;
    }
    if (action === 'export-report-json') {
      reportDownload(`portfolio-delivery-report-${String(data.generatedAt || '').slice(0, 10) || 'report'}.json`, JSON.stringify(data, null, 2), 'application/json');
      toast('Delivery report exported as JSON.', { type: 'success' });
      return;
    }
    if (action === 'export-report-csv') {
      reportDownload(`portfolio-delivery-report-${String(data.generatedAt || '').slice(0, 10) || 'report'}.csv`, reportCsv(data), 'text/csv');
      toast('Delivery report exported as CSV.', { type: 'success' });
    }
  });
}

