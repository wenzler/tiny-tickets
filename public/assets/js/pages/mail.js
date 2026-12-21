/**
 * Central mail accounts, delivery-agent heartbeats and outbox delivery
 * configuration. Mail accounts are sender/mailbox identities; messages are
 * queued in the outbox and leased by delivery agents via SMTP.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { initDataTable } from '../ui/table.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { escapeHtml, badge, relativeTime, formatDateTime, toast } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { metaLabel, apiTokenTypeLabel } from '../ui/meta.js';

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
  if (!apiUrl) errors.push('Enter the API URL.');
  if (!agentName) errors.push('Enter an agent name.');
  if (!selectedAccounts.length) errors.push('Select at least one mailbox.');
  if (selectedAccounts.length && !smtp.host) errors.push('Enter the SMTP host.');
  if (selectedAccounts.length && includeImap && !imap.host) errors.push('Enter the IMAP host or turn off IMAP checks.');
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
        <span class="d-flex flex-wrap gap-1 mt-1">${account.isDefault ? badge('Default', 'primary', 'bi-star-fill') : ''}${account.inboundEnabled ? badge('Inbound capable', 'info', 'bi-inbox') : ''}</span>
      </span>
    </label>`).join('');
  const serviceAccountControl = serviceAccounts.length
    ? `<select class="form-select form-select-sm" data-mail-agent-service-account aria-label="Gateway service account">${serviceAccounts.map((account) => `<option value="${escapeHtml(account.id)}">${escapeHtml(account.name)} · ${escapeHtml(account.email)}</option>`).join('')}</select>`
    : `<div class="alert alert-warning small mb-0">No active API-only service account holds the <strong>${escapeHtml(metaLabel('roles', profileMeta.requiredRole, profileMeta.requiredRole || ''))}</strong> role. <a href="#/admin/users">Create one in Users &amp; roles</a>.</div>`;
  return `<div data-mail-agent-setup data-profile="${escapeHtml(setup.profile)}">
    <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
      <i class="bi bi-shield-lock mt-1" aria-hidden="true"></i>
      <div><strong>Generated config is built in your browser.</strong> SMTP/IMAP passwords are never sent to or stored in core; the generated file contains password placeholders to fill locally. The plaintext gateway token is shown once when created — copy or download the config before closing this modal.</div>
    </div>
    <div class="row g-2">
      <div class="col-12 col-md-4"><label class="form-label small" for="mail-agent-profile">Profile</label><select class="form-select form-select-sm" id="mail-agent-profile" data-mail-agent-profile>${profileOptions}</select><div class="form-text">${escapeHtml(profileMeta.description || '')}</div></div>
      <div class="col-12 col-md-4"><label class="form-label small" for="mail-agent-api-url">API URL</label><input class="form-control form-control-sm" id="mail-agent-api-url" data-mail-agent-api-url value="${escapeHtml(setup.apiUrl || '')}" placeholder="https://tickets.example.org/api"></div>
      <div class="col-12 col-md-4"><label class="form-label small" for="mail-agent-agent-name">Agent name</label><input class="form-control form-control-sm" id="mail-agent-agent-name" data-mail-agent-agent-name value="${escapeHtml(setup.agentName || '')}" maxlength="100"></div>
    </div>

    <div class="border rounded p-3 mt-3">
      <h3 class="h6 mb-2"><i class="bi bi-key me-1" aria-hidden="true"></i>Gateway service account &amp; token</h3>
      <div class="row g-2">
        <div class="col-12 col-md-6"><label class="form-label small" for="mail-agent-service-account">Service account <span class="text-body-secondary fw-normal">(${escapeHtml(metaLabel('roles', profileMeta.requiredRole, profileMeta.requiredRole || ''))})</span></label>${serviceAccountControl}${setup.canManageUsers ? '' : '<div class="form-text text-warning">Your role cannot manage users/tokens; ask an administrator or paste an existing token below.</div>'}</div>
        <div class="col-12 col-md-6"><label class="form-label small" for="mail-agent-token-name">Token name</label><input class="form-control form-control-sm" id="mail-agent-token-name" data-mail-agent-token-name value="${escapeHtml(setup.tokenName || '')}" maxlength="80"></div>
        <div class="col-12">
          <label class="form-label small" for="mail-agent-token">Gateway token <span class="text-body-secondary fw-normal">(leave blank to insert &lt;FILL_API_TOKEN&gt;)</span></label>
          <input class="form-control form-control-sm tt-mono" id="mail-agent-token" data-mail-agent-token placeholder="Create a token or paste an existing tt_… token" autocomplete="off" spellcheck="false">
          <div class="form-text">Required role <strong>${escapeHtml(metaLabel('roles', profileMeta.requiredRole, profileMeta.requiredRole || ''))}</strong> and token type <strong>${escapeHtml(apiTokenTypeLabel(profileMeta.tokenType || ''))}</strong> (${escapeHtml(profileMeta.apiEndpoint || '')}). The token is never stored in tenant data by this generator.</div>
          ${setup.canManageUsers && serviceAccounts.length ? `<button type="button" class="btn btn-outline-primary btn-sm mt-2" data-mail-agent-create-token><i class="bi bi-key me-1" aria-hidden="true"></i>Create ${escapeHtml(apiTokenTypeLabel(profileMeta.tokenType || '') || 'gateway')} token</button>` : ''}
          <div class="small text-danger mt-2 d-none" data-mail-agent-token-error role="alert"></div>
          <div class="alert alert-warning small mt-2 d-none" data-mail-agent-token-created role="status"></div>
        </div>
      </div>
    </div>

    <div class="border rounded p-3 mt-3">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
        <h3 class="h6 mb-0"><i class="bi bi-inboxes me-1" aria-hidden="true"></i>Mailboxes <span class="text-body-secondary fw-normal">(${accounts.length})</span></h3>
        ${accounts.length ? '<label class="small text-body-secondary"><input class="form-check-input me-1" type="checkbox" checked data-mail-agent-select-all> Select all enabled outbound accounts</label>' : ''}
      </div>
      ${accounts.length ? `<div class="list-group" data-mail-agent-accounts>${accountRows}</div>` : '<div class="alert alert-warning small mb-0">No enabled outbound mail accounts exist for this tenant. <a href="#/admin/mail">Add a mail account</a> first.</div>'}
    </div>

    <div class="border rounded p-3 mt-3">
      <h3 class="h6 mb-2"><i class="bi bi-hdd-network me-1" aria-hidden="true"></i>Transport defaults</h3>
      <div class="form-check form-switch mb-2">
        <input class="form-check-input" type="checkbox" role="switch" id="mail-agent-include-imap" data-mail-agent-include-imap ${defaults.includeImap === false ? '' : 'checked'}>
        <label class="form-check-label small" for="mail-agent-include-imap">Include IMAP bounce / DSN checks</label>
      </div>
      <div class="row g-2">
        <div class="col-12 col-md-4"><label class="form-label small" for="mail-agent-smtp-host">SMTP host</label><input class="form-control form-control-sm" id="mail-agent-smtp-host" data-mail-agent-smtp-host value="${escapeHtml(defaults.smtpHost || '')}" placeholder="smtp.example.org"></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-smtp-port">Port</label><input class="form-control form-control-sm" id="mail-agent-smtp-port" type="number" data-mail-agent-smtp-port value="${escapeHtml(String(defaults.smtpPort ?? 587))}"></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-smtp-encryption">Encryption</label><select class="form-select form-select-sm" id="mail-agent-smtp-encryption" data-mail-agent-smtp-encryption>${['tls', 'ssl', 'none'].map((mode) => `<option value="${mode}"${(defaults.smtpEncryption || 'tls') === mode ? ' selected' : ''}>${mode.toUpperCase()}</option>`).join('')}</select></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-smtp-timeout">Timeout (s)</label><input class="form-control form-control-sm" id="mail-agent-smtp-timeout" type="number" min="1" data-mail-agent-smtp-timeout value="${escapeHtml(String(defaults.smtpTimeout ?? 10))}"></div>
        <div class="col-6 col-md-2 d-flex align-items-end"><div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="mail-agent-smtp-tls-verify" data-mail-agent-smtp-tls-verify ${defaults.smtpTlsVerify === false ? '' : 'checked'}><label class="form-check-label small" for="mail-agent-smtp-tls-verify">Verify TLS</label></div></div>
        <div class="col-12"><label class="form-label small" for="mail-agent-smtp-username">SMTP username <span class="text-body-secondary fw-normal">(optional — defaults to each mailbox address)</span></label><input class="form-control form-control-sm" id="mail-agent-smtp-username" data-mail-agent-smtp-username value="${escapeHtml(defaults.smtpUsername || '')}" placeholder="Defaults to mailbox email" autocomplete="off"></div>
      </div>
      <div class="row g-2 mt-2${defaults.includeImap === false ? ' d-none' : ''}" data-mail-agent-imap-fields>
        <div class="col-12 col-md-4"><label class="form-label small" for="mail-agent-imap-host">IMAP host</label><input class="form-control form-control-sm" id="mail-agent-imap-host" data-mail-agent-imap-host value="${escapeHtml(defaults.imapHost || '')}" placeholder="imap.example.org"></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-imap-port">Port</label><input class="form-control form-control-sm" id="mail-agent-imap-port" type="number" data-mail-agent-imap-port value="${escapeHtml(String(defaults.imapPort ?? 993))}"></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-imap-encryption">Encryption</label><select class="form-select form-select-sm" id="mail-agent-imap-encryption" data-mail-agent-imap-encryption>${['ssl', 'tls', 'none'].map((mode) => `<option value="${mode}"${(defaults.imapEncryption || 'ssl') === mode ? ' selected' : ''}>${mode.toUpperCase()}</option>`).join('')}</select></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-imap-folder">Folder</label><input class="form-control form-control-sm" id="mail-agent-imap-folder" data-mail-agent-imap-folder value="${escapeHtml(defaults.imapFolder || 'INBOX')}"></div>
        <div class="col-6 col-md-2"><label class="form-label small" for="mail-agent-imap-timeout">Timeout (s)</label><input class="form-control form-control-sm" id="mail-agent-imap-timeout" type="number" min="1" data-mail-agent-imap-timeout value="${escapeHtml(String(defaults.imapTimeout ?? 10))}"></div>
        <div class="col-12 col-md-6"><label class="form-label small" for="mail-agent-imap-username">IMAP username <span class="text-body-secondary fw-normal">(optional — defaults to each mailbox address)</span></label><input class="form-control form-control-sm" id="mail-agent-imap-username" data-mail-agent-imap-username value="${escapeHtml(defaults.imapUsername || '')}" placeholder="Defaults to mailbox email" autocomplete="off"></div>
        <div class="col-6 col-md-3 d-flex align-items-end"><div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="mail-agent-imap-tls-verify" data-mail-agent-imap-tls-verify ${defaults.imapTlsVerify === false ? '' : 'checked'}><label class="form-check-label small" for="mail-agent-imap-tls-verify">Verify IMAP TLS</label></div></div>
      </div>
    </div>

    <details class="border rounded p-3 mt-3">
      <summary class="fw-semibold small">Advanced agent settings</summary>
      <div class="row g-2 mt-2">
        <div class="col-6 col-md-3"><label class="form-label small" for="mail-agent-poll-interval">Poll interval (s)</label><input class="form-control form-control-sm" id="mail-agent-poll-interval" type="number" min="1" data-mail-agent-poll-interval value="${escapeHtml(String(defaults.pollInterval ?? 30))}"></div>
        <div class="col-6 col-md-3"><label class="form-label small" for="mail-agent-lease-batch">Lease batch</label><input class="form-control form-control-sm" id="mail-agent-lease-batch" type="number" min="1" max="100" data-mail-agent-lease-batch value="${escapeHtml(String(defaults.leaseBatch ?? 20))}"></div>
        <div class="col-6 col-md-3"><label class="form-label small" for="mail-agent-lease-seconds">Lease seconds</label><input class="form-control form-control-sm" id="mail-agent-lease-seconds" type="number" min="30" max="3600" data-mail-agent-lease-seconds value="${escapeHtml(String(defaults.leaseSeconds ?? 300))}"></div>
        <div class="col-6 col-md-3"><label class="form-label small" for="mail-agent-max-attempts">Max attempts</label><input class="form-control form-control-sm" id="mail-agent-max-attempts" type="number" min="1" data-mail-agent-max-attempts value="${escapeHtml(String(defaults.maxAttempts ?? 3))}"></div>
        <div class="col-6 col-md-3"><label class="form-label small" for="mail-agent-retry-delay">Retry delay (s)</label><input class="form-control form-control-sm" id="mail-agent-retry-delay" type="number" min="0" data-mail-agent-retry-delay value="${escapeHtml(String(defaults.retryDelaySeconds ?? 3))}"></div>
        <div class="col-12 col-md-9"><label class="form-label small" for="mail-agent-state-file">State file</label><input class="form-control form-control-sm tt-mono" id="mail-agent-state-file" data-mail-agent-state-file value="${escapeHtml(defaults.stateFile || '/var/lib/tiny-tickets-mail-agent/state.json')}"></div>
        <div class="col-12"><label class="form-label small" for="mail-agent-log-file">Log file</label><input class="form-control form-control-sm tt-mono" id="mail-agent-log-file" data-mail-agent-log-file value="${escapeHtml(defaults.logFile || '/var/log/tiny-tickets-mail-agent.log')}"></div>
      </div>
    </details>

    <div class="mt-3">
      <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
        <h3 class="h6 mb-0"><i class="bi bi-filetype-json me-1" aria-hidden="true"></i>Preview</h3>
        <span class="small text-danger d-none" data-mail-agent-validation role="alert"></span>
      </div>
      <pre class="bg-body-tertiary border rounded p-2 small mb-1" style="max-height:260px;overflow:auto" data-mail-agent-preview></pre>
      <div class="form-text">Passwords are generated as <code>&lt;FILL_SMTP_PASSWORD&gt;</code> / <code>&lt;FILL_IMAP_PASSWORD&gt;</code>. Save as <code>/etc/tiny-tickets/mail-agent.json</code>, run <code>chmod 600</code>, fill the passwords, then test with <code>php bin/mail-agent --config /etc/tiny-tickets/mail-agent.json test</code>.</div>
    </div>
  </div>`;
}

function openMailAgentConfigModal() {
  const controller = openModal({
    title: 'Mail agent config',
    size: 'modal-xl',
    scrollable: true,
    bodyHtml: '<div data-mail-agent-modal><div class="p-4 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading mail agent setup…</div></div>',
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button><button type="button" class="btn btn-outline-secondary" data-mail-agent-copy disabled><i class="bi bi-clipboard me-1" aria-hidden="true"></i>Copy JSON</button><button type="button" class="btn btn-primary" data-mail-agent-download disabled><i class="bi bi-download me-1" aria-hidden="true"></i>Download JSON</button>`,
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
    root.innerHTML = '<div class="p-4 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading mail agent setup…</div>';
    copyButton.disabled = true;
    downloadButton.disabled = true;
    try {
      setup = await dataSource.getMailAgentSetup(profile);
      root.innerHTML = mailAgentSetupHtml(setup);
      syncPreview();
    } catch (error) {
      root.innerHTML = `<div class="alert alert-danger small mb-0" role="alert">Unable to load mail agent setup: ${escapeHtml(error.message || 'Unknown error')}</div>`;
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
        toast('Gateway token copied to the clipboard.', { type: 'success', title: 'Token' });
      } catch (error) {
        toast('Clipboard access was blocked. Select and copy the token manually.', { type: 'warning', title: 'Token' });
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
        showTokenError('Select a gateway service account first.');
        return;
      }
      createButton.disabled = true;
      try {
        const result = await dataSource.createUserToken(serviceAccountId, { name: tokenName, type: profileMeta.tokenType });
        const tokenInput = root.querySelector('[data-mail-agent-token]');
        if (tokenInput) tokenInput.value = result.token || '';
        if (createdEl) {
          createdEl.innerHTML = `<div class="fw-semibold mb-1">Token created — copy it now, it will not be shown again:</div><code class="d-block text-break user-select-all">${escapeHtml(result.token || '')}</code><button type="button" class="btn btn-sm btn-outline-dark mt-2" data-mail-agent-copy-token><i class="bi bi-clipboard me-1" aria-hidden="true"></i>Copy token</button>`;
          createdEl.classList.remove('d-none');
        }
        toast('Gateway token created and inserted into the config preview. Copy or download the config now.', { type: 'success', title: 'Token created' });
        syncPreview();
      } catch (error) {
        const fields = error?.fields && typeof error.fields === 'object' ? Object.values(error.fields).filter(Boolean) : [];
        showTokenError(fields[0] || error?.message || 'Unable to create the gateway token.');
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
      toast('Mail agent config copied to the clipboard.', { type: 'success', title: 'Agent config' });
    } catch (error) {
      toast('Clipboard access was blocked. Use Download JSON instead.', { type: 'warning', title: 'Agent config' });
    }
  });
  downloadButton.addEventListener('click', () => {
    const { config, errors } = currentConfig();
    if (errors.length) return;
    const filename = `mail-agent-${setup.profile}.json`;
    downloadMailBlob(filename, new Blob([JSON.stringify(config, null, 2) + '\n'], { type: 'application/json' }));
    toast(`Downloaded ${filename}. Fill in the password placeholders and keep the file private (chmod 600).`, { type: 'success', title: 'Agent config ready' });
  });

  controller.show();
  void load('core');
}

export async function renderMailPage(navCtx) {
  const canManage = store.can('core:admin.mail');
  const shell = renderShell({
    path: '/admin/mail',
    title: 'Mail accounts & delivery',
    subtitle: 'Central sender mail accounts, delivery agents and their mailbox bindings.',
    actionsHtml: canManage ? '<button type="button" class="btn btn-outline-secondary" data-action="agent-config"><i class="bi bi-filetype-json me-1" aria-hidden="true"></i>Agent config</button> <button type="button" class="btn btn-outline-secondary" data-action="import-queues"><i class="bi bi-upload me-1" aria-hidden="true"></i>Import</button> <button type="button" class="btn btn-outline-secondary" data-action="export-queues"><i class="bi bi-download me-1" aria-hidden="true"></i>Export CSV</button> <button type="button" class="btn btn-outline-secondary" data-action="export-queues-json"><i class="bi bi-filetype-json me-1" aria-hidden="true"></i>Export JSON</button> <button type="button" class="btn btn-primary" data-action="add-queue"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add mail account</button>' : '',
    contentHtml: `
      <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
        <i class="bi bi-envelope-arrow-up mt-1" aria-hidden="true"></i>
        <div><strong>Mail accounts</strong> are central sender/mailbox identities: each account has one From/mailbox address, capabilities (outbound, optionally inbound) and an enabled/default flag. They are not support queues and do not store SMTP/IMAP credentials. Core writes messages to the outbox; a CLI <code>mail-agent</code> configured with an account's mailbox credentials and a <strong>Message Gateway</strong> token leases matching outbox messages, sends them via SMTP, retries transient failures and reports sent/failed status (IMAP is used for DSN bounce checks). Configure gateway tokens under <a href="#/admin/users">Users &amp; roles → API tokens</a>. Applications choose which mail accounts to use for their notifications; Tiny Tickets support-queue bindings live under Tiny Tickets → Notification settings. Use <strong>Import</strong>/<strong>Export CSV</strong> or <strong>Export JSON</strong> for bulk onboarding or backups; imports match existing accounts by mailbox address and update them, creating new accounts otherwise. <strong>Agent config</strong> generates a ready-to-fill <code>mail-agent.json</code> for the selected gateway service account and mailboxes.</div>
      </div>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="queues-title">
        <div class="tt-card-head"><div>
          <h2 class="tt-card-title" id="queues-title"><i class="bi bi-envelope-arrow-up" aria-hidden="true"></i>Mail accounts</h2>
          <p class="tt-card-subtitle">One account = one sender/mailbox address. Outbox messages are the actual delivery queue.</p>
        </div></div>
        <div class="tt-card-body tt-card-body-flush">
          <div id="mail-queues-host"><div class="p-4"><div class="tt-skeleton mb-2"></div><div class="tt-skeleton" style="width:70%"></div></div></div>
        </div>
      </section>
      <section class="tt-card tt-table-card" aria-labelledby="agents-title">
        <div class="tt-card-head"><div>
          <h2 class="tt-card-title" id="agents-title"><i class="bi bi-hdd-network" aria-hidden="true"></i>Delivery agents &amp; heartbeats</h2>
          <p class="tt-card-subtitle">Last contact and accounts reported by mail agents using this tenant’s gateway tokens. Run one agent per mailbox to avoid lease races.</p>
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
        { field: 'name', title: 'Mail account', sortable: true, formatter: (v, r) => `<span class="tt-cell-main">${escapeHtml(v)} ${r.isDefault ? badge('Default', 'primary', 'bi-star-fill') : ''}</span><span class="tt-cell-sub tt-mono">${escapeHtml(r.id)}</span>` },
        { field: 'email', title: 'From / mailbox address', sortable: true, formatter: (v) => `<span class="tt-mono">${escapeHtml(v)}</span>` },
        { field: 'outboundEnabled', title: 'Capabilities', sortable: false, formatter: (v, r) => `${v ? badge('Outbound', 'success', 'bi-send') : badge('No outbound', 'secondary', 'bi-dash')} ${r.inboundEnabled ? badge('Inbound capable', 'info', 'bi-inbox') : ''}` },
        { field: 'enabled', title: 'Status', sortable: true, width: 120, formatter: (v) => v ? badge('Enabled', 'success', 'bi-check-circle') : badge('Disabled', 'secondary', 'bi-pause-circle') },
        {
          field: 'id', title: '', align: 'right', sortable: false, width: 90,
          formatter: (v, r) => canManage ? `<button type="button" class="btn btn-sm btn-outline-secondary tt-icon-btn" data-action="edit-queue" data-queue-id="${escapeHtml(r.id)}" title="Edit mail account" aria-label="Edit ${escapeHtml(r.name)}"><i class="bi bi-pencil" aria-hidden="true"></i></button>` : '',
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
      shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load mail accounts');
    }
  }

  async function openCreate() {
    try {
      const created = await openFormModal({
        title: 'Add mail account',
        formName: 'mail_queue',
        values: { name: '', email: '', enabled: true, isDefault: false, outboundEnabled: true, inboundEnabled: false },
        context: { isCreate: true },
        submitLabel: 'Create mail account',
        busyLabel: 'Creating mail account…',
        onSubmit: async (values) => dataSource.createMailQueue(values),
      });
      if (created) {
        toast(`Mail account “${created.name}” was created for ${created.email}.`, { type: 'success', title: 'Mail account created' });
        await load();
      }
    } catch (error) {
      toast(error.message || 'Unable to create the mail account.', { type: 'danger', title: 'Create failed' });
    }
  }

  async function openEdit(queue) {
    try {
      const updated = await openFormModal({
        title: `Edit ${queue.name}`,
        formName: 'mail_queue',
        values: { name: queue.name, email: queue.email, enabled: Boolean(queue.enabled), isDefault: Boolean(queue.isDefault), outboundEnabled: queue.outboundEnabled !== false, inboundEnabled: Boolean(queue.inboundEnabled) },
        context: { isCreate: false },
        submitLabel: 'Save mail account',
        busyLabel: 'Saving mail account…',
        onSubmit: async (values) => dataSource.updateMailQueue(queue.id, values),
      });
      if (updated) {
        toast(`Mail account “${updated.name}” was updated.`, { type: 'success', title: 'Mail account saved' });
        await load();
      }
    } catch (error) {
      toast(error.message || 'Unable to update the mail account.', { type: 'danger', title: 'Save failed' });
    }
  }

  async function exportQueues(button, format = 'csv') {
    if (button) button.disabled = true;
    try {
      const { blob, filename } = await dataSource.exportMailAccounts(format);
      downloadMailBlob(filename || `mail-accounts.${format}`, blob);
      toast(`Mail accounts exported as ${String(format).toUpperCase()}.`, { type: 'success', title: 'Export ready' });
    } catch (error) {
      toast(error.message || 'Unable to export mail accounts.', { type: 'danger', title: 'Export failed' });
    } finally {
      if (button) button.disabled = false;
    }
  }

  function openImport() {
    const controller = openModal({
      title: 'Import mail accounts',
      size: 'modal-lg',
      bodyHtml: `<div data-mail-import-modal>
        <p class="small text-body-secondary">Upload a CSV or JSON file of mail accounts. Rows with an existing mailbox address update that account (name and capability flags); new addresses create accounts. SMTP/IMAP credentials are never part of mail account import/export — they stay in the mail-agent configuration.</p>
        <div class="mb-3">
          <label class="form-label fw-semibold" for="mail-import-file">Accounts file</label>
          <input class="form-control" id="mail-import-file" type="file" accept=".csv,.json,text/csv,application/json" data-mail-import-file>
          <div class="form-text">Maximum 2 MB / 1000 accounts. CSV columns: <code>name, email, enabled, isDefault, outboundEnabled, inboundEnabled</code>. Booleans accept true/false, yes/no or 1/0.</div>
        </div>
        <details class="small text-body-secondary">
          <summary class="fw-semibold">JSON format</summary>
          <p class="mt-2 mb-0">An array of account objects, or <code>{ "accounts": [ ... ] }</code> / <code>{ "items": [ ... ] }</code>, with the same field names. Export CSV gives you a ready template; JSON export is also available via the API (<code>/api/mail-accounts/export?format=json</code>).</p>
        </details>
        <div class="mt-3 d-none" data-mail-import-result></div>
      </div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
        <button type="button" class="btn btn-primary" data-mail-import-submit><i class="bi bi-upload me-1" aria-hidden="true"></i>Import mail accounts</button>`,
    });
    const fileInput = controller.el.querySelector('[data-mail-import-file]');
    const submitButton = controller.el.querySelector('[data-mail-import-submit]');
    const resultEl = controller.el.querySelector('[data-mail-import-result]');
    const showResult = (html, tone = 'info') => {
      resultEl.className = `mt-3 alert alert-${tone} small`;
      resultEl.innerHTML = html;
    };
    submitButton?.addEventListener('click', async () => {
      const file = fileInput?.files?.[0];
      if (!file) {
        showResult('Choose a CSV or JSON file first.', 'warning');
        fileInput?.focus();
        return;
      }
      submitButton.disabled = true;
      submitButton.innerHTML = '<span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Importing…';
      try {
        const result = await dataSource.importMailAccounts(file);
        const summary = `Processed ${Number(result.total || 0)} row${Number(result.total || 0) === 1 ? '' : 's'}: ${Number(result.created || 0)} created, ${Number(result.updated || 0)} updated${Number(result.skipped || 0) ? `, ${Number(result.skipped || 0)} skipped` : ''}.`;
        const messages = Array.isArray(result.errors) ? result.errors : [];
        const errorHtml = messages.length
          ? `<ul class="mb-0 mt-2 ps-3">${messages.slice(0, 8).map((entry) => `<li>Row ${escapeHtml(String(entry.row ?? '?'))}: ${escapeHtml(String(entry.message || 'Invalid mail account'))}</li>`).join('')}</ul>${Number(result.errorCount || messages.length) > messages.length ? `<div class="mt-1">Showing first ${messages.length} of ${escapeHtml(String(result.errorCount || messages.length))} errors.</div>` : ''}`
          : '';
        showResult(`<strong>${escapeHtml(summary)}</strong>${errorHtml}`, Number(result.skipped || 0) ? 'warning' : 'success');
        toast(summary, { type: Number(result.skipped || 0) ? 'warning' : 'success', title: 'Import complete' });
        if (Number(result.created || 0) + Number(result.updated || 0) > 0) {
          await load();
        }
        if (Number(result.skipped || 0) === 0) {
          window.setTimeout(() => { if (controller.el?.isConnected) controller.hide(); }, 700);
        }
      } catch (error) {
        const fields = error?.fields && typeof error.fields === 'object' ? Object.values(error.fields).filter(Boolean) : [];
        showResult(escapeHtml(fields[0] || error?.message || 'Unable to import mail accounts.'), 'danger');
      } finally {
        submitButton.disabled = false;
        submitButton.innerHTML = '<i class="bi bi-upload me-1" aria-hidden="true"></i>Import mail accounts';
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
