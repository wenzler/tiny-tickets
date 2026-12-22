/** Read-only Doc Drawer page view with section indexes and print/PDF support. */
import { dataSource } from '../data/index.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { emptyBlock } from '../ui/project-widgets.js';
import { renderMarkdownHtml, hydrateDrawioEmbeds, hydrateConnectorEmbeds, loadDrawerNavigation, fileContentUrl, openDrawerModal, openNodeAccessModal } from '../ui/drawer-common.js';
import { crumbsHtml, manifestPdfUrl, manifestBundleUrl, fileToBase64, signManifestHash } from '../ui/drawer-manifest-helpers.js';
import { renderDecoration } from '../ui/decoration.js';
import { drawerManifestStatusBadge, drawerWorkflowStatusBadge } from '../ui/decorators/drawer.js';
import { renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { t } from '../i18n/messages.js';

export async function renderDrawerPagePage(navCtx) {
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getDrawerNode(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/drawer', title: t('pages.drawerPage.unableLoad'), notFoundLabel: t('pages.drawerPage.notFoundEntity'), backHref: '#/drawer', backLabel: t('pages.drawerPage.backToDrawers') });
    return;
  }
  if (!navCtx.isCurrent() || data.node?.type !== 'page') return;
  const pageFallback = ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.review', 'app:doc_drawer:drawer.publish', 'app:doc_drawer:drawer.manage'];
  const canEdit = canOperation('drawer_page', 'edit', data, { capabilityFallback: pageFallback });
  const actions = [];
  if (canEdit && data.canSave !== false) actions.push(`<a class="btn btn-primary" href="#/drawer/pages/${encodeURIComponent(id)}/edit"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.editDraft'))}</a>`);
  if (canOperation('drawer_page', 'submit', data, { capabilityFallback: ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.manage'] })) actions.push(`<button type="button" class="btn btn-outline-primary" data-drawer-workflow="submit"><i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.submitForReview'))}</button>`);
  if (canOperation('drawer_page', 'withdraw', data, { capabilityFallback: ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.manage'] })) actions.push(`<button type="button" class="btn btn-outline-secondary" data-drawer-workflow="withdraw"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.withdraw'))}</button>`);
  if (canOperation('drawer_page', 'approve', data, { capabilityFallback: ['app:doc_drawer:drawer.publish', 'app:doc_drawer:drawer.manage'] })) actions.push(`<button type="button" class="btn btn-success" data-drawer-workflow="approve"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.approve'))}</button>`);
  if (canOperation('drawer_page', 'reject', data, { capabilityFallback: ['app:doc_drawer:drawer.review', 'app:doc_drawer:drawer.manage'] })) actions.push(`<button type="button" class="btn btn-outline-danger" data-drawer-workflow="reject"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.requestChanges'))}</button>`);
  if (canOperation('drawer_page', 'publish', data, { capabilityFallback: ['app:doc_drawer:drawer.publish', 'app:doc_drawer:drawer.manage'] })) actions.push(`<button type="button" class="btn btn-success" data-drawer-workflow="publish"><i class="bi bi-globe2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.knowledge.actionPublish'))}</button>`);
  if (canOperation('drawer_page', 'manage', data, { capabilityFallback: ['app:doc_drawer:drawer.manage'] })) actions.push(`<button type="button" class="btn btn-outline-secondary" data-action="node-access"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.access'))}</button>`);
  if (canEdit) actions.push(`<button type="button" class="btn btn-outline-danger" data-action="archive-node" data-node-id="${escapeHtml(id)}"><i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerSpace.archiveNodeAction'))}</button>`);
  actions.push(`<a class="btn btn-outline-secondary" href="#/drawer/pages/${encodeURIComponent(id)}/history"><i class="bi bi-clock-history me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.historyAndDiff'))}</a>`);
  actions.push(`<button type="button" class="btn btn-outline-secondary" data-action="print-page"><i class="bi bi-printer me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.printPdf'))}</button>`);

  const shell = renderShell({
    path: `/drawer/pages/${encodeURIComponent(id)}`,
    title: data.node.title,
    subtitle: `${data.drawer.key} - ${data.drawer.name}`,
    actionsHtml: actions.join(' '),
    contentHtml: '',
  });
  await loadDrawerNavigation(shell, { activeDrawerId: data.drawer.id, activeNodeId: data.node.id, view: 'page' });
  if (!navCtx.isCurrent()) return;

  const revision = data.revision || null;
  const rendered = revision ? renderMarkdownHtml(revision.markdown || '', { connectorSnapshots: revision.connectorSnapshots || [] }) : { html: '', headings: [] };
  const headings = rendered.headings || [];
  const tocHtml = headings.length ? `<section class="tt-card tt-drawer-toc mb-3" aria-labelledby="drawer-toc-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-list-ol" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.sectionIndex'))}`, headingId: "drawer-toc-title" })}
      <div class="tt-card-body"><ul class="tt-drawer-toc-list">${headings.map((h) => `<li class="tt-drawer-toc-level-${escapeHtml(String(h.level))}"><a href="#${escapeHtml(h.id)}" data-drawer-anchor="${escapeHtml(h.id)}">${escapeHtml(h.text)}</a></li>`).join('')}</ul></div>
    </section>` : '';
  const children = (data.node.children || []).filter((c) => !c.archived);
  const childHtml = children.length ? `<section class="tt-card tt-drawer-children-index mb-3" aria-labelledby="drawer-children-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.contents'))} ${renderChip({ contentHtml: `${escapeHtml(String(children.length))}` })}`, headingId: "drawer-children-title" })}
      <div class="tt-card-body"><ul class="tt-drawer-child-list">${children.map((child) => {
        const href = child.type === 'page' ? `#/drawer/pages/${encodeURIComponent(child.id)}` : child.type === 'file' ? `#/drawer/files/${encodeURIComponent(child.id)}` : '';
        const icon = child.type === 'page' ? 'bi-file-earmark-richtext' : child.type === 'folder' ? 'bi-folder2' : 'bi-file-earmark-arrow-down';
        return `<li><i class="bi ${icon}" aria-hidden="true"></i>${href ? `<a href="${href}">${escapeHtml(child.title)}</a>` : escapeHtml(child.title)}</li>`;
      }).join('')}</ul></div>
    </section>` : '';
  const attachments = revision?.attachments || [];
  const attachmentsHtml = attachments.length ? `<section class="tt-card tt-drawer-attachments mt-3" aria-labelledby="drawer-attach-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-paperclip" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.referencedFiles'))} ${renderChip({ contentHtml: `${escapeHtml(String(attachments.length))}` })}`, headingId: "drawer-attach-title" })}
      <div class="tt-card-body">${attachments.map((att) => `<div class="d-flex flex-wrap justify-content-between gap-2 py-1 border-bottom small"><span><i class="bi bi-file-earmark me-1" aria-hidden="true"></i>${escapeHtml(att.filename || att.id)}</span><a href="${escapeHtml(fileContentUrl(att.id, true))}">${escapeHtml(t('pages.drawerPage.download'))}</a></div>`).join('')}</div>
    </section>` : '';

  const status = revision?.status || 'draft';
  const published = data.publishedRevision || null;
  const isUnpublishedDraft = canEdit && status !== 'published';
  let workflowNotice = '';
  if (isUnpublishedDraft) {
    workflowNotice = `${renderAlert({ tone: "warning", icon: null, dataAttrs: {"data-workflow-notice": ""}, contentHtml: `<span><i class="bi bi-info-circle me-1" aria-hidden="true"></i>${published
        ? escapeHtml(t('pages.drawerPage.readersSeePublished', {
          revision: String(published.revisionNumber),
          titleSuffix: published.title && published.title !== data.node.title ? t('pages.drawerPage.publishedTitleSuffix', { title: published.title }) : '',
        }))
        : escapeHtml(t('pages.drawerPage.notPublishedNotice'))}</span>` })}`;
  }
  const approvalHtml = revision?.approval ? `<div class="small text-body-secondary mt-2" data-approval-info><i class="bi bi-patch-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.approvedBy', { name: revision.approval.byName || t('pages.problemDetail.unknown') }))}${revision.approval.selfApproved ? escapeHtml(t('pages.drawerPage.selfApprovedSole')) : ''} - ${escapeHtml(String(revision.approval.at || '').slice(0, 16).replace('T', ' '))} UTC${revision.approval.note ? ` - ${escapeHtml(revision.approval.note)}` : ''}</div>` : '';
  shell.contentEl.innerHTML = `<div class="tt-drawer-page-wrap">${crumbsHtml(data)}
    ${workflowNotice}
    <div class="row g-4 tt-drawer-print-grid">
      <div class="col-xl-8 tt-drawer-print-main">
        <article class="tt-card tt-drawer-doc" data-drawer-page="${escapeHtml(data.node.id)}" data-workflow-status="${escapeHtml(status)}">
          <div class="tt-drawer-doc-head">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
              ${badge(data.node.restricted ? t('pages.drawerPage.restricted') : t('pages.drawerPage.tenantWideRead'), data.node.restricted ? 'warning' : 'info', data.node.restricted ? 'bi-lock' : 'bi-people')}
              ${renderDecoration(drawerWorkflowStatusBadge(status))}
              ${revision ? `${renderChip({ contentHtml: `<i class="bi bi-clock-history" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.revisionChip', { number: String(revision.revisionNumber) }))}` })}${renderChip({ className: 'tt-mono', title: t('pages.drawerPage.contentHash'), label: String(revision.hash || '').slice(0, 10) })}` : ''}
            </div>
            <h1 class="tt-drawer-doc-title">${escapeHtml(revision?.title || data.node.title)}</h1>
            <div class="tt-drawer-doc-meta">${revision ? `${escapeHtml(revision.authorName || t('pages.problemDetail.unknown'))} - ${escapeHtml(String(revision.createdAt || '').slice(0, 16).replace('T', ' '))} UTC${revision.message ? ` - ${escapeHtml(revision.message)}` : ''}` : escapeHtml(t('pages.drawerPage.noRevisionRecorded'))}</div>
            ${approvalHtml}
          </div>
          <div class="tt-drawer-doc-content">${revision ? (rendered.html || `<p class="text-body-secondary">${escapeHtml(t('pages.drawerPage.emptyPageContent'))}</p>`) : emptyBlock('bi-journal-text', t('pages.drawerPage.noRevisionTitle'), t('pages.drawerPage.noRevisionMessage'))}</div>
        </article>
        ${attachmentsHtml}
      </div>
      <div class="col-xl-4 tt-drawer-index-rail">
        <section class="tt-card mb-3" aria-labelledby="drawer-manifests-title" data-drawer-manifests-card>
          ${renderCardHead({ titleHtml: `<i class="bi bi-file-earmark-check" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.signedSnapshotsTitle'))} ${renderChip({ dataAttrs: {"data-drawer-manifest-count": ""}, contentHtml: `0` })}`, subtitleHtml: escapeHtml(t('pages.drawerPage.signedSnapshotsSubtitle')), headingId: "drawer-manifests-title" })}
          <div class="tt-card-body">
            <div data-drawer-manifest-toolbar></div>
            <div data-drawer-manifests><div class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.loadingManifests'))}</div></div>
          </div>
        </section>
        <section class="tt-card mb-3" aria-labelledby="drawer-comments-title" data-drawer-comments-card>
          ${renderCardHead({ titleHtml: `<i class="bi bi-chat-dots" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.commentsTitle'))} ${renderChip({ dataAttrs: {"data-drawer-comment-count": ""}, contentHtml: `0` })}`, subtitleHtml: escapeHtml(t('pages.drawerPage.commentsSubtitle')), headingId: "drawer-comments-title" })}
          <div class="tt-card-body">
            <div data-drawer-comment-toolbar></div>
            <div data-drawer-comments><div class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.loadingComments'))}</div></div>
          </div>
        </section>
        ${tocHtml}
        ${childHtml}
        ${(!tocHtml && !childHtml) ? `<section class="tt-card"><div class="tt-card-body small text-body-secondary">${canEdit ? escapeHtml(t('pages.drawerPage.addHeadingsOrChild')) : escapeHtml(t('pages.drawerPage.noSectionEntries'))}</div></section>` : ''}
      </div>
    </div>
  </div>`;

  await hydrateDrawioEmbeds(shell.contentEl);
  await hydrateConnectorEmbeds(shell.contentEl, { nodeId: id, connectorSnapshots: revision?.connectorSnapshots || [] });

  const scrollToSection = (anchorId) => {
    if (!anchorId) return false;
    const target = document.getElementById(anchorId);
    if (!target) return false;
    if (typeof target.scrollIntoView === 'function') {
      target.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
    return true;
  };

  const workflowLabel = {
    submit: t('pages.drawerPage.workflowSubmitted'),
    withdraw: t('pages.drawerPage.workflowWithdrawn'),
    approve: t('pages.drawerPage.workflowApproved'),
    reject: t('pages.drawerPage.workflowRejected'),
    publish: t('pages.drawerPage.workflowPublished'),
  };
  const runWorkflow = async (action, note = '') => {
    try {
      await dataSource.drawerWorkflow(id, { action, revisionId: revision?.id || '', note });
      toast(workflowLabel[action] || t('pages.drawerPage.workflowUpdated'), { type: 'success', title: t('pages.drawerPage.workflowTitle') });
      location.reload();
      return true;
    } catch (error) {
      const fields = error?.fields || {};
      toast(Object.values(fields)[0] || error?.message || t('pages.drawerPage.workflowFailed'), { type: 'danger', title: t('pages.drawerPage.workflowTitle') });
      return false;
    }
  };

  let manifestState = {
    manifests: Array.isArray(data.manifests) ? data.manifests : [],
    permissions: {
      canCreate: Boolean(data.permissions?.canCreateManifest),
      canSign: Boolean(data.permissions?.canCreateManifest),
      canManage: Boolean(data.permissions?.canCreateManifest),
    },
    accessMap: data.accessMap ? {
      view: true,
      manifest_create: Boolean(data.accessMap.manifest_create),
      manifest_sign: Boolean(data.accessMap.manifest_sign),
      manifest_revoke: Boolean(data.accessMap.manifest_revoke),
      manifest_verify: Boolean(data.accessMap.manifest_verify),
      download: Boolean(data.accessMap.download),
    } : undefined,
  };
  const manifestsHost = shell.contentEl.querySelector('[data-drawer-manifests]');
  const manifestsToolbar = shell.contentEl.querySelector('[data-drawer-manifest-toolbar]');
  const manifestsCount = shell.contentEl.querySelector('[data-drawer-manifest-count]');

  const eligibleManifestRevisions = () => {
    const rows = Array.isArray(data.revisions) ? data.revisions : [];
    const existing = new Set((manifestState.manifests || []).map((m) => m.revisionId));
    return rows.filter((r) => ['approved', 'published'].includes(r.status) && !existing.has(r.id));
  };

  const renderManifests = () => {
    if (!manifestsHost || !manifestsToolbar) return;
    const manifests = manifestState.manifests || [];
    const manifestFallback = ['app:doc_drawer:drawer.publish', 'app:doc_drawer:drawer.manage'];
    const perms = {
      canCreate: canOperation('drawer_manifest', 'manifest_create', manifestState, { capabilityFallback: manifestFallback }),
      canSign: canOperation('drawer_manifest', 'manifest_sign', manifestState, { capabilityFallback: manifestFallback }),
      canManage: canOperation('drawer_manifest', 'manifest_create', manifestState, { capabilityFallback: manifestFallback }),
    };
    if (manifestsCount) manifestsCount.textContent = String(manifests.length);
    const eligible = eligibleManifestRevisions();
    manifestsToolbar.innerHTML = perms.canCreate === false ? '' : (eligible.length
      ? `<div class="d-flex flex-wrap gap-2 mb-3"><button type="button" class="btn btn-sm btn-primary" data-drawer-manifest-new><i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.createManifestButton'))}</button></div>`
      : (manifests.length ? '' : renderAlert({ tone: "info", icon: null, className: "py-2", contentHtml: escapeHtml(t('pages.drawerPage.approveBeforeManifestAlert')) })));
    if (!manifests.length) {
      manifestsHost.innerHTML = `<div class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.noManifests'))}</div>`;
      return;
    }
    manifestsHost.innerHTML = manifests.map((manifest) => {
      const verification = manifest.verification || {};
      const verificationRows = Array.isArray(verification.signatures) ? verification.signatures : [];
      const auditRows = verificationRows.filter((sig) => sig.type === 'audit');
      const cryptoRows = verificationRows.filter((sig) => sig.type === 'crypto');
      const pdf = manifest.pdf;
      const revoked = Boolean(manifest.revokedAt);
      const active = manifest.status === 'active';
      const auditHtml = auditRows.length ? auditRows.map((sig) => `<div class="border-start border-3 border-info ps-2 py-1 mb-1" data-manifest-audit-signature="${escapeHtml(sig.id || '')}">
          ${badge(t('pages.drawerPage.approvalAuditBadge'), 'info', 'bi-person-check')} <span class="small">${escapeHtml(sig.byName || t('pages.problemDetail.unknown'))} (${escapeHtml(sig.role || t('pages.drawerPage.unknownRoleParticipant'))}) - ${escapeHtml(sig.action || '')} - ${escapeHtml(String(sig.at || '').slice(0, 16).replace('T', ' '))} UTC${sig.selfApproved ? escapeHtml(t('pages.drawerPage.selfApprovedDash')) : ''}</span>
          <div class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.identityAuditNote'))}${sig.valid === false && !sig.revoked ? escapeHtml(t('pages.drawerPage.verificationFailedSuffix')) : ''}</div>
        </div>`).join('') : `<div class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.noAuditSignatures'))}</div>`;
      const cryptoHtml = cryptoRows.length ? cryptoRows.map((sig) => `<div class="border-start border-3 ${sig.valid ? 'border-success' : 'border-danger'} ps-2 py-1 mb-1" data-manifest-crypto-signature="${escapeHtml(sig.id || '')}" data-manifest-signature-valid="${sig.valid ? '1' : '0'}">
          ${badge(sig.revoked ? t('pages.drawerPage.cryptoRevokedBadge') : t('pages.drawerPage.cryptoBadge'), sig.revoked ? 'danger' : (sig.valid ? 'success' : 'danger'), 'bi-key')}
          ${sig.revoked ? '' : badge(sig.valid ? t('pages.drawerPage.verifiedBadge') : t('pages.drawerPage.invalidBadge'), sig.valid ? 'success' : 'danger', sig.valid ? 'bi-check2' : 'bi-x')}
          <div class="small">${escapeHtml(sig.byName || t('pages.problemDetail.unknown'))} (${escapeHtml(sig.role || t('pages.drawerPage.unknownRoleSigner'))}) - ${escapeHtml(sig.keyLabel || t('pages.drawerPage.signingKeyFallback'))} - ${escapeHtml(String(sig.keyFingerprint || '').slice(0, 12))}</div>
          <div class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.detachedSignatureNote', { hash: String(sig.signedHash || '').slice(0, 12) }))}${sig.revoked && sig.revokeReason ? escapeHtml(t('pages.drawerPage.revokedReasonSuffix', { reason: sig.revokeReason })) : ''}</div>
          ${(!sig.revoked && perms.canManage) ? `<button type="button" class="btn btn-sm btn-outline-danger mt-1" data-drawer-manifest-revoke-signature="${escapeHtml(sig.id || '')}">${escapeHtml(t('pages.drawerPage.revokeSignatureButton'))}</button>` : ''}
        </div>`).join('') : `<div class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.noCryptoSignatures'))}</div>`;
      const issues = Array.isArray(verification.issues) && verification.issues.length
        ? `<ul class="small text-danger mb-1">${verification.issues.map((issue) => `<li>${escapeHtml(issue)}</li>`).join('')}</ul>` : '';
      const validLabel = (value) => t(value ? 'pages.drawerPage.valid' : 'pages.drawerPage.invalid');
      return `<article class="border rounded p-3 mb-3" data-drawer-manifest="${escapeHtml(manifest.id)}" data-manifest-status="${escapeHtml(manifest.status || '')}">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
          ${renderDecoration(drawerManifestStatusBadge(manifest.status))}
          ${pdf ? badge(t('pages.drawerPage.pdfSnapshotBadge'), 'primary', 'bi-file-earmark-pdf') : badge(t('pages.drawerPage.noPdfBadge'), 'secondary', 'bi-file-earmark')}
          ${badge(verification.valid ? t('pages.drawerPage.manifestVerifiedBadge') : t('pages.drawerPage.verificationFailedBadge'), verification.valid ? 'success' : 'danger', verification.valid ? 'bi-shield-check' : 'bi-shield-exclamation')}
        </div>
        <div class="small fw-semibold">${escapeHtml(t('pages.drawerPage.revisionManifestLine', { number: String(manifest.revisionNumber || ''), title: String(manifest.title || '') }))}</div>
        <div class="small text-body-secondary mb-2">${escapeHtml(t('pages.drawerPage.manifestHashLabel'))} <span class="tt-mono">${escapeHtml(String(manifest.hash || '').slice(0, 16))}</span> - ${escapeHtml(t('pages.drawerPage.manifestCreatedLine', { date: String(manifest.createdAt || '').slice(0, 16).replace('T', ' '), name: manifest.createdByName || t('pages.problemDetail.unknown'), revoked: revoked && manifest.revokeReason ? t('pages.drawerPage.revokedReasonSuffix', { reason: manifest.revokeReason }) : '' }))}</div>
        ${pdf ? `<div class="small mb-2"><i class="bi bi-paperclip me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.pdfMetaLine', { filename: pdf.filename || 'snapshot.pdf', size: String(pdf.sizeBytes || 0) }))} <span class="tt-mono">${escapeHtml(String(pdf.sha256 || '').slice(0, 16))}</span></div>` : ''}
        <div class="mb-2" data-manifest-verification>
          <div class="small">${escapeHtml(t('pages.drawerPage.verificationLine', { content: validLabel(verification.contentValid), revision: validLabel(verification.revisionValid), pdf: validLabel(verification.pdfValid), signatures: validLabel(verification.signatureValid) }))}</div>
          ${issues}
        </div>
        <div class="mb-2" data-manifest-audit-signatures>
          <div class="small fw-semibold mb-1">${escapeHtml(t('pages.drawerPage.approvalAuditHeader', { count: String(auditRows.length) }))}</div>
          ${auditHtml}
        </div>
        <div class="mb-2" data-manifest-crypto-signatures>
          <div class="small fw-semibold mb-1">${escapeHtml(t('pages.drawerPage.cryptoSignaturesHeader', { valid: String(cryptoRows.filter((s) => !s.revoked && s.valid).length), total: String(cryptoRows.length) }))}</div>
          ${cryptoHtml}
        </div>
        <div class="d-flex flex-wrap gap-1">
          ${pdf ? `<a class="btn btn-sm btn-outline-primary" href="${escapeHtml(manifestPdfUrl(manifest.id, true))}" data-drawer-manifest-pdf="${escapeHtml(manifest.id)}"><i class="bi bi-download me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.downloadPdf'))}</a>` : ''}
          <a class="btn btn-sm btn-outline-secondary" href="${escapeHtml(manifestBundleUrl(manifest.id))}" data-drawer-manifest-bundle="${escapeHtml(manifest.id)}"><i class="bi bi-filetype-json me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.exportBundle'))}</a>
          <button type="button" class="btn btn-sm btn-outline-secondary" data-drawer-manifest-verify="${escapeHtml(manifest.id)}"><i class="bi bi-shield-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.verify'))}</button>
          ${(active && perms.canSign) ? `<button type="button" class="btn btn-sm btn-success" data-drawer-manifest-sign="${escapeHtml(manifest.id)}"><i class="bi bi-key me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.signManifest'))}</button>` : ''}
          ${(active && !pdf && perms.canManage && !cryptoRows.length) ? `<button type="button" class="btn btn-sm btn-outline-primary" data-drawer-manifest-attach-pdf="${escapeHtml(manifest.id)}"><i class="bi bi-paperclip me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.attachPdf'))}</button>` : ''}
          ${(active && perms.canManage) ? `<button type="button" class="btn btn-sm btn-outline-danger" data-drawer-manifest-revoke="${escapeHtml(manifest.id)}"><i class="bi bi-slash-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.revoke'))}</button>` : ''}
        </div>
      </article>`;
    }).join('');
  };

  const loadManifests = async () => {
    if (!manifestsHost) return;
    try {
      const result = await dataSource.listDrawerManifests(id);
      if (!navCtx.isCurrent()) return;
      manifestState = {
        manifests: Array.isArray(result?.manifests) ? result.manifests : [],
        permissions: result?.permissions || manifestState.permissions,
        accessMap: result?.accessMap || manifestState.accessMap,
      };
      renderManifests();
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      renderManifests();
    }
  };

  const openCreateManifestModal = () => {
    const eligible = eligibleManifestRevisions();
    if (!eligible.length) {
      toast(t('pages.drawerPage.manifestApproveWarningToast'), { type: 'warning', title: t('pages.drawerPage.manifestToastTitle') });
      return;
    }
    openDrawerModal({
      title: t('pages.drawerPage.createManifestTitle'),
      submitLabel: t('pages.drawerPage.createManifestSubmit'),
      bodyHtml: `<p class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.createManifestIntro'))}</p>
        <label class="form-label fw-semibold" for="drawer-manifest-revision">${escapeHtml(t('pages.drawerPage.revisionLabel'))}</label>
        <select class="form-select mb-2" id="drawer-manifest-revision" required>${eligible.map((r) => `<option value="${escapeHtml(r.id)}">${escapeHtml(t('pages.drawerPage.revisionOption', { number: String(r.revisionNumber), status: r.status, title: r.title || '' }))}</option>`).join('')}</select>
        <label class="form-label fw-semibold" for="drawer-manifest-pdf">${escapeHtml(t('pages.drawerPage.pdfSnapshotOptionalLabel'))}</label>
        <input class="form-control" type="file" id="drawer-manifest-pdf" name="pdf" accept="application/pdf,.pdf">
        <div class="form-text">${escapeHtml(t('pages.drawerPage.pdfSnapshotHelp'))}</div>`,
      onSubmit: async (form) => {
        const revisionId = form.querySelector('#drawer-manifest-revision').value;
        const file = form.querySelector('#drawer-manifest-pdf').files?.[0] || null;
        const payload = { revisionId };
        if (file) {
          payload.pdfBase64 = await fileToBase64(file);
          payload.pdfFilename = file.name || 'snapshot.pdf';
        }
        const created = await dataSource.createDrawerManifest(id, payload);
        toast(t('pages.drawerPage.manifestCreatedToast'), { type: 'success', title: t('pages.drawerPage.manifestToastTitle') });
        await loadManifests();
        return created;
      },
    });
  };

  const openAttachPdfModal = (manifestId) => {
    openDrawerModal({
      title: t('pages.drawerPage.attachPdfTitle'),
      submitLabel: t('pages.drawerPage.attachPdf'),
      bodyHtml: `<p class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.attachPdfIntro'))}</p>
        <label class="form-label fw-semibold" for="drawer-manifest-attach-pdf">${escapeHtml(t('pages.drawerPage.pdfSnapshotLabel'))}</label>
        <input class="form-control" type="file" id="drawer-manifest-attach-pdf" name="pdf" accept="application/pdf,.pdf">`,
      onSubmit: async (form) => {
        const file = form.querySelector('#drawer-manifest-attach-pdf').files?.[0] || null;
        if (!file) throw new Error(t('pages.drawerPage.choosePdfError'));
        const payload = { pdfBase64: await fileToBase64(file), pdfFilename: file.name || 'snapshot.pdf' };
        const updated = await dataSource.attachDrawerManifestPdf(manifestId, payload);
        toast(t('pages.drawerPage.pdfAttachedToast'), { type: 'success', title: t('pages.drawerPage.manifestToastTitle') });
        await loadManifests();
        return updated;
      },
    });
  };

  const openSignManifestModal = (manifest) => {
    openDrawerModal({
      title: t('pages.drawerPage.signModalTitle'),
      submitLabel: t('pages.drawerPage.signManifest'),
      bodyHtml: `<p class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.signModalIntro'))}</p>
        ${renderAlert({ tone: "info", icon: null, className: "mb-2", contentHtml: `${escapeHtml(t('pages.drawerPage.manifestHashPrefix'))} <span class="tt-mono">${escapeHtml(manifest.hash || '')}</span>` })}
        <label class="form-label fw-semibold" for="drawer-manifest-key-label">${escapeHtml(t('pages.drawerPage.signingKeyLabel'))}</label>
        <input class="form-control" id="drawer-manifest-key-label" maxlength="100" value="${escapeHtml(t('pages.drawerPage.browserSigningKey'))}">`,
      onSubmit: async (form) => {
        const keyLabel = form.querySelector('#drawer-manifest-key-label').value.trim() || t('pages.drawerPage.browserSigningKey');
        const signaturePayload = await signManifestHash(manifest.hash);
        const signed = await dataSource.addDrawerManifestSignature(manifest.id, { ...signaturePayload, keyLabel });
        toast(t('pages.drawerPage.signatureStoredToast'), { type: 'success', title: t('pages.drawerPage.cryptoSignatureTitle') });
        await loadManifests();
        return signed;
      },
    });
  };

  let commentsState = { comments: [], permissions: {}, accessMap: undefined, revisionId: revision?.id || '' };
  const commentsHost = shell.contentEl.querySelector('[data-drawer-comments]');
  const commentsToolbar = shell.contentEl.querySelector('[data-drawer-comment-toolbar]');
  const commentsCount = shell.contentEl.querySelector('[data-drawer-comment-count]');

  const renderCommentThread = (root, replies) => {
    const statusBadge = root.isResolved ? badge(t('domain.incident.status.resolved'), 'success', 'bi-check2-circle') : badge(t('domain.improvement.action.open'), 'warning', 'bi-chat-left-text');
    const anchor = root.anchor ? `<div class="small mb-1">${renderChip({ contentHtml: `<i class="bi bi-quote" aria-hidden="true"></i>${escapeHtml(root.anchor.quote || '')}` })} ${root.orphaned ? badge(t('pages.drawerPage.anchorOrphanedBadge'), 'warning', 'bi-exclamation-triangle') : badge(t('pages.drawerPage.inlineAnchorBadge'), 'info', 'bi-link-45deg')}</div>` : '';
    const actions = [];
    if (canOperation('drawer_comment', 'comment', commentsState, { capabilityFallback: ['app:doc_drawer:drawer.view'] }) && !root.isResolved && !data.drawer.archived) actions.push(`<button type="button" class="btn btn-sm btn-outline-secondary" data-drawer-comment-reply="${escapeHtml(root.id)}"><i class="bi bi-reply me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.replyAction'))}</button>`);
    if (canOperation('drawer_comment', 'resolve', commentsState, { capabilityFallback: pageFallback }) && !data.drawer.archived) actions.push(root.isResolved
      ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-drawer-comment-reopen="${escapeHtml(root.id)}"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.problemDetail.actionReopen'))}</button>`
      : `<button type="button" class="btn btn-sm btn-success" data-drawer-comment-resolve="${escapeHtml(root.id)}"><i class="bi bi-check2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.problemDetail.actionResolve'))}</button>`);
    const replyHtml = replies.map((reply) => `<div class="tt-drawer-comment-reply border-start ps-2 ms-2 mt-2" data-drawer-comment="${escapeHtml(reply.id)}">
      <div class="small fw-semibold">${escapeHtml(reply.authorName || t('pages.problemDetail.unknown'))} <span class="text-body-secondary fw-normal">${escapeHtml(String(reply.createdAt || '').slice(0, 16).replace('T', ' '))}</span></div>
      <div class="small">${escapeHtml(reply.body || '')}</div>
    </div>`).join('');
    return `<article class="tt-drawer-comment mb-3 pb-3 border-bottom" data-drawer-comment="${escapeHtml(root.id)}"${root.isResolved ? ' data-comment-resolved="1"' : ''}>
      <div class="d-flex flex-wrap align-items-center gap-2 mb-1"><strong class="small">${escapeHtml(root.authorName || t('pages.problemDetail.unknown'))}</strong>${statusBadge}${root.isInline ? badge(t('pages.drawerPage.inlineBadge'), 'info', 'bi-quote') : ''}<span class="small text-body-secondary">${escapeHtml(String(root.createdAt || '').slice(0, 16).replace('T', ' '))}</span></div>
      ${anchor}
      <div class="small mb-2">${escapeHtml(root.body || '')}</div>
      <div class="d-flex flex-wrap gap-1">${actions.join(' ')}</div>
      ${replyHtml}
    </article>`;
  };

  const renderComments = () => {
    if (!commentsHost || !commentsToolbar) return;
    const comments = commentsState.comments || [];
    const roots = comments.filter((c) => !c.parentId);
    const repliesByParent = new Map();
    comments.filter((c) => c.parentId).forEach((reply) => {
      if (!repliesByParent.has(reply.parentId)) repliesByParent.set(reply.parentId, []);
      repliesByParent.get(reply.parentId).push(reply);
    });
    if (commentsCount) commentsCount.textContent = String(comments.length);
    const canComment = canOperation('drawer_comment', 'comment', commentsState, { capabilityFallback: ['app:doc_drawer:drawer.view'] });
    commentsToolbar.innerHTML = canComment && !data.drawer.archived
      ? `<div class="d-flex flex-wrap gap-2 mb-3"><button type="button" class="btn btn-sm btn-primary" data-drawer-comment-new><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.addPageComment'))}</button><button type="button" class="btn btn-sm btn-outline-secondary" data-drawer-comment-inline><i class="bi bi-quote me-1" aria-hidden="true"></i>${escapeHtml(t('pages.drawerPage.commentOnSelection'))}</button></div>`
      : '';
    commentsHost.innerHTML = roots.length
      ? roots.map((root) => renderCommentThread(root, repliesByParent.get(root.id) || [])).join('')
      : `<div class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.noComments'))}</div>`;
  };

  const openCommentEditor = (mode, parentId = '') => {
    const labels = {
      new: t('pages.drawerPage.addPageComment'),
      reply: t('pages.drawerPage.replyToComment'),
      inline: t('pages.drawerPage.commentOnSelectedText'),
    };
    let payload = { body: '' };
    if (mode === 'inline') {
      const selection = typeof window.getSelection === 'function' ? window.getSelection() : null;
      const quote = selection ? String(selection).trim() : '';
      if (!quote) {
        toast(t('pages.drawerPage.selectTextFirst'), { type: 'warning', title: t('pages.drawerPage.selectTextTitle') });
        return;
      }
      const markdown = String(revision?.markdown || '');
      const start = markdown.indexOf(quote);
      payload = { body: '', anchor: { quote, start: Math.max(0, start), end: Math.max(0, start) + quote.length, revisionId: commentsState.revisionId || revision?.id || '' } };
      if (start >= 0 && selection && typeof selection.removeAllRanges === 'function') {
        // Keep the selection visible until the modal opens; no document mutation here.
      }
    } else if (mode === 'reply') {
      payload = { body: '', parentId };
    }
    openDrawerModal({
      title: labels[mode] || t('pages.drawerPage.commentLabel'),
      submitLabel: mode === 'reply' ? t('pages.drawerPage.postReply') : t('pages.drawerPage.postComment'),
      bodyHtml: `${mode === 'inline' ? renderAlert({ tone: "info", icon: "bi-quote", contentHtml: escapeHtml(t('pages.drawerPage.anchoredText', { quote: payload.anchor.quote })) }) : ''}
        <label class="form-label fw-semibold" for="drawer-comment-body">${escapeHtml(t('pages.drawerPage.commentLabel'))}</label>
        <textarea class="form-control" id="drawer-comment-body" rows="4" maxlength="4000" required></textarea>
        <div class="form-text">${escapeHtml(t('pages.drawerPage.commentHelp'))}</div>`,
      onSubmit: async (form) => {
        const body = form.querySelector('#drawer-comment-body').value.trim();
        if (!body) throw new Error(t('pages.drawerPage.commentRequired'));
        payload.body = body;
        const created = await dataSource.createDrawerComment(id, payload);
        toast(mode === 'inline' ? t('pages.drawerPage.inlineCommentAddedToast') : mode === 'reply' ? t('pages.drawerPage.replyPostedToast') : t('pages.drawerPage.commentAddedToast'), { type: 'success' });
        await loadComments();
        return created;
      },
    });
  };

  const loadComments = async () => {
    if (!commentsHost) return;
    try {
      const result = await dataSource.listDrawerComments(id);
      if (!navCtx.isCurrent()) return;
      commentsState = {
        comments: Array.isArray(result?.comments) ? result.comments : [],
        permissions: result?.permissions || {},
        accessMap: result?.accessMap || commentsState.accessMap,
        revisionId: result?.revisionId || revision?.id || '',
      };
      renderComments();
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      commentsHost.innerHTML = `<div class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.commentsUnavailable'))}</div>`;
    }
  };

  shell.contentEl.addEventListener('click', async (event) => {
    if (event.target.closest('[data-drawer-manifest-new]')) { openCreateManifestModal(); return; }
    const attachPdfBtn = event.target.closest('[data-drawer-manifest-attach-pdf]');
    if (attachPdfBtn) { openAttachPdfModal(attachPdfBtn.dataset.drawerManifestAttachPdf); return; }
    const signBtn = event.target.closest('[data-drawer-manifest-sign]');
    if (signBtn) {
      const manifest = (manifestState.manifests || []).find((m) => m.id === signBtn.dataset.drawerManifestSign);
      if (manifest) openSignManifestModal(manifest);
      return;
    }
    const verifyBtn = event.target.closest('[data-drawer-manifest-verify]');
    if (verifyBtn) {
      try {
        const result = await dataSource.verifyDrawerManifest(verifyBtn.dataset.drawerManifestVerify);
        const valid = Boolean(result?.verification?.valid);
        toast(valid ? t('pages.drawerPage.manifestVerifiedToast') : t('pages.drawerPage.manifestVerifyFailedToast'), { type: valid ? 'success' : 'danger', title: t('pages.drawerPage.manifestVerificationTitle') });
        await loadManifests();
      } catch (error) {
        toast(error.message || t('pages.drawerPage.verifyManifestFailed'), { type: 'danger', title: t('pages.drawerPage.manifestVerificationTitle') });
      }
      return;
    }
    const revokeBtn = event.target.closest('[data-drawer-manifest-revoke]');
    if (revokeBtn) {
      const manifestId = revokeBtn.dataset.drawerManifestRevoke;
      openDrawerModal({
        title: t('pages.drawerPage.revokeManifestTitle'),
        submitLabel: t('pages.drawerPage.revokeManifestSubmit'),
        bodyHtml: `<p class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.revokeManifestIntro'))}</p><label class="form-label fw-semibold" for="drawer-manifest-revoke-reason">${escapeHtml(t('pages.drawerPage.revocationReasonLabel'))}</label><textarea class="form-control" id="drawer-manifest-revoke-reason" rows="3" maxlength="500" required></textarea>`,
        onSubmit: async (form) => {
          const reason = form.querySelector('#drawer-manifest-revoke-reason').value.trim();
          if (reason.length < 3) throw new Error(t('pages.drawerPage.revokeReasonRequired'));
          const revoked = await dataSource.revokeDrawerManifest(manifestId, { reason });
          toast(t('pages.drawerPage.manifestRevokedToast'), { type: 'success', title: t('pages.drawerPage.manifestToastTitle') });
          await loadManifests();
          return revoked;
        },
      });
      return;
    }
    const revokeSigBtn = event.target.closest('[data-drawer-manifest-revoke-signature]');
    if (revokeSigBtn) {
      const manifestId = revokeSigBtn.closest('[data-drawer-manifest]')?.dataset.drawerManifest || '';
      const signatureId = revokeSigBtn.dataset.drawerManifestRevokeSignature;
      openDrawerModal({
        title: t('pages.drawerPage.revokeCryptoTitle'),
        submitLabel: t('pages.drawerPage.revokeSignatureButton'),
        bodyHtml: `<p class="small text-body-secondary">${escapeHtml(t('pages.drawerPage.revokeCryptoIntro'))}</p><label class="form-label fw-semibold" for="drawer-manifest-sig-revoke-reason">${escapeHtml(t('pages.drawerPage.revocationReasonLabel'))}</label><textarea class="form-control" id="drawer-manifest-sig-revoke-reason" rows="3" maxlength="500" required></textarea>`,
        onSubmit: async (form) => {
          const reason = form.querySelector('#drawer-manifest-sig-revoke-reason').value.trim();
          if (reason.length < 3) throw new Error(t('pages.drawerPage.revokeReasonRequired'));
          const revoked = await dataSource.revokeDrawerManifestSignature(manifestId, signatureId, { reason });
          toast(t('pages.drawerPage.signatureRevokedToast'), { type: 'success', title: t('pages.drawerPage.manifestToastTitle') });
          await loadManifests();
          return revoked;
        },
      });
      return;
    }
    if (event.target.closest('[data-drawer-comment-new]')) { openCommentEditor('new'); return; }
    if (event.target.closest('[data-drawer-comment-inline]')) { openCommentEditor('inline'); return; }
    const reply = event.target.closest('[data-drawer-comment-reply]');
    if (reply) { openCommentEditor('reply', reply.dataset.drawerCommentReply); return; }
    const resolve = event.target.closest('[data-drawer-comment-resolve]');
    if (resolve) {
      try { await dataSource.resolveDrawerComment(resolve.dataset.drawerCommentResolve); toast(t('pages.drawerPage.threadResolvedToast'), { type: 'success' }); await loadComments(); } catch (error) { toast(error.message || t('pages.drawerPage.resolveThreadFailed'), { type: 'danger' }); }
      return;
    }
    const reopen = event.target.closest('[data-drawer-comment-reopen]');
    if (reopen) {
      try { await dataSource.reopenDrawerComment(reopen.dataset.drawerCommentReopen); toast(t('pages.drawerPage.threadReopenedToast'), { type: 'success' }); await loadComments(); } catch (error) { toast(error.message || t('pages.drawerPage.reopenThreadFailed'), { type: 'danger' }); }
    }
  });

  shell.app.addEventListener('click', async (event) => {
    const workflowBtn = event.target.closest('[data-drawer-workflow]');
    if (workflowBtn) {
      const action = workflowBtn.dataset.drawerWorkflow;
      if (action === 'approve' || action === 'reject') {
        const isReject = action === 'reject';
        openDrawerModal({
          title: isReject ? t('pages.drawerPage.requestChanges') : t('pages.drawerPage.approveRevisionTitle'),
          submitLabel: isReject ? t('pages.drawerPage.requestChanges') : t('pages.drawerPage.approve'),
          bodyHtml: `<p class="small text-body-secondary">${isReject ? escapeHtml(t('pages.drawerPage.rejectIntro')) : escapeHtml(t('pages.drawerPage.approveIntro'))}</p><label class="form-label fw-semibold" for="drawer-workflow-note">${isReject ? escapeHtml(t('pages.drawerPage.reasonLabel')) : escapeHtml(t('pages.drawerPage.approvalNoteOptionalLabel'))}</label><textarea class="form-control" id="drawer-workflow-note" rows="3" maxlength="2000"${isReject ? ' required' : ''}></textarea>`,
          onSubmit: async (form) => {
            const note = form.querySelector('#drawer-workflow-note').value.trim();
            if (isReject && note.length < 3) throw new Error(t('pages.drawerPage.requestChangesReasonRequired'));
            await dataSource.drawerWorkflow(id, { action, revisionId: revision?.id || '', note });
            toast(workflowLabel[action], { type: 'success', title: t('pages.drawerPage.workflowTitle') });
            location.reload();
            return true;
          },
        });
        return;
      }
      await runWorkflow(action);
      return;
    }
    if (event.target.closest('[data-action="print-page"]')) {
      window.print();
      return;
    }
    if (event.target.closest('[data-action="node-access"]')) {
      await openNodeAccessModal(id);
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
      return;
    }
    // Tiny Tickets uses hash routing; raw href="#summary" links would replace
    // the route hash and trigger a 404 instead of scrolling to the heading.
    const anchorLink = event.target.closest('[data-drawer-anchor], .tt-drawer-doc-content a[href^="#"], .tt-drawer-toc a[href^="#"]');
    if (anchorLink) {
      const rawId = anchorLink.dataset.drawerAnchor || String(anchorLink.getAttribute('href') || '').slice(1);
      if (rawId && scrollToSection(decodeURIComponent(rawId))) event.preventDefault();
    }
  });
  renderManifests();
  loadManifests();
  loadComments();
  if (navCtx.query?.section) {
    const sectionId = String(navCtx.query.section);
    window.setTimeout(() => { if (navCtx.isCurrent()) scrollToSection(sectionId); }, 0);
  }
}
