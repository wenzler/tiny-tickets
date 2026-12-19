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
import { openModal } from '../ui/modal.js';
import { confirmDialog } from '../core/dom.js';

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
    actionsHtml: `${canEditAny && drawers.length ? '<button type="button" class="btn btn-primary" data-action="new-document"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New document</button>' : ''}${canManage ? ' <button type="button" class="btn btn-outline-secondary" data-action="manage-templates"><i class="bi bi-file-earmark-plus me-1" aria-hidden="true"></i>Templates</button> <button type="button" class="btn btn-outline-secondary" data-action="new-drawer"><i class="bi bi-folder-plus me-1" aria-hidden="true"></i>New drawer</button>' : ''}`,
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
    } else if (action.dataset.action === 'manage-templates') {
      openTemplateManager();
    }
  });
}

function openTemplateManager() {
  const modal = openModal({
    title: 'Doc Drawer page templates',
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: '<div data-template-manager><div class="small text-body-secondary">Loading templates...</div></div>',
    footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>',
  });
  const host = modal.el.querySelector('[data-template-manager]');
  let payload = { templates: [], permissions: { canManage: false } };
  let editingId = null;
  let loaded = false;

  const formHtml = (template = null) => `<form class="row g-3" data-template-form>
    <div class="col-12 d-flex justify-content-between align-items-center"><h3 class="h6 fw-bold mb-0">${template ? `Edit ${escapeHtml(template.label || '')}` : 'New custom template'}</h3><button type="button" class="btn btn-sm btn-outline-secondary" data-template-new><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New template</button></div>
    <div class="col-md-6"><label class="form-label fw-semibold small">Label</label><input class="form-control" name="label" maxlength="100" required value="${escapeHtml(template?.label || '')}"></div>
    <div class="col-md-3"><label class="form-label fw-semibold small">Default title prefix</label><input class="form-control" name="titlePrefix" maxlength="100" value="${escapeHtml(template?.titlePrefix || '')}"></div>
    <div class="col-md-3"><label class="form-label fw-semibold small">Bootstrap icon</label><input class="form-control" name="icon" maxlength="60" value="${escapeHtml(template?.icon || 'bi-file-earmark-text')}"></div>
    <div class="col-12"><label class="form-label fw-semibold small">Description</label><input class="form-control" name="description" maxlength="500" value="${escapeHtml(template?.description || '')}"></div>
    <div class="col-12"><label class="form-label fw-semibold small">Optional expected headings (one per line)</label><textarea class="form-control" name="headings" rows="2">${escapeHtml((template?.headings || []).join('\n'))}</textarea></div>
    <div class="col-12"><label class="form-label fw-semibold small">Markdown scaffold</label><textarea class="form-control font-monospace" name="markdown" rows="8" required>${escapeHtml(template?.markdown || '# {{title}}\n\n## Summary\n\n- ') }</textarea><div class="form-text">Supports {{title}} and {{date}} placeholders. No mandatory fields; content remains editable Markdown.</div></div>
    <div class="col-12 d-flex justify-content-end gap-2"><button type="button" class="btn btn-primary" data-template-save><i class="bi bi-save me-1" aria-hidden="true"></i>${template ? 'Save template' : 'Create template'}</button></div>
  </form>`;

  const renderManager = () => {
    const templates = payload.templates || [];
    const canManage = Boolean(payload.permissions?.canManage);
    const rows = templates.map((t) => `<div class="d-flex flex-wrap justify-content-between gap-2 align-items-start border-bottom py-2" data-template-id="${escapeHtml(t.id)}">
      <div class="min-w-0"><div class="d-flex flex-wrap align-items-center gap-2"><i class="bi ${escapeHtml(t.icon || 'bi-file-earmark-text')}" aria-hidden="true"></i><strong>${escapeHtml(t.label || t.id)}</strong>${t.builtIn ? badge('Built-in', 'secondary', 'bi-gear') : badge('Custom', 'info', 'bi-person')}${t.active === false ? badge('Inactive', 'warning', 'bi-pause-circle') : ''}</div>
      <div class="small text-body-secondary">${escapeHtml(t.description || '')}</div>${(t.headings || []).length ? `<div class="small text-body-secondary">Headings: ${escapeHtml((t.headings || []).join(', '))}</div>` : ''}</div>
      ${canManage && !t.builtIn ? `<div class="d-flex gap-1"><button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-template-edit="${escapeHtml(t.id)}" title="Edit template" aria-label="Edit ${escapeHtml(t.label)}"><i class="bi bi-pencil" aria-hidden="true"></i></button><button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-template-delete="${escapeHtml(t.id)}" title="Delete template" aria-label="Delete ${escapeHtml(t.label)}"><i class="bi bi-trash" aria-hidden="true"></i></button></div>` : ''}
    </div>`).join('');
    const editing = editingId ? templates.find((t) => t.id === editingId) : null;
    host.innerHTML = `<div class="small text-body-secondary mb-2">Built-in templates are configured in config/itsm/drawer.json. Tenant custom templates can be created, edited and disabled here; all templates remain plain Markdown scaffolds.</div>
      <div class="mb-3" data-template-list>${rows || '<div class="small text-body-secondary">No templates configured.</div>'}</div>
      ${canManage ? formHtml(editing) : '<div class="alert alert-secondary small">Template management requires drawer manage permission.</div>'}`;
  };

  const load = async () => {
    try {
      payload = await dataSource.listDrawerTemplates();
      if (typeof payload?.permissions?.canManage !== 'boolean') payload.permissions = { canManage: Boolean(store.state.meta?.drawerPermissions?.canManage || store.state.meta?.drawerPermissions?.canEdit) };
      loaded = true;
      renderManager();
    } catch (error) {
      host.innerHTML = `<div class="alert alert-danger small mb-0">${escapeHtml(error.message || 'Unable to load templates.')}</div>`;
    }
  };

  modal.el.addEventListener('click', async (event) => {
    if (event.target.closest('[data-template-new]')) {
      editingId = null;
      renderManager();
      return;
    }
    const edit = event.target.closest('[data-template-edit]');
    if (edit) {
      editingId = edit.dataset.templateEdit;
      renderManager();
      return;
    }
    const del = event.target.closest('[data-template-delete]');
    if (del) {
      const template = (payload.templates || []).find((t) => t.id === del.dataset.templateDelete);
      if (!template) return;
      const ok = await confirmDialog({ title: `Delete ${template.label}?`, message: 'Existing pages created from this template keep their Markdown; only the template is removed.', confirmLabel: 'Delete template', variant: 'danger', iconName: 'bi-trash' });
      if (!ok) return;
      try {
        await dataSource.deleteDrawerTemplate(template.id);
        toast(`${template.label} deleted.`, { type: 'success' });
        if (editingId === template.id) editingId = null;
        await load();
      } catch (error) { toast(error.message || 'Unable to delete template.', { type: 'danger' }); }
      return;
    }
    const save = event.target.closest('[data-template-save]');
    if (save) {
      const form = host.querySelector('[data-template-form]');
      const inputValue = (name) => form.querySelector(`[name="${name}"]`)?.value ?? '';
      const body = {
        label: inputValue('label').trim(),
        titlePrefix: inputValue('titlePrefix').trim(),
        icon: inputValue('icon').trim() || 'bi-file-earmark-text',
        description: inputValue('description').trim(),
        headings: inputValue('headings').split(/\r?\n/).map((line) => line.trim()).filter(Boolean),
        markdown: inputValue('markdown'),
      };
      save.disabled = true;
      try {
        if (editingId) await dataSource.updateDrawerTemplate(editingId, body);
        else await dataSource.createDrawerTemplate(body);
        toast(`Template ${body.label} saved.`, { type: 'success' });
        editingId = null;
        await load();
      } catch (error) {
        save.disabled = false;
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || 'Unable to save template.', { type: 'danger' });
      }
    }
  });

  modal.show();
  load();
}
