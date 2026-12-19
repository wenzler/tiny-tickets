/** WYSIWYG Markdown editor for a Doc Drawer page (Milkdown Crepe vendored locally). */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { drawerAssetUrl, fileContentUrl, loadDrawerNavigation } from '../ui/drawer-common.js';

function ensureEditorCss() {
  if (document.getElementById('doc-drawer-editor-css')) return;
  const link = document.createElement('link');
  link.id = 'doc-drawer-editor-css';
  link.rel = 'stylesheet';
  link.href = drawerAssetUrl('vendor/doc-drawer/doc-drawer-editor.css');
  document.head.appendChild(link);
}

export async function renderDrawerEditorPage(navCtx) {
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getDrawerNode(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/drawer', title: 'Unable to load document', notFoundLabel: 'Document', backHref: '#/drawer', backLabel: 'Back to drawers' });
    return;
  }
  if (!navCtx.isCurrent() || data.node?.type !== 'page') return;
  if (!data.permissions?.canEdit) {
    shellFallback(navCtx, data, 'You do not have permission to edit this page.');
    return;
  }
  const drawerId = data.drawer.id;
  const node = data.node;
  const revision = data.revision || { markdown: '', title: node.title };
  if (revision.status === 'in_review') {
    const shell = renderShell({
      path: `/drawer/pages/${encodeURIComponent(id)}`,
      title: `Edit · ${node.title}`,
      subtitle: `${data.drawer.key} · ${data.drawer.name}`,
      actionsHtml: `<a class="btn btn-outline-secondary" href="#/drawer/pages/${encodeURIComponent(id)}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to document</a>`,
      contentHtml: `<div class="alert alert-warning"><i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>This revision is in review and cannot be edited. Withdraw the submission from the document page to make changes.</div>`,
    });
    await loadDrawerNavigation(shell, { activeDrawerId: drawerId, activeNodeId: id, view: 'page' });
    return;
  }
  const shell = renderShell({
    path: `/drawer/pages/${encodeURIComponent(id)}/edit`,
    title: `Edit · ${node.title}`,
    subtitle: `${data.drawer.key} · ${data.drawer.name}`,
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/drawer/pages/${encodeURIComponent(id)}">Cancel</a> <button type="button" class="btn btn-primary" data-action="save-page"><i class="bi bi-save me-1" aria-hidden="true"></i>Save revision</button>`,
    contentHtml: '',
  });
  await loadDrawerNavigation(shell, { activeDrawerId: drawerId, activeNodeId: id, view: 'page' });
  if (!navCtx.isCurrent()) return;
  ensureEditorCss();
  const limits = data.limits || {};
  const maxMb = Math.max(1, Math.round((limits.effectiveMaxBytes || 0) / 1048576));
  shell.contentEl.innerHTML = `<div class="tt-breadcrumb"><a href="#/drawer"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Drawers</a><span aria-hidden="true">/</span><a href="#/drawer/drawers/${encodeURIComponent(drawerId)}">${escapeHtml(data.drawer.key)} · ${escapeHtml(data.drawer.name)}</a><span aria-hidden="true">/</span><a href="#/drawer/pages/${encodeURIComponent(id)}">${escapeHtml(node.title)}</a><span aria-hidden="true">/</span><span>Edit</span></div>
    <section class="tt-card tt-drawer-editor-card">
      <div class="tt-card-body">
        <div class="row g-3 mb-3">
          <div class="col-md-7"><label class="form-label fw-semibold" for="drawer-edit-title">Title</label><input class="form-control" id="drawer-edit-title" maxlength="200" value="${escapeHtml(node.title)}"></div>
          <div class="col-md-5"><label class="form-label fw-semibold" for="drawer-edit-message">Revision note (optional)</label><input class="form-control" id="drawer-edit-message" maxlength="300" placeholder="What changed?"></div>
        </div>
        <div class="form-check mb-3">
          <input class="form-check-input" type="checkbox" id="drawer-edit-restricted"${node.restricted ? ' checked' : ''}>
          <label class="form-check-label" for="drawer-edit-restricted">Restricted — only drawer-assigned roles can read this page (approval by a drawer admin required)</label>
        </div>
        <div class="alert alert-info small d-flex flex-wrap justify-content-between gap-2" role="note">
          <span><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Paste or drop images directly into the document. Each save creates an immutable Markdown revision; old revisions and diff stay available.</span>
          <span class="text-body-secondary">Images/files up to ${escapeHtml(String(maxMb))} MB (server limit)</span>
        </div>
        <div class="tt-drawer-editor-host" data-drawer-editor-host></div>
        <textarea class="form-control tt-drawer-editor-fallback" data-drawer-editor-fallback rows="18" hidden placeholder="Markdown editor fallback">${escapeHtml(revision.markdown || '')}</textarea>
      </div>
    </section>`;

  const host = shell.contentEl.querySelector('[data-drawer-editor-host]');
  const fallback = shell.contentEl.querySelector('[data-drawer-editor-fallback]');
  let builder = null;
  let usingFallback = true;
  try {
    const mod = await import('../../vendor/doc-drawer/doc-drawer-editor.js');
    builder = mod.createDocDrawerEditor({
      root: host,
      defaultValue: revision.markdown || '',
      onUpload: async (file) => {
        const uploaded = await dataSource.uploadDrawerImage(drawerId, file, id);
        return uploaded.markdownUrl || `drawer-file://${uploaded.file?.id || ''}`;
      },
      proxyDomURL: (url) => (typeof url === 'string' && url.startsWith('drawer-file://')
        ? fileContentUrl(url.slice('drawer-file://'.length))
        : url),
    });
    await builder.create();
    usingFallback = false;
    fallback.hidden = true;
  } catch (error) {
    usingFallback = true;
    host.hidden = true;
    fallback.hidden = false;
  }

  const save = async () => {
    const button = shell.actionsEl.querySelector('[data-action="save-page"]');
    const title = shell.contentEl.querySelector('#drawer-edit-title')?.value.trim() || '';
    const message = shell.contentEl.querySelector('#drawer-edit-message')?.value.trim() || '';
    const restricted = Boolean(shell.contentEl.querySelector('#drawer-edit-restricted')?.checked);
    if (!title) { toast('Enter a document title.', { type: 'warning' }); return; }
    if (button) button.disabled = true;
    try {
      const markdown = (!usingFallback && builder) ? builder.getMarkdown() : (fallback.value || '');
      await dataSource.saveDrawerPage(id, { title, markdown, message, restricted });
      if (builder) { try { await builder.destroy(); } catch (error) { /* ignore */ } }
      toast('Revision saved.', { type: 'success', title: 'Document saved' });
      window.location.hash = `#/drawer/pages/${encodeURIComponent(id)}`;
    } catch (error) {
      const fields = error?.fields || {};
      toast(Object.values(fields)[0] || error?.message || 'Unable to save document.', { type: 'danger', title: 'Save failed' });
      if (button) button.disabled = false;
    }
  };

  shell.actionsEl.addEventListener('click', (event) => {
    if (event.target.closest('[data-action="save-page"]')) save();
  });
}

function shellFallback(navCtx, data, message) {
  if (!navCtx.isCurrent()) return;
  const nodeId = data.node?.id || '';
  renderPluginLoadError(navCtx, { status: 403, message }, {
    path: navCtx.path || (nodeId ? `/drawer/pages/${encodeURIComponent(nodeId)}/edit` : '/drawer'),
    title: 'Unable to edit document',
    notFoundLabel: 'Document',
    backHref: nodeId ? `#/drawer/pages/${encodeURIComponent(nodeId)}` : '#/drawer',
    backLabel: nodeId ? 'Back to document' : 'Back to drawers',
  });
}
