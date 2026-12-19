/**
 * Sprint review: increment metrics, committed vs completed work, review
 * checklist, retrospective prompts, notes and carry-over handling on completion.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';
import {
  projectHeaderHtml, workItemRowHtml, progressBarHtml, formatDate, formatHours, formatMoney, emptyBlock,
} from '../ui/project-widgets.js';
import { lineChartHtml } from '../ui/delivery-charts.js';

function metricCard(label, value, hint, tone, iconName) {
  return `<div class="tt-stat-card tt-stat-${tone}">
    <div class="tt-stat-top"><span class="tt-stat-icon"><i class="bi ${iconName}" aria-hidden="true"></i></span><span class="tt-stat-label">${escapeHtml(label)}</span></div>
    <div class="tt-stat-value">${escapeHtml(String(value))}</div>
    <div class="tt-stat-hint">${escapeHtml(hint)}</div>
  </div>`;
}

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
    label: `${Number(change.pointsDelta) > 0 ? '+' : ''}${burndownNumber(change.pointsDelta)} pts`,
  })).filter((marker) => Number.isInteger(marker.index));
  const insufficient = Boolean(data.insufficientHistory);
  const toolbar = `<form class="tt-chart-toolbar" data-burndown-form>
    <div class="tt-filter"><label for="burndown-from">From</label><input class="form-control form-control-sm" id="burndown-from" type="date" data-burndown-from value="${escapeHtml(range.from || '')}"></div>
    <div class="tt-filter"><label for="burndown-to">To</label><input class="form-control form-control-sm" id="burndown-to" type="date" data-burndown-to value="${escapeHtml(range.to || '')}"></div>
    <div class="tt-filter"><label for="burndown-interval">Interval</label><select class="form-select form-select-sm" id="burndown-interval" data-burndown-interval>
      <option value="day"${range.interval === 'week' ? '' : ' selected'}>Day</option>
      <option value="week"${range.interval === 'week' ? ' selected' : ''}>Week</option>
    </select></div>
    <div><button type="submit" class="btn btn-sm btn-outline-primary" data-burndown-apply><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Apply range</button></div>
  </form>`;
  const cards = `<div class="tt-insight-grid">
    ${burndownCard('Remaining scope', `${burndownNumber(summary.remainingPoints ?? 0)} pts`, `Completed ${burndownNumber(summary.completedPoints ?? 0)} / ${burndownNumber(summary.totalPoints ?? 0)} pts - capacity ${burndownNumber(summary.capacityPoints) || 'not set'}`)}
    ${burndownCard('Remaining effort', formatHours(summary.remainingHours ?? 0), `Completed ${formatHours(summary.completedHours ?? 0)} of ${formatHours(summary.totalHours ?? 0)}`)}
    ${burndownCard('Blocked items', String(summary.blockedItemCount ?? 0), `Scope added ${burndownNumber(summary.scopeAddedPoints ?? 0)} pts - removed ${burndownNumber(summary.scopeRemovedPoints ?? 0)} pts`)}
    ${burndownCard('Sprint cost', formatMoney(cost.projectedAtCompletion, cost.currency), `Actual ${formatMoney(cost.completedCost, cost.currency)} - remaining ${formatMoney(cost.remainingForecast, cost.currency)}`)}
  </div>`;
  const chartBlock = insufficient
    ? `<div data-burndown-insufficient>${emptyBlock('bi-graph-down-arrow', 'No sprint burndown history yet', data.message || 'Plan work into the sprint or start it to record progress.')}</div>`
    : lineChartHtml({
      chartId: 'sprint-burndown-chart',
      title: 'Sprint burndown',
      description: `Actual remaining points against ideal and capacity lines from ${range.from || ''} to ${range.to || ''}.`,
      labels,
      markers,
      series: [
        { key: 'remaining', label: 'Actual remaining (pts)', color: 'primary', values: series.map((p) => p.remainingPoints) },
        { key: 'ideal', label: 'Ideal remaining (pts)', color: 'muted', dashed: true, values: series.map((p) => p.idealRemainingPoints) },
        { key: 'capacity', label: 'Capacity line (pts)', color: 'info', dashed: true, width: 1.5, values: series.map((p) => p.capacityRemainingPoints) },
      ],
      columns: ['Date', 'Remaining pts', 'Ideal remaining', 'Capacity remaining', 'Completed pts', 'Total pts', 'Remaining h', 'Blocked', 'Scope change', 'Source'],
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
      ySuffix: ' pts',
      emptyMessage: 'No sprint burndown data is available for this date range.',
    });
  const scopeList = markers.length
    ? `<div class="d-flex flex-wrap gap-2 mt-3" data-burndown-scope-changes>${(data.scopeChanges || []).map((change) => `<span class="tt-chip"><i class="bi bi-arrow-left-right" aria-hidden="true"></i>${escapeHtml(change.date)}: ${escapeHtml(`${Number(change.pointsDelta) > 0 ? '+' : ''}${burndownNumber(change.pointsDelta)} pts`)}</span>`).join('')}</div>`
    : '';
  const sourceLabel = data.historyMode === 'snapshots' ? 'Persisted daily snapshots' : 'Derived fallback from work item dates';
  return `${toolbar}
    ${cards}
    ${chartBlock}
    ${scopeList}
    <p class="tt-chart-range-note" data-burndown-source>${escapeHtml(sourceLabel)}. ${escapeHtml(data.fallbackNote || '')}</p>`;
}

export async function renderSprintReviewPage(navCtx) {
  const id = navCtx.params.id;
  let review;
  try {
    review = await dataSource.getSprintReview(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: 'Unable to load sprint review', notFoundLabel: 'Sprint', backHref: '#/projects', backLabel: 'Back to projects' });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const project = { ...review.project, capabilities: review.project.capabilities || {} };
  const metrics = review.metrics || {};
  const items = review.items || [];
  const checklist = review.checklist || [];
  const prompts = review.retrospectivePrompts || [];
  const active = review.status === 'active';
  const completed = review.status === 'completed';
  const canManage = Boolean(review.permissions?.canManage);
  const carryoverSprints = review.availableCarryoverSprints || [];
  const shell = renderShell({
    path: '/projects',
    title: `${review.name} - review`,
    subtitle: 'Inspect the increment, gather feedback and close out the sprint.',
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(review.project.id)}/ceremonies/records?sprintId=${encodeURIComponent(review.id)}"><i class="bi bi-archive me-1" aria-hidden="true"></i>Ceremony records${(review.ceremonyRecords || []).length ? ` (${escapeHtml(String((review.ceremonyRecords || []).length))})` : ''}</a> <a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(review.project.id)}/ceremonies?ceremonyId=retrospective&sprintId=${encodeURIComponent(review.id)}"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Retrospective panel</a> <a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(review.project.id)}/ceremonies?ceremonyId=sprint_review&sprintId=${encodeURIComponent(review.id)}"><i class="bi bi-easel me-1" aria-hidden="true"></i>Review panel</a> <a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(review.project.id)}/planning"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to planning</a>`,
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
          ? `<textarea class="form-control form-control-sm mt-2" rows="2" data-review-notes="${escapeHtml(item.id)}" placeholder="Review notes / evidence">${escapeHtml(item.notes || '')}</textarea>`
          : (item.notes ? `<div class="small mt-1 tt-review-note">${escapeHtml(item.notes)}</div>` : '')}
      </div>
    </div>
  </div>`).join('');

  const formHtml = active && canManage ? `
    <section class="tt-card mb-4" aria-labelledby="review-close-title">
      <div class="tt-card-head"><div><h2 class="tt-card-title" id="review-close-title"><i class="bi bi-clipboard-check" aria-hidden="true"></i>Complete sprint</h2><p class="tt-card-subtitle">Record the review checklist, feedback and retrospective, then choose what happens to unfinished work.</p></div></div>
      <div class="tt-card-body">
        <div class="mb-3">
          <label class="form-label fw-semibold" for="review-notes">Review notes &amp; stakeholder feedback</label>
          <textarea class="form-control" id="review-notes" rows="3" maxlength="5000" data-review-notes-all placeholder="What was demonstrated, accepted, changed or deferred?">${escapeHtml(review.reviewNotes || '')}</textarea>
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold" for="retro-notes">Retrospective notes</label>
          <textarea class="form-control" id="retro-notes" rows="3" maxlength="5000" data-review-retro placeholder="What went well, what slowed us down and what will we try next?">${escapeHtml(review.retrospective || '')}</textarea>
        </div>
        <div class="mb-3">
          <label class="form-label fw-semibold" for="carryover-sprint">Move unfinished items to</label>
          <select class="form-select" id="carryover-sprint" data-review-carryover>
            <option value="">Return unfinished items to the backlog</option>
            ${carryoverSprints.map((s) => `<option value="${escapeHtml(s.id)}">${escapeHtml(s.name)} (${escapeHtml(formatDate(s.startDate))} – ${escapeHtml(formatDate(s.endDate))})</option>`).join('')}
          </select>
          <div class="form-text">Items in a done-status stay completed. Unfinished items are moved when the sprint is completed.</div>
        </div>
        <div class="alert alert-info small" role="note"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Completion is final and locks this sprint's review and retrospective notes.</div>
        <button type="button" class="btn btn-success" data-action="complete-sprint"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Complete sprint</button>
      </div>
    </section>` : '';

  renderProjectSidebar(shell, { ...review.project, description: '' }, 'sprint-items', { sprint: { id: review.id, name: review.name } });
  shell.contentEl.innerHTML = `${projectHeaderHtml({ ...review.project, description: '' }, 'planning')}
    <div class="tt-pm-review-head mb-4">
      <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
        <h2 class="h4 fw-bold mb-0">${escapeHtml(review.name)}</h2>
        ${badge(review.statusLabel || review.status, review.statusColor || 'secondary', review.statusIcon || 'bi-calendar')}
        <span class="tt-chip"><i class="bi bi-calendar-event" aria-hidden="true"></i>${escapeHtml(formatDate(review.startDate))} – ${escapeHtml(formatDate(review.endDate))}</span>
        <span class="tt-chip"><i class="bi bi-speedometer2" aria-hidden="true"></i>Capacity ${escapeHtml(String(review.capacityPoints ?? '—'))} pts</span>
      </div>
      <p class="text-body-secondary mb-0">${review.goal ? escapeHtml(review.goal) : 'No sprint goal was recorded.'}</p>
    </div>
    <div class="tt-pm-stat-grid mb-4">
      ${metricCard('Items', `${metrics.doneCount ?? 0} / ${metrics.itemCount ?? 0}`, 'Completed against committed items', 'primary', 'bi-list-check')}
      ${metricCard('Story points', `${metrics.completedPoints ?? 0} / ${metrics.committedPoints ?? 0}`, 'Completed against committed points', 'success', 'bi-diamond')}
      ${metricCard('Completion', `${metrics.completionPercent ?? 0}%`, `Capacity ${metrics.capacityPoints ?? '—'} pts`, (metrics.completionPercent ?? 0) >= 100 ? 'success' : 'warning', 'bi-graph-up-arrow')}
      ${metricCard('Checklist', `${review.checkedCount ?? 0} / ${review.checklistTotal ?? checklist.length}`, 'Review checklist items checked', 'primary', 'bi-clipboard-check')}
    </div>
    <section class="tt-card mb-4" aria-labelledby="sprint-burndown-title" data-sprint-burndown>
      <div class="tt-card-head"><div><h2 class="tt-card-title" id="sprint-burndown-title"><i class="bi bi-graph-down-arrow" aria-hidden="true"></i>Sprint burndown</h2><p class="tt-card-subtitle">Actual remaining points against ideal and capacity lines with scope-change markers.</p></div><span class="tt-chip" data-burndown-mode>Loading...</span></div>
      <div class="tt-card-body" data-burndown-body><div class="small text-body-secondary">Loading burndown...</div></div>
    </section>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card mb-4" aria-labelledby="review-items-title">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="review-items-title"><i class="bi bi-list-task" aria-hidden="true"></i>Sprint increment</h2><p class="tt-card-subtitle">${escapeHtml(String(items.length))} work item(s) in this sprint.</p></div></div>
          <div class="tt-card-body">
            ${progressBarHtml(metrics.completionPercent ?? 0, (metrics.completionPercent ?? 0) >= 100 ? 'success' : 'primary', 'Sprint completion')}
            <div class="mt-3">${items.length ? items.map((item) => workItemRowHtml(item, { showProject: false, compact: true })).join('') : emptyBlock('bi-inbox', 'No work items in this sprint', 'This sprint had no committed work.')}</div>
          </div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="review-checklist-title">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="review-checklist-title"><i class="bi bi-clipboard-check" aria-hidden="true"></i>Sprint review checklist</h2><p class="tt-card-subtitle">Confirm the review covered the increment and agreed next steps.</p></div><span class="tt-chip">${escapeHtml(String(review.checkedCount ?? 0))} / ${escapeHtml(String(review.checklistTotal ?? checklist.length))} checked</span></div>
          <div class="tt-card-body">${checklistHtml || emptyBlock('bi-clipboard', 'No checklist configured', 'Add checklist items in the project configuration.')}</div>
        </section>
        ${formHtml}
        ${completed ? `<section class="tt-card mb-4" aria-labelledby="review-captured-title"><div class="tt-card-head"><h2 class="tt-card-title" id="review-captured-title"><i class="bi bi-journal-text" aria-hidden="true"></i>Captured review</h2></div><div class="tt-card-body">
          <div class="mb-3"><div class="small text-body-secondary mb-1">Review notes &amp; feedback</div><div class="tt-prose">${review.reviewNotes ? escapeHtml(review.reviewNotes) : '<span class="text-body-secondary">No review notes were recorded.</span>'}</div></div>
          <div><div class="small text-body-secondary mb-1">Retrospective</div><div class="tt-prose">${review.retrospective ? escapeHtml(review.retrospective) : '<span class="text-body-secondary">No retrospective notes were recorded.</span>'}</div></div>
          <div class="small text-body-secondary mt-3">Completed ${escapeHtml(formatDate(review.completedAt))}${review.completedAt ? ` at ${escapeHtml(String(review.completedAt).slice(11, 16))} UTC` : ''}</div>
        </div></section>` : ''}
      </div>
      <div class="col-xl-4">
        ${!active && !completed ? `<div class="alert alert-secondary" role="note"><i class="bi bi-calendar" aria-hidden="true"></i> This sprint is planned. Start it from sprint planning before completing the review.</div>` : ''}
        ${active && !canManage ? `<div class="alert alert-secondary" role="note"><i class="bi bi-lock" aria-hidden="true"></i> Review and completion are available to project coordinators and managers.</div>` : ''}
        <section class="tt-card mb-4" aria-labelledby="retro-prompts-title">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="retro-prompts-title"><i class="bi bi-chat-left-text" aria-hidden="true"></i>Retrospective prompts</h2><p class="tt-card-subtitle">Use these to guide the team conversation.</p></div></div>
          <div class="tt-card-body"><ol class="small ps-3 mb-0">${prompts.map((p) => `<li class="mb-1">${escapeHtml(typeof p === 'string' ? p : p.label || '')}</li>`).join('') || '<li>What went well? What can we improve?</li>'}</ol></div>
        </section>
        <section class="tt-card" aria-labelledby="review-details-title">
          <div class="tt-card-head"><h2 class="tt-card-title" id="review-details-title"><i class="bi bi-info-circle" aria-hidden="true"></i>Review details</h2></div>
          <div class="tt-card-body"><dl class="tt-info-list">
            <div class="tt-info-row"><dt>Project</dt><dd><a href="#/projects/${encodeURIComponent(review.project.id)}">${escapeHtml(review.project.name)}</a></dd></div>
            <div class="tt-info-row"><dt>Sprint</dt><dd>${escapeHtml(review.name)}</dd></div>
            <div class="tt-info-row"><dt>Dates</dt><dd>${escapeHtml(formatDate(review.startDate))} – ${escapeHtml(formatDate(review.endDate))}</dd></div>
            <div class="tt-info-row"><dt>Capacity</dt><dd>${escapeHtml(formatHours((Number(review.capacityPoints) || 0) * 4))} equivalent (${escapeHtml(String(review.capacityPoints ?? '—'))} pts)</dd></div>
            <div class="tt-info-row"><dt>Started</dt><dd>${escapeHtml(formatDate(review.startedAt))}</dd></div>
            <div class="tt-info-row"><dt>Completed</dt><dd>${escapeHtml(formatDate(review.completedAt))}</dd></div>
          </dl></div>
        </section>
      </div>
    </div>`;

  const burndownState = {};
  async function loadSprintBurndown() {
    const host = shell.contentEl.querySelector('[data-burndown-body]');
    const modeChip = shell.contentEl.querySelector('[data-burndown-mode]');
    if (!host) return;
    host.innerHTML = '<div class="small text-body-secondary" data-burndown-loading>Loading burndown...</div>';
    try {
      const data = await dataSource.getSprintBurndown(review.id, { ...burndownState });
      if (!navCtx.isCurrent() || !host.isConnected) return;
      if (data.range) {
        burndownState.from = data.range.from || burndownState.from || '';
        burndownState.to = data.range.to || burndownState.to || '';
        burndownState.interval = data.range.interval || burndownState.interval || 'day';
      }
      if (modeChip) modeChip.textContent = data.historyMode === 'snapshots' ? 'Snapshot history' : 'Derived fallback';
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
      if (modeChip) modeChip.textContent = 'Unavailable';
      host.innerHTML = `<div class="alert alert-secondary mb-0" role="note"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Sprint burndown could not be loaded. ${escapeHtml(error.message || 'Try again shortly.')}</div>`;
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
      title: 'Complete this sprint?',
      message: 'Unfinished items will be moved as selected, and the sprint becomes read-only.',
      confirmLabel: 'Complete sprint',
      variant: 'success',
      iconName: 'bi-check2-circle',
    });
    if (!ok) return;
    try {
      await dataSource.completeSprint(id, payload);
      toast(`${review.name} completed.`, { type: 'success', title: 'Sprint completed' });
      location.reload();
    } catch (error) { toast(error.message || 'Unable to complete sprint.', { type: 'danger', title: 'Completion failed' }); }
  });
}
