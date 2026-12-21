/** Tiny Tickets support queue settings: routing strategy + mail account/inbound binding. */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { renderListScreen } from '../ui/list-screen.js';
import { t } from '../i18n/messages.js';
import { renderChip } from '../ui/components.js';

export async function renderSupportQueuesPage(navCtx) {
  let data;
  try {
    data = await dataSource.listSupportQueues();
  } catch (error) {
    if (navCtx.isCurrent()) {
      const shell = renderShell({ path: '/data/support-queues', title: t('pages.supportQueues.title'), subtitle: t('pages.supportQueues.subtitle'), contentHtml: '' });
      shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load support queues');
    }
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
  const mailAccountLabel = (id) => {
    const hit = accounts.find((a) => a.id === id);
    return hit ? `${hit.name} · ${hit.email}` : '';
  };

  const introHtml = `${escapeHtml(t('pages.supportQueues.intro'))} <a class="fw-semibold" href="#/admin/mail">${escapeHtml(t('shell.mailAccounts'))}</a>`;
  const columns = [
    { field: 'name', title: 'Queue', sortable: true, formatter: (v, r) => `<span class="tt-cell-main">${escapeHtml(v)} <span class="tt-code-pill ms-1">${escapeHtml(r.code || '')}</span></span><span class="tt-cell-sub">${escapeHtml(r.description || 'No description')}</span>` },
    { field: 'memberCount', title: 'Members', sortable: true, width: 100 },
    { field: 'routingStrategy', title: 'Default strategy', sortable: true, formatter: (v, r) => `${renderChip({ contentHtml: `<i class="bi bi-shuffle" aria-hidden="true"></i>${escapeHtml(strategyLabel(r.routingStrategy, v))}` })}` },
    { field: 'mailAccountId', title: 'Linked mail account', sortable: false, formatter: (v, r) => { const label = mailAccountLabel(r.mailAccountId || v); return label ? `<span>${escapeHtml(label)}</span>` : '<span class="text-body-secondary">Uses app default</span>'; } },
    { field: 'inboundEnabled', title: 'Inbound', sortable: false, width: 110, cell: { renderer: 'booleanBadge', trueLabel: 'Enabled', falseLabel: 'Off', trueTone: 'info', falseTone: 'secondary', trueIcon: 'bi-inbox', falseIcon: '' } },
    { field: 'active', title: 'Status', sortable: true, width: 110, cell: { renderer: 'booleanBadge', trueLabel: 'Active', falseLabel: 'Inactive' } },
    { field: 'id', title: '', align: 'right', sortable: false, width: 72, formatter: (v, r) => `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-queue" data-queue-id="${escapeHtml(r.id)}" title="Configure support queue" aria-label="Configure ${escapeHtml(r.name)}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` },
  ];
  const { shell, setRows } = await renderListScreen('support-queues', navCtx, {
    params: { tenant: store.state.tenant.name },
    data: rows,
    columns,
    introHtml,
  });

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
        setRows(rows);
      } catch (error) {
        const fields = error?.fields || {};
        errorEl.textContent = Object.values(fields)[0] || error?.message || 'Unable to save support queue.';
        errorEl.classList.remove('d-none');
      }
    });
    modal.show();
  }

  shell.app.addEventListener('click', (event) => {
    const btn = event.target.closest('[data-action="edit-queue"]');
    if (!btn) return;
    const queue = rows.find((q) => q.id === btn.dataset.queueId);
    if (queue) openQueueModal(queue);
  });
}
