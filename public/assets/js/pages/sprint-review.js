/**
 * Sprint review: increment metrics, committed vs completed work, review
 * checklist, retrospective prompts, notes and carry-over handling on completion.
 */
import { dataSource } from '../data/index.js';
import { canOperation } from '../core/authorization.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';
import {
  projectHeaderHtml, workItemRowHtml, progressBarHtml, formatDate, formatHours, formatMoney, emptyBlock,
} from '../ui/project-widgets.js';
import { renderDecoration } from '../ui/decoration.js';
import { sprintStatusBadge } from '../ui/decorators/projects.js';
import { lineChartHtml } from '../ui/delivery-charts.js';
import { renderStatCard, renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { t } from '../i18n/messages.js';
import { catalogProjectRetrospectivePrompts, catalogProjectSprintReviewChecklist } from '../ui/catalog-labels.js';

function burndownNumber(value) {
  if (value === null || value === undefined || value === '') return '';
  const n = Number(value);
  if (!Number.isFinite(n)) return '';
  return Number.isInteger(n) ? String(n) : String(Math.round(n * 100) / 100);
}

function burndownCard(label, value, hint = '') {
  return `<div class="tt-insight-card"><div class="tt-insight-label">${escapeHtml(label)}</div><div class="tt-insight-value">${escapeHtml(value)}</div><div class="tt-insight-hint">${escapeHtml(hint)}</div></div>`;
}

function sprintBurndownBodyHtml(data) {
  const range = data.range || {};
  const summary = data.summary || {};
  const cost = data.cost || {};
  const series = data.series || [];
  const labels = series.map((p) => p.date);
  const dateIndex = new Map(labels.map((date, index) => [date, index]));
  const markers = (data.scopeChanges || []).map((change) => ({
    index: dateIndex.get(change.date),
    label: t('pages.sprintReview.pointsValue', { points: `${Number(change.pointsDelta) > 0 ? '+' : ''}${burndownNumber(change.pointsDelta)}` }),
  })).filter((marker) => Number.isInteger(marker.index));
  const insufficient = Boolean(data.insufficientHistory);
  const toolbar = `<form class="tt-chart-toolbar" data-burndown-form>
    <div class="tt-filter"><label for="burndown-from">${escapeHtml(t('pages.sprintReview.fromLabel'))}</label><input class="form-control form-control-sm" id="burndown-from" type="date" data-burndown-from value="${escapeHtml(range.from || '')}"></div>
    <div class="tt-filter"><label for="burndown-to">${escapeHtml(t('pages.sprintReview.toLabel'))}</label><input class="form-control form-control-sm" id="burndown-to" type="date" data-burndown-to value="${escapeHtml(range.to || '')}"></div>
    <div class="tt-filter"><label for="burndown-interval">${escapeHtml(t('pages.sprintReview.intervalLabel'))}</label><select class="form-select form-select-sm" id="burndown-interval" data-burndown-interval>
      <option value="day"${range.interval === 'week' ? '' : ' selected'}>${escapeHtml(t('pages.sprintReview.intervalDay'))}</option>
      <option value="week"${range.interval === 'week' ? ' selected' : ''}>${escapeHtml(t('pages.sprintReview.intervalWeek'))}</option>
    </select></div>
    <div><button type="submit" class="btn btn-sm btn-outline-primary" data-burndown-apply><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.applyRange'))}</button></div>
  </form>`;
  const cards = `<div class="tt-insight-grid">
    ${burndownCard(t('pages.sprintReview.remainingScope'), t('pages.sprintReview.pointsValue', { points: burndownNumber(summary.remainingPoints ?? 0) }), t('pages.sprintReview.remainingScopeHint', { completed: burndownNumber(summary.completedPoints ?? 0), total: burndownNumber(summary.totalPoints ?? 0), capacity: burndownNumber(summary.capacityPoints) || t('pages.sprintReview.notSet') }))}
    ${burndownCard(t('pages.sprintReview.remainingEffort'), formatHours(summary.remainingHours ?? 0), t('pages.sprintReview.remainingEffortHint', { completed: formatHours(summary.completedHours ?? 0), total: formatHours(summary.totalHours ?? 0) }))}
    ${burndownCard(t('pages.sprintReview.blockedItems'), String(summary.blockedItemCount ?? 0), t('pages.sprintReview.blockedItemsHint', { added: burndownNumber(summary.scopeAddedPoints ?? 0), removed: burndownNumber(summary.scopeRemovedPoints ?? 0) }))}
    ${burndownCard(t('pages.sprintReview.sprintCost'), formatMoney(cost.projectedAtCompletion, cost.currency), t('pages.sprintReview.sprintCostHint', { actual: formatMoney(cost.completedCost, cost.currency), remaining: formatMoney(cost.remainingForecast, cost.currency) }))}
  </div>`;
  const chartBlock = insufficient
    ? `<div data-burndown-insufficient>${emptyBlock('bi-graph-down-arrow', t('pages.sprintReview.noBurndownHistoryTitle'), t('pages.sprintReview.noBurndownHistoryMessage'))}</div>`
    : lineChartHtml({
      chartId: 'sprint-burndown-chart',
      title: t('pages.sprintReview.burndownTitle'),
      description: t('pages.sprintReview.burndownDescription', { from: range.from || '', to: range.to || '' }),
      labels,
      markers,
      series: [
        { key: 'remaining', label: t('pages.sprintReview.seriesActualRemaining'), color: 'primary', values: series.map((p) => p.remainingPoints) },
        { key: 'ideal', label: t('pages.sprintReview.seriesIdealRemaining'), color: 'muted', dashed: true, values: series.map((p) => p.idealRemainingPoints) },
        { key: 'capacity', label: t('pages.sprintReview.seriesCapacityLine'), color: 'info', dashed: true, width: 1.5, values: series.map((p) => p.capacityRemainingPoints) },
      ],
      columns: [t('catalogue.fields.type.date'), t('pages.sprintReview.colRemainingPts'), t('pages.sprintReview.colIdealRemaining'), t('pages.sprintReview.colCapacityRemaining'), t('pages.sprintReview.colCompletedPts'), t('pages.sprintReview.colTotalPts'), t('pages.sprintReview.colRemainingH'), t('pages.sprintReview.colBlocked'), t('pages.sprintReview.colScopeChange'), t('pages.sprintReview.colSource')],
      rows: series.map((p) => [
        p.date === undefined ? '' : p.date,
        burndownNumber(p.remainingPoints),
        burndownNumber(p.idealRemainingPoints),
        burndownNumber(p.capacityRemainingPoints),
        burndownNumber(p.completedPoints),
        burndownNumber(p.totalPoints),
        burndownNumber(p.remainingHours),
        burndownNumber(p.blockedItemCount),
        burndownNumber(p.scopeChangePoints),
        p.source,
      ]),
      ySuffix: t('pages.sprintReview.pointsSuffix'),
      emptyMessage: t('pages.sprintReview.burndownEmpty'),
    });
  const scopeList = markers.length
    ? `<div class="d-flex flex-wrap gap-2 mt-3" data-burndown-scope-changes>${(data.scopeChanges || []).map((change) => `${renderChip({ contentHtml: `<i class="bi bi-arrow-left-right" aria-hidden="true"></i>${escapeHtml(change.date)}: ${escapeHtml(t('pages.sprintReview.pointsValue', { points: `${Number(change.pointsDelta) > 0 ? '+' : ''}${burndownNumber(change.pointsDelta)}` }))}` })}`).join('')}</div>`
    : '';
  const sourceLabel = data.historyMode === 'snapshots' ? t('pages.sprintReview.sourceSnapshots') : t('pages.sprintReview.sourceDerived');
  return `${toolbar}
    ${cards}
    ${chartBlock}
    ${scopeList}
    <p class="tt-chart-range-note" data-burndown-source>${escapeHtml(sourceLabel)}. ${escapeHtml(data.historyMode === 'derived' ? t('pages.sprintReview.derivedNote') : '')}</p>`;
}

export async function renderSprintReviewPage(navCtx) {
  const reloadPage = () => renderSprintReviewPage(navCtx);
  const id = navCtx.params.id;
  let review;
  try {
    review = await dataSource.getSprintReview(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: t('pages.sprintReview.unableLoad'), notFoundLabel: t('pages.sprintReview.notFoundSprint'), backHref: '#/projects', backLabel: t('pages.sprintReview.backToProjects') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const project = { ...review.project, capabilities: review.project.capabilities || {} };
  const metrics = review.metrics || {};
  const items = review.items || [];
  const checklist = catalogProjectSprintReviewChecklist(review.checklist || []);
  const prompts = catalogProjectRetrospectivePrompts(review.retrospectivePrompts || []);
  const active = review.status === 'active';
  const completed = review.status === 'completed';
  const canManage = canOperation('sprint', 'manage', review, { capabilityFallback: ['app:scope_crepe:projects.ceremonies', 'app:scope_crepe:projects.manage'] });
  const carryoverSprints = review.availableCarryoverSprints || [];
  const shell = renderShell({
    path: '/projects',
    title: t('pages.sprintReview.titleWithName', { name: review.name }),
    subtitle: t('pages.sprintReview.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(review.project.id)}/ceremonies/records?sprintId=${encodeURIComponent(review.id)}"><i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.ceremonyRecords'))}${(review.ceremonyRecords || []).length ? ` (${escapeHtml(String((review.ceremonyRecords || []).length))})` : ''}</a> <a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(review.project.id)}/ceremonies?ceremonyId=retrospective&sprintId=${encodeURIComponent(review.id)}"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.retrospectivePanel'))}</a> <a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(review.project.id)}/ceremonies?ceremonyId=sprint_review&sprintId=${encodeURIComponent(review.id)}"><i class="bi bi-easel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.reviewPanel'))}</a> <a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(review.project.id)}/planning"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.backToPlanning'))}</a>`,
    contentHtml: '',
  });

  const checklistHtml = checklist.map((item, idx) => `<div class="tt-review-check" data-review-item="${escapeHtml(item.id)}">
    <div class="d-flex flex-wrap align-items-start gap-2">
      ${active && canManage
        ? `<input class="form-check-input mt-1" type="checkbox" id="review-check-${idx}" data-review-check="${escapeHtml(item.id)}"${item.checked ? ' checked' : ''}>`
        : `<span class="tt-review-tick ${item.checked ? 'is-done' : ''}"><i class="bi ${item.checked ? 'bi-check-lg' : 'bi-dash'}" aria-hidden="true"></i></span>`}
      <div class="flex-grow-1 min-w-0">
        <label class="form-check-label fw-semibold" for="review-check-${idx}">${escapeHtml(item.label)}</label>
        <div class="small text-body-secondary">${escapeHtml(item.description || '')}</div>
        ${active && canManage
          ? `<textarea class="form-control form-control-sm mt-2" rows="2" data-review-notes="${escapeHtml(item.id)}" placeholder="${escapeHtml(t('pages.sprintReview.reviewCheckNotesPlaceholder'))}">${escapeHtml(item.notes || '')}</textarea>`
          : (item.notes ? `<div class="small mt-1 tt-review-note">${escapeHtml(item.notes)}</div>` : '')}
      </div>
    </div>
  </div>`).join('');

  const formHtml = active && canManage ? `
    <section class="tt-card mb-4" aria-labelledby="review-close-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-clipboard-check" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.completeSprintTitle'))}`, subtitleHtml: escapeHtml(t('pages.sprintReview.completeSprintSubtitle')), headingId: "review-close-title" })}
      <div class="tt-card-body">
        <div class="mb-3">
          <label class="form-label fw-semibold" for="review-notes">${escapeHtml(t('pages.sprintReview.reviewNotesLabel'))}</label>
          <textarea class="form-control" id="review-notes" rows="3" maxlength="5000" data-review-notes-all placeholder="${escapeHtml(t('pages.sprintReview.reviewNotesPlaceholder'))}">${escapeHtml(review.reviewNotes || '')}</textarea>
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold" for="retro-notes">${escapeHtml(t('pages.sprintReview.retroNotesLabel'))}</label>
          <textarea class="form-control" id="retro-notes" rows="3" maxlength="5000" data-review-retro placeholder="${escapeHtml(t('pages.sprintReview.retroNotesPlaceholder'))}">${escapeHtml(review.retrospective || '')}</textarea>
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold" for="carryover-sprint">${escapeHtml(t('pages.sprintReview.carryoverLabel'))}</label>
          <select class="form-select" id="carryover-sprint" data-review-carryover>
            <option value="">${escapeHtml(t('pages.sprintReview.carryoverBacklogOption'))}</option>
            ${carryoverSprints.map((s) => `<option value="${escapeHtml(s.id)}">${escapeHtml(s.name)} (${escapeHtml(formatDate(s.startDate))} - ${escapeHtml(formatDate(s.endDate))})</option>`).join('')}
          </select>
          <div class="form-text">${escapeHtml(t('pages.sprintReview.carryoverHelp'))}</div>
        </div>
        ${renderAlert({ tone: "info", icon: "bi-info-circle", contentHtml: escapeHtml(t('pages.sprintReview.completionFinalAlert')) })}
        <button type="button" class="btn btn-success" data-action="complete-sprint"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.completeSprintButton'))}</button>
      </div>
    </section>` : '';

  renderProjectSidebar(shell, { ...review.project, description: '' }, 'sprint-items', { sprint: { id: review.id, name: review.name } });
  shell.contentEl.innerHTML = `${projectHeaderHtml({ ...review.project, description: '' }, 'planning')}
    <div class="tt-pm-review-head mb-4">
      <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
        <h2 class="h4 fw-bold mb-0">${escapeHtml(review.name)}</h2>
        ${renderDecoration(sprintStatusBadge(review))}
        ${renderChip({ contentHtml: `<i class="bi bi-calendar-event" aria-hidden="true"></i>${escapeHtml(formatDate(review.startDate))} - ${escapeHtml(formatDate(review.endDate))}` })}
        ${renderChip({ contentHtml: `<i class="bi bi-speedometer2" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.statCompletionHint', { points: review.capacityPoints ?? '-' }))}` })}
      </div>
      <p class="text-body-secondary mb-0">${review.goal ? escapeHtml(review.goal) : escapeHtml(t('pages.sprintReview.noSprintGoal'))}</p>
    </div>
    <div class="tt-pm-stat-grid mb-4">
      ${renderStatCard({ label: t('pages.sprintReview.statItems'), value: `${metrics.doneCount ?? 0} / ${metrics.itemCount ?? 0}`, hint: t('pages.sprintReview.statItemsHint'), tone: 'primary', icon: 'bi-list-check' })}
      ${renderStatCard({ label: t('pages.sprintReview.statStoryPoints'), value: `${metrics.completedPoints ?? 0} / ${metrics.committedPoints ?? 0}`, hint: t('pages.sprintReview.statStoryPointsHint'), tone: 'success', icon: 'bi-diamond' })}
      ${renderStatCard({ label: t('pages.sprintReview.statCompletion'), value: `${metrics.completionPercent ?? 0}%`, hint: t('pages.sprintReview.statCompletionHint', { points: metrics.capacityPoints ?? '-' }), tone: (metrics.completionPercent ?? 0) >= 100 ? 'success' : 'warning', icon: 'bi-graph-up-arrow' })}
      ${renderStatCard({ label: t('pages.sprintReview.statChecklist'), value: `${review.checkedCount ?? 0} / ${review.checklistTotal ?? checklist.length}`, hint: t('pages.sprintReview.statChecklistHint'), tone: 'primary', icon: 'bi-clipboard-check' })}
    </div>
    <section class="tt-card mb-4" aria-labelledby="sprint-burndown-title" data-sprint-burndown>
      ${renderCardHead({ titleHtml: `<i class="bi bi-graph-down-arrow" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.burndownTitle'))}`, subtitleHtml: escapeHtml(t('pages.sprintReview.burndownSubtitle')), actionsHtml: `${renderChip({ dataAttrs: {"data-burndown-mode": ""}, contentHtml: escapeHtml(t('pages.sprintReview.loadingEllipsis')) })}`, headingId: "sprint-burndown-title" })}
      <div class="tt-card-body" data-burndown-body><div class="small text-body-secondary">${escapeHtml(t('pages.sprintReview.loadingBurndown'))}</div></div>
    </section>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card mb-4" aria-labelledby="review-items-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-list-task" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.sprintIncrement'))}`, subtitleHtml: escapeHtml(t('pages.sprintReview.sprintIncrementSubtitle', { count: items.length })), headingId: "review-items-title" })}
          <div class="tt-card-body">
            ${progressBarHtml(metrics.completionPercent ?? 0, (metrics.completionPercent ?? 0) >= 100 ? 'success' : 'primary', t('pages.sprintReview.sprintCompletionProgress'))}
            <div class="mt-3">${items.length ? items.map((item) => workItemRowHtml(item, { showProject: false, compact: true })).join('') : emptyBlock('bi-inbox', t('pages.sprintReview.noWorkItemsTitle'), t('pages.sprintReview.noWorkItemsMessage'))}</div>
          </div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="review-checklist-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-clipboard-check" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.reviewChecklistTitle'))}`, subtitleHtml: escapeHtml(t('pages.sprintReview.reviewChecklistSubtitle')), actionsHtml: `${renderChip({ contentHtml: escapeHtml(t('pages.sprintReview.checkedCount', { checked: review.checkedCount ?? 0, total: review.checklistTotal ?? checklist.length })) })}`, headingId: "review-checklist-title" })}
          <div class="tt-card-body">${checklistHtml || emptyBlock('bi-clipboard', t('pages.sprintReview.noChecklistTitle'), t('pages.sprintReview.noChecklistMessage'))}</div>
        </section>
        ${formHtml}
        ${completed ? `<section class="tt-card mb-4" aria-labelledby="review-captured-title">${renderCardHead({ titleHtml: `<i class="bi bi-journal-text" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.capturedReview'))}`, headingId: "review-captured-title" })}<div class="tt-card-body">
          <div class="mb-3"><div class="small text-body-secondary mb-1">${escapeHtml(t('pages.sprintReview.reviewNotesFeedback'))}</div><div class="tt-prose">${review.reviewNotes ? escapeHtml(review.reviewNotes) : `<span class="text-body-secondary">${escapeHtml(t('pages.sprintReview.noReviewNotes'))}</span>`}</div></div>
          <div><div class="small text-body-secondary mb-1">${escapeHtml(t('pages.sprintReview.retrospective'))}</div><div class="tt-prose">${review.retrospective ? escapeHtml(review.retrospective) : `<span class="text-body-secondary">${escapeHtml(t('pages.sprintReview.noRetroNotes'))}</span>`}</div></div>
          <div class="small text-body-secondary mt-3">${escapeHtml(t('pages.sprintReview.completedAtLine', { date: formatDate(review.completedAt), time: review.completedAt ? t('pages.sprintReview.completedTimeSuffix', { time: String(review.completedAt).slice(11, 16) }) : '' }))}</div>
        </div></section>` : ''}
      </div>
      <div class="col-xl-4">
        ${!active && !completed ? renderAlert({ tone: "secondary", icon: "bi-calendar", contentHtml: escapeHtml(t('pages.sprintReview.plannedAlert')) }) : ''}
        ${active && !canManage ? renderAlert({ tone: "secondary", icon: "bi-lock", contentHtml: escapeHtml(t('pages.sprintReview.managePermissionAlert')) }) : ''}
        <section class="tt-card mb-4" aria-labelledby="retro-prompts-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-chat-left-text" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.retroPromptsTitle'))}`, subtitleHtml: escapeHtml(t('pages.sprintReview.retroPromptsSubtitle')), headingId: "retro-prompts-title" })}
          <div class="tt-card-body"><ol class="small ps-3 mb-0">${prompts.map((p) => `<li class="mb-1">${escapeHtml(typeof p === 'string' ? p : p.label || '')}</li>`).join('') || `<li>${escapeHtml(t('pages.sprintReview.retroPromptFallback'))}</li>`}</ol></div>
        </section>
        <section class="tt-card" aria-labelledby="review-details-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-info-circle" aria-hidden="true"></i>${escapeHtml(t('pages.sprintReview.reviewDetailsTitle'))}`, headingId: "review-details-title" })}
          <div class="tt-card-body"><dl class="tt-info-list">
            <div class="tt-info-row"><dt>${escapeHtml(t('pages.sprintReview.detailProject'))}</dt><dd><a href="#/projects/${encodeURIComponent(review.project.id)}">${escapeHtml(review.project.name)}</a></dd></div>
            <div class="tt-info-row"><dt>${escapeHtml(t('pages.sprintReview.detailSprint'))}</dt><dd>${escapeHtml(review.name)}</dd></div>
            <div class="tt-info-row"><dt>${escapeHtml(t('pages.sprintReview.detailDates'))}</dt><dd>${escapeHtml(formatDate(review.startDate))} - ${escapeHtml(formatDate(review.endDate))}</dd></div>
            <div class="tt-info-row"><dt>${escapeHtml(t('pages.sprintReview.detailCapacity'))}</dt><dd>${escapeHtml(t('pages.sprintReview.detailCapacityValue', { hours: formatHours((Number(review.capacityPoints) || 0) * 4), points: review.capacityPoints ?? '-' }))}</dd></div>
            <div class="tt-info-row"><dt>${escapeHtml(t('pages.sprintReview.detailStarted'))}</dt><dd>${escapeHtml(formatDate(review.startedAt))}</dd></div>
            <div class="tt-info-row"><dt>${escapeHtml(t('domain.sprint.status.completed'))}</dt><dd>${escapeHtml(formatDate(review.completedAt))}</dd></div>
          </dl></div>
        </section>
      </div>
    </div>`;

  const burndownState = {};
  async function loadSprintBurndown() {
    const host = shell.contentEl.querySelector('[data-burndown-body]');
    const modeChip = shell.contentEl.querySelector('[data-burndown-mode]');
    if (!host) return;
    host.innerHTML = `<div class="small text-body-secondary" data-burndown-loading>${escapeHtml(t('pages.sprintReview.loadingBurndown'))}</div>`;
    try {
      const data = await dataSource.getSprintBurndown(review.id, { ...burndownState });
      if (!navCtx.isCurrent() || !host.isConnected) return;
      if (data.range) {
        burndownState.from = data.range.from || burndownState.from || '';
        burndownState.to = data.range.to || burndownState.to || '';
        burndownState.interval = data.range.interval || burndownState.interval || 'day';
      }
      if (modeChip) modeChip.textContent = data.historyMode === 'snapshots' ? t('pages.sprintReview.snapshotHistory') : t('pages.sprintReview.derivedFallback');
      host.innerHTML = sprintBurndownBodyHtml(data);
      const form = host.querySelector('[data-burndown-form]');
      if (form) {
        form.addEventListener('submit', (event) => {
          event.preventDefault();
          burndownState.from = form.querySelector('[data-burndown-from]')?.value || burndownState.from || '';
          burndownState.to = form.querySelector('[data-burndown-to]')?.value || burndownState.to || '';
          burndownState.interval = form.querySelector('[data-burndown-interval]')?.value || 'day';
          loadSprintBurndown();
        });
      }
    } catch (error) {
      if (!navCtx.isCurrent() || !host.isConnected) return;
      if (modeChip) modeChip.textContent = t('pages.sprintReview.unavailable');
      host.innerHTML = renderAlert({ tone: "secondary", icon: "bi-info-circle", className: "mb-0", contentHtml: escapeHtml(t('pages.sprintReview.burndownLoadFailed', { message: error.message || t('pages.sprintReview.tryAgainShortly') })) });
    }
  }
  loadSprintBurndown();

  shell.app.addEventListener('click', async (event) => {
    if (!event.target.closest('[data-action="complete-sprint"]')) return;
    const host = shell.contentEl;
    const reviewChecklist = {};
    host.querySelectorAll('[data-review-item]').forEach((row) => {
      const key = row.dataset.reviewItem;
      const check = row.querySelector('[data-review-check]');
      const notes = row.querySelector('[data-review-notes]');
      reviewChecklist[key] = { checked: Boolean(check && check.checked), notes: notes ? notes.value : '' };
    });
    const payload = {
      reviewChecklist,
      reviewNotes: host.querySelector('[data-review-notes-all]')?.value || '',
      retrospective: host.querySelector('[data-review-retro]')?.value || '',
      carryoverSprintId: host.querySelector('[data-review-carryover]')?.value || '',
    };
    const ok = await confirmDialog({
      title: t('pages.sprintReview.completeConfirmTitle'),
      message: t('pages.sprintReview.completeConfirmMessage'),
      confirmLabel: t('pages.sprintReview.completeConfirmLabel'),
      variant: 'success',
      iconName: 'bi-check2-circle',
    });
    if (!ok) return;
    try {
      await dataSource.completeSprint(id, payload);
      toast(t('pages.sprintReview.sprintCompletedToast', { name: review.name }), { type: 'success', title: t('pages.sprintReview.sprintCompletedTitle') });
      await reloadPage();
    } catch (error) { toast(error.message || t('pages.sprintReview.completeFailed'), { type: 'danger', title: t('pages.sprintReview.completionFailedTitle') }); }
  });
}
