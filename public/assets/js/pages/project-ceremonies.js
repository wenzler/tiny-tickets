/**
 * Methodology-driven ceremony facilitation panel. Designed for a single
 * facilitator on a shared screen: facilitator asks, the team answers, and the
 * facilitator advances configurable steps while notes, checklists, votes,
 * decisions, action items and refined work items are persisted. Completed
 * sessions become immutable ceremony records shown read-only on the records page.
 */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import {
  projectHeaderHtml, emptyBlock, workItemStatusBadge, formatDate,
} from '../ui/project-widgets.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';

function formatClock(seconds) {
  const s = Math.max(0, Math.round(Number(seconds) || 0));
  return `${String(Math.floor(s / 60)).padStart(2, '0')}:${String(s % 60).padStart(2, '0')}`;
}

function kindBadge(kind) {
  const map = {
    discussion: ['Discussion', 'info', 'bi-chat-dots'],
    notes: ['Notes', 'secondary', 'bi-journal-text'],
    checklist: ['Checklist', 'primary', 'bi-list-check'],
    vote: ['Vote', 'warning', 'bi-hand-thumbs-up'],
    estimate: ['Refine & estimate', 'success', 'bi-diamond'],
    decision: ['Decision', 'primary', 'bi-signpost-split'],
  };
  const [label, color, icon] = map[kind] || [kind || 'Step', 'secondary', 'bi-circle'];
  return badge(label, color, icon);
}

export async function renderProjectCeremoniesPage(navCtx) {
  const id = navCtx.params.id;
  const query = navCtx.query || {};
  const params = {};
  if (query.ceremonyId) params.ceremonyId = query.ceremonyId;
  if (query.sprintId) params.sprintId = query.sprintId;
  let data;
  try {
    data = await dataSource.getCeremonies(id, params);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: 'Unable to load ceremonies', notFoundLabel: 'Project', backHref: '#/projects', backLabel: 'Back to projects' });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const project = data.project;
  const definition = data.definition || { steps: [] };
  const steps = definition.steps || [];
  const session = data.session || {};
  const stepStates = session.stepStates || {};
  const stepIndex = Math.max(0, Math.min(steps.length - 1, Number(session.currentStepIndex) || 0));
  const currentStep = steps[stepIndex] || null;
  const state = (currentStep && stepStates[currentStep.id]) || {};
  const items = data.items || [];
  const sprints = data.sprints || [];
  const users = data.users || [];
  const canFacilitate = Boolean(data.permissions?.canFacilitate) && !project.archived;
  const isRecord = Boolean(session.isRecord) || session.status === 'completed';
  const canEdit = (data.permissions?.canEdit ?? (canFacilitate && !isRecord)) && !project.archived;
  const canRefine = (data.permissions?.canRefineItems ?? canEdit) && !project.archived;
  const canStartNew = (data.permissions?.canStartNew ?? (canFacilitate && isRecord)) && !project.archived;
  const status = session.status || 'planned';
  const timerSeconds = Number(session.timerSeconds) || 300;
  const selectedSprint = sprints.find((s) => s.id === (data.sprintId || '')) || null;
  const sprintContext = selectedSprint ? { id: selectedSprint.id, name: selectedSprint.name } : null;
  const sprintQuery = data.sprintId ? `&sprintId=${encodeURIComponent(data.sprintId)}` : '';
  const recordsHref = `#/projects/${encodeURIComponent(project.id)}/ceremonies/records${data.sprintId ? `?sprintId=${encodeURIComponent(data.sprintId)}` : ''}`;

  const shell = renderShell({
    path: `/projects/${encodeURIComponent(project.id)}/ceremonies`,
    title: `${project.name} · ${definition.label || 'Ceremonies'}`,
    subtitle: definition.description || 'Facilitate a ceremony step by step on a shared screen.',
    actionsHtml: `<a class="btn btn-outline-secondary" href="${recordsHref}"><i class="bi bi-archive me-1" aria-hidden="true"></i>Ceremony records${typeof data.recordCount === 'number' ? ` (${escapeHtml(String(data.recordCount))})` : ''}</a> <a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(project.id)}/planning"><i class="bi bi-calendar2-range me-1" aria-hidden="true"></i>Sprint planning</a> ${definition.id === 'standup' ? `<a class="btn btn-primary" href="#/projects/${encodeURIComponent(project.id)}/standup"><i class="bi bi-people me-1" aria-hidden="true"></i>Open live standup</a>` : ''}`,
    contentHtml: '',
  });
  renderProjectSidebar(shell, project, 'ceremonies', {
    ceremonyId: definition.id || '',
    sprint: sprintContext,
    recordCount: typeof data.recordCount === 'number' ? data.recordCount : null,
  });

  const definitions = data.definitions || [];
  const definitionTabs = definitions.map((def) => `<a class="tt-ceremony-tab${def.id === definition.id ? ' active' : ''}" href="#/projects/${encodeURIComponent(project.id)}/ceremonies?ceremonyId=${encodeURIComponent(def.id)}${sprintQuery}"><strong>${escapeHtml(def.label)}</strong><span class="small text-body-secondary">${escapeHtml(String(def.stepCount))} steps · ${escapeHtml(String(def.defaultMinutes))} min</span></a>`).join('');

  const stepTabs = steps.map((step, idx) => `<button type="button" class="tt-ceremony-step${idx === stepIndex ? ' active' : ''}${idx < stepIndex ? ' is-done' : ''}" data-ceremony-step="${idx}"${!canEdit ? ' disabled' : ''}>
    <span class="tt-ceremony-step-num">${idx < stepIndex ? '<i class="bi bi-check-lg" aria-hidden="true"></i>' : escapeHtml(String(idx + 1))}</span>
    <span class="min-w-0"><strong class="d-block">${escapeHtml(step.label || step.id)}</strong><span class="small text-body-secondary">${escapeHtml(String(step.kind || 'step').replace(/_/g, ' '))}</span></span>
  </button>`).join('');

  let stepBody = '';
  if (isRecord) {
    stepBody = `<div class="alert alert-success d-flex flex-wrap align-items-start justify-content-between gap-2" role="note" data-ceremony-readonly>
      <div><i class="bi bi-archive me-1" aria-hidden="true"></i><strong>Completed ceremony record.</strong> This session is now an immutable artifact with its steps, notes, decisions and action items preserved.
      <div class="small mt-1">Completed ${escapeHtml(formatDate(session.completedAt))}${session.completedAt ? ` at ${escapeHtml(String(session.completedAt).slice(11, 16))} UTC` : ''}. Start a new session to facilitate another ceremony in this context.</div></div>
      <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-sm btn-outline-success" href="${recordsHref}${session.id ? `${recordsHref.includes('?') ? '&' : '?'}recordId=${encodeURIComponent(session.id)}` : ''}"><i class="bi bi-archive me-1" aria-hidden="true"></i>Open read-only record</a>
        ${canStartNew ? '<button type="button" class="btn btn-sm btn-primary" data-ceremony-action="start"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Start new session</button>' : ''}
      </div>
    </div>
    ${session.summary ? `<div class="tt-ceremony-summary"><div class="small text-body-secondary text-uppercase mb-1">Recorded summary</div><div class="tt-prose">${escapeHtml(session.summary)}</div></div>` : ''}`;
  } else if (currentStep) {
    const notesValue = state.notes || '';
    const kind = currentStep.kind || 'discussion';
    let controls = '';
    if (kind === 'checklist') {
      const checklistItems = currentStep.checklistItems || [];
      const checkedMap = state.checklist || {};
      controls += `<div class="tt-ceremony-checklist mb-3">${checklistItems.map((item) => {
        const raw = checkedMap[item.id];
        const checked = Boolean(raw && (typeof raw === 'object' ? raw.checked : raw));
        return `<label class="tt-ceremony-check"><input class="form-check-input" type="checkbox" data-ceremony-check="${escapeHtml(item.id)}"${checked ? ' checked' : ''}${!canEdit ? ' disabled' : ''}><span>${escapeHtml(item.label || item.id)}</span></label>`;
      }).join('')}</div>`;
    }
    if (kind === 'vote') {
      const scale = Number(currentStep.scale) || 5;
      const options = Array.from({ length: scale + 1 }, (_, n) => n);
      const currentVote = state.vote !== undefined && state.vote !== null && state.vote !== '' ? Number(state.vote) : null;
      controls += `<div class="tt-ceremony-vote mb-3" role="group" aria-label="Record vote">
        <div class="small text-body-secondary mb-1">Team answer / score (0 = not ready, ${escapeHtml(String(scale))} = fully confident)</div>
        <div class="d-flex flex-wrap gap-2">${options.map((n) => `<button type="button" class="btn ${currentVote === n ? 'btn-primary' : 'btn-outline-primary'}" data-ceremony-vote="${n}"${!canEdit ? ' disabled' : ''}>${n}</button>`).join('')}</div>
        <div class="small mt-1 text-body-secondary" data-ceremony-vote-result>${currentVote !== null && Number.isFinite(currentVote) ? `Recorded score: ${escapeHtml(String(currentVote))}` : 'No vote recorded yet.'}</div>
      </div>`;
    }
    controls += `<div class="mb-3">
      <label class="form-label fw-semibold" for="ceremony-notes">${escapeHtml(currentStep.notesLabel || 'Notes and team answers')}</label>
      <textarea class="form-control" id="ceremony-notes" rows="4" maxlength="5000" data-ceremony-notes placeholder="Capture what the team says so the decision is documented."${!canEdit ? ' disabled' : ''}>${escapeHtml(String(notesValue))}</textarea>
    </div>`;
    if (kind === 'decision') {
      controls += `<div class="mb-3"><label class="form-label fw-semibold" for="ceremony-decision">Agreed decision / action</label><textarea class="form-control" id="ceremony-decision" rows="2" maxlength="2000" data-ceremony-decision${!canEdit ? ' disabled' : ''}>${escapeHtml(String(state.decision || ''))}</textarea></div>`;
    }

    let itemsBlock = '';
    if (kind === 'estimate') {
      itemsBlock = `<div class="mt-4"><h3 class="tt-section-title"><i class="bi bi-diamond" aria-hidden="true"></i>Refine one-liners into sprint-ready items</h3>
        ${items.length ? items.map((item, idx) => `<form class="tt-ceremony-refine" data-ceremony-item="${escapeHtml(item.id)}">
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
            <div class="d-flex align-items-center gap-2"><span class="tt-ticket-number">${escapeHtml(item.reference)}</span>${workItemStatusBadge(item)}${item.storyPoints !== null && item.storyPoints !== undefined ? `<span class="tt-chip">${escapeHtml(String(item.storyPoints))} pts</span>` : ''}</div>
            <span class="small text-body-secondary">${item.sprintId ? `Sprint: ${escapeHtml(item.sprintName || 'assigned')}` : 'Backlog'}</span>
          </div>
          <div class="row g-2">
            <div class="col-md-8"><label class="form-label small mb-1" for="refine-title-${idx}">Refined title</label><input class="form-control form-control-sm" id="refine-title-${idx}" name="title" value="${escapeHtml(item.title || '')}" maxlength="200"${!canRefine ? ' disabled' : ''}></div>
            <div class="col-md-4"><label class="form-label small mb-1" for="refine-points-${idx}">Agreed points</label><input class="form-control form-control-sm" id="refine-points-${idx}" name="storyPoints" type="number" min="0" max="100" step="1" value="${item.storyPoints ?? ''}"${!canRefine ? ' disabled' : ''}></div>
            <div class="col-12"><label class="form-label small mb-1" for="refine-desc-${idx}">One-liner / description</label><textarea class="form-control form-control-sm" id="refine-desc-${idx}" name="description" rows="2" maxlength="10000"${!canRefine ? ' disabled' : ''}>${escapeHtml(item.description || '')}</textarea></div>
            <div class="col-12"><label class="form-label small mb-1" for="refine-ac-${idx}">Acceptance criteria</label><textarea class="form-control form-control-sm" id="refine-ac-${idx}" name="acceptanceCriteria" rows="2" maxlength="5000"${!canRefine ? ' disabled' : ''}>${escapeHtml(item.acceptanceCriteria || '')}</textarea></div>
          </div>
          ${canRefine ? `<div class="d-flex justify-content-end mt-2"><button type="submit" class="btn btn-sm btn-success" data-ceremony-commit-item><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Save refined item</button></div>` : ''}
        </form>`).join('') : emptyBlock('bi-inbox', 'No backlog items to refine', 'Add work items to the project backlog first.')}
      </div>`;
    }

    stepBody = `<section class="tt-ceremony-current" data-ceremony-current-step="${escapeHtml(currentStep.id || '')}">
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
        <div><div class="small text-body-secondary text-uppercase">Step ${escapeHtml(String(stepIndex + 1))} of ${escapeHtml(String(steps.length))}</div><h2 class="h3 fw-bold mb-1">${escapeHtml(currentStep.label || currentStep.id)}</h2></div>
        ${kindBadge(kind)}
      </div>
      <p class="tt-ceremony-prompt">${escapeHtml(currentStep.prompt || '')}</p>
      ${controls}
      ${itemsBlock}
      ${canEdit ? `<div class="d-flex flex-wrap gap-2 mt-3">
        <button type="button" class="btn btn-primary" data-ceremony-save-step><i class="bi bi-save me-1" aria-hidden="true"></i>Save step</button>
        <button type="button" class="btn btn-outline-secondary" data-ceremony-action="previous"${stepIndex === 0 ? ' disabled' : ''}><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Previous</button>
        <button type="button" class="btn btn-success" data-ceremony-action="next"><i class="bi bi-arrow-right me-1" aria-hidden="true"></i>${stepIndex >= steps.length - 1 ? 'Finish ceremony' : 'Next step'}</button>
      </div>` : '<div class="alert alert-secondary small mt-3 mb-0" role="note"><i class="bi bi-lock me-1" aria-hidden="true"></i>This ceremony panel is read-only for your role on this project.</div>'}
    </section>`;
  }

  const decisionLog = session.decisionLog || [];
  const actionItems = session.actionItems || [];
  const actionItemsHtml = actionItems.length ? actionItems.map((item) => `<div class="tt-action-row" data-ceremony-action-item="${escapeHtml(item.id || '')}">
      <div class="min-w-0 flex-grow-1"><div class="fw-semibold">${escapeHtml(item.text || '')}</div><div class="small text-body-secondary">${item.ownerName ? `Owner: ${escapeHtml(item.ownerName)}` : 'No owner'}${item.dueDate ? ` · Due ${escapeHtml(formatDate(item.dueDate))}` : ''}${item.reference ? ` · <a href="#/work-items/${encodeURIComponent(item.workItemId || '')}">${escapeHtml(item.reference)}</a>` : ''}</div></div>
      <div class="d-flex flex-wrap gap-1 align-items-center">${item.workItemId ? badge('Work item created', 'success', 'bi-check2-circle') : badge(String(item.status || 'open'), 'secondary', 'bi-hourglass')}${canEdit && !item.workItemId ? `<button type="button" class="btn btn-sm btn-outline-primary" data-ceremony-promote-action="${escapeHtml(item.id || '')}"><i class="bi bi-plus-square me-1" aria-hidden="true"></i>Create work item</button>` : ''}</div>
    </div>`).join('') : '<span class="small text-body-secondary">No action items recorded yet.</span>';
  const actionFormHtml = canEdit ? `<div class="mt-3 tt-action-form">
      <label class="form-label small fw-semibold" for="ceremony-action-text">Add action item</label>
      <input class="form-control form-control-sm mb-2" id="ceremony-action-text" data-ceremony-action-text maxlength="1000" placeholder="What will we do?">
      <div class="row g-2 mb-2">
        <div class="col-7"><select class="form-select form-select-sm" data-ceremony-action-owner aria-label="Action owner"><option value="">Owner…</option>${users.map((u) => `<option value="${escapeHtml(u.id)}">${escapeHtml(u.name)}</option>`).join('')}</select></div>
        <div class="col-5"><input class="form-control form-control-sm" type="date" data-ceremony-action-due aria-label="Action due date"></div>
      </div>
      <button type="button" class="btn btn-sm btn-outline-primary" data-ceremony-add-action><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add action</button>
    </div>` : '';

  const itemsSummary = items.length ? items.map((item) => `<div class="tt-ceremony-item-row">
      <div class="min-w-0 flex-grow-1"><a class="tt-ticket-number" href="#/work-items/${encodeURIComponent(item.id)}">${escapeHtml(item.reference)}</a> <span class="fw-semibold">${escapeHtml(item.title)}</span><div class="small text-body-secondary">${escapeHtml(item.statusLabel || item.status || '')}${item.sprintName ? ` · ${escapeHtml(item.sprintName)}` : ''}</div></div>
      <span class="tt-chip"><i class="bi bi-diamond" aria-hidden="true"></i>${item.storyPoints !== null && item.storyPoints !== undefined ? escapeHtml(String(item.storyPoints)) : '—'} pts</span>
    </div>`).join('') : '<span class="small text-body-secondary">No work items in scope.</span>';

  shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'ceremonies')}
    ${project.archived ? '<div class="alert alert-secondary" role="note"><i class="bi bi-archive me-1" aria-hidden="true"></i>Archived projects are read-only.</div>' : ''}
    <div class="tt-ceremony-tabs" role="tablist" aria-label="Ceremonies">${definitionTabs}</div>
    <div class="tt-filter-bar" role="search" aria-label="Ceremony context">
      <div class="tt-filter">
        <label for="ceremony-sprint">Sprint context</label>
        <select class="form-select" id="ceremony-sprint" data-ceremony-sprint>
          <option value="">No sprint (dated session)</option>
          ${sprints.map((s) => `<option value="${escapeHtml(s.id)}"${s.id === (data.sprintId || '') ? ' selected' : ''}>${escapeHtml(s.name)} · ${escapeHtml(s.status)}</option>`).join('')}
        </select>
      </div>
      <div class="tt-filter tt-filter-grow"><label>Session</label><div class="d-flex flex-wrap gap-2 pt-1">
        ${badge(isRecord ? 'Recorded' : String(status).replace(/_/g, ' '), isRecord ? 'success' : status === 'active' ? 'primary' : 'secondary', isRecord ? 'bi-archive' : 'bi-stars')}
        <span class="tt-chip"><i class="bi bi-clock" aria-hidden="true"></i>${escapeHtml(String(definition.defaultMinutes || 30))} min planned</span>
        <span class="tt-chip"><i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(project.typeLabel || project.type || '')}</span>
        ${selectedSprint ? `<span class="tt-chip"><i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(selectedSprint.name)} · ${escapeHtml(formatDate(selectedSprint.startDate))} – ${escapeHtml(formatDate(selectedSprint.endDate))}</span>` : ''}
      </div></div>
    </div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card tt-ceremony-panel mb-4" aria-labelledby="ceremony-panel-title" data-ceremony-panel>
          <div class="tt-card-head">
            <div><h2 class="tt-card-title" id="ceremony-panel-title"><i class="bi bi-easel" aria-hidden="true"></i>Shared-screen facilitation · ${escapeHtml(definition.label || '')}</h2><p class="tt-card-subtitle">${isRecord ? 'Read-only ceremony record. Start a new session to run this ceremony again.' : 'One facilitator drives the session; the team answers and agrees each step together.'}</p></div>
            <div class="d-flex flex-wrap gap-2">
              ${!isRecord && canEdit ? `<button type="button" class="btn btn-sm btn-primary" data-ceremony-action="start"><i class="bi bi-play-fill me-1" aria-hidden="true"></i>${status === 'planned' ? 'Start' : 'Resume'}</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-ceremony-action="reset"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Reset</button>
              <button type="button" class="btn btn-sm btn-outline-success" data-ceremony-action="complete"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Complete</button>` : ''}
            </div>
          </div>
          <div class="tt-card-body">
            ${!isRecord ? `<div class="tt-ceremony-steps" role="tablist" aria-label="Ceremony steps">${stepTabs}</div>
            <div class="tt-ceremony-timer-row">
              <div class="d-flex align-items-center gap-2"><span class="tt-ceremony-timer" data-ceremony-timer aria-live="polite">${formatClock(timerSeconds)}</span>
                <button type="button" class="btn btn-sm btn-outline-primary" data-ceremony-timer-toggle><i class="bi bi-play-fill me-1" aria-hidden="true"></i>Start timer</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-ceremony-timer-reset><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>Reset</button>
              </div>
              ${canEdit ? `<div class="input-group input-group-sm" style="max-width:210px"><span class="input-group-text">Seconds</span><input class="form-control" type="number" min="15" max="14400" step="15" value="${escapeHtml(String(timerSeconds))}" data-ceremony-timer-seconds aria-label="Ceremony timer seconds"></div>` : ''}
            </div>` : ''}
            ${stepBody || emptyBlock('bi-stars', 'No steps configured', 'Add ceremony steps in config/itsm/projects.json.')}
            ${session.summary && !isRecord ? `<div class="tt-ceremony-summary mt-3"><div class="small text-body-secondary text-uppercase mb-1">Session summary</div><div class="tt-prose">${escapeHtml(session.summary)}</div></div>` : ''}
          </div>
        </section>
        ${canEdit ? `<section class="tt-card mb-4" aria-labelledby="ceremony-complete-title">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="ceremony-complete-title"><i class="bi bi-journal-check" aria-hidden="true"></i>Notes &amp; documentation</h2><p class="tt-card-subtitle">Summarise decisions and outcome before completing the ceremony. Completing freezes this session into a read-only record.</p></div></div>
          <div class="tt-card-body">
            <label class="form-label small fw-semibold" for="ceremony-summary">Summary / documentation</label>
            <textarea class="form-control mb-2" id="ceremony-summary" rows="3" maxlength="10000" data-ceremony-summary placeholder="Outcome, documentation links or notes to keep">${escapeHtml(session.summary || '')}</textarea>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-ceremony-save-summary><i class="bi bi-save me-1" aria-hidden="true"></i>Save summary</button>
          </div>
        </section>` : ''}
      </div>
      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="ceremony-actions-title">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="ceremony-actions-title"><i class="bi bi-check2-square" aria-hidden="true"></i>Action items <span class="tt-chip">${escapeHtml(String(actionItems.length))}</span></h2><p class="tt-card-subtitle">Owned follow-ups preserved on the ceremony record; promote to a work item when ready.</p></div></div>
          <div class="tt-card-body">${actionItemsHtml}${actionFormHtml}</div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="ceremony-items-title">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="ceremony-items-title"><i class="bi bi-list-task" aria-hidden="true"></i>Items in scope <span class="tt-chip">${escapeHtml(String(items.length))}</span></h2><p class="tt-card-subtitle">${selectedSprint ? `Items in ${escapeHtml(selectedSprint.name)}.` : 'Project work items available to the ceremony.'}</p></div></div>
          <div class="tt-card-body">${itemsSummary}</div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="ceremony-decisions-title">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="ceremony-decisions-title"><i class="bi bi-signpost-split" aria-hidden="true"></i>Decision log <span class="tt-chip">${escapeHtml(String(decisionLog.length))}</span></h2><p class="tt-card-subtitle">Persisted decisions and refined items.</p></div></div>
          <div class="tt-card-body">
            ${decisionLog.length ? decisionLog.map((entry) => `<div class="tt-ceremony-decision mb-2"><div class="small text-body-secondary">${entry.type === 'item_refined' ? `Item refined · ${escapeHtml(entry.reference || '')}${entry.storyPoints !== null && entry.storyPoints !== undefined ? ` · ${escapeHtml(String(entry.storyPoints))} pts` : ''}` : entry.type === 'action_promoted' ? `Action promoted · ${escapeHtml(entry.reference || '')}` : `Decision · ${escapeHtml(entry.byName || '')}`}</div><div>${escapeHtml(entry.type === 'item_refined' || entry.type === 'action_promoted' ? (entry.title || '') : (entry.text || ''))}</div></div>`).join('') : '<span class="small text-body-secondary">No decisions recorded yet.</span>'}
            ${canEdit ? `<div class="mt-3"><label class="form-label small fw-semibold" for="ceremony-decision-entry">Add decision</label><div class="input-group input-group-sm"><input class="form-control" id="ceremony-decision-entry" data-ceremony-decision-text placeholder="Agreed decision or note" maxlength="2000"><button type="button" class="btn btn-outline-primary" data-ceremony-add-decision><i class="bi bi-plus-lg" aria-hidden="true"></i></button></div></div>` : ''}
          </div>
        </section>
        <section class="tt-card" aria-labelledby="ceremony-guide-title">
          <div class="tt-card-head"><h2 class="tt-card-title" id="ceremony-guide-title"><i class="bi bi-info-circle" aria-hidden="true"></i>How this panel works</h2></div>
          <div class="tt-card-body small text-body-secondary">
            <p class="mb-2">The facilitator asks each question, lets the team answer, records the outcome and clicks next. Notes, checklists, votes, decisions and action items are saved against this project, ceremony and context.</p>
            <p class="mb-0">Completing a ceremony freezes a record with the definition snapshot; start a new session for another round and review past records in <a href="${recordsHref}">Ceremony records</a>.</p>
          </div>
        </section>
      </div>
    </div>`;

  let timerId = null;
  let remaining = timerSeconds;
  const timerEl = shell.contentEl.querySelector('[data-ceremony-timer]');
  const timerToggle = shell.contentEl.querySelector('[data-ceremony-timer-toggle]');
  const renderTimer = () => { if (timerEl) timerEl.textContent = formatClock(remaining); };
  const stopTimer = () => {
    if (timerId) window.clearInterval(timerId);
    timerId = null;
    if (timerToggle) timerToggle.innerHTML = '<i class="bi bi-play-fill me-1" aria-hidden="true"></i>Start timer';
  };
  const startTimer = () => {
    if (timerId) return;
    if (timerToggle) timerToggle.innerHTML = '<i class="bi bi-pause-fill me-1" aria-hidden="true"></i>Pause timer';
    timerId = window.setInterval(() => {
      remaining = Math.max(0, remaining - 1);
      renderTimer();
      if (remaining === 0) stopTimer();
    }, 1000);
  };
  renderTimer();

  const ceremonyPayload = (extra = {}) => ({
    ceremonyId: definition.id,
    contextId: session.contextId || data.contextId || '',
    sprintId: data.sprintId || '',
    ...extra,
  });

  const runAction = async (extra, successMessage = '') => {
    try {
      await dataSource.ceremonyAction(project.id, definition.id, ceremonyPayload(extra));
      if (successMessage) toast(successMessage, { type: 'success' });
      location.reload();
    } catch (error) {
      toast(error.message || 'Ceremony action failed.', { type: 'danger', title: 'Ceremony' });
    }
  };

  let selectedVote = state.vote !== undefined && state.vote !== null && state.vote !== '' ? Number(state.vote) : null;

  shell.contentEl.addEventListener('change', async (event) => {
    if (event.target.matches('[data-ceremony-sprint]')) {
      const sprintId = event.target.value;
      const next = new URLSearchParams();
      next.set('ceremonyId', definition.id);
      if (sprintId) next.set('sprintId', sprintId);
      window.location.hash = `#/projects/${encodeURIComponent(project.id)}/ceremonies?${next.toString()}`;
      window.dispatchEvent(new (window.HashChangeEvent || window.Event)('hashchange'));
      return;
    }
    if (event.target.matches('[data-ceremony-timer-seconds]') && canEdit) {
      const seconds = Number(event.target.value);
      try {
        await dataSource.ceremonyAction(project.id, definition.id, ceremonyPayload({ action: 'settings', timerSeconds: seconds }));
        remaining = seconds;
        renderTimer();
        toast('Ceremony timer updated.', { type: 'success' });
      } catch (error) { toast(error.message || 'Unable to save timer.', { type: 'danger' }); }
    }
  });

  shell.contentEl.addEventListener('click', async (event) => {
    if (event.target.closest('[data-ceremony-timer-toggle]')) {
      if (timerId) stopTimer(); else startTimer();
      return;
    }
    if (event.target.closest('[data-ceremony-timer-reset]')) {
      stopTimer();
      remaining = timerSeconds;
      renderTimer();
      return;
    }
    const stepBtn = event.target.closest('[data-ceremony-step]');
    if (stepBtn && canEdit) {
      await runAction({ action: 'goTo', index: Number(stepBtn.dataset.ceremonyStep) });
      return;
    }
    const voteBtn = event.target.closest('[data-ceremony-vote]');
    if (voteBtn && canEdit) {
      selectedVote = Number(voteBtn.dataset.ceremonyVote);
      shell.contentEl.querySelectorAll('[data-ceremony-vote]').forEach((btn) => {
        const chosen = Number(btn.dataset.ceremonyVote) === selectedVote;
        btn.classList.toggle('btn-primary', chosen);
        btn.classList.toggle('btn-outline-primary', !chosen);
      });
      const result = shell.contentEl.querySelector('[data-ceremony-vote-result]');
      if (result) result.textContent = `Recorded score: ${selectedVote}`;
      return;
    }
    const actionBtn = event.target.closest('[data-ceremony-action]');
    if (actionBtn) {
      const action = actionBtn.dataset.ceremonyAction;
      const allowed = action === 'start' ? (canEdit || canStartNew) : canEdit;
      if (allowed) await runAction({ action });
      return;
    }
    if (event.target.closest('[data-ceremony-save-step]') && canEdit && currentStep) {
      const host = shell.contentEl;
      const nextState = { notes: host.querySelector('[data-ceremony-notes]')?.value || '' };
      if (currentStep.kind === 'checklist') {
        const checklist = {};
        host.querySelectorAll('[data-ceremony-check]').forEach((box) => { checklist[box.dataset.ceremonyCheck] = Boolean(box.checked); });
        nextState.checklist = checklist;
      }
      if (currentStep.kind === 'vote') {
        nextState.vote = selectedVote === null ? '' : selectedVote;
      }
      if (currentStep.kind === 'decision') {
        nextState.decision = host.querySelector('[data-ceremony-decision]')?.value || '';
      }
      await runAction({ action: 'saveState', stepId: currentStep.id, state: nextState }, 'Step saved.');
      return;
    }
    if (event.target.closest('[data-ceremony-add-decision]') && canEdit) {
      const input = shell.contentEl.querySelector('[data-ceremony-decision-text]');
      const text = input?.value.trim() || '';
      if (!text) { toast('Enter a decision first.', { type: 'warning' }); return; }
      await runAction({ action: 'addDecision', text }, 'Decision recorded.');
      return;
    }
    if (event.target.closest('[data-ceremony-add-action]') && canEdit) {
      const host = shell.contentEl;
      const text = host.querySelector('[data-ceremony-action-text]')?.value.trim() || '';
      if (text.length < 3) { toast('Enter an action of at least 3 characters.', { type: 'warning' }); return; }
      const ownerId = host.querySelector('[data-ceremony-action-owner]')?.value || '';
      const dueDate = host.querySelector('[data-ceremony-action-due]')?.value || '';
      await runAction({ action: 'addActionItem', text, ownerId, dueDate }, 'Action item added.');
      return;
    }
    const promoteBtn = event.target.closest('[data-ceremony-promote-action]');
    if (promoteBtn && canEdit) {
      await runAction({ action: 'promoteActionItem', actionItemId: promoteBtn.dataset.ceremonyPromoteAction }, 'Work item created from action.');
      return;
    }
    if (event.target.closest('[data-ceremony-save-summary]') && canEdit) {
      const summary = shell.contentEl.querySelector('[data-ceremony-summary]')?.value || '';
      await runAction({ action: 'saveSummary', summary }, 'Summary saved.');
    }
  });

  shell.contentEl.addEventListener('submit', async (event) => {
    const form = event.target.closest('[data-ceremony-item]');
    if (!form) return;
    event.preventDefault();
    if (!canRefine) return;
    const itemId = form.dataset.ceremonyItem;
    const fields = {
      action: 'commitItem',
      itemId,
      stepId: currentStep?.id || '',
      title: form.querySelector('[name="title"]')?.value || '',
      description: form.querySelector('[name="description"]')?.value || '',
      acceptanceCriteria: form.querySelector('[name="acceptanceCriteria"]')?.value || '',
    };
    const points = form.querySelector('[name="storyPoints"]')?.value;
    if (points !== '' && points !== undefined) fields.storyPoints = Number(points);
    await runAction(fields, 'Work item refined.');
  });
}
