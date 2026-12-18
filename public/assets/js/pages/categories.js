import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

const TYPES = [['incident','Incidents'],['change','Changes'],['asset','Assets / CIs'],['problem','Problems'],['service_request','Service requests'],['knowledge','Knowledge']];

export async function renderCategoriesPage(navCtx) {
  const canManage = store.can('app:tiny_tickets:data.manage') || store.can('app:tiny_tickets:data.approve');
  const canApprove = store.can('app:tiny_tickets:data.approve');
  const allowedTabs = ['categories', 'lists', 'sla', 'approvals'];
  let tab = allowedTabs.includes(navCtx.query?.tab) ? navCtx.query.tab : 'categories';
  let objectType = navCtx.query?.type || 'incident';
  let listKey = navCtx.query?.list || 'asset_locations';
  const shell = renderShell({
    path: '/data',
    title: 'Data management',
    subtitle: 'Tenant categories, option lists, SLA levels and approval queue. Changes by data administrators are submitted for Data Manager approval.',
    actionsHtml: '',
    contentHtml: '<div id="cat-host" class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading data…</div></div>',
  });
  const host = shell.app.querySelector('#cat-host');
  let categoryData = null;
  let listData = null;
  let slaRows = [];
  let changesData = null;

  function renderActions() {
    if (!canManage || tab === 'approvals') {
      shell.setHeader({ actionsHtml: '' });
      return;
    }
    const actions = {
      categories: '<button class="btn btn-primary" data-action="add-cat"><i class="bi bi-plus-lg me-1"></i>Add custom category</button>',
      lists: '<button class="btn btn-primary" data-action="add-list"><i class="bi bi-plus-lg me-1"></i>Add list entry</button>',
      sla: '',
    };
    shell.setHeader({ actionsHtml: actions[tab] || '' });
  }

  function tabsHtml() {
    const tabs = [
      ['categories', 'Categories'],
      ['lists', 'Option lists'],
      ['sla', 'SLA levels'],
      ['approvals', canApprove ? 'Approvals' : 'My changes'],
    ];
    return `<div class="tt-change-tabs mb-3" role="tablist">
      ${tabs.map(([id, label]) => `<button class="tt-change-tab${tab === id ? ' active' : ''}" data-data-tab="${id}">${label}</button>`).join('')}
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

  function renderSla() {
    host.innerHTML = `${tabsHtml()}<div class="tt-card"><div class="tt-card-head"><div><h2 class="tt-card-title">SLA levels</h2><p class="tt-card-subtitle">One tenant-wide SLA matrix by CI business criticality and environment. SLA changes follow the data approval workflow.</p></div></div><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="SLA levels"><thead><tr><th>Level</th><th>Criticality</th><th>Environment</th><th>Response (m)</th><th>Resolution (m)</th><th>Availability</th><th></th></tr></thead><tbody>${slaRows.map(r=>`<tr data-sla-id="${escapeHtml(r.id)}"><td>${escapeHtml(r.name)}</td><td>${escapeHtml(r.criticality)}</td><td>${escapeHtml(r.environment)}</td><td>${r.responseMinutes}</td><td>${r.resolutionMinutes}</td><td>${escapeHtml(r.availabilityTarget||'—')}</td><td class="text-end">${canManage?`<button class="btn btn-sm btn-outline-secondary" data-action="edit-sla" data-id="${escapeHtml(r.id)}">Edit</button>`:''}</td></tr>`).join('')}</tbody></table></div></div></div>`;
  }

  function renderApprovals() {
    const changes = changesData?.changes || [];
    host.innerHTML = `${tabsHtml()}<div class="alert alert-info small d-flex gap-2 align-items-start" role="note"><i class="bi bi-shield-check mt-1" aria-hidden="true"></i><div>All data-management changes go through approval. Data administrators submit changes; the Data Manager approves or rejects them. Approved changes are applied automatically.</div></div><div class="tt-card"><div class="tt-card-head"><div><h2 class="tt-card-title">Data change approvals</h2><p class="tt-card-subtitle">${canApprove ? 'Pending changes awaiting your decision.' : 'Changes you submitted and their approval status.'}</p></div></div><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="Data change approvals"><thead><tr><th>Change</th><th>Submitted by</th><th>Status</th><th>Decision</th><th></th></tr></thead><tbody>${changes.length?changes.map(c=>`<tr data-data-change="${escapeHtml(c.id)}"><td><strong>${escapeHtml(c.summary||'Data change')}</strong><div class="small text-body-secondary tt-mono">${escapeHtml(c.method||'')} ${escapeHtml(c.path||'')}</div></td><td class="small">${escapeHtml(c.submittedByName||'')}<div class="text-body-secondary">${escapeHtml(String(c.submittedAt||'').slice(0,16).replace('T',' '))}</div></td><td>${c.status==='pending'?badge('Pending','warning','bi-hourglass-split'):c.status==='approved'?badge('Approved','success','bi-check2-circle'):badge('Rejected','danger','bi-x-circle')}</td><td class="small">${escapeHtml(c.decidedByName||'—')}${c.decisionNote?`<div class="text-body-secondary">${escapeHtml(c.decisionNote)}</div>`:''}</td><td class="text-end">${canApprove && c.status==='pending'?`<button class="btn btn-sm btn-primary" data-action="approve-change" data-id="${escapeHtml(c.id)}">Approve</button> <button class="btn btn-sm btn-outline-danger" data-action="reject-change" data-id="${escapeHtml(c.id)}">Reject</button>`:''}</td></tr>`).join(''):'<tr><td colspan="5" class="text-center text-body-secondary py-4">No data change requests.</td></tr>'}</tbody></table></div></div></div>`;
  }

  async function load() {
    renderActions();
    try {
      if (tab === 'lists') {
        listData = await dataSource.listDataLists(listKey);
        listKey = listData.listKey || listKey;
        renderLists();
      } else if (tab === 'sla') {
        const data = await dataSource.listSlaLevels();
        slaRows = data.levels || [];
        renderSla();
      } else if (tab === 'approvals') {
        changesData = await dataSource.listDataChanges();
        renderApprovals();
      } else {
        categoryData = await dataSource.listCategories(objectType);
        renderCategories();
      }
    } catch (e) {
      host.innerHTML = `${tabsHtml()}${pageErrorHtml(e, 'Unable to load data')}`;
    }
  }

  await load();

  shell.app.addEventListener('click', async (e) => {
    const tabBtn = e.target.closest('[data-data-tab]');
    if (tabBtn) {
      tab = tabBtn.dataset.dataTab;
      await load();
      return;
    }
    const b = e.target.closest('[data-action]');
    if (!b) return;
    if (b.dataset.action === 'add-cat') {
      try {
        const created = await openFormModal({ title: 'Add custom category', formName: 'category', values: { objectType }, submitLabel: 'Submit category', onSubmit: (v) => dataSource.createCategory(v) });
        if (created) {
          if (created.pending) toast('Category change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
          else { toast(`Category “${created.label}” created.`, { type: 'success' }); await load(); }
        }
      } catch (err) { toast(err.message || 'Unable to create category.', { type: 'danger' }); }
    } else if (b.dataset.action === 'edit-cat') {
      try {
        const updated = await openFormModal({ title: 'Edit category', formName: 'category', values: { objectType, id: b.dataset.id, label: b.dataset.label, description: b.dataset.desc }, submitLabel: 'Submit category change', onSubmit: (v) => dataSource.updateCategory(b.dataset.id, { label: v.label, description: v.description, active: true }) });
        if (updated) {
          if (updated.pending) toast('Category change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
          else { toast('Category updated.', { type: 'success' }); await load(); }
        }
      } catch (err) { toast(err.message || 'Unable to update category.', { type: 'danger' }); }
    } else if (b.dataset.action === 'off-cat') {
      if (!(await confirmDialog({ title: 'Deactivate category?', message: 'Existing records keep their category value; it will no longer be offered for new records.', confirmLabel: 'Deactivate', variant: 'danger' }))) return;
      try {
        const res = await dataSource.deactivateCategory(b.dataset.id);
        if (res?.pending) toast('Deactivation submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
        else { toast('Category deactivated.', { type: 'success' }); await load(); }
      } catch (err) { toast(err.message || 'Unable to deactivate category.', { type: 'danger' }); }
    } else if (b.dataset.action === 'add-list') {
      try {
        const created = await openFormModal({ title: 'Add list entry', formName: 'data_list_item', values: { listKey, id: '', label: '', description: '' }, submitLabel: 'Submit list entry', onSubmit: (v) => dataSource.createDataListEntry(v) });
        if (created) {
          if (created.pending) toast('Option list change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
          else { listKey = created.listKey || listKey; toast(`List entry “${created.label}” created.`, { type: 'success' }); await load(); }
        }
      } catch (err) { toast(err.message || 'Unable to create list entry.', { type: 'danger' }); }
    } else if (b.dataset.action === 'edit-list') {
      try {
        const updated = await openFormModal({ title: 'Edit list entry', formName: 'data_list_item', values: { listKey, id: b.dataset.id, label: b.dataset.label, description: b.dataset.desc }, submitLabel: 'Submit list change', onSubmit: (v) => dataSource.updateDataListEntry(listKey, b.dataset.id, { label: v.label, description: v.description, active: true }) });
        if (updated) {
          if (updated.pending) toast('Option list change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
          else { toast('List entry updated.', { type: 'success' }); await load(); }
        }
      } catch (err) { toast(err.message || 'Unable to update list entry.', { type: 'danger' }); }
    } else if (b.dataset.action === 'off-list') {
      if (!(await confirmDialog({ title: 'Deactivate list entry?', message: 'Existing records keep their stored value; the entry will no longer be offered for new records.', confirmLabel: 'Deactivate', variant: 'danger' }))) return;
      try {
        const res = await dataSource.deactivateDataListEntry(listKey, b.dataset.id);
        if (res?.pending) toast('Deactivation submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
        else { toast('List entry deactivated.', { type: 'success' }); await load(); }
      } catch (err) { toast(err.message || 'Unable to deactivate list entry.', { type: 'danger' }); }
    } else if (b.dataset.action === 'edit-sla') {
      const row = slaRows.find(x => x.id === b.dataset.id); if (!row) return;
      try {
        const updated = await openFormModal({ title: `Edit ${row.name}`, formName: 'sla_level', values: { name: row.name, responseMinutes: row.responseMinutes, resolutionMinutes: row.resolutionMinutes, availabilityTarget: row.availabilityTarget || '' }, submitLabel: 'Submit SLA change', onSubmit: (v) => dataSource.updateSlaLevel(row.id, v) });
        if (updated) {
          if (updated.pending) toast('SLA change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 });
          else { toast('SLA level saved.', { type: 'success' }); slaRows = slaRows.map(x => x.id === updated.id ? updated : x); await load(); }
        }
      } catch (err) { toast(err.message || 'Unable to save SLA level.', { type: 'danger' }); }
    } else if (b.dataset.action === 'approve-change') {
      try {
        await dataSource.approveDataChange(b.dataset.id, { note: 'Approved' });
        toast('Data change approved and applied.', { type: 'success', title: 'Approved' });
        await load();
      } catch (err) {
        const fields = err?.fields || {};
        toast(Object.values(fields)[0] || err.message || 'Unable to approve data change.', { type: 'danger' });
      }
    } else if (b.dataset.action === 'reject-change') {
      const change = (changesData?.changes || []).find(x => x.id === b.dataset.id);
      const modal = openModal({
        title: 'Reject data change',
        bodyHtml: `<div class="alert alert-danger small d-none" data-reject-error role="alert"></div><p class="small text-body-secondary">${escapeHtml(change?.summary || 'Data change')}</p><label class="form-label fw-semibold" for="reject-note">Reason</label><textarea class="form-control" id="reject-note" rows="3" placeholder="Explain why this change is rejected"></textarea>`,
        footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-danger" data-confirm-reject>Reject change</button>',
      });
      modal.el.querySelector('[data-confirm-reject]').addEventListener('click', async () => {
        const errorEl = modal.el.querySelector('[data-reject-error]');
        errorEl.classList.add('d-none');
        try {
          await dataSource.rejectDataChange(b.dataset.id, { note: modal.el.querySelector('#reject-note').value.trim() });
          modal.hide();
          toast('Data change rejected.', { type: 'success' });
          await load();
        } catch (err) {
          const fields = err?.fields || {};
          errorEl.textContent = Object.values(fields)[0] || err.message || 'Unable to reject data change.';
          errorEl.classList.remove('d-none');
        }
      });
      modal.show();
    }
  });

  shell.app.addEventListener('change', async (e) => {
    if (e.target.id === 'cat-type') { objectType = e.target.value; await load(); }
    if (e.target.id === 'list-key') { listKey = e.target.value; await load(); }
  });
}
