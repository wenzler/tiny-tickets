/** Tiny Tickets app-level notification bindings to central mail accounts. */
import { coreDataSource as dataSource } from './data.js';
import { canOperation } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { escapeHtml, badge, toast } from '../../core/dom.js';
import { pageErrorHtml } from '../page-error.js';
import { renderAlert, renderCardHead } from '../components.js';
import { t } from '../../i18n/messages.js';

export async function renderNotificationSettingsPage(navCtx) {
  const shell = renderShell({
    path: '/admin/notification-settings',
    title: t('pages.notificationSettings.title'),
    subtitle: t('pages.notificationSettings.subtitle'),
    actionsHtml: '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.notificationSettings.loading'))}</div></div>`,
  });
  let data;
  try {
    data = await dataSource.getNotificationSettings();
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.notificationSettings.unableLoad'));
    return;
  }
  if (!navCtx.isCurrent()) return;
  const accounts = data.mailAccounts || [];
  const groups = data.groups || [];
  const settings = data.settings || { defaultMailAccountId: null, groupAccounts: {} };
  const canManage = canOperation('core_notification_settings', 'manage', data, { capabilityFallback: ['core:admin.notifications', 'core:admin.mail', 'core:admin.tenant', 'core:delegated.mail'] });

  function accountSelect(selected = '', allowNone = true, attrs = '') {
    const usable = accounts.filter((a) => a.enabled && a.outboundEnabled);
    return `<select class="form-select form-select-sm" ${attrs}>${allowNone ? `<option value="">${escapeHtml(t('pages.notificationSettings.useFallbackNone'))}</option>` : ''}${usable.map((a) => `<option value="${escapeHtml(a.id)}" data-inbound="${a.inboundEnabled ? '1' : '0'}"${a.id === selected ? ' selected' : ''}>${escapeHtml(a.name)} - ${escapeHtml(a.email)}${a.isDefault ? ` (${escapeHtml(t('pages.notificationSettings.defaultOption'))})` : ''}${a.inboundEnabled ? ` - ${escapeHtml(t('pages.notificationSettings.inboundOption'))}` : ''}</option>`).join('')}</select>`;
  }

  function renderForm() {
    const defaultId = settings.defaultMailAccountId || '';
    const groupAccounts = settings.groupAccounts || {};
    const rows = groups.map((g) => {
      const binding = groupAccounts[g.id] || { mailAccountId: null, inboundEnabled: false };
      return `<tr data-ns-group="${escapeHtml(g.id)}">
        <td><div class="fw-semibold">${escapeHtml(g.name)}</div><div class="small text-body-secondary"><span class="tt-code-pill">${escapeHtml(g.code || '')}</span>${g.active === false ? ` - ${escapeHtml(t('pages.notificationSettings.inactiveLabel'))}` : ''}</div></td>
        <td>${accountSelect(binding.mailAccountId || '', true, `data-ns-account aria-label="${escapeHtml(t('pages.notificationSettings.accountAria', { group: g.name }))}"`)}</td>
        <td class="text-center"><input class="form-check-input" type="checkbox" data-ns-inbound${binding.inboundEnabled ? ' checked' : ''} aria-label="${escapeHtml(t('pages.notificationSettings.inboundAria', { group: g.name }))}"></td>
      </tr>`;
    }).join('');
    shell.contentEl.innerHTML = `${renderAlert({ tone: "info", icon: "bi-envelope-at-fill", contentHtml: `<div>${escapeHtml(t('pages.notificationSettings.introBefore'))} <a href="#/admin/mail" class="fw-semibold">${escapeHtml(t('pages.notificationSettings.introLink'))}</a>${escapeHtml(t('pages.notificationSettings.introAfter'))}</div>` })}
      <div class="alert alert-danger small d-none" data-ns-error role="alert"></div>
      <section class="tt-card mb-4" aria-labelledby="ns-default-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-star-fill" aria-hidden="true"></i>${escapeHtml(t('pages.notificationSettings.defaultCardTitle'))}`, subtitleHtml: escapeHtml(t('pages.notificationSettings.defaultCardSubtitle')), headingId: "ns-default-title" })}
        <div class="tt-card-body pt-1"><label class="form-label fw-semibold" for="ns-default-account">${escapeHtml(t('pages.notificationSettings.defaultAccountLabel'))}</label>${accountSelect(defaultId, true, `id="ns-default-account" aria-label="${escapeHtml(t('pages.notificationSettings.defaultAccountLabel'))}"`)}</div>
      </section>
      <section class="tt-card tt-table-card mb-4" aria-labelledby="ns-queues-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-inboxes" aria-hidden="true"></i>${escapeHtml(t('pages.notificationSettings.queuesCardTitle'))}`, subtitleHtml: `${escapeHtml(t('pages.notificationSettings.queuesCardSubtitleBefore'))} <a href="#/data/support-queues">${escapeHtml(t('pages.notificationSettings.supportQueuesLink'))}</a>${escapeHtml(t('pages.notificationSettings.queuesCardSubtitleMid'))} <a href="#/data/groups">${escapeHtml(t('pages.notificationSettings.groupsLink'))}</a>.`, headingId: "ns-queues-title" })}
        <div class="tt-card-body">
          ${groups.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" aria-label="${escapeHtml(t('pages.notificationSettings.tableAria'))}"><thead><tr><th>${escapeHtml(t('pages.notificationSettings.colQueue'))}</th><th>${escapeHtml(t('pages.notificationSettings.colMailAccount'))}</th><th class="text-center">${escapeHtml(t('pages.notificationSettings.colInboundCapable'))}</th></tr></thead><tbody>${rows}</tbody></table></div>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.notificationSettings.noGroups'))}</div>`}
        </div>
      </section>
      <div class="d-flex flex-wrap gap-2 mb-4">
        ${canManage ? `<button type="button" class="btn btn-primary" data-action="save-notification-settings"><i class="bi bi-check2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.notificationSettings.saveButton'))}</button>` : ''}
        <a class="btn btn-outline-secondary" href="#/admin/mail"><i class="bi bi-envelope-arrow-up me-1" aria-hidden="true"></i>${escapeHtml(t('pages.notificationSettings.mailAccountsButton'))}</a>
      </div>
      <p class="small text-body-secondary">${escapeHtml(t('pages.notificationSettings.inboundFootnote'))}</p>`;

    const defaultSelect = shell.contentEl.querySelector('#ns-default-account');
    if (defaultId && !Array.from(defaultSelect.options).some((o) => o.value === defaultId)) {
      defaultSelect.insertAdjacentHTML('afterbegin', `<option value="">${escapeHtml(t('pages.notificationSettings.defaultDisabledOption'))}</option>`);
    }
    for (const select of shell.contentEl.querySelectorAll('[data-ns-account]')) {
      const row = select.closest('tr');
      const inbound = row.querySelector('[data-ns-inbound]');
      const sync = () => {
        const opt = select.options[select.selectedIndex];
        const capable = Boolean(select.value && opt?.dataset.inbound === '1');
        if (!capable) inbound.checked = false;
        inbound.disabled = !capable;
      };
      select.addEventListener('change', sync);
      sync();
    }
  }
  renderForm();
  if (!canManage) {
    for (const control of shell.contentEl.querySelectorAll('select, input')) {
      control.disabled = true;
    }
  }

  shell.app.addEventListener('click', async (event) => {
    if (!canManage) return;
    if (!event.target.closest('[data-action="save-notification-settings"]')) return;
    const errorEl = shell.contentEl.querySelector('[data-ns-error]');
    errorEl.classList.add('d-none');
    const defaultSelect = shell.contentEl.querySelector('#ns-default-account');
    const groupAccounts = {};
    for (const row of shell.contentEl.querySelectorAll('[data-ns-group]')) {
      const accountId = row.querySelector('[data-ns-account]').value;
      const inbound = row.querySelector('[data-ns-inbound]').checked;
      if (accountId || inbound) {
        groupAccounts[row.dataset.nsGroup] = { mailAccountId: accountId, inboundEnabled: inbound };
      }
    }
    try {
      const updated = await dataSource.updateNotificationSettings({ defaultMailAccountId: defaultSelect.value || null, groupAccounts });
      data = updated;
      Object.assign(settings, updated.settings || {});
      toast(t('pages.notificationSettings.savedToast'), { type: 'success', title: t('pages.notificationSettings.title') });
      data = await dataSource.getNotificationSettings();
      renderForm();
    } catch (error) {
      const fields = error?.fields || {};
      errorEl.textContent = Object.values(fields)[0] || error?.message || t('pages.notificationSettings.saveFailedMessage');
      errorEl.classList.remove('d-none');
    }
  });
}
