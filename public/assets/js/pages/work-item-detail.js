/**
 * Work item detail: summary, acceptance criteria, planning fields, parent/epic
 * links, sub-tasks, comments and timeline. Edits, status moves, comments and
 * deletion use the work item API endpoints.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog, formatDateTime } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';
import {
  workItemTypeBadge, workItemStatusBadge, workItemPriorityBadge, workItemFormValues, formatDate, formatHours, emptyBlock,
} from '../ui/project-widgets.js';
import { infoRow, renderAlert, renderChip } from '../ui/components.js';
import { metaLabel } from '../ui/meta.js';


export async function renderWorkItemDetailPage(navCtx) {
  const id = navCtx.params.id;
  let item;
  try {
    item = await dataSource.getWorkItem(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: 'Unable to load work item', notFoundLabel: 'Work item', backHref: '#/projects', backLabel: 'Back to projects' });
    return;
  }
  if (!navCtx.isCurrent()) return;
  let project = null;
  try { project = await dataSource.getProject(item.projectId); } catch (error) { project = null; }
  if (!navCtx.isCurrent()) return;

  const perms = item.permissions || {};
  const canEdit = Boolean(perms.canEdit);
  const canDelete = Boolean(perms.canDelete);
  const canComment = Boolean(perms.canComment);
  const allowedStatuses = project?.allowedStatuses || ['backlog', 'ready', 'in_progress', 'review', 'done'];
  const statusMeta = store.list('workItemStatuses');
  const statusOptions = allowedStatuses.map((sid) => statusMeta.find((s) => s.id === sid) || { id: sid, label: sid.replace(/_/g, ' ') });

  const actions = [];
  if (project) actions.push(`<a class="btn btn-outline-secondary" href="#/projects/${encodeURIComponent(project.id)}/backlog"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Backlog</a>`);
  if (canEdit) actions.push('<button type="button" class="btn btn-primary" data-action="edit-item"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit</button>');
  if (canDelete) actions.push('<button type="button" class="btn btn-outline-danger" data-action="delete-item"><i class="bi bi-trash me-1" aria-hidden="true"></i>Delete</button>');

  const shell = renderShell({
    path: '/projects',
    title: item.title,
    subtitle: `${item.reference} · ${item.projectName || item.projectKey || ''}`,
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
    ? rows.map((dep) => `<div class="small mb-1" data-dependency-id="${escapeHtml(dep.id)}"><a class="tt-ticket-number me-1" href="#/work-items/${encodeURIComponent(dep.id)}">${escapeHtml(dep.reference)}</a><a href="#/work-items/${encodeURIComponent(dep.id)}">${escapeHtml(dep.title)}</a> ${workItemStatusBadge(dep)}${dep.projectKey ? ` <span class="tt-chip">${escapeHtml(dep.projectKey)}</span>` : ''}</div>`).join('')
    : '<span class="text-body-secondary">None</span>';
  const moveControl = canEdit ? `<select class="form-select form-select-sm" data-move-status aria-label="Move to status">
    ${statusOptions.map((s) => `<option value="${escapeHtml(s.id)}"${s.id === item.status ? ' selected' : ''}>${escapeHtml(s.label || s.id)}</option>`).join('')}
  </select>` : '';

  const commentHtml = comments.length ? comments.map((c) => `<div class="tt-work-comment mb-3" data-comment-id="${escapeHtml(c.id)}">
    <div class="d-flex flex-wrap justify-content-between gap-2 small text-body-secondary mb-1"><span><strong class="text-body">${escapeHtml(c.authorName || 'Unknown')}</strong>${c.authorRole ? ` <span class="tt-chip">${escapeHtml(String(c.authorRole).replace(/_/g, ' '))}</span>` : ''}</span><span>${escapeHtml(formatDateTime(c.createdAt, store.timezone()))}</span></div>
    <div class="tt-comment-box">${escapeHtml(c.body || '')}</div>
  </div>`).join('') : '<div class="small text-body-secondary">No comments yet.</div>';

  const crumbs = [`<a href="#/projects"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Projects</a>`];
  if (project) crumbs.push(`<a href="#/projects/${encodeURIComponent(project.id)}">${escapeHtml(project.key)} · ${escapeHtml(project.name || '')}</a>`);
  if (item.sprint) crumbs.push(`<a href="#/sprints/${encodeURIComponent(item.sprint.id)}/review">${escapeHtml(item.sprint.name)}</a>`);
  else if (project) crumbs.push(`<a href="#/projects/${encodeURIComponent(project.id)}/backlog">Backlog</a>`);
  if (item.epic) crumbs.push(`<a href="#/work-items/${encodeURIComponent(item.epic.id)}">${escapeHtml(item.epic.reference)} · ${escapeHtml(item.epic.title)}</a>`);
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
              ${item.archived ? badge('Archived · read-only', 'secondary', 'bi-archive') : ''}
              ${item.isDone ? badge('Done', 'success', 'bi-check2-circle') : ''}
              ${item.dependencyBlocked ? badge('Blocked by dependency', 'danger', 'bi-link-45deg') : ''}
              ${item.phase ? badge(metaLabel('waterfallPhases', item.phase, item.phase), 'warning', 'bi-water') : ''}
            </div>
            <h2 class="h4 fw-bold mb-2">${escapeHtml(item.title)}</h2>
            <p class="small text-body-secondary mb-3"><span class="tt-mono">${escapeHtml(item.reference)}</span>${item.projectName ? ` · ${escapeHtml(item.projectName)}` : ''} · created by ${escapeHtml(item.reporterName || 'Unknown')}</p>
            ${labels ? `<div class="d-flex flex-wrap gap-2 mb-3">${labels}</div>` : ''}
            <div class="mb-1 small text-body-secondary">Description</div>
            <div class="tt-prose mb-4">${item.description ? escapeHtml(item.description) : '<span class="text-body-secondary">No description provided.</span>'}</div>
            <div class="small text-body-secondary">Acceptance criteria</div>
            <div class="tt-prose mb-0">${item.acceptanceCriteria ? escapeHtml(item.acceptanceCriteria) : '<span class="text-body-secondary">No acceptance criteria recorded.</span>'}</div>
          </div>
        </section>
        ${children.length ? `<section class="tt-card mb-4" aria-labelledby="wi-children"><div class="tt-card-head"><h2 class="tt-card-title" id="wi-children"><i class="bi bi-list-nested" aria-hidden="true"></i>Sub-tasks <span class="tt-chip">${escapeHtml(String(children.length))}</span></h2></div><div class="tt-card-body">${children.map((child) => `<div class="d-flex flex-wrap justify-content-between gap-2 align-items-center py-2 border-bottom"><div><a class="tt-ticket-number me-2" href="#/work-items/${encodeURIComponent(child.id)}">${escapeHtml(child.reference)}</a><a class="fw-semibold" href="#/work-items/${encodeURIComponent(child.id)}">${escapeHtml(child.title)}</a></div><div class="d-flex gap-1 align-items-center">${badge(child.type || 'subtask', 'secondary')} ${workItemStatusBadge(child)}</div></div>`).join('')}</div></section>` : ''}
        <section class="tt-card mb-4" aria-labelledby="wi-comments">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="wi-comments"><i class="bi bi-chat-left-text" aria-hidden="true"></i>Comments ${renderChip({ contentHtml: `${escapeHtml(String(comments.length))}` })}</h2><p class="tt-card-subtitle">Discussion and decisions recorded against this work item.</p></div></div>
          <div class="tt-card-body">
            ${commentHtml}
            ${canComment ? `<div class="tt-comment-composer mt-3 flex-column align-items-stretch gap-2">
              <label class="form-label small fw-semibold mb-0" for="wi-comment">Add a comment</label>
              <textarea class="form-control" id="wi-comment" rows="3" maxlength="4000" placeholder="Share an update, question or decision"></textarea>
              <div class="d-flex justify-content-end"><button type="button" class="btn btn-primary btn-sm" data-action="add-comment"><i class="bi bi-send me-1" aria-hidden="true"></i>Post comment</button></div>
            </div>` : renderAlert({ tone: "secondary", icon: "bi-lock", className: "mb-0 mt-3", contentHtml: "Comments are read-only for your role." })}
          </div>
        </section>
        <section class="tt-card" aria-labelledby="wi-timeline">
          <div class="tt-card-head"><h2 class="tt-card-title" id="wi-timeline"><i class="bi bi-clock-history" aria-hidden="true"></i>Timeline</h2></div>
          <div class="tt-card-body">${events.length ? events.map((e) => `<div class="small mb-2 d-flex gap-2"><span class="text-body-secondary text-nowrap">${escapeHtml(formatDateTime(e.at, store.timezone()))}</span><span><strong>${escapeHtml(e.actorName || 'System')}</strong> — ${escapeHtml(e.message || '')}</span></div>`).join('') : '<span class="small text-body-secondary">No timeline events yet.</span>'}</div>
        </section>
      </div>
      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="wi-details">
          <div class="tt-card-head"><h2 class="tt-card-title" id="wi-details"><i class="bi bi-info-circle" aria-hidden="true"></i>Planning details</h2></div>
          <div class="tt-card-body">
            <dl class="tt-info-list">
              ${infoRow('Project', project ? `<a href="#/projects/${encodeURIComponent(project.id)}">${escapeHtml(project.key)} · ${escapeHtml(project.name)}</a>` : escapeHtml(item.projectName || '—'))}
              ${infoRow('Status', canEdit && !item.archived ? moveControl : workItemStatusBadge(item))}
              ${infoRow('Assignee', item.assigneeName ? escapeHtml(item.assigneeName) : 'Unassigned')}
              ${infoRow('Reporter', escapeHtml(item.reporterName || 'Unknown'))}
              ${infoRow('Epic', item.epic ? `<a href="#/work-items/${encodeURIComponent(item.epic.id)}">${escapeHtml(item.epic.reference)} · ${escapeHtml(item.epic.title)}</a>` : '—')}
              ${infoRow('Depends on', dependencyLinks(dependencies))}
              ${infoRow('Blocks / required by', dependencyLinks(dependents))}
              ${infoRow('Parent item', item.parent ? `<a href="#/work-items/${encodeURIComponent(item.parent.id)}">${escapeHtml(item.parent.reference)} · ${escapeHtml(item.parent.title)}</a>` : '—')}
              ${infoRow('Sprint', item.sprint ? `${escapeHtml(item.sprint.name)} <span class="small text-body-secondary">(${escapeHtml(item.sprint.status)})</span>` : 'Backlog (no sprint)')}
              ${infoRow('Story points', item.storyPoints !== null && item.storyPoints !== undefined ? escapeHtml(String(item.storyPoints)) : '—')}
              ${infoRow('Estimate', item.estimateHours !== null && item.estimateHours !== undefined ? escapeHtml(formatHours(item.estimateHours)) : '—')}
              ${infoRow('Remaining', item.remainingHours !== null && item.remainingHours !== undefined ? escapeHtml(formatHours(item.remainingHours)) : '—')}
              ${infoRow('Start date', escapeHtml(formatDate(item.startDate)))}
              ${infoRow('Due date', escapeHtml(formatDate(item.dueDate)))}
              ${infoRow('Phase', escapeHtml(item.phase ? metaLabel('waterfallPhases', item.phase, item.phase) : '—'))}
              ${infoRow('Completed', escapeHtml(formatDate(item.completedAt)))}
              ${infoRow('Updated', escapeHtml(formatDateTime(item.updatedAt, store.timezone())))}
            </dl>
          </div>
        </section>
        <section class="tt-card">
          <div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-diagram-3" aria-hidden="true"></i>Quick links</h2></div>
          <div class="tt-card-body d-flex flex-column gap-2">
            ${project ? `<a class="btn btn-outline-secondary btn-sm" href="#/projects/${encodeURIComponent(project.id)}/board"><i class="bi bi-kanban me-1" aria-hidden="true"></i>Open project board</a>
            ${project.type === 'scrum' ? `<a class="btn btn-outline-secondary btn-sm" href="#/projects/${encodeURIComponent(project.id)}/planning"><i class="bi bi-calendar2-range me-1" aria-hidden="true"></i>Open sprint planning</a>` : ''}
            <a class="btn btn-outline-secondary btn-sm" href="#/projects/${encodeURIComponent(project.id)}/standup"><i class="bi bi-people me-1" aria-hidden="true"></i>Open daily standup</a>
            <a class="btn btn-outline-secondary btn-sm" href="#/projects/${encodeURIComponent(project.id)}/ceremonies"><i class="bi bi-easel me-1" aria-hidden="true"></i>Open ceremonies</a>
            <a class="btn btn-outline-secondary btn-sm" href="#/portfolio/roadmap?projectId=${encodeURIComponent(project.id)}"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>Open portfolio roadmap</a>` : ''}
            ${item.sprint ? `<a class="btn btn-outline-secondary btn-sm" href="#/sprints/${encodeURIComponent(item.sprint.id)}/review"><i class="bi bi-clipboard-check me-1" aria-hidden="true"></i>Open sprint review</a>` : ''}
          </div>
        </section>
      </div>
    </div>`;

  shell.contentEl.addEventListener('change', async (event) => {
    if (!event.target.matches('[data-move-status]')) return;
    try {
      const updated = await dataSource.moveWorkItem(item.id, { status: event.target.value });
      toast(`${updated.reference || item.reference} moved to ${metaLabel('workItemStatuses', updated.status || event.target.value, updated.status || event.target.value)}.`, { type: 'success', title: 'Status updated' });
      location.reload();
    } catch (error) { toast(error.message || 'Unable to move work item.', { type: 'danger', title: 'Move failed' }); }
  });

  shell.app.addEventListener('click', async (event) => {
    const btn = event.target.closest('[data-action]');
    if (!btn) return;
    const action = btn.dataset.action;
    try {
      if (action === 'edit-item') {
        const updated = await openFormModal({
          title: `Edit ${item.reference}`,
          formName: 'work_item',
          values: workItemFormValues(item),
          submitLabel: 'Save work item',
          onSubmit: (values) => dataSource.updateWorkItem(item.id, values),
        });
        if (updated) { toast(`${item.reference} updated.`, { type: 'success', title: 'Saved' }); location.reload(); }
        return;
      }
      if (action === 'add-comment') {
        const textarea = shell.contentEl.querySelector('#wi-comment');
        const body = (textarea?.value || '').trim();
        if (!body) { toast('Enter a comment before posting.', { type: 'warning', title: 'Comment required' }); textarea?.focus(); return; }
        await dataSource.addWorkItemComment(item.id, { body });
        toast('Comment added.', { type: 'success', title: 'Comment posted' });
        location.reload();
        return;
      }
      if (action === 'delete-item') {
        const ok = await confirmDialog({
          title: 'Delete work item?',
          message: `${item.reference} · ${item.title} will be permanently deleted${(item.children || []).length ? ', along with its sub-tasks' : ''}. This cannot be undone.`,
          confirmLabel: 'Delete work item',
        });
        if (!ok) return;
        await dataSource.deleteWorkItem(item.id);
        toast(`${item.reference} deleted.`, { type: 'success' });
        window.location.hash = project ? `#/projects/${encodeURIComponent(project.id)}/backlog` : '#/projects';
      }
    } catch (error) { toast(error.message || 'Action failed.', { type: 'danger', title: 'Work item' }); }
  });
}
