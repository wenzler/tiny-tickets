/** Doc Drawer home: drawer (space) portfolio and creation actions. */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { emptyBlock } from '../ui/project-widgets.js';
import {
  openNewDrawerModal, openNewDocumentModal, canManageDrawers,
} from '../ui/drawer-common.js';
import { renderDrawerSidebar } from '../ui/plugin-sidebar.js';

function drawerCard(drawer) {
  const counts = drawer.counts || {};
  return `<article class="tt-card tt-drawer-card mb-3" data-drawer-id="${escapeHtml(drawer.id)}">
    <div class="tt-card-body">
      <div class="d-flex flex-wrap justify-content-between gap-3 align-items-start">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
            <span class="tt-ticket-number">${escapeHtml(drawer.key)}</span>
            ${badge(drawer.visibility === 'restricted' ? 'Restricted' : 'Tenant-wide read', drawer.visibility === 'restricted' ? 'warning' : 'info', drawer.visibility === 'restricted' ? 'bi-lock' : 'bi-people')}
            ${drawer.archived ? badge('Archived', 'secondary', 'bi-archive') : ''}
          </div>
          <h2 class="h5 fw-bold mb-1"><a class="text-reset text-decoration-none" href="#/drawer/drawers/${encodeURIComponent(drawer.id)}">${escapeHtml(drawer.name)}</a></h2>
          ${drawer.description ? `<p class="text-body-secondary small mb-2">${escapeHtml(drawer.description)}</p>` : ''}
          <div class="d-flex flex-wrap gap-2 small text-body-secondary">
            <span class="tt-chip"><i class="bi bi-file-earmark-richtext" aria-hidden="true"></i>${escapeHtml(String(counts.pages || 0))} pages</span>
            <span class="tt-chip"><i class="bi bi-folder2" aria-hidden="true"></i>${escapeHtml(String(counts.folders || 0))} folders</span>
            <span class="tt-chip"><i class="bi bi-file-earmark-arrow-down" aria-hidden="true"></i>${escapeHtml(String(counts.files || 0))} files</span>
          </div>
        </div>
        <div class="d-flex flex-wrap gap-2">
          <a class="btn btn-sm btn-primary" href="#/drawer/drawers/${encodeURIComponent(drawer.id)}"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>Open drawer</a>
          ${drawer.permissions?.canEdit ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-new-doc-in="${escapeHtml(drawer.id)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New document</button>` : ''}
        </div>
      </div>
      ${(drawer.recentPages || []).length ? `<div class="mt-3"><div class="small text-body-secondary text-uppercase mb-1">Recently updated</div><div class="d-flex flex-wrap gap-2">${(drawer.recentPages || []).slice(0, 5).map((page) => `<a class="tt-chip text-decoration-none" href="#/drawer/pages/${encodeURIComponent(page.id)}"><i class="bi bi-file-earmark-richtext" aria-hidden="true"></i>${escapeHtml(page.title)}</a>`).join('')}</div></div>` : ''}
    </div>
  </article>`;
}

export async function renderDrawerHomePage(navCtx) {
  const shell = renderShell({
    path: '/drawer',
    title: 'Doc Drawer',
    subtitle: 'Documentation drawers, Markdown pages, versioned files and immutable revisions.',
    actionsHtml: '',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading drawers…</div></div>',
  });
  let data;
  try {
    data = await dataSource.listDrawers();
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/drawer', title: 'Unable to load documentation drawers', notFoundLabel: 'Page' });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const drawers = data.drawers || [];
  renderDrawerSidebar(shell, { drawers, view: 'home' });
  const canManage = data.permissions?.canManage ?? canManageDrawers();
  const canEditAny = data.permissions?.canEditAny ?? false;
  shell.setHeader({
    title: 'Doc Drawer',
    subtitle: 'Documentation drawers, Markdown pages, versioned files and immutable revisions.',
    actionsHtml: `${canEditAny && drawers.length ? '<button type="button" class="btn btn-primary" data-action="new-document"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New document</button>' : ''}${canManage ? ' <button type="button" class="btn btn-outline-secondary" data-action="new-drawer"><i class="bi bi-folder-plus me-1" aria-hidden="true"></i>New drawer</button>' : ''}`,
  });
  shell.contentEl.innerHTML = `${drawers.length
    ? `<div class="tt-drawer-list">${drawers.map(drawerCard).join('')}</div>`
    : `<div class="tt-card"><div class="tt-card-body">${emptyBlock('bi-journals', 'No Doc Drawer spaces yet', canManage ? 'Create the first drawer to start documenting.' : 'Ask a tenant administrator to create a documentation drawer.')}</div></div>`}`;

  const openNewDoc = async (drawerId = '') => {
    const created = await openNewDocumentModal(drawers, { defaultDrawerId: drawerId });
    if (created) {
      // Modal helper navigates to the editor after creation.
    }
  };

  if ((navCtx.query?.new === '1' || navCtx.query?.new === 1) && navCtx.isCurrent()) {
    window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}#/drawer`);
    if (drawers.length && canEditAny) {
      openNewDoc();
    } else if (canManage) {
      openNewDrawerModal();
    } else {
      toast('You do not have permission to create documents.', { type: 'warning' });
    }
  }

  shell.app.addEventListener('click', async (event) => {
    const newDocIn = event.target.closest('[data-new-doc-in]');
    if (newDocIn) {
      await openNewDoc(newDocIn.dataset.newDocIn);
      return;
    }
    const action = event.target.closest('[data-action]');
    if (!action) return;
    if (action.dataset.action === 'new-drawer') {
      await openNewDrawerModal();
    } else if (action.dataset.action === 'new-document') {
      await openNewDoc();
    }
  });
}
