/**
 * Setup hub (sprocket app in the application rail): shared authentication
 * handler summary with directory configuration/backend switching, app/plugin
 * manifest configuration and the signed-in user's main-app selection. Admin
 * actions are gated by server-provided permissions.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { pageErrorHtml } from '../ui/page-error.js';

const SECTIONS = {
  '/platform': {
    heading: 'Platform setup', subtitle: 'Shared shell, authentication handler, app manifests and main-app defaults.',
  },
  '/platform/auth': {
    heading: 'Authentication handler', subtitle: 'Identity layer shared by the shell and all workspace frontends.',
  },
  '/platform/apps': {
    heading: 'Apps & plugins', subtitle: 'Manifest catalogue and workspace plugin configuration for this tenant.',
  },
  '/platform/main-app': {
    heading: 'Main app', subtitle: 'Choose the workspace opened by default after sign-in.',
  },
};

function authSummaryHtml(overview) {
  const auth = overview.auth || {};
  const directory = auth.directory;
  const details = directory && auth.canViewDirectoryDetails
    ? `<dl class="tt-info-list mt-3">
        <div class="tt-info-row"><dt>Directory configured</dt><dd>${directory.enabled ? badge('Enabled', 'success', 'bi-check2-circle') : badge('Disabled', 'secondary', 'bi-slash-circle')}</dd></div>
        <div class="tt-info-row"><dt>Host</dt><dd>${escapeHtml(directory.host || '—')}${directory.port ? `:${escapeHtml(String(directory.port))}` : ''}</dd></div>
        <div class="tt-info-row"><dt>Encryption</dt><dd>${escapeHtml(String(directory.encryption || '—'))}</dd></div>
        <div class="tt-info-row"><dt>Base DN</dt><dd class="tt-mono small">${escapeHtml(directory.baseDn || '—')}</dd></div>
        <div class="tt-info-row"><dt>Group → role mappings</dt><dd>${escapeHtml(String(directory.roleMappingsCount ?? 0))}</dd></div>
        <div class="tt-info-row"><dt>Updated</dt><dd>${escapeHtml(String(directory.updatedAt || '').slice(0, 16).replace('T', ' '))} UTC</dd></div>
      </dl>`
    : '';
  const canManage = Boolean(overview.permissions?.canManageDirectory);
  const configured = Boolean(directory);
  const handler = auth.handler || 'local';
  let controls = '';
  if (canManage) {
    controls = `<div class="d-flex flex-wrap gap-2 mt-3" data-auth-actions>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-platform-action="configure-directory"><i class="bi bi-sliders me-1" aria-hidden="true"></i>${configured ? 'Edit directory connection' : 'Configure directory'}</button>
        ${configured ? '<button type="button" class="btn btn-outline-secondary btn-sm" data-platform-action="test-directory"><i class="bi bi-plug me-1" aria-hidden="true"></i>Test connection</button>' : ''}
        ${handler === 'ldap'
          ? '<button type="button" class="btn btn-outline-secondary btn-sm" data-platform-action="switch-backend-local"><i class="bi bi-person-lock me-1" aria-hidden="true"></i>Switch to local sign-in</button>'
          : `<button type="button" class="btn btn-primary btn-sm" data-platform-action="switch-backend" data-backend="ldap"${configured ? '' : ' disabled'}><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Switch to LDAP / AD sign-in</button>`}
      </div>
      ${handler !== 'ldap' && !configured ? '<p class="small text-body-secondary mt-2 mb-0">Configure and save the LDAP / Active Directory connection before switching this tenant to directory sign-in.</p>' : ''}
      ${handler === 'ldap' ? '<p class="small text-body-secondary mt-2 mb-0">Switching to local accounts disables the directory connection and converts one active tenant administrator to a local password account so the workspace is not locked out.</p>' : ''}
      <div class="mt-3" data-directory-test-result aria-live="polite"></div>`;
  } else {
    controls = `<div class="d-flex flex-wrap gap-2 mt-3">
        ${overview.permissions?.canManagePlugins ? '<a class="btn btn-outline-secondary btn-sm" href="#/admin/users"><i class="bi bi-people me-1" aria-hidden="true"></i>Users &amp; roles</a>' : ''}
        <a class="btn btn-outline-secondary btn-sm" href="#/admin/tenants"><i class="bi bi-buildings me-1" aria-hidden="true"></i>Workspace &amp; directory</a>
      </div>`;
  }
  return `<div class="d-flex flex-wrap align-items-center gap-2 mb-2">
      ${badge(auth.handlerLabel || 'Local accounts', auth.handler === 'ldap' ? 'info' : 'secondary', auth.handler === 'ldap' ? 'bi-shield-lock' : 'bi-person-lock')}
      <span class="tt-chip"><i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(overview.tenant?.name || '')}</span>
    </div>
    <p class="small text-body-secondary">The shell validates the signed-in identity and tenant context before any app or plugin page is rendered. Browser sessions use a session cookie and CSRF token; machine clients use bearer API tokens.</p>
    <dl class="tt-info-list">
      <div class="tt-info-row"><dt>Active handler</dt><dd>${escapeHtml(auth.handlerLabel || 'Local accounts')}</dd></div>
      <div class="tt-info-row"><dt>Browser session</dt><dd>${escapeHtml(auth.session || '')}</dd></div>
      <div class="tt-info-row"><dt>API authentication</dt><dd>${escapeHtml(auth.apiTokens || '')}</dd></div>
      <div class="tt-info-row"><dt>Available handlers</dt><dd>${(auth.availableHandlers || []).map((h) => `<span class="tt-chip me-1">${escapeHtml(h.label)}</span>`).join('')}</dd></div>
    </dl>
    ${details}
    ${controls}`;
}

function manifestHtml(app) {
  const manifest = app.manifest || {};
  const scopes = Array.isArray(manifest.exposedScopes) ? manifest.exposedScopes : [];
  const grants = Array.isArray(manifest.requestedGrants) ? manifest.requestedGrants : [];
  return `<div class="d-flex flex-wrap gap-2 align-items-center mb-2">
      <span class="tt-chip"><i class="bi bi-code-slash" aria-hidden="true"></i>manifest v${escapeHtml(String(manifest.manifestVersion ?? 1))}</span>
      <span class="tt-chip"><i class="bi bi-braces" aria-hidden="true"></i>API ${escapeHtml(String(manifest.apiVersion || 'v1'))}</span>
      ${manifest.authModel ? `<span class="tt-chip"><i class="bi bi-shield-check" aria-hidden="true"></i>${escapeHtml(String(manifest.authModel))}</span>` : ''}
      ${manifest.runtime ? `<span class="tt-chip"><i class="bi bi-box" aria-hidden="true"></i>${escapeHtml(String(manifest.runtime))}</span>` : ''}
    </div>
    ${scopes.length ? `<div class="small text-body-secondary mt-2"><strong>Exposed API scopes:</strong> ${scopes.map((s) => `<span class="tt-chip me-1">${escapeHtml(s)}</span>`).join('')}</div>` : ''}
    ${grants.length ? `<div class="small text-body-secondary mt-2"><strong>Requested cross-app grants:</strong> ${grants.map((g) => `<span class="tt-chip me-1">${escapeHtml(String(g.app || ''))} · ${escapeHtml((g.scopes || []).join(', '))}</span>`).join('')}</div>` : ''}`;
}

function appsCardsHtml(overview) {
  return `<div class="tt-plugin-grid">${(overview.apps || []).map((app) => {
    const enabled = Boolean(app.enabled);
    const statusBadge = enabled ? badge('Enabled', 'success', 'bi-check2-circle') : badge('Disabled', 'secondary', 'bi-slash-circle');
    const builtInBadge = app.builtIn ? badge('Built-in app', 'primary', 'bi-box-seam') : '';
    let toggle = '';
    if (app.canToggle) {
      toggle = `<button type="button" class="btn btn-sm ${enabled ? 'btn-outline-danger' : 'btn-primary'}" data-platform-action="toggle-plugin" data-plugin-id="${escapeHtml(app.id)}" data-enabled="${enabled ? '1' : '0'}"><i class="bi ${enabled ? 'bi-slash-circle' : 'bi-check2-circle'} me-1" aria-hidden="true"></i>${enabled ? 'Disable' : 'Enable'}</button>`;
    }
    const open = enabled ? `<a class="btn btn-sm btn-outline-secondary" href="#${escapeHtml(app.entryRoute)}"><i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Open</a>` : '';
    return `<div class="tt-plugin-card" data-plugin-id="${escapeHtml(app.id)}" data-app-kind="${escapeHtml(app.kind)}">
      <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1"><strong><i class="bi ${escapeHtml(app.railIcon || 'bi-puzzle')} me-1" aria-hidden="true"></i>${escapeHtml(app.brand || app.label)}</strong>${statusBadge}${builtInBadge}<span class="tt-chip">v${escapeHtml(app.version || '1.0.0')}</span></div>
          <p class="small text-body-secondary mb-1">${escapeHtml(app.description || '')}</p>
          <div class="small text-body-secondary"><span class="tt-mono">${escapeHtml(app.id)}</span> · ${escapeHtml(app.kind)} · entry <span class="tt-mono">${escapeHtml(app.entryRoute)}</span></div>
        </div>
        <div class="d-flex flex-wrap gap-1">${open}${toggle}</div>
      </div>
      ${manifestHtml(app)}
    </div>`;
  }).join('')}</div>`;
}

function mainAppCardsHtml(overview, editable = true) {
  const main = overview.mainApp || {};
  const options = main.options || [];
  if (!options.length) {
    return `<div class="alert alert-info small" role="note"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>No apps are enabled for this workspace. Open <a href="#/platform/apps">Apps &amp; plugins</a> to enable Tiny Tickets or another app; until then the shell falls back to Setup after sign-in.</div>
      <a class="btn btn-outline-secondary" href="#/platform/apps"><i class="bi bi-puzzle me-1" aria-hidden="true"></i>Apps &amp; plugins</a>`;
  }
  return `<div class="d-grid gap-2" data-platform-main-app-options>${options.map((option) => `<label class="tt-rule-test-result d-flex align-items-start gap-3" style="cursor:${editable ? 'pointer' : 'default'};">
      <input class="form-check-input mt-1" type="radio" name="platform-main-app" value="${escapeHtml(option.id)}"${option.id === main.current ? ' checked' : ''}${editable ? '' : ' disabled'}>
      <span class="min-w-0">
        <span class="d-flex flex-wrap align-items-center gap-2"><strong><i class="bi ${escapeHtml(option.railIcon || 'bi-window')} me-1" aria-hidden="true"></i>${escapeHtml(option.label)}</strong>${option.id === main.current ? badge('Current main app', 'success', 'bi-check2-circle') : ''}<span class="tt-chip">${escapeHtml(option.kind)}</span>${option.builtIn ? '<span class="tt-chip">Built-in</span>' : ''}</span>
        <span class="small text-body-secondary d-block mt-1">${escapeHtml(option.description || '')}</span>
        <span class="small text-body-secondary d-block mt-1">Entry route: <span class="tt-mono">${escapeHtml(option.entryRoute)}</span></span>
      </span>
    </label>`).join('')}</div>
    <div class="d-flex flex-wrap gap-2 mt-3">
      ${editable ? '<button type="button" class="btn btn-primary" data-platform-action="save-main-app"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Save main app</button>' : ''}
      <a class="btn btn-outline-secondary" href="#${escapeHtml(main.entryRoute || '/platform')}"><i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Open ${escapeHtml(main.label || 'Setup')}</a>
    </div>`;
}

function sharedAdminHtml(overview) {
  const items = Array.isArray(overview.sharedAdmin) ? overview.sharedAdmin : [];
  if (!items.length) return '';
  return `<div class="col-12"><section class="tt-card" aria-labelledby="platform-shared-admin-title"><div class="tt-card-head"><div><h2 class="tt-card-title" id="platform-shared-admin-title"><i class="bi bi-people" aria-hidden="true"></i>Shared administration &amp; mail</h2><p class="tt-card-subtitle">Kernel-owned users, groups, workspace/directory settings, central mail queues and the email outbox remain available even when Tiny Tickets is disabled.</p></div></div><div class="tt-card-body pt-1"><div class="tt-plugin-grid">${items.map((entry) => `<a class="tt-rule-test-result text-decoration-none d-block" href="#${escapeHtml(entry.href || '/platform')}"><strong><i class="bi ${escapeHtml(entry.icon || 'bi-box-arrow-up-right')} me-1" aria-hidden="true"></i>${escapeHtml(entry.label || entry.id)}</strong><span class="small text-body-secondary d-block mt-1">${escapeHtml(entry.description || '')}</span></a>`).join('')}</div></div></section></div>`;
}

function overviewHtml(overview) {
  const auth = overview.auth || {};
  const main = overview.mainApp || {};
  const storage = overview.storage || {};
  const enabled = (overview.apps || []).filter((a) => a.enabled);
  return `<div class="row g-3">
    <div class="col-lg-6"><section class="tt-card h-100"><div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi bi-shield-lock" aria-hidden="true"></i>Authentication handler</h2><p class="tt-card-subtitle">Shared sign-in and session validation for the shell and apps.</p></div>${badge(auth.handlerLabel || 'Local accounts', auth.handler === 'ldap' ? 'info' : 'secondary', 'bi-person-lock')}</div><div class="tt-card-body pt-1"><p class="small text-body-secondary">${escapeHtml(auth.handler === 'ldap' ? 'Users authenticate against this tenant’s LDAP / Active Directory connection; tenant administrators and users are directory-sourced.' : 'Users authenticate with local accounts stored as password hashes; bearer API tokens are available for machine clients.')}</p><a class="btn btn-sm btn-outline-secondary" href="#/platform/auth">Authentication details</a></div></section></div>
    <div class="col-lg-6"><section class="tt-card h-100"><div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi bi-puzzle" aria-hidden="true"></i>Apps &amp; plugins</h2><p class="tt-card-subtitle">Manifest catalogue and workspace enablement for this tenant.</p></div><span class="tt-chip"><i class="bi bi-grid" aria-hidden="true"></i>${escapeHtml(String(enabled.length))} enabled</span></div><div class="tt-card-body pt-1"><div class="d-flex flex-wrap gap-2 mb-3">${enabled.map((app) => `<span class="tt-chip"><i class="bi ${escapeHtml(app.railIcon || 'bi-puzzle')}" aria-hidden="true"></i>${escapeHtml(app.label)}</span>`).join('')}</div><a class="btn btn-sm btn-outline-secondary" href="#/platform/apps">Configure apps</a></div></section></div>
    <div class="col-lg-6"><section class="tt-card h-100"><div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi bi-window-stack" aria-hidden="true"></i>Main app</h2><p class="tt-card-subtitle">Default workspace opened after sign-in for your user.</p></div></div><div class="tt-card-body pt-1"><p class="mb-2"><strong>${escapeHtml(main.label || 'Tiny Tickets')}</strong> <span class="tt-mono small text-body-secondary">${escapeHtml(main.entryRoute || '/dashboard')}</span></p><div class="d-flex flex-wrap gap-2"><a class="btn btn-sm btn-outline-secondary" href="#/platform/main-app">Change main app</a><a class="btn btn-sm btn-outline-secondary" href="#${escapeHtml(main.entryRoute || '/dashboard')}"><i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>Open</a></div></div></section></div>
    ${sharedAdminHtml(overview)}
    <div class="col-lg-6"><section class="tt-card h-100"><div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi bi-database-lock" aria-hidden="true"></i>Storage &amp; API boundary</h2><p class="tt-card-subtitle">Backend capability and transport choices are hidden from app views.</p></div></div><div class="tt-card-body pt-1"><dl class="tt-info-list"><div class="tt-info-row"><dt>Storage driver</dt><dd><span class="tt-chip">${escapeHtml(String(storage.driver || 'json'))}</span></dd></div><div class="tt-info-row"><dt>Transactions</dt><dd>${storage.transactions ? 'Supported' : 'Not supported'}</dd></div><div class="tt-info-row"><dt>Concurrent writers</dt><dd>${storage.multiWriter ? 'Supported' : 'Single writer'}</dd></div><div class="tt-info-row"><dt>Tenant isolation</dt><dd>${storage.tenantScopedTree ? 'Tenant data tree' : 'Tenant-keyed relational tables'}</dd></div></dl><p class="small text-body-secondary mb-0">All apps and plugins use the same JSON API envelope and identity context.</p></div></section></div>
  </div>`;
}

const DIRECTORY_DEFAULTS = {
  enabled: true, host: '', port: 389, encryption: 'starttls', tlsVerify: true, baseDn: '', bindDn: '', bindPassword: '',
  userFilter: '(|(mail={login})(userPrincipalName={login})(uid={login})(sAMAccountName={login}))',
  nameAttribute: 'displayName', emailAttribute: 'mail', idAttribute: 'entryUUID',
  titleAttribute: 'title', phoneAttribute: 'telephoneNumber', locationAttribute: 'physicalDeliveryOfficeName',
  autoProvision: true, defaultRole: 'service_requester', organisationName: '', organisationAttribute: 'company', groupAttribute: 'memberOf',
};

function directoryFormValues(current) {
  if (!current) return { ...DIRECTORY_DEFAULTS };
  const values = { ...DIRECTORY_DEFAULTS };
  for (const key of Object.keys(DIRECTORY_DEFAULTS)) {
    if (current[key] !== undefined && current[key] !== null) values[key] = current[key];
  }
  values.bindPassword = '';
  values.enabled = Boolean(current.enabled);
  values.tlsVerify = current.tlsVerify !== false;
  values.autoProvision = current.autoProvision !== false;
  values.roleMappings = Array.isArray(current.roleMappings) ? current.roleMappings : [];
  return values;
}

export async function renderPlatformPage(navCtx) {
  const path = navCtx.path || '/platform';
  const meta = SECTIONS[path] || SECTIONS['/platform'];
  const section = path.replace('/platform', '') || '/';
  let overview;
  try {
    overview = await dataSource.getPlatformOverview();
  } catch (error) {
    if (navCtx.isCurrent()) renderShell({ path, title: meta.heading, subtitle: meta.subtitle, contentHtml: pageErrorHtml(error, 'Unable to load platform setup') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const shell = renderShell({
    path,
    title: meta.heading,
    subtitle: meta.subtitle,
    actionsHtml: '<a class="btn btn-outline-secondary" href="#/platform"><i class="bi bi-grid" aria-hidden="true"></i>Setup overview</a>',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading setup…</div></div>`,
  });

  function render() {
    if (!navCtx.isCurrent()) return;
    let html;
    if (section === '/auth') {
      html = `<section class="tt-card" aria-labelledby="platform-auth-title"><div class="tt-card-head"><div><h2 class="tt-card-title" id="platform-auth-title"><i class="bi bi-shield-lock" aria-hidden="true"></i>Authentication handler</h2><p class="tt-card-subtitle">The shell authenticates users and plugins share the resulting user and tenant context.</p></div></div><div class="tt-card-body pt-1">${authSummaryHtml(overview)}</div></section>`;
    } else if (section === '/apps') {
      const canManage = Boolean(overview.permissions?.canManagePlugins);
      html = `${canManage ? '' : '<div class="alert alert-info small" role="note"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Only master administrators or tenant administrators can enable or disable workspace plugins.</div>'}${appsCardsHtml(overview)}`;
    } else if (section === '/main-app') {
      html = `<section class="tt-card" aria-labelledby="platform-main-app-title"><div class="tt-card-head"><div><h2 class="tt-card-title" id="platform-main-app-title"><i class="bi bi-window-stack" aria-hidden="true"></i>Default app after sign-in</h2><p class="tt-card-subtitle">This preference applies to your user in ${escapeHtml(overview.tenant?.name || 'this tenant')}. Disabled apps are not selectable.</p></div></div><div class="tt-card-body pt-1" data-platform-main-app-form>${mainAppCardsHtml(overview, true)}</div></section>`;
    } else {
      html = overviewHtml(overview);
    }
    shell.contentEl.innerHTML = html;
  }
  render();

  async function reloadOverview() {
    overview = await dataSource.getPlatformOverview();
    const context = await dataSource.getContext();
    store.applyContext(context);
    render();
  }

  async function openDirectoryConfig() {
    if (!overview.permissions?.canManageDirectory) return;
    let current;
    try {
      current = await dataSource.getTenantDirectory(overview.tenant.id);
    } catch (error) {
      toast(error.message || 'Unable to load directory settings.', { type: 'danger', title: 'Directory unavailable' });
      return;
    }
    try {
      const saved = await openFormModal({
        title: `LDAP / Active Directory — ${overview.tenant.name}`,
        formName: 'directory',
        size: 'modal-xl',
        values: directoryFormValues(current),
        context: { isCreate: !current },
        submitLabel: 'Save directory connection',
        busyLabel: 'Saving directory…',
        onSubmit: async (payload) => dataSource.saveTenantDirectory(overview.tenant.id, payload),
      });
      if (saved) {
        toast(`Directory settings for ${overview.tenant.name} were saved.`, { type: 'success', title: 'Directory saved' });
        await reloadOverview();
      }
    } catch (error) {
      toast(Object.values(error?.fields || {})[0] || error.message || 'Unable to save directory settings.', { type: 'danger', title: 'Directory failed' });
    }
  }

  async function testDirectory(button) {
    const resultEl = shell.contentEl.querySelector('[data-directory-test-result]');
    if (!resultEl) return;
    button.disabled = true;
    resultEl.innerHTML = '<div class="small text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Testing directory connection…</div>';
    try {
      const result = await dataSource.testTenantDirectory(overview.tenant.id);
      const ok = Boolean(result?.ok);
      resultEl.innerHTML = `<div class="alert alert-${ok ? 'success' : 'danger'} small mb-0" role="${ok ? 'status' : 'alert'}"><i class="bi ${ok ? 'bi-check2-circle' : 'bi-exclamation-triangle'} me-1" aria-hidden="true"></i>${escapeHtml(result?.message || (ok ? 'Connection successful.' : 'Connection failed.'))}</div>`;
    } catch (error) {
      const fields = error?.fields || {};
      resultEl.innerHTML = `<div class="alert alert-danger small mb-0" role="alert"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>${escapeHtml(Object.values(fields)[0] || error.message || 'Directory test failed.')}</div>`;
    } finally {
      button.disabled = false;
    }
  }

  async function openSwitchLocalModal() {
    let users = [];
    try {
      users = (await dataSource.listUsers()).rows || [];
    } catch (error) {
      toast(error.message || 'Unable to load tenant administrators.', { type: 'danger', title: 'Cannot switch backend' });
      return;
    }
    const candidates = users.filter((user) => user.active && !user.apiOnly && user.accountType !== 'service'
      && Array.isArray(user.roles) && user.roles.includes('tenant_administrator'));
    const options = candidates.map((user) => `<option value="${escapeHtml(user.email)}">${escapeHtml(user.name)} · ${escapeHtml(user.email)}</option>`).join('');
    const modal = openModal({
      title: `Switch to local sign-in — ${overview.tenant.name}`,
      size: 'modal-lg',
      bodyHtml: `<div class="alert alert-warning small d-flex gap-2 align-items-start" role="note">
          <i class="bi bi-exclamation-triangle mt-1" aria-hidden="true"></i>
          <div>Switching to local accounts disables this tenant’s LDAP / Active Directory connection and converts the selected tenant administrator to a local password account. Other directory-sourced accounts will no longer be able to sign in until an administrator re-provisions them as local accounts.</div>
        </div>
        <div class="alert alert-danger small d-none" data-switch-local-error role="alert"></div>
        ${candidates.length ? '' : '<div class="alert alert-info small" role="note"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>No active tenant administrator accounts were found. Add or restore one from the directory before switching to local accounts.</div>'}
        <div class="mb-3"><label class="form-label fw-semibold" for="auth-local-admin">Tenant administrator keeping local access</label>
          <select class="form-select" id="auth-local-admin"${candidates.length ? '' : ' disabled'}>${options || '<option value="">No active tenant administrator</option>'}</select>
        </div>
        <div class="mb-3"><label class="form-label fw-semibold" for="auth-local-password">New local password</label>
          <input class="form-control" type="password" id="auth-local-password" autocomplete="new-password" placeholder="At least 12 characters">
          <div class="form-text">This password replaces the directory login for the selected tenant administrator only.</div>
        </div>
        <div class="mb-2"><label class="form-label fw-semibold" for="auth-local-password-confirm">Confirm new local password</label>
          <input class="form-control" type="password" id="auth-local-password-confirm" autocomplete="new-password">
        </div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-switch-local-save${candidates.length ? '' : ' disabled'}><i class="bi bi-person-lock me-1" aria-hidden="true"></i>Switch to local sign-in</button>`,
    });
    modal.el.querySelector('[data-switch-local-save]').addEventListener('click', async (event) => {
      const button = event.currentTarget;
      const errorEl = modal.el.querySelector('[data-switch-local-error]');
      errorEl.classList.add('d-none');
      const adminEmail = modal.el.querySelector('#auth-local-admin').value;
      const adminPassword = modal.el.querySelector('#auth-local-password').value;
      const confirmPassword = modal.el.querySelector('#auth-local-password-confirm').value;
      if (adminPassword !== confirmPassword) {
        errorEl.textContent = 'The new password and confirmation do not match.';
        errorEl.classList.remove('d-none');
        return;
      }
      button.disabled = true;
      try {
        await dataSource.switchTenantAuthBackend(overview.tenant.id, { backend: 'local', adminEmail, adminPassword });
        modal.hide();
        toast(`${overview.tenant.name} now uses local sign-in.`, { type: 'success', title: 'Authentication backend switched' });
        await reloadOverview();
      } catch (error) {
        const fields = error?.fields || {};
        errorEl.textContent = Object.values(fields)[0] || error.message || 'Unable to switch to local sign-in.';
        errorEl.classList.remove('d-none');
        button.disabled = false;
      }
    });
    modal.show();
  }

  shell.contentEl.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-platform-action]');
    if (!button) return;
    const action = button.dataset.platformAction;
    if (action === 'configure-directory') {
      button.disabled = true;
      await openDirectoryConfig();
      if (button.isConnected) button.disabled = false;
      return;
    }
    if (action === 'test-directory') {
      await testDirectory(button);
      return;
    }
    if (action === 'switch-backend') {
      button.disabled = true;
      try {
        await dataSource.switchTenantAuthBackend(overview.tenant.id, { backend: button.dataset.backend || 'ldap' });
        toast(`${overview.tenant.name} now uses LDAP / Active Directory sign-in.`, { type: 'success', title: 'Authentication backend switched' });
        await reloadOverview();
      } catch (error) {
        button.disabled = false;
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error.message || 'Unable to switch authentication backend.', { type: 'danger' });
      }
      return;
    }
    if (action === 'switch-backend-local') {
      await openSwitchLocalModal();
      return;
    }
    if (action === 'toggle-plugin') {
      const pluginId = button.dataset.pluginId;
      const enable = button.dataset.enabled !== '1';
      button.disabled = true;
      try {
        await dataSource.updateWorkspacePlugin(pluginId, enable);
        await reloadOverview();
        toast(`${pluginId} ${enable ? 'enabled' : 'disabled'} for this workspace.`, { type: 'success', title: 'App configuration updated' });
      } catch (error) {
        button.disabled = false;
        toast(error.message || 'Unable to update app configuration.', { type: 'danger' });
      }
      return;
    }
    if (action === 'save-main-app') {
      const selected = shell.contentEl.querySelector('input[name="platform-main-app"]:checked');
      if (!selected) {
        toast('Select a main app first.', { type: 'warning' });
        return;
      }
      button.disabled = true;
      try {
        await dataSource.setPlatformMainApp(selected.value);
        const context = await dataSource.getContext();
        store.applyContext(context);
        toast('Main app preference saved.', { type: 'success', title: 'Main app updated' });
        await renderPlatformPage(navCtx);
      } catch (error) {
        button.disabled = false;
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error.message || 'Unable to save main app.', { type: 'danger' });
      }
    }
  });
}
