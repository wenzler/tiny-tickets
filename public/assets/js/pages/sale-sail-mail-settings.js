/**
 * Sale Sail mail administration: choose the shared central mail account used
 * by default, maintain the tenant inbound domain allowlist/unknown-sender
 * policy and inspect the known prospect domains derived from CRM records.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, formatDateTime } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';

function renderPolicyOptions(selected) {
  const options = [['create_lead', 'Create an isolated lead from unknown domains'], ['ignore', 'Ignore messages from unknown domains']];
  return options.map(([value, label]) => `<option value="${value}"${value === selected ? ' selected' : ''}>${escapeHtml(label)}</option>`).join('');
}

export async function renderSaleSailMailSettingsPage(navCtx) {
  const shell = renderShell({
    path: '/admin/sale-sail/mail',
    title: 'Sale Sail mail',
    subtitle: 'Plain-text CRM mail settings, shared mail account binding and known-prospect inbound domains',
    contentHtml: '<div class="tt-card"><div class="tt-card-body"><div class="tt-skeleton mb-2"></div><div class="tt-skeleton" style="width:65%"></div></div></div>',
  });
  let settings;
  try {
    settings = await dataSource.getSaleSailMailSettings();
  } catch (error) {
    shell.contentEl.innerHTML = pageErrorHtml(error, 'Sale Sail mail settings unavailable');
    return;
  }
  if (navCtx && typeof navCtx.isCurrent === 'function' && !navCtx.isCurrent()) return;

  const canManage = Boolean(settings.permissions?.canManage ?? store.can('app:sale_sail:mail.manage'));
  const accounts = Array.isArray(settings.accounts) ? settings.accounts : [];
  const outbound = Array.isArray(settings.outboundAccounts) ? settings.outboundAccounts : [];
  const known = Array.isArray(settings.knownDomains) ? settings.knownDomains : [];
  const allowed = Array.isArray(settings.allowedDomains) ? settings.allowedDomains : [];
  const agents = Array.isArray(settings.agents?.items) ? settings.agents.items : [];
  const accountById = new Map(accounts.map((account) => [account.id, account]));
  const defaultAccount = accountById.get(settings.defaultAccountId || '');

  shell.contentEl.innerHTML = `<div data-sale-sail-mail-settings>
    <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
      <i class="bi bi-envelope-paper mt-1" aria-hidden="true"></i>
      <div><strong>Sale Sail mail is plain text.</strong> Messages are stored without HTML, inbound HTML mail is converted to text on import and protected attachments are supported. Sale Sail uses the framework’s shared mail accounts; configure SMTP/IMAP delivery with the external <code>mail-agent</code> process (set <code>"mailProfile": "sale_sail"</code>) and create a <strong>Sale Sail mail gateway</strong> token under <a href="#/admin/users">Users &amp; roles → API tokens</a>.</div>
    </div>
    <section class="tt-card mb-3" data-sale-sail-mail-settings-form-card>
      <div class="tt-card-head"><div>
        <h2 class="tt-card-title"><i class="bi bi-sliders me-1" aria-hidden="true"></i>Sender and inbound policy</h2>
        <p class="tt-card-subtitle">Choose the default shared mail account for composing Sale Sail mail and how unknown sender domains are handled.</p>
      </div></div>
      <div class="tt-card-body">
        <form data-sale-sail-mail-settings-form novalidate>
          <div class="row g-3">
            <div class="col-12 col-lg-6">
              <label class="form-label" for="sale-sail-mail-default-account">Default sender mail account</label>
              <select class="form-select" id="sale-sail-mail-default-account" name="defaultAccountId" data-sale-sail-mail-default-account ${canManage ? '' : 'disabled'}>
                <option value="">First enabled outbound account</option>
                ${outbound.map((account) => `<option value="${escapeHtml(account.id)}"${account.id === (settings.defaultAccountId || '') ? ' selected' : ''}>${escapeHtml(account.name || account.email)} · ${escapeHtml(account.email)}${account.isDefault ? ' (framework default)' : ''}</option>`).join('')}
              </select>
              <div class="form-text">Accounts are managed centrally under <a href="#/admin/mail">Mail accounts &amp; delivery agents</a>.</div>
            </div>
            <div class="col-12 col-lg-6">
              <label class="form-label" for="sale-sail-mail-unknown-policy">Unknown sender domains</label>
              <select class="form-select" id="sale-sail-mail-unknown-policy" name="unknownSenderPolicy" data-sale-sail-mail-unknown-policy ${canManage ? '' : 'disabled'}>
                ${renderPolicyOptions(settings.unknownSenderPolicy || 'create_lead')}
              </select>
              <div class="form-text">Known prospect domains and explicit allowed domains are always accepted.</div>
            </div>
            <div class="col-12">
              <label class="form-label" for="sale-sail-mail-allowed-domains">Additional allowed inbound domains <span class="text-body-secondary fw-normal">(optional, one per line or comma-separated)</span></label>
              <textarea class="form-textarea form-control font-monospace" id="sale-sail-mail-allowed-domains" name="allowedDomains" rows="3" data-sale-sail-mail-allowed-domains ${canManage ? '' : 'disabled'} placeholder="partner.example">${escapeHtml(allowed.join('\n'))}</textarea>
              <div class="form-text">Free-mail domains (Gmail, Outlook, etc.) and this tenant’s own mail account domains are never treated as known prospect domains.</div>
            </div>
          </div>
          <div class="d-flex flex-wrap gap-2 align-items-center mt-3">
            ${canManage ? '<button type="submit" class="btn btn-primary" data-sale-sail-mail-settings-save><i class="bi bi-save me-1" aria-hidden="true"></i>Save Sale Sail mail settings</button>' : ''}
            <span class="small text-body-secondary">${badge(defaultAccount ? `Default: ${defaultAccount.name || defaultAccount.email}` : 'Uses first outbound account', 'secondary', 'bi-envelope')}</span>
          </div>
        </form>
      </div>
    </section>
    <div class="row g-3">
      <div class="col-lg-7"><section class="tt-card h-100" data-sale-sail-known-domains>
        <div class="tt-card-head"><div>
          <h2 class="tt-card-title"><i class="bi bi-globe2 me-1" aria-hidden="true"></i>Known prospect domains (${escapeHtml(String(known.length))})</h2>
          <p class="tt-card-subtitle">Derived from prospect company websites and linked contact/lead emails. Inbound mail from any colleague at these domains is matched to the existing company context.</p>
        </div></div>
        <div class="tt-card-body">
          ${known.length ? `<div class="table-responsive"><table class="table table-sm align-middle mb-0">
            <thead><tr><th scope="col">Domain</th><th scope="col">Matched prospect companies</th></tr></thead>
            <tbody>${known.map((row) => `<tr data-sale-sail-known-domain="${escapeHtml(row.domain || '')}"><td><span class="tt-mono">${escapeHtml(row.domain || '')}</span></td><td>${(Array.isArray(row.companies) ? row.companies : []).map((company) => `<a class="me-2" href="#/sale-sail/companies">${escapeHtml(company.name || company.id || '')}</a>`).join('')}</td></tr>`).join('')}</tbody>
          </table></div>` : '<div class="tt-empty text-center py-4 text-body-secondary">No known prospect domains yet. Add a company website or contact email to a Sale Sail prospect.</div>'}
        </div>
      </section></div>
      <div class="col-lg-5">
        <section class="tt-card mb-3" data-sale-sail-mail-accounts>
          <div class="tt-card-head"><div>
            <h2 class="tt-card-title"><i class="bi bi-envelope-arrow-up me-1" aria-hidden="true"></i>Shared mail accounts (${escapeHtml(String(accounts.length))})</h2>
            <p class="tt-card-subtitle">Central framework accounts available for Sale Sail outbound mail.</p>
          </div></div>
          <div class="tt-card-body">
            ${accounts.length ? `<div class="list-group list-group-flush">${accounts.map((account) => `<div class="list-group-item px-0 py-2 d-flex flex-wrap justify-content-between align-items-center gap-2"><div class="min-w-0"><strong>${escapeHtml(account.name || account.email)}</strong><div class="small text-body-secondary tt-mono">${escapeHtml(account.email || '')}</div></div><div class="d-flex flex-wrap align-items-center gap-1">${account.enabled ? badge('Enabled', 'success', 'bi-check-circle') : badge('Disabled', 'secondary', 'bi-pause-circle')}${account.outboundEnabled ? badge('Outbound', 'primary', 'bi-send') : ''}${account.inboundEnabled ? badge('Inbound', 'info', 'bi-inbox') : ''}</div></div>`).join('')}</div>` : '<div class="tt-small text-body-secondary">No shared mail accounts yet. <a href="#/admin/mail">Add a mail account</a> first.</div>'}
          </div>
        </section>
        <section class="tt-card" data-sale-sail-mail-agents>
          <div class="tt-card-head"><div>
            <h2 class="tt-card-title"><i class="bi bi-hdd-network me-1" aria-hidden="true"></i>Sale Sail mail agents (${escapeHtml(String(agents.length))})</h2>
            <p class="tt-card-subtitle">Heartbeats from agents configured with <code>"mailProfile": "sale_sail"</code>.</p>
          </div></div>
          <div class="tt-card-body">
            ${agents.length ? `<div class="list-group list-group-flush">${agents.map((agent) => `<div class="list-group-item px-0 py-2 small"><strong>${escapeHtml(agent.agentName || 'agent')}</strong>${agent.version ? ` <span class="tt-chip">${escapeHtml(agent.version)}</span>` : ''}<div class="text-body-secondary">${escapeHtml((Array.isArray(agent.accounts) ? agent.accounts : []).join(', ') || 'No accounts reported')} · ${escapeHtml(formatDateTime(agent.lastSeenAt || '', 'UTC'))}</div></div>`).join('')}</div>` : '<div class="small text-body-secondary">No Sale Sail mail agent heartbeats yet. Configure <code>bin/mail-agent</code> with <code>"mailProfile": "sale_sail"</code> and a Sale Sail mail gateway token.</div>'}
          </div>
        </section>
      </div>
    </div>
  </div>`;

  const form = shell.contentEl.querySelector('[data-sale-sail-mail-settings-form]');
  form?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!canManage) return;
    const button = form.querySelector('[data-sale-sail-mail-settings-save]');
    if (button) button.disabled = true;
    try {
      await dataSource.saveSaleSailMailSettings({
        defaultAccountId: form.querySelector('[data-sale-sail-mail-default-account]')?.value || '',
        unknownSenderPolicy: form.querySelector('[data-sale-sail-mail-unknown-policy]')?.value || 'create_lead',
        allowedDomains: form.querySelector('[data-sale-sail-mail-allowed-domains]')?.value || '',
      });
      toast('Sale Sail mail settings saved.', { type: 'success', title: 'Sale Sail mail' });
      await renderSaleSailMailSettingsPage(navCtx);
    } catch (error) {
      if (button) button.disabled = false;
      const fields = error?.fields && typeof error.fields === 'object' ? Object.values(error.fields).filter(Boolean) : [];
      toast(fields[0] || error?.message || 'Unable to save Sale Sail mail settings.', { type: 'danger', title: 'Save failed' });
    }
  });
}
