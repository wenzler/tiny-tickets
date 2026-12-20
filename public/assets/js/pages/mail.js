/**
 * Central mail accounts, delivery-agent heartbeats and outbox delivery
 * configuration. Mail accounts are sender/mailbox identities; messages are
 * queued in the outbox and leased by delivery agents via SMTP.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { initDataTable } from '../ui/table.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { escapeHtml, badge, relativeTime, formatDateTime, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

export async function renderMailPage(navCtx) {
  const canManage = store.can('core:admin.mail');
  const shell = renderShell({
    path: '/admin/mail',
    title: 'Mail accounts & delivery',
    subtitle: 'Central sender mail accounts, delivery agents and their mailbox bindings.',
    actionsHtml: canManage ? '<button type="button" class="btn btn-outline-secondary" data-action="import-queues"><i class="bi bi-upload me-1" aria-hidden="true"></i>Import</button> <button type="button" class="btn btn-outline-secondary" data-action="export-queues"><i class="bi bi-download me-1" aria-hidden="true"></i>Export CSV</button> <button type="button" class="btn btn-primary" data-action="add-queue"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add mail account</button>' : '',
    contentHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-envelope-arrow-up mt-1" aria-hidden="true"></i>
        <div><strong>Mail accounts</strong> are central sender/mailbox identities: each account has one From/mailbox address, capabilities (outbound, optionally inbound) and an enabled/default flag. They are not support queues and do not store SMTP/IMAP credentials. Core writes messages to the outbox; a CLI <code>mail-agent</code> configured with an account's mailbox credentials and a <strong>Message Gateway</strong> token leases matching outbox messages, sends them via SMTP, retries transient failures and reports sent/failed status (IMAP is used for DSN bounce checks). Configure gateway tokens under <a href="#/admin/users">Users &amp; roles → API tokens</a>. Applications choose which mail accounts to use for their notifications; Tiny Tickets support-queue bindings live under Tiny Tickets → Notification settings. Use <strong>Import</strong>/<strong>Export CSV</strong> for bulk onboarding or backups; imports match existing accounts by mailbox address and update them, creating new accounts otherwise.</div>
      </div>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="queues-title">
        <div class="tt-card-head"><div>
          <h2 class="tt-card-title" id="queues-title"><i class="bi bi-envelope-arrow-up" aria-hidden="true"></i>Mail accounts</h2>
          <p class="tt-card-subtitle">One account = one sender/mailbox address. Outbox messages are the actual delivery queue.</p>
        </div></div>
        <div class="tt-card-body tt-card-body-flush">
          <div id="mail-queues-host"><div class="p-4"><div class="tt-skeleton mb-2"></div><div class="tt-skeleton" style="width:70%"></div></div></div>
        </div>
      </section>
      <section class="tt-card tt-table-card" aria-labelledby="agents-title">
        <div class="tt-card-head"><div>
          <h2 class="tt-card-title" id="agents-title"><i class="bi bi-hdd-network" aria-hidden="true"></i>Delivery agents &amp; heartbeats</h2>
          <p class="tt-card-subtitle">Last contact and accounts reported by mail agents using this tenant’s gateway tokens. Run one agent per mailbox to avoid lease races.</p>
        </div></div>
        <div class="tt-card-body tt-card-body-flush">
          <div id="mail-agents-host"><div class="p-4"><div class="tt-skeleton mb-2"></div><div class="tt-skeleton" style="width:60%"></div></div></div>
        </div>
      </section>`,
  });

  let queues = [];
  let agents = [];

  function renderQueues() {
    const host = shell.app.querySelector('#mail-queues-host');
    if (!host) return;
    host.innerHTML = '<table id="mail-queues-table" aria-label="Mail queues"></table>';
    initDataTable('#mail-queues-table', {
      entityLabel: 'queues',
      data: queues,
      pageSize: 10,
      pagination: queues.length > 10,
      search: queues.length > 6,
      searchPlaceholder: 'Search queues…',
      columns: [
        { field: 'name', title: 'Mail account', sortable: true, formatter: (v, r) => `<span class="tt-cell-main">${escapeHtml(v)} ${r.isDefault ? badge('Default', 'primary', 'bi-star-fill') : ''}</span><span class="tt-cell-sub tt-mono">${escapeHtml(r.id)}</span>` },
        { field: 'email', title: 'From / mailbox address', sortable: true, formatter: (v) => `<span class="tt-mono">${escapeHtml(v)}</span>` },
        { field: 'outboundEnabled', title: 'Capabilities', sortable: false, formatter: (v, r) => `${v ? badge('Outbound', 'success', 'bi-send') : badge('No outbound', 'secondary', 'bi-dash')} ${r.inboundEnabled ? badge('Inbound capable', 'info', 'bi-inbox') : ''}` },
        { field: 'enabled', title: 'Status', sortable: true, width: 120, formatter: (v) => v ? badge('Enabled', 'success', 'bi-check-circle') : badge('Disabled', 'secondary', 'bi-pause-circle') },
        {
          field: 'id', title: '', align: 'right', sortable: false, width: 90,
          formatter: (v, r) => canManage ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-queue" data-queue-id="${escapeHtml(r.id)}" title="Edit mail account" aria-label="Edit ${escapeHtml(r.name)}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : '',
        },
      ],
    });
  }

  function renderAgents() {
    const host = shell.app.querySelector('#mail-agents-host');
    if (!host) return;
    host.innerHTML = '<table id="mail-agents-table" aria-label="Mail agents"></table>';
    initDataTable('#mail-agents-table', {
      entityLabel: 'agents',
      data: agents,
      pageSize: 10,
      pagination: agents.length > 10,
      search: false,
      columns: [
        { field: 'agentName', title: 'Agent', sortable: true, formatter: (v, r) => `<span class="tt-cell-main">${escapeHtml(v)}</span><span class="tt-cell-sub">${escapeHtml(r.version || '')}</span>` },
        { field: 'accounts', title: 'Accounts', sortable: false, formatter: (v) => Array.isArray(v) && v.length ? v.map((a) => `<span class="tt-chip me-1 mb-1"><span class="tt-mono">${escapeHtml(a)}</span></span>`).join('') : '<span class="text-body-secondary">—</span>' },
        { field: 'lastSeenAt', title: 'Last heartbeat', sortable: true, formatter: (v) => `<span class="tt-cell-main fw-normal">${escapeHtml(relativeTime(v, store.nowMs(), store.timezone()))}</span><span class="tt-cell-sub">${escapeHtml(formatDateTime(v, store.timezone()))}</span>` },
        { field: 'lastError', title: 'Last error', sortable: false, formatter: (v) => v ? `<span class="text-danger small">${escapeHtml(v)}</span>` : '<span class="text-body-secondary">—</span>' },
      ],
    });
  }

  async function load() {
    try {
      const [q, a] = await Promise.all([dataSource.listMailQueues(), dataSource.listMailAgents()]);
      if (!navCtx.isCurrent()) return;
      queues = q.rows || [];
      agents = a.rows || [];
      renderQueues();
      renderAgents();
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load mail accounts');
    }
  }

  async function openCreate() {
    try {
      const created = await openFormModal({
        title: 'Add mail account',
        formName: 'mail_queue',
        values: { name: '', email: '', enabled: true, isDefault: false, outboundEnabled: true, inboundEnabled: false },
        context: { isCreate: true },
        submitLabel: 'Create mail account',
        busyLabel: 'Creating mail account…',
        onSubmit: async (values) => dataSource.createMailQueue(values),
      });
      if (created) {
        toast(`Mail account “${created.name}” was created for ${created.email}.`, { type: 'success', title: 'Mail account created' });
        await load();
      }
    } catch (error) {
      toast(error.message || 'Unable to create the mail account.', { type: 'danger', title: 'Create failed' });
    }
  }

  async function openEdit(queue) {
    try {
      const updated = await openFormModal({
        title: `Edit ${queue.name}`,
        formName: 'mail_queue',
        values: { name: queue.name, email: queue.email, enabled: Boolean(queue.enabled), isDefault: Boolean(queue.isDefault), outboundEnabled: queue.outboundEnabled !== false, inboundEnabled: Boolean(queue.inboundEnabled) },
        context: { isCreate: false },
        submitLabel: 'Save mail account',
        busyLabel: 'Saving mail account…',
        onSubmit: async (values) => dataSource.updateMailQueue(queue.id, values),
      });
      if (updated) {
        toast(`Mail account “${updated.name}” was updated.`, { type: 'success', title: 'Mail account saved' });
        await load();
      }
    } catch (error) {
      toast(error.message || 'Unable to update the mail account.', { type: 'danger', title: 'Save failed' });
    }
  }

  function downloadBlob(filename, blob) {
    const url = window.URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename || 'mail-accounts.csv';
    link.rel = 'noopener';
    document.body.appendChild(link);
    link.click();
    link.remove();
    window.setTimeout(() => window.URL.revokeObjectURL(url), 1000);
  }

  async function exportQueues(button) {
    if (button) button.disabled = true;
    try {
      const { blob, filename } = await dataSource.exportMailAccounts('csv');
      downloadBlob(filename || 'mail-accounts.csv', blob);
      toast('Mail accounts exported as CSV.', { type: 'success', title: 'Export ready' });
    } catch (error) {
      toast(error.message || 'Unable to export mail accounts.', { type: 'danger', title: 'Export failed' });
    } finally {
      if (button) button.disabled = false;
    }
  }

  function openImport() {
    const controller = openModal({
      title: 'Import mail accounts',
      size: 'modal-lg',
      bodyHtml: `<div data-mail-import-modal>
        <p class="small text-body-secondary">Upload a CSV or JSON file of mail accounts. Rows with an existing mailbox address update that account (name and capability flags); new addresses create accounts. SMTP/IMAP credentials are never part of mail account import/export — they stay in the mail-agent configuration.</p>
        <div class="mb-3">
          <label class="form-label fw-semibold" for="mail-import-file">Accounts file</label>
          <input class="form-control" id="mail-import-file" type="file" accept=".csv,.json,text/csv,application/json" data-mail-import-file>
          <div class="form-text">Maximum 2 MB / 1000 accounts. CSV columns: <code>name, email, enabled, isDefault, outboundEnabled, inboundEnabled</code>. Booleans accept true/false, yes/no or 1/0.</div>
        </div>
        <details class="small text-body-secondary">
          <summary class="fw-semibold">JSON format</summary>
          <p class="mt-2 mb-0">An array of account objects, or <code>{ "accounts": [ ... ] }</code> / <code>{ "items": [ ... ] }</code>, with the same field names. Export CSV gives you a ready template; JSON export is also available via the API (<code>/api/mail-accounts/export?format=json</code>).</p>
        </details>
        <div class="mt-3 d-none" data-mail-import-result></div>
      </div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
        <button type="button" class="btn btn-primary" data-mail-import-submit><i class="bi bi-upload me-1" aria-hidden="true"></i>Import mail accounts</button>`,
    });
    const fileInput = controller.el.querySelector('[data-mail-import-file]');
    const submitButton = controller.el.querySelector('[data-mail-import-submit]');
    const resultEl = controller.el.querySelector('[data-mail-import-result]');
    const showResult = (html, tone = 'info') => {
      resultEl.className = `mt-3 alert alert-${tone} small`;
      resultEl.innerHTML = html;
    };
    submitButton?.addEventListener('click', async () => {
      const file = fileInput?.files?.[0];
      if (!file) {
        showResult('Choose a CSV or JSON file first.', 'warning');
        fileInput?.focus();
        return;
      }
      submitButton.disabled = true;
      submitButton.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Importing…';
      try {
        const result = await dataSource.importMailAccounts(file);
        const summary = `Processed ${Number(result.total || 0)} row${Number(result.total || 0) === 1 ? '' : 's'}: ${Number(result.created || 0)} created, ${Number(result.updated || 0)} updated${Number(result.skipped || 0) ? `, ${Number(result.skipped || 0)} skipped` : ''}.`;
        const messages = Array.isArray(result.errors) ? result.errors : [];
        const errorHtml = messages.length
          ? `<ul class="mb-0 mt-2 ps-3">${messages.slice(0, 8).map((entry) => `<li>Row ${escapeHtml(String(entry.row ?? '?'))}: ${escapeHtml(String(entry.message || 'Invalid mail account'))}</li>`).join('')}</ul>${Number(result.errorCount || messages.length) > messages.length ? `<div class="mt-1">Showing first ${messages.length} of ${escapeHtml(String(result.errorCount || messages.length))} errors.</div>` : ''}`
          : '';
        showResult(`<strong>${escapeHtml(summary)}</strong>${errorHtml}`, Number(result.skipped || 0) ? 'warning' : 'success');
        toast(summary, { type: Number(result.skipped || 0) ? 'warning' : 'success', title: 'Import complete' });
        if (Number(result.created || 0) + Number(result.updated || 0) > 0) {
          await load();
        }
        if (Number(result.skipped || 0) === 0) {
          window.setTimeout(() => { if (controller.el?.isConnected) controller.hide(); }, 700);
        }
      } catch (error) {
        const fields = error?.fields && typeof error.fields === 'object' ? Object.values(error.fields).filter(Boolean) : [];
        showResult(escapeHtml(fields[0] || error?.message || 'Unable to import mail accounts.'), 'danger');
      } finally {
        submitButton.disabled = false;
        submitButton.innerHTML = '<i class="bi bi-upload me-1" aria-hidden="true"></i>Import mail accounts';
      }
    });
    controller.show();
  }

  shell.app.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'add-queue') openCreate();
    else if (action === 'import-queues') openImport();
    else if (action === 'export-queues') void exportQueues(button);
    else if (action === 'edit-queue') {
      const queue = queues.find((q) => q.id === button.dataset.queueId);
      if (queue) openEdit(queue);
    }
  });

  await load();
}
