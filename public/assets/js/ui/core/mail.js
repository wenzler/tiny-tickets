/**
 * Central mail accounts, delivery-agent heartbeats and outbox delivery
 * configuration. Mail accounts are sender/mailbox identities; messages are
 * queued in the outbox and leased by delivery agents via SMTP.
 */
import { coreDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { canOperation } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { initDataTable } from '../table.js';
import { openFormModal, openModal } from '../modal.js';
import { escapeHtml, badge, relativeTime, formatDateTime, toast } from '../../core/dom.js';
import { pageErrorHtml } from '../page-error.js';
import { metaLabel, apiTokenTypeLabel } from '../meta.js';
import { renderTableSkeleton, renderAlert, renderChip, renderCardHead } from '../components.js';
import { t } from '../../i18n/messages.js';

function downloadMailBlob(filename, blob) {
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

function mailAgentNumber(value, fallback) {
  const parsed = Number.parseInt(String(value ?? ''), 10);
  return Number.isFinite(parsed) ? parsed : fallback;
}

function collectMailAgentConfig(root, setup) {
  const profileMeta = (Array.isArray(setup?.profiles) ? setup.profiles : []).find((profile) => profile.id === setup.profile) || {};
  const value = (selector) => String(root.querySelector(selector)?.value ?? '').trim();
  const checked = (selector, fallback = false) => {
    const el = root.querySelector(selector);
    return el ? Boolean(el.checked) : fallback;
  };
  const selectedAccounts = Array.from(root.querySelectorAll('[data-mail-agent-account]:checked'))
    .map((checkbox) => (setup.accounts || []).find((account) => String(account.id) === checkbox.getAttribute('data-mail-agent-account')))
    .filter(Boolean);
  const includeImap = checked('[data-mail-agent-include-imap]', true);
  const smtp = {
    host: value('[data-mail-agent-smtp-host]'),
    port: mailAgentNumber(value('[data-mail-agent-smtp-port]'), 587),
    encryption: value('[data-mail-agent-smtp-encryption]') || 'tls',
    tlsVerify: checked('[data-mail-agent-smtp-tls-verify]', true),
    username: value('[data-mail-agent-smtp-username]'),
    password: '<FILL_SMTP_PASSWORD>',
    timeout: mailAgentNumber(value('[data-mail-agent-smtp-timeout]'), 10),
  };
  const imap = {
    host: value('[data-mail-agent-imap-host]'),
    port: mailAgentNumber(value('[data-mail-agent-imap-port]'), 993),
    encryption: value('[data-mail-agent-imap-encryption]') || 'ssl',
    tlsVerify: checked('[data-mail-agent-imap-tls-verify]', true),
    username: value('[data-mail-agent-imap-username]'),
    password: '<FILL_IMAP_PASSWORD>',
    folder: value('[data-mail-agent-imap-folder]') || 'INBOX',
    timeout: mailAgentNumber(value('[data-mail-agent-imap-timeout]'), 10),
  };
  const accounts = selectedAccounts.map((account) => {
    const entry = {
      email: account.email,
      fromName: account.name,
      smtp: { ...smtp, username: smtp.username || account.email },
    };
    if (includeImap) {
      entry.imap = { ...imap, username: imap.username || account.email };
    }
    return entry;
  });
  const apiUrl = value('[data-mail-agent-api-url]');
  const agentName = value('[data-mail-agent-agent-name]');
  const token = value('[data-mail-agent-token]') || '<FILL_API_TOKEN>';
  const config = {
    apiUrl,
    token,
    agentName,
    ...(profileMeta.mailProfile ? { mailProfile: profileMeta.mailProfile } : {}),
    pollInterval: mailAgentNumber(value('[data-mail-agent-poll-interval]'), 30),
    leaseBatch: mailAgentNumber(value('[data-mail-agent-lease-batch]'), 20),
    leaseSeconds: mailAgentNumber(value('[data-mail-agent-lease-seconds]'), 300),
    maxAttempts: mailAgentNumber(value('[data-mail-agent-max-attempts]'), 3),
    retryDelaySeconds: mailAgentNumber(value('[data-mail-agent-retry-delay]'), 3),
    stateFile: value('[data-mail-agent-state-file]'),
    logFile: value('[data-mail-agent-log-file]'),
    accounts,
  };
  const errors = [];
  if (!apiUrl) errors.push(t('pages.mail.errorApiUrl'));
  if (!agentName) errors.push(t('pages.mail.errorAgentName'));
  if (!selectedAccounts.length) errors.push(t('pages.mail.errorMailbox'));
  if (selectedAccounts.length && !smtp.host) errors.push(t('pages.mail.errorSmtpHost'));
  if (selectedAccounts.length && includeImap && !imap.host) errors.push(t('pages.mail.errorImapHost'));
  return { config, errors };
}

function mailAgentSetupHtml(setup) {
  const profileMeta = (Array.isArray(setup.profiles) ? setup.profiles : []).find((profile) => profile.id === setup.profile) || {};
  const defaults = setup.defaults || {};
  const accounts = Array.isArray(setup.accounts) ? setup.accounts : [];
  const serviceAccounts = Array.isArray(setup.serviceAccounts) ? setup.serviceAccounts : [];
  const profiles = Array.isArray(setup.profiles) ? setup.profiles : [];
  const profileOptions = profiles.map((profile) => `<option value="${escapeHtml(profile.id)}"${profile.id === setup.profile ? ' selected' : ''}>${escapeHtml(profile.label)}</option>`).join('');
  const accountRows = accounts.map((account) => `<label class="list-group-item d-flex align-items-start gap-2 px-2 py-2">
      <input class="form-check-input mt-1" type="checkbox" checked data-mail-agent-account="${escapeHtml(account.id)}" id="mail-agent-account-${escapeHtml(account.id)}">
      <span class="min-w-0">
        <span class="fw-semibold">${escapeHtml(account.name)}</span>
        <span class="tt-mono small ms-1">${escapeHtml(account.email)}</span>
        <span class="d-flex flex-wrap gap-1 mt-1">${account.isDefault ? badge(t('pages.mail.badgeDefault'), 'primary', 'bi-star-fill') : ''}${account.inboundEnabled ? badge(t('pages.mail.badgeInboundCapable'), 'info', 'bi-inbox') : ''}</span>
      </span>
    </label>`).join('');
  const serviceAccountControl = serviceAccounts.length
    ? `<select class="form-select form-select-sm" data-mail-agent-service-account aria-label="${escapeHtml(t('pages.mail.ariaGatewayServiceAccount'))}">${serviceAccounts.map((account) => `<option value="${escapeHtml(account.id)}">${escapeHtml(account.name)} - ${escapeHtml(account.email)}</option>`).join('')}</select>`
    : renderAlert({ tone: "warning", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(t('pages.mail.serviceAccountWarningBefore'))} <strong>${escapeHtml(metaLabel('roles', profileMeta.requiredRole, profileMeta.requiredRole || ''))}</strong>${escapeHtml(t('pages.mail.serviceAccountWarningAfter'))} <a href="#/admin/users">${escapeHtml(t('pages.mail.serviceAccountWarningLink'))}</a>.` });
  return `<div data-mail-agent-setup data-profile="${escapeHtml(setup.profile)}">
    ${renderAlert({ tone: "info", icon: "bi-shield-lock", contentHtml: `<div><strong>${escapeHtml(t('pages.mail.generatedTitle'))}</strong> ${escapeHtml(t('pages.mail.generatedBody'))}</div>` })}
    <div class="row g-2">
      <div class="col-12 col-md-4"><label class="form-label small" for="mail-agent-profile">${escapeHtml(t('pages.mail.labelProfile'))}</label><select class="form-select form-select-sm" id="mail-agent-profile" data-mail-agent-profile>${profileOptions}</select><div class="form-text">${escapeHtml(profileMeta.description || '')}</div></div>
      <div class="col-12 col-md-4"><label class="form-label small" for="mail-agent-api-url">${escapeHtml(t('pages.mail.labelApiUrl'))}</label><input class="form-control form-control-sm" id="mail-agent-api-url" data-mail-agent-api-url value="${escapeHtml(setup.apiUrl || '')}" placeholder="https://tickets.example.org/api"></div>
      <div class="col-12 col-md-4"><label class="form-label small" for="mail-agent-agent-name">${escapeHtml(t('pages.mail.labelAgentName'))}</label><input class="form-control form-control-sm" id="mail-agent-agent-name" data-mail-agent-agent-name value="${escapeHtml(setup.agentName || '')}" maxlength="100"></div>
    </div>

    <div class="border rounded p-3 mt-3">
      <h3 class="h6 mb-2"><i class="bi bi-key me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.headingGateway'))}</h3>
      <div class="row g-2">
        <div class="col-12 col-md-6"><label class="form-label small" for="mail-agent-service-account">${escapeHtml(t('pages.mail.labelServiceAccount'))} <span class="text-body-secondary fw-normal">(${escapeHtml(metaLabel('roles', profileMeta.requiredRole, profileMeta.requiredRole || ''))})</span></label>${serviceAccountControl}${setup.canManageUsers ? '' : `<div class="form-text text-warning">${escapeHtml(t('pages.mail.cannotManageUsers'))}</div>`}</div>
        <div class="col-12 col-md-6"><label class="form-label small" for="mail-agent-token-name">${escapeHtml(t('pages.mail.labelTokenName'))}</label><input class="form-control form-control-sm" id="mail-agent-token-name" data-mail-agent-token-name value="${escapeHtml(setup.tokenName || '')}" maxlength="80"></div>
        <div class="col-12">
          <label class="form-label small" for="mail-agent-token">${escapeHtml(t('pages.mail.labelGatewayToken'))} <span class="text-body-secondary fw-normal">${escapeHtml(t('pages.mail.gatewayTokenOptional'))}</span></label>
          <input class="form-control form-control-sm tt-mono" id="mail-agent-token" data-mail-agent-token placeholder="${escapeHtml(t('pages.mail.placeholderGatewayToken'))}" autocomplete="off" spellcheck="false">
          <div class="form-text">${escapeHtml(t('pages.mail.tokenHelpBefore'))} <strong>${escapeHtml(metaLabel('roles', profileMeta.requiredRole, profileMeta.requiredRole || ''))}</strong> ${escapeHtml(t('pages.mail.tokenHelpMid'))} <strong>${escapeHtml(apiTokenTypeLabel(profileMeta.tokenType || ''))}</strong> (${escapeHtml(profileMeta.apiEndpoint || '')})${escapeHtml(t('pages.mail.tokenHelpAfter'))}</div>
          ${setup.canManageUsers && serviceAccounts.length ? `<button type="button" class="btn btn-outline-primary btn-sm mt-2" data-mail-agent-create-token><i class="bi bi-key me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.createTokenButton', { type: apiTokenTypeLabel(profileMeta.tokenType || '') || t('pages.mail.gatewayFallback') }))}</button>` : ''}
          <div class="small text-danger mt-2 d-none" data-mail-agent-token-error role="alert"></div>
          <div class="alert alert-warning small mt-2 d-none" data-mail-agent-token-created role="status"></div>
        </div>
      </div>
    </div>

    <div class="border rounded p-3 mt-3">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h3 class="h6 mb-0"><i class="bi bi-inboxes me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.headingMailboxes'))} <span class="text-body-secondary fw-normal">(${accounts.length})</span></h3>
        ${accounts.length ? `<label class="small text-body-secondary"><input class="form-check-input me-1" type="checkbox" checked data-mail-agent-select-all> ${escapeHtml(t('pages.mail.selectAllAccounts'))}</label>` : ''}
      </div>
      ${accounts.length ? `<div class="list-group" data-mail-agent-accounts>${accountRows}</div>` : renderAlert({ tone: "warning", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(t('pages.mail.noAccountsBefore'))} <a href="#/admin/mail">${escapeHtml(t('pages.mail.noAccountsLink'))}</a> ${escapeHtml(t('pages.mail.noAccountsAfter'))}` })}
    </div>

    <div class="border rounded p-3 mt-3">
      <h3 class="h6 mb-2"><i class="bi bi-hdd-network me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.headingTransportDefaults'))}</h3>
      <div class="form-check form-switch mb-2">
        <input class="form-check-input" type="checkbox" role="switch" id="mail-agent-include-imap" data-mail-agent-include-imap ${defaults.includeImap === false ? '' : 'checked'}>
        <label class="form-check-label small" for="mail-agent-include-imap">${escapeHtml(t('pages.mail.labelIncludeImap'))}</label>
      </div>
      <div class="row g-2">
        <div class="col-12 col-md-4"><label class="form-label small" for="mail-agent-smtp-host">${escapeHtml(t('pages.mail.labelSmtpHost'))}</label><input class="form-control form-control-sm" id="mail-agent-smtp-host" data-mail-agent-smtp-host value="${escapeHtml(defaults.smtpHost || '')}" placeholder="smtp.example.org"></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-smtp-port">${escapeHtml(t('pages.mail.labelPort'))}</label><input class="form-control form-control-sm" id="mail-agent-smtp-port" type="number" data-mail-agent-smtp-port value="${escapeHtml(String(defaults.smtpPort ?? 587))}"></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-smtp-encryption">${escapeHtml(t('pages.mail.labelEncryption'))}</label><select class="form-select form-select-sm" id="mail-agent-smtp-encryption" data-mail-agent-smtp-encryption>${['tls', 'ssl', 'none'].map((mode) => `<option value="${mode}"${(defaults.smtpEncryption || 'tls') === mode ? ' selected' : ''}>${mode.toUpperCase()}</option>`).join('')}</select></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-smtp-timeout">${escapeHtml(t('pages.mail.labelTimeout'))}</label><input class="form-control form-control-sm" id="mail-agent-smtp-timeout" type="number" min="1" data-mail-agent-smtp-timeout value="${escapeHtml(String(defaults.smtpTimeout ?? 10))}"></div>
        <div class="col-6 col-md-2 d-flex align-items-end"><div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="mail-agent-smtp-tls-verify" data-mail-agent-smtp-tls-verify ${defaults.smtpTlsVerify === false ? '' : 'checked'}><label class="form-check-label small" for="mail-agent-smtp-tls-verify">${escapeHtml(t('pages.mail.labelVerifyTls'))}</label></div></div>
        <div class="col-12"><label class="form-label small" for="mail-agent-smtp-username">${escapeHtml(t('pages.mail.labelSmtpUsername'))} <span class="text-body-secondary fw-normal">${escapeHtml(t('pages.mail.optionalDefaultsHint'))}</span></label><input class="form-control form-control-sm" id="mail-agent-smtp-username" data-mail-agent-smtp-username value="${escapeHtml(defaults.smtpUsername || '')}" placeholder="${escapeHtml(t('pages.mail.placeholderMailboxEmail'))}" autocomplete="off"></div>
      </div>
      <div class="row g-2 mt-2${defaults.includeImap === false ? ' d-none' : ''}" data-mail-agent-imap-fields>
        <div class="col-12 col-md-4"><label class="form-label small" for="mail-agent-imap-host">${escapeHtml(t('pages.mail.labelImapHost'))}</label><input class="form-control form-control-sm" id="mail-agent-imap-host" data-mail-agent-imap-host value="${escapeHtml(defaults.imapHost || '')}" placeholder="imap.example.org"></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-imap-port">${escapeHtml(t('pages.mail.labelPort'))}</label><input class="form-control form-control-sm" id="mail-agent-imap-port" type="number" data-mail-agent-imap-port value="${escapeHtml(String(defaults.imapPort ?? 993))}"></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-imap-encryption">${escapeHtml(t('pages.mail.labelEncryption'))}</label><select class="form-select form-select-sm" id="mail-agent-imap-encryption" data-mail-agent-imap-encryption>${['ssl', 'tls', 'none'].map((mode) => `<option value="${mode}"${(defaults.imapEncryption || 'ssl') === mode ? ' selected' : ''}>${mode.toUpperCase()}</option>`).join('')}</select></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-imap-folder">${escapeHtml(t('pages.mail.labelFolder'))}</label><input class="form-control form-control-sm" id="mail-agent-imap-folder" data-mail-agent-imap-folder value="${escapeHtml(defaults.imapFolder || 'INBOX')}"></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-imap-timeout">${escapeHtml(t('pages.mail.labelTimeout'))}</label><input class="form-control form-control-sm" id="mail-agent-imap-timeout" type="number" min="1" data-mail-agent-imap-timeout value="${escapeHtml(String(defaults.imapTimeout ?? 10))}"></div>
        <div class="col-12 col-md-6"><label class="form-label small" for="mail-agent-imap-username">${escapeHtml(t('pages.mail.labelImapUsername'))} <span class="text-body-secondary fw-normal">${escapeHtml(t('pages.mail.optionalDefaultsHint'))}</span></label><input class="form-control form-control-sm" id="mail-agent-imap-username" data-mail-agent-imap-username value="${escapeHtml(defaults.imapUsername || '')}" placeholder="${escapeHtml(t('pages.mail.placeholderMailboxEmail'))}" autocomplete="off"></div>
        <div class="col-6 col-md-3 d-flex align-items-end"><div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="mail-agent-imap-tls-verify" data-mail-agent-imap-tls-verify ${defaults.imapTlsVerify === false ? '' : 'checked'}><label class="form-check-label small" for="mail-agent-imap-tls-verify">${escapeHtml(t('pages.mail.labelVerifyImapTls'))}</label></div></div>
      </div>
    </div>

    <details class="border rounded p-3 mt-3">
      <summary class="fw-semibold small">${escapeHtml(t('pages.mail.advancedSettings'))}</summary>
      <div class="row g-2 mt-2">
        <div class="col-6 col-md-3"><label class="form-label small" for="mail-agent-poll-interval">${escapeHtml(t('pages.mail.labelPollInterval'))}</label><input class="form-control form-control-sm" id="mail-agent-poll-interval" type="number" min="1" data-mail-agent-poll-interval value="${escapeHtml(String(defaults.pollInterval ?? 30))}"></div>
        <div class="col-6 col-md-3"><label class="form-label small" for="mail-agent-lease-batch">${escapeHtml(t('pages.mail.labelLeaseBatch'))}</label><input class="form-control form-control-sm" id="mail-agent-lease-batch" type="number" min="1" max="100" data-mail-agent-lease-batch value="${escapeHtml(String(defaults.leaseBatch ?? 20))}"></div>
        <div class="col-6 col-md-3"><label class="form-label small" for="mail-agent-lease-seconds">${escapeHtml(t('pages.mail.labelLeaseSeconds'))}</label><input class="form-control form-control-sm" id="mail-agent-lease-seconds" type="number" min="30" max="3600" data-mail-agent-lease-seconds value="${escapeHtml(String(defaults.leaseSeconds ?? 300))}"></div>
        <div class="col-6 col-md-3"><label class="form-label small" for="mail-agent-max-attempts">${escapeHtml(t('pages.mail.labelMaxAttempts'))}</label><input class="form-control form-control-sm" id="mail-agent-max-attempts" type="number" min="1" data-mail-agent-max-attempts value="${escapeHtml(String(defaults.maxAttempts ?? 3))}"></div>
        <div class="col-6 col-md-3"><label class="form-label small" for="mail-agent-retry-delay">${escapeHtml(t('pages.mail.labelRetryDelay'))}</label><input class="form-control form-control-sm" id="mail-agent-retry-delay" type="number" min="0" data-mail-agent-retry-delay value="${escapeHtml(String(defaults.retryDelaySeconds ?? 3))}"></div>
        <div class="col-12 col-md-9"><label class="form-label small" for="mail-agent-state-file">${escapeHtml(t('pages.mail.labelStateFile'))}</label><input class="form-control form-control-sm tt-mono" id="mail-agent-state-file" data-mail-agent-state-file value="${escapeHtml(defaults.stateFile || '/var/lib/tiny-tickets-mail-agent/state.json')}"></div>
        <div class="col-12"><label class="form-label small" for="mail-agent-log-file">${escapeHtml(t('pages.mail.labelLogFile'))}</label><input class="form-control form-control-sm tt-mono" id="mail-agent-log-file" data-mail-agent-log-file value="${escapeHtml(defaults.logFile || '/var/log/tiny-tickets-mail-agent.log')}"></div>
      </div>
    </details>

    <div class="mt-3">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
        <h3 class="h6 mb-0"><i class="bi bi-filetype-json me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.headingPreview'))}</h3>
        <span class="small text-danger d-none" data-mail-agent-validation role="alert"></span>
      </div>
      <pre class="bg-body-tertiary border rounded p-2 small mb-1 tt-code-preview" data-mail-agent-preview></pre>
      <div class="form-text">${escapeHtml(t('pages.mail.previewPasswordsBefore'))} <code>&lt;FILL_SMTP_PASSWORD&gt;</code> / <code>&lt;FILL_IMAP_PASSWORD&gt;</code>${escapeHtml(t('pages.mail.previewSaveAs'))} <code>/etc/tiny-tickets/mail-agent.json</code>${escapeHtml(t('pages.mail.previewRun'))} <code>chmod 600</code>${escapeHtml(t('pages.mail.previewThenTest'))} <code>php bin/mail-agent --config /etc/tiny-tickets/mail-agent.json test</code>.</div>
    </div>
  </div>`;
}

function openMailAgentConfigModal() {
  const controller = openModal({
    title: t('pages.mail.agentModalTitle'),
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: `<div data-mail-agent-modal><div class="p-4 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.mail.loadingAgentSetup'))}</div></div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.mail.close'))}</button><button type="button" class="btn btn-outline-secondary" data-mail-agent-copy disabled><i class="bi bi-clipboard me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.copyJson'))}</button><button type="button" class="btn btn-primary" data-mail-agent-download disabled><i class="bi bi-download me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.downloadJson'))}</button>`,
  });
  const root = controller.el.querySelector('[data-mail-agent-modal]');
  const copyButton = controller.el.querySelector('[data-mail-agent-copy]');
  const downloadButton = controller.el.querySelector('[data-mail-agent-download]');
  let setup = null;

  const currentConfig = () => collectMailAgentConfig(root, setup);
  const syncPreview = () => {
    if (!setup) return;
    const { config, errors } = currentConfig();
    const preview = root.querySelector('[data-mail-agent-preview]');
    if (preview) preview.textContent = JSON.stringify(config, null, 2);
    const validation = root.querySelector('[data-mail-agent-validation]');
    if (validation) {
      validation.textContent = errors.length ? errors.join(' ') : '';
      validation.classList.toggle('d-none', errors.length === 0);
    }
    copyButton.disabled = errors.length > 0;
    downloadButton.disabled = errors.length > 0;
  };

  const load = async (profile) => {
    root.innerHTML = `<div class="p-4 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.mail.loadingAgentSetup'))}</div>`;
    copyButton.disabled = true;
    downloadButton.disabled = true;
    try {
      setup = await dataSource.getMailAgentSetup(profile);
      root.innerHTML = mailAgentSetupHtml(setup);
      syncPreview();
    } catch (error) {
      root.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(t('pages.mail.loadSetupFailed', { error: error.message || t('pages.mail.unknownError') }))}` });
    }
  };

  root.addEventListener('input', (event) => {
    if (!setup) return;
    if (event.target.matches?.('[data-mail-agent-select-all]')) {
      root.querySelectorAll('[data-mail-agent-account]').forEach((checkbox) => { checkbox.checked = event.target.checked; });
    }
    if (event.target.matches?.('[data-mail-agent-token]')) {
      const created = root.querySelector('[data-mail-agent-token-created]');
      if (created) created.classList.add('d-none');
    }
    syncPreview();
  });
  root.addEventListener('change', (event) => {
    if (!setup) return;
    if (event.target.matches?.('[data-mail-agent-select-all]')) {
      root.querySelectorAll('[data-mail-agent-account]').forEach((checkbox) => { checkbox.checked = event.target.checked; });
    }
    if (event.target.matches?.('[data-mail-agent-profile]')) {
      void load(event.target.value || 'core');
      return;
    }
    if (event.target.matches?.('[data-mail-agent-include-imap]')) {
      const fields = root.querySelector('[data-mail-agent-imap-fields]');
      if (fields) fields.classList.toggle('d-none', !event.target.checked);
    }
    syncPreview();
  });
  root.addEventListener('click', async (event) => {
    if (!setup) return;
    const copyTokenButton = event.target.closest('[data-mail-agent-copy-token]');
    if (copyTokenButton) {
      const tokenValue = root.querySelector('[data-mail-agent-token]')?.value || '';
      try {
        await navigator.clipboard?.writeText(tokenValue);
        toast(t('pages.mail.tokenCopiedToast'), { type: 'success', title: t('pages.mail.tokenTitle') });
      } catch (error) {
        toast(t('pages.mail.tokenCopyBlockedToast'), { type: 'warning', title: t('pages.mail.tokenTitle') });
      }
      return;
    }
    const createButton = event.target.closest('[data-mail-agent-create-token]');
    if (createButton) {
      const serviceAccountId = root.querySelector('[data-mail-agent-service-account]')?.value || '';
      const profileMeta = (setup.profiles || []).find((profile) => profile.id === setup.profile) || {};
      const tokenName = String(root.querySelector('[data-mail-agent-token-name]')?.value || '').trim() || setup.tokenName;
      const errorEl = root.querySelector('[data-mail-agent-token-error]');
      const createdEl = root.querySelector('[data-mail-agent-token-created]');
      const showTokenError = (message) => {
        if (!errorEl) return;
        errorEl.textContent = message || '';
        errorEl.classList.toggle('d-none', !message);
      };
      showTokenError('');
      if (!serviceAccountId) {
        showTokenError(t('pages.mail.selectServiceAccountFirst'));
        return;
      }
      createButton.disabled = true;
      try {
        const result = await dataSource.createUserToken(serviceAccountId, { name: tokenName, type: profileMeta.tokenType });
        const tokenInput = root.querySelector('[data-mail-agent-token]');
        if (tokenInput) tokenInput.value = result.token || '';
        if (createdEl) {
          createdEl.innerHTML = `<div class="fw-semibold mb-1">${escapeHtml(t('pages.mail.tokenCreatedNotice'))}</div><code class="d-block text-break user-select-all">${escapeHtml(result.token || '')}</code><button type="button" class="btn btn-sm btn-outline-dark mt-2" data-mail-agent-copy-token><i class="bi bi-clipboard me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.copyTokenButton'))}</button>`;
          createdEl.classList.remove('d-none');
        }
        toast(t('pages.mail.tokenCreatedToast'), { type: 'success', title: t('pages.mail.tokenCreatedTitle') });
        syncPreview();
      } catch (error) {
        const fields = error?.fields && typeof error.fields === 'object' ? Object.values(error.fields).filter(Boolean) : [];
        showTokenError(fields[0] || error?.message || t('pages.mail.createTokenFailed'));
      } finally {
        createButton.disabled = false;
      }
    }
  });

  copyButton.addEventListener('click', async () => {
    const { config, errors } = currentConfig();
    if (errors.length) return;
    const text = JSON.stringify(config, null, 2) + '\n';
    try {
      await navigator.clipboard?.writeText(text);
      toast(t('pages.mail.configCopiedToast'), { type: 'success', title: t('pages.mail.configTitle') });
    } catch (error) {
      toast(t('pages.mail.configCopyBlockedToast'), { type: 'warning', title: t('pages.mail.configTitle') });
    }
  });
  downloadButton.addEventListener('click', () => {
    const { config, errors } = currentConfig();
    if (errors.length) return;
    const filename = `mail-agent-${setup.profile}.json`;
    downloadMailBlob(filename, new Blob([JSON.stringify(config, null, 2) + '\n'], { type: 'application/json' }));
    toast(t('pages.mail.downloadedConfigToast', { filename }), { type: 'success', title: t('pages.mail.downloadedConfigTitle') });
  });

  controller.show();
  void load('core');
}

export async function renderMailPage(navCtx) {
  const canManage = canOperation('core_mail_account', 'manage', null, { capabilityFallback: ['core:admin.mail'] });
  const shell = renderShell({
    path: '/admin/mail',
    title: t('pages.mail.title'),
    subtitle: t('pages.mail.subtitle'),
    actionsHtml: canManage ? `<button type="button" class="btn btn-outline-secondary" data-action="agent-config"><i class="bi bi-filetype-json me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.actionAgentConfig'))}</button> <button type="button" class="btn btn-outline-secondary" data-action="import-queues"><i class="bi bi-upload me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.actionImport'))}</button> <button type="button" class="btn btn-outline-secondary" data-action="export-queues"><i class="bi bi-download me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.actionExportCsv'))}</button> <button type="button" class="btn btn-outline-secondary" data-action="export-queues-json"><i class="bi bi-filetype-json me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.actionExportJson'))}</button> <button type="button" class="btn btn-primary" data-action="add-queue"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.actionAddMailAccount'))}</button>` : '',
    contentHtml: `
      ${renderAlert({ tone: "info", icon: "bi-envelope-arrow-up", contentHtml: `<div><strong>${escapeHtml(t('pages.mail.headingMailAccounts'))}</strong> ${escapeHtml(t('pages.mail.introAfterMailAccounts'))} <code>mail-agent</code> ${escapeHtml(t('pages.mail.introAfterMailAgentCode'))} <strong>${escapeHtml(t('pages.mail.messageGatewayTerm'))}</strong> ${escapeHtml(t('pages.mail.introAfterGateway'))} <a href="#/admin/users">${escapeHtml(t('pages.mail.usersTokensLink'))}</a>${escapeHtml(t('pages.mail.introAfterUsersLink'))} <strong>${escapeHtml(t('pages.mail.actionImport'))}</strong>/<strong>${escapeHtml(t('pages.mail.actionExportCsv'))}</strong> ${escapeHtml(t('pages.mail.introBetweenExports'))} <strong>${escapeHtml(t('pages.mail.actionExportJson'))}</strong> ${escapeHtml(t('pages.mail.introAfterExports'))} <strong>${escapeHtml(t('pages.mail.actionAgentConfig'))}</strong> ${escapeHtml(t('pages.mail.introAfterAgentConfig'))} <code>mail-agent.json</code> ${escapeHtml(t('pages.mail.introEnd'))}</div>` })}
      <section class="tt-card tt-table-card mb-3" aria-labelledby="queues-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-envelope-arrow-up" aria-hidden="true"></i>${escapeHtml(t('pages.mail.headingMailAccounts'))}`, subtitleHtml: escapeHtml(t('pages.mail.accountsCardSubtitle')), headingId: "queues-title" })}
        <div class="tt-card-body tt-card-body-flush">
          <div id="mail-queues-host">${renderTableSkeleton()}</div>
        </div>
      </section>
      <section class="tt-card tt-table-card" aria-labelledby="agents-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-hdd-network" aria-hidden="true"></i>${escapeHtml(t('pages.mail.agentsCardTitle'))}`, subtitleHtml: escapeHtml(t('pages.mail.agentsCardSubtitle')), headingId: "agents-title" })}
        <div class="tt-card-body tt-card-body-flush">
          <div id="mail-agents-host">${renderTableSkeleton()}</div>
        </div>
      </section>`,
  });

  let queues = [];
  let agents = [];

  function renderQueues() {
    const host = shell.app.querySelector('#mail-queues-host');
    if (!host) return;
    host.innerHTML = `<table id="mail-queues-table" aria-label="${escapeHtml(t('pages.mail.queuesTableAria'))}"></table>`;
    initDataTable('#mail-queues-table', {
      entityLabel: t('pages.mail.queuesEntity'),
      data: queues,
      pageSize: 10,
      pagination: queues.length > 10,
      search: queues.length > 6,
      searchPlaceholder: t('pages.mail.queuesSearchPlaceholder'),
      columns: [
        { field: 'name', title: t('pages.mail.colMailAccount'), sortable: true, formatter: (v, r) => `<span class="tt-cell-main">${escapeHtml(v)} ${r.isDefault ? badge(t('pages.mail.badgeDefault'), 'primary', 'bi-star-fill') : ''}</span><span class="tt-cell-sub tt-mono">${escapeHtml(r.id)}</span>` },
        { field: 'email', title: t('pages.mail.colFromAddress'), sortable: true, cell: { renderer: 'mono' } },
        { field: 'outboundEnabled', title: t('pages.mail.colCapabilities'), sortable: false, formatter: (v, r) => `${v ? badge(t('pages.mail.badgeOutbound'), 'success', 'bi-send') : badge(t('pages.mail.badgeNoOutbound'), 'secondary', 'bi-dash')} ${r.inboundEnabled ? badge(t('pages.mail.badgeInboundCapable'), 'info', 'bi-inbox') : ''}` },
        { field: 'enabled', title: t('pages.mail.colStatus'), sortable: true, width: 120, cell: { renderer: 'booleanBadge', trueLabel: t('pages.mail.labelEnabled'), falseLabel: t('pages.mail.labelDisabled'), trueIcon: 'bi-check-circle', falseIcon: 'bi-pause-circle' } },
        {
          field: 'id', title: '', align: 'right', sortable: false, width: 90,
          formatter: (v, r) => canManage ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-queue" data-queue-id="${escapeHtml(r.id)}" title="${escapeHtml(t('pages.mail.editTitle'))}" aria-label="${escapeHtml(t('pages.mail.editAria', { name: r.name }))}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : '',
        },
      ],
    });
  }

  function renderAgents() {
    const host = shell.app.querySelector('#mail-agents-host');
    if (!host) return;
    host.innerHTML = `<table id="mail-agents-table" aria-label="${escapeHtml(t('pages.mail.agentsTableAria'))}"></table>`;
    initDataTable('#mail-agents-table', {
      entityLabel: t('pages.mail.agentsEntity'),
      data: agents,
      pageSize: 10,
      pagination: agents.length > 10,
      search: false,
      columns: [
        { field: 'agentName', title: t('pages.mail.colAgent'), sortable: true, cell: { renderer: 'mainSub', subField: 'version' } },
        { field: 'accounts', title: t('pages.mail.colAccounts'), sortable: false, formatter: (v) => Array.isArray(v) && v.length ? v.map((a) => `${renderChip({ className: "me-1 mb-1", contentHtml: `<span class="tt-mono">${escapeHtml(a)}</span>` })}`).join('') : '<span class="text-body-secondary">-</span>' },
        { field: 'lastSeenAt', title: t('pages.mail.colLastHeartbeat'), sortable: true, formatter: (v) => `<span class="tt-cell-main fw-normal">${escapeHtml(relativeTime(v, store.nowMs(), store.timezone()))}</span><span class="tt-cell-sub">${escapeHtml(formatDateTime(v, store.timezone()))}</span>` },
        { field: 'lastError', title: t('pages.mail.colLastError'), sortable: false, formatter: (v) => v ? `<span class="text-danger small">${escapeHtml(v)}</span>` : '<span class="text-body-secondary">-</span>' },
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
      shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.mail.unableLoad'));
    }
  }

  async function openCreate() {
    try {
      const created = await openFormModal({
        title: t('pages.mail.actionAddMailAccount'),
        formName: 'mail_queue',
        values: { name: '', email: '', enabled: true, isDefault: false, outboundEnabled: true, inboundEnabled: false },
        context: { isCreate: true },
        submitLabel: t('pages.mail.createSubmit'),
        busyLabel: t('pages.mail.createBusy'),
        onSubmit: async (values) => dataSource.createMailQueue(values),
      });
      if (created) {
        toast(t('pages.mail.createdToast', { name: created.name, email: created.email }), { type: 'success', title: t('pages.mail.createdTitle') });
        await load();
      }
    } catch (error) {
      toast(error.message || t('pages.mail.createFailedMessage'), { type: 'danger', title: t('pages.mail.createFailedTitle') });
    }
  }

  async function openEdit(queue) {
    try {
      const updated = await openFormModal({
        title: t('pages.mail.editModalTitle', { name: queue.name }),
        formName: 'mail_queue',
        values: { name: queue.name, email: queue.email, enabled: Boolean(queue.enabled), isDefault: Boolean(queue.isDefault), outboundEnabled: queue.outboundEnabled !== false, inboundEnabled: Boolean(queue.inboundEnabled) },
        context: { isCreate: false },
        submitLabel: t('pages.mail.saveSubmit'),
        busyLabel: t('pages.mail.saveBusy'),
        onSubmit: async (values) => dataSource.updateMailQueue(queue.id, values),
      });
      if (updated) {
        toast(t('pages.mail.updatedToast', { name: updated.name }), { type: 'success', title: t('pages.mail.updatedTitle') });
        await load();
      }
    } catch (error) {
      toast(error.message || t('pages.mail.saveFailedMessage'), { type: 'danger', title: t('pages.mail.saveFailedTitle') });
    }
  }

  async function exportQueues(button, format = 'csv') {
    if (button) button.disabled = true;
    try {
      const { blob, filename } = await dataSource.exportMailAccounts(format);
      downloadMailBlob(filename || `mail-accounts.${format}`, blob);
      toast(t('pages.mail.exportedToast', { format: String(format).toUpperCase() }), { type: 'success', title: t('pages.mail.exportReadyTitle') });
    } catch (error) {
      toast(error.message || t('pages.mail.exportFailedMessage'), { type: 'danger', title: t('pages.mail.exportFailedTitle') });
    } finally {
      if (button) button.disabled = false;
    }
  }

  function openImport() {
    const controller = openModal({
      title: t('pages.mail.importTitle'),
      size: 'modal-lg',
      bodyHtml: `<div data-mail-import-modal>
        <p class="small text-body-secondary">${escapeHtml(t('pages.mail.importDescription'))}</p>
        <div class="mb-3">
          <label class="form-label fw-semibold" for="mail-import-file">${escapeHtml(t('pages.mail.importFileLabel'))}</label>
          <input class="form-control" id="mail-import-file" type="file" accept=".csv,.json,text/csv,application/json" data-mail-import-file>
          <div class="form-text">${escapeHtml(t('pages.mail.importFileHelpBefore'))} <code>name, email, enabled, isDefault, outboundEnabled, inboundEnabled</code>${escapeHtml(t('pages.mail.importFileHelpAfter'))}</div>
        </div>
        <details class="small text-body-secondary">
          <summary class="fw-semibold">${escapeHtml(t('pages.mail.importJsonFormat'))}</summary>
          <p class="mt-2 mb-0">${escapeHtml(t('pages.mail.importJsonIntro'))} <code>{ "accounts": [ ... ] }</code> / <code>{ "items": [ ... ] }</code>${escapeHtml(t('pages.mail.importJsonMid'))}<code>/api/mail-accounts/export?format=json</code>).</p>
        </details>
        <div class="mt-3 d-none" data-mail-import-result></div>
      </div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.mail.close'))}</button>
        <button type="button" class="btn btn-primary" data-mail-import-submit><i class="bi bi-upload me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.importTitle'))}</button>`,
    });
    const fileInput = controller.el.querySelector('[data-mail-import-file]');
    const submitButton = controller.el.querySelector('[data-mail-import-submit]');
    const resultEl = controller.el.querySelector('[data-mail-import-result]');
    const showResult = (html, tone = 'info') => {
      resultEl.className = '';
      resultEl.innerHTML = renderAlert({ tone, icon: null, className: 'mt-3', contentHtml: html });
    };
    submitButton?.addEventListener('click', async () => {
      const file = fileInput?.files?.[0];
      if (!file) {
        showResult(escapeHtml(t('pages.mail.importChooseFile')), 'warning');
        fileInput?.focus();
        return;
      }
      submitButton.disabled = true;
      submitButton.innerHTML = `<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.mail.importing'))}`;
      try {
        const result = await dataSource.importMailAccounts(file);
        const total = Number(result.total || 0);
        const created = Number(result.created || 0);
        const updated = Number(result.updated || 0);
        const skipped = Number(result.skipped || 0);
        const summary = `${t(total === 1 ? 'pages.mail.importSummaryOne' : 'pages.mail.importSummaryMany', { total, created, updated })}${skipped ? t('pages.mail.importSummarySkipped', { skipped }) : ''}.`;
        const messages = Array.isArray(result.errors) ? result.errors : [];
        const errorHtml = messages.length
          ? `<ul class="mb-0 mt-2 ps-3">${messages.slice(0, 8).map((entry) => `<li>${escapeHtml(t('pages.mail.importRowError', { row: String(entry.row ?? '?'), message: String(entry.message || t('pages.mail.importInvalidRow')) }))}</li>`).join('')}</ul>${Number(result.errorCount || messages.length) > messages.length ? `<div class="mt-1">${escapeHtml(t('pages.mail.importShowingErrors', { shown: messages.length, total: String(result.errorCount || messages.length) }))}</div>` : ''}`
          : '';
        showResult(`<strong>${escapeHtml(summary)}</strong>${errorHtml}`, skipped ? 'warning' : 'success');
        toast(summary, { type: skipped ? 'warning' : 'success', title: t('pages.mail.importCompleteTitle') });
        if (created + updated > 0) {
          await load();
        }
        if (skipped === 0) {
          window.setTimeout(() => { if (controller.el?.isConnected) controller.hide(); }, 700);
        }
      } catch (error) {
        const fields = error?.fields && typeof error.fields === 'object' ? Object.values(error.fields).filter(Boolean) : [];
        showResult(escapeHtml(fields[0] || error?.message || t('pages.mail.importFailed')), 'danger');
      } finally {
        submitButton.disabled = false;
        submitButton.innerHTML = `<i class="bi bi-upload me-1" aria-hidden="true"></i>${escapeHtml(t('pages.mail.importTitle'))}`;
      }
    });
    controller.show();
  }

  shell.app.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const action = button.dataset.action;
    if (action === 'add-queue') openCreate();
    else if (action === 'agent-config') openMailAgentConfigModal();
    else if (action === 'import-queues') openImport();
    else if (action === 'export-queues') void exportQueues(button, 'csv');
    else if (action === 'export-queues-json') void exportQueues(button, 'json');
    else if (action === 'edit-queue') {
      const queue = queues.find((q) => q.id === button.dataset.queueId);
      if (queue) openEdit(queue);
    }
  });

  await load();
}
