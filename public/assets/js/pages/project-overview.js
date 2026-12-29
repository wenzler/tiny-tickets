/**
 * Project detail: delivery stats, active sprint, cost forecast, configured
 * methodology, team and quick links into backlog, board, planning and standup.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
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
import { renderStatCard, infoRow as detailRow, renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { metaLabel, ceremonyLabel } from '../ui/meta.js';
import { t } from '../i18n/messages.js';
import { catalogProjectDefinitionOfDone, catalogProjectPlanningTechniques, catalogProjectWaterfallPhases } from '../ui/catalog-labels.js';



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
    if (Math.abs(delta) > 0) markers.push({ index, label: t('pages.projectOverview.markerPoints', { sign: delta > 0 ? '+' : '', points: insightNumber(delta) }) });
  });
  const insufficient = Boolean(data.insufficientHistory || projection.insufficientHistory);
  const target = projection.target || null;
  const targetStatus = target
    ? ({
      on_track: t('pages.projectOverview.targetOnTrack'),
      at_risk: t('pages.projectOverview.targetAtRisk'),
      unknown: t('pages.projectOverview.targetUnknown'),
    }[target.status] || target.status)
    : t('pages.projectOverview.targetNotSet');
  const completionValue = insufficient || !projection.rangeStartDate
    ? t('pages.projectOverview.insufficientHistory')
    : t('pages.projectOverview.dateRange', { start: formatDate(projection.rangeStartDate), end: formatDate(projection.rangeEndDate) });
  const completionHint = insufficient
    ? t('pages.projectOverview.completeSprintHint')
    : t('pages.projectOverview.expectedConfidence', { date: formatDate(projection.expectedCompletionDate), confidence: projection.confidence || 'low' });
  const velocityValue = velocity.averageCompletedPoints === null || velocity.averageCompletedPoints === undefined
    ? t('pages.projectOverview.insufficientHistory')
    : t('pages.projectOverview.pointsPerSprint', { points: insightNumber(velocity.averageCompletedPoints) });
  const trendDescription = velocity.trend === 'up' ? t('pages.projectOverview.trendUp')
    : velocity.trend === 'down' ? t('pages.projectOverview.trendDown')
      : velocity.trend === 'flat' ? t('pages.projectOverview.trendFlat')
        : t('pages.projectOverview.trendInsufficient');
  const rollingAverage = velocity.rollingAveragePoints === null || velocity.rollingAveragePoints === undefined
    ? t('pages.projectOverview.noRollingAverage')
    : t('pages.projectOverview.rollingAverage', { points: insightNumber(velocity.rollingAveragePoints) });
  const velocityHint = t('pages.projectOverview.velocityHint', { average: rollingAverage, trend: trendDescription });
  let targetHint = t('pages.projectOverview.targetHintSet');
  if (target) {
    if (target.status === 'unknown' || !target.expectedCompletionDate) {
      targetHint = t('pages.projectOverview.targetHintInsufficient');
    } else if (target.status === 'on_track') {
      targetHint = t('pages.projectOverview.targetHintOnTrack', {
        completionDate: formatDate(target.expectedCompletionDate),
        bufferDays: target.bufferDays,
        targetDate: formatDate(target.targetDate),
      });
    } else {
      targetHint = t('pages.projectOverview.targetHintLate', {
        completionDate: formatDate(target.expectedCompletionDate),
        days: Math.abs(Number(target.bufferDays) || 0),
        targetDate: formatDate(target.targetDate),
      });
    }
  }
  const costHint = t('pages.projectOverview.costHint', {
    actual: formatMoney(cost.completedCost, cost.currency),
    remaining: formatMoney(cost.remainingForecast, cost.currency),
    unit: cost.unit || 'currency',
  });

  const toolbar = `<form class="tt-chart-toolbar" data-insights-form>
    <div class="tt-filter"><label for="insights-from">${escapeHtml(t('pages.projectOverview.rangeFrom'))}</label><input class="form-control form-control-sm" id="insights-from" type="date" data-insights-from value="${escapeHtml(range.from || '')}"></div>
    <div class="tt-filter"><label for="insights-to">${escapeHtml(t('pages.projectOverview.rangeTo'))}</label><input class="form-control form-control-sm" id="insights-to" type="date" data-insights-to value="${escapeHtml(range.to || '')}"></div>
    <div class="tt-filter"><label for="insights-interval">${escapeHtml(t('pages.projectOverview.rangeInterval'))}</label><select class="form-select form-select-sm" id="insights-interval" data-insights-interval>
      <option value="day"${range.interval === 'week' ? '' : ' selected'}>${escapeHtml(t('pages.projectOverview.intervalDay'))}</option>
      <option value="week"${range.interval === 'week' ? ' selected' : ''}>${escapeHtml(t('pages.projectOverview.intervalWeek'))}</option>
    </select></div>
    <div><button type="submit" class="btn btn-sm btn-outline-primary" data-insights-apply><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.applyRange'))}</button></div>
  </form>`;

  const insufficientMessage = projection.basis === 'no_history'
    ? t('pages.projectOverview.insufficientNoHistory')
    : projection.basis === 'all_remaining_work_completed'
      ? t('pages.projectOverview.insufficientAllCompleted')
      : t('pages.projectOverview.insufficientNotEnough');
  const insufficientAlert = insufficient
    ? renderAlert({ tone: "warning", icon: "bi-info-circle", dataAttrs: { "data-insights-insufficient": "" }, contentHtml: `${escapeHtml(insufficientMessage)}` })
    : '';

  const burnupHtml = lineChartHtml({
    chartId: 'project-burnup',
    title: t('pages.projectOverview.chartBurnupTitle'),
    description: t('pages.projectOverview.burnupDescription', { from: range.from || '', to: range.to || '' }),
    labels,
    markers,
    series: [
      { key: 'total', label: t('pages.projectOverview.seriesTotalScope'), color: 'primary', values: series.map((p) => p.totalPoints) },
      { key: 'completed', label: t('pages.projectOverview.seriesCompleted'), color: 'success', values: series.map((p) => p.completedPoints) },
    ],
    columns: [
      t('pages.projectOverview.colDate'), t('pages.projectOverview.colCompletedPts'), t('pages.projectOverview.colTotalPts'),
      t('pages.projectOverview.colRemainingPts'), t('pages.projectOverview.colCompletedHours'), t('pages.projectOverview.colRemainingHours'),
      t('pages.projectOverview.colScopeChange'), t('pages.projectOverview.colSource'),
    ],
    rows: series.map((p) => [p.date, insightNumber(p.completedPoints), insightNumber(p.totalPoints), insightNumber(p.remainingPoints), insightNumber(p.completedHours), insightNumber(p.remainingHours), insightNumber(p.scopeChangePoints), p.source]),
    ySuffix: t('pages.projectOverview.pointsAxisSuffix'),
    emptyMessage: t('pages.projectOverview.burnupEmpty'),
  });

  const sprintRows = velocity.sprints || [];
  const velocityHtml = barChartHtml({
    chartId: 'project-velocity',
    title: t('pages.projectOverview.chartVelocityTitle'),
    description: t('pages.projectOverview.velocityDescription'),
    labels: sprintRows.map((row) => (String(row.name || '').length > 14 ? `${String(row.name).slice(0, 14)}...` : String(row.name || ''))),
    values: sprintRows.map((row) => row.completedPoints),
    seriesLabel: t('pages.projectOverview.seriesCompletedPoints'),
    color: 'success',
    columns: [
      t('pages.projectOverview.colSprint'), t('pages.projectOverview.colCompletedPts'), t('pages.projectOverview.colCommittedPts'),
      t('pages.projectOverview.colCapacity'), t('pages.projectOverview.colVariance'), t('pages.projectOverview.colCompletedHours'),
      t('pages.projectOverview.colSource'),
    ],
    rows: sprintRows.map((row) => [row.name, insightNumber(row.completedPoints), insightNumber(row.committedPoints), insightNumber(row.capacityPoints), insightNumber(row.variancePoints), insightNumber(row.completedHours), row.source]),
    ySuffix: t('pages.projectOverview.pointsAxisSuffix'),
    emptyMessage: t('pages.projectOverview.velocityEmpty'),
  });

  const costChartHtml = lineChartHtml({
    chartId: 'project-cost-projection',
    title: t('pages.projectOverview.chartCostTitle'),
    description: t('pages.projectOverview.costDescription'),
    labels: costSeries.map((row) => row.date),
    series: [
      { key: 'actual', label: t('pages.projectOverview.seriesActualCost'), color: 'success', values: costSeries.map((row) => (row.kind === 'actual' ? row.actualCost : null)) },
      { key: 'forecast', label: t('pages.projectOverview.seriesForecastCost'), color: 'primary', dashed: true, values: costSeries.map((row) => (row.kind === 'forecast' ? row.forecastCost : null)) },
      { key: 'low', label: t('pages.projectOverview.seriesForecastLow'), color: 'muted', dashed: true, width: 1.5, values: costSeries.map((row) => (row.kind === 'forecast' ? row.forecastCostLow : null)) },
      { key: 'high', label: t('pages.projectOverview.seriesForecastHigh'), color: 'warning', dashed: true, width: 1.5, values: costSeries.map((row) => (row.kind === 'forecast' ? row.forecastCostHigh : null)) },
    ],
    columns: [
      t('pages.projectOverview.colDate'), t('pages.projectOverview.colKind'), t('pages.projectOverview.seriesActualCost'),
      t('pages.projectOverview.seriesForecastCost'), t('pages.projectOverview.seriesForecastLow'), t('pages.projectOverview.seriesForecastHigh'),
      t('pages.projectOverview.colActualHours'),
    ],
    rows: costSeries.map((row) => [
      row.date,
      row.kind,
      row.actualCost === null || row.actualCost === undefined ? '' : formatMoney(row.actualCost, cost.currency),
      row.forecastCost === null || row.forecastCost === undefined ? '' : formatMoney(row.forecastCost, cost.currency),
      row.forecastCostLow === null || row.forecastCostLow === undefined ? '' : formatMoney(row.forecastCostLow, cost.currency),
      row.forecastCostHigh === null || row.forecastCostHigh === undefined ? '' : formatMoney(row.forecastCostHigh, cost.currency),
      insightNumber(row.actualHours),
    ]),
    emptyMessage: t('pages.projectOverview.costEmpty'),
  });

  const sourceLabel = data.historyMode === 'snapshots' ? t('pages.projectOverview.sourceSnapshots') : t('pages.projectOverview.sourceDerived');
  const derivedDaysText = data.derivedDays ? ` - ${t('pages.projectOverview.derivedDays', { days: data.derivedDays })}` : '';
  return `${toolbar}
    ${insufficientAlert}
    <div class="tt-insight-grid">
      ${insightCard(t('pages.projectOverview.cardProjectedCompletion'), completionValue, completionHint)}
      ${insightCard(t('pages.projectOverview.cardVelocity'), velocityValue, velocityHint)}
      ${insightCard(t('pages.projectOverview.cardTargetComparison'), targetStatus, targetHint)}
      ${insightCard(t('pages.projectOverview.cardProjectedCost'), formatMoney(cost.projectedAtCompletion, cost.currency), costHint)}
    </div>
    <div class="tt-insight-chart" data-insight-chart="burnup"><h3 class="tt-chart-heading">${escapeHtml(t('pages.projectOverview.chartBurnupTitle'))}</h3>${burnupHtml}</div>
    <div class="tt-insight-chart mt-4" data-insight-chart="velocity"><h3 class="tt-chart-heading">${escapeHtml(t('pages.projectOverview.headingVelocityTrend'))}</h3>${velocityHtml}</div>
    <div class="tt-insight-chart mt-4" data-insight-chart="cost"><h3 class="tt-chart-heading">${escapeHtml(t('pages.projectOverview.headingCostProjection'))}</h3>${costChartHtml}</div>
    <p class="tt-chart-range-note" data-insights-source>${escapeHtml(sourceLabel)}${escapeHtml(derivedDaysText)}. ${escapeHtml(data.historyMode === 'derived' ? t('pages.projectOverview.derivedSourceNote') : '')}</p>`;
}

export async function renderProjectOverviewPage(navCtx) {
  const reloadPage = () => renderProjectOverviewPage(navCtx);
  const id = navCtx.params.id;
  let project;
  try {
    project = await dataSource.getProject(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: t('pages.projectOverview.unableLoad'), notFoundLabel: t('pages.projectOverview.entity'), backHref: '#/projects', backLabel: t('pages.projectOverview.backToProjects') });
    return;
  }
  if (!navCtx.isCurrent()) return;

  const fallback = { capabilityFallback: ['app:scope_crepe:projects.view', 'app:scope_crepe:projects.work', 'app:scope_crepe:projects.ceremonies', 'app:scope_crepe:projects.manage'] };
  const stats = project.stats || {};
  const forecast = project.forecast || {};
  const methods = project.methodology || {};
  const active = stats.activeSprint;
  const actions = [];
  const canWork = canOperation('project', 'work', project, fallback);
  const canAccess = canOperation('project', 'access_manage', project, fallback);
  const canEditProject = canOperation('project', 'update', project, fallback);
  const canArchive = canOperation('project', 'archive', project, fallback);
  const canRestore = canOperation('project', 'restore', project, fallback);
  if (canWork && !project.archived) actions.push(`<button type="button" class="btn btn-primary" data-action="new-item"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.newWorkItem'))}</button>`);
  if (canAccess && !project.archived) actions.push(`<button type="button" class="btn btn-outline-secondary" data-action="project-access"><i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.access'))}</button>`);
  if (canEditProject && !project.archived) actions.push(`<button type="button" class="btn btn-outline-secondary" data-action="edit-project"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.edit'))}</button>`);
  if (canArchive && !project.archived) actions.push(`<button type="button" class="btn btn-outline-danger" data-action="archive-project"><i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.archive'))}</button>`);
  if (canRestore && project.archived) actions.push(`<button type="button" class="btn btn-outline-success" data-action="restore-project"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.restore'))}</button>`);

  const shell = renderShell({
    path: '/projects',
    title: project.name,
    subtitle: `${project.key} - ${metaLabel('projectTypes', project.type, project.type || '')} - ${metaLabel('projectStatuses', project.status, project.status || '')}`,
    actionsHtml: actions.join(' '),
    contentHtml: '',
  });

  const ceremonies = (project.ceremonies || []).map((c) => badge(String(c).replace(/_/g, ' '), 'info', 'bi-stars')).join(' ');
  const techniques = catalogProjectPlanningTechniques(methods.planningTechniques || []).map((tech) => `${renderChip({ title: tech.description || '', contentHtml: `<i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(tech.label || tech.id)}` })}`).join('');
  const members = (project.members || []).map((m) => `${renderChip({ contentHtml: `<i class="bi bi-person" aria-hidden="true"></i>${escapeHtml(m.name)}` })}`).join('');
  const done = catalogProjectDefinitionOfDone(methods.definitionOfDone || []);
  const wip = project.type === 'kanban' && project.wipLimits && Object.keys(project.wipLimits).length
    ? Object.entries(project.wipLimits).map(([k, v]) => `${renderChip({ contentHtml: `${escapeHtml(k.replace(/_/g, ' '))}: ${escapeHtml(String(v))}` })}`).join('')
    : '-';

  const overviewLinks = [
    [t('pages.projectOverview.linkBacklogLabel'), `#/projects/${encodeURIComponent(project.id)}/backlog`, t('pages.projectOverview.linkBacklogDesc'), 'bi-list-task', t('pages.projectOverview.linkBacklogCta')],
    [t('pages.projectOverview.linkBoardLabel'), `#/projects/${encodeURIComponent(project.id)}/board`, project.type === 'kanban' ? t('pages.projectOverview.linkBoardDescKanban') : t('pages.projectOverview.linkBoardDesc'), 'bi-kanban', t('pages.projectOverview.linkBoardCta')],
  ];
  if (project.type === 'scrum') overviewLinks.push([t('pages.projectOverview.linkPlanningLabel'), `#/projects/${encodeURIComponent(project.id)}/planning`, t('pages.projectOverview.linkPlanningDesc'), 'bi-calendar2-range', t('pages.projectOverview.linkPlanningCta')]);
  overviewLinks.push([t('pages.projectOverview.linkCeremoniesLabel'), `#/projects/${encodeURIComponent(project.id)}/ceremonies`, (project.ceremonies || []).length ? t('pages.projectOverview.linkCeremoniesDescWith', { ceremonies: (project.ceremonies || []).join(', ').replace(/_/g, ' ') }) : t('pages.projectOverview.linkCeremoniesDescEmpty'), 'bi-easel', t('pages.projectOverview.linkCeremoniesCta')]);
  overviewLinks.push([t('pages.projectOverview.linkStandupLabel'), `#/projects/${encodeURIComponent(project.id)}/standup`, t('pages.projectOverview.linkStandupDesc'), 'bi-people', t('pages.projectOverview.linkStandupCta')]);
  overviewLinks.push([t('pages.projectOverview.linkRecordsLabel'), `#/projects/${encodeURIComponent(project.id)}/ceremonies/records`, t('pages.projectOverview.linkRecordsDesc'), 'bi-archive', t('pages.projectOverview.linkRecordsCta')]);
  if (project.capabilities?.roadmap) overviewLinks.push([t('pages.projectOverview.linkRoadmapLabel'), `#/roadmap?projectId=${encodeURIComponent(project.id)}`, t('pages.projectOverview.linkRoadmapDesc'), 'bi-signpost-split', t('pages.projectOverview.linkRoadmapCta')]);
  if (project.governanceFramework === 'prince2') overviewLinks.push([t('pages.projectOverview.linkPrince2Label'), `#/projects/${encodeURIComponent(project.id)}/prince2`, t('pages.projectOverview.linkPrince2Desc'), 'bi-shield-check', t('pages.projectOverview.linkPrince2Cta')]);

  renderProjectSidebar(shell, project, 'overview', { sprint: active ? { id: active.id, name: active.name } : null, recordCount: project.ceremonyRecordCount ?? null });
  shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'overview')}
    ${project.archived ? renderAlert({ tone: "secondary", icon: "bi-archive", contentHtml: escapeHtml(t('pages.projectOverview.archivedBanner')) }) : ''}
    <div class="tt-pm-stat-grid mb-4">
      ${renderStatCard({ label: t('pages.projectOverview.statWorkItems'), value: stats.total ?? 0, hint: t('pages.projectOverview.statWorkItemsHint', { done: stats.done ?? 0, inProgress: stats.inProgress ?? 0 }), tone: 'primary', icon: 'bi-list-check' })}
      ${renderStatCard({ label: t('pages.projectOverview.statDeliveryProgress'), value: `${stats.progress ?? 0}%`, hint: stats.pointsTotal ? t('pages.projectOverview.statPointsHint', { done: stats.pointsDone ?? 0, total: stats.pointsTotal }) : t('pages.projectOverview.statProgressHintEmpty'), tone: 'success', icon: 'bi-graph-up-arrow' })}
      ${renderStatCard({ label: t('pages.projectOverview.statForecastCost'), value: formatMoney(forecast.forecastCost, forecast.currency), hint: t('pages.projectOverview.statForecastCostHint', { total: formatHours(forecast.totalHours), remaining: formatHours(forecast.remainingHours) }), tone: 'warning', icon: 'bi-cash-coin' })}
      ${renderStatCard({ label: t('pages.projectOverview.statActiveSprint'), value: active ? active.name : t('pages.projectOverview.none'), hint: active ? t('pages.projectOverview.statActiveSprintHint', { items: active.itemCount ?? 0, done: active.doneCount ?? 0 }) : (project.type === 'scrum' ? t('pages.projectOverview.statActiveSprintHintScrum') : t('pages.projectOverview.statActiveSprintHintNone')), tone: 'primary', icon: 'bi-lightning-charge' })}
    </div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card mb-4" aria-labelledby="overview-method">
          ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.sectionMethodologyTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectOverview.sectionMethodologySubtitle', { methodology: metaLabel('projectTypes', project.type, project.type || '') })), headingId: "overview-method" })}
          <div class="tt-card-body">
            <div class="mb-3"><div class="small text-body-secondary mb-1">${escapeHtml(t('pages.projectOverview.labelCeremonies'))}</div><div class="d-flex flex-wrap gap-2">${ceremonies || `<span class="text-body-secondary">${escapeHtml(t('pages.projectOverview.noneConfigured'))}</span>`}</div></div>
            <div class="mb-3"><div class="small text-body-secondary mb-1">${escapeHtml(t('pages.projectOverview.labelPlanningTechniques'))}</div><div class="d-flex flex-wrap gap-2">${techniques || '<span class="text-body-secondary">-</span>'}</div></div>
            <div class="mb-3"><div class="small text-body-secondary mb-1">${escapeHtml(t('pages.projectOverview.labelDefinitionOfDone'))}</div><ul class="small mb-0">${done.map((d) => `<li>${escapeHtml(typeof d === 'string' ? d : d.label || '')}</li>`).join('') || '<li>-</li>'}</ul></div>
            ${active ? `${renderAlert({ tone: "primary", icon: null, className: "mb-0", contentHtml: `<strong>${escapeHtml(active.name)}</strong>${active.goal ? ` - ${escapeHtml(active.goal)}` : ''}<div class="small mt-1">${escapeHtml(t('pages.projectOverview.activeSprintMeta', { startDate: formatDate(active.startDate), endDate: formatDate(active.endDate), capacity: active.capacityPoints ?? '-', committed: active.committedPoints ?? 0 }))}</div>` })}` : ''}
          </div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="overview-forecast">
          ${renderCardHead({ titleHtml: `<i class="bi bi-calculator" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.sectionForecastTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectOverview.sectionForecastSubtitle')), headingId: "overview-forecast" })}
          <div class="tt-card-body">
            <dl class="tt-info-list">
              ${detailRow(t('pages.projectOverview.rowTotalEffort'), escapeHtml(t('pages.projectOverview.totalEffortValue', { formatted: formatHours(forecast.totalHours), hours: forecast.totalHours ?? 0 })))}
              ${detailRow(t('pages.projectOverview.rowCompletedEffort'), escapeHtml(t('pages.projectOverview.effortCost', { hours: formatHours(forecast.completedHours), cost: formatMoney(forecast.completedCost, forecast.currency) })))}
              ${detailRow(t('pages.projectOverview.rowRemainingEffort'), escapeHtml(t('pages.projectOverview.effortCost', { hours: formatHours(forecast.remainingHours), cost: formatMoney(forecast.remainingCost, forecast.currency) })))}
              ${detailRow(t('pages.projectOverview.rowBlendedRate'), escapeHtml(t('pages.projectOverview.blendedRateValue', { rate: formatMoney(forecast.hourlyRate, forecast.currency), hours: forecast.pointsToHours ?? 4 })))}
              ${detailRow(t('pages.projectOverview.rowCostCurrency'), escapeHtml(project.effectiveCurrency || project.currency || forecast.currency || 'EUR'))}
              ${detailRow(t('pages.projectOverview.rowTotalForecast'), `<strong>${escapeHtml(formatMoney(forecast.forecastCost, forecast.currency))}</strong>${forecast.unestimatedItems ? ` <span class="text-warning-emphasis small">- ${escapeHtml(t('pages.projectOverview.unestimatedItems', { count: forecast.unestimatedItems }))}</span>` : ''}`)}
            </dl>
            <p class="small text-body-secondary mb-0 mt-2">${escapeHtml(t('projects.forecast.method'))}</p>
          </div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="overview-insights">
          ${renderCardHead({ titleHtml: `<i class="bi bi-graph-up" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.sectionInsightsTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectOverview.sectionInsightsSubtitle')), actionsHtml: `${renderChip({ dataAttrs: {"data-insights-mode": ""}, contentHtml: escapeHtml(t('pages.projectOverview.loadingChip')) })}`, headingId: "overview-insights" })}
          <div class="tt-card-body" data-insights-body><div class="small text-body-secondary">${escapeHtml(t('pages.projectOverview.loadingCharts'))}</div></div>
        </section>
        <section class="tt-card" aria-labelledby="overview-delivery">
          ${renderCardHead({ titleHtml: `<i class="bi bi-compass" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.sectionDeliveryViewsTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectOverview.sectionDeliveryViewsSubtitle')), headingId: "overview-delivery" })}
          <div class="tt-card-body">
            <div class="row g-3">${overviewLinks.map(([label, href, desc, iconName, cta]) => `<div class="col-md-6"><a class="tt-pm-view-card" href="${href}"><span class="tt-pm-view-icon"><i class="bi ${iconName}" aria-hidden="true"></i></span><span><strong class="d-block">${escapeHtml(label)}</strong><span class="small text-body-secondary d-block">${escapeHtml(desc)}</span><span class="small text-primary">${escapeHtml(cta)} <i class="bi bi-arrow-right" aria-hidden="true"></i></span></span></a></div>`).join('')}</div>
          </div>
        </section>
        <section class="tt-card mt-4" aria-labelledby="overview-why">
          ${renderCardHead({ titleHtml: `<i class="bi bi-link-45deg" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.sectionWhyTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectOverview.sectionWhySubtitle')), headingId: "overview-why" })}
          <div class="tt-card-body">
            <div class="small text-body-secondary mb-1">${escapeHtml(t('pages.projectOverview.labelLinkedIncidents'))}</div>
            ${(project.linkedIncidents || []).length ? `<div class="mb-3">${project.linkedIncidents.map((inc) => `<div class="d-flex flex-wrap justify-content-between gap-2 py-2 border-bottom"><div><a class="tt-ticket-number me-2" href="#/tickets/${encodeURIComponent(inc.id)}">${escapeHtml(inc.number)}</a><a class="fw-semibold" href="#/tickets/${encodeURIComponent(inc.id)}">${escapeHtml(inc.title)}</a></div><span class="small text-body-secondary">${escapeHtml(String(inc.status || '').replace(/_/g, ' '))}</span></div>`).join('')}</div>` : `<div class="small text-body-secondary mb-3">${escapeHtml(t('pages.projectOverview.linkedIncidentsEmpty'))}</div>`}
            <div class="small text-body-secondary mb-1">${escapeHtml(t('pages.projectOverview.labelLinkedProblems'))}</div>
            ${(project.linkedProblems || []).length ? `<div>${project.linkedProblems.map((prb) => `<div class="d-flex flex-wrap justify-content-between gap-2 py-2 border-bottom"><div><a class="tt-ticket-number me-2" href="#/problems/${encodeURIComponent(prb.id)}">${escapeHtml(prb.reference)}</a><a class="fw-semibold" href="#/problems/${encodeURIComponent(prb.id)}">${escapeHtml(prb.title)}</a></div><span class="small text-body-secondary">${escapeHtml(String(prb.status || '').replace(/_/g, ' '))}</span></div>`).join('')}</div>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.projectOverview.linkedProblemsEmpty'))}</div>`}
          </div>
        </section>
        <section class="tt-card mt-4" aria-labelledby="overview-records">
          ${renderCardHead({ titleHtml: `<i class="bi bi-archive" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.sectionRecordsTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectOverview.sectionRecordsSubtitle')), actionsHtml: `<div><a class="btn btn-sm btn-outline-secondary" href="#/projects/${encodeURIComponent(project.id)}/ceremonies/records"><i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(project.ceremonyRecordCount ? t('pages.projectOverview.allRecordsWithCount', { count: project.ceremonyRecordCount }) : t('pages.projectOverview.allRecords'))}</a></div>`, headingId: "overview-records" })}
          <div class="tt-card-body">
            ${(project.recentCeremonyRecords || []).length ? (project.recentCeremonyRecords || []).map((rec) => `<div class="d-flex flex-wrap justify-content-between gap-2 py-2 border-bottom"><div><a class="fw-semibold" href="#/projects/${encodeURIComponent(project.id)}/ceremonies/records?recordId=${encodeURIComponent(rec.id)}">${escapeHtml(ceremonyLabel(rec.ceremonyId, rec.ceremonyId))}</a><div class="small text-body-secondary">${escapeHtml(t('pages.projectOverview.recordMeta', { date: formatDate(rec.completedAt), actions: rec.actionCount || 0, decisions: rec.decisionCount || 0 }))}</div></div>${badge(t('pages.projectOverview.recordedBadge'), 'success', 'bi-archive')}</div>`).join('') : `<div class="small text-body-secondary">${escapeHtml(t('pages.projectOverview.recordsEmpty'))}</div>`}
          </div>
        </section>
      </div>
      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="overview-details">
          ${renderCardHead({ titleHtml: `<i class="bi bi-info-circle" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.sectionDetailsTitle'))}`, headingId: "overview-details" })}
          <div class="tt-card-body">
            <dl class="tt-info-list">
              ${detailRow(t('pages.projectOverview.rowKey'), `<span class="tt-mono">${escapeHtml(project.key)}</span>`)}
              ${detailRow(t('pages.projectOverview.rowMethodology'), `${projectTypeBadge(project)}`)}
              ${detailRow(t('pages.projectOverview.rowLead'), project.leadName ? escapeHtml(project.leadName) : escapeHtml(t('pages.projectOverview.unassigned')))}
              ${detailRow(t('pages.projectOverview.rowStart'), escapeHtml(formatDate(project.startDate)))}
              ${detailRow(t('pages.projectOverview.rowTarget'), escapeHtml(formatDate(project.targetDate)))}
              ${project.type === 'scrum' ? detailRow(t('pages.projectOverview.rowSprintLength'), escapeHtml(t('pages.projectOverview.daysCount', { days: project.sprintLengthDays ?? 10 }))) : ''}
              ${project.type === 'waterfall' ? detailRow(t('pages.projectOverview.rowCurrentPhase'), escapeHtml(project.currentPhase ? metaLabel('waterfallPhases', project.currentPhase, project.currentPhase) : t('pages.projectOverview.notSet'))) : ''}
              ${project.type === 'kanban' ? detailRow(t('pages.projectOverview.rowWipLimits'), wip) : ''}
              ${detailRow(t('pages.projectOverview.rowTeam'), members || '-')}
            </dl>
            ${progressBarHtml(stats.progress ?? 0, 'success', t('pages.projectOverview.statDeliveryProgress'))}
          </div>
        </section>
        ${project.type === 'waterfall' ? `<section class="tt-card">${renderCardHead({ titleHtml: `<i class="bi bi-water" aria-hidden="true"></i>${escapeHtml(t('pages.projectOverview.sectionWaterfallPhasesTitle'))}` })}<div class="tt-card-body"><ol class="tt-pm-phase-list">${catalogProjectWaterfallPhases(project.phases || []).map((phase) => `<li class="${phase.id === project.currentPhase ? 'active' : ''}"><strong>${escapeHtml(phase.label)}</strong><span class="small text-body-secondary d-block">${escapeHtml(phase.description || '')}</span></li>`).join('')}</ol></div></section>` : ''}
      </div>
    </div>`;


  const insightsState = { from: isoDay(-30), to: isoDay(0), interval: 'day' };
  async function loadProjectInsights() {
    const host = shell.contentEl.querySelector('[data-insights-body]');
    const modeChip = shell.contentEl.querySelector('[data-insights-mode]');
    if (!host) return;
    host.innerHTML = `<div class="small text-body-secondary" data-insights-loading>${escapeHtml(t('pages.projectOverview.loadingCharts'))}</div>`;
    try {
      const data = await dataSource.getProjectForecastSeries(project.id, { ...insightsState });
      if (!navCtx.isCurrent()) return;
      if (data.range) {
        insightsState.from = data.range.from || insightsState.from;
        insightsState.to = data.range.to || insightsState.to;
        insightsState.interval = data.range.interval || insightsState.interval;
      }
      if (modeChip) modeChip.textContent = data.historyMode === 'snapshots' ? t('pages.projectOverview.modeSnapshotHistory') : t('pages.projectOverview.modeDerivedFallback');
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
      if (modeChip) modeChip.textContent = t('pages.projectOverview.modeUnavailable');
      const reason = error.message || t('pages.projectOverview.tryAgainShortly');
      host.innerHTML = renderAlert({ tone: "secondary", icon: "bi-info-circle", className: "mb-0", contentHtml: escapeHtml(t('pages.projectOverview.chartsLoadFailed', { reason })) });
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
          title: t('pages.projectOverview.editProjectTitle', { key: project.key }),
          formName: 'project',
          values: projectFormValues(project),
          submitLabel: t('pages.projectOverview.saveProject'),
          onSubmit: (values) => dataSource.updateProject(project.id, values),
        });
        if (updated) { toast(t('pages.projectOverview.projectUpdatedToast'), { type: 'success', title: t('pages.projectOverview.savedTitle') }); await reloadPage(); }
        return;
      }
      if (action === 'new-item') {
        const created = await openFormModal({
          title: t('pages.projectOverview.newWorkItemTitle', { key: project.key }),
          formName: 'work_item',
          values: { type: 'story', status: project.allowedStatuses?.[0] || 'backlog', priority: 'medium' },
          submitLabel: t('pages.projectOverview.createWorkItemSubmit'),
          onSubmit: (values) => dataSource.createWorkItem(project.id, values),
        });
        if (created && created.id) {
          toast(t('pages.projectOverview.workItemCreatedToast', { reference: created.reference }), { type: 'success', title: t('pages.projectOverview.workItemCreatedTitle') });
          window.location.hash = `#/work-items/${encodeURIComponent(created.id)}`;
        }
        return;
      }
      if (action === 'archive-project') {
        const ok = await confirmDialog({ title: t('pages.projectOverview.archiveConfirmTitle'), message: t('pages.projectOverview.archiveConfirmMessage', { name: project.name }), confirmLabel: t('pages.projectOverview.archiveConfirmLabel') });
        if (!ok) return;
        await dataSource.archiveProject(project.id);
        toast(t('pages.projectOverview.projectArchivedToast'), { type: 'success' });
        await reloadPage();
        return;
      }
      if (action === 'restore-project') {
        await dataSource.restoreProject(project.id);
        toast(t('pages.projectOverview.projectRestoredToast'), { type: 'success' });
        await reloadPage();
      }
    } catch (error) {
      toast(error.message || t('pages.projectOverview.actionFailed'), { type: 'danger', title: t('pages.projectOverview.projectActionTitle') });
    }
  });
}
