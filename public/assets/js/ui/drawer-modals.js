/**
 * Doc Drawer navigation loading, modal forms and access-preview helpers.
 */
import { dataSource } from '../data/index.js';
import { renderAlert } from './components.js';
import { store } from '../core/store.js';
import { escapeHtml, toast } from '../core/dom.js';
import { openModal, openFormModal } from './modal.js';
import { renderDrawerSidebar } from './plugin-sidebar.js';
import { formatBytes, fileContentUrl, drawerAssetUrl } from './drawer-utils.js';
import { t } from '../i18n/messages.js';

export async function loadDrawerNavigation(shell, context = {}) {
  try {
    const data = await dataSource.listDrawers();
    renderDrawerSidebar(shell, {
      drawers: data.drawers || [],
      activeDrawerId: context.activeDrawerId || '',
      activeNodeId: context.activeNodeId || '',
      view: context.view || 'home',
    });
    return data;
  } catch (error) {
    renderDrawerSidebar(shell, { drawers: [], ...context });
    return null;
  }
}

export function openDrawerModal({ title, bodyHtml, submitLabel = t('actions.save'), onSubmit, size = 'modal-lg', onReady = null }) {
  return new Promise((resolve) => {
    let settled = false;
    const controller = openModal({
      title,
      size,
      scrollable: true,
      bodyHtml: `<form data-drawer-modal-form><div data-drawer-modal-error class="alert alert-danger small d-none"></div>${bodyHtml}<div class="d-flex justify-content-end gap-2 mt-3"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="submit" class="btn btn-primary" data-drawer-modal-submit>${escapeHtml(submitLabel)}</button></div></form>`,
    });
    const form = controller.el.querySelector('[data-drawer-modal-form]');
    const errorEl = controller.el.querySelector('[data-drawer-modal-error]');
    const submit = controller.el.querySelector('[data-drawer-modal-submit]');
    const finish = (value) => {
      if (settled) return;
      settled = true;
      controller.hide();
      resolve(value);
    };
    controller.el.addEventListener('hidden.bs.modal', () => finish(null));
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      errorEl.classList.add('d-none');
      submit.disabled = true;
      try {
        const result = await onSubmit(form, controller);
        submit.disabled = false;
        finish(result ?? true);
      } catch (error) {
        submit.disabled = false;
        const fields = error?.fields || {};
        const message = Object.values(fields)[0] || error?.message || t('ui.drawerModals.unableToSave');
        errorEl.textContent = message;
        errorEl.classList.remove('d-none');
      }
    });
    if (typeof onReady === 'function') onReady(form, controller);
    controller.show();
    controller.el.addEventListener('shown.bs.modal', () => {
      const first = form.querySelector('input:not([type=hidden]), select, textarea');
      if (first) first.focus();
    }, { once: true });
  });
}

function templateOptionsHtml(selected = '') {
  const templates = Array.isArray(store.state.meta?.drawerTemplates) ? store.state.meta.drawerTemplates : [];
  return `<option value="">${escapeHtml(t('ui.drawerModals.blankPage'))}</option>${templates.map((tpl) => `<option value="${escapeHtml(tpl.id)}" data-title-prefix="${escapeHtml(tpl.titlePrefix || '')}"${tpl.id === selected ? ' selected' : ''}>${escapeHtml(tpl.label || tpl.id)}${tpl.builtIn === false ? escapeHtml(t('ui.drawerModals.customSuffix')) : ''}</option>`).join('')}`;
}

function bindTemplateTitlePrefix(form) {
  const select = form.querySelector('[name="templateId"]');
  const title = form.querySelector('[name="title"]');
  if (!select || !title) return;
  let previousPrefix = select.selectedOptions?.[0]?.dataset?.titlePrefix || '';
  const apply = () => {
    const option = select.selectedOptions?.[0];
    const nextPrefix = option?.dataset?.titlePrefix || '';
    if (title.value.trim() === '' || title.value === previousPrefix) {
      title.value = nextPrefix;
    }
    previousPrefix = nextPrefix;
  };
  select.addEventListener('change', apply);
  apply();
}

export function parentOptionsHtml(nodes = [], selectedId = '') {
  const selectable = nodes.filter((node) => ['folder', 'page'].includes(node.type));
  return `<option value="">${escapeHtml(t('ui.drawerModals.rootLevel'))}</option>${selectable.map((node) => `<option value="${escapeHtml(node.id)}"${node.id === selectedId ? ' selected' : ''}>${escapeHtml(node.type === 'folder' ? '(folder)  ' : '(page)  ')}${escapeHtml(node.title || '')}</option>`).join('')}`;
}

export async function openNewDrawerModal() {
  const created = await openFormModal({
    title: t('ui.drawerModals.newDrawerTitle'),
    formName: 'drawer',
    values: { visibility: 'tenant', restricted: false },
    submitLabel: t('ui.drawerModals.createDrawerSubmit'),
    onSubmit: (values) => dataSource.createDrawer(values),
  });
  if (created && created.id) {
    toast(t('ui.drawerModals.drawerCreatedToast', { key: created.key, name: created.name }), { type: 'success', title: t('ui.drawerModals.drawerCreatedTitle') });
    window.location.hash = `#/drawer/drawers/${encodeURIComponent(created.id)}`;
  }
  return created;
}

export function editableDrawers(drawers = []) {
  return drawers.filter((drawer) => drawer.permissions?.canEdit && !drawer.archived);
}

export async function openNewDocumentModal(drawers = [], { defaultDrawerId = '' } = {}) {
  const editable = editableDrawers(drawers);
  const choices = editable.length ? editable : drawers.filter((d) => !d.archived);
  if (!choices.length) {
    toast(t('ui.drawerModals.createDrawerFirstToast'), { type: 'warning' });
    return null;
  }
  return openDrawerModal({
    title: t('ui.drawerModals.newDocumentTitle'),
    submitLabel: t('pages.knowledge.createDraft'),
    bodyHtml: `
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-new-space">${escapeHtml(t('ui.drawerModals.drawerLabel'))}</label>
        <select class="form-select" id="drawer-new-space" name="drawerId">${choices.map((d) => `<option value="${escapeHtml(d.id)}"${d.id === defaultDrawerId ? ' selected' : ''}>${escapeHtml(d.key)} - ${escapeHtml(d.name)}</option>`).join('')}</select></div>
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-new-template">${escapeHtml(t('ui.drawerModals.templateLabel'))}</label>
        <select class="form-select" id="drawer-new-template" name="templateId">${templateOptionsHtml()}</select>
        <div class="form-text">${escapeHtml(t('ui.drawerModals.templateHelp'))}</div></div>
      <div class="mb-2"><label class="form-label fw-semibold" for="drawer-new-title">${escapeHtml(t('ui.drawerModals.documentTitleLabel'))}</label>
        <input class="form-control" id="drawer-new-title" name="title" maxlength="200" required placeholder="${escapeHtml(t('ui.drawerModals.documentTitlePlaceholder'))}"></div>`,
    onReady: (form) => bindTemplateTitlePrefix(form),
    onSubmit: async (form) => {
      const drawerId = form.querySelector('[name="drawerId"]').value;
      const title = form.querySelector('[name="title"]').value.trim();
      const templateId = form.querySelector('[name="templateId"]')?.value || '';
      const detail = await dataSource.createDrawerNode(drawerId, { type: 'page', title, ...(templateId ? { templateId } : {}) });
      const nodeId = detail.node?.id;
      toast(t('ui.drawerModals.draftCreatedToast'), { type: 'success' });
      window.location.hash = nodeId ? `#/drawer/pages/${encodeURIComponent(nodeId)}/edit` : `#/drawer/drawers/${encodeURIComponent(drawerId)}`;
      return detail;
    },
  });
}

export async function openNewFolderModal(drawerId, nodes = [], parentId = '') {
  return openDrawerModal({
    title: t('ui.drawerModals.newFolderTitle'),
    submitLabel: t('ui.drawerModals.createFolderSubmit'),
    bodyHtml: `
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-folder-title">${escapeHtml(t('ui.drawerModals.folderTitleLabel'))}</label><input class="form-control" id="drawer-folder-title" name="title" maxlength="200" required></div>
      <div class="mb-2"><label class="form-label fw-semibold" for="drawer-folder-parent">${escapeHtml(t('ui.drawerModals.parentLabel'))}</label><select class="form-select" id="drawer-folder-parent" name="parentId">${parentOptionsHtml(nodes, parentId)}</select></div>`,
    onSubmit: async (form) => {
      const detail = await dataSource.createDrawerNode(drawerId, {
        type: 'folder', title: form.querySelector('[name="title"]').value.trim(), parentId: form.querySelector('[name="parentId"]').value,
      });
      toast(t('ui.drawerModals.folderCreatedToast'), { type: 'success' });
      location.reload();
      return detail;
    },
  });
}

export async function openUploadFileModal(drawerId, nodes = [], parentId = '') {
  const limits = store.state.meta?.drawerLimits || {};
  const allowed = Array.isArray(limits.allowed) ? limits.allowed : [];
  const extensions = Array.from(new Set(allowed.flatMap((spec) => Array.isArray(spec.extensions) ? spec.extensions : [])));
  const accept = extensions.map((ext) => `.${String(ext).replace(/^\./, '')}`).join(',');
  const typeList = allowed.map((spec) => {
    const exts = Array.isArray(spec.extensions) ? spec.extensions.map((ext) => `.${String(ext).replace(/^\./, '')}`).join('/') : '';
    return `${escapeHtml(spec.label || spec.id || t('ui.drawerModals.fileLabel'))}${exts ? ` (${escapeHtml(exts)})` : ''}`;
  }).join(' - ');
  const maxBytes = Number(limits.effectiveMaxBytes || 0);
  const limitNote = maxBytes > 0
    ? t('ui.drawerModals.maxUploadSizeNote', { size: `<strong>${escapeHtml(formatBytes(maxBytes))}</strong>` })
    : t('ui.drawerModals.uploadServerLimitNote');
  return openDrawerModal({
    title: t('ui.drawerModals.uploadFile'),
    submitLabel: t('ui.drawerModals.uploadFile'),
    bodyHtml: `
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-file-input">${escapeHtml(t('ui.drawerModals.fileLabel'))}</label><input class="form-control" id="drawer-file-input" name="file" type="file"${accept ? ` accept="${escapeHtml(accept)}"` : ''} required>
        <div class="form-text" data-upload-limits>${limitNote}${typeList ? `<div class="mt-1"><strong>${escapeHtml(t('ui.drawerModals.allowedFileTypes'))}</strong> ${typeList}</div>` : ''}</div>
      </div>
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-file-title">${escapeHtml(t('ui.drawerModals.titleOptionalLabel'))}</label><input class="form-control" id="drawer-file-title" name="title" maxlength="200" placeholder="${escapeHtml(t('ui.drawerModals.titlePlaceholder'))}"></div>
      <div class="mb-2"><label class="form-label fw-semibold" for="drawer-file-parent">${escapeHtml(t('ui.drawerModals.parentLabel'))}</label><select class="form-select" id="drawer-file-parent" name="parentId">${parentOptionsHtml(nodes, parentId)}</select></div>`,
    onSubmit: async (form) => {
      const file = form.querySelector('[name="file"]').files?.[0];
      if (!file) throw new Error(t('ui.drawerModals.chooseFileError'));
      const detail = await dataSource.uploadDrawerFile(drawerId, file, {
        parentId: form.querySelector('[name="parentId"]').value,
        title: form.querySelector('[name="title"]').value.trim(),
      });
      toast(t('ui.drawerModals.fileUploadedToast'), { type: 'success' });
      const nodeId = detail.node?.id;
      window.location.hash = nodeId ? `#/drawer/files/${encodeURIComponent(nodeId)}` : `#/drawer/drawers/${encodeURIComponent(drawerId)}`;
      return detail;
    },
  });
}

export function drawerEditAllowed(space) {
  return Boolean(space?.permissions?.canEdit && !space?.archived);
}

export function canManageDrawers(meta = store.state.meta) {
  return typeof meta?.drawerPermissions?.canManage === 'boolean'
    ? meta.drawerPermissions.canManage
    : store.can('app:doc_drawer:drawer.manage');
}

const DRAWER_PERMISSION_KEYS = ['view', 'edit', 'review', 'publish', 'manage'];

export function effectiveAccessPreviewHtml(rows = [], { nodeMode = false } = {}) {
  const list = Array.isArray(rows) ? rows : [];
  if (!list.length) return `<div class="small text-body-secondary">${escapeHtml(t('ui.drawerModals.noActiveUsers'))}</div>`;
  const permissionText = (perms = {}) => {
    const enabled = DRAWER_PERMISSION_KEYS.filter((key) => perms[key]);
    return enabled.length ? enabled.join(', ') : t('ui.drawerModals.permissionNone');
  };
  const rowsHtml = list.map((row) => `<tr data-effective-user="${escapeHtml(row.userId || '')}">
    <td><strong>${escapeHtml(row.userName || row.userId || t('pages.problemDetail.unknown'))}</strong><div class="small text-body-secondary">${escapeHtml(row.email || '')}</div>${row.tenantAdminOverride ? `<span class="tt-chip"><i class="bi bi-shield-lock" aria-hidden="true"></i>${escapeHtml(t('ui.drawerModals.tenantAdminOverride'))}</span>` : ''}${row.directDrawerAdmin ? ` <span class="tt-chip"><i class="bi bi-shield-check" aria-hidden="true"></i>${escapeHtml(t('ui.drawerModals.directDrawerAdmin'))}</span>` : ''}</td>
    <td>${(row.roles || []).length ? row.roles.map((role) => `<span class="tt-chip">${escapeHtml(role)}</span>`).join(' ') : `<span class="text-body-secondary small">${escapeHtml(t('ui.drawerModals.noDrawerRole'))}</span>`}</td>
    <td class="small">${escapeHtml(permissionText(row.drawerPermissions || row.permissions || {}))}</td>
    ${nodeMode ? `<td class="small" data-effective-node-permissions>${escapeHtml(permissionText(row.permissions || {}))}${row.blockedByNode ? ` <span class="tt-chip tt-chip-warning"><i class="bi bi-slash-circle" aria-hidden="true"></i>${escapeHtml(t('ui.drawerModals.blockedByNodeOverride'))}</span>` : ''}</td>` : ''}
  </tr>`).join('');
  return `<div class="table-responsive" data-effective-access-preview${nodeMode ? ' data-node-preview' : ''}><table class="table table-sm align-middle mb-0">
    <thead><tr><th>${escapeHtml(t('ui.drawerModals.colUserSource'))}</th><th>${escapeHtml(t('ui.drawerModals.colDrawerRoles'))}</th><th>${escapeHtml(t('ui.drawerModals.colDrawerPermissions'))}</th>${nodeMode ? `<th>${escapeHtml(t('ui.drawerModals.colEffectiveNodePermissions'))}</th>` : ''}</tr></thead>
    <tbody>${rowsHtml}</tbody>
  </table></div>`;
}

export function accessEventsHtml(events = []) {
  const list = Array.isArray(events) ? events : [];
  if (!list.length) return `<div class="small text-body-secondary">${escapeHtml(t('ui.drawerModals.noAccessEvents'))}</div>`;
  return list.slice(0, 12).map((event) => `<div class="small border-bottom py-1" data-access-event="${escapeHtml(event.type || '')}">
    <span class="text-body-secondary">${escapeHtml(String(event.at || '').slice(0, 16).replace('T', ' '))} UTC</span> - ${escapeHtml(event.summary || event.type || '')} <span class="text-body-secondary">${escapeHtml(t('ui.drawerModals.accessEventBy', { name: event.byName || event.by || t('pages.problemDetail.system') }))}</span>${event.nodeTitle ? ` <span class="tt-chip">${escapeHtml(event.nodeTitle)}</span>` : ''}
  </div>`).join('');
}

export async function openNodeAccessModal(nodeId) {
  let data;
  try {
    data = await dataSource.getDrawerNodeAccess(nodeId);
  } catch (error) {
    toast(Object.values(error?.fields || {})[0] || error?.message || t('ui.drawerModals.unableToLoadNodeAccess'), { type: 'danger', title: t('ui.drawerModals.nodeAccessTitle') });
    return null;
  }
  const meta = store.state.meta || {};
  const users = Array.isArray(meta.drawerUsers) && meta.drawerUsers.length ? meta.drawerUsers : (meta.assignableUsers || []);
  const groups = Array.isArray(meta.drawerGroups) && meta.drawerGroups.length ? meta.drawerGroups : (meta.groups || []);
  const roles = Array.isArray(meta.drawerRoles) && meta.drawerRoles.length
    ? meta.drawerRoles
    : [{ id: 'app:doc_drawer:drawer_reader', label: t('ui.drawerModals.roleReader') }, { id: 'app:doc_drawer:drawer_author', label: t('ui.drawerModals.roleAuthor') }, { id: 'app:doc_drawer:drawer_reviewer', label: t('ui.drawerModals.roleReviewer') }, { id: 'app:doc_drawer:drawer_publisher', label: t('ui.drawerModals.rolePublisher') }, { id: 'app:doc_drawer:drawer_admin', label: t('ui.drawerModals.roleAdmin') }];
  const roleOptions = (selected = '') => roles.map((role) => `<option value="${escapeHtml(role.id)}"${role.id === selected ? ' selected' : ''}>${escapeHtml(role.label || role.id)}</option>`).join('');
  const principalOptions = (type, selected = '') => {
    if (type === 'user') {
      return `<option value="">${escapeHtml(t('ui.drawerModals.selectUser'))}</option>${users.map((u) => `<option value="${escapeHtml(u.id)}"${u.id === selected ? ' selected' : ''}>${escapeHtml(u.name || u.label || u.id)}${u.email ? ` (${escapeHtml(u.email)})` : ''}</option>`).join('')}`;
    }
    if (type === 'group') {
      return `<option value="">${escapeHtml(t('ui.drawerModals.selectTeamGroup'))}</option>${groups.map((g) => `<option value="${escapeHtml(g.id)}"${g.id === selected ? ' selected' : ''}>${escapeHtml(g.name || g.label || g.id)}${g.code ? ` (${escapeHtml(g.code)})` : ''}</option>`).join('')}`;
    }
    return '';
  };
  const rowHtml = (entry = {}) => {
    const type = ['user', 'group', 'directory_group'].includes(entry.principalType) ? entry.principalType : 'user';
    return `<div class="tt-access-row" data-node-access-row>
      <select class="form-select form-select-sm" data-node-access-type aria-label="${escapeHtml(t('ui.drawerModals.principalTypeAria'))}">
        <option value="user"${type === 'user' ? ' selected' : ''}>${escapeHtml(t('ui.drawerModals.userOption'))}</option>
        <option value="group"${type === 'group' ? ' selected' : ''}>${escapeHtml(t('pages.groups.colName'))}</option>
        <option value="directory_group"${type === 'directory_group' ? ' selected' : ''}>${escapeHtml(t('ui.drawerModals.directoryGroupOption'))}</option>
      </select>
      <select class="form-select form-select-sm" data-node-access-principal aria-label="${escapeHtml(t('ui.drawerModals.principalAria'))}"${type === 'directory_group' ? ' hidden' : ''}>${principalOptions(type, entry.principalId || '')}</select>
      <input class="form-control form-control-sm" data-node-access-directory placeholder="${escapeHtml(t('ui.drawerModals.directoryPlaceholder'))}" value="${escapeHtml(type === 'directory_group' ? (entry.principalId || '') : '')}" aria-label="${escapeHtml(t('ui.drawerModals.directoryGroupAria'))}"${type === 'user' || type === 'group' ? ' hidden' : ''}>
      <select class="form-select form-select-sm" data-node-access-role aria-label="${escapeHtml(t('ui.drawerModals.allowedDrawerRoleAria'))}"><option value="">${escapeHtml(t('ui.drawerModals.selectRole'))}</option>${roleOptions(entry.role || '')}</select>
      <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-remove-node-access aria-label="${escapeHtml(t('ui.drawerModals.removeAccessAria'))}" title="${escapeHtml(t('ui.drawerModals.removeTitle'))}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    </div>`;
  };
  const warnings = Array.isArray(data.warnings) ? data.warnings : [];
  const modal = openModal({
    title: t('ui.drawerModals.nodeAccessModalTitle', { title: data.node?.title || t('ui.drawerModals.documentFallback') }),
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-shield-lock mt-1" aria-hidden="true"></i>
        <div>
          ${escapeHtml(t('ui.drawerModals.nodeOverrideInfoBefore'))}<strong>${escapeHtml(t('ui.drawerModals.nodeOverrideRestrictOnly'))}</strong>${escapeHtml(t('ui.drawerModals.nodeOverrideInfoAfter'))}
        </div>
      </div>
      ${warnings.length ? `<div class="alert alert-warning small" role="note" data-node-access-warning><strong>${escapeHtml(t('ui.drawerModals.accessCoverage'))}</strong><ul class="mb-0 mt-1">${warnings.map((w) => `<li>${escapeHtml(w)}</li>`).join('')}</ul></div>` : ''}
      <div class="mb-3"><div class="small text-body-secondary">${escapeHtml(t('ui.drawerModals.drawerLabel'))} <span class="tt-mono">${escapeHtml(data.drawer?.key || '')}</span> - ${escapeHtml(data.drawer?.name || '')}${data.node?.restricted ? escapeHtml(t('ui.drawerModals.nodeMarkedRestrictedSuffix')) : ''}</div></div>
      <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" id="drawer-node-inherit-access" data-node-inherit-access ${data.inheritAccess ? 'checked' : ''}>
        <label class="form-check-label small" for="drawer-node-inherit-access">${escapeHtml(t('ui.drawerModals.inheritRestrictionsLabel'))}</label>
        <div class="form-text">${escapeHtml(t('ui.drawerModals.inheritRestrictionsHelp'))}</div>
      </div>
      <div class="alert alert-danger small d-none" data-node-access-error role="alert"></div>
      <div data-node-access-rows>${(data.access || []).map((entry) => rowHtml(entry)).join('') || rowHtml({})}</div>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-add-node-access><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('ui.drawerModals.addAllowlistEntry'))}</button>
      <hr>
      <h3 class="h6 fw-bold">${escapeHtml(t('ui.drawerModals.effectiveAccessPreview'))}</h3>
      <p class="small text-body-secondary">${escapeHtml(t('ui.drawerModals.effectiveAccessHelp'))}</p>
      <div data-node-effective-access>${effectiveAccessPreviewHtml(data.effectiveAccess || [], { nodeMode: true })}</div>
      <h3 class="h6 fw-bold mt-3">${escapeHtml(t('ui.drawerModals.accessAuditHistory'))}</h3>
      <div data-node-access-events>${accessEventsHtml(data.events || [])}</div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-primary" data-save-node-access><i class="bi bi-check2 me-1" aria-hidden="true"></i>${escapeHtml(t('ui.drawerModals.saveNodeAccess'))}</button>`,
  });
  const errorEl = modal.el.querySelector('[data-node-access-error]');
  modal.el.addEventListener('change', (event) => {
    if (!event.target.matches('[data-node-access-type]')) return;
    const row = event.target.closest('[data-node-access-row]');
    const type = event.target.value;
    const select = row.querySelector('[data-node-access-principal]');
    const input = row.querySelector('[data-node-access-directory]');
    select.innerHTML = principalOptions(type, '');
    select.hidden = type === 'directory_group';
    input.hidden = type !== 'directory_group';
    input.value = type === 'directory_group' ? input.value : '';
  });
  modal.el.addEventListener('click', async (event) => {
    if (event.target.closest('[data-add-node-access]')) {
      modal.el.querySelector('[data-node-access-rows]').insertAdjacentHTML('beforeend', rowHtml({}));
      return;
    }
    const remove = event.target.closest('[data-remove-node-access]');
    if (remove) {
      remove.closest('[data-node-access-row]')?.remove();
      return;
    }
    const save = event.target.closest('[data-save-node-access]');
    if (!save) return;
    const rows = Array.from(modal.el.querySelectorAll('[data-node-access-row]')).map((row) => {
      const type = row.querySelector('[data-node-access-type]').value;
      const principalId = type === 'directory_group' ? row.querySelector('[data-node-access-directory]').value.trim() : row.querySelector('[data-node-access-principal]').value;
      return { principalType: type, principalId, role: row.querySelector('[data-node-access-role]').value };
    }).filter((row) => row.principalId && row.role);
    const inheritAccess = modal.el.querySelector('[data-node-inherit-access]').checked;
    errorEl.classList.add('d-none');
    save.disabled = true;
    try {
      await dataSource.updateDrawerNodeAccess(nodeId, { inheritAccess, access: rows });
      toast(t('ui.drawerModals.nodeAccessUpdatedToast'), { type: 'success', title: t('ui.drawerModals.accessSavedTitle') });
      modal.hide();
      location.reload();
      return true;
    } catch (error) {
      const fields = error?.fields || {};
      errorEl.textContent = Object.values(fields)[0] || error?.message || t('ui.drawerModals.unableToSaveNodeAccess');
      errorEl.classList.remove('d-none');
      save.disabled = false;
      return null;
    }
  });
  modal.show();
  return modal;
}
