/**
 * Delivery board: status columns respecting methodology capabilities and
 * Kanban WIP limits, with quick status moves and drag/drop where available.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderProjectSidebar } from '../ui/plugin-sidebar.js';
import { projectHeaderHtml, workItemTypeBadge, workItemPriorityBadge, emptyBlock, workItemFormValues, formatHours } from '../ui/project-widgets.js';
import { metaLabel } from '../ui/meta.js';
import { renderAlert, renderChip, renderLinkChip } from '../ui/components.js';
import { t } from '../i18n/messages.js';

function boardCard(item, canWork, allStatuses, currentColumnId) {
  const meta = [];
  if (item.assigneeName) meta.push(`${renderChip({ contentHtml: `<i class="bi bi-person" aria-hidden="true"></i>${escapeHtml(item.assigneeName)}` })}`);
  if (item.storyPoints !== null && item.storyPoints !== undefined) meta.push(`${renderChip({ contentHtml: `<i class="bi bi-diamond" aria-hidden="true"></i>${escapeHtml(t('pages.projectBoard.pointsChip', { points: item.storyPoints }))}` })}`);
  if (item.estimateHours !== null && item.estimateHours !== undefined) meta.push(`${renderChip({ contentHtml: `<i class="bi bi-clock" aria-hidden="true"></i>${escapeHtml(formatHours(item.estimateHours))}` })}`);
  if (item.epicReference) meta.push(`${renderChip({ title: "escapeHtml(item.epicTitle || '')", contentHtml: `<i class="bi bi-lightning-charge" aria-hidden="true"></i>${escapeHtml(item.epicReference)}` })}`);
  if (item.phase) meta.push(`${renderChip({ contentHtml: `<i class="bi bi-water" aria-hidden="true"></i>${escapeHtml(metaLabel('waterfallPhases', item.phase, item.phase))}` })}`);
  const move = canWork ? `<select class="form-select form-select-sm tt-board-move" data-move-item="${escapeHtml(item.id)}" aria-label="${escapeHtml(t('pages.projectBoard.moveAria', { reference: item.reference }))}">
    ${allStatuses.map((s) => `<option value="${escapeHtml(s.id)}"${s.id === currentColumnId ? ' selected' : ''}>${escapeHtml(s.label)}</option>`).join('')}
  </select>` : '';
  return `<article class="tt-board-card" draggable="${canWork ? 'true' : 'false'}" data-board-item="${escapeHtml(item.id)}">
    <div class="d-flex flex-wrap align-items-center gap-1 mb-1">
      <a class="tt-ticket-number" href="#/work-items/${encodeURIComponent(item.id)}">${escapeHtml(item.reference)}</a>
      ${workItemTypeBadge(item)}
      ${workItemPriorityBadge(item)}
    </div>
    <a class="tt-board-card-title" href="#/work-items/${encodeURIComponent(item.id)}">${escapeHtml(item.title)}</a>
    ${meta.length ? `<div class="tt-work-item-meta mt-2">${meta.join('')}</div>` : ''}
    ${canWork ? `<div class="mt-2 d-flex gap-2 align-items-center"><div class="flex-grow-1">${move}</div><button type="button" class="btn btn-sm btn-outline-secondary" data-edit-item-btn="${escapeHtml(item.id)}" title="${escapeHtml(t('pages.projectBoard.editItemTitle'))}" aria-label="${escapeHtml(t('pages.knowledge.editTitle', { reference: item.reference }))}"><i class="bi bi-pencil" aria-hidden="true"></i></button></div>` : ''}
  </article>`;
}

export async function renderProjectBoardPage(navCtx) {
  const reloadPage = () => renderProjectBoardPage(navCtx);
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getProjectBoard(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/projects', title: t('pages.projectBoard.unableLoad'), notFoundLabel: t('pages.projectBoard.notFoundProject'), backHref: '#/projects', backLabel: t('pages.projectBoard.backToProjects') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const project = data.project;
  const accessSource = project?.access ? project : data;
  const canWork = canOperation('project', 'work', accessSource, { capabilityFallback: ['app:scope_crepe:projects.work', 'app:scope_crepe:projects.manage'] }) && !project.archived;
  const columns = data.columns || [];
  const allStatuses = data.statuses || [];
  const shell = renderShell({
    path: '/projects',
    title: t('pages.projectBoard.title', { name: project.name }),
    subtitle: t('pages.projectBoard.subtitle'),
    actionsHtml: canWork ? `<button type="button" class="btn btn-primary" data-action="new-item"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectBoard.newWorkItem'))}</button>` : '',
    contentHtml: '',
  });

  const active = data.activeSprint;
  const supportsSprints = project.type === 'scrum';
  let body = '';
  if (supportsSprints && !active) {
    body = `<div class="tt-card"><div class="tt-card-body">${emptyBlock('bi-calendar2-range', t('pages.projectBoard.noActiveSprintTitle'), t('pages.projectBoard.noActiveSprintMessage'))}<div class="text-center"><a class="btn btn-primary" href="#/projects/${encodeURIComponent(project.id)}/planning"><i class="bi bi-calendar2-range me-1" aria-hidden="true"></i>${escapeHtml(t('pages.projectBoard.openPlanning'))}</a></div></div></div>`;
  } else {
    body = `<div class="tt-board" data-board>
      ${columns.map((col) => `<section class="tt-board-column${col.overLimit ? ' is-over-limit' : ''}" data-column="${escapeHtml(col.id)}" aria-label="${escapeHtml(t('pages.projectBoard.columnAria', { label: col.label }))}">
        <header class="tt-board-column-head">
          <div class="d-flex align-items-center gap-2 min-w-0">
            <span class="tt-board-column-dot bg-${escapeHtml(col.color || 'secondary')}"></span>
            <h2 class="tt-board-column-title">${escapeHtml(col.label)}</h2>
            ${renderChip({ contentHtml: `${escapeHtml(String(col.count ?? 0))}${col.wipLimit ? ` / ${escapeHtml(String(col.wipLimit))}` : ''}` })}
            ${col.overLimit ? badge(t('pages.projectBoard.overWipLimit'), 'danger', 'bi-exclamation-triangle') : ''}
          </div>
          <div class="small text-body-secondary mt-1">${escapeHtml(col.description || '')}${col.points ? escapeHtml(t('pages.projectBoard.pointsSuffix', { points: col.points })) : ''}</div>
        </header>
        <div class="tt-board-column-body" data-column-body="${escapeHtml(col.id)}">
          ${(col.items || []).length ? col.items.map((item) => boardCard(item, canWork, allStatuses, col.id)).join('') : `<div class="tt-board-empty">${escapeHtml(t('pages.projectBoard.columnEmpty'))}</div>`}
        </div>
      </section>`).join('')}
    </div>
    ${(data.columns || []).flatMap((c) => c.items || []).length === 0 ? `<div class="tt-card mt-3"><div class="tt-card-body">${emptyBlock('bi-kanban', t('pages.projectBoard.boardEmptyTitle'), canWork ? t('pages.projectBoard.boardEmptyMessageCanWork') : t('pages.projectBoard.boardEmptyMessageOther'))}</div></div>` : ''}`;
  }

  renderProjectSidebar(shell, project, 'board', { sprint: data.activeSprint ? { id: data.activeSprint.id, name: data.activeSprint.name } : null });
  const boardKindLabel = data.capabilities?.sprints ? t('pages.projectBoard.boardKindScrum') : (project.type === 'kanban' ? t('pages.projectBoard.boardKindKanban') : t('pages.projectBoard.boardKindWaterfall'));
  shell.contentEl.innerHTML = `${projectHeaderHtml(project, 'board')}
    ${project.archived ? renderAlert({ tone: "secondary", icon: "bi-archive", contentHtml: escapeHtml(t('pages.projectBoard.archivedReadOnly')) }) : ''}
    <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
      ${data.activeSprint ? badge(t('pages.projectBoard.activeSprintBadge', { name: active.name }), 'primary', 'bi-lightning-charge') : badge(boardKindLabel, 'info', 'bi-kanban')}
      ${renderChip({ contentHtml: `<i class="bi bi-list-check" aria-hidden="true"></i>${escapeHtml(t('pages.projectBoard.itemCountBoard', { count: data.total ?? 0 }))}` })}
      ${Number(data.unboarded || 0) > 0 ? `${renderLinkChip({ href: `#/projects/${encodeURIComponent(project.id)}/backlog`, contentHtml: `<i class="bi bi-inbox" aria-hidden="true"></i>${escapeHtml(t('pages.projectBoard.inBacklogChip', { count: data.unboarded }))}` })}` : ''}
      ${project.type === 'kanban' && Object.keys(project.wipLimits || {}).length ? renderChip({ contentHtml: `<i class="bi bi-speedometer2" aria-hidden="true"></i>${escapeHtml(t('pages.projectBoard.wipLimitsActive'))}` }) : ''}
    </div>${body}`;

  const showEdit = async (itemId) => {
    const item = columns.flatMap((c) => c.items || []).find((i) => i.id === itemId);
    if (!item) return;
    try {
      const updated = await openFormModal({
        title: t('pages.knowledge.editTitle', { reference: item.reference }),
        formName: 'work_item',
        values: workItemFormValues(item),
        submitLabel: t('pages.projectBoard.saveSubmit'),
        onSubmit: (values) => dataSource.updateWorkItem(item.id, values),
      });
      if (updated) { toast(t('pages.projectBoard.updatedToast', { reference: item.reference }), { type: 'success', title: t('pages.projectBoard.savedTitle') }); await reloadPage(); }
    } catch (error) { toast(error.message || t('pages.projectBoard.updateFailedMessage'), { type: 'danger', title: t('pages.projectBoard.updateFailedTitle') }); }
  };

  shell.contentEl.addEventListener('change', async (event) => {
    const select = event.target.closest('[data-move-item]');
    if (!select) return;
    const itemId = select.dataset.moveItem;
    try {
      const updated = await dataSource.moveWorkItem(itemId, { status: select.value });
      toast(t('pages.projectBoard.movedToast', {
        reference: updated.reference || t('pages.projectBoard.itemFallback'),
        status: metaLabel('workItemStatuses', updated.status || select.value, updated.status || select.value),
      }), { type: 'success', title: t('pages.projectBoard.statusUpdatedTitle') });
      await reloadPage();
    } catch (error) {
      toast(error.message || t('pages.projectBoard.moveFailedMessage'), { type: 'danger', title: t('pages.projectBoard.moveFailedTitle') });
    }
  });
  shell.contentEl.addEventListener('dragstart', (event) => {
    const card = event.target.closest('[data-board-item]');
    if (!card || !canWork) return;
    event.dataTransfer?.setData('text/plain', card.dataset.boardItem);
    card.classList.add('is-dragging');
  });
  shell.contentEl.addEventListener('dragend', (event) => {
    event.target.closest('[data-board-item]')?.classList.remove('is-dragging');
  });
  shell.contentEl.addEventListener('dragover', (event) => {
    const bodyEl = event.target.closest('[data-column-body]');
    if (!bodyEl || !canWork) return;
    event.preventDefault();
    bodyEl.closest('.tt-board-column')?.classList.add('is-drop-target');
  });
  shell.contentEl.addEventListener('dragleave', (event) => {
    const col = event.target.closest('.tt-board-column');
    if (col && !col.contains(event.relatedTarget)) col.classList.remove('is-drop-target');
  });
  shell.contentEl.addEventListener('drop', async (event) => {
    const bodyEl = event.target.closest('[data-column-body]');
    if (!bodyEl || !canWork) return;
    event.preventDefault();
    const col = bodyEl.closest('.tt-board-column');
    col?.classList.remove('is-drop-target');
    const itemId = event.dataTransfer?.getData('text/plain');
    const status = bodyEl.dataset.columnBody;
    if (!itemId || !status) return;
    try {
      await dataSource.moveWorkItem(itemId, { status });
      toast(t('pages.projectBoard.movedSimple'), { type: 'success', title: t('pages.projectBoard.statusUpdatedTitle') });
      await reloadPage();
    } catch (error) { toast(error.message || t('pages.projectBoard.moveFailedMessage'), { type: 'danger', title: t('pages.projectBoard.moveFailedTitle') }); }
  });

  shell.app.addEventListener('click', async (event) => {
    const editBtn = event.target.closest('[data-edit-item-btn]');
    if (editBtn) { await showEdit(editBtn.dataset.editItemBtn); return; }
    if (!event.target.closest('[data-action="new-item"]')) return;
    try {
      const created = await openFormModal({
        title: t('pages.projectBoard.newItemTitle', { key: project.key }),
        formName: 'work_item',
        values: { type: 'story', status: data.activeSprint ? (columns[0]?.id || 'backlog') : (columns[0]?.id || 'backlog'), priority: 'medium', sprintId: data.activeSprint?.id || '' },
        submitLabel: t('pages.projectBoard.createSubmit'),
        onSubmit: (values) => dataSource.createWorkItem(project.id, values),
      });
      if (created) { toast(t('pages.projectBoard.createdToast', { reference: created.reference }), { type: 'success', title: t('pages.projectBoard.createdTitle') }); await reloadPage(); }
    } catch (error) { toast(error.message || t('pages.projectBoard.createFailedMessage'), { type: 'danger', title: t('pages.routing.createFailedTitle') }); }
  });
}
