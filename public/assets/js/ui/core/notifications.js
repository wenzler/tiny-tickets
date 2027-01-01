/**
 * Email outbox review page. Server-side bootstrap-table over the transactional
 * notification outbox. Recipients are masked in the UI and rendered bodies are
 * never exposed by the list endpoint.
 */
import { coreDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { refreshServerTable } from '../table.js';
import { escapeHtml, badge, relativeTime, formatDateTime, toast, setButtonLoading } from '../../core/dom.js';
import { renderListScreen } from '../list-screen.js';
import { renderShell } from './shell.js';
import { renderChip } from '../components.js';
import { t } from '../../i18n/messages.js';

export async function renderNotificationsPage(navCtx) {
  const { shell, tableId } = await renderListScreen('notifications', navCtx, {
    shellRenderer: renderShell,
    params: { tenant: store.state.tenant.name },
    fetchPage: (params) => dataSource.listNotifications(params),
    onError: (error) => {
      if (error && error.status !== 401) toast(error.message || t('pages.notifications.unableLoadOutbox'), { type: 'danger' });
    },
    columns: [
      {
        field: 'createdAt',
        title: t('pages.notifications.colQueued'),
        sortable: true,
        width: 124,
        formatter: (value, row) => {
          const tz = store.timezone();
          return `<span class="tt-cell-main fw-normal" title="${escapeHtml(formatDateTime(row.createdAt, tz))}">${escapeHtml(relativeTime(row.createdAt, store.nowMs(), tz))}</span><span class="tt-cell-sub">${escapeHtml(formatDateTime(row.createdAt, tz))}</span>`;
        },
      },
      {
        field: 'ticketNumber',
        title: t('pages.tickets.colIncident'),
        sortable: true,
        width: 104,
        formatter: (value, row) => row.ticketId
          ? `<a class="tt-ticket-number" href="#/tickets/${encodeURIComponent(row.ticketId)}">${escapeHtml(value)}</a>`
          : `<span class="tt-ticket-number">${escapeHtml(value || '-')}</span>`,
      },
      {
        field: 'kind',
        title: t('pages.notifications.colType'),
        sortable: false,
        width: 122,
        cell: { renderer: 'outbox.kind' },
      },
      {
        field: 'recipient',
        title: t('pages.notifications.colRecipient'),
        sortable: false,
        width: 170,
        cell: { renderer: 'mono' },
      },
      {
        field: 'subject',
        title: t('pages.notifications.colSubject'),
        sortable: true,
        width: 300,
        formatter: (value, row) => `<span class="tt-cell-main fw-normal">${escapeHtml(value)}</span>${row.error ? `<span class="tt-cell-sub text-danger" title="${escapeHtml(row.error)}"><i class="bi bi-exclamation-circle me-1" aria-hidden="true"></i>${escapeHtml(row.error)}</span>` : ''}`,
      },
      {
        field: 'status',
        title: t('pages.problems.colStatus'),
        sortable: true,
        width: 118,
        cell: { renderer: 'outbox.status' },
      },
      {
        field: 'transport',
        title: t('pages.notifications.colTransport'),
        sortable: false,
        width: 104,
        formatter: (value, row) => value
          ? `${renderChip({ title: "escapeHtml(row.transport)}", contentHtml: `<i class="bi ${row.transport === 'smtp' ? 'bi-hdd-network' : row.transport === 'filter-drop' || row.transport === 'filter' ? 'bi-funnel' : 'bi-send'}" aria-hidden="true"></i>${escapeHtml(value)}` })}`
          : '<span class="text-body-secondary">-</span>',
      },
      {
        field: 'attempts',
        title: t('pages.notifications.colTries'),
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
          ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="retry-notification" data-notification-id="${escapeHtml(row.id)}" title="${escapeHtml(t('pages.notifications.retryTitle'))}"><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.notifications.retry'))}</button>`
          : `<span class="text-success" title="${escapeHtml(t('pages.notifications.deliveredTitle', { label: row.sentLabel }))}"><i class="bi bi-check2-all" aria-hidden="true"></i></span>`,
      },
    ],
  });

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action="retry-notification"]');
    if (!button) return;
    const id = button.dataset.notificationId;
    setButtonLoading(button, true, t('pages.notifications.requeuing'));
    try {
      const message = await dataSource.retryNotification(id);
      if (message.status === 'sent') {
        toast(t('pages.notifications.requeuedToast', { recipient: message.recipient }), { type: 'success', title: t('pages.notifications.queuedTitle') });
      } else {
        toast(message.error || t('pages.notifications.retryFailedMessage'), { type: 'danger', title: t('pages.notifications.retryFailedTitle'), delay: 6000 });
      }
      refreshServerTable(`#${tableId}`);
    } catch (error) {
      setButtonLoading(button, false);
      toast(error.message || t('pages.notifications.retryFailedToast'), { type: 'danger', title: t('pages.notifications.retryFailedTitle') });
    }
  });
}
