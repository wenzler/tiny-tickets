/**
 * Mail queues, agent heartbeats and API-token-driven delivery configuration.
 * Core renders and queues messages per tenant mail queue; mail agents lease
 * and deliver them via SMTP.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { initDataTable } from '../ui/table.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, relativeTime, formatDateTime, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

export async function renderMailPage(navCtx) {
  const canManage = store.can('admin.mail');
  const shell = renderShell({
    path: '/admin/mail',
    title: 'Mail queues & agents',
    subtitle: 'Tenant mail queues, message gateway agents and delivery configuration.',
    actionsHtml: canManage ? '<button type="button" class="btn btn-primary" data-action="add-queue"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add queue</button>' : '',
    contentHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-envelope-arrow-up mt-1" aria-hidden="true"></i>
        <div>Tiny Tickets core no longer talks SMTP or IMAP. It renders each notification and queues it against a tenant mail queue (one mailbox email per queue). A CLI <code>mail-agent</code> with a <strong>Message Gateway</strong> API token leases queued messages, sends them via its locally configured SMTP account, retries transient failures and reports sent/failed status (including IMAP DSN bounce checks). Configure the token under <a href="#/admin/users">Users &amp; roles → API tokens</a> with type <em>Mail gateway</em>.</div>
      </div>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="queues-title">
        <div class="tt-card-head"><div>
          <h2 class="tt-card-title" id="queues-title"><i class="bi bi-envelope-arrow-up" aria-hidden="true"></i>Mail queues</h2>
          <p class="tt-card-subtitle">Each queue is associated 1:1 with one mailbox address.</p>
        </div></div>
        <div class="tt-card-body tt-card-body-flush">
          <div id="mail-queues-host"><div class="p-4"><div class="tt-skeleton mb-2"></div><div class="tt-skeleton" style="width:70%"></div></div></div>
        </div>
      </section>
      <section class="tt-card tt-table-card" aria-labelledby="agents-title">
        <div class="tt-card-head"><div>
          <h2 class="tt-card-title" id="agents-title"><i class="bi bi-hdd-network" aria-hidden="true"></i>Agents &amp; heartbeats</h2>
          <p class="tt-card-subtitle">Last contact reported by mail agents using this tenant’s gateway tokens. Run one agent per mailbox to avoid lease races.</p>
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
        { field: 'name', title: 'Queue', sortable: true, formatter: (v, r) => `<span class="tt-cell-main">${escapeHtml(v)}</span><span class="tt-cell-sub tt-mono">${escapeHtml(r.id)}</span>` },
        { field: 'email', title: 'Mailbox email', sortable: true, formatter: (v) => `<span class="tt-mono">${escapeHtml(v)}</span>` },
        { field: 'enabled', title: 'Status', sortable: true, width: 120, formatter: (v) => v ? badge('Enabled', 'success', 'bi-check-circle') : badge('Disabled', 'secondary', 'bi-pause-circle') },
        {
          field: 'id', title: '', align: 'right', sortable: false, width: 90,
          formatter: (v, r) => canManage ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-queue" data-queue-id="${escapeHtml(r.id)}" title="Edit queue" aria-label="Edit ${escapeHtml(r.name)}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : '',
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
      shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load mail configuration');
    }
  }

  async function openCreate() {
    try {
      const created = await openFormModal({
        title: 'Add mail queue',
        formName: 'mail_queue',
        values: { name: '', email: '', enabled: true },
        context: { isCreate: true },
        submitLabel: 'Create queue',
        busyLabel: 'Creating queue…',
        onSubmit: async (values) => dataSource.createMailQueue(values),
      });
      if (created) {
        toast(`Mail queue “${created.name}” was created for ${created.email}.`, { type: 'success', title: 'Queue created' });
        await load();
      }
    } catch (error) {
      toast(error.message || 'Unable to create the queue.', { type: 'danger', title: 'Create failed' });
    }
  }

  async function openEdit(queue) {
    try {
      const updated = await openFormModal({
        title: `Edit ${queue.name}`,
        formName: 'mail_queue',
        values: { name: queue.name, email: queue.email, enabled: Boolean(queue.enabled) },
        context: { isCreate: false },
        submitLabel: 'Save queue',
        busyLabel: 'Saving queue…',
        onSubmit: async (values) => dataSource.updateMailQueue(queue.id, values),
      });
      if (updated) {
        toast(`Mail queue “${updated.name}” was updated.`, { type: 'success', title: 'Queue saved' });
        await load();
      }
    } catch (error) {
      toast(error.message || 'Unable to update the queue.', { type: 'danger', title: 'Save failed' });
    }
  }

  shell.app.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'add-queue') openCreate();
    else if (action === 'edit-queue') {
      const queue = queues.find((q) => q.id === button.dataset.queueId);
      if (queue) openEdit(queue);
    }
  });

  await load();
}
