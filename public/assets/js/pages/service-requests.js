import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { createAttachmentsPanel } from '../ui/attachments.js';
import { attachRequesterAutocomplete } from '../ui/requester-autocomplete.js';
import { contactButton } from '../ui/contacts.js';
import { appendWorkflowPanel } from '../ui/workflow-panel.js';

export async function renderServiceRequestsPage(navCtx) {
  const canCreate = store.can('app:tiny_tickets:service_requests.create') || store.can('app:tiny_tickets:service_requests.manage');
  const shell = renderShell({
    path: '/service-requests', title: 'Service requests', subtitle: 'Catalogue requests, approval and fulfilment — separate from incidents.',
    actionsHtml: canCreate ? '<button class="btn btn-primary" data-action="new-sr"><i class="bi bi-plus-lg me-1"></i>New request</button>' : '',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading service requests…</div></div>',
  });
  const isStaff = store.can('app:tiny_tickets:service_requests.viewAll') || store.can('app:tiny_tickets:service_requests.manage');
  const openedBy = navCtx.query?.openedBy === 'me' ? 'me' : '';
  let data;
  try { data = await dataSource.listServiceRequests(openedBy === 'me' ? { openedBy: 'me' } : {}); } catch (e) { if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(e, 'Unable to load service requests'); return; }
  if (!navCtx.isCurrent()) return;
  const statusColor = (s) => ({ fulfilled: 'success', rejected: 'danger', cancelled: 'secondary', approved: 'info', in_progress: 'warning' }[s] || 'primary');
  function render() {
    const items = data.items || [];
    shell.contentEl.innerHTML = `${isStaff ? `<div class="tt-filter-bar" role="search" aria-label="Filter service requests"><div class="tt-filter"><label for="sr-opened-by">Opened by</label><select class="form-select" id="sr-opened-by"><option value="">Anyone</option><option value="me"${openedBy === 'me' ? ' selected' : ''}>Opened by me</option></select></div></div>` : ''}${items.length ? `<div class="tt-change-list">${items.map((r) => `
      <div class="tt-change-card" role="button" tabindex="0" data-action="open-sr" data-id="${escapeHtml(r.id)}">
        <div class="tt-change-card-top"><div class="d-flex flex-wrap gap-2 align-items-center">
          <span class="tt-ticket-number">${escapeHtml(r.reference)}</span>${badge(r.status.replace(/_/g,' '), statusColor(r.status), 'bi-cart-check')}${badge(r.priorityLabel, 'secondary', 'bi-flag')}
        </div><i class="bi bi-chevron-right text-body-secondary"></i></div>
        <div class="tt-change-card-title">${escapeHtml(r.title)}</div>
        <div class="tt-change-meta"><span>${escapeHtml(r.catalogItemLabel || r.catalogItem)}</span><span>Requester: ${escapeHtml(r.requesterName)}</span></div>
        <div class="tt-change-reason">${escapeHtml(r.description || '')}</div>
      </div>`).join('')}</div>` : '<div class="tt-empty text-center py-5">No service requests visible.</div>'}`;
  }
  render();
  if (navCtx.query?.open && navCtx.isCurrent()) {
    openDetail(navCtx.query.open);
  }
  async function openDetail(id) {
    try {
      const r = await dataSource.getServiceRequest(id);
      const actions = [];
      if (r.status === 'new' && store.can('app:tiny_tickets:service_requests.approve')) actions.push('approve','reject');
      if (['new','approved'].includes(r.status) && store.can('app:tiny_tickets:service_requests.manage')) actions.push('start');
      if (['approved','in_progress'].includes(r.status) && store.can('app:tiny_tickets:service_requests.manage')) actions.push('fulfill');
      if (!['fulfilled','rejected','cancelled'].includes(r.status)) actions.push('cancel');
      if (['rejected','cancelled'].includes(r.status)) actions.push('reopen');
      const modal = openModal({ title: `${r.reference} — ${r.title}`, bodyHtml: `<div class="mb-2">${badge(r.status.replace(/_/g,' '), statusColor(r.status), 'bi-cart-check')}</div><p>${escapeHtml(r.description)}</p><dl class="tt-info-list"><div class="tt-info-row"><dt>Requester</dt><dd>${contactButton(r.requestedById, r.requesterName)} · ${escapeHtml(r.requesterEmail)}${r.requesterJobTitle ? `<div class="tt-cell-sub">${escapeHtml(r.requesterJobTitle)}</div>` : ''}${r.requesterPhone ? `<div class="tt-cell-sub">${escapeHtml(r.requesterPhone)}</div>` : ''}${r.requesterLocation ? `<div class="tt-cell-sub">${escapeHtml(r.requesterLocation)}</div>` : ''}</dd></div><div class="tt-info-row"><dt>Catalogue item</dt><dd>${escapeHtml(r.catalogItemLabel || r.catalogItem)}</dd></div><div class="tt-info-row"><dt>Category</dt><dd>${escapeHtml(r.category)}</dd></div><div class="tt-info-row"><dt>CIs</dt><dd>${(r.assets||[]).map(a=>`<a class="tt-chip me-1" href="#/${store.can('app:tiny_tickets:assets.view') ? 'admin/assets' : 'my-cis'}?view=${encodeURIComponent(a.id)}">${escapeHtml(a.ciNumber+' · '+a.name)}</a>`).join('') || '—'}</dd></div></dl>${actions.length ? `<div class="d-flex flex-wrap gap-2 mt-3">${actions.map(a=>`<button class="btn btn-sm btn-${a==='cancel'||a==='reject'?'danger':'primary'}" data-sr-action="${a}">${a}</button>`).join('')}</div>` : ''}` });
      modal.body.appendChild(createAttachmentsPanel({
        entityType: 'service_request',
        entityId: r.id,
        canUpload: store.can('app:tiny_tickets:service_requests.manage') || store.can('app:tiny_tickets:service_requests.create'),
      }));
      appendWorkflowPanel(shell, { parentType: 'service_request', parentId: r.id, container: modal.body });
      modal.el.addEventListener('click', async (e) => {
        const b = e.target.closest('[data-sr-action]'); if (!b) return;
        const action = b.dataset.srAction; const note = ['reject','cancel','fulfill'].includes(action) ? window.prompt(action === 'fulfill' ? 'Fulfilment notes?' : `${action} reason?`) : '';
        if (['reject','cancel'].includes(action) && !note) return;
        try { await dataSource.actionServiceRequest(id, { action, reason: note || '', note: note || '' }); modal.hide(); data = await dataSource.listServiceRequests(openedBy === 'me' ? { openedBy: 'me' } : {}); render(); toast(`Request ${action}ed.`, { type: 'success' }); } catch (err) { toast(err.message || 'Action failed.', { type: 'danger' }); }
      });
      modal.show();
    } catch (e) { toast(e.message || 'Unable to open request.', { type: 'danger' }); }
  }
  shell.contentEl.addEventListener('change', (e) => { if (e.target.id !== 'sr-opened-by') return; const q = new URLSearchParams(); if (e.target.value === 'me') q.set('openedBy', 'me'); window.location.hash = `#/service-requests${q.toString() ? '?' + q.toString() : ''}`; });
  shell.app.addEventListener('click', async (e) => {
    if (e.target.closest('[data-action="new-sr"]')) {
      try { const created = await openFormModal({ title: 'New service request', formName: 'service_request', values: { catalogItem: 'other', category: 'other', priority: 'medium', assetIds: [] }, submitLabel: 'Submit request', onRenderer: (renderer) => attachRequesterAutocomplete(renderer), onSubmit: (v) => dataSource.createServiceRequest(v) }); if (created) { toast(`${created.reference} submitted.`, { type: 'success' }); data = await dataSource.listServiceRequests(openedBy === 'me' ? { openedBy: 'me' } : {}); render(); } } catch (err) { toast(err.message || 'Unable to create request.', { type: 'danger' }); }
      return;
    }
    const card = e.target.closest('[data-action="open-sr"]'); if (card) openDetail(card.dataset.id);
  });
}
