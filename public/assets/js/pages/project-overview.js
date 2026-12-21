/**
 * Project detail: delivery stats, active sprint, cost forecast, configured
 * methodology, team and quick links into backlog, board, planning and standup.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, toast, confirmDialog, badge } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';
import {
  projectHeaderHtml, projectTypeBadge, progressBarHtml, formatMoney, formatDate, formatHours, emptyBlock,
} from '../ui/project-widgets.js';
import { lineChartHtml, barChartHtml } from '../ui/delivery-charts.js';
import { openProjectAccessModal } from '../ui/project-access-modal.js';
import { renderStatCard, infoRow as detailRow, renderAlert, renderChip } from '../ui/components.js';
import { metaLabel, ceremonyLabel } from '../ui/meta.js';
import { t } from '../i18n/messages.js';



function projectFormValues(project) {
  return {
    name: project.name || '',
    key: project.key || '',
    type: project.type || 'scrum',
    status: project.status || 'active',
    leadId: project.leadId || '',
    memberIds: project.memberIds || [],
    startDate: project.startDate || '',
    targetDate: project.targetDate || '',
    sprintLengthDays: project.sprintLengthDays ?? 10,
    hourlyRate: project.hourlyRate ?? '',
    currency: project.currency || '',
    governanceFramework: project.governanceFramework || 'standard',
    currentPhase: project.currentPhase || '',
    wipLimits: project.wipLimits || {},
    description: project.description || '',
  };
}

function insightNumber(value) {
  if (value === null || value === undefined || value === '') return '';
  const n = Number(value);
  if (!Number.isFinite(n)) return '';
  return Number.isInteger(n) ? String(n) : String(Math.round(n * 100) / 100);
}

function isoDay(offsetDays = 0) {
  return new Date(Date.now() + offsetDays * 86400000).toISOString().slice(0, 10);
}

function insightCard(label, value, hint = '') {
  return `<div class="tt-insight-card"><div class="tt-insight-label">${escapeHtml(label)}</div><div class="tt-insight-value">${escapeHtml(value)}</div><div class="tt-insight-hint">${escapeHtml(hint)}</div></div>`;
}

function projectInsightsBodyHtml(data) {
  const range = data.range || {};
  const projection = data.projection || {};
  const velocity = data.velocity || {};
  const cost = data.cost || {};
  const series = data.series || [];
  const costSeries = cost.series || [];
  const labels = series.map((p) => p.date);
  const markers = [];
  series.forEach((p, index) => {
    const delta = Number(p.scopeChangePoints) || 0;
    if (Math.abs(delta) > 0) markers.push({ index, label: `${delta > 0 ? '+' : ''}${insightNumber(delta)} pts` });
  });
  const insufficient = Boolean(data.insufficientHistory || projection.insufficientHistory);
  const target = projection.target || null;
  const targetStatus = target ? ({ on_track: 'On track', at_risk: 'At risk', unknown: 'No projection yet' }[target.status] || target.status) : 'Not set';
  const completionValue = insufficient || !projection.rangeStartDate
    ? 'Insufficient history'
    : `${formatDate(projection.rangeStartDate)} - ${formatDate(projection.rangeEndDate)}`;
  const completionHint = insufficient
    ? 'Complete a sprint with estimated work to build a projection.'
    : `Expected ${formatDate(projection.expectedCompletionDate)} - confidence ${projection.confidence || 'low'}`;
  const velocityValue = velocity.averageCompletedPoints === null || velocity.averageCompletedPoints === undefined
    ? 'Insufficient history'
    : `${insightNumber(velocity.averageCompletedPoints)} pts / sprint`;
  const trendDescription = velocity.trend === 'up' ? 'Completed velocity is trending up.'
    : velocity.trend === 'down' ? 'Completed velocity is trending down.'
      : velocity.trend === 'flat' ? 'Completed velocity is broadly flat.'
        : 'At least two completed sprints are needed to describe a velocity trend.';
  const velocityHint = `${velocity.rollingAveragePoints === null || velocity.rollingAveragePoints === undefined ? 'No rolling average' : `Rolling ${insightNumber(velocity.rollingAveragePoints)} pts`} - ${trendDescription}`;
  let targetHint = 'Set a project target date to compare the forecast.';
  if (target) {
    if (target.status === 'unknown' || !target.expectedCompletionDate) {
      targetHint = 'A target date is set, but there is not enough history to compare it with a projection yet.';
    } else if (target.status === 'on_track') {
      targetHint = `Expected completion ${formatDate(target.expectedCompletionDate)} has ${target.bufferDays} day(s) of buffer before the target ${formatDate(target.targetDate)}.`;
    } else {
      targetHint = `Expected completion ${formatDate(target.expectedCompletionDate)} is ${Math.abs(Number(target.bufferDays) || 0)} day(s) after the target ${formatDate(target.targetDate)}.`;
    }
  }
  const costHint = `Actual ${formatMoney(cost.completedCost, cost.currency)} - remaining ${formatMoney(cost.remainingForecast, cost.currency)} - ${cost.unit || 'currency'} model`;

  const toolbar = `<form class="tt-chart-toolbar" data-insights-form>
    <div class="tt-filter"><label for="insights-from">From</label><input class="form-control form-control-sm" id="insights-from" type="date" data-insights-from value="${escapeHtml(range.from || '')}"></div>
    <div class="tt-filter"><label for="insights-to">To</label><input class="form-control form-control-sm" id="insights-to" type="date" data-insights-to value="${escapeHtml(range.to || '')}"></div>
    <div class="tt-filter"><label for="insights-interval">Interval</label><select class="form-select form-select-sm" id="insights-interval" data-insights-interval>
      <option value="day"${range.interval === 'week' ? '' : ' selected'}>Day</option>
      <option value="week"${range.interval === 'week' ? ' selected' : ''}>Week</option>
    </select></div>
    <div><button type="submit" class="btn btn-sm btn-outline-primary" data-insights-apply><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Apply range</button></div>
  </form>`;

  const insufficientMessage = projection.basis === 'no_history'
    ? 'No delivery history yet. Create work items and complete a sprint to build a completion projection.'
    : projection.basis === 'all_remaining_work_completed'
      ? 'All current scope is already completed.'
      : 'Not enough completed-sprint history to project a completion range. Complete a sprint with estimated work to establish velocity.';
  const insufficientAlert = insufficient
    ? renderAlert({ tone: "warning", icon: "bi-info-circle", dataAttrs: { "data-insights-insufficient": "" }, contentHtml: `${escapeHtml(insufficientMessage)}` })
    : '';

  const burnupHtml = lineChartHtml({
    chartId: 'project-burnup',
    title: 'Project burn-up',
    description: `Completed scope against total scope from ${range.from || ''} to ${range.to || ''}.`,
    labels,
    markers,
    series: [
      { key: 'total', label: 'Total scope (pts)', color: 'primary', values: series.map((p) => p.totalPoints) },
      { key: 'completed', label: 'Completed (pts)', color: 'success', values: series.map((p) => p.completedPoints) },
    ],
    columns: ['Date', 'Completed pts', 'Total pts', 'Remaining pts', 'Completed h', 'Remaining h', 'Scope change', 'Source'],
    rows: series.map((p) => [p.date, insightNumber(p.completedPoints), insightNumber(p.totalPoints), insightNumber(p.remainingPoints), insightNumber(p.completedHours), insightNumber(p.remainingHours), insightNumber(p.scopeChangePoints), p.source]),
    ySuffix: ' pts',
    emptyMessage: 'No project history is available for this date range yet.',
  });

  const sprintRows = velocity.sprints || [];
  const velocityHtml = barChartHtml({
    chartId: 'project-velocity',
    title: 'Velocity by completed sprint',
    description: 'Completed story points per completed sprint.',
    labels: sprintRows.map((row) => (String(row.name || '').length > 14 ? `${String(row.name).slice(0, 14)}...` : String(row.name || ''))),
    values: sprintRows.map((row) => row.completedPoints),
    seriesLabel: 'Completed points',
    color: 'success',
    columns: ['Sprint', 'Completed pts', 'Committed pts', 'Capacity', 'Variance', 'Completed h', 'Source'],
    rows: sprintRows.map((row) => [row.name, insightNumber(row.completedPoints), insightNumber(row.committedPoints), insightNumber(row.capacityPoints), insightNumber(row.variancePoints), insightNumber(row.completedHours), row.source]),
    ySuffix: ' pts',
    emptyMessage: 'No completed sprints yet. Complete a sprint to start measuring velocity.',
  });

  const costChartHtml = lineChartHtml({
    chartId: 'project-cost-projection',
    title: 'Cost projection over time',
    description: 'Actual cost to date and forecast cost range toward projected completion.',
    labels: costSeries.map((row) => row.date),
    series: [
      { key: 'actual', label: 'Actual cost', color: 'success', values: costSeries.map((row) => (row.kind === 'actual' ? row.actualCost : null)) },
      { key: 'forecast', label: 'Forecast cost', color: 'primary', dashed: true, values: costSeries.map((row) => (row.kind === 'forecast' ? row.forecastCost : null)) },
      { key: 'low', label: 'Forecast low', color: 'muted', dashed: true, width: 1.5, values: costSeries.map((row) => (row.kind === 'forecast' ? row.forecastCostLow : null)) },
      { key: 'high', label: 'Forecast high', color: 'warning', dashed: true, width: 1.5, values: costSeries.map((row) => (row.kind === 'forecast' ? row.forecastCostHigh : null)) },
    ],
    columns: ['Date', 'Kind', 'Actual cost', 'Forecast cost', 'Forecast low', 'Forecast high', 'Actual hours'],
    rows: costSeries.map((row) => [
      row.date,
      row.kind,
      row.actualCost === null || row.actualCost === undefined ? '' : formatMoney(row.actualCost, cost.currency),
      row.forecastCost === null || row.forecastCost === undefined ? '' : formatMoney(row.forecastCost, cost.currency),
      row.forecastCostLow === null || row.forecastCostLow === undefined ? '' : formatMoney(row.forecastCostLow, cost.currency),
      row.forecastCostHigh === null || row.forecastCostHigh === undefined ? '' : formatMoney(row.forecastCostHigh, cost.currency),
      insightNumber(row.actualHours),
    ]),
    emptyMessage: 'No cost projection series is available yet.',
  });

  const sourceLabel = data.historyMode === 'snapshots' ? 'Persisted daily snapshots' : 'Derived fallback from work item dates';
  return `${toolbar}
    ${insufficientAlert}
    <div class="tt-insight-grid">
      ${insightCard('Projected completion range', completionValue, completionHint)}
      ${insightCard('Velocity', velocityValue, velocityHint)}
      ${insightCard('Target comparison', targetStatus, targetHint)}
      ${insightCard('Projected cost at completion', formatMoney(cost.projectedAtCompletion, cost.currency), costHint)}
    </div>
    <div class="tt-insight-chart" data-insight-chart="burnup"><h3 class="tt-chart-heading">Project burn-up</h3>${burnupHtml}</div>
    <div class="tt-insight-chart mt-4" data-insight-chart="velocity"><h3 class="tt-chart-heading">Velocity trend</h3>${velocityHtml}</div>
    <div class="tt-insight-chart mt-4" data-insight-chart="cost"><h3 class="tt-chart-heading">Cost projection</h3>${costChartHtml}</div>
    <p class="tt-chart-range-note" data-insights-source>${escapeHtml(sourceLabel)}${data.derivedDays ? ` - ${escapeHtml(String(data.derivedDays))} derived day(s)` : ''}. ${escapeHtml(data.historyMode === 'derived' ? 'Projects with no persisted daily snapshots use a best-effort series derived from current work item created/completed timestamps and status state.' : '')}</p>`;
}

export async function renderProjectOverviewPage(navCtx) {
  const id = navCtx.params.id;
  let project;
  try {
    project = await dataSource.getProject(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: 'Unable to load project', notFoundLabel: 'Project', backHref: '#/projects', backLabel: 'Back to projects' });
    return;
  }
  if (!navCtx.isCurrent()) return;

  const perms = project.permissions || {};
  const stats = project.stats || {};
  const forecast = project.forecast || {};
  const methods = project.methodology || {};
  const active = stats.activeSprint;
  const actions = [];
  if ((perms.canWork || store.can('app:scope_crepe:projects.work')) && !project.archived) actions.push('<button type="button" class="btn btn-primary" data-action="new-item"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New work item</button>');
  if (perms.canManage) actions.push('<button type="button" class="btn btn-outline-secondary" data-action="project-access"><i class="bi bi-people me-1" aria-hidden="true"></i>Access</button>');
  if (perms.canManage) actions.push('<button type="button" class="btn btn-outline-secondary" data-action="edit-project"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit</button>');
  if (perms.canManage) actions.push(project.archived
    ? '<button type="button" class="btn btn-outline-success" data-action="restore-project"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Restore</button>'
    : '<button type="button" class="btn btn-outline-danger" data-action="archive-project"><i class="bi bi-archive me-1" aria-hidden="true"></i>Archive</button>');

  const shell = renderShell({
    path: '/projects',
    title: project.name,
    subtitle: `${project.key} - ${metaLabel('projectTypes', project.type, project.type || '')} - ${metaLabel('projectStatuses', project.status, project.status || '')}`,
    actionsHtml: actions.join(' '),
    contentHtml: '',
  });

  const ceremonies = (project.ceremonies || []).map((c) => badge(String(c).replace(/_/g, ' '), 'info', 'bi-stars')).join(' ');
  const techniques = (methods.planningTechniques || []).map((t) => `<div class="tt-chip" title="${escapeHtml(t.description || '')}"><i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(t.label || t.id)}</div>`).join('');
  const members = (project.members || []).map((m) => `${renderChip({ contentHtml: `<i class="bi bi-person" aria-hidden="true"></i>${escapeHtml(m.name)}` })}`).join('');
  const done = methods.definitionOfDone || [];
  const wip = project.type === 'kanban' && project.wipLimits && Object.keys(project.wipLimits).length
    ? Object.entries(project.wipLimits).map(([k, v]) => `${renderChip({ contentHtml: `${escapeHtml(k.replace(/_/g, ' '))}: ${escapeHtml(String(v))}` })}`).join('')
    : '—';

  const overviewLinks = [
    ['Backlog', `#/projects/${encodeURIComponent(project.id)}/backlog`, 'Prioritise epics, stories, tasks and bugs.', 'bi-list-task', 'View backlog'],
    ['Board', `#/projects/${encodeURIComponent(project.id)}/board`, project.type === 'kanban' ? 'Pull work through columns with WIP limits.' : 'See work move across status columns.', 'bi-kanban', 'Open board'],
  ];
  if (project.type === 'scrum') overviewLinks.push(['Sprint planning', `#/projects/${encodeURIComponent(project.id)}/planning`, 'Groom the backlog, estimate and commit to a sprint goal.', 'bi-calendar2-range', 'Plan sprints']);
  overviewLinks.push(['Ceremonies', `#/projects/${encodeURIComponent(project.id)}/ceremonies`, (project.ceremonies || []).length ? `Facilitate: ${(project.ceremonies || []).join(', ').replace(/_/g, ' ')}.` : 'Run methodology-specific ceremonies.', 'bi-easel', 'Open ceremonies']);
  overviewLinks.push(['Daily standup', `#/projects/${encodeURIComponent(project.id)}/standup`, 'Prepare private notes and run the live round.', 'bi-people', 'Open standup']);
  overviewLinks.push(['Ceremony records', `#/projects/${encodeURIComponent(project.id)}/ceremonies/records`, 'Read, print or export completed ceremony artifacts.', 'bi-archive', 'View records']);
  if (project.capabilities?.roadmap) overviewLinks.push(['Roadmap', `#/roadmap?projectId=${encodeURIComponent(project.id)}`, 'Track epic outcomes and delivery dates.', 'bi-signpost-split', 'View roadmap']);
  if (project.governanceFramework === 'prince2') overviewLinks.push(['PRINCE2 governance', `#/projects/${encodeURIComponent(project.id)}/prince2`, 'Tailoring, roles, tolerances, management products, registers and board decisions.', 'bi-shield-check', 'Open governance']);

  renderProjectSidebar(shell, project, 'overview', { sprint: active ? { id: active.id, name: active.name } : null, recordCount: project.ceremonyRecordCount ?? null });
  shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'overview')}
    ${project.archived ? renderAlert({ tone: "secondary", icon: "bi-archive", contentHtml: "This project is archived and read-only. Restore it to create or move work." }) : ''}
    <div class="tt-pm-stat-grid mb-4">
      ${renderStatCard({ label: 'Work items', value: stats.total ?? 0, hint: `${stats.done ?? 0} done - ${stats.inProgress ?? 0} in progress`, tone: 'primary', icon: 'bi-list-check' })}
      ${renderStatCard({ label: 'Delivery progress', value: `${stats.progress ?? 0}%`, hint: stats.pointsTotal ? `${stats.pointsDone ?? 0}/${stats.pointsTotal} story points` : 'Based on completed items', tone: 'success', icon: 'bi-graph-up-arrow' })}
      ${renderStatCard({ label: 'Forecast cost', value: formatMoney(forecast.forecastCost, forecast.currency), hint: `${formatHours(forecast.totalHours)} total - ${formatHours(forecast.remainingHours)} remaining`, tone: 'warning', icon: 'bi-cash-coin' })}
      ${renderStatCard({ label: 'Active sprint', value: active ? active.name : 'None', hint: active ? `${active.itemCount ?? 0} items - ${active.doneCount ?? 0} done` : (project.type === 'scrum' ? 'Start a sprint in planning' : 'Sprint cadence not used'), tone: 'primary', icon: 'bi-lightning-charge' })}
    </div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card mb-4" aria-labelledby="overview-method">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="overview-method"><i class="bi bi-diagram-3" aria-hidden="true"></i>Methodology &amp; ceremonies</h2><p class="tt-card-subtitle">${escapeHtml(metaLabel('projectTypes', project.type, project.type || ''))} way of working configured for this project.</p></div></div>
          <div class="tt-card-body">
            <div class="mb-3"><div class="small text-body-secondary mb-1">Ceremonies</div><div class="d-flex flex-wrap gap-2">${ceremonies || '<span class="text-body-secondary">None configured</span>'}</div></div>
            <div class="mb-3"><div class="small text-body-secondary mb-1">Planning techniques</div><div class="d-flex flex-wrap gap-2">${techniques || '<span class="text-body-secondary">—</span>'}</div></div>
            <div class="mb-3"><div class="small text-body-secondary mb-1">Definition of done</div><ul class="small mb-0">${done.map((d) => `<li>${escapeHtml(typeof d === 'string' ? d : d.label || '')}</li>`).join('') || '<li>—</li>'}</ul></div>
            ${active ? `${renderAlert({ tone: "primary", icon: null, className: "mb-0", contentHtml: `<strong>${escapeHtml(active.name)}</strong>${active.goal ? ` - ${escapeHtml(active.goal)}` : ''}<div class="small mt-1">${escapeHtml(formatDate(active.startDate))} to ${escapeHtml(formatDate(active.endDate))} - Capacity ${escapeHtml(String(active.capacityPoints ?? '-'))} pts - Committed ${escapeHtml(String(active.committedPoints ?? 0))} pts</div>` })}` : ''}
          </div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="overview-forecast">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="overview-forecast"><i class="bi bi-calculator" aria-hidden="true"></i>Cost forecast</h2><p class="tt-card-subtitle">Rough order-of-magnitude planning stub, updated from work item estimates.</p></div></div>
          <div class="tt-card-body">
            <dl class="tt-info-list">
              ${detailRow('Total effort', `${escapeHtml(formatHours(forecast.totalHours))} (${escapeHtml(String(forecast.totalHours ?? 0))} h)`)}
              ${detailRow('Completed effort', `${escapeHtml(formatHours(forecast.completedHours))} - ${escapeHtml(formatMoney(forecast.completedCost, forecast.currency))}`)}
              ${detailRow('Remaining effort', `${escapeHtml(formatHours(forecast.remainingHours))} - ${escapeHtml(formatMoney(forecast.remainingCost, forecast.currency))}`)}
              ${detailRow('Blended rate', `${escapeHtml(formatMoney(forecast.hourlyRate, forecast.currency))} / hour - ${escapeHtml(String(forecast.pointsToHours ?? 4))} h per story point`)}
              ${detailRow('Cost currency', escapeHtml(project.effectiveCurrency || project.currency || forecast.currency || 'EUR'))}
              ${detailRow('Total forecast', `<strong>${escapeHtml(formatMoney(forecast.forecastCost, forecast.currency))}</strong>${forecast.unestimatedItems ? ` <span class="text-warning-emphasis small">· ${escapeHtml(String(forecast.unestimatedItems))} unestimated item(s)</span>` : ''}`)}
            </dl>
            <p class="small text-body-secondary mb-0 mt-2">${escapeHtml(t('projects.forecast.method'))}</p>
          </div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="overview-insights">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="overview-insights"><i class="bi bi-graph-up" aria-hidden="true"></i>Delivery insights &amp; projections</h2><p class="tt-card-subtitle">Historical burn-up, velocity trend and forward time/cost ranges from persisted delivery snapshots.</p></div>${renderChip({ dataAttrs: {"data-insights-mode": ""}, contentHtml: `Loading...` })}</div>
          <div class="tt-card-body" data-insights-body><div class="small text-body-secondary">Loading delivery charts...</div></div>
        </section>
        <section class="tt-card" aria-labelledby="overview-delivery">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="overview-delivery"><i class="bi bi-compass" aria-hidden="true"></i>Delivery views</h2><p class="tt-card-subtitle">Jump into the board, backlog, ceremonies or roadmap.</p></div></div>
          <div class="tt-card-body">
            <div class="row g-3">${overviewLinks.map(([label, href, desc, iconName, cta]) => `<div class="col-md-6"><a class="tt-pm-view-card" href="${href}"><span class="tt-pm-view-icon"><i class="bi ${iconName}" aria-hidden="true"></i></span><span><strong class="d-block">${escapeHtml(label)}</strong><span class="small text-body-secondary d-block">${escapeHtml(desc)}</span><span class="small text-primary">${escapeHtml(cta)} <i class="bi bi-arrow-right" aria-hidden="true"></i></span></span></a></div>`).join('')}</div>
          </div>
        </section>
        <section class="tt-card mt-4" aria-labelledby="overview-why">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="overview-why"><i class="bi bi-link-45deg" aria-hidden="true"></i>Why this work exists</h2><p class="tt-card-subtitle">Incidents and problems pointing at this project (one-way pointers from Tiny Tickets).</p></div></div>
          <div class="tt-card-body">
            <div class="small text-body-secondary mb-1">Linked incidents</div>
            ${(project.linkedIncidents || []).length ? `<div class="mb-3">${project.linkedIncidents.map((inc) => `<div class="d-flex flex-wrap justify-content-between gap-2 py-2 border-bottom"><div><a class="tt-ticket-number me-2" href="#/tickets/${encodeURIComponent(inc.id)}">${escapeHtml(inc.number)}</a><a class="fw-semibold" href="#/tickets/${encodeURIComponent(inc.id)}">${escapeHtml(inc.title)}</a></div><span class="small text-body-secondary">${escapeHtml(String(inc.status || '').replace(/_/g, ' '))}</span></div>`).join('')}</div>` : '<div class="small text-body-secondary mb-3">No incidents reference this project yet.</div>'}
            <div class="small text-body-secondary mb-1">Linked problems</div>
            ${(project.linkedProblems || []).length ? `<div>${project.linkedProblems.map((prb) => `<div class="d-flex flex-wrap justify-content-between gap-2 py-2 border-bottom"><div><a class="tt-ticket-number me-2" href="#/problems/${encodeURIComponent(prb.id)}">${escapeHtml(prb.reference)}</a><a class="fw-semibold" href="#/problems/${encodeURIComponent(prb.id)}">${escapeHtml(prb.title)}</a></div><span class="small text-body-secondary">${escapeHtml(String(prb.status || '').replace(/_/g, ' '))}</span></div>`).join('')}</div>` : '<div class="small text-body-secondary">No problems reference this project yet.</div>'}
          </div>
        </section>
        <section class="tt-card mt-4" aria-labelledby="overview-records">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="overview-records"><i class="bi bi-archive" aria-hidden="true"></i>Recent ceremony records</h2><p class="tt-card-subtitle">Completed planning, standup, review and retrospective artifacts.</p></div><div><a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(project.id)}/ceremonies/records"><i class="bi bi-archive me-1" aria-hidden="true"></i>All records${project.ceremonyRecordCount ? ` (${escapeHtml(String(project.ceremonyRecordCount))})` : ''}</a></div></div>
          <div class="tt-card-body">
            ${(project.recentCeremonyRecords || []).length ? (project.recentCeremonyRecords || []).map((rec) => `<div class="d-flex flex-wrap justify-content-between gap-2 py-2 border-bottom"><div><a class="fw-semibold" href="#/projects/${encodeURIComponent(project.id)}/ceremonies/records?recordId=${encodeURIComponent(rec.id)}">${escapeHtml(ceremonyLabel(rec.ceremonyId, rec.ceremonyId))}</a><div class="small text-body-secondary">${escapeHtml(formatDate(rec.completedAt))} - ${escapeHtml(String(rec.actionCount || 0))} action(s) - ${escapeHtml(String(rec.decisionCount || 0))} decision(s)</div></div>${badge('Recorded', 'success', 'bi-archive')}</div>`).join('') : '<div class="small text-body-secondary">No completed ceremonies yet. Complete a ceremony panel to create a read-only record.</div>'}
          </div>
        </section>
      </div>
      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="overview-details">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="overview-details"><i class="bi bi-info-circle" aria-hidden="true"></i>Project details</h2></div></div>
          <div class="tt-card-body">
            <dl class="tt-info-list">
              ${detailRow('Key', `<span class="tt-mono">${escapeHtml(project.key)}</span>`)}
              ${detailRow('Methodology', `${projectTypeBadge(project)}`)}
              ${detailRow('Lead', project.leadName ? escapeHtml(project.leadName) : 'Unassigned')}
              ${detailRow('Start', escapeHtml(formatDate(project.startDate)))}
              ${detailRow('Target', escapeHtml(formatDate(project.targetDate)))}
              ${project.type === 'scrum' ? detailRow('Sprint length', `${escapeHtml(String(project.sprintLengthDays ?? 10))} days`) : ''}
              ${project.type === 'waterfall' ? detailRow('Current phase', escapeHtml(project.currentPhase ? metaLabel('waterfallPhases', project.currentPhase, project.currentPhase) : 'Not set')) : ''}
              ${project.type === 'kanban' ? detailRow('WIP limits', wip) : ''}
              ${detailRow('Team', members || '—')}
            </dl>
            ${progressBarHtml(stats.progress ?? 0, 'success', 'Delivery progress')}
          </div>
        </section>
        ${project.type === 'waterfall' ? `<section class="tt-card"><div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-water" aria-hidden="true"></i>Waterfall phases</h2></div><div class="tt-card-body"><ol class="tt-pm-phase-list">${(project.phases || []).map((phase) => `<li class="${phase.id === project.currentPhase ? 'active' : ''}"><strong>${escapeHtml(phase.label)}</strong><span class="small text-body-secondary d-block">${escapeHtml(phase.description || '')}</span></li>`).join('')}</ol></div></section>` : ''}
      </div>
    </div>`;


  const insightsState = { from: isoDay(-30), to: isoDay(0), interval: 'day' };
  async function loadProjectInsights() {
    const host = shell.contentEl.querySelector('[data-insights-body]');
    const modeChip = shell.contentEl.querySelector('[data-insights-mode]');
    if (!host) return;
    host.innerHTML = '<div class="small text-body-secondary" data-insights-loading>Loading delivery charts...</div>';
    try {
      const data = await dataSource.getProjectForecastSeries(project.id, { ...insightsState });
      if (!navCtx.isCurrent()) return;
      if (data.range) {
        insightsState.from = data.range.from || insightsState.from;
        insightsState.to = data.range.to || insightsState.to;
        insightsState.interval = data.range.interval || insightsState.interval;
      }
      if (modeChip) modeChip.textContent = data.historyMode === 'snapshots' ? 'Snapshot history' : 'Derived fallback';
      host.innerHTML = projectInsightsBodyHtml(data);
      const form = host.querySelector('[data-insights-form]');
      if (form) {
        form.addEventListener('submit', (event) => {
          event.preventDefault();
          insightsState.from = form.querySelector('[data-insights-from]')?.value || insightsState.from;
          insightsState.to = form.querySelector('[data-insights-to]')?.value || insightsState.to;
          insightsState.interval = form.querySelector('[data-insights-interval]')?.value || 'day';
          loadProjectInsights();
        });
      }
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      if (modeChip) modeChip.textContent = 'Unavailable';
      host.innerHTML = renderAlert({ tone: "secondary", icon: "bi-info-circle", className: "mb-0", contentHtml: `Delivery charts could not be loaded. ${escapeHtml(error.message || 'Try again shortly.')}` });
    }
  }
  loadProjectInsights();

  shell.app.addEventListener('click', async (event) => {
    const btn = event.target.closest('[data-action]');
    if (!btn) return;
    const action = btn.dataset.action;
    try {
      if (action === 'project-access') {
        await openProjectAccessModal(project.id);
        return;
      }
      if (action === 'edit-project') {
        const updated = await openFormModal({
          title: `Edit ${project.key}`,
          formName: 'project',
          values: projectFormValues(project),
          submitLabel: 'Save project',
          onSubmit: (values) => dataSource.updateProject(project.id, values),
        });
        if (updated) { toast('Project updated.', { type: 'success', title: 'Saved' }); location.reload(); }
        return;
      }
      if (action === 'new-item') {
        const created = await openFormModal({
          title: `New work item in ${project.key}`,
          formName: 'work_item',
          values: { type: 'story', status: project.allowedStatuses?.[0] || 'backlog', priority: 'medium' },
          submitLabel: 'Create work item',
          onSubmit: (values) => dataSource.createWorkItem(project.id, values),
        });
        if (created && created.id) {
          toast(`${created.reference} created.`, { type: 'success', title: 'Work item created' });
          window.location.hash = `#/work-items/${encodeURIComponent(created.id)}`;
        }
        return;
      }
      if (action === 'archive-project') {
        const ok = await confirmDialog({ title: 'Archive project?', message: `${project.name} will become read-only. Work items are kept and can be restored with the project.`, confirmLabel: 'Archive project' });
        if (!ok) return;
        await dataSource.archiveProject(project.id);
        toast('Project archived.', { type: 'success' });
        location.reload();
        return;
      }
      if (action === 'restore-project') {
        await dataSource.restoreProject(project.id);
        toast('Project restored.', { type: 'success' });
        location.reload();
      }
    } catch (error) {
      toast(error.message || 'Action failed.', { type: 'danger', title: 'Project action' });
    }
  });
}
