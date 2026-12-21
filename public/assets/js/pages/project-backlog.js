/**
 * Project backlog: epics, prioritised work items and sprint buckets. Supports
 * client-side type/status/keyword filtering and data-driven create/edit forms.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';
import {
  projectHeaderHtml, workItemRowHtml, workItemFormValues, emptyBlock, workItemStatusBadge,
} from '../ui/project-widgets.js';
import { renderFilterBar, renderAlert, renderChip } from '../ui/components.js';

export async function renderProjectBacklogPage(navCtx) {
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getProjectBacklog(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: 'Unable to load backlog', notFoundLabel: 'Project', backHref: '#/projects', backLabel: 'Back to projects' });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const project = data.project;
  const canWork = data.permissions ? Boolean(data.permissions.canWork) : ((store.can('app:scope_crepe:projects.work') || store.can('app:scope_crepe:projects.manage')) && !project.archived);
  const items = data.items || [];
  const epics = data.epics || [];
  const shell = renderShell({
    path: '/projects',
    title: `${project.name} backlog`,
    subtitle: 'Epics, user stories, tasks and bugs waiting to be scheduled.',
    actionsHtml: canWork ? '<button type="button" class="btn btn-primary" data-action="new-item"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New work item</button>' : '',
    contentHtml: '',
  });

  const renderList = () => `${epics.length ? `<section class="mb-4">
    <h2 class="tt-section-title"><i class="bi bi-lightning-charge" aria-hidden="true"></i>Epics <span class="tt-chip">${escapeHtml(String(epics.length))}</span></h2>
    <div class="tt-pm-epic-grid">${epics.map((epic) => `<article class="tt-card tt-pm-epic-card">
      <div class="tt-card-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
          <a class="tt-ticket-number" href="#/work-items/${encodeURIComponent(epic.id)}">${escapeHtml(epic.reference)}</a>
          ${workItemStatusBadge(epic)}
          ${renderChip({ contentHtml: `<i class="bi bi-diamond" aria-hidden="true"></i>${escapeHtml(String(epic.storyPoints ?? 0))} pts` })}
        </div>
        <a class="tt-change-card-title d-block mb-1" href="#/work-items/${encodeURIComponent(epic.id)}">${escapeHtml(epic.title)}</a>
        ${epic.description ? `<p class="small text-body-secondary mb-2">${escapeHtml(epic.description)}</p>` : ''}
        ${epic.assigneeName ? `<div class="small"><i class="bi bi-person me-1" aria-hidden="true"></i>${escapeHtml(epic.assigneeName)}</div>` : ''}
        ${epic.dueDate ? `<div class="small text-body-secondary"><i class="bi bi-calendar-event me-1" aria-hidden="true"></i>Due ${escapeHtml(epic.dueDate)}</div>` : ''}
        ${canWork ? `<button type="button" class="btn btn-sm btn-outline-secondary mt-2" data-edit-item="${escapeHtml(epic.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit epic</button>` : ''}
      </div>
    </article>`).join('')}</div>
  </section>` : ''}
  <section>
    <h2 class="tt-section-title"><i class="bi bi-list-task" aria-hidden="true"></i>Work items ${renderChip({ dataAttrs: {"data-backlog-count": ""}, contentHtml: `${escapeHtml(String(items.length))}` })}</h2>
    <div class="tt-card"><div class="tt-card-body" data-backlog-items></div></div>
  </section>`;

  const activeSprint = (data.sprints || []).find((s) => s.status === 'active') || null;
  renderProjectSidebar(shell, project, 'backlog', { sprint: activeSprint ? { id: activeSprint.id, name: activeSprint.name } : null });
  shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'backlog')}
    ${project.archived ? renderAlert({ tone: "secondary", icon: "bi-archive", contentHtml: "Archived projects are read-only." }) : ''}
    ${renderFilterBar({ ariaLabel: "Filter work items", filtersHtml: `      <div class="tt-filter"><label for="backlog-type">Type</label><select class="form-select" id="backlog-type"><option value="">All types</option>${(data.capabilities?.workItemTypes || ['epic', 'story', 'task', 'bug', 'subtask']).map((t) => `<option value="${t}">${escapeHtml(t === 'subtask' ? 'Sub-task' : t[0].toUpperCase() + t.slice(1))}</option>`).join('')}</select></div>
      <div class="tt-filter"><label for="backlog-status">Status</label><select class="form-select" id="backlog-status"><option value="">All statuses</option>${['backlog', 'ready', 'in_progress', 'review', 'done'].map((s) => `<option value="${s}">${escapeHtml(s.replace(/_/g, ' '))}</option>`).join('')}</select></div>
      <div class="tt-filter tt-filter-grow"><label for="backlog-search">Search</label><input class="form-control" id="backlog-search" type="search" placeholder="Reference or title"></div>
    ` })}
    <div data-backlog-groups>${renderList()}</div>`;

  const itemsHost = shell.contentEl.querySelector('[data-backlog-items]');
  const countChip = shell.contentEl.querySelector('[data-backlog-count]');
  const renderItems = () => {
    const type = shell.contentEl.querySelector('#backlog-type').value;
    const status = shell.contentEl.querySelector('#backlog-status').value;
    const search = shell.contentEl.querySelector('#backlog-search').value.trim().toLowerCase();
    const filtered = items.filter((item) => (!type || item.type === type)
      && (!status || item.status === status)
      && (!search || `${item.reference} ${item.title} ${item.description || ''}`.toLowerCase().includes(search)));
    countChip.textContent = String(filtered.length);
    if (!filtered.length) {
      itemsHost.innerHTML = emptyBlock('bi-inbox', 'No work items match', canWork ? 'Create a work item or adjust the filters.' : 'No work items matched the selected filters.');
      return;
    }
    itemsHost.innerHTML = filtered.map((item) => workItemRowHtml(item, {
      showProject: false,
      actionsHtml: canWork ? `<a class="btn btn-sm btn-outline-secondary" href="#/work-items/${encodeURIComponent(item.id)}">Open</a><button type="button" class="btn btn-sm btn-outline-secondary" data-edit-item="${escapeHtml(item.id)}"><i class="bi bi-pencil" aria-hidden="true"></i><span class="visually-hidden">Edit ${escapeHtml(item.reference)}</span></button>` : `<a class="btn btn-sm btn-outline-secondary" href="#/work-items/${encodeURIComponent(item.id)}">Open</a>`,
    })).join('');
  };
  renderItems();

  shell.contentEl.addEventListener('change', (event) => {
    if (['backlog-type', 'backlog-status'].includes(event.target.id)) renderItems();
  });
  shell.contentEl.addEventListener('input', (event) => {
    if (event.target.id === 'backlog-search') renderItems();
  });

  const itemById = (itemId) => items.find((i) => i.id === itemId);
  shell.app.addEventListener('click', async (event) => {
    const newBtn = event.target.closest('[data-action="new-item"]');
    if (newBtn) {
      try {
        const created = await openFormModal({
          title: `New work item in ${project.key}`,
          formName: 'work_item',
          values: { type: 'story', status: 'backlog', priority: 'medium' },
          submitLabel: 'Create work item',
          onSubmit: (values) => dataSource.createWorkItem(project.id, values),
        });
        if (created) { toast(`${created.reference} created.`, { type: 'success', title: 'Work item created' }); location.reload(); }
      } catch (error) { toast(error.message || 'Unable to create work item.', { type: 'danger', title: 'Create failed' }); }
      return;
    }
    const editBtn = event.target.closest('[data-edit-item]');
    if (!editBtn) return;
    const item = itemById(editBtn.dataset.editItem);
    if (!item) return;
    try {
      const updated = await openFormModal({
        title: `Edit ${item.reference}`,
        formName: 'work_item',
        values: workItemFormValues(item),
        submitLabel: 'Save work item',
        onSubmit: (values) => dataSource.updateWorkItem(item.id, values),
      });
      if (updated) { toast(`${item.reference} updated.`, { type: 'success', title: 'Saved' }); location.reload(); }
    } catch (error) { toast(error.message || 'Unable to update work item.', { type: 'danger', title: 'Update failed' }); }
  });
}
