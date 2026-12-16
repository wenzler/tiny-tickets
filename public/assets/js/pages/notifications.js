/**
 * Email outbox review page. Server-side bootstrap-table over the transactional
 * notification outbox. Recipients are masked in the UI and rendered bodies are
 * never exposed by the list endpoint.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { initServerTable, refreshServerTable } from '../ui/table.js';
import { escapeHtml, badge, relativeTime, formatDateTime, toast, setButtonLoading } from '../core/dom.js';

function statusBadge(row) {
  const iconName = row.status === 'sent' ? 'bi-check2-circle' : row.status === 'failed' ? 'bi-exclamation-octagon' : row.status === 'leased' ? 'bi-send' : 'bi-hourglass-split';
  return badge(row.statusLabel, row.statusColor, iconName);
}

export async function renderNotificationsPage(navCtx) {
  const shell = renderShell({
    path: '/admin/notifications',
    title: 'Email log',
    subtitle: 'Every update email is queued in the outbox and delivered by a message gateway mail agent.',
    actionsHtml: '<a class="btn btn-outline-secondary" href="#/privacy"><i class="bi bi-shield-check me-1" aria-hidden="true"></i>Privacy &amp; data</a>',
    contentHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-envelope-check mt-1" aria-hidden="true"></i>
        <div>Recipients are masked here and stored bodies are never returned by the list endpoint. Customer emails contain only the incident pointer, status and reply text explicitly marked as via email — never internal notes, resolution notes or sensitive details. Retry requeues a failed/queued message for a mail agent; delivery attempts, retries and SMTP/IMAP configuration live in the <code>mail-agent</code> process.</div>
      </div>
      <section class="tt-card tt-table-card" aria-labelledby="outbox-title">
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="outbox-title"><i class="bi bi-envelope-check" aria-hidden="true"></i>Outbox for ${escapeHtml(store.state.tenant.name)}</h2>
            <p class="tt-card-subtitle">Messages are queued when the requester has update emails enabled for status changes, when a staff public reply is marked as via email, and for staff new-incident/update notifications.</p>
          </div>
        </div>
        <div class="tt-card-body tt-card-body-flush">
          <table id="notifications-table" aria-label="Email outbox"></table>
        </div>
      </section>`,
  });

  initServerTable('#notifications-table', {
    entityLabel: 'emails',
    tableClass: 'tt-table-wide',
    fetchPage: (params) => dataSource.listNotifications(params),
    sortName: 'createdAt',
    sortOrder: 'desc',
    pageSize: 10,
    searchPlaceholder: 'Search ticket, recipient or subject…',
    columns: [
      {
        field: 'createdAt',
        title: 'Queued',
        sortable: true,
        width: 124,
        formatter: (value, row) => {
          const tz = store.timezone();
          return `<span class="tt-cell-main fw-normal" title="${escapeHtml(formatDateTime(row.createdAt, tz))}">${escapeHtml(relativeTime(row.createdAt, store.nowMs(), tz))}</span><span class="tt-cell-sub">${escapeHtml(formatDateTime(row.createdAt, tz))}</span>`;
        },
      },
      {
        field: 'ticketNumber',
        title: 'Incident',
        sortable: true,
        width: 104,
        formatter: (value, row) => `<a class="tt-ticket-number" href="#/tickets/${encodeURIComponent(row.ticketId)}">${escapeHtml(value)}</a>`,
      },
      {
        field: 'kindLabel',
        title: 'Type',
        sortable: false,
        width: 122,
        formatter: (value, row) => `<span class="tt-chip"><i class="bi ${row.kind === 'comment' ? 'bi-chat-left-text' : row.kind === 'created' ? 'bi-plus-circle' : 'bi-arrow-repeat'}" aria-hidden="true"></i>${escapeHtml(value)}</span>`,
      },
      {
        field: 'recipient',
        title: 'Recipient',
        sortable: false,
        width: 170,
        formatter: (value) => `<span class="tt-mono">${escapeHtml(value)}</span>`,
      },
      {
        field: 'subject',
        title: 'Subject',
        sortable: true,
        width: 300,
        formatter: (value, row) => `<span class="tt-cell-main fw-normal">${escapeHtml(value)}</span>${row.error ? `<span class="tt-cell-sub text-danger" title="${escapeHtml(row.error)}"><i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>${escapeHtml(row.error)}</span>` : ''}`,
      },
      {
        field: 'status',
        title: 'Status',
        sortable: true,
        width: 118,
        formatter: (value, row) => statusBadge(row),
      },
      {
        field: 'transport',
        title: 'Transport',
        sortable: false,
        width: 104,
        formatter: (value, row) => value
          ? `<span class="tt-chip" title="${escapeHtml(row.transport)}"><i class="bi ${row.transport === 'smtp' ? 'bi-hdd-network' : row.transport === 'filter-drop' || row.transport === 'filter' ? 'bi-funnel' : 'bi-send'}" aria-hidden="true"></i>${escapeHtml(value)}</span>`
          : '<span class="text-body-secondary">—</span>',
      },
      {
        field: 'attempts',
        title: 'Tries',
        sortable: false,
        width: 64,
        align: 'center',
      },
      {
        field: 'id',
        title: '',
        align: 'right',
        sortable: false,
        width: 72,
        formatter: (value, row) => row.canRetry
          ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="retry-notification" data-notification-id="${escapeHtml(row.id)}" title="Retry delivery"><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Retry</button>`
          : `<span class="text-success" title="Delivered ${escapeHtml(row.sentLabel)}"><i class="bi bi-check2-all" aria-hidden="true"></i></span>`,
      },
    ],
    onError: (error) => {
      if (error && error.status !== 401) toast(error.message || 'Unable to load the email outbox.', { type: 'danger' });
    },
  });

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action="retry-notification"]');
    if (!button) return;
    const id = button.dataset.notificationId;
    setButtonLoading(button, true, 'Requeuing…');
    try {
      const message = await dataSource.retryNotification(id);
      if (message.status === 'sent') {
        toast(`Email to ${message.recipient} was requeued for a mail agent.`, { type: 'success', title: 'Queued for delivery' });
      } else {
        toast(message.error || 'Unable to requeue the message.', { type: 'danger', title: 'Retry failed', delay: 6000 });
      }
      refreshServerTable('#notifications-table');
    } catch (error) {
      setButtonLoading(button, false);
      toast(error.message || 'Unable to retry the email.', { type: 'danger', title: 'Retry failed' });
    }
  });
}
