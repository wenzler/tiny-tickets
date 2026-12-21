/**
 * Sprint planning room for Scrum projects: sprint goal and dates, backlog
 * pull-in, planning techniques (including Hands of Five and Planning Poker),
 * definition of done and links to the active sprint review.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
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
import { renderAlert, renderChip } from '../ui/components.js';

export async function renderProjectPlanningPage(navCtx) {
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getPlanning(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: 'Unable to load sprint planning', notFoundLabel: 'Project', backHref: '#/projects', backLabel: 'Back to projects' });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const project = data.project;
  const canCeremony = data.permissions ? Boolean(data.permissions.canCeremony) : ((store.can('app:scope_crepe:projects.ceremonies') || store.can('app:scope_crepe:projects.manage')) && !project.archived);
  const canWork = data.permissions ? Boolean(data.permissions.canWork) : ((store.can('app:scope_crepe:projects.work') || store.can('app:scope_crepe:projects.manage')) && !project.archived);
  const active = data.activeSprint;
  const planned = data.plannedSprints || [];
  const completed = data.completedSprints || [];
  const backlog = data.backlog || [];
  const techniques = data.planningTechniques || [];
  const doneDefs = data.definitionOfDone || [];
  const sprintTargets = [];
  if (active) sprintTargets.push(active);
  for (const s of planned) sprintTargets.push(s);
  const today = new Date().toISOString().slice(0, 10);

  const shell = renderShell({
    path: '/projects',
    title: `${project.name} sprint planning`,
    subtitle: 'Refine and estimate the backlog, agree a sprint goal and commit to a time-box.',
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(project.id)}/ceremonies?ceremonyId=sprint_planning${active ? `&sprintId=${encodeURIComponent(active.id)}` : ''}"><i class="bi bi-easel me-1" aria-hidden="true"></i>Open facilitation panel</a>${canCeremony ? ' <button type="button" class="btn btn-primary" data-action="new-sprint"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New sprint</button>' : ''}`,
    contentHtml: '',
  });

  const sprintCard = (sprint, statusKey) => {
    const items = sprint.items || [];
    const doneCount = items.filter((i) => i.isDone).length;
    const isActive = statusKey === 'active';
    const actions = [];
    if (isActive) {
      actions.push(`<a class="btn btn-sm btn-primary" href="#/sprints/${encodeURIComponent(sprint.id)}/review"><i class="bi bi-clipboard-check me-1" aria-hidden="true"></i>Review &amp; complete</a>`);
    } else if (canCeremony) {
      actions.push(`<button type="button" class="btn btn-sm btn-success" data-action="start-sprint" data-sprint-id="${escapeHtml(sprint.id)}"><i class="bi bi-play-fill me-1" aria-hidden="true"></i>Start sprint</button>`);
      actions.push(`<button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-sprint" data-sprint-id="${escapeHtml(sprint.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit</button>`);
      actions.push(`<button type="button" class="btn btn-sm btn-outline-danger" data-action="delete-sprint" data-sprint-id="${escapeHtml(sprint.id)}"><i class="bi bi-trash me-1" aria-hidden="true"></i>Delete</button>`);
    }
    const itemRows = items.length ? items.map((item) => workItemRowHtml(item, {
      compact: true,
      actionsHtml: canWork ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-remove-from-sprint="${escapeHtml(item.id)}" title="Return to backlog" aria-label="Return ${escapeHtml(item.reference)} to backlog"><i class="bi bi-box-arrow-left" aria-hidden="true"></i><span class="visually-hidden">Return to backlog</span></button>` : '',
    })).join('') : emptyBlock('bi-inbox', 'No committed items yet', 'Pull work from the backlog into this sprint.');
    return `<section class="tt-card tt-pm-sprint-card mb-3" data-sprint-id="${escapeHtml(sprint.id)}">
      <div class="tt-card-head">
        <div>
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <h2 class="tt-card-title mb-0">${escapeHtml(sprint.name)}</h2>
            ${renderDecoration(sprintStatusBadge(sprint))}
            ${renderChip({ contentHtml: `<i class="bi bi-calendar-event" aria-hidden="true"></i>${escapeHtml(formatDate(sprint.startDate))} – ${escapeHtml(formatDate(sprint.endDate))}` })}
            ${renderChip({ contentHtml: `<i class="bi bi-speedometer2" aria-hidden="true"></i>Capacity ${escapeHtml(String(sprint.capacityPoints ?? '—'))} pts` })}
          </div>
          <p class="tt-card-subtitle mb-1">${sprint.goal ? escapeHtml(sprint.goal) : 'No sprint goal recorded yet.'}</p>
          <div class="small text-body-secondary">${escapeHtml(String(items.length))} item(s) · ${escapeHtml(String(doneCount))} done · committed ${escapeHtml(String(sprint.committedPoints ?? 0))} pts · completed ${escapeHtml(String(sprint.completedPoints ?? 0))} pts</div>
        </div>
        <div class="d-flex flex-wrap gap-2">${actions.join(' ')}</div>
      </div>
      <div class="tt-card-body pt-1">
        ${progressBarHtml(sprint.capacityPoints ? Math.min(100, Math.round(((sprint.committedPoints || 0) / sprint.capacityPoints) * 100)) : 0, (sprint.committedPoints || 0) > (sprint.capacityPoints || 0) ? 'warning' : 'primary', 'Sprint commitment against capacity')}
        <div class="tt-pm-sprint-items mt-3">${itemRows}</div>
      </div>
    </section>`;
  };

  const backlogHtml = backlog.length ? backlog.map((item) => {
    const options = [`<option value="">Add to sprint…</option>`]
      .concat(sprintTargets.map((s) => `<option value="${escapeHtml(s.id)}">${escapeHtml(s.name)}${s.status === 'active' ? ' (active)' : ''}</option>`)).join('');
    return workItemRowHtml(item, {
      compact: true,
      actionsHtml: `<select class="form-select form-select-sm" data-push-item="${escapeHtml(item.id)}" aria-label="Add ${escapeHtml(item.reference)} to a sprint"${!canWork || !sprintTargets.length ? ' disabled' : ''}>${options}</select>`,
    });
  }).join('') : emptyBlock('bi-inbox', 'Backlog is empty', 'Create work items in the backlog to plan them into a sprint.');

  renderProjectSidebar(shell, project, 'planning', { sprint: active ? { id: active.id, name: active.name } : null });
  shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'planning')}
    ${project.archived ? renderAlert({ tone: "secondary", icon: "bi-archive", contentHtml: "Archived projects are read-only." }) : ''}
    <div class="row g-4">
      <div class="col-xl-8">
        ${active ? `<h2 class="tt-section-title"><i class="bi bi-lightning-charge" aria-hidden="true"></i>Active sprint</h2>${sprintCard(active, 'active')}` : `<div class="tt-card mb-3"><div class="tt-card-body">${emptyBlock('bi-lightning-charge', 'No active sprint', canCeremony ? 'Start a planned sprint or create one to begin delivery.' : 'A project coordinator will start the next sprint.')}</div></div>`}
        <h2 class="tt-section-title"><i class="bi bi-calendar2-range" aria-hidden="true"></i>Planned sprints ${renderChip({ contentHtml: `${escapeHtml(String(planned.length))}` })}</h2>
        ${planned.length ? planned.map((s) => sprintCard(s, 'planned')).join('') : `<div class="tt-card mb-3"><div class="tt-card-body">${emptyBlock('bi-calendar-plus', 'No planned sprints', canCeremony ? 'Create the next sprint with a goal, dates and capacity.' : 'No upcoming sprint has been planned yet.')}</div></div>`}
        <h2 class="tt-section-title"><i class="bi bi-inbox" aria-hidden="true"></i>Backlog ${renderChip({ contentHtml: `${escapeHtml(String(backlog.length))}` })}</h2>
        <div class="tt-card"><div class="tt-card-body"><p class="small text-body-secondary">Only items without a sprint appear here. Use the selector to commit an item to the active or a planned sprint.</p>${backlogHtml}</div></div>
        ${completed.length ? `<h2 class="tt-section-title mt-4"><i class="bi bi-check2-circle" aria-hidden="true"></i>Recently completed</h2><div class="tt-card"><div class="tt-card-body">${completed.map((s) => `<div class="d-flex flex-wrap justify-content-between gap-2 align-items-center py-2 border-bottom"><div><a class="fw-semibold" href="#/sprints/${encodeURIComponent(s.id)}/review">${escapeHtml(s.name)}</a><div class="small text-body-secondary">${escapeHtml(formatDate(s.startDate))} – ${escapeHtml(formatDate(s.endDate))} · ${escapeHtml(String(s.doneCount ?? 0))}/${escapeHtml(String(s.itemCount ?? 0))} done · ${escapeHtml(String(s.completedPoints ?? 0))}/${escapeHtml(String(s.committedPoints ?? 0))} pts</div></div>${badge('Completed', 'success', 'bi-check2-circle')}</div>`).join('')}</div></div>` : ''}
      </div>
      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="planning-techniques">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="planning-techniques"><i class="bi bi-people" aria-hidden="true"></i>Planning techniques</h2><p class="tt-card-subtitle">Facilitation aids for estimation and commitment.</p></div></div>
          <div class="tt-card-body">
            ${techniques.map((t, i) => `<details class="tt-pm-technique"${i === 0 ? ' open' : ''}>
              <summary><span class="fw-semibold">${escapeHtml(t.label || t.id)}</span><span class="small text-body-secondary d-block">${escapeHtml(t.bestFor || '')}</span></summary>
              <p class="small mb-2">${escapeHtml(t.description || '')}</p>
              <ol class="small ps-3 mb-0">${(t.steps || []).map((step) => `<li>${escapeHtml(step)}</li>`).join('')}</ol>
            </details>`).join('') || '<p class="text-body-secondary mb-0">No techniques configured.</p>'}
            <div class="tt-hands-widget mt-3" data-facilitation-cta>
              <div class="fw-semibold small mb-1"><i class="bi bi-easel me-1" aria-hidden="true"></i>Facilitated planning session</div>
              <p class="small text-body-secondary mb-2">Run the planning ritual on a shared screen: facilitator asks, the team answers, votes and estimates are saved with the session, and one-liners are refined into sprint-ready items.</p>
              <a class="btn btn-sm btn-primary" href="#/projects/${encodeURIComponent(project.id)}/ceremonies?ceremonyId=sprint_planning${active ? `&sprintId=${encodeURIComponent(active.id)}` : ''}"><i class="bi bi-easel me-1" aria-hidden="true"></i>Open facilitator panel</a>
            </div>
          </div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="planning-dod">
          <div class="tt-card-head"><h2 class="tt-card-title" id="planning-dod"><i class="bi bi-shield-check" aria-hidden="true"></i>Definition of done</h2></div>
          <div class="tt-card-body"><ul class="small mb-0">${doneDefs.map((d) => `<li>${escapeHtml(typeof d === 'string' ? d : d.label || '')}</li>`).join('') || '<li>Not configured.</li>'}</ul></div>
        </section>
        <section class="tt-card" aria-labelledby="planning-check">
          <div class="tt-card-head"><h2 class="tt-card-title" id="planning-check"><i class="bi bi-clipboard-check" aria-hidden="true"></i>Planning checklist</h2></div>
          <div class="tt-card-body"><ol class="small ps-3 mb-0">
            <li>Groom and split large stories; confirm acceptance criteria.</li>
            <li>Estimate with Planning Poker or Hands of Five.</li>
            <li>Prioritise with dot voting if needed.</li>
            <li>Set a clear sprint goal and check capacity (${escapeHtml(String(data.sprintLengthDays ?? 10))}-day sprint).</li>
            <li>Commit items and confirm the team is confident.</li>
          </ol></div>
        </section>
      </div>
    </div>`;

  shell.contentEl.addEventListener('change', async (event) => {
    const select = event.target.closest('[data-push-item]');
    if (!select || !select.value) return;
    try {
      const item = await dataSource.updateWorkItem(select.dataset.pushItem, { sprintId: select.value });
      toast(`${item.reference} added to ${item.sprintName || 'the sprint'}.`, { type: 'success', title: 'Sprint updated' });
      location.reload();
    } catch (error) { toast(error.message || 'Unable to add item to sprint.', { type: 'danger', title: 'Planning update failed' }); select.value = ''; }
  });

  shell.app.addEventListener('click', async (event) => {
    const removeBtn = event.target.closest('[data-remove-from-sprint]');
    if (removeBtn) {
      try {
        const item = await dataSource.updateWorkItem(removeBtn.dataset.removeFromSprint, { sprintId: '' });
        toast(`${item.reference} returned to the backlog.`, { type: 'success' });
        location.reload();
      } catch (error) { toast(error.message || 'Unable to return item to backlog.', { type: 'danger' }); }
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
          title: 'New sprint',
          formName: 'sprint',
          values: { name: `Sprint ${planned.length + 1}`, capacityPoints: '', startDate: today, endDate: end, goal: '' },
          submitLabel: 'Create sprint',
          onSubmit: (values) => dataSource.createSprint(project.id, values),
        });
        if (created) { toast(`${created.name} planned.`, { type: 'success', title: 'Sprint created' }); location.reload(); }
        return;
      }
      if (action === 'edit-sprint' && sprint) {
        const updated = await openFormModal({
          title: `Edit ${sprint.name}`,
          formName: 'sprint',
          values: { name: sprint.name, capacityPoints: sprint.capacityPoints ?? '', startDate: sprint.startDate, endDate: sprint.endDate, goal: sprint.goal || '' },
          submitLabel: 'Save sprint',
          onSubmit: (values) => dataSource.updateSprint(sprint.id, values),
        });
        if (updated) { toast('Sprint updated.', { type: 'success' }); location.reload(); }
        return;
      }
      if (action === 'start-sprint' && sprint) {
        await dataSource.startSprint(sprint.id);
        toast(`${sprint.name} is now active.`, { type: 'success', title: 'Sprint started' });
        location.reload();
        return;
      }
      if (action === 'delete-sprint' && sprint) {
        const ok = window.confirm(`Delete ${sprint.name}? Move any committed items out first.`);
        if (!ok) return;
        await dataSource.deleteSprint(sprint.id);
        toast('Sprint deleted.', { type: 'success' });
        location.reload();
      }
    } catch (error) { toast(error.message || 'Sprint action failed.', { type: 'danger', title: 'Sprint planning' }); }
  });
}
