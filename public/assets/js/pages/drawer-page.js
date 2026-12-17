/** Read-only Doc Drawer page view with section indexes and print/PDF support. */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { emptyBlock } from '../ui/project-widgets.js';
import { renderMarkdownHtml, loadDrawerNavigation, fileContentUrl } from '../ui/drawer-common.js';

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

export async function renderDrawerPagePage(navCtx) {
  const id = navCtx.params.id;
  let data;
  try {
    data = await dataSource.getDrawerNode(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderShell({ path: '/drawer', title: 'Document', subtitle: '', contentHtml: pageErrorHtml(error, 'Unable to load document') });
    return;
  }
  if (!navCtx.isCurrent() || data.node?.type !== 'page') return;
  const canEdit = Boolean(data.permissions?.canEdit);
  const actions = [];
  if (canEdit) actions.push(`<a class="btn btn-primary" href="#/drawer/pages/${encodeURIComponent(id)}/edit"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit</a>`);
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

  shell.contentEl.innerHTML = `<div class="tt-drawer-page-wrap">${crumbsHtml(data)}
    <div class="row g-4 tt-drawer-print-grid">
      <div class="col-xl-8 tt-drawer-print-main">
        <article class="tt-card tt-drawer-doc" data-drawer-page="${escapeHtml(data.node.id)}">
          <div class="tt-drawer-doc-head">
            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
              ${badge(data.node.restricted ? 'Restricted' : 'Draft', data.node.restricted ? 'warning' : 'secondary', data.node.restricted ? 'bi-lock' : 'bi-file-earmark-richtext')}
              ${revision ? `<span class="tt-chip"><i class="bi bi-clock-history" aria-hidden="true"></i>Revision ${escapeHtml(String(revision.revisionNumber))}</span><span class="tt-chip tt-mono" title="Content hash">${escapeHtml(String(revision.hash || '').slice(0, 10))}</span>` : ''}
            </div>
            <h1 class="tt-drawer-doc-title">${escapeHtml(data.node.title)}</h1>
            <div class="tt-drawer-doc-meta">${revision ? `${escapeHtml(revision.authorName || 'Unknown')} · ${escapeHtml(String(revision.createdAt || '').slice(0, 16).replace('T', ' '))} UTC${revision.message ? ` · ${escapeHtml(revision.message)}` : ''}` : 'No revision recorded'}</div>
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

  shell.app.addEventListener('click', (event) => {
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
