/**
 * Work item detail: summary, acceptance criteria, planning fields, parent/epic
 * links, sub-tasks, comments and timeline. Edits, status moves, comments and
 * deletion use the work item API endpoints.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog, formatDateTime } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';
import {
  workItemTypeBadge, workItemStatusBadge, workItemPriorityBadge, workItemFormValues, formatDate, formatHours, emptyBlock,
} from '../ui/project-widgets.js';
import { infoRow, renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { metaLabel } from '../ui/meta.js';
import { t } from '../i18n/messages.js';


export async function renderWorkItemDetailPage(navCtx) {
  const reloadPage = () => renderWorkItemDetailPage(navCtx);
  const id = navCtx.params.id;
  let item;
  try {
    item = await dataSource.getWorkItem(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: t('pages.workItemDetail.unableLoad'), notFoundLabel: t('pages.workItemDetail.entity'), backHref: '#/projects', backLabel: t('pages.workItemDetail.backToProjects') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  let project = null;
  try { project = await dataSource.getProject(item.projectId); } catch (error) { project = null; }
  if (!navCtx.isCurrent()) return;

  const canEdit = canOperation('work_item', 'update', item);
  const canDelete = canOperation('work_item', 'delete', item);
  const canComment = canOperation('work_item', 'comment', item);
  const allowedStatuses = project?.allowedStatuses || ['backlog', 'ready', 'in_progress', 'review', 'done'];
  const statusMeta = store.list('workItemStatuses');
  const statusOptions = allowedStatuses.map((sid) => statusMeta.find((s) => s.id === sid) || { id: sid, label: sid.replace(/_/g, ' ') });

  const actions = [];
  if (project) actions.push(`<a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(project.id)}/backlog"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.backlog'))}</a>`);
  if (canEdit) actions.push(`<button type="button" class="btn btn-primary" data-action="edit-item"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.edit'))}</button>`);
  if (canDelete) actions.push(`<button type="button" class="btn btn-outline-danger" data-action="delete-item"><i class="bi bi-trash me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.delete'))}</button>`);

  const shell = renderShell({
    path: '/projects',
    title: item.title,
    subtitle: `${item.reference} - ${item.projectName || item.projectKey || ''}`,
    actionsHtml: actions.join(' '),
    contentHtml: '',
  });

  const labels = (item.labels || []).map((l) => `${renderChip({ contentHtml: `${escapeHtml(l)}` })}`).join('');
  const comments = item.comments || [];
  const events = item.events || [];
  const children = item.children || [];
  const dependencies = item.dependsOn || [];
  const dependents = item.dependents || [];
  const dependencyLinks = (rows) => rows.length
    ? rows.map((dep) => `<div class="small mb-1" data-dependency-id="${escapeHtml(dep.id)}"><a class="tt-ticket-number me-1" href="#/work-items/${encodeURIComponent(dep.id)}">${escapeHtml(dep.reference)}</a><a href="#/work-items/${encodeURIComponent(dep.id)}">${escapeHtml(dep.title)}</a> ${workItemStatusBadge(dep)}${dep.projectKey ? ` ${renderChip({ label: dep.projectKey, className: "ms-1" })}` : ''}</div>`).join('')
    : `<span class="text-body-secondary">${escapeHtml(t('pages.workItemDetail.none'))}</span>`;
  const moveControl = canEdit ? `<select class="form-select form-select-sm" data-move-status aria-label="${escapeHtml(t('pages.workItemDetail.moveToStatusAria'))}">
    ${statusOptions.map((s) => `<option value="${escapeHtml(s.id)}"${s.id === item.status ? ' selected' : ''}>${escapeHtml(s.label || s.id)}</option>`).join('')}
  </select>` : '';

  const commentHtml = comments.length ? comments.map((c) => `<div class="tt-work-comment mb-3" data-comment-id="${escapeHtml(c.id)}">
    <div class="d-flex flex-wrap justify-content-between gap-2 small text-body-secondary mb-1"><span><strong class="text-body">${escapeHtml(c.authorName || t('pages.workItemDetail.unknown'))}</strong>${c.authorRole ? ` ${renderChip({ label: String(c.authorRole).replace(/_/g, ' ') })}` : ''}</span><span>${escapeHtml(formatDateTime(c.createdAt, store.timezone()))}</span></div>
    <div class="tt-comment-box">${escapeHtml(c.body || '')}</div>
  </div>`).join('') : `<div class="small text-body-secondary">${escapeHtml(t('pages.workItemDetail.noComments'))}</div>`;

  const crumbs = [`<a href="#/projects"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.projectsCrumb'))}</a>`];
  if (project) crumbs.push(`<a href="#/projects/${encodeURIComponent(project.id)}">${escapeHtml(project.key)} - ${escapeHtml(project.name || '')}</a>`);
  if (item.sprint) crumbs.push(`<a href="#/sprints/${encodeURIComponent(item.sprint.id)}/review">${escapeHtml(item.sprint.name)}</a>`);
  else if (project) crumbs.push(`<a href="#/projects/${encodeURIComponent(project.id)}/backlog">${escapeHtml(t('pages.workItemDetail.backlog'))}</a>`);
  if (item.epic) crumbs.push(`<a href="#/work-items/${encodeURIComponent(item.epic.id)}">${escapeHtml(item.epic.reference)} - ${escapeHtml(item.epic.title)}</a>`);
  crumbs.push(`<span class="tt-mono">${escapeHtml(item.reference)}</span>`);
  if (project) {
    renderProjectSidebar(shell, project, item.sprint ? 'sprint-items' : 'backlog', { sprint: item.sprint ? { id: item.sprint.id, name: item.sprint.name } : null });
  }
  shell.contentEl.innerHTML = `<div class="tt-breadcrumb">${crumbs.join('<span aria-hidden="true">/</span>')}</div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card mb-4" aria-labelledby="wi-summary">
          <div class="tt-card-body">
            <div class="tt-detail-badges mb-3">
              ${workItemTypeBadge(item)}
              ${workItemStatusBadge(item)}
              ${workItemPriorityBadge(item)}
              ${item.archived ? badge(t('pages.workItemDetail.archivedReadOnly'), 'secondary', 'bi-archive') : ''}
              ${item.isDone ? badge(t('domain.workItem.status.done'), 'success', 'bi-check2-circle') : ''}
              ${item.dependencyBlocked ? badge(t('pages.workItemDetail.blockedByDependency'), 'danger', 'bi-link-45deg') : ''}
              ${item.phase ? badge(metaLabel('waterfallPhases', item.phase, item.phase), 'warning', 'bi-water') : ''}
            </div>
            <h2 class="h4 fw-bold mb-2">${escapeHtml(item.title)}</h2>
            <p class="small text-body-secondary mb-3"><span class="tt-mono">${escapeHtml(item.reference)}</span>${item.projectName ? ` - ${escapeHtml(item.projectName)}` : ''} - ${escapeHtml(t('pages.workItemDetail.createdBy', { name: item.reporterName || t('pages.workItemDetail.unknown') }))}</p>
            ${labels ? `<div class="d-flex flex-wrap gap-2 mb-3">${labels}</div>` : ''}
            <div class="mb-1 small text-body-secondary">${escapeHtml(t('pages.workItemDetail.descriptionLabel'))}</div>
            <div class="tt-prose mb-4">${item.description ? escapeHtml(item.description) : `<span class="text-body-secondary">${escapeHtml(t('pages.workItemDetail.noDescription'))}</span>`}</div>
            <div class="small text-body-secondary">${escapeHtml(t('pages.workItemDetail.acceptanceCriteriaLabel'))}</div>
            <div class="tt-prose mb-0">${item.acceptanceCriteria ? escapeHtml(item.acceptanceCriteria) : `<span class="text-body-secondary">${escapeHtml(t('pages.workItemDetail.noAcceptanceCriteria'))}</span>`}</div>
          </div>
        </section>
        ${children.length ? `<section class="tt-card mb-4" aria-labelledby="wi-children">${renderCardHead({ titleHtml: `<i class="bi bi-list-nested" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.subtasksTitle'))} ${renderChip({ label: String(children.length) })}`, headingId: "wi-children" })}<div class="tt-card-body">${children.map((child) => `<div class="d-flex flex-wrap justify-content-between gap-2 align-items-center py-2 border-bottom"><div><a class="tt-ticket-number me-2" href="#/work-items/${encodeURIComponent(child.id)}">${escapeHtml(child.reference)}</a><a class="fw-semibold" href="#/work-items/${encodeURIComponent(child.id)}">${escapeHtml(child.title)}</a></div><div class="d-flex gap-1 align-items-center">${badge(child.type || 'subtask', 'secondary')} ${workItemStatusBadge(child)}</div></div>`).join('')}</div></section>` : ''}
        <section class="tt-card mb-4" aria-labelledby="wi-comments">
          ${renderCardHead({ titleHtml: `<i class="bi bi-chat-left-text" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.commentsTitle'))} ${renderChip({ contentHtml: `${escapeHtml(String(comments.length))}` })}`, subtitleHtml: escapeHtml(t('pages.workItemDetail.commentsSubtitle')), headingId: "wi-comments" })}
          <div class="tt-card-body">
            ${commentHtml}
            ${canComment ? `<div class="tt-comment-composer mt-3 flex-column align-items-stretch gap-2">
              <label class="form-label small fw-semibold mb-0" for="wi-comment">${escapeHtml(t('pages.workItemDetail.addCommentLabel'))}</label>
              <textarea class="form-control" id="wi-comment" rows="3" maxlength="4000" placeholder="${escapeHtml(t('pages.workItemDetail.commentPlaceholder'))}"></textarea>
              <div class="d-flex justify-content-end"><button type="button" class="btn btn-primary btn-sm" data-action="add-comment"><i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.postComment'))}</button></div>
            </div>` : renderAlert({ tone: "secondary", icon: "bi-lock", className: "mb-0 mt-3", contentHtml: escapeHtml(t('pages.workItemDetail.commentsReadOnly')) })}
          </div>
        </section>
        <section class="tt-card" aria-labelledby="wi-timeline">
          ${renderCardHead({ titleHtml: `<i class="bi bi-clock-history" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.timelineTitle'))}`, headingId: "wi-timeline" })}
          <div class="tt-card-body">${events.length ? events.map((e) => `<div class="small mb-2 d-flex gap-2"><span class="text-body-secondary text-nowrap">${escapeHtml(formatDateTime(e.at, store.timezone()))}</span><span><strong>${escapeHtml(e.actorName || t('pages.workItemDetail.system'))}</strong> - ${escapeHtml(e.message || '')}</span></div>`).join('') : `<span class="small text-body-secondary">${escapeHtml(t('pages.workItemDetail.noTimelineEvents'))}</span>`}</div>
        </section>
      </div>
      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="wi-details">
          ${renderCardHead({ titleHtml: `<i class="bi bi-info-circle" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.planningDetailsTitle'))}`, headingId: "wi-details" })}
          <div class="tt-card-body">
            <dl class="tt-info-list">
              ${infoRow(t('pages.workItemDetail.rowProject'), project ? `<a href="#/projects/${encodeURIComponent(project.id)}">${escapeHtml(project.key)} - ${escapeHtml(project.name)}</a>` : escapeHtml(item.projectName || '-'))}
              ${infoRow(t('pages.workItemDetail.rowStatus'), canEdit && !item.archived ? moveControl : workItemStatusBadge(item))}
              ${infoRow(t('pages.workItemDetail.rowAssignee'), item.assigneeName ? escapeHtml(item.assigneeName) : escapeHtml(t('pages.workItemDetail.unassigned')))}
              ${infoRow(t('pages.workItemDetail.rowReporter'), escapeHtml(item.reporterName || t('pages.workItemDetail.unknown')))}
              ${infoRow(t('pages.workItemDetail.rowEpic'), item.epic ? `<a href="#/work-items/${encodeURIComponent(item.epic.id)}">${escapeHtml(item.epic.reference)} - ${escapeHtml(item.epic.title)}</a>` : '-')}
              ${infoRow(t('pages.workItemDetail.rowDependsOn'), dependencyLinks(dependencies))}
              ${infoRow(t('pages.workItemDetail.rowBlocksRequiredBy'), dependencyLinks(dependents))}
              ${infoRow(t('pages.workItemDetail.rowParentItem'), item.parent ? `<a href="#/work-items/${encodeURIComponent(item.parent.id)}">${escapeHtml(item.parent.reference)} - ${escapeHtml(item.parent.title)}</a>` : '-')}
              ${infoRow(t('pages.workItemDetail.rowSprint'), item.sprint ? `${escapeHtml(item.sprint.name)} <span class="small text-body-secondary">(${escapeHtml(item.sprint.status)})</span>` : escapeHtml(t('pages.workItemDetail.backlogNoSprint')))}
              ${infoRow(t('pages.workItemDetail.rowStoryPoints'), item.storyPoints !== null && item.storyPoints !== undefined ? escapeHtml(String(item.storyPoints)) : '-')}
              ${infoRow(t('pages.workItemDetail.rowEstimate'), item.estimateHours !== null && item.estimateHours !== undefined ? escapeHtml(formatHours(item.estimateHours)) : '-')}
              ${infoRow(t('pages.workItemDetail.rowRemaining'), item.remainingHours !== null && item.remainingHours !== undefined ? escapeHtml(formatHours(item.remainingHours)) : '-')}
              ${infoRow(t('pages.workItemDetail.rowStartDate'), escapeHtml(formatDate(item.startDate)))}
              ${infoRow(t('pages.workItemDetail.rowDueDate'), escapeHtml(formatDate(item.dueDate)))}
              ${infoRow(t('pages.workItemDetail.rowPhase'), escapeHtml(item.phase ? metaLabel('waterfallPhases', item.phase, item.phase) : '-'))}
              ${infoRow(t('pages.workItemDetail.rowCompleted'), escapeHtml(formatDate(item.completedAt)))}
              ${infoRow(t('pages.workItemDetail.rowUpdated'), escapeHtml(formatDateTime(item.updatedAt, store.timezone())))}
            </dl>
          </div>
        </section>
        <section class="tt-card">
          ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.quickLinksTitle'))}` })}
          <div class="tt-card-body d-flex flex-column gap-2">
            ${project ? `<a class="btn btn-outline-secondary btn-sm" href="#/projects/${encodeURIComponent(project.id)}/board"><i class="bi bi-kanban me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.openProjectBoard'))}</a>
            ${project.type === 'scrum' ? `<a class="btn btn-outline-secondary btn-sm" href="#/projects/${encodeURIComponent(project.id)}/planning"><i class="bi bi-calendar2-range me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.openSprintPlanning'))}</a>` : ''}
            <a class="btn btn-outline-secondary btn-sm" href="#/projects/${encodeURIComponent(project.id)}/standup"><i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.openDailyStandup'))}</a>
            <a class="btn btn-outline-secondary btn-sm" href="#/projects/${encodeURIComponent(project.id)}/ceremonies"><i class="bi bi-easel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.openCeremonies'))}</a>
            <a class="btn btn-outline-secondary btn-sm" href="#/portfolio/roadmap?projectId=${encodeURIComponent(project.id)}"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.openPortfolioRoadmap'))}</a>` : ''}
            ${item.sprint ? `<a class="btn btn-outline-secondary btn-sm" href="#/sprints/${encodeURIComponent(item.sprint.id)}/review"><i class="bi bi-clipboard-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.workItemDetail.openSprintReview'))}</a>` : ''}
          </div>
        </section>
      </div>
    </div>`;

  shell.contentEl.addEventListener('change', async (event) => {
    if (!event.target.matches('[data-move-status]')) return;
    try {
      const updated = await dataSource.moveWorkItem(item.id, { status: event.target.value });
      toast(t('pages.workItemDetail.movedToast', { reference: updated.reference || item.reference, status: metaLabel('workItemStatuses', updated.status || event.target.value, updated.status || event.target.value) }), { type: 'success', title: t('pages.workItemDetail.statusUpdatedTitle') });
      await reloadPage();
    } catch (error) { toast(error.message || t('pages.workItemDetail.moveFailedMessage'), { type: 'danger', title: t('pages.workItemDetail.moveFailedTitle') }); }
  });

  shell.app.addEventListener('click', async (event) => {
    const btn = event.target.closest('[data-action]');
    if (!btn) return;
    const action = btn.dataset.action;
    try {
      if (action === 'edit-item') {
        const updated = await openFormModal({
          title: t('pages.workItemDetail.editTitle', { reference: item.reference }),
          formName: 'work_item',
          values: workItemFormValues(item),
          submitLabel: t('pages.workItemDetail.saveWorkItem'),
          onSubmit: (values) => dataSource.updateWorkItem(item.id, values),
        });
        if (updated) { toast(t('pages.workItemDetail.updatedToast', { reference: item.reference }), { type: 'success', title: t('pages.workItemDetail.savedTitle') }); await reloadPage(); }
        return;
      }
      if (action === 'add-comment') {
        const textarea = shell.contentEl.querySelector('#wi-comment');
        const body = (textarea?.value || '').trim();
        if (!body) { toast(t('pages.workItemDetail.commentRequiredMessage'), { type: 'warning', title: t('pages.workItemDetail.commentRequiredTitle') }); textarea?.focus(); return; }
        await dataSource.addWorkItemComment(item.id, { body });
        toast(t('pages.workItemDetail.commentAddedToast'), { type: 'success', title: t('pages.workItemDetail.commentPostedTitle') });
        await reloadPage();
        return;
      }
      if (action === 'delete-item') {
        const ok = await confirmDialog({
          title: t('pages.workItemDetail.deleteConfirmTitle'),
          message: (item.children || []).length
            ? t('pages.workItemDetail.deleteConfirmMessageSubtasks', { reference: item.reference, title: item.title })
            : t('pages.workItemDetail.deleteConfirmMessage', { reference: item.reference, title: item.title }),
          confirmLabel: t('pages.workItemDetail.deleteConfirmLabel'),
        });
        if (!ok) return;
        await dataSource.deleteWorkItem(item.id);
        toast(t('pages.workItemDetail.deletedToast', { reference: item.reference }), { type: 'success' });
        window.location.hash = project ? `#/projects/${encodeURIComponent(project.id)}/backlog` : '#/projects';
      }
    } catch (error) { toast(error.message || t('pages.workItemDetail.actionFailed'), { type: 'danger', title: t('pages.workItemDetail.entity') }); }
  });
}
