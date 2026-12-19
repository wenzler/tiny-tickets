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
  projectHeaderHtml, workItemRowHtml, progressBarHtml, formatDate, formatHours, emptyBlock,
} from '../ui/project-widgets.js';

function metricCard(label, value, hint, tone, iconName) {
  return `<div class="tt-stat-card tt-stat-${tone}">
    <div class="tt-stat-top"><span class="tt-stat-icon"><i class="bi ${iconName}" aria-hidden="true"></i></span><span class="tt-stat-label">${escapeHtml(label)}</span></div>
    <div class="tt-stat-value">${escapeHtml(String(value))}</div>
    <div class="tt-stat-hint">${escapeHtml(hint)}</div>
  </div>`;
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
    title: `${review.name} · review`,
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
