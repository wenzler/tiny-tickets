/** Tiny Tickets app-level notification bindings to central mail accounts. */
import { dataSource } from '../data/index.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

export async function renderNotificationSettingsPage(navCtx) {
  const shell = renderShell({
    path: '/admin/notification-settings',
    title: 'Notification settings',
    subtitle: 'Choose which central mail accounts Tiny Tickets uses for notifications and support-queue mail bindings.',
    actionsHtml: '',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading notification settings…</div></div>',
  });
  let data;
  try {
    data = await dataSource.getNotificationSettings();
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load notification settings');
    return;
  }
  if (!navCtx.isCurrent()) return;
  const accounts = data.mailAccounts || [];
  const groups = data.groups || [];
  const settings = data.settings || { defaultMailAccountId: null, groupAccounts: {} };

  function accountSelect(selected = '', allowNone = true, attrs = '') {
    const usable = accounts.filter((a) => a.enabled && a.outboundEnabled);
    return `<select class="form-select form-select-sm" ${attrs}>${allowNone ? '<option value="">Use fallback / none</option>' : ''}${usable.map((a) => `<option value="${escapeHtml(a.id)}" data-inbound="${a.inboundEnabled ? '1' : '0'}"${a.id === selected ? ' selected' : ''}>${escapeHtml(a.name)} · ${escapeHtml(a.email)}${a.isDefault ? ' (default)' : ''}${a.inboundEnabled ? ' · inbound' : ''}</option>`).join('')}</select>`;
  }

  function renderForm() {
    const defaultId = settings.defaultMailAccountId || '';
    const groupAccounts = settings.groupAccounts || {};
    const rows = groups.map((g) => {
      const binding = groupAccounts[g.id] || { mailAccountId: null, inboundEnabled: false };
      return `<tr data-ns-group="${escapeHtml(g.id)}">
        <td><div class="fw-semibold">${escapeHtml(g.name)}</div><div class="small text-body-secondary"><span class="tt-code-pill">${escapeHtml(g.code || '')}</span>${g.active === false ? ' · inactive' : ''}</div></td>
        <td>${accountSelect(binding.mailAccountId || '', true, `data-ns-account aria-label="Mail account for ${escapeHtml(g.name)}"`)}</td>
        <td class="text-center"><input class="form-check-input" type="checkbox" data-ns-inbound${binding.inboundEnabled ? ' checked' : ''} aria-label="Inbound eligible for ${escapeHtml(g.name)}"></td>
      </tr>`;
    }).join('');
    shell.contentEl.innerHTML = `<div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-envelope-at-fill mt-1" aria-hidden="true"></i>
        <div>Mail accounts, delivery agents and outbox delivery are shared kernel services configured in <a href="#/admin/mail" class="fw-semibold">Administration → Messaging</a>. Here Tiny Tickets chooses its default account and optional per-support-queue account/inbound binding. If no explicit account is chosen, the tenant default account is used, then the first enabled outbound account.</div>
      </div>
      <div class="alert alert-danger small d-none" data-ns-error role="alert"></div>
      <section class="tt-card mb-4" aria-labelledby="ns-default-title">
        <div class="tt-card-head"><div><h2 class="tt-card-title" id="ns-default-title"><i class="bi bi-star-fill" aria-hidden="true"></i>Tiny Tickets default notification account</h2><p class="tt-card-subtitle">Used for customer and staff notifications when a support queue has no linked account.</p></div></div>
        <div class="tt-card-body pt-1"><label class="form-label fw-semibold" for="ns-default-account">Default mail account</label>${accountSelect(defaultId, true, 'id="ns-default-account" aria-label="Default mail account"')}</div>
      </section>
      <section class="tt-card mb-4" aria-labelledby="ns-queues-title">
        <div class="tt-card-head"><div><h2 class="tt-card-title" id="ns-queues-title"><i class="bi bi-inboxes" aria-hidden="true"></i>Support queue bindings</h2><p class="tt-card-subtitle">Optional per-queue mail account and inbound eligibility. Queue routing strategy is configured in <a href="#/data/support-queues">Support queues</a>; shared team identity in <a href="#/data/groups">Teams &amp; groups</a>.</p></div></div>
        <div class="tt-card-body tt-card-body-flush">
          ${groups.length ? `<div class="table-responsive"><table class="table align-middle mb-0" aria-label="Support queue notification bindings"><thead><tr><th>Support queue (shared team)</th><th>Mail account</th><th class="text-center">Inbound capable*</th></tr></thead><tbody>${rows}</tbody></table></div>` : '<div class="p-4 small text-body-secondary">No shared teams/groups exist yet. Create one in Tiny Tickets → Data → Teams &amp; groups, then configure its support queue binding here.</div>'}
        </div>
      </section>
      <div class="d-flex flex-wrap gap-2 mb-4">
        <button type="button" class="btn btn-primary" data-action="save-notification-settings"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Save notification settings</button>
        <a class="btn btn-outline-secondary" href="#/admin/mail"><i class="bi bi-envelope-arrow-up me-1" aria-hidden="true"></i>Mail accounts</a>
      </div>
      <p class="small text-body-secondary">* Inbound requires a linked enabled mail account marked inbound-capable. The built-in inbound agent currently only appends replies to existing incident threads; automatic ticket creation from inbound mail is not implemented.</p>`;

    const defaultSelect = shell.contentEl.querySelector('#ns-default-account');
    if (defaultId && !Array.from(defaultSelect.options).some((o) => o.value === defaultId)) {
      defaultSelect.insertAdjacentHTML('afterbegin', '<option value="">Current default account is disabled — choose a replacement</option>');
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

  shell.app.addEventListener('click', async (event) => {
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
      toast('Notification settings saved.', { type: 'success', title: 'Notification settings' });
      data = await dataSource.getNotificationSettings();
      renderForm();
    } catch (error) {
      const fields = error?.fields || {};
      errorEl.textContent = Object.values(fields)[0] || error?.message || 'Unable to save notification settings.';
      errorEl.classList.remove('d-none');
    }
  });
}
