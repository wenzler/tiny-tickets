/**
 * Project backlog: epics, prioritised work items and sprint buckets. Supports
 * client-side type/status/keyword filtering and data-driven create/edit forms.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';
import {
  projectHeaderHtml, workItemRowHtml, workItemFormValues, emptyBlock, workItemStatusBadge,
} from '../ui/project-widgets.js';
import { renderFilterBar, renderAlert, renderChip } from '../ui/components.js';
import { t } from '../i18n/messages.js';

const WORK_ITEM_TYPE_KEYS = {
  epic: 'domain.workItem.type.epic',
  story: 'pages.projectBacklog.typeStory',
  task: 'domain.workItem.type.task',
  bug: 'domain.workItem.type.bug',
  subtask: 'domain.workItem.type.subtask',
};

const WORK_ITEM_STATUS_KEYS = {
  backlog: 'pages.projectBacklog.statusBacklog',
  ready: 'pages.projectBacklog.statusReady',
  in_progress: 'pages.projectBacklog.statusInProgress',
  review: 'pages.projectBacklog.statusReview',
  done: 'pages.projectBacklog.statusDone',
};

export async function renderProjectBacklogPage(navCtx) {
  const reloadPage = () => renderProjectBacklogPage(navCtx);
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getProjectBacklog(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: t('pages.projectBacklog.unableLoad'), notFoundLabel: t('pages.projectBacklog.notFoundProject'), backHref: '#/projects', backLabel: t('pages.projectBacklog.backToProjects') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const project = data.project;
  const accessSource = project?.access ? project : data;
  const canWork = canOperation('project', 'work', accessSource, { capabilityFallback: ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage'] }) && !project.archived;
  const items = data.items || [];
  const epics = data.epics || [];
  const shell = renderShell({
    path: '/projects',
    title: t('pages.projectBacklog.title', { name: project.name }),
    subtitle: t('pages.projectBacklog.subtitle'),
    actionsHtml: canWork ? `<button type="button" class="btn btn-primary" data-action="new-item"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectBacklog.newWorkItem'))}</button>` : '',
    contentHtml: '',
  });

  const renderList = () => `${epics.length ? `<section class="mb-4">
    <h2 class="tt-section-title"><i class="bi bi-lightning-charge" aria-hidden="true"></i>${escapeHtml(t('pages.projectBacklog.epicsHeading'))} ${renderChip({ label: String(epics.length) })}</h2>
    <div class="tt-pm-epic-grid">${epics.map((epic) => `<article class="tt-card tt-pm-epic-card">
      <div class="tt-card-body">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
          <a class="tt-ticket-number" href="#/work-items/${encodeURIComponent(epic.id)}">${escapeHtml(epic.reference)}</a>
          ${workItemStatusBadge(epic)}
          ${renderChip({ contentHtml: `<i class="bi bi-diamond" aria-hidden="true"></i>${escapeHtml(t('pages.projectBacklog.pointsChip', { points: epic.storyPoints ?? 0 }))}` })}
        </div>
        <a class="tt-change-card-title d-block mb-1" href="#/work-items/${encodeURIComponent(epic.id)}">${escapeHtml(epic.title)}</a>
        ${epic.description ? `<p class="small text-body-secondary mb-2">${escapeHtml(epic.description)}</p>` : ''}
        ${epic.assigneeName ? `<div class="small"><i class="bi bi-person me-1" aria-hidden="true"></i>${escapeHtml(epic.assigneeName)}</div>` : ''}
        ${epic.dueDate ? `<div class="small text-body-secondary"><i class="bi bi-calendar-event me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectBacklog.due', { date: epic.dueDate }))}</div>` : ''}
        ${canWork ? `<button type="button" class="btn btn-sm btn-outline-secondary mt-2" data-edit-item="${escapeHtml(epic.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectBacklog.editEpic'))}</button>` : ''}
      </div>
    </article>`).join('')}</div>
  </section>` : ''}
  <section>
    <h2 class="tt-section-title"><i class="bi bi-list-task" aria-hidden="true"></i>${escapeHtml(t('pages.projectBacklog.workItemsHeading'))} ${renderChip({ dataAttrs: {"data-backlog-count": ""}, contentHtml: `${escapeHtml(String(items.length))}` })}</h2>
    <div class="tt-card"><div class="tt-card-body" data-backlog-items></div></div>
  </section>`;

  const activeSprint = (data.sprints || []).find((s) => s.status === 'active') || null;
  renderProjectSidebar(shell, project, 'backlog', { sprint: activeSprint ? { id: activeSprint.id, name: activeSprint.name } : null });
  const workItemTypes = data.capabilities?.workItemTypes || ['epic', 'story', 'task', 'bug', 'subtask'];
  const typeOptions = workItemTypes.map((type) => {
    const key = WORK_ITEM_TYPE_KEYS[type];
    const label = key ? t(key) : (type ? type[0].toUpperCase() + type.slice(1) : '');
    return `<option value="${escapeHtml(type)}">${escapeHtml(label)}</option>`;
  }).join('');
  const statusOptions = ['backlog', 'ready', 'in_progress', 'review', 'done'].map((status) => `<option value="${status}">${escapeHtml(t(WORK_ITEM_STATUS_KEYS[status]))}</option>`).join('');
  shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'backlog')}
    ${project.archived ? renderAlert({ tone: "secondary", icon: "bi-archive", contentHtml: escapeHtml(t('pages.projectBacklog.archivedReadOnly')) }) : ''}
    ${renderFilterBar({ ariaLabel: t('pages.projectBacklog.filterAria'), filtersHtml: `      <div class="tt-filter"><label for="backlog-type">${escapeHtml(t('catalogue.fields.fieldType'))}</label><select class="form-select" id="backlog-type"><option value="">${escapeHtml(t('pages.projectBacklog.allTypes'))}</option>${typeOptions}</select></div>
      <div class="tt-filter"><label for="backlog-status">${escapeHtml(t('pages.routing.colStatus'))}</label><select class="form-select" id="backlog-status"><option value="">${escapeHtml(t('pages.tickets.allStatuses'))}</option>${statusOptions}</select></div>
      <div class="tt-filter tt-filter-grow"><label for="backlog-search">${escapeHtml(t('pages.projects.searchLabel'))}</label><input class="form-control" id="backlog-search" type="search" placeholder="${escapeHtml(t('pages.projectBacklog.searchPlaceholder'))}"></div>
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
      itemsHost.innerHTML = emptyBlock('bi-inbox', t('pages.projectBacklog.emptyTitle'), canWork ? t('pages.projectBacklog.emptyMessageCanWork') : t('pages.projectBacklog.emptyMessageReadOnly'));
      return;
    }
    itemsHost.innerHTML = filtered.map((item) => workItemRowHtml(item, {
      showProject: false,
      actionsHtml: canWork ? `<a class="btn btn-sm btn-outline-secondary" href="#/work-items/${encodeURIComponent(item.id)}">${escapeHtml(t('pages.projectBacklog.actionOpen'))}</a><button type="button" class="btn btn-sm btn-outline-secondary" data-edit-item="${escapeHtml(item.id)}"><i class="bi bi-pencil" aria-hidden="true"></i><span class="visually-hidden">${escapeHtml(t('pages.knowledge.editTitle', { reference: item.reference }))}</span></button>` : `<a class="btn btn-sm btn-outline-secondary" href="#/work-items/${encodeURIComponent(item.id)}">${escapeHtml(t('pages.projectBacklog.actionOpen'))}</a>`,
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
          title: t('pages.projectBacklog.newItemTitle', { key: project.key }),
          formName: 'work_item',
          values: { type: 'story', status: 'backlog', priority: 'medium' },
          submitLabel: t('pages.projectBacklog.createSubmit'),
          onSubmit: (values) => dataSource.createWorkItem(project.id, values),
        });
        if (created) { toast(t('pages.projectBacklog.createdToast', { reference: created.reference }), { type: 'success', title: t('pages.projectBacklog.createdTitle') }); await reloadPage(); }
      } catch (error) { toast(error.message || t('pages.projectBacklog.createFailedMessage'), { type: 'danger', title: t('pages.routing.createFailedTitle') }); }
      return;
    }
    const editBtn = event.target.closest('[data-edit-item]');
    if (!editBtn) return;
    const item = itemById(editBtn.dataset.editItem);
    if (!item) return;
    try {
      const updated = await openFormModal({
        title: t('pages.knowledge.editTitle', { reference: item.reference }),
        formName: 'work_item',
        values: workItemFormValues(item),
        submitLabel: t('pages.projectBacklog.saveSubmit'),
        onSubmit: (values) => dataSource.updateWorkItem(item.id, values),
      });
      if (updated) { toast(t('pages.projectBacklog.updatedToast', { reference: item.reference }), { type: 'success', title: t('pages.projectBacklog.savedTitle') }); await reloadPage(); }
    } catch (error) { toast(error.message || t('pages.projectBacklog.updateFailedMessage'), { type: 'danger', title: t('pages.projectBacklog.updateFailedTitle') }); }
  });
}
