/** Read-only Doc Drawer page view with section indexes and print/PDF support. */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { emptyBlock } from '../ui/project-widgets.js';
import { renderMarkdownHtml, loadDrawerNavigation, fileContentUrl, openDrawerModal } from '../ui/drawer-common.js';

function crumbsHtml(data) {
  const { node, drawer } = data;
  const parts = [`<a href="#/drawer"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Drawers</a>`, `<a href="#/drawer/drawers/${encodeURIComponent(drawer.id)}">${escapeHtml(drawer.key)} · ${escapeHtml(drawer.name)}</a>`];
  for (const crumb of node.breadcrumbs || []) {
    parts.push(crumb.type === 'page'
      ? `<a href="#/drawer/pages/${encodeURIComponent(crumb.id)}">${escapeHtml(crumb.title)}</a>`
      : `<span>${escapeHtml(crumb.title)}</span>`);
  }
  parts.push(`<span>${escapeHtml(node.title)}</span>`);
  return `<div class="tt-breadcrumb">${parts.join('<span aria-hidden="true">/</span>')}</div>`;
}

function workflowStatusBadge(status) {
  const map = {
    draft: ['Draft', 'secondary', 'bi-pencil'],
    in_review: ['In review', 'warning', 'bi-hourglass-split'],
    approved: ['Approved', 'info', 'bi-check2-circle'],
    published: ['Published', 'success', 'bi-globe2'],
    changes_requested: ['Changes requested', 'danger', 'bi-arrow-counterclockwise'],
    superseded: ['Superseded', 'secondary', 'bi-archive'],
  };
  const [label, color, icon] = map[status] || [String(status || 'draft').replace(/_/g, ' '), 'secondary', 'bi-circle'];
  return badge(label, color, icon);
}

export async function renderDrawerPagePage(navCtx) {
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getDrawerNode(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/drawer', title: 'Unable to load document', notFoundLabel: 'Document', backHref: '#/drawer', backLabel: 'Back to drawers' });
    return;
  }
  if (!navCtx.isCurrent() || data.node?.type !== 'page') return;
  const canEdit = Boolean(data.permissions?.canEdit);
  const perms = data.permissions || {};
  const actions = [];
  if (canEdit && data.canSave !== false) actions.push(`<a class="btn btn-primary" href="#/drawer/pages/${encodeURIComponent(id)}/edit"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit draft</a>`);
  if (perms.canSubmit) actions.push('<button type="button" class="btn btn-outline-primary" data-drawer-workflow="submit"><i class="bi bi-send me-1" aria-hidden="true"></i>Submit for review</button>');
  if (perms.canWithdraw) actions.push('<button type="button" class="btn btn-outline-secondary" data-drawer-workflow="withdraw"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Withdraw</button>');
  if (perms.canApprove) actions.push('<button type="button" class="btn btn-success" data-drawer-workflow="approve"><i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Approve</button>');
  if (perms.canReject) actions.push('<button type="button" class="btn btn-outline-danger" data-drawer-workflow="reject"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Request changes</button>');
  if (perms.canPublish) actions.push('<button type="button" class="btn btn-success" data-drawer-workflow="publish"><i class="bi bi-globe2 me-1" aria-hidden="true"></i>Publish</button>');
  actions.push(`<a class="btn btn-outline-secondary" href="#/drawer/pages/${encodeURIComponent(id)}/history"><i class="bi bi-clock-history me-1" aria-hidden="true"></i>History &amp; diff</a>`);
  actions.push('<button type="button" class="btn btn-outline-secondary" data-action="print-page"><i class="bi bi-printer me-1" aria-hidden="true"></i>Print / PDF</button>');

  const shell = renderShell({
    path: `/drawer/pages/${encodeURIComponent(id)}`,
    title: data.node.title,
    subtitle: `${data.drawer.key} · ${data.drawer.name}`,
    actionsHtml: actions.join(' '),
    contentHtml: '',
  });
  await loadDrawerNavigation(shell, { activeDrawerId: data.drawer.id, activeNodeId: data.node.id, view: 'page' });
  if (!navCtx.isCurrent()) return;

  const revision = data.revision || null;
  const rendered = revision ? renderMarkdownHtml(revision.markdown || '') : { html: '', headings: [] };
  const headings = rendered.headings || [];
  const tocHtml = headings.length ? `<section class="tt-card tt-drawer-toc mb-3" aria-labelledby="drawer-toc-title">
      <div class="tt-card-head"><h2 class="tt-card-title" id="drawer-toc-title"><i class="bi bi-list-ol" aria-hidden="true"></i>Section index</h2></div>
      <div class="tt-card-body"><ul class="tt-drawer-toc-list">${headings.map((h) => `<li class="tt-drawer-toc-level-${escapeHtml(String(h.level))}"><a href="#${escapeHtml(h.id)}" data-drawer-anchor="${escapeHtml(h.id)}">${escapeHtml(h.text)}</a></li>`).join('')}</ul></div>
    </section>` : '';
  const children = (data.node.children || []).filter((c) => !c.archived);
  const childHtml = children.length ? `<section class="tt-card tt-drawer-children-index mb-3" aria-labelledby="drawer-children-title">
      <div class="tt-card-head"><h2 class="tt-card-title" id="drawer-children-title"><i class="bi bi-diagram-3" aria-hidden="true"></i>Contents <span class="tt-chip">${escapeHtml(String(children.length))}</span></h2></div>
      <div class="tt-card-body"><ul class="tt-drawer-child-list">${children.map((child) => {
        const href = child.type === 'page' ? `#/drawer/pages/${encodeURIComponent(child.id)}` : child.type === 'file' ? `#/drawer/files/${encodeURIComponent(child.id)}` : '';
        const icon = child.type === 'page' ? 'bi-file-earmark-richtext' : child.type === 'folder' ? 'bi-folder2' : 'bi-file-earmark-arrow-down';
        return `<li><i class="bi ${icon}" aria-hidden="true"></i>${href ? `<a href="${href}">${escapeHtml(child.title)}</a>` : escapeHtml(child.title)}</li>`;
      }).join('')}</ul></div>
    </section>` : '';
  const attachments = revision?.attachments || [];
  const attachmentsHtml = attachments.length ? `<section class="tt-card tt-drawer-attachments mt-3" aria-labelledby="drawer-attach-title">
      <div class="tt-card-head"><h2 class="tt-card-title" id="drawer-attach-title"><i class="bi bi-paperclip" aria-hidden="true"></i>Referenced files <span class="tt-chip">${escapeHtml(String(attachments.length))}</span></h2></div>
      <div class="tt-card-body">${attachments.map((att) => `<div class="d-flex flex-wrap justify-content-between gap-2 py-1 border-bottom small"><span><i class="bi bi-file-earmark me-1" aria-hidden="true"></i>${escapeHtml(att.filename || att.id)}</span><a href="${escapeHtml(fileContentUrl(att.id, true))}">Download</a></div>`).join('')}</div>
    </section>` : '';

  const status = revision?.status || 'draft';
  const published = data.publishedRevision || null;
  const isUnpublishedDraft = canEdit && status !== 'published';
  let workflowNotice = '';
  if (isUnpublishedDraft) {
    workflowNotice = `<div class="alert alert-warning small d-flex flex-wrap justify-content-between gap-2" role="note" data-workflow-notice>
      <span><i class="bi bi-info-circle me-1" aria-hidden="true"></i>${published
        ? `Readers currently see published revision r${escapeHtml(String(published.revisionNumber))}${published.title && published.title !== data.node.title ? ` (${escapeHtml(published.title)})` : ''}. This draft is not public until submitted, approved and published.`
        : 'This document is not published yet. Submit it for review and publish the approved revision before readers can see it.'}</span>
    </div>`;
  }
  const approvalHtml = revision?.approval ? `<div class="small text-body-secondary mt-2" data-approval-info><i class="bi bi-patch-check me-1" aria-hidden="true"></i>Approved by ${escapeHtml(revision.approval.byName || 'Unknown')}${revision.approval.selfApproved ? ' (self-approved by drawer admin)' : ''} · ${escapeHtml(String(revision.approval.at || '').slice(0, 16).replace('T', ' '))} UTC${revision.approval.note ? ` · ${escapeHtml(revision.approval.note)}` : ''}</div>` : '';
  shell.contentEl.innerHTML = `<div class="tt-drawer-page-wrap">${crumbsHtml(data)}
    ${workflowNotice}
    <div class="row g-4 tt-drawer-print-grid">
      <div class="col-xl-8 tt-drawer-print-main">
        <article class="tt-card tt-drawer-doc" data-drawer-page="${escapeHtml(data.node.id)}" data-workflow-status="${escapeHtml(status)}">
          <div class="tt-drawer-doc-head">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
              ${badge(data.node.restricted ? 'Restricted' : 'Tenant-wide read', data.node.restricted ? 'warning' : 'info', data.node.restricted ? 'bi-lock' : 'bi-people')}
              ${workflowStatusBadge(status)}
              ${revision ? `<span class="tt-chip"><i class="bi bi-clock-history" aria-hidden="true"></i>Revision ${escapeHtml(String(revision.revisionNumber))}</span><span class="tt-chip tt-mono" title="Content hash">${escapeHtml(String(revision.hash || '').slice(0, 10))}</span>` : ''}
            </div>
            <h1 class="tt-drawer-doc-title">${escapeHtml(revision?.title || data.node.title)}</h1>
            <div class="tt-drawer-doc-meta">${revision ? `${escapeHtml(revision.authorName || 'Unknown')} · ${escapeHtml(String(revision.createdAt || '').slice(0, 16).replace('T', ' '))} UTC${revision.message ? ` · ${escapeHtml(revision.message)}` : ''}` : 'No revision recorded'}</div>
            ${approvalHtml}
          </div>
          <div class="tt-drawer-doc-content">${revision ? (rendered.html || '<p class="text-body-secondary">This page is empty. Use Edit to write content.</p>') : emptyBlock('bi-journal-text', 'No revision available', 'Edit this page to create the first revision.')}</div>
        </article>
        ${attachmentsHtml}
      </div>
      <div class="col-xl-4 tt-drawer-index-rail">
        ${tocHtml}
        ${childHtml}
        ${(!tocHtml && !childHtml) ? `<section class="tt-card"><div class="tt-card-body small text-body-secondary">${canEdit ? 'Add headings with ## or ### to build a section index, or create child pages.' : 'No section index entries yet.'}</div></section>` : ''}
      </div>
    </div>
  </div>`;

  const scrollToSection = (anchorId) => {
    if (!anchorId) return false;
    const target = document.getElementById(anchorId);
    if (!target) return false;
    if (typeof target.scrollIntoView === 'function') {
      target.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
    return true;
  };

  const workflowLabel = { submit: 'Submitted for review', withdraw: 'Submission withdrawn', approve: 'Revision approved', reject: 'Changes requested', publish: 'Revision published' };
  const runWorkflow = async (action, note = '') => {
    try {
      await dataSource.drawerWorkflow(id, { action, revisionId: revision?.id || '', note });
      toast(workflowLabel[action] || 'Workflow updated.', { type: 'success', title: 'Workflow' });
      location.reload();
      return true;
    } catch (error) {
      const fields = error?.fields || {};
      toast(Object.values(fields)[0] || error?.message || 'Workflow action failed.', { type: 'danger', title: 'Workflow' });
      return false;
    }
  };

  shell.app.addEventListener('click', async (event) => {
    const workflowBtn = event.target.closest('[data-drawer-workflow]');
    if (workflowBtn) {
      const action = workflowBtn.dataset.drawerWorkflow;
      if (action === 'approve' || action === 'reject') {
        const isReject = action === 'reject';
        openDrawerModal({
          title: isReject ? 'Request changes' : 'Approve revision',
          submitLabel: isReject ? 'Request changes' : 'Approve',
          bodyHtml: `<p class="small text-body-secondary">${isReject ? 'Tell the author what needs to change before this revision can be approved.' : 'Approval is recorded against this exact revision hash.'}</p><label class="form-label fw-semibold" for="drawer-workflow-note">${isReject ? 'Reason' : 'Approval note (optional)'}</label><textarea class="form-control" id="drawer-workflow-note" rows="3" maxlength="2000"${isReject ? ' required' : ''}></textarea>`,
          onSubmit: async (form) => {
            const note = form.querySelector('#drawer-workflow-note').value.trim();
            if (isReject && note.length < 3) throw new Error('Enter a short reason for requesting changes.');
            await dataSource.drawerWorkflow(id, { action, revisionId: revision?.id || '', note });
            toast(workflowLabel[action], { type: 'success', title: 'Workflow' });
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
    // Tiny Tickets uses hash routing; raw href="#summary" links would replace
    // the route hash and trigger a 404 instead of scrolling to the heading.
    const anchorLink = event.target.closest('[data-drawer-anchor], .tt-drawer-doc-content a[href^="#"], .tt-drawer-toc a[href^="#"]');
    if (anchorLink) {
      const rawId = anchorLink.dataset.drawerAnchor || String(anchorLink.getAttribute('href') || '').slice(1);
      if (rawId && scrollToSection(decodeURIComponent(rawId))) event.preventDefault();
    }
  });
  if (navCtx.query?.section) {
    const sectionId = String(navCtx.query.section);
    window.setTimeout(() => { if (navCtx.isCurrent()) scrollToSection(sectionId); }, 0);
  }
}
