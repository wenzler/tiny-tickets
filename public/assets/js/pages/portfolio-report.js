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
import { renderStatCard, renderFilterBar, renderLinkChip } from '../ui/components.js';
import {
  projectTypeBadge, projectStatusBadge, progressBarHtml, formatMoney, formatHours, formatDate, emptyBlock,
} from '../ui/project-widgets.js';
import { ceremonyLabel } from '../ui/meta.js';
import { t } from '../i18n/messages.js';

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
    ...(linked.incidents || []).filter((item) => item.open || item.blocker).map((item) => ({ ...item, kind: t('pages.tickets.colIncident'), ref: `INC-${item.number ?? item.id}` })),
    ...(linked.problems || []).filter((item) => item.open || item.blocker).map((item) => ({ ...item, kind: t('pages.problems.colProblem'), ref: item.reference || item.id })),
  ];
  if (!issues.length) return `<span class="text-body-secondary small">${escapeHtml(t('pages.portfolioReport.linkedEmpty'))}</span>`;
  return `<ul class="small mb-0 ps-3">${issues.slice(0, 5).map((item) => `<li data-linked-risk>${escapeHtml(item.kind)} <span class="tt-mono">${escapeHtml(item.ref)}</span> - ${escapeHtml(item.title || '')} ${item.blocker ? badge(t('pages.portfolioReport.blockerBadge'), 'danger', 'bi-exclamation-octagon') : badge(t('pages.portfolioReport.riskBadge'), 'warning', 'bi-exclamation-triangle')}</li>`).join('')}</ul>`;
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
  const currency = f.currency || 'EUR';
  return `<article class="tt-card mb-3 ${statusToneClass(row)}" data-report-project="${escapeHtml(p.id || '')}" data-report-currency="${escapeHtml(currency)}">
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between gap-3 align-items-start mb-3">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <span class="tt-ticket-number">${escapeHtml(p.key || '')}</span>
            ${projectTypeBadge(p)}
            ${projectStatusBadge(p)}
            ${badge(currency, 'secondary', 'bi-cash-coin')}
            ${p.governanceFramework === 'prince2' ? badge(t('pages.portfolioReport.prince2Badge'), 'primary', 'bi-shield-check') : ''}
            ${blockedItems > 0 ? badge(t(blockedItems === 1 ? 'pages.portfolioReport.blockedItemOne' : 'pages.portfolioReport.blockedItemMany', { count: blockedItems }), 'danger', 'bi-link-45deg') : ''}
          </div>
          <h3 class="h5 fw-bold mb-1"><a class="text-reset text-decoration-none" href="#/projects/${encodeURIComponent(p.id || '')}">${escapeHtml(p.name || '')}</a></h3>
          <div class="small text-body-secondary">
            ${p.leadName ? `<span class="me-3"><i class="bi bi-person-badge me-1" aria-hidden="true"></i>${escapeHtml(p.leadName)}</span>` : ''}
            ${p.targetDate ? `<span class="me-3"><i class="bi bi-calendar-event me-1" aria-hidden="true"></i>${escapeHtml(t('pages.portfolioReport.targetDate', { date: formatDate(p.targetDate) }))}</span>` : ''}
            ${active ? `<span><i class="bi bi-lightning-charge me-1" aria-hidden="true"></i>${escapeHtml(active.name)} ${escapeHtml(t('pages.portfolioReport.sprintProgress', { done: active.doneCount ?? 0, total: active.itemCount ?? 0 }))}</span>` : ''}
          </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
          <a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(p.id || '')}">${escapeHtml(t('shell.overview'))}</a>
          <a class="btn btn-sm btn-outline-secondary" href="#/roadmap?projectId=${encodeURIComponent(p.id || '')}">${escapeHtml(t('pages.portfolioReport.roadmap'))}</a>
          <a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(p.id || '')}/ceremonies/records">${escapeHtml(t('pages.portfolioReport.records'))}</a>
        </div>
      </div>
      <div class="row g-3 mb-3">
        <div class="col-md-6 col-xl-3"><div class="border rounded p-2 h-100"><div class="small text-body-secondary">${escapeHtml(t('pages.portfolioReport.deliveryProgress'))}</div><div class="fw-bold mb-1">${escapeHtml(t('pages.portfolioReport.progressItems', { percent: s.progress ?? 0, done: s.done ?? 0, total: s.total ?? 0 }))}</div>${progressBarHtml(s.progress ?? 0, (s.progress ?? 0) >= 100 ? 'success' : 'primary', t('pages.portfolioReport.progressAria', { name: p.name || '' }))}</div></div>
        <div class="col-md-6 col-xl-3"><div class="border rounded p-2 h-100"><div class="small text-body-secondary">${escapeHtml(t('pages.portfolioReport.points'))}</div><div class="fw-bold">${escapeHtml(t('pages.portfolioReport.pointsValue', { done: s.pointsDone ?? 0, total: s.pointsTotal ?? 0 }))}</div><div class="small text-body-secondary">${escapeHtml(t('pages.portfolioReport.pointsBreakdown', { percent: pointProgress, todo: s.todo ?? 0, inProgress: s.inProgress ?? 0 }))}</div></div></div>
        <div class="col-md-6 col-xl-3"><div class="border rounded p-2 h-100"><div class="small text-body-secondary">${escapeHtml(t('pages.portfolioReport.forecastVsCompleted'))}</div><div class="fw-bold">${escapeHtml(formatMoney(f.forecastCost, currency))}</div><div class="small text-body-secondary">${escapeHtml(t('pages.portfolioReport.costBreakdown', { completed: formatMoney(f.completedCost, currency), remaining: formatMoney(f.remainingCost, currency), rate: formatMoney(f.hourlyRate, currency) }))}</div></div></div>
        <div class="col-md-6 col-xl-3"><div class="border rounded p-2 h-100"><div class="small text-body-secondary">${escapeHtml(t('pages.portfolioReport.hours'))}</div><div class="fw-bold">${escapeHtml(formatHours(f.completedHours))} / ${escapeHtml(formatHours(f.totalHours))}</div><div class="small text-body-secondary">${escapeHtml(t('pages.portfolioReport.hoursRemaining', { hours: formatHours(f.remainingHours) }))}${f.unestimatedItems ? ` - ${escapeHtml(t('pages.portfolioReport.hoursUnestimated', { count: f.unestimatedItems }))}` : ''}</div></div></div>
      </div>
      <div class="row g-3">
        <div class="col-lg-4">
          <div class="small fw-semibold mb-1"><i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(t('pages.portfolioReport.ceremonyRecordsTitle'))}</div>
          <div class="small" data-report-ceremony>${escapeHtml(t('pages.portfolioReport.ceremonySummary', { records: c.records ?? 0, decisions: c.decisions ?? 0, actions: c.actions ?? 0, open: c.openActions ?? 0 }))}</div>
          ${(c.recent || []).length ? `<div class="small text-body-secondary mt-1">${(c.recent || []).slice(0, 3).map((rec) => `${escapeHtml(ceremonyLabel(rec.ceremonyId, rec.ceremonyId))} ${escapeHtml(t('pages.portfolioReport.ceremonyRecentDecisions', { count: rec.decisions ?? 0 }))}`).join('; ')}</div>` : ''}
        </div>
        <div class="col-lg-4">
          <div class="small fw-semibold mb-1"><i class="bi bi-shield-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.portfolioReport.governanceTitle'))}</div>
          ${p2.enabled ? `<div class="small" data-report-prince2>${escapeHtml(t('pages.portfolioReport.prince2Summary', { products: p2.products ?? 0, decisions: p2.decisions ?? 0, pending: p2.pendingDecisions ?? 0, highRisks: p2.highRisks ?? 0, openIssues: p2.openIssues ?? 0 }))}</div>` : `<div class="small text-body-secondary" data-report-prince2>${escapeHtml(t('pages.portfolioReport.prince2Disabled'))}</div>`}
          ${blockedItems > 0 ? `<div class="small text-danger mt-1">${escapeHtml(t('pages.portfolioReport.blockedDependencies', { count: blockedItems }))}</div>` : `<div class="small text-body-secondary mt-1">${escapeHtml(t('pages.portfolioReport.noBlockers'))}</div>`}
        </div>
        <div class="col-lg-4">
          <div class="small fw-semibold mb-1"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.portfolioReport.linkedRisksTitle'))}</div>
          <div class="small mb-1" data-report-linked>${escapeHtml(t('pages.portfolioReport.linkedSummary', { openRisks: linked.openRisks ?? 0, blockers: linked.blockers ?? 0, incidents: (linked.incidents || []).length, problems: (linked.problems || []).length }))}</div>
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
    title: t('pages.portfolioReport.title'),
    subtitle: t('pages.portfolioReport.subtitle'),
    actionsHtml: `<button type="button" class="btn btn-outline-secondary" data-action="print-report"><i class="bi bi-printer me-1" aria-hidden="true"></i>${escapeHtml(t('pages.portfolioReport.print'))}</button>
      <button type="button" class="btn btn-outline-secondary" data-action="export-report-json"><i class="bi bi-filetype-json me-1" aria-hidden="true"></i>${escapeHtml(t('pages.portfolioReport.exportJson'))}</button>
      <button type="button" class="btn btn-outline-secondary" data-action="export-report-csv"><i class="bi bi-filetype-csv me-1" aria-hidden="true"></i>${escapeHtml(t('pages.portfolioReport.exportCsv'))}</button>`,
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.portfolioReport.loading'))}</div></div>`,
  });

  const params = {};
  if (projectFilter) params.projectId = projectFilter;
  if (typeFilter) params.type = typeFilter;
  if (statusFilter) params.status = statusFilter;
  let data;
  try {
    data = await dataSource.getPortfolioReport(params);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/portfolio/report', title: t('pages.portfolioReport.unableLoad'), notFoundLabel: t('pages.notFound.entity') });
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
    : [{ id: 'scrum', label: t('domain.project.type.scrum') }, { id: 'kanban', label: t('domain.project.type.kanban') }, { id: 'waterfall', label: t('domain.project.type.waterfall') }];
  const statusOptions = (store.list('projectStatuses') || []).length
    ? store.list('projectStatuses')
    : [{ id: 'active', label: t('domain.project.status.active') }, { id: 'on_hold', label: t('domain.project.status.on_hold') }, { id: 'completed', label: t('domain.project.status.completed') }, { id: 'archived', label: t('domain.project.status.archived') }];
  const itemProgress = Number(totals.total) > 0 ? Math.round((Number(totals.done) / Number(totals.total)) * 100) : 0;
  const currencyCards = currencyTotals.map((bucket) => renderStatCard({
    label: t('pages.portfolioReport.forecastCurrency', { currency: bucket.currency }),
    value: formatMoney(bucket.forecastCost, bucket.currency),
    hint: t('pages.portfolioReport.currencyHint', { projects: bucket.projects, completed: formatMoney(bucket.completedCost, bucket.currency), remaining: formatMoney(bucket.remainingCost, bucket.currency) }),
    icon: 'bi-cash-stack',
  })).join('');

  const summaryCards = `<div class="tt-pm-stat-grid mb-3" data-report-summary>
    ${renderStatCard({ label: t('nav.projects'), value: totals.projects ?? 0, hint: t('pages.portfolioReport.projectsHint', { count: totals.total ?? 0 }), icon: 'bi-kanban' })}
    ${renderStatCard({ label: t('pages.portfolioReport.deliveryProgress'), value: `${itemProgress}%`, hint: t('pages.portfolioReport.progressHint', { done: totals.done ?? 0, total: totals.total ?? 0, pointsDone: totals.pointsDone ?? 0, pointsTotal: totals.pointsTotal ?? 0 }), icon: 'bi-graph-up-arrow' })}
    ${renderStatCard({ label: t('pages.portfolioReport.hours'), value: `${formatHours(totals.completedHours ?? 0)} / ${formatHours(totals.totalHours ?? 0)}`, hint: t('pages.portfolioReport.hoursHint', { hours: formatHours(totals.remainingHours ?? 0) }), icon: 'bi-clock-history' })}
    ${renderStatCard({ label: t('pages.portfolioReport.ceremonyRecordsStat'), value: totals.ceremonyRecords ?? 0, hint: t('pages.portfolioReport.ceremonyRecordsHint', { decisions: totals.ceremonyDecisions ?? 0, open: totals.openCeremonyActions ?? 0 }), icon: 'bi-archive' })}
    ${renderStatCard({ label: t('pages.portfolioReport.linkedRisksTitle'), value: `${totals.openRisks ?? 0} / ${totals.blockers ?? 0}`, hint: t('pages.portfolioReport.linkedRisksHint', { incidents: totals.incidents ?? 0, problems: totals.problems ?? 0, blockedItems: totals.blockedItems ?? 0 }), icon: 'bi-exclamation-triangle' })}
    ${renderStatCard({ label: t('pages.portfolioReport.prince2Decisions'), value: totals.prince2Decisions ?? 0, hint: t('pages.portfolioReport.prince2DecisionsHint', { pending: totals.pendingPrince2Decisions ?? 0 }), icon: 'bi-shield-check' })}
    ${currencyCards}
  </div>`;

  const filterBar = `${renderFilterBar({ ariaLabel: t('pages.portfolioReport.filterAria'), filtersHtml: `    <div class="tt-filter">
      <label for="report-project">${escapeHtml(t('pages.portfolioReport.filterProject'))}</label>
      <select class="form-select" id="report-project">
        <option value="">${escapeHtml(t('pages.portfolioReport.allProjects'))}</option>
        ${projects.map((p) => `<option value="${escapeHtml(p.id)}"${p.id === projectFilter ? ' selected' : ''}>${escapeHtml(p.key)} - ${escapeHtml(p.name)}</option>`).join('')}
      </select>
    </div>
    <div class="tt-filter">
      <label for="report-type">${escapeHtml(t('pages.portfolioReport.filterMethodology'))}</label>
      <select class="form-select" id="report-type">${filterOptions(typeOptions, typeFilter, t('pages.portfolioReport.allMethodologies'))}</select>
    </div>
    <div class="tt-filter">
      <label for="report-status">${escapeHtml(t('pages.portfolioReport.filterProjectStatus'))}</label>
      <select class="form-select" id="report-status">${filterOptions(statusOptions, statusFilter, t('pages.portfolioReport.allProjectStatuses'))}</select>
    </div>
    <div class="tt-filter tt-filter-grow"><label>${escapeHtml(t('nav.views'))}</label><div class="d-flex flex-wrap gap-2 pt-1">
      ${renderLinkChip({ href: '#/projects', contentHtml: `<i class="bi bi-kanban" aria-hidden="true"></i>${escapeHtml(t('nav.projects'))}` })}
      ${renderLinkChip({ href: '#/portfolio/roadmap', contentHtml: `<i class="bi bi-signpost-split" aria-hidden="true"></i>${escapeHtml(t('pages.portfolioReport.portfolioRoadmap'))}` })}
    </div></div>
  ` })}`;

  shell.contentEl.innerHTML = `<div class="tt-portfolio-report" data-portfolio-report>
    <div class="tt-breadcrumb"><a href="#/projects"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('nav.projects'))}</a><span aria-hidden="true">/</span><span>${escapeHtml(t('pages.portfolioReport.title'))}</span></div>
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
      <div><h2 class="h4 fw-bold mb-0">${escapeHtml(t('pages.portfolioReport.heading'))}</h2><p class="text-body-secondary mb-0">${escapeHtml(t('pages.portfolioReport.generatedNote', { generated: String(data.generatedAt || '').replace('T', ' ').slice(0, 19) }))}</p></div>
      ${badge(t('pages.portfolioReport.projectCount', { count: rows.length }), 'primary', 'bi-clipboard-data')}
    </div>
    <div class="tt-report-actions">${filterBar}</div>
    ${summaryCards}
    ${rows.length
      ? `<div data-report-projects>${rows.map(projectReportHtml).join('')}</div>`
      : `<div class="tt-card"><div class="tt-card-body">${emptyBlock('bi-clipboard-data', t('pages.portfolioReport.emptyTitle'), t('pages.portfolioReport.emptyMessage'))}</div></div>`}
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
      toast(t('pages.portfolioReport.exportedJson'), { type: 'success' });
      return;
    }
    if (action === 'export-report-csv') {
      reportDownload(`portfolio-delivery-report-${String(data.generatedAt || '').slice(0, 10) || 'report'}.csv`, reportCsv(data), 'text/csv');
      toast(t('pages.portfolioReport.exportedCsv'), { type: 'success' });
    }
  });
}
