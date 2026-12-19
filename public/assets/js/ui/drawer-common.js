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

function drawioErrorHtml(message) {
  return `<div class="alert alert-warning small my-2" role="alert" data-drawio-embed-error><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>${escapeHtml(message)}</div>`;
}

function drawioFigureHtml(fileId, caption = '', height = '') {
  return `<figure class="tt-drawio-embed" data-drawio-embed data-drawio-file-id="${escapeHtml(fileId)}"${caption ? ` data-drawio-caption="${escapeHtml(caption)}"` : ''}${height ? ` data-drawio-height="${escapeHtml(String(height))}"` : ''}>
    <div class="tt-drawio-toolbar"><span class="tt-chip"><i class="bi bi-diagram-3" aria-hidden="true"></i>draw.io diagram</span><a class="btn btn-sm btn-outline-secondary" href="${escapeHtml(fileContentUrl(fileId, true))}" data-drawio-download="${escapeHtml(fileId)}"><i class="bi bi-download me-1" aria-hidden="true"></i>Download .drawio</a></div>
    <div class="tt-drawio-canvas" data-drawio-canvas><div class="small text-body-secondary">Loading draw.io diagram...</div></div>
    ${caption ? `<figcaption class="small text-body-secondary mt-2">${escapeHtml(caption)}</figcaption>` : ''}
  </figure>`;
}

export function renderMarkdownHtml(markdown) {
  const source = String(markdown || '');
  const lines = source.split(/\r?\n/);
  let html = '';
  let headings = [];
  let buffer = [];
  const flush = () => {
    if (buffer.length) {
      const text = buffer.join('\n');
      if (text.trim() !== '') {
        const rendered = renderDrawerMarkdown(text, { fileUrl: (id) => fileContentUrl(id) });
        html += rendered.html || '';
        if (Array.isArray(rendered.headings)) headings = headings.concat(rendered.headings);
      }
      buffer = [];
    }
  };
  let fenceChar = null;
  for (const line of lines) {
    const fenceMatch = line.trim().match(/^(`{3,}|~{3,})/);
    if (fenceMatch) {
      const char = fenceMatch[1][0];
      if (fenceChar === null) fenceChar = char;
      else if (fenceChar === char) fenceChar = null;
      buffer.push(line);
      continue;
    }
    if (fenceChar === null && /^[ \t]*:::drawio(?:\b|\{)/.test(line)) {
      flush();
      const match = line.match(/^[ \t]*:::drawio[ \t]*(\{[^\r\n]*\})[ \t]*$/);
      if (!match) {
        html += drawioErrorHtml('Invalid draw.io embed block. Use :::drawio{"fileId":"..."}.');
        continue;
      }
      let config = null;
      try {
        config = JSON.parse(match[1]);
      } catch (error) {
        config = null;
      }
      if (!config || typeof config !== 'object' || Array.isArray(config)) {
        html += drawioErrorHtml('Invalid draw.io embed configuration JSON.');
        continue;
      }
      const fileId = String(config.fileId || '').trim();
      if (!/^[A-Za-z0-9_]+$/.test(fileId)) {
        html += drawioErrorHtml('Draw.io embed requires a valid fileId.');
        continue;
      }
      const caption = config.caption != null ? String(config.caption).trim() : '';
      let height = '';
      if (config.height != null && config.height !== '') {
        const numeric = Number(config.height);
        if (!Number.isFinite(numeric)) {
          html += drawioErrorHtml('Draw.io embed height must be a number.');
          continue;
        }
        height = String(Math.max(80, Math.min(2000, Math.round(numeric))));
      }
      html += drawioFigureHtml(fileId, caption, height);
    } else {
      buffer.push(line);
    }
  }
  flush();
  return { html, headings };
}

export async function hydrateDrawioEmbeds(container) {
  if (!container) return;
  const figures = Array.from(container.querySelectorAll('[data-drawio-embed]'));
  await Promise.all(figures.map(async (figure) => {
    const fileId = figure.dataset.drawioFileId || '';
    const canvas = figure.querySelector('[data-drawio-canvas]');
    if (!fileId || !canvas) return;
    try {
      const diagram = await dataSource.getDrawerDiagram(fileId);
      const svg = String(diagram?.svg || '').trim();
      if (!svg.startsWith('<svg')) throw new Error('The server returned an invalid diagram payload.');
      canvas.innerHTML = svg;
      const svgEl = canvas.querySelector('svg');
      if (svgEl) {
        svgEl.setAttribute('data-drawio-svg', fileId);
        if (figure.dataset.drawioHeight) {
          svgEl.style.maxHeight = `${figure.dataset.drawioHeight}px`;
          svgEl.style.width = 'auto';
          svgEl.style.maxWidth = '100%';
        }
      }
      if (Array.isArray(diagram?.warnings) && diagram.warnings.length && typeof diagram.warnings[0] === 'string') {
        const note = document.createElement('div');
        note.className = 'small text-body-secondary mt-1';
        note.dataset.drawioWarning = '1';
        note.textContent = diagram.warnings.join(' ');
        canvas.insertAdjacentElement('afterend', note);
      }
      figure.dataset.drawioLoaded = '1';
    } catch (error) {
      const raw = error?.message || 'The diagram file is missing or invalid.';
      const message = /^Unable to render draw\.io diagram:/i.test(raw) ? raw : `Unable to render draw.io diagram: ${raw}`;
      canvas.innerHTML = drawioErrorHtml(message);
      figure.dataset.drawioError = '1';
      const errorEl = canvas.querySelector('[data-drawio-embed-error]');
      if (errorEl) errorEl.setAttribute('data-drawio-error', fileId);
    }
  }));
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

const DRAWER_PERMISSION_KEYS = ['view', 'edit', 'review', 'publish', 'manage'];

export function effectiveAccessPreviewHtml(rows = [], { nodeMode = false } = {}) {
  const list = Array.isArray(rows) ? rows : [];
  if (!list.length) return '<div class="small text-body-secondary">No active users are mapped to this drawer yet.</div>';
  const permissionText = (perms = {}) => {
    const enabled = DRAWER_PERMISSION_KEYS.filter((key) => perms[key]);
    return enabled.length ? enabled.join(', ') : 'none';
  };
  const rowsHtml = list.map((row) => `<tr data-effective-user="${escapeHtml(row.userId || '')}">
    <td><strong>${escapeHtml(row.userName || row.userId || 'Unknown')}</strong><div class="small text-body-secondary">${escapeHtml(row.email || '')}</div>${row.tenantAdminOverride ? '<span class="tt-chip"><i class="bi bi-shield-lock" aria-hidden="true"></i>Tenant admin override</span>' : ''}${row.directDrawerAdmin ? ' <span class="tt-chip"><i class="bi bi-shield-check" aria-hidden="true"></i>Direct drawer admin</span>' : ''}</td>
    <td>${(row.roles || []).length ? row.roles.map((role) => `<span class="tt-chip">${escapeHtml(role)}</span>`).join(' ') : '<span class="text-body-secondary small">No drawer role</span>'}</td>
    <td class="small">${escapeHtml(permissionText(row.drawerPermissions || row.permissions || {}))}</td>
    ${nodeMode ? `<td class="small" data-effective-node-permissions>${escapeHtml(permissionText(row.permissions || {}))}${row.blockedByNode ? ' <span class="tt-chip tt-chip-warning"><i class="bi bi-slash-circle" aria-hidden="true"></i>Blocked by node override</span>' : ''}</td>` : ''}
  </tr>`).join('');
  return `<div class="table-responsive" data-effective-access-preview${nodeMode ? ' data-node-preview' : ''}><table class="table table-sm align-middle mb-0">
    <thead><tr><th>User / source</th><th>Drawer roles</th><th>Drawer permissions</th>${nodeMode ? '<th>Effective node permissions</th>' : ''}</tr></thead>
    <tbody>${rowsHtml}</tbody>
  </table></div>`;
}

export function accessEventsHtml(events = []) {
  const list = Array.isArray(events) ? events : [];
  if (!list.length) return '<div class="small text-body-secondary">No access changes recorded yet.</div>';
  return list.slice(0, 12).map((event) => `<div class="small border-bottom py-1" data-access-event="${escapeHtml(event.type || '')}">
    <span class="text-body-secondary">${escapeHtml(String(event.at || '').slice(0, 16).replace('T', ' '))} UTC</span> - ${escapeHtml(event.summary || event.type || '')} <span class="text-body-secondary">by ${escapeHtml(event.byName || event.by || 'System')}</span>${event.nodeTitle ? ` <span class="tt-chip">${escapeHtml(event.nodeTitle)}</span>` : ''}
  </div>`).join('');
}

export async function openNodeAccessModal(nodeId) {
  let data;
  try {
    data = await dataSource.getDrawerNodeAccess(nodeId);
  } catch (error) {
    toast(Object.values(error?.fields || {})[0] || error?.message || 'Unable to load node access.', { type: 'danger', title: 'Node access' });
    return null;
  }
  const meta = store.state.meta || {};
  const users = Array.isArray(meta.drawerUsers) && meta.drawerUsers.length ? meta.drawerUsers : (meta.assignableUsers || []);
  const groups = Array.isArray(meta.drawerGroups) && meta.drawerGroups.length ? meta.drawerGroups : (meta.groups || []);
  const roles = Array.isArray(meta.drawerRoles) && meta.drawerRoles.length
    ? meta.drawerRoles
    : [{ id: 'app:doc_drawer:drawer_reader', label: 'Reader' }, { id: 'app:doc_drawer:drawer_author', label: 'Author' }, { id: 'app:doc_drawer:drawer_reviewer', label: 'Reviewer' }, { id: 'app:doc_drawer:drawer_publisher', label: 'Publisher' }, { id: 'app:doc_drawer:drawer_admin', label: 'Admin' }];
  const roleOptions = (selected = '') => roles.map((role) => `<option value="${escapeHtml(role.id)}"${role.id === selected ? ' selected' : ''}>${escapeHtml(role.label || role.id)}</option>`).join('');
  const principalOptions = (type, selected = '') => {
    if (type === 'user') {
      return `<option value="">Select user...</option>${users.map((u) => `<option value="${escapeHtml(u.id)}"${u.id === selected ? ' selected' : ''}>${escapeHtml(u.name || u.label || u.id)}${u.email ? ` (${escapeHtml(u.email)})` : ''}</option>`).join('')}`;
    }
    if (type === 'group') {
      return `<option value="">Select team / group...</option>${groups.map((g) => `<option value="${escapeHtml(g.id)}"${g.id === selected ? ' selected' : ''}>${escapeHtml(g.name || g.label || g.id)}${g.code ? ` (${escapeHtml(g.code)})` : ''}</option>`).join('')}`;
    }
    return '';
  };
  const rowHtml = (entry = {}) => {
    const type = ['user', 'group', 'directory_group'].includes(entry.principalType) ? entry.principalType : 'user';
    return `<div class="tt-access-row" data-node-access-row>
      <select class="form-select form-select-sm" data-node-access-type aria-label="Principal type">
        <option value="user"${type === 'user' ? ' selected' : ''}>User</option>
        <option value="group"${type === 'group' ? ' selected' : ''}>Team / group</option>
        <option value="directory_group"${type === 'directory_group' ? ' selected' : ''}>AD / LDAP group</option>
      </select>
      <select class="form-select form-select-sm" data-node-access-principal aria-label="Principal"${type === 'directory_group' ? ' hidden' : ''}>${principalOptions(type, entry.principalId || '')}</select>
      <input class="form-control form-control-sm" data-node-access-directory placeholder="AD group name or DN" value="${escapeHtml(type === 'directory_group' ? (entry.principalId || '') : '')}" aria-label="Directory group"${type === 'user' || type === 'group' ? ' hidden' : ''}>
      <select class="form-select form-select-sm" data-node-access-role aria-label="Allowed drawer role"><option value="">Select role...</option>${roleOptions(entry.role || '')}</select>
      <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-remove-node-access aria-label="Remove access entry" title="Remove"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    </div>`;
  };
  const warnings = Array.isArray(data.warnings) ? data.warnings : [];
  const modal = openModal({
    title: `Node access - ${data.node?.title || 'Document'}`,
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-shield-lock mt-1" aria-hidden="true"></i>
        <div>
          Folder/page overrides are <strong>restrict-only allowlists</strong>: they narrow inherited permissions and never grant access beyond the drawer-level role ceiling. By default a node inherits its parent chain; breaking inheritance ignores parent folder/page restrictions while still respecting the drawer ceiling.
        </div>
      </div>
      ${warnings.length ? `<div class="alert alert-warning small" role="note" data-node-access-warning><strong>Access coverage</strong><ul class="mb-0 mt-1">${warnings.map((w) => `<li>${escapeHtml(w)}</li>`).join('')}</ul></div>` : ''}
      <div class="mb-3"><div class="small text-body-secondary">Drawer <span class="tt-mono">${escapeHtml(data.drawer?.key || '')}</span> - ${escapeHtml(data.drawer?.name || '')}${data.node?.restricted ? ' - node marked restricted' : ''}</div></div>
      <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" id="drawer-node-inherit-access" data-node-inherit-access ${data.inheritAccess ? 'checked' : ''}>
        <label class="form-check-label small" for="drawer-node-inherit-access">Inherit parent folder/page restrictions</label>
        <div class="form-text">Uncheck to explicitly break inheritance from parent overrides for this node and its descendants.</div>
      </div>
      <div class="alert alert-danger small d-none" data-node-access-error role="alert"></div>
      <div data-node-access-rows>${(data.access || []).map((entry) => rowHtml(entry)).join('') || rowHtml({})}</div>
      <button type="button" class="btn btn-sm btn-outline-secondary" data-add-node-access><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add allowlist entry</button>
      <hr>
      <h3 class="h6 fw-bold">Effective access preview</h3>
      <p class="small text-body-secondary">Resolved effective permissions for active tenant users at this node, matching backend enforcement.</p>
      <div data-node-effective-access>${effectiveAccessPreviewHtml(data.effectiveAccess || [], { nodeMode: true })}</div>
      <h3 class="h6 fw-bold mt-3">Access audit history</h3>
      <div data-node-access-events>${accessEventsHtml(data.events || [])}</div>`,
    footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-save-node-access><i class="bi bi-check2 me-1" aria-hidden="true"></i>Save node access</button>',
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
      toast('Node access updated.', { type: 'success', title: 'Access saved' });
      modal.hide();
      location.reload();
      return true;
    } catch (error) {
      const fields = error?.fields || {};
      errorEl.textContent = Object.values(fields)[0] || error?.message || 'Unable to save node access.';
      errorEl.classList.remove('d-none');
      save.disabled = false;
      return null;
    }
  });
  modal.show();
  return modal;
}
