/**
 * Administration console: installation/tenant administration overview,
 * authentication handler with directory configuration/backend switching and
 * app/plugin manifest configuration. Gated to master and tenant admins.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { authHandlerLabel, providerLabel } from '../ui/meta.js';

const SECTIONS = {
  '/admin/overview': {
    heading: 'Administration', subtitle: 'Installation and tenant administration: shell, authentication and apps.',
  },
  '/admin': {
    heading: 'Administration', subtitle: 'Installation and tenant administration: shell, authentication and apps.',
  },
  '/admin/auth': {
    heading: 'Authentication', subtitle: 'Identity layer shared by the shell and all workspace frontends.',
  },
  '/admin/apps': {
    heading: 'Apps & plugins', subtitle: 'Manifest catalogue and workspace app enablement for this tenant.',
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
        <div class="tt-info-row"><dt>Last group refresh</dt><dd>${directory.lastGroupSyncAt ? `${escapeHtml(String(directory.lastGroupSyncAt).slice(0, 16).replace('T', ' '))} UTC` : 'Not synced yet'}</dd></div>
        <div class="tt-info-row"><dt>Group refresh errors</dt><dd>${escapeHtml(String(directory.groupSyncErrors ?? 0))}</dd></div>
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
        ${configured ? '<button type="button" class="btn btn-outline-secondary btn-sm" data-platform-action="sync-directory-groups"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>Refresh directory groups</button>' : ''}
        <button type="button" class="btn btn-outline-secondary btn-sm" data-platform-action="role-mappings"><i class="bi bi-person-badge me-1" aria-hidden="true"></i>AD group → role mappings</button>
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
      ${badge(authHandlerLabel(auth.handler), auth.handler === 'ldap' ? 'info' : 'secondary', auth.handler === 'ldap' ? 'bi-shield-lock' : 'bi-person-lock')}
      <span class="tt-chip"><i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(overview.tenant?.name || '')}</span>
    </div>
    <p class="small text-body-secondary">The shell validates the signed-in identity and tenant context before any app or plugin page is rendered. Browser sessions use a session cookie and CSRF token; machine clients use bearer API tokens.</p>
    <dl class="tt-info-list">
      <div class="tt-info-row"><dt>Active handler</dt><dd>${escapeHtml(authHandlerLabel(auth.handler))}</dd></div>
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
    ${scopes.length ? `<div class="small text-body-secondary mt-2"><strong>Exposed API scopes:</strong> <div class="d-flex flex-wrap gap-1 mt-1">${scopes.map((s) => `<span class="tt-chip tt-chip-wrap">${escapeHtml(s)}</span>`).join('')}</div></div>` : ''}
    ${grants.length ? `<div class="small text-body-secondary mt-2"><strong>Requested cross-app grants:</strong> <div class="d-flex flex-wrap gap-1 mt-1" data-requested-grants>${grants.map((g) => `<span class="tt-chip tt-chip-wrap">${escapeHtml(String(g.app || ''))} · ${escapeHtml((g.scopes || []).join(', '))}</span>`).join('')}</div></div>` : ''}`;
}

function appGrantsHtml(app) {
  const grants = Array.isArray(app.grants) ? app.grants : [];
  if (!grants.length) return '';
  const canManage = Boolean(app.canToggle);
  return grants.map((grant) => {
    const provider = String(grant.provider || grant.app || '');
    const scopes = Array.isArray(grant.scopes) && grant.scopes.length
      ? grant.scopes
      : (Array.isArray(grant.requested) ? grant.requested : []).map((id) => ({ id, granted: false, available: true, description: '' }));
    const meta = grant.explicit
      ? badge('Custom', 'info', 'bi-sliders')
      : badge('Manifest defaults', 'secondary', 'bi-shield-check');
    const updated = grant.explicit && grant.updatedAt
      ? `<span class="small text-body-secondary">Updated ${escapeHtml(String(grant.updatedAt).slice(0, 16).replace('T', ' '))} UTC${grant.updatedByName ? ` by ${escapeHtml(grant.updatedByName)}` : ''}</span>`
      : '<span class="small text-body-secondary">Using manifest defaults until customised.</span>';
    return `<div class="mt-3 border-top pt-2" data-grant-provider="${escapeHtml(provider)}" data-grant-app="${escapeHtml(app.id)}">
      <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center">
        <div class="small"><strong>Cross-app grants from ${escapeHtml(providerLabel(provider))}</strong> ${meta}</div>
        ${updated}
      </div>
      <div class="d-flex flex-wrap gap-3 mt-2">
        ${scopes.map((scope) => {
          const id = String(scope.id || scope.label || '');
          const inputId = `grant-${app.id}-${provider}-${id}`.replace(/[^A-Za-z0-9_-]/g, '-');
          const disabled = !canManage || scope.available === false;
          return `<div class="form-check small"><input class="form-check-input" type="checkbox" id="${escapeHtml(inputId)}" data-grant-scope value="${escapeHtml(id)}"${scope.granted ? ' checked' : ''}${disabled ? ' disabled' : ''}><label class="form-check-label" for="${escapeHtml(inputId)}" title="${escapeHtml(scope.description || '')}">${escapeHtml(id)}</label></div>`;
        }).join('')}
      </div>
      ${scopes.some((scope) => scope.description) ? `<div class="small text-body-secondary mt-1">${scopes.map((scope) => scope.description ? `<div><span class="tt-mono">${escapeHtml(scope.id || '')}</span> — ${escapeHtml(scope.description)}</div>` : '').join('')}</div>` : ''}
      ${canManage ? `<button type="button" class="btn btn-sm btn-outline-primary mt-2" data-platform-action="save-grants" data-app-id="${escapeHtml(app.id)}" data-provider="${escapeHtml(provider)}"><i class="bi bi-shield-check me-1" aria-hidden="true"></i>Save grants</button>` : ''}
    </div>`;
  }).join('');
}

function appCredentialsHtml(app, overview) {
  const credentials = Array.isArray(app.credentials) ? app.credentials : [];
  const grants = Array.isArray(app.grants) ? app.grants : [];
  if (!credentials.length && !grants.length) return '';
  const canManage = Boolean(app.canToggle);
  const rows = credentials.map((cred) => {
    const status = cred.active ? badge('Active', 'success', 'bi-check-circle') : badge('Revoked', 'secondary', 'bi-slash-circle');
    const scopes = Array.isArray(cred.scopes) ? cred.scopes.join(', ') : '';
    return `<div class="border rounded p-2 mt-2 small" data-app-credential="${escapeHtml(cred.id)}" data-credential-app="${escapeHtml(app.id)}">
      <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
        <div class="min-w-0">
          <div class="d-flex flex-wrap gap-2 align-items-center mb-1"><strong>${escapeHtml(cred.name || 'Service credential')}</strong>${status}<span class="tt-chip">${escapeHtml(providerLabel(cred.provider || app.id))}</span></div>
          <div class="text-body-secondary">Client ID: <span class="tt-mono">${escapeHtml(cred.clientId || cred.id || '')}</span> · Actor: <strong>${escapeHtml(cred.serviceUserName || cred.serviceUserId || '—')}</strong>${cred.serviceUserEmail ? ` (${escapeHtml(cred.serviceUserEmail)})` : ''}</div>
          <div class="text-body-secondary">Scopes: <span class="tt-mono">${escapeHtml(scopes || '—')}</span></div>
          <div class="text-body-secondary">Created ${escapeHtml(String(cred.createdAt || '').slice(0, 16).replace('T', ' '))}${cred.lastUsedAt ? ` · Last used ${escapeHtml(String(cred.lastUsedAt).slice(0, 16).replace('T', ' '))}` : ''}${cred.revokedAt ? ` · Revoked ${escapeHtml(String(cred.revokedAt).slice(0, 16).replace('T', ' '))}` : ''}</div>
        </div>
        ${canManage && cred.active ? `<div class="d-flex flex-wrap gap-1">
          <button type="button" class="btn btn-sm btn-outline-secondary" data-platform-action="rotate-app-credential" data-app-id="${escapeHtml(app.id)}" data-credential-id="${escapeHtml(cred.id)}">Rotate</button>
          <button type="button" class="btn btn-sm btn-outline-danger" data-platform-action="revoke-app-credential" data-app-id="${escapeHtml(app.id)}" data-credential-id="${escapeHtml(cred.id)}">Revoke</button>
        </div>` : ''}
      </div>
    </div>`;
  }).join('');
  return `<div class="mt-3 border-top pt-2" data-app-credentials data-credentials-app="${escapeHtml(app.id)}">
    <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center">
      <div class="small"><strong>Service-principal client credentials</strong> <span class="text-body-secondary">for standalone apps and background workers</span></div>
      ${canManage ? `<button type="button" class="btn btn-sm btn-outline-primary" data-platform-action="new-app-credential" data-app-id="${escapeHtml(app.id)}"><i class="bi bi-key me-1" aria-hidden="true"></i>New credential</button>` : ''}
    </div>
    ${rows || '<div class="small text-body-secondary mt-2">No client credentials configured.</div>'}
  </div>`;
}

function grantAuditHtml(overview) {
  const entries = Array.isArray(overview.grantAudit) ? overview.grantAudit : [];
  if (!entries.length) return '';
  const rows = entries.slice(0, 20).map((entry) => {
    const isCredential = entry.type === 'app_credential';
    const typeLabel = entry.type === 'grant_updated' ? 'Grant updated' : (isCredential ? `Credential ${entry.outcome || 'updated'}` : 'API call');
    const tone = entry.outcome === 'denied' ? 'danger' : (entry.outcome === 'updated' || entry.outcome === 'created' || entry.outcome === 'rotated') ? 'info' : (entry.outcome === 'revoked' ? 'warning' : 'success');
    return `<tr data-grant-audit-entry>
      <td class="small text-body-secondary">${escapeHtml(String(entry.at || '').slice(0, 16).replace('T', ' '))} UTC</td>
      <td>${badge(typeLabel, tone, entry.type === 'grant_updated' ? 'bi-sliders' : (isCredential ? 'bi-key' : 'bi-plug'))}</td>
      <td class="small"><span class="tt-mono">${escapeHtml(String(entry.app || ''))}</span> → <span class="tt-mono">${escapeHtml(String(entry.provider || ''))}</span></td>
      <td class="small">${escapeHtml(String(entry.actorName || entry.actorId || 'System'))}</td>
      <td class="small">${escapeHtml(String(entry.action || entry.outcome || ''))}</td>
      <td class="small">${escapeHtml(Array.isArray(entry.scopes) ? entry.scopes.join(', ') : '')}</td>
    </tr>`;
  }).join('');
  return `<section class="tt-card mt-4" aria-labelledby="platform-grant-audit-title"><div class="tt-card-head"><div><h2 class="tt-card-title" id="platform-grant-audit-title"><i class="bi bi-shield-check" aria-hidden="true"></i>Grant &amp; app access audit</h2><p class="tt-card-subtitle">Recent tenant grant decisions and scoped app calls, including the acting user and calling app.</p></div></div><div class="tt-card-body tt-card-body-flush"><div class="table-responsive"><table class="table table-sm tt-table mb-0" aria-label="Grant and app access audit"><thead><tr><th>At</th><th>Event</th><th>Calling app → provider</th><th>Actor</th><th>Action</th><th>Scopes</th></tr></thead><tbody>${rows}</tbody></table></div></div></section>`;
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
      ${appGrantsHtml(app)}
      ${appCredentialsHtml(app, overview)}
    </div>`;
  }).join('')}</div>`;
}

function sharedAdminHtml(overview) {
  const items = Array.isArray(overview.sharedAdmin) ? overview.sharedAdmin : [];
  if (!items.length) return '';
  return `<div class="col-12"><section class="tt-card" aria-labelledby="platform-shared-admin-title"><div class="tt-card-head"><div><h2 class="tt-card-title" id="platform-shared-admin-title"><i class="bi bi-people" aria-hidden="true"></i>Shared administration &amp; messaging</h2><p class="tt-card-subtitle">Tenant administration: users, workspace settings, authentication, apps and Messaging (mail accounts, delivery agents, outbox and notification bindings).</p></div></div><div class="tt-card-body pt-1"><div class="tt-plugin-grid">${items.map((entry) => `<a class="tt-rule-test-result text-decoration-none d-block" href="#${escapeHtml(entry.href || '/admin/overview')}"><strong><i class="bi ${escapeHtml(entry.icon || 'bi-box-arrow-up-right')} me-1" aria-hidden="true"></i>${escapeHtml(entry.label || entry.id)}</strong><span class="small text-body-secondary d-block mt-1">${escapeHtml(entry.description || '')}</span></a>`).join('')}</div></div></section></div>`;
}

function overviewHtml(overview) {
  const auth = overview.auth || {};
  const storage = overview.storage || {};
  const enabled = (overview.apps || []).filter((a) => a.enabled);
  return `<div class="row g-3">
    <div class="col-lg-6"><section class="tt-card h-100"><div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi bi-shield-lock" aria-hidden="true"></i>Authentication handler</h2><p class="tt-card-subtitle">Shared sign-in and session validation for the shell and apps.</p></div>${badge(authHandlerLabel(auth.handler), auth.handler === 'ldap' ? 'info' : 'secondary', 'bi-person-lock')}</div><div class="tt-card-body pt-1"><p class="small text-body-secondary">${escapeHtml(auth.handler === 'ldap' ? 'Users authenticate against this tenant’s LDAP / Active Directory connection; tenant administrators and users are directory-sourced.' : 'Users authenticate with local accounts stored as password hashes; bearer API tokens are available for machine clients.')}</p><a class="btn btn-sm btn-outline-secondary" href="#/admin/auth">Authentication details</a></div></section></div>
    <div class="col-lg-6"><section class="tt-card h-100"><div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi bi-puzzle" aria-hidden="true"></i>Apps &amp; plugins</h2><p class="tt-card-subtitle">Manifest catalogue and workspace enablement for this tenant.</p></div><span class="tt-chip"><i class="bi bi-grid" aria-hidden="true"></i>${escapeHtml(String(enabled.length))} enabled</span></div><div class="tt-card-body pt-1"><div class="d-flex flex-wrap gap-2 mb-3">${enabled.map((app) => `<span class="tt-chip"><i class="bi ${escapeHtml(app.railIcon || 'bi-puzzle')}" aria-hidden="true"></i>${escapeHtml(app.label)}</span>`).join('')}</div><a class="btn btn-sm btn-outline-secondary" href="#/admin/apps">Configure apps</a></div></section></div>
    ${sharedAdminHtml(overview)}
    <div class="col-lg-6"><section class="tt-card h-100"><div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi bi-database-lock" aria-hidden="true"></i>Storage &amp; API boundary</h2><p class="tt-card-subtitle">Backend capability and transport choices are hidden from app views.</p></div></div><div class="tt-card-body pt-1"><dl class="tt-info-list"><div class="tt-info-row"><dt>Storage driver</dt><dd><span class="tt-chip">${escapeHtml(String(storage.driver || 'json'))}</span></dd></div><div class="tt-info-row"><dt>Transactions</dt><dd>${storage.transactions ? 'Supported' : 'Not supported'}</dd></div><div class="tt-info-row"><dt>Concurrent writers</dt><dd>${storage.multiWriter ? 'Supported' : 'Single writer'}</dd></div><div class="tt-info-row"><dt>Tenant isolation</dt><dd>${storage.tenantScopedTree ? 'Tenant data tree' : 'Tenant-keyed relational tables'}</dd></div></dl><p class="small text-body-secondary mb-0">All apps and plugins use the same JSON API envelope and identity context.</p></div></section></div>
  </div>`;
}

const DIRECTORY_DEFAULTS = {
  enabled: true, host: '', port: 389, encryption: 'starttls', tlsVerify: true, baseDn: '', bindDn: '', bindPassword: '',
  userFilter: '(|(mail={login})(userPrincipalName={login})(uid={login})(sAMAccountName={login}))',
  nameAttribute: 'displayName', emailAttribute: 'mail', idAttribute: 'entryUUID',
  titleAttribute: 'title', phoneAttribute: 'telephoneNumber', locationAttribute: 'physicalDeliveryOfficeName',
  autoProvision: true, defaultRole: 'app:tiny_tickets:service_requester', organisationName: '', organisationAttribute: 'company', groupAttribute: 'memberOf',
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
  const path = navCtx.path || '/admin/overview';
  const meta = SECTIONS[path] || SECTIONS['/admin/overview'];
  const section = path === '/admin/auth' || path === '/admin/apps' ? path.slice('/admin'.length) : '/';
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
    actionsHtml: '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading setup…</div></div>`,
  });

  function render() {
    if (!navCtx.isCurrent()) return;
    let html;
    if (section === '/auth') {
      html = `<section class="tt-card" aria-labelledby="platform-auth-title"><div class="tt-card-head"><div><h2 class="tt-card-title" id="platform-auth-title"><i class="bi bi-shield-lock" aria-hidden="true"></i>Authentication handler</h2><p class="tt-card-subtitle">The shell authenticates users and plugins share the resulting user and tenant context.</p></div></div><div class="tt-card-body pt-1">${authSummaryHtml(overview)}</div></section>`;
    } else if (section === '/apps') {
      const canManage = Boolean(overview.permissions?.canManagePlugins);
      html = `${canManage ? '' : '<div class="alert alert-info small" role="note"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Only master administrators or tenant administrators can enable or disable workspace plugins.</div>'}${appsCardsHtml(overview)}${grantAuditHtml(overview)}`;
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

  async function openRoleMappingsModal() {
    if (!overview.permissions?.canManageDirectory) return;
    let current = null;
    try {
      current = await dataSource.getTenantDirectory(overview.tenant.id);
    } catch (error) {
      toast(error.message || 'Unable to load directory settings.', { type: 'danger', title: 'Directory unavailable' });
      return;
    }
    if (!current) {
      toast('Configure the LDAP / Active Directory connection first.', { type: 'info', title: 'Directory not configured', delay: 6000 });
      return;
    }
    const roles = (store.state.meta.roles || []).filter((r) => !['core:master_administrator', 'core:tenant_administrator'].includes(r.id));
    const roleOptions = roles.map((r) => `<option value="${escapeHtml(r.id)}">${escapeHtml(r.label || r.id)}</option>`).join('');
    const rowHtml = (mapping = {}) => `<div class="d-flex flex-wrap gap-2 align-items-center mb-2" data-mapping-row>
      <input class="form-control form-control-sm flex-grow-1" style="min-width:220px" data-map-group placeholder="AD group name or DN (e.g. TinyTickets-Agents)" value="${escapeHtml(mapping.group || '')}">
      <select class="form-select form-select-sm" style="max-width:260px" data-map-role><option value="">Select role…</option>${roleOptions}</select>
      <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-remove-mapping aria-label="Remove mapping" title="Remove"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    </div>`;
    const modal = openModal({
      title: `AD group → role mappings — ${overview.tenant.name}`,
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `
        <div class="alert alert-info small d-flex gap-2 align-items-start" role="note">
          <i class="bi bi-diagram-2 mt-1" aria-hidden="true"></i>
          <div>When a directory user signs in or is selected by an agent, their <code>${escapeHtml(current.groupAttribute || 'memberOf')}</code> groups are matched against these entries and the mapped tenant roles are applied automatically. Mappings match a full group DN or the group CN/name (case-insensitive). Manual role assignments are preserved. Directory users are never bulk-imported; only users who sign in or are added through an agent action are created. Privileged roles (master/tenant administrator) cannot be mapped here.</div>
        </div>
        <div class="small text-body-secondary mb-2">Directory scope: <span class="tt-mono">${escapeHtml(current.baseDn || '—')}</span> · default role when no mapping matches: <strong>${escapeHtml(current.defaultRole || 'app:tiny_tickets:service_requester')}</strong></div>
        <div data-mapping-rows>${(current.roleMappings || []).map(rowHtml).join('') || rowHtml({})}</div>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-add-mapping><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>Add mapping</button>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-save-mappings><i class="bi bi-check2 me-1" aria-hidden="true"></i>Save mappings</button>`,
    });
    Array.from(modal.el.querySelectorAll('[data-map-role]')).forEach((select, index) => {
      const mapping = (current.roleMappings || [])[index];
      if (mapping && mapping.role) select.value = mapping.role;
    });
    modal.el.addEventListener('click', async (event) => {
      if (event.target.closest('[data-add-mapping]')) {
        modal.el.querySelector('[data-mapping-rows]').insertAdjacentHTML('beforeend', rowHtml({}));
        return;
      }
      const remove = event.target.closest('[data-remove-mapping]');
      if (remove) {
        remove.closest('[data-mapping-row]')?.remove();
        return;
      }
      const save = event.target.closest('[data-save-mappings]');
      if (!save) return;
      const rows = Array.from(modal.el.querySelectorAll('[data-mapping-row]')).map((row) => ({
        group: row.querySelector('[data-map-group]').value.trim(),
        role: row.querySelector('[data-map-role]').value,
      })).filter((row) => row.group !== '' && row.role !== '');
      save.disabled = true;
      try {
        await dataSource.saveTenantDirectoryRoleMappings(overview.tenant.id, rows);
        toast(`Saved ${rows.length} AD role mapping${rows.length === 1 ? '' : 's'} for ${overview.tenant.name}.`, { type: 'success', title: 'Role mappings saved' });
        modal.hide();
      } catch (error) {
        toast(error.message || 'Unable to save role mappings.', { type: 'danger', title: 'Save failed' });
        save.disabled = false;
      }
    });
    modal.show();
  }

  function showCredentialSecret(result, rotated = false) {
    const credential = result.credential || {};
    const modal = openModal({
      title: rotated ? 'Client credential rotated' : 'Client credential created',
      size: 'modal-lg',
      bodyHtml: `<div class="alert alert-warning small" role="note"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>The client secret is shown only once. Store it now; it cannot be retrieved later.</div>
        <dl class="tt-info-list">
          <div class="tt-info-row"><dt>Name</dt><dd>${escapeHtml(credential.name || '')}</dd></div>
          <div class="tt-info-row"><dt>Provider</dt><dd>${escapeHtml(providerLabel(credential.provider || ''))}</dd></div>
          <div class="tt-info-row"><dt>Service actor</dt><dd>${escapeHtml(credential.serviceUserName || credential.serviceUserId || '—')}</dd></div>
        </dl>
        <div class="mb-2"><label class="form-label small fw-semibold" for="credential-client-id">Client ID</label><input class="form-control form-control-sm tt-mono" id="credential-client-id" readonly value="${escapeHtml(result.clientId || credential.clientId || credential.id || '')}"></div>
        <div class="mb-2"><label class="form-label small fw-semibold" for="credential-client-secret">Client secret</label><input class="form-control form-control-sm tt-mono" id="credential-client-secret" readonly value="${escapeHtml(result.clientSecret || '')}"></div>
        <p class="small text-body-secondary mb-0">Exchange at <span class="tt-mono">POST /api/platform/app-tokens/client-credentials</span> with <span class="tt-mono">clientId</span> and <span class="tt-mono">clientSecret</span> to obtain a short-lived delegated app token.</p>`,
      footerHtml: '<button type="button" class="btn btn-primary" data-bs-dismiss="modal">Done</button>',
    });
    modal.show();
  }

  function openCreateCredentialModal(app) {
    const providers = (app.grants || []).map((grant) => ({
      id: grant.provider || grant.app,
      label: providerLabel(grant.provider || grant.app),
      scopes: (grant.scopes || []).filter((scope) => scope.granted && scope.available !== false).map((scope) => scope.id),
    })).filter((provider) => provider.id);
    if (!providers.length) {
      toast('Grant at least one cross-app scope before creating a service credential.', { type: 'info', title: 'No granted scopes' });
      return;
    }
    const accounts = Array.isArray(overview.serviceAccounts) ? overview.serviceAccounts : [];
    const accountOptions = accounts.map((account) => `<option value="${escapeHtml(account.id)}">${escapeHtml(account.name || account.email || account.id)} · ${escapeHtml(account.email || '')}</option>`).join('');
    const providerOptions = providers.map((provider) => `<option value="${escapeHtml(provider.id)}">${escapeHtml(provider.label)}</option>`).join('');
    const modal = openModal({
      title: `New service credential — ${app.brand || app.label || app.id}`,
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<div class="alert alert-danger small d-none" data-credential-error role="alert"></div>
        <div class="mb-3"><label class="form-label small fw-semibold" for="credential-name">Credential name</label><input class="form-control form-control-sm" id="credential-name" placeholder="e.g. Work Plaza nightly sync"></div>
        <div class="mb-3"><label class="form-label small fw-semibold" for="credential-provider">Provider app</label><select class="form-select form-select-sm" id="credential-provider">${providerOptions}</select></div>
        <div class="mb-3"><label class="form-label small fw-semibold" for="credential-service-user">Service account actor</label><select class="form-select form-select-sm" id="credential-service-user"${accounts.length ? '' : ' disabled'}><option value="">${accounts.length ? 'Select a service account…' : 'Create an API-only service account first'}</option>${accountOptions}</select><div class="form-text">The credential acts as this existing API-only service account; its roles and the granted scopes are enforced on every call.</div></div>
        <div class="mb-2"><div class="small fw-semibold mb-1">Allowed scopes</div><div class="d-flex flex-wrap gap-3" id="credential-scopes"></div></div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="button" class="btn btn-primary" data-save-app-credential><i class="bi bi-key me-1" aria-hidden="true"></i>Create credential</button>`,
    });
    const renderScopes = () => {
      const provider = modal.el.querySelector('#credential-provider').value;
      const scopes = providers.find((row) => row.id === provider)?.scopes || [];
      modal.el.querySelector('#credential-scopes').innerHTML = scopes.length
        ? scopes.map((scope, index) => `<div class="form-check small"><input class="form-check-input" type="checkbox" id="credential-scope-${index}" data-credential-scope value="${escapeHtml(scope)}" checked><label class="form-check-label" for="credential-scope-${index}">${escapeHtml(scope)}</label></div>`).join('')
        : '<span class="small text-body-secondary">No granted scopes available.</span>';
    };
    renderScopes();
    modal.el.querySelector('#credential-provider').addEventListener('change', renderScopes);
    modal.el.querySelector('[data-save-app-credential]').addEventListener('click', async (event) => {
      const button = event.currentTarget;
      const errorEl = modal.el.querySelector('[data-credential-error]');
      errorEl.classList.add('d-none');
      const scopes = Array.from(modal.el.querySelectorAll('[data-credential-scope]:checked')).map((input) => input.value);
      const payload = {
        name: modal.el.querySelector('#credential-name').value.trim(),
        providerApp: modal.el.querySelector('#credential-provider').value,
        serviceUserId: modal.el.querySelector('#credential-service-user').value,
        scopes,
      };
      button.disabled = true;
      try {
        const result = await dataSource.createPlatformAppCredential(app.id, payload);
        modal.hide();
        showCredentialSecret(result, false);
        await reloadOverview();
        toast(`Credential “${result.credential?.name || payload.name}” created.`, { type: 'success', title: 'Service credential created' });
      } catch (error) {
        const fields = error?.fields || {};
        errorEl.textContent = Object.values(fields)[0] || error.message || 'Unable to create app credential.';
        errorEl.classList.remove('d-none');
        button.disabled = false;
      }
    });
    modal.show();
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

  async function syncDirectoryGroups(button) {
    const resultEl = shell.contentEl.querySelector('[data-directory-test-result]');
    if (resultEl) resultEl.innerHTML = '<div class="small text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Refreshing directory groups for existing users...</div>';
    button.disabled = true;
    try {
      const result = await dataSource.syncTenantDirectoryGroups(overview.tenant.id);
      const failed = Number(result?.failed || 0);
      const errors = Array.isArray(result?.errors) ? result.errors : [];
      if (resultEl) {
        resultEl.innerHTML = `<div class="alert alert-${failed ? 'warning' : 'success'} small mb-0" role="status" data-directory-sync-result><i class="bi ${failed ? 'bi-exclamation-triangle' : 'bi-check2-circle'} me-1" aria-hidden="true"></i>Refreshed ${escapeHtml(String(result?.synced ?? 0))} of ${escapeHtml(String(result?.processed ?? 0))} directory user(s)${failed ? `; ${escapeHtml(String(failed))} failed` : ''}.${errors.length ? `<ul class="mb-0 mt-1 ps-3">${errors.slice(0, 5).map((err) => `<li><span class="tt-mono">${escapeHtml(err.email || err.userId || '')}</span>: ${escapeHtml(err.message || 'Directory refresh failed.')}</li>`).join('')}</ul>` : ''}</div>`;
      }
      toast(failed ? `Directory groups refreshed with ${failed} failure(s).` : 'Directory groups refreshed.', { type: failed ? 'warning' : 'success', title: 'Directory sync' });
      await reloadOverview();
    } catch (error) {
      const fields = error?.fields || {};
      const message = Object.values(fields)[0] || error.message || 'Unable to refresh directory groups.';
      if (resultEl) resultEl.innerHTML = `<div class="alert alert-danger small mb-0" role="alert"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>${escapeHtml(message)}</div>`;
      toast(message, { type: 'danger', title: 'Directory sync failed' });
    } finally {
      if (button.isConnected) button.disabled = false;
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
      && Array.isArray(user.roles) && user.roles.includes('core:tenant_administrator'));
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
    if (action === 'sync-directory-groups') {
      await syncDirectoryGroups(button);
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
    if (action === 'role-mappings') {
      await openRoleMappingsModal();
      return;
    }
    if (action === 'new-app-credential') {
      const app = (overview.apps || []).find((row) => row.id === button.dataset.appId);
      if (app) openCreateCredentialModal(app);
      return;
    }
    if (action === 'rotate-app-credential') {
      button.disabled = true;
      try {
        const result = await dataSource.rotatePlatformAppCredential(button.dataset.appId, button.dataset.credentialId);
        showCredentialSecret(result, true);
        await reloadOverview();
        toast('Client credential rotated; previously issued tokens are now invalid.', { type: 'success', title: 'Credential rotated' });
      } catch (error) {
        button.disabled = false;
        toast(error.message || 'Unable to rotate app credential.', { type: 'danger' });
      }
      return;
    }
    if (action === 'revoke-app-credential') {
      button.disabled = true;
      try {
        await dataSource.revokePlatformAppCredential(button.dataset.appId, button.dataset.credentialId);
        await reloadOverview();
        toast('Client credential revoked; its tokens and secret can no longer be used.', { type: 'success', title: 'Credential revoked' });
      } catch (error) {
        button.disabled = false;
        toast(error.message || 'Unable to revoke app credential.', { type: 'danger' });
      }
      return;
    }
    if (action === 'save-grants') {
      const appId = button.dataset.appId || '';
      const provider = button.dataset.provider || '';
      const scopeHost = button.closest('[data-grant-provider]');
      const scopes = Array.from((scopeHost || document).querySelectorAll('[data-grant-scope]:checked')).map((input) => input.value);
      button.disabled = true;
      try {
        await dataSource.updatePlatformAppGrants(appId, { grants: [{ app: provider, scopes }] });
        await reloadOverview();
        toast(`Grants for ${appId} from ${provider} saved.`, { type: 'success', title: 'Cross-app grants updated' });
      } catch (error) {
        button.disabled = false;
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error.message || 'Unable to update app grants.', { type: 'danger' });
      }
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

  });
}
