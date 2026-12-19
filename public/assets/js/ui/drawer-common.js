/**
 * Shared Doc Drawer UI helpers: sidebar loading, file URLs, modal forms and
 * Markdown rendering through the locally vendored renderer.
 */
import { dataSource, apiBaseUrl } from '../data/index.js';
import { store } from '../core/store.js';
import { escapeHtml, toast } from '../core/dom.js';
import { openModal, openFormModal } from './modal.js';
import { renderDrawerSidebar } from './plugin-sidebar.js';
import { renderDrawerMarkdown } from '../../vendor/doc-drawer/doc-drawer-renderer.js';

export function fileContentUrl(id, download = false) {
  return `${apiBaseUrl()}/drawer/files/${encodeURIComponent(id)}/content${download ? '?download=1' : ''}`;
}

export function drawerAssetUrl(path) {
  const meta = document.querySelector('meta[name="tiny-tickets-base-path"]');
  const raw = String(meta?.content || '').trim().replace(/^\/+|\/+$/g, '');
  return `${raw ? `/${raw}` : ''}/assets/${String(path || '').replace(/^\/+/, '')}`;
}

export function formatBytes(bytes) {
  const n = Number(bytes) || 0;
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / (1024 * 1024)).toFixed(1)} MB`;
}

export function drawerVisibilityBadge(visibility) {
  return visibility === 'restricted'
    ? '<span class="tt-chip tt-chip-warning"><i class="bi bi-lock" aria-hidden="true"></i>Restricted</span>'
    : '<span class="tt-chip"><i class="bi bi-people" aria-hidden="true"></i>Tenant-wide read</span>';
}

export function renderMarkdownHtml(markdown) {
  return renderDrawerMarkdown(markdown || '', { fileUrl: (id) => fileContentUrl(id) });
}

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

export function openDrawerModal({ title, bodyHtml, submitLabel = 'Save', onSubmit, size = 'modal-lg', onReady = null }) {
  return new Promise((resolve) => {
    let settled = false;
    const controller = openModal({
      title,
      size,
      scrollable: true,
      bodyHtml: `<form data-drawer-modal-form><div data-drawer-modal-error class="alert alert-danger small d-none"></div>${bodyHtml}<div class="d-flex justify-content-end gap-2 mt-3"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary" data-drawer-modal-submit>${escapeHtml(submitLabel)}</button></div></form>`,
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
        const message = Object.values(fields)[0] || error?.message || 'Unable to save.';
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
  return `<option value="">Blank page</option>${templates.map((t) => `<option value="${escapeHtml(t.id)}" data-title-prefix="${escapeHtml(t.titlePrefix || '')}"${t.id === selected ? ' selected' : ''}>${escapeHtml(t.label || t.id)}${t.builtIn === false ? ' (custom)' : ''}</option>`).join('')}`;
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
  return `<option value="">Root level</option>${selectable.map((node) => `<option value="${escapeHtml(node.id)}"${node.id === selectedId ? ' selected' : ''}>${escapeHtml(node.type === 'folder' ? '📁 ' : '📄 ')}${escapeHtml(node.title || '')}</option>`).join('')}`;
}

export async function openNewDrawerModal() {
  const created = await openFormModal({
    title: 'New drawer',
    formName: 'drawer',
    values: { visibility: 'tenant', restricted: false },
    submitLabel: 'Create drawer',
    onSubmit: (values) => dataSource.createDrawer(values),
  });
  if (created && created.id) {
    toast(`${created.key} · ${created.name} created.`, { type: 'success', title: 'Drawer created' });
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
    toast('Create a drawer before adding documents.', { type: 'warning' });
    return null;
  }
  return openDrawerModal({
    title: 'New document',
    submitLabel: 'Create draft',
    bodyHtml: `
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-new-space">Drawer</label>
        <select class="form-select" id="drawer-new-space" name="drawerId">${choices.map((d) => `<option value="${escapeHtml(d.id)}"${d.id === defaultDrawerId ? ' selected' : ''}>${escapeHtml(d.key)} · ${escapeHtml(d.name)}</option>`).join('')}</select></div>
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-new-template">Template</label>
        <select class="form-select" id="drawer-new-template" name="templateId">${templateOptionsHtml()}</select>
        <div class="form-text">Choose a starter scaffold or keep a blank page. Templates only pre-populate Markdown and remain fully editable.</div></div>
      <div class="mb-2"><label class="form-label fw-semibold" for="drawer-new-title">Document title</label>
        <input class="form-control" id="drawer-new-title" name="title" maxlength="200" required placeholder="e.g. VPN maintenance summary"></div>`,
    onReady: (form) => bindTemplateTitlePrefix(form),
    onSubmit: async (form) => {
      const drawerId = form.querySelector('[name="drawerId"]').value;
      const title = form.querySelector('[name="title"]').value.trim();
      const templateId = form.querySelector('[name="templateId"]')?.value || '';
      const detail = await dataSource.createDrawerNode(drawerId, { type: 'page', title, ...(templateId ? { templateId } : {}) });
      const nodeId = detail.node?.id;
      toast('Document draft created.', { type: 'success' });
      window.location.hash = nodeId ? `#/drawer/pages/${encodeURIComponent(nodeId)}/edit` : `#/drawer/drawers/${encodeURIComponent(drawerId)}`;
      return detail;
    },
  });
}

export async function openNewFolderModal(drawerId, nodes = [], parentId = '') {
  return openDrawerModal({
    title: 'New folder',
    submitLabel: 'Create folder',
    bodyHtml: `
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-folder-title">Folder title</label><input class="form-control" id="drawer-folder-title" name="title" maxlength="200" required></div>
      <div class="mb-2"><label class="form-label fw-semibold" for="drawer-folder-parent">Parent</label><select class="form-select" id="drawer-folder-parent" name="parentId">${parentOptionsHtml(nodes, parentId)}</select></div>`,
    onSubmit: async (form) => {
      const detail = await dataSource.createDrawerNode(drawerId, {
        type: 'folder', title: form.querySelector('[name="title"]').value.trim(), parentId: form.querySelector('[name="parentId"]').value,
      });
      toast('Folder created.', { type: 'success' });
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
    return `${escapeHtml(spec.label || spec.id || 'File')}${exts ? ` (${escapeHtml(exts)})` : ''}`;
  }).join(' · ');
  const maxBytes = Number(limits.effectiveMaxBytes || 0);
  const limitNote = maxBytes > 0
    ? `Maximum upload size: <strong>${escapeHtml(formatBytes(maxBytes))}</strong> (also limited by the server's PHP upload settings).`
    : 'Upload size is limited by the server upload settings.';
  return openDrawerModal({
    title: 'Upload file',
    submitLabel: 'Upload file',
    bodyHtml: `
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-file-input">File</label><input class="form-control" id="drawer-file-input" name="file" type="file"${accept ? ` accept="${escapeHtml(accept)}"` : ''} required>
        <div class="form-text" data-upload-limits>${limitNote}${typeList ? `<div class="mt-1"><strong>Allowed file types:</strong> ${typeList}</div>` : ''}</div>
      </div>
      <div class="mb-3"><label class="form-label fw-semibold" for="drawer-file-title">Title (optional)</label><input class="form-control" id="drawer-file-title" name="title" maxlength="200" placeholder="Defaults to filename"></div>
      <div class="mb-2"><label class="form-label fw-semibold" for="drawer-file-parent">Parent</label><select class="form-select" id="drawer-file-parent" name="parentId">${parentOptionsHtml(nodes, parentId)}</select></div>`,
    onSubmit: async (form) => {
      const file = form.querySelector('[name="file"]').files?.[0];
      if (!file) throw new Error('Choose a file to upload.');
      const detail = await dataSource.uploadDrawerFile(drawerId, file, {
        parentId: form.querySelector('[name="parentId"]').value,
        title: form.querySelector('[name="title"]').value.trim(),
      });
      toast('File uploaded.', { type: 'success' });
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
