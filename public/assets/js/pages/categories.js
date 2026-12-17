import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

const TYPES = [['incident','Incidents'],['change','Changes'],['asset','Assets / CIs'],['problem','Problems'],['service_request','Service requests'],['knowledge','Knowledge']];

export async function renderCategoriesPage(navCtx) {
  let tab = navCtx.query?.tab === 'lists' ? 'lists' : 'categories';
  let objectType = navCtx.query?.type || 'incident';
  let listKey = navCtx.query?.list || 'asset_locations';
  const shell = renderShell({
    path: '/admin/categories',
    title: 'Data management',
    subtitle: 'Manage tenant categories and option lists per object type. The base catalogue is always included and immutable; custom entries sit alongside it.',
    actionsHtml: '',
    contentHtml: '<div id="cat-host" class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading data…</div></div>',
  });
  const host = shell.app.querySelector('#cat-host');
  let categoryData = null;
  let listData = null;

  function renderActions() {
    shell.setHeader({
      actionsHtml: tab === 'lists'
        ? '<button class="btn btn-primary" data-action="add-list"><i class="bi bi-plus-lg me-1"></i>Add list entry</button>'
        : '<button class="btn btn-primary" data-action="add-cat"><i class="bi bi-plus-lg me-1"></i>Add custom category</button>',
    });
  }

  function tabsHtml() {
    return `<div class="tt-change-tabs mb-3" role="tablist">
      <button class="tt-change-tab${tab === 'categories' ? ' active' : ''}" data-data-tab="categories">Categories</button>
      <button class="tt-change-tab${tab === 'lists' ? ' active' : ''}" data-data-tab="lists">Option lists</button>
    </div>`;
  }

  function renderCategories() {
    const rows = categoryData?.categories || [];
    host.innerHTML = `${tabsHtml()}<div class="tt-card"><div class="tt-card-head"><div class="d-flex flex-wrap gap-2 align-items-center"><label class="small text-body-secondary" for="cat-type">Object type</label><select id="cat-type" class="form-select form-select-sm" style="max-width:220px">${TYPES.map(([v,l])=>`<option value="${v}"${v===objectType?' selected':''}>${l}</option>`).join('')}</select></div></div><div class="tt-card-body tt-card-body-flush"><table class="table table-sm tt-table mb-0"><thead><tr><th>Key</th><th>Label</th><th>Description</th><th>Source</th><th>Status</th><th></th></tr></thead><tbody>${rows.map(r=>`<tr><td class="tt-mono">${escapeHtml(r.id)}</td><td>${escapeHtml(r.label)}</td><td>${escapeHtml(r.description||'')}</td><td>${r.base?badge('Base','secondary','bi-lock'):badge('Custom','primary','bi-tag')}</td><td>${r.active?badge('Active','success'):badge('Inactive','secondary')}</td><td class="text-end">${r.base?'':`<button class="btn btn-sm btn-outline-secondary" data-action="edit-cat" data-id="${escapeHtml(r.id)}" data-label="${escapeHtml(r.label)}" data-desc="${escapeHtml(r.description||'')}">Edit</button> <button class="btn btn-sm btn-outline-danger" data-action="off-cat" data-id="${escapeHtml(r.id)}">Deactivate</button>`}</td></tr>`).join('')}</tbody></table></div></div>`;
  }

  function renderLists() {
    const keys = listData?.listKeys || [];
    const entries = listData?.entries || [];
    const descriptor = keys.find((k) => k.key === listKey);
    host.innerHTML = `${tabsHtml()}<div class="tt-card"><div class="tt-card-head"><div class="d-flex flex-wrap gap-2 align-items-center"><label class="small text-body-secondary" for="list-key">Option list</label><select id="list-key" class="form-select form-select-sm" style="max-width:300px">${keys.map((k)=>`<option value="${escapeHtml(k.key)}"${k.key===listKey?' selected':''}>${escapeHtml(k.label)}</option>`).join('')}</select><span class="small text-body-secondary">${escapeHtml(descriptor?.description || '')}</span></div></div><div class="tt-card-body tt-card-body-flush"><table class="table table-sm tt-table mb-0"><thead><tr><th>Key</th><th>Label</th><th>Description</th><th>Source</th><th>Status</th><th></th></tr></thead><tbody>${entries.map(r=>`<tr><td class="tt-mono">${escapeHtml(r.id)}</td><td>${escapeHtml(r.label)}</td><td>${escapeHtml(r.description||'')}</td><td>${r.base?badge('Base','secondary','bi-lock'):badge('Custom','primary','bi-tag')}</td><td>${r.active?badge('Active','success'):badge('Inactive','secondary')}</td><td class="text-end">${r.base?'':`<button class="btn btn-sm btn-outline-secondary" data-action="edit-list" data-id="${escapeHtml(r.id)}" data-label="${escapeHtml(r.label)}" data-desc="${escapeHtml(r.description||'')}">Edit</button> <button class="btn btn-sm btn-outline-danger" data-action="off-list" data-id="${escapeHtml(r.id)}">Deactivate</button>`}</td></tr>`).join('')}</tbody></table></div></div>`;
  }

  async function load() {
    renderActions();
    try {
      if (tab === 'lists') {
        listData = await dataSource.listDataLists(listKey);
        listKey = listData.listKey || listKey;
        renderLists();
      } else {
        categoryData = await dataSource.listCategories(objectType);
        renderCategories();
      }
    } catch (e) {
      host.innerHTML = `${tabsHtml()}${pageErrorHtml(e, tab === 'lists' ? 'Unable to load option lists' : 'Unable to load categories')}`;
      if (!host.querySelector('.tt-change-tabs')) host.innerHTML = tabsHtml() + host.innerHTML;
    }
  }

  await load();

  shell.app.addEventListener('click', async (e) => {
    const tabBtn = e.target.closest('[data-data-tab]');
    if (tabBtn) {
      tab = tabBtn.dataset.dataTab;
      listKey = listKey || 'asset_locations';
      await load();
      return;
    }
    const b = e.target.closest('[data-action]');
    if (!b) return;
    if (b.dataset.action === 'add-cat') {
      try { const created = await openFormModal({ title: 'Add custom category', formName: 'category', values: { objectType }, submitLabel: 'Create category', onSubmit: (v) => dataSource.createCategory(v) }); if (created) { toast(`Category “${created.label}” created.`, { type: 'success' }); await load(); } } catch (err) { toast(err.message || 'Unable to create category.', { type: 'danger' }); }
    } else if (b.dataset.action === 'edit-cat') {
      try { const updated = await openFormModal({ title: 'Edit category', formName: 'category', values: { objectType, id: b.dataset.id, label: b.dataset.label, description: b.dataset.desc }, submitLabel: 'Save category', onSubmit: (v) => dataSource.updateCategory(b.dataset.id, { label: v.label, description: v.description, active: true }) }); if (updated) { toast('Category updated.', { type: 'success' }); await load(); } } catch (err) { toast(err.message || 'Unable to update category.', { type: 'danger' }); }
    } else if (b.dataset.action === 'off-cat') {
      if (!(await confirmDialog({ title: 'Deactivate category?', message: 'Existing records keep their category value; it will no longer be offered for new records.', confirmLabel: 'Deactivate', variant: 'danger' }))) return;
      try { await dataSource.deactivateCategory(b.dataset.id); toast('Category deactivated.', { type: 'success' }); await load(); } catch (err) { toast(err.message || 'Unable to deactivate category.', { type: 'danger' }); }
    } else if (b.dataset.action === 'add-list') {
      try { const created = await openFormModal({ title: 'Add list entry', formName: 'data_list_item', values: { listKey, id: '', label: '', description: '' }, submitLabel: 'Create list entry', onSubmit: (v) => dataSource.createDataListEntry(v) }); if (created) { listKey = created.listKey || listKey; toast(`List entry “${created.label}” created.`, { type: 'success' }); await load(); } } catch (err) { toast(err.message || 'Unable to create list entry.', { type: 'danger' }); }
    } else if (b.dataset.action === 'edit-list') {
      try { const updated = await openFormModal({ title: 'Edit list entry', formName: 'data_list_item', values: { listKey, id: b.dataset.id, label: b.dataset.label, description: b.dataset.desc }, submitLabel: 'Save list entry', onSubmit: (v) => dataSource.updateDataListEntry(listKey, b.dataset.id, { label: v.label, description: v.description, active: true }) }); if (updated) { toast('List entry updated.', { type: 'success' }); await load(); } } catch (err) { toast(err.message || 'Unable to update list entry.', { type: 'danger' }); }
    } else if (b.dataset.action === 'off-list') {
      if (!(await confirmDialog({ title: 'Deactivate list entry?', message: 'Existing records keep their stored value; the entry will no longer be offered for new records.', confirmLabel: 'Deactivate', variant: 'danger' }))) return;
      try { await dataSource.deactivateDataListEntry(listKey, b.dataset.id); toast('List entry deactivated.', { type: 'success' }); await load(); } catch (err) { toast(err.message || 'Unable to deactivate list entry.', { type: 'danger' }); }
    }
  });

  shell.app.addEventListener('change', async (e) => {
    if (e.target.id === 'cat-type') { objectType = e.target.value; await load(); }
    if (e.target.id === 'list-key') { listKey = e.target.value; await load(); }
  });
}
