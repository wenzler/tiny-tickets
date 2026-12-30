/** Doc Drawer file node: metadata, preview, download and immutable versions. */
import { drawerDataSource as dataSource } from './data.js';
import { canOperation } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { escapeHtml, badge, toast, confirmDialog } from '../../core/dom.js';
import { renderPluginLoadError } from './page-error.js';
import { emptyBlock } from '../project-widgets.js';
import { loadDrawerNavigation, fileContentUrl, formatBytes } from '../drawer-common.js';
import { renderEmptyState, renderAlert, renderChip, renderCardHead } from '../components.js';
import { t } from '../../i18n/messages.js';

export async function renderDrawerFilePage(navCtx) {
  const reloadPage = () => renderDrawerFilePage(navCtx);
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getDrawerNode(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/drawer', title: t('pages.drawerFile.unableLoad'), notFoundLabel: t('pages.drawerFile.notFoundEntity'), backHref: '#/drawer', backLabel: t('pages.drawerFile.backToDrawers') });
    return;
  }
  if (!navCtx.isCurrent() || data.node?.type !== 'file') return;
  const canEdit = canOperation('drawer_file', 'edit', data, { capabilityFallback: ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.manage'] });
  const actions = [`<a class="btn btn-outline-secondary" href="#/drawer/drawers/${encodeURIComponent(data.drawer.id)}"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerFile.backToDrawer'))}</a>`];
  if (canEdit) actions.push(`<button type="button" class="btn btn-primary" data-action="upload-version"><i class="bi bi-upload me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerFile.uploadNewVersion'))}</button>`);
  if (canEdit) actions.push(`<button type="button" class="btn btn-outline-danger" data-action="archive-node" data-node-id="${escapeHtml(id)}"><i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.archiveNodeAction'))}</button>`);
  const shell = renderShell({
    path: `/drawer/files/${encodeURIComponent(id)}`,
    title: data.node.title,
    subtitle: `${data.drawer.key} - ${data.drawer.name}`,
    actionsHtml: actions.join(' '),
    contentHtml: '',
  });
  await loadDrawerNavigation(shell, { activeDrawerId: data.drawer.id, activeNodeId: id, view: 'file' });
  if (!navCtx.isCurrent()) return;
  const file = data.file;
  const files = data.files || [];
  const isDrawio = Boolean(file && (String(file.extension || '').toLowerCase() === 'drawio' || /\.drawio$/i.test(String(file.filename || ''))));
  const preview = file ? (isDrawio
    ? '<div class="tt-drawio-file-preview" data-drawio-file-preview data-drawio-file-id="' + escapeHtml(file.id) + '"><div class="small text-body-secondary">' + escapeHtml(t('pages.drawerFile.renderingDrawio')) + '</div></div>'
    : file.mime.startsWith('image/')
      ? `<img class="tt-drawer-file-preview" src="${escapeHtml(fileContentUrl(file.id))}" alt="${escapeHtml(file.filename)}">`
      : file.mime === 'application/pdf'
        ? `<iframe class="tt-drawer-file-frame" src="${escapeHtml(fileContentUrl(file.id))}" title="${escapeHtml(file.filename)}"></iframe>`
        : renderEmptyState({ icon: "bi-file-earmark-arrow-down", contentHtml: escapeHtml(t('pages.drawerFile.noInlinePreview')) })) : '';
  shell.contentEl.innerHTML = `<div class="tt-breadcrumb"><a href="#/drawer"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerFile.drawersBreadcrumb'))}</a><span aria-hidden="true">/</span><a href="#/drawer/drawers/${encodeURIComponent(data.drawer.id)}">${escapeHtml(data.drawer.key)} - ${escapeHtml(data.drawer.name)}</a><span aria-hidden="true">/</span><span>${escapeHtml(data.node.title)}</span></div>
    ${file ? `<div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card">${renderCardHead({ titleHtml: `<i class="bi bi-file-earmark me-1" aria-hidden="true"></i>${escapeHtml(file.filename)}`, subtitleHtml: `${escapeHtml(file.mime)} - ${escapeHtml(formatBytes(file.sizeBytes))} - ${escapeHtml(t('pages.drawerFile.uploadedBy', { name: file.uploadedByName || t('pages.problemDetail.unknown') }))} - ${escapeHtml(String(file.createdAt || '').slice(0, 16).replace('T', ' '))} UTC`, actionsHtml: `<button type="button" class="btn btn-sm btn-primary" data-action="download-current"><i class="bi bi-download me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerFile.download'))}</button>` })}
          <div class="tt-card-body">${preview}</div>
        </section>
      </div>
      <div class="col-xl-4">
        <section class="tt-card mb-4">${renderCardHead({ titleHtml: `<i class="bi bi-info-circle" aria-hidden="true"></i>${escapeHtml(t('pages.drawerFile.fileDetails'))}` })}<div class="tt-card-body"><dl class="tt-info-list">
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.drawerFile.fileName'))}</dt><dd>${escapeHtml(file.filename)}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('catalogue.fields.fieldType'))}</dt><dd>${escapeHtml(file.mime)}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.drawerFile.size'))}</dt><dd>${escapeHtml(formatBytes(file.sizeBytes))}</dd></div>
          <div class="tt-info-row"><dt>SHA-256</dt><dd class="tt-mono small">${escapeHtml(file.sha256 || '')}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.drawerFile.restricted'))}</dt><dd>${data.node.restricted ? badge(t('pages.drawerFile.restricted'), 'warning', 'bi-lock') : escapeHtml(t('pages.drawerFile.no'))}</dd></div>
        </dl></div></section>
        <section class="tt-card">${renderCardHead({ titleHtml: `<i class="bi bi-clock-history" aria-hidden="true"></i>${escapeHtml(t('pages.drawerFile.versions'))} ${renderChip({ label: String(files.length) })}`, subtitleHtml: escapeHtml(t('pages.drawerFile.versionsSubtitle')) })}<div class="tt-card-body">
          ${files.length ? files.map((v) => `<div class="py-2 border-bottom small"><div class="d-flex flex-wrap justify-content-between gap-2"><strong>${escapeHtml(v.filename)}</strong>${v.id === file.id ? badge(t('pages.drawerFile.current'), 'success', 'bi-check2') : ''}</div><div class="text-body-secondary">${escapeHtml(formatBytes(v.sizeBytes))} - ${escapeHtml(v.uploadedByName || t('pages.problemDetail.unknown'))} - ${escapeHtml(String(v.createdAt || '').slice(0, 16).replace('T', ' '))}</div><div class="tt-mono text-body-secondary">${escapeHtml(String(v.sha256 || '').slice(0, 16))}</div></div>`).join('') : `<span class="small text-body-secondary">${escapeHtml(t('pages.drawerFile.noFileVersions'))}</span>`}
        </div></section>
      </div>
    </div>` : `<div class="tt-card"><div class="tt-card-body">${emptyBlock('bi-file-earmark-x', t('pages.drawerFile.noVersionTitle'), t('pages.drawerFile.noVersionMessage'))}</div></div>`}
    <input type="file" hidden data-upload-version-input>`;

  if (isDrawio && file) {
    const previewHost = shell.contentEl.querySelector('[data-drawio-file-preview]');
    try {
      const diagram = await dataSource.getDrawerDiagram(file.id);
      if (previewHost) {
        if (!navCtx.isCurrent()) return;
        previewHost.innerHTML = String(diagram?.svg || renderAlert({ tone: "warning", icon: null, role: "alert", className: "mb-0", contentHtml: escapeHtml(t('pages.drawerFile.noSvgOutput')) }))
          + (Array.isArray(diagram?.warnings) && diagram.warnings.length
            ? `<div class="small text-body-secondary mt-2" data-drawio-warning>${escapeHtml(diagram.warnings.join(' '))}</div>`
            : '');
      }
    } catch (error) {
      if (previewHost) {
        previewHost.innerHTML = renderAlert({ tone: "warning", icon: "bi-exclamation-triangle", role: "alert", className: "mb-0", dataAttrs: { "data-drawio-file-error": "" }, contentHtml: `${escapeHtml(error?.message || t('pages.drawerFile.unableRenderDrawio'))}` });
      }
    }
  }

  shell.app.addEventListener('click', async (event) => {
    if (event.target.closest('[data-action="download-current"]') && file) {
      try {
        const download = await dataSource.downloadDrawerFile(file.id);
        const url = URL.createObjectURL(download.blob);
        const link = document.createElement('a');
        link.href = url;
        link.download = download.filename || file.filename || 'file';
        document.body.appendChild(link);
        link.click();
        link.remove();
        window.setTimeout(() => URL.revokeObjectURL(url), 1000);
      } catch (error) { toast(error.message || t('pages.drawerFile.unableDownload'), { type: 'danger' }); }
      return;
    }
    if (event.target.closest('[data-action="upload-version"]')) {
      shell.contentEl.querySelector('[data-upload-version-input]')?.click();
      return;
    }
    if (event.target.closest('[data-action="archive-node"]')) {
      const confirmed = await confirmDialog({
        title: t('pages.drawerSpace.archiveNodeConfirmTitle'),
        message: t('pages.drawerSpace.archiveNodeConfirmMessage', { title: data.node.title }),
        confirmLabel: t('pages.drawerSpace.archiveNodeAction'),
        variant: 'danger',
      });
      if (!confirmed) return;
      try {
        await dataSource.archiveDrawerNode(id);
        toast(t('pages.drawerSpace.nodeArchivedToast'), { type: 'success' });
        window.location.hash = `#/drawer/drawers/${encodeURIComponent(data.drawer.id)}`;
      } catch (error) { toast(error?.message || t('pages.drawerSpace.archiveFailed'), { type: 'danger' }); }
    }
  });
  shell.contentEl.querySelector('[data-upload-version-input]')?.addEventListener('change', async (event) => {
    const chosen = event.target.files?.[0];
    if (!chosen) return;
    try {
      await dataSource.uploadDrawerFileVersion(id, chosen);
      toast(t('pages.drawerFile.uploadedToast'), { type: 'success' });
      await reloadPage();
    } catch (error) {
      const fields = error?.fields || {};
      toast(Object.values(fields)[0] || error?.message || t('pages.drawerFile.unableUploadVersion'), { type: 'danger' });
    }
  });
}
