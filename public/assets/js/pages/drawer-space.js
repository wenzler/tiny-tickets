/** Drawer space page: tree of folders/pages/files and document actions. */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { store } from '../core/store.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { emptyBlock } from '../ui/project-widgets.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { renderDrawerSidebar } from '../ui/plugin-sidebar.js';
import {
  loadDrawerNavigation, openNewFolderModal, openUploadFileModal, openDrawerModal, parentOptionsHtml,
  openNodeAccessModal, effectiveAccessPreviewHtml, accessEventsHtml,
} from '../ui/drawer-common.js';

function nodeAccessButton(node) {
  if (!['folder', 'page'].includes(node.type)) return '';
  return `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn ms-1" data-action="node-access" data-node-id="${escapeHtml(node.id)}" title="Node access override" aria-label="Access settings for ${escapeHtml(node.title || 'document')}"><i class="bi bi-shield-lock" aria-hidden="true"></i></button>`;
}

function treeHtml(nodes, canManage = false) {
  if (!nodes?.length) return '';
  return nodes.map((node) => {
    const id = encodeURIComponent(node.id);
    const overrideChip = node.hasAccessOverride ? ' <span class="tt-chip" title="Node access override"><i class="bi bi-shield-lock" aria-hidden="true"></i>Restricted subtree</span>' : '';
    if (node.type === 'folder') {
      return `<li class="tt-drawer-tree-folder"><details open><summary><i class="bi bi-folder2" aria-hidden="true"></i><strong>${escapeHtml(node.title)}</strong>${node.restricted ? ' <span class="tt-chip"><i class="bi bi-lock" aria-hidden="true"></i>Restricted</span>' : ''}${overrideChip}${canManage ? nodeAccessButton(node) : ''}</summary><ul>${treeHtml(node.children || [], canManage) || '<li class="small text-body-secondary">Empty folder</li>'}</ul></details></li>`;
    }
    const href = node.type === 'page' ? `#/drawer/pages/${id}` : `#/drawer/files/${id}`;
    const icon = node.type === 'page' ? 'bi-file-earmark-richtext' : 'bi-file-earmark-arrow-down';
    return `<li><a href="${href}" class="tt-drawer-tree-link"><i class="bi ${icon}" aria-hidden="true"></i>${escapeHtml(node.title)}</a>${node.restricted ? ' <span class="tt-chip"><i class="bi bi-lock" aria-hidden="true"></i>Restricted</span>' : ''}${overrideChip}${canManage ? nodeAccessButton(node) : ''}${(node.children || []).length ? `<ul>${treeHtml(node.children, canManage)}</ul>` : ''}</li>`;
  }).join('');
}

function openNewPageInDrawer(drawerId, nodes) {
  const templates = Array.isArray(store.state.meta?.drawerTemplates) ? store.state.meta.drawerTemplates : [];
  return openDrawerModal({
    title: 'New document',
    submitLabel: 'Create draft',
    bodyHtml: `
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-page-template">Template</label><select class="form-select" id="drawer-page-template" name="templateId"><option value="">Blank page</option>${templates.map((t) => `<option value="${escapeHtml(t.id)}" data-title-prefix="${escapeHtml(t.titlePrefix || '')}">${escapeHtml(t.label || t.id)}${t.builtIn === false ? ' (custom)' : ''}</option>`).join('')}</select></div>
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-page-title">Document title</label><input class="form-control" id="drawer-page-title" name="title" maxlength="200" required></div>
      <div class="mb-2"><label class="form-label fw-semibold" for="drawer-page-parent">Parent</label><select class="form-select" id="drawer-page-parent" name="parentId">${parentOptionsHtml(nodes)}</select></div>`,
    onReady: (form) => {
      const select = form.querySelector('[name="templateId"]');
      const title = form.querySelector('[name="title"]');
      let previousPrefix = '';
      if (select && title) {
        select.addEventListener('change', () => {
          const nextPrefix = select.selectedOptions?.[0]?.dataset?.titlePrefix || '';
          if (title.value.trim() === '' || title.value === previousPrefix) title.value = nextPrefix;
          previousPrefix = nextPrefix;
        });
      }
    },
    onSubmit: async (form) => {
      const templateId = form.querySelector('[name="templateId"]')?.value || '';
      const detail = await dataSource.createDrawerNode(drawerId, {
        type: 'page', title: form.querySelector('[name="title"]').value.trim(), parentId: form.querySelector('[name="parentId"]').value,
        ...(templateId ? { templateId } : {}),
      });
      const nodeId = detail.node?.id;
      toast('Document draft created.', { type: 'success' });
      window.location.hash = nodeId ? `#/drawer/pages/${encodeURIComponent(nodeId)}/edit` : `#/drawer/drawers/${encodeURIComponent(drawerId)}`;
      return detail;
    },
  });
}

const DEFAULT_DRAWER_ROLES = [
  { id: 'app:doc_drawer:drawer_reader', label: 'Reader' },
  { id: 'app:doc_drawer:drawer_author', label: 'Author' },
  { id: 'app:doc_drawer:drawer_reviewer', label: 'Reviewer' },
  { id: 'app:doc_drawer:drawer_publisher', label: 'Publisher' },
  { id: 'app:doc_drawer:drawer_admin', label: 'Admin' },
];

function openAccessModal(drawer) {
  const meta = store.state.meta || {};
  const users = Array.isArray(meta.drawerUsers) && meta.drawerUsers.length ? meta.drawerUsers : (meta.assignableUsers || []);
  const groups = Array.isArray(meta.drawerGroups) && meta.drawerGroups.length ? meta.drawerGroups : (meta.groups || []);
  const roles = Array.isArray(meta.drawerRoles) && meta.drawerRoles.length ? meta.drawerRoles : DEFAULT_DRAWER_ROLES;
  const roleOptions = (selected = '') => roles.map((role) => `<option value="${escapeHtml(role.id)}"${role.id === selected ? ' selected' : ''}>${escapeHtml(role.label || role.id)}</option>`).join('');
  const principalOptions = (type, selected = '') => {
    if (type === 'user') {
      return `<option value="">Select user…</option>${users.map((u) => `<option value="${escapeHtml(u.id)}"${u.id === selected ? ' selected' : ''}>${escapeHtml(u.name || u.label || u.id)}${u.email ? ` (${escapeHtml(u.email)})` : ''}</option>`).join('')}`;
    }
    if (type === 'group') {
      return `<option value="">Select team / group…</option>${groups.map((g) => `<option value="${escapeHtml(g.id)}"${g.id === selected ? ' selected' : ''}>${escapeHtml(g.name || g.label || g.id)}${g.code ? ` (${escapeHtml(g.code)})` : ''}</option>`).join('')}`;
    }
    return '';
  };
  const rowHtml = (entry = {}) => {
    const type = ['user', 'group', 'directory_group'].includes(entry.principalType) ? entry.principalType : 'user';
    return `<div class="tt-access-row" data-access-row>
      <select class="form-select form-select-sm" data-access-type aria-label="Principal type">
        <option value="user"${type === 'user' ? ' selected' : ''}>User</option>
        <option value="group"${type === 'group' ? ' selected' : ''}>Team / group</option>
        <option value="directory_group"${type === 'directory_group' ? ' selected' : ''}>AD / LDAP group</option>
      </select>
      <select class="form-select form-select-sm" data-access-principal aria-label="Principal"${type === 'directory_group' ? ' hidden' : ''}>${principalOptions(type, entry.principalId || '')}</select>
      <input class="form-control form-control-sm" data-access-directory placeholder="AD group name or DN (e.g. TinyTickets-Editors)" value="${escapeHtml(type === 'directory_group' ? (entry.principalId || '') : '')}" aria-label="Directory group"${type === 'user' || type === 'group' ? ' hidden' : ''}>
      <select class="form-select form-select-sm" data-access-role aria-label="Drawer role"><option value="">Select role…</option>${roleOptions(entry.role || '')}</select>
      <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-remove-access aria-label="Remove access entry" title="Remove"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    </div>`;
  };
  const modal = openModal({
    title: `Drawer access — ${drawer.key} · ${drawer.name}`,
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-people mt-1" aria-hidden="true"></i>
        <div>
          Drawer roles inherit to every folder, page and file in this drawer. <strong>Tenant-wide read</strong> makes published content readable by every user in the tenant; mark the drawer <strong>restricted</strong> (or mark individual pages restricted) to require a drawer role.
          <ul class="mb-0 mt-1 ps-3">
            <li><strong>Reader</strong>: view published content in restricted drawers/pages</li>
            <li><strong>Author</strong>: create/edit drafts, upload files, submit for review</li>
            <li><strong>Reviewer</strong>: review submitted revisions and request changes</li>
            <li><strong>Publisher</strong>: edit, review, approve and publish</li>
            <li><strong>Admin</strong>: manage drawer settings/access and approve restricted content (tenant admins can always act as higher-tier admins)</li>
          </ul>
        </div>
      </div>
      <div class="small text-body-secondary mb-2">AD/LDAP groups are matched against directory groups refreshed on next sign-in or by an administrator from Administration -> Authentication (Refresh directory groups). Manual drawer role assignments on the Users page are also honoured. Folder and page overrides are restrict-only allowlists configured per node from the drawer tree.</div>
      ${(drawer.warnings || []).length ? `<div class="alert alert-warning small" role="note" data-drawer-access-warning><strong>Access coverage</strong><ul class="mb-0 mt-1">${drawer.warnings.map((w) => `<li>${escapeHtml(w)}</li>`).join('')}</ul></div>` : ''}
      <div class="alert alert-danger small d-none" data-access-error role="alert"></div>
      <div data-access-rows>${(drawer.access || []).map((entry) => rowHtml(entry)).join('') || rowHtml({})}</div>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-add-access><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add access entry</button>
      <hr>
      <h3 class="h6 fw-bold">Effective access preview</h3>
      <p class="small text-body-secondary">Resolved drawer-level permissions for active tenant users. Node overrides can further restrict individual folders/pages.</p>
      <div data-drawer-effective-access>${effectiveAccessPreviewHtml(drawer.effectiveAccess || [])}</div>
      <h3 class="h6 fw-bold mt-3">Access audit history</h3>
      <div data-drawer-access-events>${accessEventsHtml(drawer.accessEvents || [])}</div>`,
    footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-save-access><i class="bi bi-check2 me-1" aria-hidden="true"></i>Save access</button>',
  });
  const errorEl = modal.el.querySelector('[data-access-error]');
  modal.el.addEventListener('change', (event) => {
    if (!event.target.matches('[data-access-type]')) return;
    const row = event.target.closest('[data-access-row]');
    const type = event.target.value;
    const select = row.querySelector('[data-access-principal]');
    const input = row.querySelector('[data-access-directory]');
    select.innerHTML = principalOptions(type, '');
    select.hidden = type === 'directory_group';
    input.hidden = type !== 'directory_group';
    input.value = type === 'directory_group' ? input.value : '';
  });
  modal.el.addEventListener('click', async (event) => {
    if (event.target.closest('[data-add-access]')) {
      modal.el.querySelector('[data-access-rows]').insertAdjacentHTML('beforeend', rowHtml({}));
      return;
    }
    const remove = event.target.closest('[data-remove-access]');
    if (remove) {
      remove.closest('[data-access-row]')?.remove();
      return;
    }
    const save = event.target.closest('[data-save-access]');
    if (!save) return;
    const rows = Array.from(modal.el.querySelectorAll('[data-access-row]')).map((row) => {
      const type = row.querySelector('[data-access-type]').value;
      const principalId = type === 'directory_group' ? row.querySelector('[data-access-directory]').value.trim() : row.querySelector('[data-access-principal]').value;
      return { principalType: type, principalId, role: row.querySelector('[data-access-role]').value };
    }).filter((row) => row.principalId && row.role);
    errorEl.classList.add('d-none');
    save.disabled = true;
    try {
      await dataSource.updateDrawerAccess(drawer.id, { access: rows });
      toast('Drawer access updated.', { type: 'success', title: 'Access saved' });
      modal.hide();
      location.reload();
    } catch (error) {
      const fields = error?.fields || {};
      errorEl.textContent = Object.values(fields)[0] || error?.message || 'Unable to save drawer access.';
      errorEl.classList.remove('d-none');
      save.disabled = false;
    }
  });
  modal.show();
}

export async function renderDrawerSpacePage(navCtx) {
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getDrawer(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/drawer', title: 'Unable to load drawer', notFoundLabel: 'Drawer', backHref: '#/drawer', backLabel: 'Back to drawers' });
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
  if (canManage) {
    actions.push('<button type="button" class="btn btn-outline-secondary" data-action="access-drawer"><i class="bi bi-people me-1" aria-hidden="true"></i>Access</button>');
    actions.push('<button type="button" class="btn btn-outline-secondary" data-action="edit-drawer"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Settings</button>');
  }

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
            ${(data.tree || []).length ? `<ul class="tt-drawer-tree">${treeHtml(data.tree, canManage)}</ul>` : emptyBlock('bi-journal-plus', 'This drawer is empty', canEdit ? 'Create a document or folder to get started.' : 'No documents have been added yet.')}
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
    else if (action === 'node-access') {
      await openNodeAccessModal(button.dataset.nodeId || '');
    } else if (action === 'access-drawer') {
      openAccessModal(data);
    } else if (action === 'edit-drawer') {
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
