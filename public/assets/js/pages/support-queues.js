/** Tiny Tickets support queue settings: routing strategy + mail account/inbound binding. */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { initDataTable } from '../ui/table.js';
import { openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

export async function renderSupportQueuesPage(navCtx) {
  const shell = renderShell({
    path: '/data/support-queues',
    title: 'Support queues',
    subtitle: 'Tiny Tickets app settings layered over shared teams: routing strategy and mail account/inbound bindings.',
    actionsHtml: '<a class="btn btn-outline-secondary" href="#/data/groups"><i class="bi bi-people me-1" aria-hidden="true"></i>Teams &amp; groups</a>',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading support queues…</div></div>',
  });
  let data;
  try {
    data = await dataSource.listSupportQueues();
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load support queues');
    return;
  }
  if (!navCtx.isCurrent()) return;
  let rows = data.queues || [];
  const accounts = data.mailAccounts || [];
  const strategies = data.routingStrategies || [];

  const strategyLabel = (id, fallback) => {
    const hit = strategies.find((s) => s.id === id);
    return hit?.label || fallback || id;
  };

  function renderTable() {
    shell.contentEl.innerHTML = `<div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-inbox mt-1" aria-hidden="true"></i>
        <div><strong>Support queues</strong> are Tiny Tickets workflow queues backed by shared Teams &amp; groups. They route/own incidents and can optionally reference a central <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-action="open-mail">mail account</button> from Setup for outbound notifications or inbound eligibility. Inbound-capable mail delivery still uses the gateway agent; the built-in inbound agent only handles existing-incident replies.</div>
      </div>
      <section class="tt-card tt-table-card" aria-labelledby="support-queues-title">
        <div class="tt-card-head"><div><h2 class="tt-card-title" id="support-queues-title"><i class="bi bi-inboxes-fill" aria-hidden="true"></i>Support queues in ${escapeHtml(storeTenantName())}</h2>
        <p class="tt-card-subtitle">Assignment strategy applies when routing rules use <span class="tt-mono">group_default</span>. Edit team identity/membership in Teams &amp; groups.</p></div></div>
        <div class="tt-card-body tt-card-body-flush"><table id="support-queues-table" aria-label="Support queues"></table></div>
      </section>`;
    initDataTable('#support-queues-table', {
      entityLabel: 'support queues',
      data: rows,
      pageSize: 10,
      searchPlaceholder: 'Search support queues…',
      columns: [
        { field: 'name', title: 'Queue', sortable: true, formatter: (v, r) => `<span class="tt-cell-main">${escapeHtml(v)} <span class="tt-code-pill ms-1">${escapeHtml(r.code || '')}</span></span><span class="tt-cell-sub">${escapeHtml(r.description || 'No description')}</span>` },
        { field: 'memberCount', title: 'Members', sortable: true, width: 100 },
        { field: 'routingStrategyLabel', title: 'Default strategy', sortable: true, formatter: (v, r) => `<span class="tt-chip"><i class="bi bi-shuffle" aria-hidden="true"></i>${escapeHtml(strategyLabel(r.routingStrategy, v))}</span>` },
        { field: 'mailAccountLabel', title: 'Linked mail account', sortable: false, formatter: (v) => v ? `<span>${escapeHtml(v)}</span>` : '<span class="text-body-secondary">Uses app default</span>' },
        { field: 'inboundEnabled', title: 'Inbound', sortable: false, width: 110, formatter: (v) => v ? badge('Enabled', 'info', 'bi-inbox') : '<span class="text-body-secondary">Off</span>' },
        { field: 'active', title: 'Status', sortable: true, width: 110, formatter: (v) => v ? badge('Active', 'success', 'bi-check-circle') : badge('Inactive', 'secondary', 'bi-slash-circle') },
        { field: 'id', title: '', align: 'right', sortable: false, width: 72, formatter: (v, r) => `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-queue" data-queue-id="${escapeHtml(r.id)}" title="Configure support queue" aria-label="Configure ${escapeHtml(r.name)}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` },
      ],
    });
  }
  function storeTenantName() {
    return document.querySelector('.tt-brand-tenant')?.textContent || 'this workspace';
  }
  renderTable();

  function accountOptionsHtml(selected = '') {
    const usable = accounts.filter((a) => a.enabled);
    return `<option value="">Use app default / none</option>${usable.map((a) => `<option value="${escapeHtml(a.id)}" data-inbound="${a.inboundEnabled ? '1' : '0'}"${a.id === selected ? ' selected' : ''}>${escapeHtml(a.name)} · ${escapeHtml(a.email)}${a.inboundEnabled ? ' · inbound capable' : ''}</option>`).join('')}`;
  }

  function openQueueModal(queue) {
    const modal = openModal({
      title: `Support queue — ${queue.name}`,
      size: 'modal-lg',
      bodyHtml: `<div class="alert alert-danger small d-none" data-modal-error role="alert"></div>
        <div class="mb-3"><label class="form-label fw-semibold" for="sq-strategy">Default assignment strategy</label>
          <select class="form-select" id="sq-strategy">${strategies.map((s) => `<option value="${escapeHtml(s.id)}"${s.id === queue.routingStrategy ? ' selected' : ''}>${escapeHtml(s.label || s.id)}</option>`).join('')}</select>
          <div class="form-text">Used when a routing rule targets this queue with <span class="tt-mono">group_default</span>. Rules can still override the strategy.</div>
        </div>
        <div class="mb-3"><label class="form-label fw-semibold" for="sq-account">Linked mail account</label>
          <select class="form-select" id="sq-account">${accountOptionsHtml(queue.mailAccountId || '')}</select>
          <div class="form-text">Optional central mail account for this queue. Mail accounts and delivery agents are managed in Administration → Messaging.</div>
        </div>
        <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="sq-inbound"${queue.inboundEnabled ? ' checked' : ''}><label class="form-check-label" for="sq-inbound">Inbound eligible for this queue</label></div>
        <div class="form-text">Requires a linked enabled mail account marked inbound-capable. This prepares the binding; automatic inbound ticket creation is not yet implemented (existing agent inbound only appends replies to known incident threads).</div>`,
      footerHtml: '<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-save-queue>Save support queue</button>',
    });
    const accountEl = modal.el.querySelector('#sq-account');
    const inboundEl = modal.el.querySelector('#sq-inbound');
    const syncInbound = () => {
      const opt = accountEl.options[accountEl.selectedIndex];
      const capable = Boolean(accountEl.value && opt?.dataset.inbound === '1');
      if (!capable) inboundEl.checked = false;
      inboundEl.disabled = !capable;
    };
    accountEl.addEventListener('change', syncInbound);
    syncInbound();
    modal.el.querySelector('[data-save-queue]').addEventListener('click', async () => {
      const errorEl = modal.el.querySelector('[data-modal-error]');
      errorEl.classList.add('d-none');
      try {
        const result = await dataSource.updateSupportQueue(queue.id, {
          routingStrategy: modal.el.querySelector('#sq-strategy').value,
          mailAccountId: accountEl.value,
          inboundEnabled: inboundEl.checked,
        });
        modal.hide();
        if (result?.pending) { toast('Support queue change submitted for Data Manager approval.', { type: 'info', title: 'Pending approval', delay: 6000 }); return; }
        toast('Support queue updated.', { type: 'success' });
        data = await dataSource.listSupportQueues();
        rows = data.queues || [];
        renderTable();
      } catch (error) {
        const fields = error?.fields || {};
        errorEl.textContent = Object.values(fields)[0] || error?.message || 'Unable to save support queue.';
        errorEl.classList.remove('d-none');
      }
    });
    modal.show();
  }

  shell.app.addEventListener('click', (event) => {
    if (event.target.closest('[data-action="open-mail"]')) {
      window.location.hash = '#/admin/mail';
      return;
    }
    const btn = event.target.closest('[data-action="edit-queue"]');
    if (!btn) return;
    const queue = rows.find((q) => q.id === btn.dataset.queueId);
    if (queue) openQueueModal(queue);
  });
}
