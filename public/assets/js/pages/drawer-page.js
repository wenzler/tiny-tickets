/** Read-only Doc Drawer page view with section indexes and print/PDF support. */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { emptyBlock } from '../ui/project-widgets.js';
import { renderMarkdownHtml, loadDrawerNavigation, fileContentUrl, openDrawerModal, openNodeAccessModal } from '../ui/drawer-common.js';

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
  if (perms.canManage) actions.push('<button type="button" class="btn btn-outline-secondary" data-action="node-access"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Access</button>');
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
        <section class="tt-card mb-3" aria-labelledby="drawer-comments-title" data-drawer-comments-card>
          <div class="tt-card-head"><div><h2 class="tt-card-title" id="drawer-comments-title"><i class="bi bi-chat-dots" aria-hidden="true"></i>Comments <span class="tt-chip" data-drawer-comment-count>0</span></h2><p class="tt-card-subtitle">Page and inline review threads; comments never change the immutable revision content.</p></div></div>
          <div class="tt-card-body">
            <div data-drawer-comment-toolbar></div>
            <div data-drawer-comments><div class="small text-body-secondary">Loading comments...</div></div>
          </div>
        </section>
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

  let commentsState = { comments: [], permissions: {}, revisionId: revision?.id || '' };
  const commentsHost = shell.contentEl.querySelector('[data-drawer-comments]');
  const commentsToolbar = shell.contentEl.querySelector('[data-drawer-comment-toolbar]');
  const commentsCount = shell.contentEl.querySelector('[data-drawer-comment-count]');

  const renderCommentThread = (root, replies) => {
    const statusBadge = root.isResolved ? badge('Resolved', 'success', 'bi-check2-circle') : badge('Open', 'warning', 'bi-chat-left-text');
    const anchor = root.anchor ? `<div class="small mb-1"><span class="tt-chip"><i class="bi bi-quote" aria-hidden="true"></i>${escapeHtml(root.anchor.quote || '')}</span> ${root.orphaned ? badge('Anchor orphaned by edit', 'warning', 'bi-exclamation-triangle') : badge('Inline anchor', 'info', 'bi-link-45deg')}</div>` : '';
    const actions = [];
    if (commentsState.permissions?.canComment && !root.isResolved && !data.drawer.archived) actions.push(`<button type="button" class="btn btn-sm btn-outline-secondary" data-drawer-comment-reply="${escapeHtml(root.id)}"><i class="bi bi-reply me-1" aria-hidden="true"></i>Reply</button>`);
    if (commentsState.permissions?.canResolve && !data.drawer.archived) actions.push(root.isResolved
      ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-drawer-comment-reopen="${escapeHtml(root.id)}"><i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>Reopen</button>`
      : `<button type="button" class="btn btn-sm btn-success" data-drawer-comment-resolve="${escapeHtml(root.id)}"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Resolve</button>`);
    const replyHtml = replies.map((reply) => `<div class="tt-drawer-comment-reply border-start ps-2 ms-2 mt-2" data-drawer-comment="${escapeHtml(reply.id)}">
      <div class="small fw-semibold">${escapeHtml(reply.authorName || 'Unknown')} <span class="text-body-secondary fw-normal">${escapeHtml(String(reply.createdAt || '').slice(0, 16).replace('T', ' '))}</span></div>
      <div class="small">${escapeHtml(reply.body || '')}</div>
    </div>`).join('');
    return `<article class="tt-drawer-comment mb-3 pb-3 border-bottom" data-drawer-comment="${escapeHtml(root.id)}"${root.isResolved ? ' data-comment-resolved="1"' : ''}>
      <div class="d-flex flex-wrap align-items-center gap-2 mb-1"><strong class="small">${escapeHtml(root.authorName || 'Unknown')}</strong>${statusBadge}${root.isInline ? badge('Inline', 'info', 'bi-quote') : ''}<span class="small text-body-secondary">${escapeHtml(String(root.createdAt || '').slice(0, 16).replace('T', ' '))}</span></div>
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
    const perms = commentsState.permissions || {};
    commentsToolbar.innerHTML = perms.canComment && !data.drawer.archived
      ? `<div class="d-flex flex-wrap gap-2 mb-3"><button type="button" class="btn btn-sm btn-primary" data-drawer-comment-new><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add page comment</button><button type="button" class="btn btn-sm btn-outline-secondary" data-drawer-comment-inline><i class="bi bi-quote me-1" aria-hidden="true"></i>Comment on selection</button></div>`
      : '';
    commentsHost.innerHTML = roots.length
      ? roots.map((root) => renderCommentThread(root, repliesByParent.get(root.id) || [])).join('')
      : '<div class="small text-body-secondary">No comments yet. Add a page comment or select text in the article to start an inline thread.</div>';
  };

  const openCommentEditor = (mode, parentId = '') => {
    const labels = { new: 'Add page comment', reply: 'Reply to comment', inline: 'Comment on selected text' };
    let payload = { body: '' };
    if (mode === 'inline') {
      const selection = typeof window.getSelection === 'function' ? window.getSelection() : null;
      const quote = selection ? String(selection).trim() : '';
      if (!quote) {
        toast('Select text in the document article first, then choose Comment on selection.', { type: 'warning', title: 'Select text' });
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
      title: labels[mode] || 'Comment',
      submitLabel: mode === 'reply' ? 'Post reply' : 'Post comment',
      bodyHtml: `${mode === 'inline' ? `<div class="alert alert-info small"><i class="bi bi-quote me-1" aria-hidden="true"></i>Anchored text: "${escapeHtml(payload.anchor.quote)}"</div>` : ''}
        <label class="form-label fw-semibold" for="drawer-comment-body">Comment</label>
        <textarea class="form-control" id="drawer-comment-body" rows="4" maxlength="4000" required></textarea>
        <div class="form-text">Comments are stored separately from the immutable Markdown revisions and are visible with the page review workflow.</div>`,
      onSubmit: async (form) => {
        const body = form.querySelector('#drawer-comment-body').value.trim();
        if (!body) throw new Error('Enter a comment.');
        payload.body = body;
        const created = await dataSource.createDrawerComment(id, payload);
        toast(mode === 'inline' ? 'Inline comment added.' : mode === 'reply' ? 'Reply posted.' : 'Comment added.', { type: 'success' });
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
        revisionId: result?.revisionId || revision?.id || '',
      };
      renderComments();
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      commentsHost.innerHTML = '<div class="small text-body-secondary">Comments are not available for this page view.</div>';
    }
  };

  shell.contentEl.addEventListener('click', async (event) => {
    if (event.target.closest('[data-drawer-comment-new]')) { openCommentEditor('new'); return; }
    if (event.target.closest('[data-drawer-comment-inline]')) { openCommentEditor('inline'); return; }
    const reply = event.target.closest('[data-drawer-comment-reply]');
    if (reply) { openCommentEditor('reply', reply.dataset.drawerCommentReply); return; }
    const resolve = event.target.closest('[data-drawer-comment-resolve]');
    if (resolve) {
      try { await dataSource.resolveDrawerComment(resolve.dataset.drawerCommentResolve); toast('Thread resolved.', { type: 'success' }); await loadComments(); } catch (error) { toast(error.message || 'Unable to resolve thread.', { type: 'danger' }); }
      return;
    }
    const reopen = event.target.closest('[data-drawer-comment-reopen]');
    if (reopen) {
      try { await dataSource.reopenDrawerComment(reopen.dataset.drawerCommentReopen); toast('Thread reopened.', { type: 'success' }); await loadComments(); } catch (error) { toast(error.message || 'Unable to reopen thread.', { type: 'danger' }); }
    }
  });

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
    if (event.target.closest('[data-action="node-access"]')) {
      await openNodeAccessModal(id);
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
  loadComments();
  if (navCtx.query?.section) {
    const sectionId = String(navCtx.query.section);
    window.setTimeout(() => { if (navCtx.isCurrent()) scrollToSection(sectionId); }, 0);
  }
}
