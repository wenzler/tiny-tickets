/** Drawer space page: tree of folders/pages/files and document actions. */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { emptyBlock } from '../ui/project-widgets.js';
import { openFormModal } from '../ui/modal.js';
import { renderDrawerSidebar } from '../ui/plugin-sidebar.js';
import {
  loadDrawerNavigation, openNewFolderModal, openUploadFileModal, openDrawerModal, parentOptionsHtml,
} from '../ui/drawer-common.js';

function treeHtml(nodes) {
  if (!nodes?.length) return '';
  return nodes.map((node) => {
    const id = encodeURIComponent(node.id);
    if (node.type === 'folder') {
      return `<li class="tt-drawer-tree-folder"><details open><summary><i class="bi bi-folder2" aria-hidden="true"></i><strong>${escapeHtml(node.title)}</strong></summary><ul>${treeHtml(node.children || []) || '<li class="small text-body-secondary">Empty folder</li>'}</ul></details></li>`;
    }
    const href = node.type === 'page' ? `#/drawer/pages/${id}` : `#/drawer/files/${id}`;
    const icon = node.type === 'page' ? 'bi-file-earmark-richtext' : 'bi-file-earmark-arrow-down';
    return `<li><a href="${href}" class="tt-drawer-tree-link"><i class="bi ${icon}" aria-hidden="true"></i>${escapeHtml(node.title)}</a>${node.restricted ? ' <span class="tt-chip"><i class="bi bi-lock" aria-hidden="true"></i>Restricted</span>' : ''}${(node.children || []).length ? `<ul>${treeHtml(node.children)}</ul>` : ''}</li>`;
  }).join('');
}

function openNewPageInDrawer(drawerId, nodes) {
  return openDrawerModal({
    title: 'New document',
    submitLabel: 'Create draft',
    bodyHtml: `
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-page-title">Document title</label><input class="form-control" id="drawer-page-title" name="title" maxlength="200" required></div>
      <div class="mb-2"><label class="form-label fw-semibold" for="drawer-page-parent">Parent</label><select class="form-select" id="drawer-page-parent" name="parentId">${parentOptionsHtml(nodes)}</select></div>`,
    onSubmit: async (form) => {
      const detail = await dataSource.createDrawerNode(drawerId, {
        type: 'page', title: form.querySelector('[name="title"]').value.trim(), parentId: form.querySelector('[name="parentId"]').value,
      });
      const nodeId = detail.node?.id;
      toast('Document draft created.', { type: 'success' });
      window.location.hash = nodeId ? `#/drawer/pages/${encodeURIComponent(nodeId)}/edit` : `#/drawer/drawers/${encodeURIComponent(drawerId)}`;
      return detail;
    },
  });
}

export async function renderDrawerSpacePage(navCtx) {
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getDrawer(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderShell({ path: '/drawer', title: 'Drawer', subtitle: '', contentHtml: pageErrorHtml(error, 'Unable to load drawer') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const canEdit = Boolean(data.permissions?.canEdit && !data.archived);
  const canManage = Boolean(data.permissions?.canManage);
  const actions = [];
  if (canEdit) {
    actions.push('<button type="button" class="btn btn-primary" data-action="new-page"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New document</button>');
    actions.push('<button type="button" class="btn btn-outline-secondary" data-action="new-folder"><i class="bi bi-folder-plus me-1" aria-hidden="true"></i>New folder</button>');
    actions.push('<button type="button" class="btn btn-outline-secondary" data-action="upload-file"><i class="bi bi-upload me-1" aria-hidden="true"></i>Upload file</button>');
  }
  if (canManage) actions.push('<button type="button" class="btn btn-outline-secondary" data-action="edit-drawer"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Settings</button>');

  const shell = renderShell({
    path: `/drawer/drawers/${encodeURIComponent(id)}`,
    title: `${data.key} · ${data.name}`,
    subtitle: data.description || 'Documentation drawer space.',
    actionsHtml: actions.join(' '),
    contentHtml: '',
  });
  await loadDrawerNavigation(shell, { activeDrawerId: data.id, view: 'space' });
  if (!navCtx.isCurrent()) return;

  const counts = data.counts || {};
  shell.contentEl.innerHTML = `<div class="tt-breadcrumb"><a href="#/drawer"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Drawers</a><span aria-hidden="true">/</span><span class="tt-mono">${escapeHtml(data.key)}</span></div>
    ${data.archived ? '<div class="alert alert-secondary" role="note"><i class="bi bi-archive me-1" aria-hidden="true"></i>This drawer is archived and read-only.</div>' : ''}
    <div class="d-flex flex-wrap gap-2 mb-4">
      <span class="tt-chip"><i class="bi bi-journal-richtext" aria-hidden="true"></i>${escapeHtml(String(counts.pages || 0))} pages</span>
      <span class="tt-chip"><i class="bi bi-folder2" aria-hidden="true"></i>${escapeHtml(String(counts.folders || 0))} folders</span>
      <span class="tt-chip"><i class="bi bi-file-earmark-arrow-down" aria-hidden="true"></i>${escapeHtml(String(counts.files || 0))} files</span>
      ${badge(data.visibility === 'restricted' ? 'Restricted' : 'Tenant-wide read', data.visibility === 'restricted' ? 'warning' : 'info', data.visibility === 'restricted' ? 'bi-lock' : 'bi-people')}
    </div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card" aria-labelledby="drawer-tree-title">
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="drawer-tree-title"><i class="bi bi-diagram-3" aria-hidden="true"></i>Pages &amp; files</h2><p class="tt-card-subtitle">Section index for this drawer.</p></div></div>
          <div class="tt-card-body">
            ${(data.tree || []).length ? `<ul class="tt-drawer-tree">${treeHtml(data.tree)}</ul>` : emptyBlock('bi-journal-plus', 'This drawer is empty', canEdit ? 'Create a document or folder to get started.' : 'No documents have been added yet.')}
          </div>
        </section>
      </div>
      <div class="col-xl-4">
        <section class="tt-card" aria-labelledby="drawer-recent-title">
          <div class="tt-card-head"><h2 class="tt-card-title" id="drawer-recent-title"><i class="bi bi-clock-history" aria-hidden="true"></i>Recently updated</h2></div>
          <div class="tt-card-body">
            ${(data.recentPages || []).length ? data.recentPages.map((page) => `<div class="py-2 border-bottom"><a class="fw-semibold" href="#/drawer/pages/${encodeURIComponent(page.id)}">${escapeHtml(page.title)}</a><div class="small text-body-secondary">${escapeHtml(String(page.updatedAt || '').slice(0, 16).replace('T', ' '))} UTC</div></div>`).join('') : '<span class="small text-body-secondary">No documents yet.</span>'}
          </div>
        </section>
      </div>
    </div>`;

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'new-page') await openNewPageInDrawer(data.id, data.nodes || []);
    else if (action === 'new-folder') await openNewFolderModal(data.id, data.nodes || []);
    else if (action === 'upload-file') await openUploadFileModal(data.id, data.nodes || []);
    else if (action === 'edit-drawer') {
      try {
        const updated = await openFormModal({
          title: `Settings for ${data.key}`,
          formName: 'drawer',
          values: { key: data.key, name: data.name, description: data.description || '', visibility: data.visibility, restricted: data.visibility === 'restricted' },
          submitLabel: 'Save drawer',
          onSubmit: (values) => dataSource.updateDrawer(data.id, values),
        });
        if (updated) {
          toast('Drawer updated.', { type: 'success' });
          location.reload();
        }
      } catch (error) { toast(error.message || 'Unable to update drawer.', { type: 'danger' }); }
    }
  });
}
