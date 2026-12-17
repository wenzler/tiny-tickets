import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

const TYPES = [['incident','Incidents'],['change','Changes'],['asset','Assets / CIs'],['problem','Problems'],['service_request','Service requests'],['knowledge','Knowledge']];
export async function renderCategoriesPage(navCtx) {
  let objectType = navCtx.query?.type || 'incident';
  const shell = renderShell({ path: '/admin/categories', title: 'Category management', subtitle: 'Tenant categories per object type. The base catalogue is always included and immutable.', actionsHtml: '<button class="btn btn-primary" data-action="add-cat"><i class="bi bi-plus-lg me-1"></i>Add custom category</button>', contentHtml: '<div id="cat-host" class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading categories…</div></div>' });
  async function load() {
    try {
      const data = await dataSource.listCategories(objectType);
      const rows = data.categories || [];
      shell.app.querySelector('#cat-host').innerHTML = `<div class="tt-card-head"><div class="d-flex flex-wrap gap-2 align-items-center"><label class="small text-body-secondary" for="cat-type">Object type</label><select id="cat-type" class="form-select form-select-sm" style="max-width:220px">${TYPES.map(([v,l])=>`<option value="${v}"${v===objectType?' selected':''}>${l}</option>`).join('')}</select></div></div><div class="tt-card-body tt-card-body-flush"><table class="table table-sm tt-table mb-0"><thead><tr><th>Key</th><th>Label</th><th>Description</th><th>Source</th><th>Status</th><th></th></tr></thead><tbody>${rows.map(r=>`<tr><td class="tt-mono">${escapeHtml(r.id)}</td><td>${escapeHtml(r.label)}</td><td>${escapeHtml(r.description||'')}</td><td>${r.base?badge('Base','secondary','bi-lock'):badge('Custom','primary','bi-tag')}</td><td>${r.active?badge('Active','success'):badge('Inactive','secondary')}</td><td class="text-end">${r.base?'':`<button class="btn btn-sm btn-outline-secondary" data-action="edit-cat" data-id="${escapeHtml(r.id)}" data-label="${escapeHtml(r.label)}" data-desc="${escapeHtml(r.description||'')}">Edit</button> <button class="btn btn-sm btn-outline-danger" data-action="off-cat" data-id="${escapeHtml(r.id)}">Deactivate</button>`}</td></tr>`).join('')}</tbody></table></div>`;
    } catch (e) { shell.app.querySelector('#cat-host').innerHTML = pageErrorHtml(e, 'Unable to load categories'); }
  }
  await load();
  shell.app.addEventListener('change', (e) => { if (e.target.id === 'cat-type') { objectType = e.target.value; load(); } });
  shell.app.addEventListener('click', async (e) => {
    const b = e.target.closest('[data-action]'); if (!b) return;
    if (b.dataset.action === 'add-cat') {
      try { const created = await openFormModal({ title: 'Add custom category', formName: 'category', values: { objectType }, submitLabel: 'Create category', onSubmit: (v) => dataSource.createCategory(v) }); if (created) { toast(`Category “${created.label}” created.`, { type: 'success' }); await load(); } } catch (err) { toast(err.message || 'Unable to create category.', { type: 'danger' }); }
    } else if (b.dataset.action === 'edit-cat') {
      try { const updated = await openFormModal({ title: 'Edit category', formName: 'category', values: { objectType, id: b.dataset.id, label: b.dataset.label, description: b.dataset.desc }, submitLabel: 'Save category', onSubmit: (v) => dataSource.updateCategory(b.dataset.id, { label: v.label, description: v.description, active: true }) }); if (updated) { toast('Category updated.', { type: 'success' }); await load(); } } catch (err) { toast(err.message || 'Unable to update category.', { type: 'danger' }); }
    } else if (b.dataset.action === 'off-cat') {
      if (!(await confirmDialog({ title: 'Deactivate category?', message: 'Existing records keep their category value; it will no longer be offered for new records.', confirmLabel: 'Deactivate', variant: 'danger' }))) return;
      try { await dataSource.deactivateCategory(b.dataset.id); toast('Category deactivated.', { type: 'success' }); await load(); } catch (err) { toast(err.message || 'Unable to deactivate category.', { type: 'danger' }); }
    }
  });
}
