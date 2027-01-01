/**
 * Administration -> Integrations & webhooks. Manages tenant-scoped outbound
 * webhook subscriptions, test pings and the delivery log. Signing secrets are
 * write-only in the browser and are never returned by the API.
 */
import { coreDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { renderShell } from './shell.js';
import { renderAlert, renderCardHead } from '../components.js';
import { escapeHtml, badge, toast, confirmDialog, formatDateTime, setButtonLoading } from '../../core/dom.js';
import { pageErrorHtml } from '../page-error.js';
import { openFormModal } from '../modal.js';
import { t } from '../../i18n/messages.js';

const DELIVERY_STATUS_TONES = {
  queued: 'info',
  delivered: 'success',
  retrying: 'warning',
  failed: 'danger',
  dead_letter: 'danger',
};

function statusLabel(status) {
  const key = `pages.integrations.status.${status}`;
  const label = t(key);
  return label === key ? String(status || '') : label;
}

function statusBadge(status) {
  const tone = DELIVERY_STATUS_TONES[status] || 'secondary';
  return badge(statusLabel(status), tone, status === 'delivered' ? 'bi-check2-circle' : status === 'queued' || status === 'retrying' ? 'bi-arrow-repeat' : 'bi-exclamation-triangle');
}

function eventSummary(eventTypes) {
  if (!Array.isArray(eventTypes) || eventTypes.length === 0) return '-';
  if (eventTypes.includes('*')) return t('pages.integrations.allEvents');
  if (eventTypes.length <= 3) return eventTypes.join(', ');
  return t('pages.integrations.eventCount', { count: eventTypes.length, first: eventTypes.slice(0, 3).join(', ') });
}

export async function renderIntegrationsPage(navCtx) {
  const shell = renderShell({
    path: '/admin/integrations',
    title: t('pages.integrations.title'),
    subtitle: t('pages.integrations.subtitle'),
    actionsHtml: '',
    contentHtml: `<section class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.integrations.loading'))}</div></section>`,
  });

  let overview = null;

  function subscriptionName(id) {
    const subscription = (overview?.subscriptions || []).find((row) => row.id === id);
    return subscription ? subscription.name : id;
  }

  function render() {
    const subscriptions = overview?.subscriptions || [];
    const deliveries = overview?.deliveries || [];
    const protocol = overview?.protocol || {};
    const activeCount = subscriptions.filter((row) => row.active).length;
    const subRows = subscriptions.map((row) => {
      const last = row.lastDelivery;
      const lastHtml = last
        ? `${statusBadge(last.status)} <span class="small text-body-secondary">${escapeHtml(last.eventType || '')} ${escapeHtml(last.at ? formatDateTime(last.at, store.timezone()) : '')}</span>`
        : `<span class="text-body-secondary small">${escapeHtml(t('pages.integrations.neverDelivered'))}</span>`;
      const secretHtml = row.hasSecret
        ? badge(t('pages.integrations.secretSet'), 'success', 'bi-key')
        : badge(t('pages.integrations.secretMissing'), 'warning', 'bi-key');
      return `<tr data-subscription-id="${escapeHtml(row.id)}">
        <td><div class="fw-semibold">${escapeHtml(row.name)}</div>${row.description ? `<div class="small text-body-secondary">${escapeHtml(row.description)}</div>` : ''}</td>
        <td><code class="small text-break">${escapeHtml(row.url)}</code></td>
        <td><span class="small">${escapeHtml(eventSummary(row.eventTypes))}</span></td>
        <td>${row.active ? badge(t('pages.integrations.activeBadge'), 'success', 'bi-broadcast') : badge(t('pages.integrations.inactiveBadge'), 'secondary', 'bi-pause-circle')}</td>
        <td>${secretHtml}</td>
        <td>${lastHtml}</td>
        <td class="text-end"><span class="tt-row-actions">
          <button type="button" class="btn btn-sm btn-outline-secondary" data-action="edit-integration" data-id="${escapeHtml(row.id)}" title="${escapeHtml(t('pages.integrations.edit'))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>
          <button type="button" class="btn btn-sm btn-outline-secondary" data-action="test-integration" data-id="${escapeHtml(row.id)}" title="${escapeHtml(t('pages.integrations.test'))}"${row.hasSecret ? '' : ' disabled'}><i class="bi bi-send" aria-hidden="true"></i></button>
          <button type="button" class="btn btn-sm btn-outline-danger" data-action="delete-integration" data-id="${escapeHtml(row.id)}" title="${escapeHtml(t('pages.integrations.delete'))}"><i class="bi bi-trash" aria-hidden="true"></i></button>
        </span></td>
      </tr>`;
    }).join('');

    const deliveryRows = deliveries.map((row) => `<tr data-delivery-id="${escapeHtml(row.id)}">
      <td><code class="small">${escapeHtml(row.eventType)}</code><div class="small text-body-secondary tt-mono">${escapeHtml(row.eventId)}</div></td>
      <td><span class="small">${escapeHtml(subscriptionName(row.subscriptionId))}</span><div class="small text-body-secondary text-break">${escapeHtml(row.url)}</div></td>
      <td>${statusBadge(row.status)}</td>
      <td class="text-center">${escapeHtml(String(row.attempts ?? 0))}</td>
      <td class="text-center">${row.lastStatusCode ? escapeHtml(String(row.lastStatusCode)) : '-'}</td>
      <td>${row.lastError ? `<span class="small text-danger text-break">${escapeHtml(row.lastError)}</span>` : '<span class="text-body-secondary small">-</span>'}${row.lastAttemptAt ? `<div class="small text-body-secondary">${escapeHtml(formatDateTime(row.lastAttemptAt, store.timezone()))}</div>` : ''}</td>
      <td class="text-end">${['failed', 'dead_letter'].includes(row.status) ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-action="retry-delivery" data-id="${escapeHtml(row.id)}"><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.integrations.retry'))}</button>` : ''}</td>
    </tr>`).join('');

    shell.contentEl.innerHTML = `
      ${renderAlert({ tone: 'info', icon: 'bi-broadcast', contentHtml: `<div>${escapeHtml(t('pages.integrations.introBefore'))} <code>php bin/job-worker --once</code>${escapeHtml(t('pages.integrations.introAfter'))}</div>` })}
      <div class="alert alert-danger small d-none" data-integrations-error role="alert"></div>
      <section class="tt-card tt-table-card mb-4" aria-labelledby="integrations-subscriptions-title">
        ${renderCardHead({
          titleHtml: `<i class="bi bi-broadcast-pin" aria-hidden="true"></i>${escapeHtml(t('pages.integrations.subscriptionsTitle'))}`,
          subtitleHtml: escapeHtml(t('pages.integrations.subscriptionsSubtitle', { count: subscriptions.length, active: activeCount })),
          actionsHtml: `<button type="button" class="btn btn-primary btn-sm" data-action="add-integration"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.integrations.addButton'))}</button>`,
          headingId: 'integrations-subscriptions-title',
        })}
        <div class="tt-card-body">
          ${subscriptions.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" aria-label="${escapeHtml(t('pages.integrations.subscriptionsTitle'))}">
            <thead><tr>
              <th>${escapeHtml(t('pages.integrations.colName'))}</th>
              <th>${escapeHtml(t('pages.integrations.colUrl'))}</th>
              <th>${escapeHtml(t('pages.integrations.colEvents'))}</th>
              <th>${escapeHtml(t('pages.integrations.colStatus'))}</th>
              <th>${escapeHtml(t('pages.integrations.colSecret'))}</th>
              <th>${escapeHtml(t('pages.integrations.colLastDelivery'))}</th>
              <th></th>
            </tr></thead>
            <tbody>${subRows}</tbody>
          </table></div>` : `<div class="p-4 text-body-secondary">${escapeHtml(t('pages.integrations.subscriptionsEmpty'))}</div>`}
        </div>
      </section>
      <section class="tt-card tt-table-card" aria-labelledby="integrations-deliveries-title">
        ${renderCardHead({
          titleHtml: `<i class="bi bi-envelope-arrow-up" aria-hidden="true"></i>${escapeHtml(t('pages.integrations.deliveriesTitle'))}`,
          subtitleHtml: escapeHtml(t('pages.integrations.deliveriesSubtitle', { count: overview?.deliveryTotal ?? deliveries.length, signature: protocol.signatureHeader || 'X-TinyTickets-Signature', window: protocol.replayWindowSeconds ?? 300 })),
          actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-action="refresh-integrations"><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.integrations.refresh'))}</button>`,
          headingId: 'integrations-deliveries-title',
        })}
        <div class="tt-card-body">
          ${deliveries.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" aria-label="${escapeHtml(t('pages.integrations.deliveriesTitle'))}">
            <thead><tr>
              <th>${escapeHtml(t('pages.integrations.colDeliveryEvent'))}</th>
              <th>${escapeHtml(t('pages.integrations.colDeliverySubscription'))}</th>
              <th>${escapeHtml(t('pages.integrations.colDeliveryStatus'))}</th>
              <th class="text-center">${escapeHtml(t('pages.integrations.colDeliveryAttempts'))}</th>
              <th class="text-center">${escapeHtml(t('pages.integrations.colDeliveryHttp'))}</th>
              <th>${escapeHtml(t('pages.integrations.colDeliveryError'))}</th>
              <th></th>
            </tr></thead>
            <tbody>${deliveryRows}</tbody>
          </table></div>` : `<div class="p-4 text-body-secondary">${escapeHtml(t('pages.integrations.deliveriesEmpty'))}</div>`}
        </div>
      </section>`;
  }

  async function load() {
    try {
      overview = await dataSource.getWebhooksOverview();
    } catch (error) {
      if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.integrations.unableLoad'));
      return;
    }
    if (!navCtx.isCurrent()) return;
    render();
  }

  function showError(message) {
    const errorEl = shell.contentEl.querySelector('[data-integrations-error]');
    if (!errorEl) {
      toast(message, { type: 'danger', title: t('pages.integrations.title') });
      return;
    }
    errorEl.textContent = message;
    errorEl.classList.remove('d-none');
  }

  async function openSubscriptionForm(existing = null) {
    const isCreate = existing === null;
    const selected = [];
    try {
      await openFormModal({
        title: t(isCreate ? 'pages.integrations.addTitle' : 'pages.integrations.editTitle'),
        formName: 'webhook_subscription',
        values: existing ? {
          name: existing.name,
          url: existing.url,
          secret: '',
          active: Boolean(existing.active),
          eventTypes: Array.isArray(existing.eventTypes) ? [...existing.eventTypes] : [],
          description: existing.description || '',
        } : { active: true, eventTypes: [] },
        context: { isCreate },
        submitLabel: t('pages.integrations.saving'),
        busyLabel: t('pages.integrations.saving'),
        onSubmit: async (values) => {
          const payload = {
            name: values.name,
            url: values.url,
            active: Boolean(values.active),
            eventTypes: Array.isArray(values.eventTypes) ? values.eventTypes : [],
            description: values.description || '',
          };
          if (values.secret) payload.secret = values.secret;
          if (isCreate) return dataSource.createWebhookSubscription(payload);
          return dataSource.updateWebhookSubscription(existing.id, payload);
        },
      });
      toast(t('pages.integrations.savedToast'), { type: 'success', title: t('pages.integrations.title') });
      await load();
    } catch (error) {
      const fields = error?.fields || {};
      showError(Object.values(fields)[0] || error?.message || t('pages.integrations.saveFailed'));
    }
  }

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'add-integration') {
      await openSubscriptionForm(null);
      return;
    }
    if (action === 'refresh-integrations') {
      await load();
      return;
    }
    if (action === 'edit-integration') {
      const existing = (overview?.subscriptions || []).find((row) => row.id === button.dataset.id);
      if (existing) await openSubscriptionForm(existing);
      return;
    }
    if (action === 'test-integration') {
      try {
        setButtonLoading(button, true, t('pages.integrations.testing'));
        await dataSource.testWebhookSubscription(button.dataset.id);
        toast(t('pages.integrations.testQueued'), { type: 'success', title: t('pages.integrations.title') });
        await load();
      } catch (error) {
        setButtonLoading(button, false);
        showError(error?.message || t('pages.integrations.testFailed'));
      }
      return;
    }
    if (action === 'delete-integration') {
      const existing = (overview?.subscriptions || []).find((row) => row.id === button.dataset.id);
      const confirmed = await confirmDialog({
        title: t('pages.integrations.deleteConfirmTitle'),
        message: t('pages.integrations.deleteConfirmMessage', { name: existing?.name || button.dataset.id }),
        confirmLabel: t('pages.integrations.delete'),
      });
      if (!confirmed) return;
      try {
        await dataSource.deleteWebhookSubscription(button.dataset.id);
        toast(t('pages.integrations.deletedToast'), { type: 'success', title: t('pages.integrations.title') });
        await load();
      } catch (error) {
        showError(error?.message || t('pages.integrations.deleteFailed'));
      }
      return;
    }
    if (action === 'retry-delivery') {
      try {
        setButtonLoading(button, true, t('pages.integrations.retrying'));
        await dataSource.retryWebhookDelivery(button.dataset.id);
        toast(t('pages.integrations.retryQueued'), { type: 'success', title: t('pages.integrations.title') });
        await load();
      } catch (error) {
        setButtonLoading(button, false);
        showError(error?.message || t('pages.integrations.retryFailed'));
      }
    }
  });

  await load();
}
