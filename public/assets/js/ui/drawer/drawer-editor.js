/** WYSIWYG Markdown editor for a Doc Drawer page (Milkdown Crepe vendored locally). */
import { drawerDataSource as dataSource } from './data.js';
import { canOperation } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { escapeHtml, toast } from '../../core/dom.js';
import { renderPluginLoadError } from './page-error.js';
import { drawerAssetUrl, fileContentUrl, loadDrawerNavigation, openDrawerModal } from '../drawer-common.js';
import { renderAlert } from '../components.js';
import { t } from '../../i18n/messages.js';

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
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/drawer', title: t('pages.drawerEditor.unableLoad'), notFoundLabel: t('pages.drawerEditor.notFoundEntity'), backHref: '#/drawer', backLabel: t('pages.drawerEditor.backToDrawers') });
    return;
  }
  if (!navCtx.isCurrent() || data.node?.type !== 'page') return;
  if (!canOperation('drawer_page', 'edit', data, { capabilityFallback: ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.manage'] })) {
    shellFallback(navCtx, data, t('pages.drawerEditor.noEditPermission'));
    return;
  }
  const drawerId = data.drawer.id;
  const node = data.node;
  const revision = data.revision || { markdown: '', title: node.title };
  if (revision.status === 'in_review') {
    const shell = renderShell({
      path: `/drawer/pages/${encodeURIComponent(id)}`,
      title: t('pages.drawerEditor.editPageTitle', { title: node.title }),
      subtitle: `${data.drawer.key} - ${data.drawer.name}`,
      actionsHtml: `<a class="btn btn-outline-secondary" href="#/drawer/pages/${encodeURIComponent(id)}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerEditor.backToDocument'))}</a>`,
      contentHtml: renderAlert({ tone: "warning", icon: "bi-hourglass-split", role: "alert", contentHtml: escapeHtml(t('pages.drawerEditor.alertInReview')) }),
    });
    await loadDrawerNavigation(shell, { activeDrawerId: drawerId, activeNodeId: id, view: 'page' });
    return;
  }
  const shell = renderShell({
    path: `/drawer/pages/${encodeURIComponent(id)}/edit`,
    title: t('pages.drawerEditor.editPageTitle', { title: node.title }),
    subtitle: `${data.drawer.key} - ${data.drawer.name}`,
    actionsHtml: `<button type="button" class="btn btn-outline-secondary" data-action="insert-drawio"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerEditor.insertDrawio'))}</button> <button type="button" class="btn btn-outline-secondary" data-action="insert-connector"><i class="bi bi-plug me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerEditor.insertConnector'))}</button> <a class="btn btn-outline-secondary" href="#/drawer/pages/${encodeURIComponent(id)}">${escapeHtml(t('catalogue.fields.cancel'))}</a> <button type="button" class="btn btn-primary" data-action="save-page"><i class="bi bi-save me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerEditor.saveRevision'))}</button>`,
    contentHtml: '',
  });
  await loadDrawerNavigation(shell, { activeDrawerId: drawerId, activeNodeId: id, view: 'page' });
  if (!navCtx.isCurrent()) return;
  ensureEditorCss();
  const limits = data.limits || {};
  const maxMb = Math.max(1, Math.round((limits.effectiveMaxBytes || 0) / 1048576));
  shell.contentEl.innerHTML = `<div class="tt-breadcrumb"><a href="#/drawer"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerEditor.drawersBreadcrumb'))}</a><span aria-hidden="true">/</span><a href="#/drawer/drawers/${encodeURIComponent(drawerId)}">${escapeHtml(data.drawer.key)} - ${escapeHtml(data.drawer.name)}</a><span aria-hidden="true">/</span><a href="#/drawer/pages/${encodeURIComponent(id)}">${escapeHtml(node.title)}</a><span aria-hidden="true">/</span><span>${escapeHtml(t('catalogue.fields.edit'))}</span></div>
    <section class="tt-card tt-drawer-editor-card">
      <div class="tt-card-body">
        <div class="row g-3 mb-3">
          <div class="col-md-7"><label class="form-label fw-semibold" for="drawer-edit-title">${escapeHtml(t('pages.drawerEditor.titleLabel'))}</label><input class="form-control" id="drawer-edit-title" maxlength="200" value="${escapeHtml(node.title)}"></div>
          <div class="col-md-5"><label class="form-label fw-semibold" for="drawer-edit-message">${escapeHtml(t('pages.drawerEditor.revisionNote'))}</label><input class="form-control" id="drawer-edit-message" maxlength="300" placeholder="${escapeHtml(t('pages.drawerEditor.revisionNotePlaceholder'))}"></div>
        </div>
        <div class="form-check mb-3">
          <input class="form-check-input" type="checkbox" id="drawer-edit-restricted"${node.restricted ? ' checked' : ''}>
          <label class="form-check-label" for="drawer-edit-restricted">${escapeHtml(t('pages.drawerEditor.restrictedLabel'))}</label>
        </div>
        ${renderAlert({ tone: "info", icon: null, className: "justify-content-between", contentHtml: `<span><i class="bi bi-info-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerEditor.editorInfo'))}</span>
          <span class="text-body-secondary">${escapeHtml(t('pages.drawerEditor.imagesLimit', { mb: String(maxMb) }))}</span>` })}
        <div class="tt-drawer-editor-host" data-drawer-editor-host></div>
        <textarea class="form-control tt-drawer-editor-fallback" data-drawer-editor-fallback rows="18" hidden placeholder="${escapeHtml(t('pages.drawerEditor.fallbackPlaceholder'))}">${escapeHtml(revision.markdown || '')}</textarea>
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
    if (!title) { toast(t('pages.drawerEditor.titleRequired'), { type: 'warning' }); return; }
    if (button) button.disabled = true;
    try {
      const markdown = (!usingFallback && builder) ? builder.getMarkdown() : (fallback.value || '');
      await dataSource.saveDrawerPage(id, { title, markdown, message, restricted });
      if (builder) { try { await builder.destroy(); } catch (error) { /* ignore */ } }
      toast(t('pages.drawerEditor.savedToast'), { type: 'success', title: t('pages.drawerEditor.savedTitle') });
      window.location.hash = `#/drawer/pages/${encodeURIComponent(id)}`;
    } catch (error) {
      const fields = error?.fields || {};
      toast(Object.values(fields)[0] || error?.message || t('pages.drawerEditor.saveFailedFallback'), { type: 'danger', title: t('pages.releases.saveFailedTitle') });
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
      toast(error?.message || t('pages.drawerEditor.listDiagramsFailed'), { type: 'danger', title: t('pages.drawerEditor.diagramsTitle') });
      return;
    }
    const diagrams = Array.isArray(result?.diagrams) ? result.diagrams : [];
    if (!diagrams.length) {
      toast(t('pages.drawerEditor.noDiagramsToast'), { type: 'warning', title: t('pages.drawerEditor.noDiagramsTitle') });
      return;
    }
    openDrawerModal({
      title: t('pages.drawerEditor.insertDiagramTitle'),
      submitLabel: t('pages.drawerEditor.insertDiagramSubmit'),
      bodyHtml: `<p class="small text-body-secondary">${escapeHtml(t('pages.drawerEditor.drawioIntroBefore'))}<code>.drawio</code>${escapeHtml(t('pages.drawerEditor.drawioIntroAfter'))}</p>
        <label class="form-label fw-semibold" for="drawer-insert-drawio-file">${escapeHtml(t('pages.drawerEditor.diagramFileLabel'))}</label>
        <select class="form-select mb-2" id="drawer-insert-drawio-file">${diagrams.map((d) => `<option value="${escapeHtml(d.fileId)}">${escapeHtml(d.title || d.filename)} (${escapeHtml(d.filename || 'diagram.drawio')})</option>`).join('')}</select>
        <label class="form-label fw-semibold" for="drawer-insert-drawio-caption">${escapeHtml(t('pages.drawerEditor.captionLabel'))}</label>
        <input class="form-control mb-2" id="drawer-insert-drawio-caption" maxlength="300" placeholder="${escapeHtml(t('pages.drawerEditor.captionPlaceholder'))}">
        <label class="form-label fw-semibold" for="drawer-insert-drawio-height">${escapeHtml(t('pages.drawerEditor.maxHeightLabel'))}</label>
        <input class="form-control mb-2" type="number" min="80" max="2000" id="drawer-insert-drawio-height" placeholder="${escapeHtml(t('pages.drawerEditor.maxHeightPlaceholder'))}">
        <div class="form-text">${escapeHtml(t('pages.drawerEditor.drawioHelpBefore'))}<code>:::drawio{...}</code>${escapeHtml(t('pages.drawerEditor.drawioHelpAfter'))}</div>`,
      onSubmit: async (form) => {
        const fileId = form.querySelector('#drawer-insert-drawio-file').value.trim();
        if (!/^[A-Za-z0-9_]+$/.test(fileId)) throw new Error(t('pages.drawerEditor.invalidDiagramFile'));
        const caption = form.querySelector('#drawer-insert-drawio-caption').value.trim();
        const heightRaw = form.querySelector('#drawer-insert-drawio-height').value.trim();
        const config = { fileId };
        if (caption) config.caption = caption;
        if (heightRaw) {
          const height = Number(heightRaw);
          if (!Number.isFinite(height) || height < 80 || height > 2000) throw new Error(t('pages.drawerEditor.invalidHeight'));
          config.height = Math.round(height);
        }
        const block = ':::drawio' + JSON.stringify(config);
        insertEditorMarkdown(block);
        toast(t('pages.drawerEditor.diagramInsertedToast'), { type: 'success', title: t('pages.drawerEditor.insertDiagramToastTitle') });
        return true;
      },
    });
  };

  const openInsertConnector = async () => {
    let result;
    try {
      result = await dataSource.listDrawerConnectorOptions();
    } catch (error) {
      toast(error?.message || t('pages.drawerEditor.listConnectorsFailed'), { type: 'danger', title: t('pages.drawerEditor.connectorsTitle') });
      return;
    }
    const connectors = Array.isArray(result?.connectors) ? result.connectors : [];
    if (!connectors.length) {
      toast(t('pages.drawerEditor.noConnectorsToast'), { type: 'warning', title: t('pages.drawerEditor.noConnectorsTitle') });
      return;
    }
    openDrawerModal({
      title: t('pages.drawerEditor.insertConnectorTitle'),
      submitLabel: t('pages.drawerEditor.insertConnectorSubmit'),
      bodyHtml: `<p class="small text-body-secondary">${escapeHtml(t('pages.drawerEditor.connectorIntro'))}</p>
        <label class="form-label fw-semibold" for="drawer-insert-connector-id">${escapeHtml(t('pages.drawerEditor.connectorLabel'))}</label>
        <select class="form-select mb-2" id="drawer-insert-connector-id">${connectors.map((c) => `<option value="${escapeHtml(c.id)}">${escapeHtml(c.name)} (${escapeHtml(c.type)})</option>`).join('')}</select>
        <label class="form-label fw-semibold" for="drawer-insert-connector-operation">${escapeHtml(t('pages.drawerEditor.operationLabel'))}</label>
        <select class="form-select mb-2" id="drawer-insert-connector-operation"></select>
        <div class="form-text mb-2" data-connector-operation-hint></div>
        <label class="form-label fw-semibold" for="drawer-insert-connector-mode">${escapeHtml(t('pages.drawerEditor.modeLabel'))}</label>
        <select class="form-select mb-2" id="drawer-insert-connector-mode"><option value="snapshot">${escapeHtml(t('pages.drawerEditor.snapshotOption'))}</option><option value="live">${escapeHtml(t('pages.drawerEditor.liveOption'))}</option></select>
        <label class="form-label fw-semibold" for="drawer-insert-connector-title">${escapeHtml(t('pages.drawerEditor.titleOptionalLabel'))}</label>
        <input class="form-control mb-2" id="drawer-insert-connector-title" maxlength="200" placeholder="${escapeHtml(t('pages.drawerEditor.connectorTitlePlaceholder'))}">
        <label class="form-label fw-semibold" for="drawer-insert-connector-params">${escapeHtml(t('pages.drawerEditor.paramsLabel'))}</label>
        <textarea class="form-control font-monospace" id="drawer-insert-connector-params" rows="3" placeholder='{"jql":"project = OPS"}'></textarea>
        <div class="form-text">${escapeHtml(t('pages.drawerEditor.connectorHelp'))}</div>`,
      onReady: (form) => {
        const connectorSelect = form.querySelector('#drawer-insert-connector-id');
        const operationSelect = form.querySelector('#drawer-insert-connector-operation');
        const hint = form.querySelector('[data-connector-operation-hint]');
        const operationHint = (op) => (op
          ? t('pages.drawerEditor.requiredParamsHint', {
            required: (op.requiredParams || []).join(', ') || t('pages.drawerEditor.noneValue'),
            allowed: (op.allowedParams || []).join(', ') || t('pages.drawerEditor.noneValue'),
          })
          : '');
        const refreshOperations = () => {
          const connector = connectors.find((c) => c.id === connectorSelect.value) || connectors[0];
          const ops = Array.isArray(connector?.operations) ? connector.operations : [];
          operationSelect.innerHTML = ops.map((op) => `<option value="${escapeHtml(op.id)}">${escapeHtml(op.label || op.id)}</option>`).join('');
          const op = ops[0] || null;
          hint.textContent = op ? operationHint(op) : t('pages.drawerEditor.noOperations');
        };
        connectorSelect.addEventListener('change', refreshOperations);
        operationSelect.addEventListener('change', () => {
          const connector = connectors.find((c) => c.id === connectorSelect.value) || connectors[0];
          const op = (connector?.operations || []).find((o) => o.id === operationSelect.value);
          hint.textContent = operationHint(op);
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
            throw new Error(t('pages.drawerEditor.invalidParamsJson'));
          }
          if (!params || typeof params !== 'object' || Array.isArray(params)) throw new Error(t('pages.drawerEditor.invalidParamsObject'));
        }
        if (!/^[A-Za-z0-9_.-]{1,100}$/.test(connector) || !/^[A-Za-z0-9_-]{1,60}$/.test(operation)) throw new Error(t('pages.drawerEditor.invalidConnectorSelection'));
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
        toast(t('pages.drawerEditor.connectorInsertedToast'), { type: 'success', title: t('pages.drawerEditor.insertConnectorToastTitle') });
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
    title: t('pages.drawerEditor.unableEditTitle'),
    notFoundLabel: t('pages.drawerEditor.notFoundEntity'),
    backHref: nodeId ? `#/drawer/pages/${encodeURIComponent(nodeId)}` : '#/drawer',
    backLabel: nodeId ? t('pages.drawerEditor.backToDocument') : t('pages.drawerEditor.backToDrawers'),
  });
}
