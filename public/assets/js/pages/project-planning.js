/**
 * Sprint planning room for Scrum projects: sprint goal and dates, backlog
 * pull-in, planning techniques (including Hands of Five and Planning Poker),
 * definition of done and links to the active sprint review.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';
import {
  projectHeaderHtml, workItemRowHtml, formatDate, emptyBlock, progressBarHtml,
} from '../ui/project-widgets.js';
import { renderDecoration } from '../ui/decoration.js';
import { sprintStatusBadge } from '../ui/decorators/projects.js';
import { renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { t } from '../i18n/messages.js';
import { catalogProjectDefinitionOfDone, catalogProjectPlanningTechniques } from '../ui/catalog-labels.js';

export async function renderProjectPlanningPage(navCtx) {
  const reloadPage = () => renderProjectPlanningPage(navCtx);
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getPlanning(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: t('pages.projectPlanning.unableLoad'), notFoundLabel: t('pages.projectPlanning.notFoundProject'), backHref: '#/projects', backLabel: t('pages.projectPlanning.backToProjects') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const project = data.project;
  const accessSource = project?.access ? project : data;
  const canCeremony = canOperation('project', 'ceremony', accessSource, { capabilityFallback: ['app:scope_crepe:projects.ceremonies', 'app:scope_crepe:projects.manage'] }) && !project.archived;
  const canWork = canOperation('project', 'work', accessSource, { capabilityFallback: ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage'] }) && !project.archived;
  const active = data.activeSprint;
  const planned = data.plannedSprints || [];
  const completed = data.completedSprints || [];
  const backlog = data.backlog || [];
  const techniques = catalogProjectPlanningTechniques(data.planningTechniques || []);
  const doneDefs = catalogProjectDefinitionOfDone(data.definitionOfDone || []);
  const sprintTargets = [];
  if (active) sprintTargets.push(active);
  for (const s of planned) sprintTargets.push(s);
  const today = new Date().toISOString().slice(0, 10);

  const shell = renderShell({
    path: '/projects',
    title: t('pages.projectPlanning.titleWithProject', { project: project.name }),
    subtitle: t('pages.projectPlanning.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(project.id)}/ceremonies?ceremonyId=sprint_planning${active ? `&sprintId=${encodeURIComponent(active.id)}` : ''}"><i class="bi bi-easel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPlanning.openFacilitationPanel'))}</a>${canCeremony ? ` <button type="button" class="btn btn-primary" data-action="new-sprint"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPlanning.newSprint'))}</button>` : ''}`,
    contentHtml: '',
  });

  const sprintCard = (sprint, statusKey) => {
    const items = sprint.items || [];
    const doneCount = items.filter((i) => i.isDone).length;
    const isActive = statusKey === 'active';
    const actions = [];
    if (isActive) {
      actions.push(`<a class="btn btn-sm btn-primary" href="#/sprints/${encodeURIComponent(sprint.id)}/review"><i class="bi bi-clipboard-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPlanning.reviewAndComplete'))}</a>`);
    } else if (canCeremony) {
      actions.push(`<button type="button" class="btn btn-sm btn-success" data-action="start-sprint" data-sprint-id="${escapeHtml(sprint.id)}"><i class="bi bi-play-fill me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPlanning.startSprint'))}</button>`);
      actions.push(`<button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-sprint" data-sprint-id="${escapeHtml(sprint.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releases.edit'))}</button>`);
      actions.push(`<button type="button" class="btn btn-sm btn-outline-danger" data-action="delete-sprint" data-sprint-id="${escapeHtml(sprint.id)}"><i class="bi bi-trash me-1" aria-hidden="true"></i>${escapeHtml(t('catalogue.fields.delete'))}</button>`);
    }
    const itemRows = items.length ? items.map((item) => workItemRowHtml(item, {
      compact: true,
      actionsHtml: canWork ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-remove-from-sprint="${escapeHtml(item.id)}" title="${escapeHtml(t('pages.projectPlanning.returnToBacklog'))}" aria-label="${escapeHtml(t('pages.projectPlanning.returnToBacklogAria', { reference: item.reference }))}"><i class="bi bi-box-arrow-left" aria-hidden="true"></i><span class="visually-hidden">${escapeHtml(t('pages.projectPlanning.returnToBacklog'))}</span></button>` : '',
    })).join('') : emptyBlock('bi-inbox', t('pages.projectPlanning.noCommittedItemsTitle'), t('pages.projectPlanning.noCommittedItemsMessage'));
    return `<section class="tt-card tt-pm-sprint-card mb-3" data-sprint-id="${escapeHtml(sprint.id)}">
      ${renderCardHead({
        titleHtml: escapeHtml(sprint.name),
        subtitleHtml: escapeHtml(sprint.goal ? sprint.goal : t('pages.projectPlanning.noSprintGoal')),
        extraHtml: `<div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            ${renderDecoration(sprintStatusBadge(sprint))}
            ${renderChip({ contentHtml: `<i class="bi bi-calendar-event" aria-hidden="true"></i>${escapeHtml(formatDate(sprint.startDate))} - ${escapeHtml(formatDate(sprint.endDate))}` })}
            ${renderChip({ contentHtml: `<i class="bi bi-speedometer2" aria-hidden="true"></i>${escapeHtml(t('pages.projectPlanning.capacityChip', { points: sprint.capacityPoints ?? '-' }))}` })}
          </div>
          <div class="small text-body-secondary">${escapeHtml(t('pages.projectPlanning.sprintMeta', { items: items.length, done: doneCount, committed: sprint.committedPoints ?? 0, completed: sprint.completedPoints ?? 0 }))}</div>`,
        actionsHtml: actions.join(' '),
      })}
      <div class="tt-card-body pt-1">
        ${progressBarHtml(sprint.capacityPoints ? Math.min(100, Math.round(((sprint.committedPoints || 0) / sprint.capacityPoints) * 100)) : 0, (sprint.committedPoints || 0) > (sprint.capacityPoints || 0) ? 'warning' : 'primary', t('pages.projectPlanning.commitmentProgress'))}
        <div class="tt-pm-sprint-items mt-3">${itemRows}</div>
      </div>
    </section>`;
  };

  const backlogHtml = backlog.length ? backlog.map((item) => {
    const options = [`<option value="">${escapeHtml(t('pages.projectPlanning.addToSprint'))}</option>`]
      .concat(sprintTargets.map((s) => `<option value="${escapeHtml(s.id)}">${escapeHtml(s.status === 'active' ? t('pages.projectPlanning.sprintOptionActive', { name: s.name }) : s.name)}</option>`)).join('');
    return workItemRowHtml(item, {
      compact: true,
      actionsHtml: `<select class="form-select form-select-sm" data-push-item="${escapeHtml(item.id)}" aria-label="${escapeHtml(t('pages.projectPlanning.addToSprintAria', { reference: item.reference }))}"${!canWork || !sprintTargets.length ? ' disabled' : ''}>${options}</select>`,
    });
  }).join('') : emptyBlock('bi-inbox', t('pages.projectPlanning.backlogEmptyTitle'), t('pages.projectPlanning.backlogEmptyMessage'));

  renderProjectSidebar(shell, project, 'planning', { sprint: active ? { id: active.id, name: active.name } : null });
  shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'planning')}
    ${project.archived ? renderAlert({ tone: "secondary", icon: "bi-archive", contentHtml: escapeHtml(t('pages.projectPlanning.archivedReadOnly')) }) : ''}
    <div class="row g-4">
      <div class="col-xl-8">
        ${active ? `<h2 class="tt-section-title"><i class="bi bi-lightning-charge" aria-hidden="true"></i>${escapeHtml(t('pages.projectPlanning.activeSprint'))}</h2>${sprintCard(active, 'active')}` : `<div class="tt-card mb-3"><div class="tt-card-body">${emptyBlock('bi-lightning-charge', t('pages.projectPlanning.noActiveSprintTitle'), canCeremony ? t('pages.projectPlanning.noActiveSprintStart') : t('pages.projectPlanning.noActiveSprintCoordinator'))}</div></div>`}
        <h2 class="tt-section-title"><i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(t('pages.projectPlanning.plannedSprints'))} ${renderChip({ contentHtml: `${escapeHtml(String(planned.length))}` })}</h2>
        ${planned.length ? planned.map((s) => sprintCard(s, 'planned')).join('') : `<div class="tt-card mb-3"><div class="tt-card-body">${emptyBlock('bi-calendar-plus', t('pages.projectPlanning.noPlannedSprintsTitle'), canCeremony ? t('pages.projectPlanning.noPlannedSprintsCreate') : t('pages.projectPlanning.noPlannedSprintsNone'))}</div></div>`}
        <h2 class="tt-section-title"><i class="bi bi-inbox" aria-hidden="true"></i>${escapeHtml(t('domain.workItem.status.backlog'))} ${renderChip({ contentHtml: `${escapeHtml(String(backlog.length))}` })}</h2>
        <div class="tt-card"><div class="tt-card-body"><p class="small text-body-secondary">${escapeHtml(t('pages.projectPlanning.backlogHelp'))}</p>${backlogHtml}</div></div>
        ${completed.length ? `<h2 class="tt-section-title mt-4"><i class="bi bi-check2-circle" aria-hidden="true"></i>${escapeHtml(t('pages.projectPlanning.recentlyCompleted'))}</h2><div class="tt-card"><div class="tt-card-body">${completed.map((s) => `<div class="d-flex flex-wrap justify-content-between gap-2 align-items-center py-2 border-bottom"><div><a class="fw-semibold" href="#/sprints/${encodeURIComponent(s.id)}/review">${escapeHtml(s.name)}</a><div class="small text-body-secondary">${escapeHtml(formatDate(s.startDate))} - ${escapeHtml(formatDate(s.endDate))} - ${escapeHtml(t('pages.projectPlanning.completedSprintMeta', { done: s.doneCount ?? 0, items: s.itemCount ?? 0, completed: s.completedPoints ?? 0, committed: s.committedPoints ?? 0 }))}</div></div>${badge(t('domain.sprint.status.completed'), 'success', 'bi-check2-circle')}</div>`).join('')}</div></div>` : ''}
      </div>
      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="planning-techniques">
          ${renderCardHead({ titleHtml: `<i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(t('pages.projectPlanning.planningTechniquesTitle'))}`, subtitleHtml: escapeHtml(t('pages.projectPlanning.planningTechniquesSubtitle')), headingId: "planning-techniques" })}
          <div class="tt-card-body">
            ${techniques.map((tech, i) => `<details class="tt-pm-technique"${i === 0 ? ' open' : ''}>
              <summary><span class="fw-semibold">${escapeHtml(tech.label || tech.id)}</span><span class="small text-body-secondary d-block">${escapeHtml(tech.bestFor || '')}</span></summary>
              <p class="small mb-2">${escapeHtml(tech.description || '')}</p>
              <ol class="small ps-3 mb-0">${(tech.steps || []).map((step) => `<li>${escapeHtml(step)}</li>`).join('')}</ol>
            </details>`).join('') || `<p class="text-body-secondary mb-0">${escapeHtml(t('pages.projectPlanning.noTechniques'))}</p>`}
            <div class="tt-hands-widget mt-3" data-facilitation-cta>
              <div class="fw-semibold small mb-1"><i class="bi bi-easel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPlanning.facilitatedSessionTitle'))}</div>
              <p class="small text-body-secondary mb-2">${escapeHtml(t('pages.projectPlanning.facilitatedSessionBody'))}</p>
              <a class="btn btn-sm btn-primary" href="#/projects/${encodeURIComponent(project.id)}/ceremonies?ceremonyId=sprint_planning${active ? `&sprintId=${encodeURIComponent(active.id)}` : ''}"><i class="bi bi-easel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectPlanning.openFacilitatorPanel'))}</a>
            </div>
          </div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="planning-dod">
          ${renderCardHead({ titleHtml: `<i class="bi bi-shield-check" aria-hidden="true"></i>${escapeHtml(t('pages.projectPlanning.definitionOfDone'))}`, headingId: "planning-dod" })}
          <div class="tt-card-body"><ul class="small mb-0">${doneDefs.map((d) => `<li>${escapeHtml(typeof d === 'string' ? d : d.label || '')}</li>`).join('') || `<li>${escapeHtml(t('pages.projectPlanning.notConfigured'))}</li>`}</ul></div>
        </section>
        <section class="tt-card" aria-labelledby="planning-check">
          ${renderCardHead({ titleHtml: `<i class="bi bi-clipboard-check" aria-hidden="true"></i>${escapeHtml(t('pages.projectPlanning.planningChecklist'))}`, headingId: "planning-check" })}
          <div class="tt-card-body"><ol class="small ps-3 mb-0">
            <li>${escapeHtml(t('pages.projectPlanning.checkGroom'))}</li>
            <li>${escapeHtml(t('pages.projectPlanning.checkEstimate'))}</li>
            <li>${escapeHtml(t('pages.projectPlanning.checkPrioritise'))}</li>
            <li>${escapeHtml(t('pages.projectPlanning.checkGoal', { days: data.sprintLengthDays ?? 10 }))}</li>
            <li>${escapeHtml(t('pages.projectPlanning.checkCommit'))}</li>
          </ol></div>
        </section>
      </div>
    </div>`;

  shell.contentEl.addEventListener('change', async (event) => {
    const select = event.target.closest('[data-push-item]');
    if (!select || !select.value) return;
    try {
      const item = await dataSource.updateWorkItem(select.dataset.pushItem, { sprintId: select.value });
      toast(t('pages.projectPlanning.itemAddedToast', { reference: item.reference, sprint: item.sprintName || t('pages.projectPlanning.theSprint') }), { type: 'success', title: t('pages.projectPlanning.sprintUpdatedTitle') });
      await reloadPage();
    } catch (error) { toast(error.message || t('pages.projectPlanning.addItemFailed'), { type: 'danger', title: t('pages.projectPlanning.planningUpdateFailedTitle') }); select.value = ''; }
  });

  shell.app.addEventListener('click', async (event) => {
    const removeBtn = event.target.closest('[data-remove-from-sprint]');
    if (removeBtn) {
      try {
        const item = await dataSource.updateWorkItem(removeBtn.dataset.removeFromSprint, { sprintId: '' });
        toast(t('pages.projectPlanning.itemReturnedToast', { reference: item.reference }), { type: 'success' });
        await reloadPage();
      } catch (error) { toast(error.message || t('pages.projectPlanning.returnItemFailed'), { type: 'danger' }); }
      return;
    }
    const actionBtn = event.target.closest('[data-action]');
    if (!actionBtn) return;
    const action = actionBtn.dataset.action;
    const sprintId = actionBtn.dataset.sprintId;
    const sprint = planned.find((s) => s.id === sprintId) || (active && active.id === sprintId ? active : null);
    try {
      if (action === 'new-sprint') {
        const end = new Date(Date.now() + ((data.sprintLengthDays || 10) - 1) * 86400000).toISOString().slice(0, 10);
        const created = await openFormModal({
          title: t('pages.projectPlanning.newSprintModalTitle'),
          formName: 'sprint',
          values: { name: t('pages.projectPlanning.defaultSprintName', { number: planned.length + 1 }), capacityPoints: '', startDate: today, endDate: end, goal: '' },
          submitLabel: t('pages.projectPlanning.createSprintSubmit'),
          onSubmit: (values) => dataSource.createSprint(project.id, values),
        });
        if (created) { toast(t('pages.projectPlanning.sprintPlannedToast', { name: created.name }), { type: 'success', title: t('pages.projectPlanning.sprintCreatedTitle') }); await reloadPage(); }
        return;
      }
      if (action === 'edit-sprint' && sprint) {
        const updated = await openFormModal({
          title: t('pages.routing.editModalTitle', { name: sprint.name }),
          formName: 'sprint',
          values: { name: sprint.name, capacityPoints: sprint.capacityPoints ?? '', startDate: sprint.startDate, endDate: sprint.endDate, goal: sprint.goal || '' },
          submitLabel: t('pages.projectPlanning.saveSprintSubmit'),
          onSubmit: (values) => dataSource.updateSprint(sprint.id, values),
        });
        if (updated) { toast(t('pages.projectPlanning.sprintSavedToast'), { type: 'success' }); await reloadPage(); }
        return;
      }
      if (action === 'start-sprint' && sprint) {
        await dataSource.startSprint(sprint.id);
        toast(t('pages.projectPlanning.sprintStartedToast', { name: sprint.name }), { type: 'success', title: t('pages.projectPlanning.sprintStartedTitle') });
        await reloadPage();
        return;
      }
      if (action === 'delete-sprint' && sprint) {
        const ok = window.confirm(t('pages.projectPlanning.deleteConfirm', { name: sprint.name }));
        if (!ok) return;
        await dataSource.deleteSprint(sprint.id);
        toast(t('pages.projectPlanning.sprintDeletedToast'), { type: 'success' });
        await reloadPage();
      }
    } catch (error) { toast(error.message || t('pages.projectPlanning.sprintActionFailed'), { type: 'danger', title: t('pages.projectPlanning.sprintPlanningTitle') }); }
  });
}
