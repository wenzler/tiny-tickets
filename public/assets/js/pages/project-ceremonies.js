/**
 * Methodology-driven ceremony facilitation panel. Designed for a single
 * facilitator on a shared screen: facilitator asks, the team answers, and the
 * facilitator advances configurable steps while notes, checklists, votes,
 * decisions, action items and refined work items are persisted. Completed
 * sessions become immutable ceremony records shown read-only on the records page.
 */
import { dataSource } from '../data/index.js';
import { formatClock } from '../ui/formatters.js';
import { renderShell } from '../ui/shell.js';
import { canOperation } from '../core/authorization.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import {
  projectHeaderHtml, emptyBlock, workItemStatusBadge, formatDate,
} from '../ui/project-widgets.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';
import { renderDecoration } from '../ui/decoration.js';
import { ceremonyKindBadge } from '../ui/decorators/projects.js';
import { metaLabel, ceremonyStepNotesLabel } from '../ui/meta.js';
import { renderFilterBar, renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { t } from '../i18n/messages.js';
import { catalogCeremonyDefinition, catalogCeremonyDefinitions } from '../ui/catalog-labels.js';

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
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: t('pages.projectCeremonies.unableLoad'), notFoundLabel: t('pages.projectCeremonies.notFoundProject'), backHref: '#/projects', backLabel: t('pages.projectCeremonies.backToProjects') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const project = data.project;
  const definition = catalogCeremonyDefinition(data.definition || { steps: [] });
  const steps = definition.steps || [];
  const session = data.session || {};
  const stepStates = session.stepStates || {};
  const stepIndex = Math.max(0, Math.min(steps.length - 1, Number(session.currentStepIndex) || 0));
  const currentStep = steps[stepIndex] || null;
  const state = (currentStep && stepStates[currentStep.id]) || {};
  const items = data.items || [];
  const sprints = data.sprints || [];
  const users = data.users || [];
  const isRecord = Boolean(session.isRecord) || session.status === 'completed';
  const ceremonyFallback = { capabilityFallback: ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.view', 'app:scope_crepe:projects.manage'] };
  const hasAccessMap = Boolean(data.access && typeof data.access === 'object' && !Array.isArray(data.access));
  const legacyFacilitate = typeof data.permissions?.canFacilitate === 'boolean' ? data.permissions.canFacilitate : canOperation('ceremony', 'facilitate', data, ceremonyFallback);
  const canFacilitate = (hasAccessMap ? canOperation('ceremony', 'facilitate', data) : legacyFacilitate) && !project.archived;
  const canEdit = (hasAccessMap ? canOperation('ceremony', 'edit', data) : (data.permissions?.canEdit ?? (legacyFacilitate && !isRecord))) && !project.archived;
  const canRefine = (hasAccessMap ? canOperation('ceremony', 'refine_items', data) : (data.permissions?.canRefineItems ?? canEdit)) && !project.archived;
  const canStartNew = (hasAccessMap ? canOperation('ceremony', 'start_new', data) : (data.permissions?.canStartNew ?? (legacyFacilitate && isRecord))) && !project.archived;
  const status = session.status || 'planned';
  const timerSeconds = Number(session.timerSeconds) || 300;
  const selectedSprint = sprints.find((s) => s.id === (data.sprintId || '')) || null;
  const sprintContext = selectedSprint ? { id: selectedSprint.id, name: selectedSprint.name } : null;
  const sprintQuery = data.sprintId ? `&sprintId=${encodeURIComponent(data.sprintId)}` : '';
  const recordsHref = `#/projects/${encodeURIComponent(project.id)}/ceremonies/records${data.sprintId ? `?sprintId=${encodeURIComponent(data.sprintId)}` : ''}`;

  const shell = renderShell({
    path: `/projects/${encodeURIComponent(project.id)}/ceremonies`,
    title: t('pages.projectCeremonies.title', { project: project.name, ceremony: definition.label || t('pages.projectCeremonies.ceremonies') }),
    subtitle: definition.description || t('pages.projectCeremonies.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="${recordsHref}"><i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.ceremonyRecords'))}${typeof data.recordCount === 'number' ? ` (${escapeHtml(String(data.recordCount))})` : ''}</a> <a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(project.id)}/planning"><i class="bi bi-calendar2-range me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.sprintPlanning'))}</a> ${definition.id === 'standup' ? `<a class="btn btn-primary" href="#/projects/${encodeURIComponent(project.id)}/standup"><i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.openLiveStandup'))}</a>` : ''}`,
    contentHtml: '',
  });
  renderProjectSidebar(shell, project, 'ceremonies', {
    ceremonyId: definition.id || '',
    sprint: sprintContext,
    recordCount: typeof data.recordCount === 'number' ? data.recordCount : null,
  });

  const definitions = catalogCeremonyDefinitions(data.definitions || []);
  const definitionTabs = definitions.map((def) => `<a class="tt-ceremony-tab${def.id === definition.id ? ' active' : ''}" href="#/projects/${encodeURIComponent(project.id)}/ceremonies?ceremonyId=${encodeURIComponent(def.id)}${sprintQuery}"><strong>${escapeHtml(def.label)}</strong><span class="small text-body-secondary">${escapeHtml(t('pages.projectCeremonies.stepMeta', { steps: def.stepCount, minutes: def.defaultMinutes }))}</span></a>`).join('');

  const stepTabs = steps.map((step, idx) => `<button type="button" class="tt-ceremony-step${idx === stepIndex ? ' active' : ''}${idx < stepIndex ? ' is-done' : ''}" data-ceremony-step="${idx}"${!canEdit ? ' disabled' : ''}>
    <span class="tt-ceremony-step-num">${idx < stepIndex ? '<i class="bi bi-check-lg" aria-hidden="true"></i>' : escapeHtml(String(idx + 1))}</span>
    <span class="min-w-0"><strong class="d-block">${escapeHtml(step.label || step.id)}</strong><span class="small text-body-secondary">${escapeHtml(String(step.kind || 'step').replace(/_/g, ' '))}</span></span>
  </button>`).join('');

  let stepBody = '';
  if (isRecord) {
    stepBody = `${renderAlert({ tone: "success", icon: null, dataAttrs: {"data-ceremony-readonly": ""}, contentHtml: `<div><i class="bi bi-archive me-1" aria-hidden="true"></i><strong>${escapeHtml(t('pages.projectCeremonies.completedRecordTitle'))}</strong> ${escapeHtml(t('pages.projectCeremonies.completedRecordBody'))}
      <div class="small mt-1">${escapeHtml(t('pages.projectCeremonies.completedRecordMeta', { date: formatDate(session.completedAt), time: session.completedAt ? t('pages.projectCeremonies.completedTimeSuffix', { time: String(session.completedAt).slice(11, 16) }) : '' }))}</div></div>
      <div class="d-flex flex-wrap gap-2">
        <a class="btn btn-sm btn-outline-success" href="${recordsHref}${session.id ? `${recordsHref.includes('?') ? '&' : '?'}recordId=${encodeURIComponent(session.id)}` : ''}"><i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.openReadOnlyRecord'))}</a>
        ${canStartNew ? `<button type="button" class="btn btn-sm btn-primary" data-ceremony-action="start"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.startNewSession'))}</button>` : ''}
      </div>` })}
    ${session.summary ? `<div class="tt-ceremony-summary"><div class="small text-body-secondary text-uppercase mb-1">${escapeHtml(t('pages.projectCeremonies.recordedSummary'))}</div><div class="tt-prose">${escapeHtml(session.summary)}</div></div>` : ''}`;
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
      controls += `<div class="tt-ceremony-vote mb-3" role="group" aria-label="${escapeHtml(t('pages.projectCeremonies.recordVoteAria'))}">
        <div class="small text-body-secondary mb-1">${escapeHtml(t('pages.projectCeremonies.voteScaleHint', { scale }))}</div>
        <div class="d-flex flex-wrap gap-2">${options.map((n) => `<button type="button" class="btn ${currentVote === n ? 'btn-primary' : 'btn-outline-primary'}" data-ceremony-vote="${n}"${!canEdit ? ' disabled' : ''}>${n}</button>`).join('')}</div>
        <div class="small mt-1 text-body-secondary" data-ceremony-vote-result>${currentVote !== null && Number.isFinite(currentVote) ? escapeHtml(t('pages.projectCeremonies.recordedScore', { score: currentVote })) : escapeHtml(t('pages.projectCeremonies.noVoteYet'))}</div>
      </div>`;
    }
    controls += `<div class="mb-3">
      <label class="form-label fw-semibold" for="ceremony-notes">${escapeHtml(ceremonyStepNotesLabel(definition.id, currentStep.id, t('pages.projectCeremonies.notesDefaultLabel')))}</label>
      <textarea class="form-control" id="ceremony-notes" rows="4" maxlength="5000" data-ceremony-notes placeholder="${escapeHtml(t('pages.projectCeremonies.notesPlaceholder'))}"${!canEdit ? ' disabled' : ''}>${escapeHtml(String(notesValue))}</textarea>
    </div>`;
    if (kind === 'decision') {
      controls += `<div class="mb-3"><label class="form-label fw-semibold" for="ceremony-decision">${escapeHtml(t('pages.projectCeremonies.decisionLabel'))}</label><textarea class="form-control" id="ceremony-decision" rows="2" maxlength="2000" data-ceremony-decision${!canEdit ? ' disabled' : ''}>${escapeHtml(String(state.decision || ''))}</textarea></div>`;
    }

    let itemsBlock = '';
    if (kind === 'estimate') {
      itemsBlock = `<div class="mt-4"><h3 class="tt-section-title"><i class="bi bi-diamond" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.refineItemsTitle'))}</h3>
        ${items.length ? items.map((item, idx) => `<form class="tt-ceremony-refine" data-ceremony-item="${escapeHtml(item.id)}">
          <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
            <div class="d-flex align-items-center gap-2"><span class="tt-ticket-number">${escapeHtml(item.reference)}</span>${workItemStatusBadge(item)}${item.storyPoints !== null && item.storyPoints !== undefined ? `${renderChip({ contentHtml: escapeHtml(t('pages.projectCeremonies.pointsShort', { points: item.storyPoints })) })}` : ''}</div>
            <span class="small text-body-secondary">${item.sprintId ? escapeHtml(t('pages.projectCeremonies.sprintContextLabel', { name: item.sprintName || t('pages.projectCeremonies.assignedSprintFallback') })) : escapeHtml(t('domain.workItem.status.backlog'))}</span>
          </div>
          <div class="row g-2">
            <div class="col-md-8"><label class="form-label small mb-1" for="refine-title-${idx}">${escapeHtml(t('pages.projectCeremonies.refinedTitle'))}</label><input class="form-control form-control-sm" id="refine-title-${idx}" name="title" value="${escapeHtml(item.title || '')}" maxlength="200"${!canRefine ? ' disabled' : ''}></div>
            <div class="col-md-4"><label class="form-label small mb-1" for="refine-points-${idx}">${escapeHtml(t('pages.projectCeremonies.agreedPoints'))}</label><input class="form-control form-control-sm" id="refine-points-${idx}" name="storyPoints" type="number" min="0" max="100" step="1" value="${item.storyPoints ?? ''}"${!canRefine ? ' disabled' : ''}></div>
            <div class="col-12"><label class="form-label small mb-1" for="refine-desc-${idx}">${escapeHtml(t('pages.projectCeremonies.oneLinerDescription'))}</label><textarea class="form-control form-control-sm" id="refine-desc-${idx}" name="description" rows="2" maxlength="10000"${!canRefine ? ' disabled' : ''}>${escapeHtml(item.description || '')}</textarea></div>
            <div class="col-12"><label class="form-label small mb-1" for="refine-ac-${idx}">${escapeHtml(t('pages.projectCeremonies.acceptanceCriteria'))}</label><textarea class="form-control form-control-sm" id="refine-ac-${idx}" name="acceptanceCriteria" rows="2" maxlength="5000"${!canRefine ? ' disabled' : ''}>${escapeHtml(item.acceptanceCriteria || '')}</textarea></div>
          </div>
          ${canRefine ? `<div class="d-flex justify-content-end mt-2"><button type="submit" class="btn btn-sm btn-success" data-ceremony-commit-item><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.saveRefinedItem'))}</button></div>` : ''}
        </form>`).join('') : emptyBlock('bi-inbox', t('pages.projectCeremonies.noBacklogItemsTitle'), t('pages.projectCeremonies.noBacklogItemsMessage'))}
      </div>`;
    }

    stepBody = `<section class="tt-ceremony-current" data-ceremony-current-step="${escapeHtml(currentStep.id || '')}">
      <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
        <div><div class="small text-body-secondary text-uppercase">${escapeHtml(t('pages.projectCeremonies.stepOf', { current: stepIndex + 1, total: steps.length }))}</div><h2 class="h3 fw-bold mb-1">${escapeHtml(currentStep.label || currentStep.id)}</h2></div>
        ${renderDecoration(ceremonyKindBadge(kind))}
      </div>
      <p class="tt-ceremony-prompt">${escapeHtml(currentStep.prompt || '')}</p>
      ${controls}
      ${itemsBlock}
      ${canEdit ? `<div class="d-flex flex-wrap gap-2 mt-3">
        <button type="button" class="btn btn-primary" data-ceremony-save-step><i class="bi bi-save me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.saveStep'))}</button>
        <button type="button" class="btn btn-outline-secondary" data-ceremony-action="previous"${stepIndex === 0 ? ' disabled' : ''}><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.i18n.prev'))}</button>
        <button type="button" class="btn btn-success" data-ceremony-action="next"><i class="bi bi-arrow-right me-1" aria-hidden="true"></i>${escapeHtml(stepIndex >= steps.length - 1 ? t('pages.projectCeremonies.finishCeremony') : t('pages.projectCeremonies.nextStep'))}</button>
      </div>` : renderAlert({ tone: "secondary", icon: "bi-lock", className: "mt-3 mb-0", contentHtml: escapeHtml(t('pages.projectCeremonies.readOnlyPanel')) })}
    </section>`;
  }

  const decisionLog = session.decisionLog || [];
  const actionItems = session.actionItems || [];
  const actionItemsHtml = actionItems.length ? actionItems.map((item) => `<div class="tt-action-row" data-ceremony-action-item="${escapeHtml(item.id || '')}">
      <div class="min-w-0 flex-grow-1"><div class="fw-semibold">${escapeHtml(item.text || '')}</div><div class="small text-body-secondary">${item.ownerName ? escapeHtml(t('pages.problems.owner', { name: item.ownerName })) : escapeHtml(t('pages.projectCeremonies.noOwner'))}${item.dueDate ? ` - ${escapeHtml(t('pages.projectCeremonies.dueLabel', { date: formatDate(item.dueDate) }))}` : ''}${item.reference ? ` - <a href="#/work-items/${encodeURIComponent(item.workItemId || '')}">${escapeHtml(item.reference)}</a>` : ''}</div></div>
      <div class="d-flex flex-wrap gap-1 align-items-center">${item.workItemId ? badge(t('pages.projectCeremonies.workItemCreated'), 'success', 'bi-check2-circle') : badge(String(item.status || 'open'), 'secondary', 'bi-hourglass')}${canEdit && !item.workItemId ? `<button type="button" class="btn btn-sm btn-outline-primary" data-ceremony-promote-action="${escapeHtml(item.id || '')}"><i class="bi bi-plus-square me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.createWorkItem'))}</button>` : ''}</div>
    </div>`).join('') : `<span class="small text-body-secondary">${escapeHtml(t('pages.projectCeremonies.noActionItems'))}</span>`;
  const actionFormHtml = canEdit ? `<div class="mt-3 tt-action-form">
      <label class="form-label small fw-semibold" for="ceremony-action-text">${escapeHtml(t('pages.projectCeremonies.addActionItem'))}</label>
      <input class="form-control form-control-sm mb-2" id="ceremony-action-text" data-ceremony-action-text maxlength="1000" placeholder="${escapeHtml(t('pages.projectCeremonies.actionPlaceholder'))}">
      <div class="row g-2 mb-2">
        <div class="col-7"><select class="form-select form-select-sm" data-ceremony-action-owner aria-label="${escapeHtml(t('pages.projectCeremonies.actionOwnerAria'))}"><option value="">${escapeHtml(t('pages.projectCeremonies.ownerSelectPlaceholder'))}</option>${users.map((u) => `<option value="${escapeHtml(u.id)}">${escapeHtml(u.name)}</option>`).join('')}</select></div>
        <div class="col-5"><input class="form-control form-control-sm" type="date" data-ceremony-action-due aria-label="${escapeHtml(t('pages.projectCeremonies.actionDueAria'))}"></div>
      </div>
      <button type="button" class="btn btn-sm btn-outline-primary" data-ceremony-add-action><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.addAction'))}</button>
    </div>` : '';

  const itemsSummary = items.length ? items.map((item) => `<div class="tt-ceremony-item-row">
      <div class="min-w-0 flex-grow-1"><a class="tt-ticket-number" href="#/work-items/${encodeURIComponent(item.id)}">${escapeHtml(item.reference)}</a> <span class="fw-semibold">${escapeHtml(item.title)}</span><div class="small text-body-secondary">${escapeHtml(metaLabel('workItemStatuses', item.status, item.status || ''))}${item.sprintName ? ` - ${escapeHtml(item.sprintName)}` : ''}</div></div>
      ${renderChip({ contentHtml: `<i class="bi bi-diamond" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.pointsShort', { points: item.storyPoints !== null && item.storyPoints !== undefined ? item.storyPoints : '-' }))}` })}
    </div>`).join('') : `<span class="small text-body-secondary">${escapeHtml(t('pages.projectCeremonies.noItemsInScope'))}</span>`;

  shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'ceremonies')}
    ${project.archived ? renderAlert({ tone: "secondary", icon: "bi-archive", contentHtml: escapeHtml(t('pages.projectCeremonies.archivedReadOnly')) }) : ''}
    <div class="tt-ceremony-tabs" role="tablist" aria-label="${escapeHtml(t('pages.projectCeremonies.ceremoniesAria'))}">${definitionTabs}</div>
    ${renderFilterBar({ ariaLabel: t('pages.projectCeremonies.ceremonyContextAria'), filtersHtml: `      <div class="tt-filter">
        <label for="ceremony-sprint">${escapeHtml(t('pages.projectCeremonies.sprintContextFilter'))}</label>
        <select class="form-select" id="ceremony-sprint" data-ceremony-sprint>
          <option value="">${escapeHtml(t('pages.projectCeremonies.noSprintOption'))}</option>
          ${sprints.map((s) => `<option value="${escapeHtml(s.id)}"${s.id === (data.sprintId || '') ? ' selected' : ''}>${escapeHtml(s.name)} - ${escapeHtml(s.status)}</option>`).join('')}
        </select>
      </div>
      <div class="tt-filter tt-filter-grow"><label>${escapeHtml(t('pages.projectCeremonies.sessionLabel'))}</label><div class="d-flex flex-wrap gap-2 pt-1">
        ${badge(isRecord ? t('pages.projectCeremonies.recordedBadge') : String(status).replace(/_/g, ' '), isRecord ? 'success' : status === 'active' ? 'primary' : 'secondary', isRecord ? 'bi-archive' : 'bi-stars')}
        ${renderChip({ contentHtml: `<i class="bi bi-clock" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.minPlanned', { minutes: definition.defaultMinutes || 30 }))}` })}
        ${renderChip({ contentHtml: `<i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(metaLabel('projectTypes', project.type, project.type || ''))}` })}
        ${selectedSprint ? `${renderChip({ contentHtml: `<i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(selectedSprint.name)} - ${escapeHtml(formatDate(selectedSprint.startDate))} - ${escapeHtml(formatDate(selectedSprint.endDate))}` })}` : ''}
      </div></div>
    ` })}
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card tt-ceremony-panel mb-4" aria-labelledby="ceremony-panel-title" data-ceremony-panel>
          ${renderCardHead({ titleHtml: `<i class="bi bi-easel" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.sharedScreenTitle', { ceremony: definition.label || '' }))}`, subtitleHtml: `${isRecord ? escapeHtml(t('pages.projectCeremonies.readOnlyRecordSubtitle')) : escapeHtml(t('pages.projectCeremonies.facilitationSubtitle'))}`, actionsHtml: `<div class="d-flex flex-wrap gap-2">
              ${!isRecord && canEdit ? `<button type="button" class="btn btn-sm btn-primary" data-ceremony-action="start"><i class="bi bi-play-fill me-1" aria-hidden="true"></i>${escapeHtml(status === 'planned' ? t('pages.projectCeremonies.start') : t('pages.projectCeremonies.resume'))}</button>
              <button type="button" class="btn btn-sm btn-outline-secondary" data-ceremony-action="reset"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.reset'))}</button>
              <button type="button" class="btn btn-sm btn-outline-success" data-ceremony-action="complete"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.complete'))}</button>` : ''}
            </div>`, headingId: "ceremony-panel-title" })}
          <div class="tt-card-body">
            ${!isRecord ? `<div class="tt-ceremony-steps" role="tablist" aria-label="${escapeHtml(t('pages.projectCeremonies.ceremonyStepsAria'))}">${stepTabs}</div>
            <div class="tt-ceremony-timer-row">
              <div class="d-flex align-items-center gap-2"><span class="tt-ceremony-timer" data-ceremony-timer aria-live="polite">${formatClock(timerSeconds)}</span>
                <button type="button" class="btn btn-sm btn-outline-primary" data-ceremony-timer-toggle><i class="bi bi-play-fill me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.startTimer'))}</button>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-ceremony-timer-reset><i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.reset'))}</button>
              </div>
              ${canEdit ? `<div class="input-group input-group-sm tt-max-w-210" ><span class="input-group-text">${escapeHtml(t('pages.projectCeremonies.seconds'))}</span><input class="form-control" type="number" min="15" max="14400" step="15" value="${escapeHtml(String(timerSeconds))}" data-ceremony-timer-seconds aria-label="${escapeHtml(t('pages.projectCeremonies.ceremonyTimerSecondsAria'))}"></div>` : ''}
            </div>` : ''}
            ${stepBody || emptyBlock('bi-stars', t('pages.projectCeremonies.noStepsTitle'), t('pages.projectCeremonies.noStepsMessage'))}
            ${session.summary && !isRecord ? `<div class="tt-ceremony-summary mt-3"><div class="small text-body-secondary text-uppercase mb-1">${escapeHtml(t('pages.projectCeremonies.sessionSummary'))}</div><div class="tt-prose">${escapeHtml(session.summary)}</div></div>` : ''}
          </div>
        </section>
        ${canEdit ? `<section class="tt-card mb-4" aria-labelledby="ceremony-complete-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-journal-check" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.notesDocumentationTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectCeremonies.notesDocumentationSubtitle')), headingId: "ceremony-complete-title" })}
          <div class="tt-card-body">
            <label class="form-label small fw-semibold" for="ceremony-summary">${escapeHtml(t('pages.projectCeremonies.summaryLabel'))}</label>
            <textarea class="form-control mb-2" id="ceremony-summary" rows="3" maxlength="10000" data-ceremony-summary placeholder="${escapeHtml(t('pages.projectCeremonies.summaryPlaceholder'))}">${escapeHtml(session.summary || '')}</textarea>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-ceremony-save-summary><i class="bi bi-save me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.saveSummary'))}</button>
          </div>
        </section>` : ''}
      </div>
      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="ceremony-actions-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-check2-square" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.actionItemsTitle'))} ${renderChip({ contentHtml: `${escapeHtml(String(actionItems.length))}` })}`, subtitleHtml: escapeHtml(t('pages.projectCeremonies.actionItemsSubtitle')), headingId: "ceremony-actions-title" })}
          <div class="tt-card-body">${actionItemsHtml}${actionFormHtml}</div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="ceremony-items-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-list-task" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.itemsInScopeTitle'))} ${renderChip({ contentHtml: `${escapeHtml(String(items.length))}` })}`, subtitleHtml: `${selectedSprint ? escapeHtml(t('pages.projectCeremonies.itemsInSprint', { sprint: selectedSprint.name })) : escapeHtml(t('pages.projectCeremonies.itemsInScopeSubtitle'))}`, headingId: "ceremony-items-title" })}
          <div class="tt-card-body">${itemsSummary}</div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="ceremony-decisions-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-signpost-split" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.decisionLogTitle'))} ${renderChip({ contentHtml: `${escapeHtml(String(decisionLog.length))}` })}`, subtitleHtml: escapeHtml(t('pages.projectCeremonies.decisionLogSubtitle')), headingId: "ceremony-decisions-title" })}
          <div class="tt-card-body">
            ${decisionLog.length ? decisionLog.map((entry) => `<div class="tt-ceremony-decision mb-2"><div class="small text-body-secondary">${entry.type === 'item_refined' ? escapeHtml(t(entry.storyPoints !== null && entry.storyPoints !== undefined ? 'pages.projectCeremonies.decisionItemRefinedPoints' : 'pages.projectCeremonies.decisionItemRefined', { reference: entry.reference || '', points: entry.storyPoints ?? '' })) : entry.type === 'action_promoted' ? escapeHtml(t('pages.projectCeremonies.decisionActionPromoted', { reference: entry.reference || '' })) : escapeHtml(t('pages.projectCeremonies.decisionBy', { name: entry.byName || '' }))}</div><div>${escapeHtml(entry.type === 'item_refined' || entry.type === 'action_promoted' ? (entry.title || '') : (entry.text || ''))}</div></div>`).join('') : `<span class="small text-body-secondary">${escapeHtml(t('pages.projectCeremonies.noDecisions'))}</span>`}
            ${canEdit ? `<div class="mt-3"><label class="form-label small fw-semibold" for="ceremony-decision-entry">${escapeHtml(t('pages.projectCeremonies.addDecision'))}</label><div class="input-group input-group-sm"><input class="form-control" id="ceremony-decision-entry" data-ceremony-decision-text placeholder="${escapeHtml(t('pages.projectCeremonies.decisionPlaceholder'))}" maxlength="2000"><button type="button" class="btn btn-outline-primary" data-ceremony-add-decision><i class="bi bi-plus-lg" aria-hidden="true"></i></button></div></div>` : ''}
          </div>
        </section>
        <section class="tt-card" aria-labelledby="ceremony-guide-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-info-circle" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.guideTitle'))}`, headingId: "ceremony-guide-title" })}
          <div class="tt-card-body small text-body-secondary">
            <p class="mb-2">${escapeHtml(t('pages.projectCeremonies.guideFirst'))}</p>
            <p class="mb-0">${t('pages.projectCeremonies.guideSecond', { link: `<a href="${recordsHref}">${escapeHtml(t('pages.projectCeremonies.ceremonyRecords'))}</a>` })}</p>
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
    if (timerToggle) timerToggle.innerHTML = `<i class="bi bi-play-fill me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.startTimer'))}`;
  };
  const startTimer = () => {
    if (timerId) return;
    if (timerToggle) timerToggle.innerHTML = `<i class="bi bi-pause-fill me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectCeremonies.pauseTimer'))}`;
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
      toast(error.message || t('pages.projectCeremonies.ceremonyActionFailed'), { type: 'danger', title: t('pages.projectCeremonies.ceremonyTitle') });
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
        toast(t('pages.projectCeremonies.timerUpdated'), { type: 'success' });
      } catch (error) { toast(error.message || t('pages.projectCeremonies.unableSaveTimer'), { type: 'danger' }); }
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
      if (result) result.textContent = t('pages.projectCeremonies.recordedScore', { score: selectedVote });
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
      await runAction({ action: 'saveState', stepId: currentStep.id, state: nextState }, t('pages.projectCeremonies.stepSaved'));
      return;
    }
    if (event.target.closest('[data-ceremony-add-decision]') && canEdit) {
      const input = shell.contentEl.querySelector('[data-ceremony-decision-text]');
      const text = input?.value.trim() || '';
      if (!text) { toast(t('pages.projectCeremonies.enterDecisionFirst'), { type: 'warning' }); return; }
      await runAction({ action: 'addDecision', text }, t('pages.projectCeremonies.decisionRecorded'));
      return;
    }
    if (event.target.closest('[data-ceremony-add-action]') && canEdit) {
      const host = shell.contentEl;
      const text = host.querySelector('[data-ceremony-action-text]')?.value.trim() || '';
      if (text.length < 3) { toast(t('pages.projectCeremonies.enterActionMin'), { type: 'warning' }); return; }
      const ownerId = host.querySelector('[data-ceremony-action-owner]')?.value || '';
      const dueDate = host.querySelector('[data-ceremony-action-due]')?.value || '';
      await runAction({ action: 'addActionItem', text, ownerId, dueDate }, t('pages.projectCeremonies.actionItemAdded'));
      return;
    }
    const promoteBtn = event.target.closest('[data-ceremony-promote-action]');
    if (promoteBtn && canEdit) {
      await runAction({ action: 'promoteActionItem', actionItemId: promoteBtn.dataset.ceremonyPromoteAction }, t('pages.projectCeremonies.workItemCreatedFromAction'));
      return;
    }
    if (event.target.closest('[data-ceremony-save-summary]') && canEdit) {
      const summary = shell.contentEl.querySelector('[data-ceremony-summary]')?.value || '';
      await runAction({ action: 'saveSummary', summary }, t('pages.projectCeremonies.summarySaved'));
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
    await runAction(fields, t('pages.projectCeremonies.workItemRefined'));
  });
}
