/**
 * Sale Sail mail administration: choose the shared central mail account used
 * by default, maintain the tenant inbound domain allowlist/unknown-sender
 * policy and inspect the known prospect domains derived from CRM records.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, formatDateTime } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { renderEmptyState, renderLoadingCard, renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { t } from '../i18n/messages.js';

function renderPolicyOptions(selected) {
  const options = [
    ['create_lead', 'pages.saleSailMailSettings.policyCreateLead'],
    ['ignore', 'pages.saleSailMailSettings.policyIgnore'],
  ];
  return options.map(([value, labelKey]) => `<option value="${value}"${value === selected ? ' selected' : ''}>${escapeHtml(t(labelKey))}</option>`).join('');
}

function renderSharingOptions(selected) {
  const options = [
    ['owner_only', 'pages.saleSailMailSettings.sharingModeOwnerOnly'],
    ['team_shared', 'pages.saleSailMailSettings.sharingModeTeamShared'],
    ['tenant_view_all', 'pages.saleSailMailSettings.sharingModeTenantViewAll'],
  ];
  return options.map(([value, labelKey]) => `<option value="${value}"${value === selected ? ' selected' : ''}>${escapeHtml(t(labelKey))}</option>`).join('');
}

export async function renderSaleSailMailSettingsPage(navCtx) {
  const shell = renderShell({
    path: '/admin/sale-sail/mail',
    title: t('pages.saleSailMailSettings.title'),
    subtitle: t('pages.saleSailMailSettings.subtitle'),
    contentHtml: renderLoadingCard({ lines: [100, 65] }),
  });
  let settings;
  try {
    settings = await dataSource.getSaleSailMailSettings();
  } catch (error) {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.saleSailMailSettings.unavailable'));
    return;
  }
  if (navCtx && typeof navCtx.isCurrent === 'function' && !navCtx.isCurrent()) return;

  const canManage = canOperation('sale_sail_mail_settings', 'manage', settings, { capabilityFallback: ['core:admin.tenant', 'app:sale_sail:mail.manage'] });
  const accounts = Array.isArray(settings.accounts) ? settings.accounts : [];
  const outbound = Array.isArray(settings.outboundAccounts) ? settings.outboundAccounts : [];
  const known = Array.isArray(settings.knownDomains) ? settings.knownDomains : [];
  const allowed = Array.isArray(settings.allowedDomains) ? settings.allowedDomains : [];
  const agents = Array.isArray(settings.agents?.items) ? settings.agents.items : [];
  const accountById = new Map(accounts.map((account) => [account.id, account]));
  const defaultAccount = accountById.get(settings.defaultAccountId || '');
  const mailProfileCode = '<code>"mailProfile": "sale_sail"</code>';
  const mailAgentCode = '<code>bin/mail-agent</code>';
  const usersRolesLink = `<a href="#/admin/users">${escapeHtml(t('pages.saleSailMailSettings.usersRolesApiTokens'))}</a>`;
  const addMailAccountLink = `<a href="#/admin/mail">${escapeHtml(t('pages.saleSailMailSettings.addMailAccount'))}</a>`;
  const plainTextIntro = t('pages.saleSailMailSettings.plainTextIntro', {
    plainTextLead: `<strong>${escapeHtml(t('pages.saleSailMailSettings.plainTextLead'))}</strong>`,
    mailAgentCode,
    mailProfileCode,
    mailGateway: `<strong>${escapeHtml(t('pages.saleSailMailSettings.mailGateway'))}</strong>`,
    usersRolesLink,
  });

  shell.contentEl.innerHTML = `<div data-sale-sail-mail-settings>
    ${renderAlert({ tone: "info", icon: "bi-envelope-paper", contentHtml: `<div>${plainTextIntro}</div>` })}
    <section class="tt-card mb-3" data-sale-sail-mail-settings-form-card>
      ${renderCardHead({ titleHtml: `<i class="bi bi-sliders me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSailMailSettings.senderPolicyTitle'))}`, subtitleHtml: escapeHtml(t('pages.saleSailMailSettings.senderPolicySubtitle')) })}
      <div class="tt-card-body">
        <form data-sale-sail-mail-settings-form novalidate>
          <div class="row g-3">
            <div class="col-12 col-lg-6">
              <label class="form-label" for="sale-sail-mail-default-account">${escapeHtml(t('pages.saleSailMailSettings.defaultAccountLabel'))}</label>
              <select class="form-select" id="sale-sail-mail-default-account" name="defaultAccountId" data-sale-sail-mail-default-account ${canManage ? '' : 'disabled'}>
                <option value="">${escapeHtml(t('pages.saleSailMailSettings.firstEnabledOutbound'))}</option>
                ${outbound.map((account) => `<option value="${escapeHtml(account.id)}"${account.id === (settings.defaultAccountId || '') ? ' selected' : ''}>${escapeHtml(account.name || account.email)} - ${escapeHtml(account.email)}${account.isDefault ? ` (${escapeHtml(t('pages.saleSailMailSettings.frameworkDefault'))})` : ''}</option>`).join('')}
              </select>
              <div class="form-text">${escapeHtml(t('pages.saleSailMailSettings.accountsManagedPrefix'))} <a href="#/admin/mail">${escapeHtml(t('pages.saleSailMailSettings.mailAccountsLink'))}</a>.</div>
            </div>
            <div class="col-12 col-lg-6">
              <label class="form-label" for="sale-sail-mail-unknown-policy">${escapeHtml(t('pages.saleSailMailSettings.unknownSenderPolicyLabel'))}</label>
              <select class="form-select" id="sale-sail-mail-unknown-policy" name="unknownSenderPolicy" data-sale-sail-mail-unknown-policy ${canManage ? '' : 'disabled'}>
                ${renderPolicyOptions(settings.unknownSenderPolicy || 'create_lead')}
              </select>
              <div class="form-text">${escapeHtml(t('pages.saleSailMailSettings.unknownPolicyHelp'))}</div>
            </div>
            <div class="col-12 col-lg-6">
              <label class="form-label" for="sale-sail-mail-sharing-mode">${escapeHtml(t('pages.saleSailMailSettings.sharingModeLabel'))}</label>
              <select class="form-select" id="sale-sail-mail-sharing-mode" name="sharingMode" data-sale-sail-mail-sharing-mode ${canManage ? '' : 'disabled'}>
                ${renderSharingOptions(settings.sharingMode || 'owner_only')}
              </select>
              <div class="form-text">${escapeHtml(t('pages.saleSailMailSettings.sharingModeHelp'))}</div>
            </div>
            <div class="col-12">
              <label class="form-label" for="sale-sail-mail-allowed-domains">${escapeHtml(t('pages.saleSailMailSettings.allowedDomainsLabel'))} <span class="text-body-secondary fw-normal">${escapeHtml(t('pages.saleSailMailSettings.allowedDomainsHint'))}</span></label>
              <textarea class="form-textarea form-control font-monospace" id="sale-sail-mail-allowed-domains" name="allowedDomains" rows="3" data-sale-sail-mail-allowed-domains ${canManage ? '' : 'disabled'} placeholder="partner.example">${escapeHtml(allowed.join('\n'))}</textarea>
              <div class="form-text">${escapeHtml(t('pages.saleSailMailSettings.freeMailNote'))}</div>
            </div>
          </div>
          <div class="d-flex flex-wrap gap-2 align-items-center mt-3">
            ${canManage ? `<button type="submit" class="btn btn-primary" data-sale-sail-mail-settings-save><i class="bi bi-save me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSailMailSettings.saveButton'))}</button>` : ''}
            <span class="small text-body-secondary">${badge(defaultAccount ? t('pages.saleSailMailSettings.defaultAccountBadge', { name: defaultAccount.name || defaultAccount.email || '' }) : t('pages.saleSailMailSettings.usesFirstOutboundBadge'), 'secondary', 'bi-envelope')}</span>
          </div>
        </form>
      </div>
    </section>
    <div class="row g-3">
      <div class="col-lg-7"><section class="tt-card tt-table-card h-100" data-sale-sail-known-domains>
        ${renderCardHead({ titleHtml: `<i class="bi bi-globe2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSailMailSettings.knownDomainsTitle', { count: known.length }))}`, subtitleHtml: escapeHtml(t('pages.saleSailMailSettings.knownDomainsSubtitle')) })}
        <div class="tt-card-body">
          ${known.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0">
            <thead><tr><th scope="col">${escapeHtml(t('pages.saleSailMailSettings.colDomain'))}</th><th scope="col">${escapeHtml(t('pages.saleSailMailSettings.colMatchedCompanies'))}</th></tr></thead>
            <tbody>${known.map((row) => `<tr data-sale-sail-known-domain="${escapeHtml(row.domain || '')}"><td><span class="tt-mono">${escapeHtml(row.domain || '')}</span></td><td>${(Array.isArray(row.companies) ? row.companies : []).map((company) => `<a class="me-2" href="#/sale-sail/companies">${escapeHtml(company.name || company.id || '')}</a>`).join('')}</td></tr>`).join('')}</tbody>
          </table></div>` : renderEmptyState({ icon: "bi-inbox", contentHtml: escapeHtml(t('pages.saleSailMailSettings.noKnownDomains')) })}
        </div>
      </section></div>
      <div class="col-lg-5">
        <section class="tt-card mb-3" data-sale-sail-mail-accounts>
          ${renderCardHead({ titleHtml: `<i class="bi bi-envelope-arrow-up me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSailMailSettings.sharedAccountsTitle', { count: accounts.length }))}`, subtitleHtml: escapeHtml(t('pages.saleSailMailSettings.sharedAccountsSubtitle')) })}
          <div class="tt-card-body">
            ${accounts.length ? `<div class="list-group list-group-flush">${accounts.map((account) => `<div class="list-group-item px-0 py-2 d-flex flex-wrap justify-content-between align-items-center gap-2"><div class="min-w-0"><strong>${escapeHtml(account.name || account.email)}</strong><div class="small text-body-secondary tt-mono">${escapeHtml(account.email || '')}</div></div><div class="d-flex flex-wrap align-items-center gap-1">${account.enabled ? badge(t('pages.saleSailMailSettings.enabledBadge'), 'success', 'bi-check-circle') : badge(t('pages.saleSailMailSettings.disabledBadge'), 'secondary', 'bi-pause-circle')}${account.outboundEnabled ? badge(t('pages.saleSailMailSettings.outboundBadge'), 'primary', 'bi-send') : ''}${account.inboundEnabled ? badge(t('pages.saleSailMailSettings.inboundBadge'), 'info', 'bi-inbox') : ''}</div></div>`).join('')}</div>` : `<div class="tt-small text-body-secondary">${t('pages.saleSailMailSettings.noSharedAccounts', { link: addMailAccountLink })}</div>`}
          </div>
        </section>
        <section class="tt-card" data-sale-sail-mail-agents>
          ${renderCardHead({ titleHtml: `<i class="bi bi-hdd-network me-1" aria-hidden="true"></i>${escapeHtml(t('pages.saleSailMailSettings.mailAgentsTitle', { count: agents.length }))}`, subtitleHtml: t('pages.saleSailMailSettings.agentsSubtitle', { profile: mailProfileCode }) })}
          <div class="tt-card-body">
            ${agents.length ? `<div class="list-group list-group-flush">${agents.map((agent) => `<div class="list-group-item px-0 py-2 small"><strong>${escapeHtml(agent.agentName || t('pages.saleSailMailSettings.agentFallback'))}</strong>${agent.version ? ` ${renderChip({ label: agent.version })}` : ''}<div class="text-body-secondary">${escapeHtml((Array.isArray(agent.accounts) ? agent.accounts : []).join(', ') || t('pages.saleSailMailSettings.noAccountsReported'))} - ${escapeHtml(formatDateTime(agent.lastSeenAt || '', 'UTC'))}</div></div>`).join('')}</div>` : `<div class="small text-body-secondary">${t('pages.saleSailMailSettings.noAgents', { command: mailAgentCode, profile: mailProfileCode })}</div>`}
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
        sharingMode: form.querySelector('[data-sale-sail-mail-sharing-mode]')?.value || 'owner_only',
        allowedDomains: form.querySelector('[data-sale-sail-mail-allowed-domains]')?.value || '',
      });
      toast(t('pages.saleSailMailSettings.savedToast'), { type: 'success', title: t('pages.saleSailMailSettings.title') });
      await renderSaleSailMailSettingsPage(navCtx);
    } catch (error) {
      if (button) button.disabled = false;
      const fields = error?.fields && typeof error.fields === 'object' ? Object.values(error.fields).filter(Boolean) : [];
      toast(fields[0] || error?.message || t('pages.saleSailMailSettings.saveFailedMessage'), { type: 'danger', title: t('pages.saleSailMailSettings.saveFailedTitle') });
    }
  });
}
