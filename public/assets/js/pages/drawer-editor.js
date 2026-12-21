/** WYSIWYG Markdown editor for a Doc Drawer page (Milkdown Crepe vendored locally). */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { drawerAssetUrl, fileContentUrl, loadDrawerNavigation, openDrawerModal } from '../ui/drawer-common.js';
import { renderAlert } from '../ui/components.js';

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
      contentHtml: renderAlert({ tone: "warning", icon: "bi-hourglass-split", role: "alert", contentHtml: `This revision is in review and cannot be edited. Withdraw the submission from the document page to make changes.` }),
    });
    await loadDrawerNavigation(shell, { activeDrawerId: drawerId, activeNodeId: id, view: 'page' });
    return;
  }
  const shell = renderShell({
    path: `/drawer/pages/${encodeURIComponent(id)}/edit`,
    title: `Edit · ${node.title}`,
    subtitle: `${data.drawer.key} · ${data.drawer.name}`,
    actionsHtml: `<button type="button" class="btn btn-outline-secondary" data-action="insert-drawio"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>Insert draw.io</button> <button type="button" class="btn btn-outline-secondary" data-action="insert-connector"><i class="bi bi-plug me-1" aria-hidden="true"></i>Insert connector</button> <a class="btn btn-outline-secondary" href="#/drawer/pages/${encodeURIComponent(id)}">Cancel</a> <button type="button" class="btn btn-primary" data-action="save-page"><i class="bi bi-save me-1" aria-hidden="true"></i>Save revision</button>`,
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
        ${renderAlert({ tone: "info", icon: null, className: "justify-content-between", contentHtml: `<span><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Paste or drop images directly into the document. Each save creates an immutable Markdown revision; old revisions and diff stay available.</span>
          <span class="text-body-secondary">Images/files up to ${escapeHtml(String(maxMb))} MB (server limit)</span>` })}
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

  const insertEditorMarkdown = (block) => {
    const current = (!usingFallback && builder) ? (builder.getMarkdown() || '') : (fallback.value || '');
    const separator = current.trim() === '' ? '' : (current.endsWith('\n') ? '\n' : '\n\n');
    const next = current + separator + block + '\n';
    if (!usingFallback && builder && typeof builder.setMarkdown === 'function') {
      builder.setMarkdown(next);
    } else {
      fallback.value = next;
      if (usingFallback) fallback.hidden = false;
    }
  };

  const openInsertDrawio = async () => {
    let result;
    try {
      result = await dataSource.listDrawerDiagrams(drawerId);
    } catch (error) {
      toast(error?.message || 'Unable to list drawer diagrams.', { type: 'danger', title: 'Draw.io diagrams' });
      return;
    }
    const diagrams = Array.isArray(result?.diagrams) ? result.diagrams : [];
    if (!diagrams.length) {
      toast('Upload a .drawio file in this drawer first, then insert it into the page.', { type: 'warning', title: 'No draw.io diagrams' });
      return;
    }
    openDrawerModal({
      title: 'Insert draw.io diagram',
      submitLabel: 'Insert diagram',
      bodyHtml: `<p class="small text-body-secondary">Choose an uploaded <code>.drawio</code> file. The page renders it offline as sanitized inline SVG for viewing and Print / PDF, and the revision manifest pins the diagram file hash.</p>
        <label class="form-label fw-semibold" for="drawer-insert-drawio-file">Diagram file</label>
        <select class="form-select mb-2" id="drawer-insert-drawio-file">${diagrams.map((d) => `<option value="${escapeHtml(d.fileId)}">${escapeHtml(d.title || d.filename)} (${escapeHtml(d.filename || 'diagram.drawio')})</option>`).join('')}</select>
        <label class="form-label fw-semibold" for="drawer-insert-drawio-caption">Caption (optional)</label>
        <input class="form-control mb-2" id="drawer-insert-drawio-caption" maxlength="300" placeholder="Diagram caption">
        <label class="form-label fw-semibold" for="drawer-insert-drawio-height">Maximum height in pixels (optional)</label>
        <input class="form-control mb-2" type="number" min="80" max="2000" id="drawer-insert-drawio-height" placeholder="e.g. 420">
        <div class="form-text">Inserts a <code>:::drawio{...}</code> embed block. In-browser editing is deferred; use Upload new version on the diagram file to revise it, then update the embed if the file id changes.</div>`,
      onSubmit: async (form) => {
        const fileId = form.querySelector('#drawer-insert-drawio-file').value.trim();
        if (!/^[A-Za-z0-9_]+$/.test(fileId)) throw new Error('Choose a valid draw.io diagram file.');
        const caption = form.querySelector('#drawer-insert-drawio-caption').value.trim();
        const heightRaw = form.querySelector('#drawer-insert-drawio-height').value.trim();
        const config = { fileId };
        if (caption) config.caption = caption;
        if (heightRaw) {
          const height = Number(heightRaw);
          if (!Number.isFinite(height) || height < 80 || height > 2000) throw new Error('Maximum height must be between 80 and 2000 pixels.');
          config.height = Math.round(height);
        }
        const block = ':::drawio' + JSON.stringify(config);
        insertEditorMarkdown(block);
        toast('Draw.io diagram block inserted.', { type: 'success', title: 'Insert diagram' });
        return true;
      },
    });
  };

  const openInsertConnector = async () => {
    let result;
    try {
      result = await dataSource.listDrawerConnectorOptions();
    } catch (error) {
      toast(error?.message || 'Unable to list connector options.', { type: 'danger', title: 'Connectors' });
      return;
    }
    const connectors = Array.isArray(result?.connectors) ? result.connectors : [];
    if (!connectors.length) {
      toast('Ask a drawer administrator to configure an active external connector first.', { type: 'warning', title: 'No connectors configured' });
      return;
    }
    openDrawerModal({
      title: 'Insert connector embed',
      submitLabel: 'Insert connector',
      bodyHtml: `<p class="small text-body-secondary">Embed data from an admin-managed connector through the server-side proxy. Snapshot mode freezes the response with the revision hash and workflow approval; live mode fetches at view time and is labelled Live data.</p>
        <label class="form-label fw-semibold" for="drawer-insert-connector-id">Connector</label>
        <select class="form-select mb-2" id="drawer-insert-connector-id">${connectors.map((c) => `<option value="${escapeHtml(c.id)}">${escapeHtml(c.name)} (${escapeHtml(c.type)})</option>`).join('')}</select>
        <label class="form-label fw-semibold" for="drawer-insert-connector-operation">Operation</label>
        <select class="form-select mb-2" id="drawer-insert-connector-operation"></select>
        <div class="form-text mb-2" data-connector-operation-hint></div>
        <label class="form-label fw-semibold" for="drawer-insert-connector-mode">Mode</label>
        <select class="form-select mb-2" id="drawer-insert-connector-mode"><option value="snapshot">Snapshot - freeze response in this revision (signed/approved)</option><option value="live">Live - fetch at view time (Live data badge)</option></select>
        <label class="form-label fw-semibold" for="drawer-insert-connector-title">Title (optional)</label>
        <input class="form-control mb-2" id="drawer-insert-connector-title" maxlength="200" placeholder="Connector block title">
        <label class="form-label fw-semibold" for="drawer-insert-connector-params">Parameters (JSON object, optional)</label>
        <textarea class="form-control font-monospace" id="drawer-insert-connector-params" rows="3" placeholder='{"jql":"project = OPS"}'></textarea>
        <div class="form-text">Parameters only fill placeholders in the configured operation template; the connector base URL is managed by administrators, never by document content.</div>`,
      onReady: (form) => {
        const connectorSelect = form.querySelector('#drawer-insert-connector-id');
        const operationSelect = form.querySelector('#drawer-insert-connector-operation');
        const hint = form.querySelector('[data-connector-operation-hint]');
        const refreshOperations = () => {
          const connector = connectors.find((c) => c.id === connectorSelect.value) || connectors[0];
          const ops = Array.isArray(connector?.operations) ? connector.operations : [];
          operationSelect.innerHTML = ops.map((op) => `<option value="${escapeHtml(op.id)}">${escapeHtml(op.label || op.id)}</option>`).join('');
          const op = ops[0] || null;
          hint.textContent = op ? `Required params: ${(op.requiredParams || []).join(', ') || 'none'} | Allowed: ${(op.allowedParams || []).join(', ') || 'none'}` : 'This connector has no operations.';
        };
        connectorSelect.addEventListener('change', refreshOperations);
        operationSelect.addEventListener('change', () => {
          const connector = connectors.find((c) => c.id === connectorSelect.value) || connectors[0];
          const op = (connector?.operations || []).find((o) => o.id === operationSelect.value);
          hint.textContent = op ? `Required params: ${(op.requiredParams || []).join(', ') || 'none'} | Allowed: ${(op.allowedParams || []).join(', ') || 'none'}` : '';
        });
        refreshOperations();
      },
      onSubmit: async (form) => {
        const connector = form.querySelector('#drawer-insert-connector-id').value.trim();
        const operation = form.querySelector('#drawer-insert-connector-operation').value.trim();
        const mode = form.querySelector('#drawer-insert-connector-mode').value === 'live' ? 'live' : 'snapshot';
        const title = form.querySelector('#drawer-insert-connector-title').value.trim();
        const rawParams = form.querySelector('#drawer-insert-connector-params').value.trim();
        let params = {};
        if (rawParams !== '') {
          try {
            params = JSON.parse(rawParams);
          } catch (error) {
            throw new Error('Parameters must be a valid JSON object.');
          }
          if (!params || typeof params !== 'object' || Array.isArray(params)) throw new Error('Parameters must be a JSON object.');
        }
        if (!/^[A-Za-z0-9_.-]{1,100}$/.test(connector) || !/^[A-Za-z0-9_-]{1,60}$/.test(operation)) throw new Error('Choose a valid connector and operation.');
        let config;
        if (connector.startsWith('scope_crepe.')) {
          config = { connector, mode };
          if (title) config.title = title;
          Object.assign(config, params);
        } else {
          config = { connector, operation, mode };
          if (title) config.title = title;
          if (Object.keys(params).length) config.params = params;
        }
        insertEditorMarkdown(':::connector' + JSON.stringify(config));
        toast('Connector block inserted.', { type: 'success', title: 'Insert connector' });
        return true;
      },
    });
  };

  shell.actionsEl.addEventListener('click', (event) => {
    if (event.target.closest('[data-action="insert-drawio"]')) { openInsertDrawio(); return; }
    if (event.target.closest('[data-action="insert-connector"]')) { openInsertConnector(); return; }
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
