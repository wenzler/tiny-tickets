/**
 * Topbar personal notification inbox: latest notifications, unread badge,
 * mark-one/all read and safe internal navigation.
 */
import { coreDataSource as dataSource } from './core/data.js';
import { store } from '../core/store.js';
import { escapeHtml, formatDateTime } from '../core/dom.js';
import { t } from '../i18n/messages.js';

const TYPE_PRESENTATION = {
  approval_requested: { icon: 'bi-check2-square', titleKey: 'notifications.type.approvalRequested.title', bodyKey: 'notifications.type.approvalRequested.body' },
  approval_approved: { icon: 'bi-check2-circle', titleKey: 'notifications.type.approvalApproved.title', bodyKey: 'notifications.type.approvalApproved.body' },
  approval_rejected: { icon: 'bi-x-circle', titleKey: 'notifications.type.approvalRejected.title', bodyKey: 'notifications.type.approvalRejected.body' },
  approval_delegated: { icon: 'bi-person-check', titleKey: 'notifications.type.approvalDelegated.title', bodyKey: 'notifications.type.approvalDelegated.body' },
  approval_expired: { icon: 'bi-hourglass-split', titleKey: 'notifications.type.approvalExpired.title', bodyKey: 'notifications.type.approvalExpired.body' },
  approval_cancelled: { icon: 'bi-slash-circle', titleKey: 'notifications.type.approvalCancelled.title', bodyKey: 'notifications.type.approvalCancelled.body' },
  service_request_approval_requested: { icon: 'bi-cart-check', titleKey: 'notifications.type.serviceRequestRequested.title', bodyKey: 'notifications.type.serviceRequestRequested.body' },
  service_request_approved: { icon: 'bi-check2-circle', titleKey: 'notifications.type.serviceRequestApproved.title', bodyKey: 'notifications.type.serviceRequestApproved.body' },
  service_request_rejected: { icon: 'bi-x-circle', titleKey: 'notifications.type.serviceRequestRejected.title', bodyKey: 'notifications.type.serviceRequestRejected.body' },
  service_request_status: { icon: 'bi-cart-check', titleKey: 'notifications.type.serviceRequestStatus.title', bodyKey: 'notifications.type.serviceRequestStatus.body' },
  service_request_follow_up: { icon: 'bi-chat-left-text', titleKey: 'notifications.type.serviceRequestFollowUp.title', bodyKey: 'notifications.type.serviceRequestFollowUp.body' },
  ticket_assigned: { icon: 'bi-ticket-perforated', titleKey: 'notifications.type.ticketAssigned.title', bodyKey: 'notifications.type.ticketAssigned.body' },
  ticket_queue: { icon: 'bi-inboxes', titleKey: 'notifications.type.ticketQueue.title', bodyKey: 'notifications.type.ticketQueue.body' },
  ticket_status: { icon: 'bi-arrow-repeat', titleKey: 'notifications.type.ticketStatus.title', bodyKey: 'notifications.type.ticketStatus.body' },
  ticket_reply: { icon: 'bi-chat-left-text', titleKey: 'notifications.type.ticketReply.title', bodyKey: 'notifications.type.ticketReply.body' },
  task_assigned: { icon: 'bi-check2-square', titleKey: 'notifications.type.taskAssigned.title', bodyKey: 'notifications.type.taskAssigned.body' },
  task_due: { icon: 'bi-calendar-event', titleKey: 'notifications.type.taskDue.title', bodyKey: 'notifications.type.taskDue.body' },
  sale_sail_offer_requested: { icon: 'bi-briefcase', titleKey: 'notifications.type.saleSailOfferRequested.title', bodyKey: 'notifications.type.saleSailOfferRequested.body' },
  sale_sail_offer_approved: { icon: 'bi-check2-circle', titleKey: 'notifications.type.saleSailOfferApproved.title', bodyKey: 'notifications.type.saleSailOfferApproved.body' },
  sale_sail_offer_rejected: { icon: 'bi-x-circle', titleKey: 'notifications.type.saleSailOfferRejected.title', bodyKey: 'notifications.type.saleSailOfferRejected.body' },
  skywriter_plan_updated: { icon: 'bi-diagram-3', titleKey: 'notifications.type.skywriterPlanUpdated.title', bodyKey: 'notifications.type.skywriterPlanUpdated.body' },
};

export function notificationPresentation(item) {
  const key = String(item?.type || '').replace(/\./g, '_');
  const meta = TYPE_PRESENTATION[key] || {
    icon: 'bi-bell',
    titleKey: 'notifications.type.generic.title',
    bodyKey: 'notifications.type.generic.body',
  };
  const params = item?.params && typeof item.params === 'object' ? item.params : {};
  const actor = item?.actorName || t('notifications.systemActor');
  const reference = item?.reference || params.reference || params.approvalTitle || params.taskTitle || t('notifications.genericItem');
  return {
    icon: meta.icon,
    title: t(meta.titleKey, { actor, reference }),
    body: t(meta.bodyKey, { actor, reference }),
  };
}

function notificationTimestamp(iso) {
  if (!iso) return '';
  const then = new Date(iso).getTime();
  if (Number.isNaN(then)) return '';
  const diff = Math.max(0, Math.round((store.nowMs() - then) / 1000));
  if (diff < 45) return t('notifications.time.justNow');
  if (diff < 3600) return t('notifications.time.minutesAgo', { count: String(Math.round(diff / 60)) });
  if (diff < 86400) return t('notifications.time.hoursAgo', { count: String(Math.round(diff / 3600)) });
  if (diff < 86400 * 7) return t('notifications.time.daysAgo', { count: String(Math.round(diff / 86400)) });
  return formatDateTime(iso, store.timezone());
}

function safeHref(href) {
  const value = String(href || '').trim();
  return /^#\/[A-Za-z0-9_\-./?=&%]*$/.test(value) ? value : '';
}

function closeDropdown(toggle) {
  try {
    const Dropdown = window.bootstrap?.Dropdown;
    if (Dropdown && toggle) Dropdown.getOrCreateInstance(toggle).hide();
  } catch (error) {
    /* no interactive Bootstrap dropdown available */
  }
}

/** Bind the topbar inbox inside the freshly rendered authenticated shell. */
export function initNotificationInbox(root = document) {
  const toggle = root.querySelector('[data-notification-toggle]');
  const badge = root.querySelector('[data-notification-badge]');
  const list = root.querySelector('[data-notification-list]');
  const readAll = root.querySelector('[data-notification-read-all]');
  if (!toggle || !badge || !list) return Promise.resolve();

  const state = { items: [], total: 0, unreadCount: 0, loading: true, error: '', busy: false };
  let loadToken = 0;

  const renderBadge = () => {
    const unread = Math.max(0, Number(state.unreadCount) || 0);
    badge.classList.toggle('d-none', unread <= 0);
    badge.textContent = unread > 9 ? '9+' : (unread > 0 ? String(unread) : '');
    const label = unread > 0 ? t('shell.notificationsUnread', { count: String(unread) }) : t('shell.notifications');
    toggle.setAttribute('aria-label', label);
    toggle.setAttribute('title', label);
    if (readAll) readAll.disabled = state.loading || state.busy || unread <= 0;
  };

  const renderList = () => {
    if (state.loading) {
      list.innerHTML = `<div class="tt-notification-state" data-notification-state="loading"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('shell.notificationsLoading'))}</div>`;
      renderBadge();
      return;
    }
    if (state.error) {
      list.innerHTML = `<div class="tt-notification-state text-danger" role="alert" data-notification-state="error">${escapeHtml(t('shell.notificationsError'))}<div class="mt-2"><button type="button" class="btn btn-sm btn-outline-secondary" data-notification-retry>${escapeHtml(t('shell.notificationsRetry'))}</button></div></div>`;
      renderBadge();
      return;
    }
    if (!state.items.length) {
      list.innerHTML = `<div class="tt-notification-state" data-notification-state="empty">${escapeHtml(t('shell.notificationsEmpty'))}</div>`;
      renderBadge();
      return;
    }
    list.innerHTML = state.items.map((item) => {
      const presentation = notificationPresentation(item);
      const href = safeHref(item.actionHref);
      const unread = !item.readAt;
      return `<button type="button" class="dropdown-item tt-notification-item${unread ? ' is-unread' : ''}" data-notification-id="${escapeHtml(item.id)}" data-notification-href="${escapeHtml(href)}" role="menuitem">
        <span class="tt-notification-icon" aria-hidden="true"><i class="bi ${escapeHtml(presentation.icon)}"></i></span>
        <span class="tt-notification-copy">
          <span class="tt-notification-title">${escapeHtml(presentation.title)}${unread ? `<span class="tt-notification-dot" aria-label="${escapeHtml(t('shell.notificationsUnreadOne'))}"></span>` : ''}</span>
          <span class="tt-notification-body">${escapeHtml(presentation.body)}</span>
          <span class="tt-notification-time">${escapeHtml(notificationTimestamp(item.createdAt))}</span>
        </span>
      </button>`;
    }).join('');
    renderBadge();
  };

  const load = async () => {
    const token = ++loadToken;
    state.loading = true;
    state.error = '';
    renderList();
    try {
      const data = await dataSource.listMyNotifications({ limit: 10 });
      if (token !== loadToken) return;
      state.items = Array.isArray(data?.items) ? data.items : [];
      state.total = Number(data?.total || state.items.length) || 0;
      state.unreadCount = Number(data?.unreadCount || 0) || 0;
      state.loading = false;
      state.error = '';
      renderList();
    } catch (error) {
      if (token !== loadToken) return;
      state.loading = false;
      state.error = error?.message || t('shell.notificationsError');
      renderList();
    }
  };

  list.addEventListener('click', (event) => {
    const retry = event.target.closest('[data-notification-retry]');
    if (retry) {
      event.preventDefault();
      void load();
      return;
    }
    const button = event.target.closest('[data-notification-id]');
    if (!button) return;
    const id = button.getAttribute('data-notification-id') || '';
    const href = safeHref(button.getAttribute('data-notification-href'));
    const item = state.items.find((entry) => String(entry.id) === id);
    if (item && !item.readAt) {
      item.readAt = new Date().toISOString();
      state.unreadCount = Math.max(0, state.unreadCount - 1);
      renderList();
      Promise.resolve(dataSource.markMyNotificationRead(id))
        .then((result) => {
          if (result && typeof result.unreadCount === 'number') {
            state.unreadCount = result.unreadCount;
            renderBadge();
          }
        })
        .catch(() => { /* keep optimistic read state; navigation still proceeds */ });
    }
    closeDropdown(toggle);
    if (href && href !== window.location.hash) {
      window.location.hash = href;
    }
  });

  if (readAll) {
    readAll.addEventListener('click', async () => {
      if (state.busy || state.unreadCount <= 0) return;
      state.busy = true;
      renderBadge();
      try {
        const result = await dataSource.markAllMyNotificationsRead();
        const now = new Date().toISOString();
        state.items = state.items.map((item) => (item.readAt ? item : { ...item, readAt: now }));
        state.unreadCount = Number.isFinite(Number(result?.unreadCount)) ? Number(result.unreadCount) : 0;
        renderList();
      } catch (error) {
        state.error = error?.message || t('shell.notificationsError');
        renderList();
      } finally {
        state.busy = false;
        renderBadge();
      }
    });
  }

  renderList();
  return load();
}
