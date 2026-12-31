/** Tiny Tickets support queue settings: routing strategy + mail account/inbound binding. */
import { serviceDeskDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { renderShell } from './shell.js';
import { openModal } from '../modal.js';
import { escapeHtml, badge, toast } from '../../core/dom.js';
import { pageErrorHtml } from '../page-error.js';
import { renderListScreen } from '../list-screen.js';
import { t } from '../../i18n/messages.js';
import { renderChip } from '../components.js';

export async function renderSupportQueuesPage(navCtx) {
  let data;
  try {
    data = await dataSource.listSupportQueues();
  } catch (error) {
    if (navCtx.isCurrent()) {
      const shell = renderShell({ path: '/data/support-queues', title: t('pages.supportQueues.title'), subtitle: t('pages.supportQueues.subtitle'), contentHtml: '' });
      shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.supportQueues.unableLoad'));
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
    return hit ? `${hit.name} - ${hit.email}` : '';
  };

  const introHtml = `${escapeHtml(t('pages.supportQueues.intro'))} <a class="fw-semibold" href="#/admin/mail">${escapeHtml(t('shell.mailAccounts'))}</a>`;
  const columns = [
    { field: 'name', title: t('pages.supportQueues.colQueue'), sortable: true, formatter: (v, r) => `<span class="tt-cell-main">${escapeHtml(v)} <span class="tt-code-pill ms-1">${escapeHtml(r.code || '')}</span></span><span class="tt-cell-sub">${escapeHtml(r.description || t('pages.groups.noDescription'))}</span>` },
    { field: 'memberCount', title: t('pages.groups.colMembers'), sortable: true, width: 100 },
    { field: 'routingStrategy', title: t('pages.supportQueues.colDefaultStrategy'), sortable: true, formatter: (v, r) => `${renderChip({ contentHtml: `<i class="bi bi-shuffle" aria-hidden="true"></i>${escapeHtml(strategyLabel(r.routingStrategy, v))}` })}` },
    { field: 'mailAccountId', title: t('pages.supportQueues.colLinkedMailAccount'), sortable: false, formatter: (v, r) => { const label = mailAccountLabel(r.mailAccountId || v); return label ? `<span>${escapeHtml(label)}</span>` : `<span class="text-body-secondary">${escapeHtml(t('pages.supportQueues.usesAppDefault'))}</span>`; } },
    { field: 'inboundEnabled', title: t('pages.supportQueues.colInbound'), sortable: false, width: 110, cell: { renderer: 'booleanBadge', trueLabel: t('pages.supportQueues.inboundEnabled'), falseLabel: t('pages.supportQueues.inboundOff'), trueTone: 'info', falseTone: 'secondary', trueIcon: 'bi-inbox', falseIcon: '' } },
    { field: 'active', title: t('pages.groups.colStatus'), sortable: true, width: 110, cell: { renderer: 'booleanBadge', trueLabel: t('pages.groups.active'), falseLabel: t('pages.groups.inactive') } },
    { field: 'id', title: '', align: 'right', sortable: false, width: 72, formatter: (v, r) => `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-queue" data-queue-id="${escapeHtml(r.id)}" title="${escapeHtml(t('pages.supportQueues.editTitle'))}" aria-label="${escapeHtml(t('pages.supportQueues.editAria', { name: r.name }))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` },
  ];
  const { shell, setRows } = await renderListScreen('support-queues', navCtx, {
    shellRenderer: renderShell,
    params: { tenant: store.state.tenant.name },
    data: rows,
    columns,
    introHtml,
  });

  function accountOptionsHtml(selected = '') {
    const usable = accounts.filter((a) => a.enabled);
    return `<option value="">${escapeHtml(t('pages.supportQueues.accountDefaultOption'))}</option>${usable.map((a) => `<option value="${escapeHtml(a.id)}" data-inbound="${a.inboundEnabled ? '1' : '0'}"${a.id === selected ? ' selected' : ''}>${escapeHtml(a.name)} - ${escapeHtml(a.email)}${a.inboundEnabled ? ` - ${escapeHtml(t('pages.supportQueues.inboundCapableSuffix'))}` : ''}</option>`).join('')}`;
  }

  function openQueueModal(queue) {
    const modal = openModal({
      title: t('pages.supportQueues.modalTitle', { name: queue.name }),
      size: 'modal-lg',
      bodyHtml: `<div class="alert alert-danger small d-none" data-modal-error role="alert"></div>
        <div class="mb-3"><label class="form-label fw-semibold" for="sq-strategy">${escapeHtml(t('pages.supportQueues.strategyLabel'))}</label>
          <select class="form-select" id="sq-strategy">${strategies.map((s) => `<option value="${escapeHtml(s.id)}"${s.id === queue.routingStrategy ? ' selected' : ''}>${escapeHtml(s.label || s.id)}</option>`).join('')}</select>
          <div class="form-text">${escapeHtml(t('pages.supportQueues.strategyHelpBefore'))} <span class="tt-mono">group_default</span>${escapeHtml(t('pages.supportQueues.strategyHelpAfter'))}</div>
        </div>
        <div class="mb-3"><label class="form-label fw-semibold" for="sq-account">${escapeHtml(t('pages.supportQueues.colLinkedMailAccount'))}</label>
          <select class="form-select" id="sq-account">${accountOptionsHtml(queue.mailAccountId || '')}</select>
          <div class="form-text">${escapeHtml(t('pages.supportQueues.accountHelp'))}</div>
        </div>
        <div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="sq-inbound"${queue.inboundEnabled ? ' checked' : ''}><label class="form-check-label" for="sq-inbound">${escapeHtml(t('pages.supportQueues.inboundEligibleLabel'))}</label></div>
        <div class="form-text">${escapeHtml(t('pages.supportQueues.inboundHelp'))}</div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.supportQueues.cancel'))}</button><button type="button" class="btn btn-primary" data-save-queue>${escapeHtml(t('pages.supportQueues.saveButton'))}</button>`,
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
        if (result?.pending) { toast(t('pages.supportQueues.pendingToast'), { type: 'info', title: t('pages.supportQueues.pendingTitle'), delay: 6000 }); return; }
        toast(t('pages.supportQueues.updatedToast'), { type: 'success' });
        data = await dataSource.listSupportQueues();
        rows = data.queues || [];
        setRows(rows);
      } catch (error) {
        const fields = error?.fields || {};
        errorEl.textContent = Object.values(fields)[0] || error?.message || t('pages.supportQueues.saveFailedMessage');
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
