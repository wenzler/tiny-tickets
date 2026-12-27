/**
 * Administration overview/auth/apps presentation builders.
 */
import { escapeHtml, badge } from '../core/dom.js';
import { canOperation } from '../core/authorization.js';
import { authHandlerLabel, providerLabel } from '../ui/meta.js';
import { renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { t } from '../i18n/messages.js';

export const SECTIONS = {
  '/admin/overview': {
    get heading() { return t('shell.administration'); },
    get subtitle() { return t('ui.platformWidgets.administrationSubtitle'); },
  },
  '/admin': {
    get heading() { return t('shell.administration'); },
    get subtitle() { return t('ui.platformWidgets.administrationSubtitle'); },
  },
  '/admin/auth': {
    get heading() { return t('shell.authentication'); },
    get subtitle() { return t('ui.platformWidgets.authSubtitle'); },
  },
  '/admin/apps': {
    get heading() { return t('shell.appsPlugins'); },
    get subtitle() { return t('ui.platformWidgets.appsSubtitle'); },
  },
  '/admin/storage': {
    get heading() { return t('pages.storage.setupTitle'); },
    get subtitle() { return t('pages.storage.setupSubtitle'); },
  },
};

export function authSummaryHtml(overview, authConfig = null, authEvents = []) {
  const auth = overview.auth || {};
  const directory = auth.directory;
  const details = directory && auth.canViewDirectoryDetails
    ? `<dl class="tt-info-list mt-3">
        <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.directoryConfigured'))}</dt><dd>${directory.enabled ? badge(t('ui.platformWidgets.enabled'), 'success', 'bi-check2-circle') : badge(t('ui.platformWidgets.disabled'), 'secondary', 'bi-slash-circle')}</dd></div>
        <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.host'))}</dt><dd>${escapeHtml(directory.host || '-')}${directory.port ? `:${escapeHtml(String(directory.port))}` : ''}</dd></div>
        <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.encryption'))}</dt><dd>${escapeHtml(String(directory.encryption || '-'))}</dd></div>
        <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.baseDn'))}</dt><dd class="tt-mono small">${escapeHtml(directory.baseDn || '-')}</dd></div>
        <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.groupRoleMappings'))}</dt><dd>${escapeHtml(String(directory.roleMappingsCount ?? 0))}</dd></div>
        <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.lastGroupRefresh'))}</dt><dd>${directory.lastGroupSyncAt ? `${escapeHtml(String(directory.lastGroupSyncAt).slice(0, 16).replace('T', ' '))} UTC` : escapeHtml(t('ui.platformWidgets.notSyncedYet'))}</dd></div>
        <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.groupRefreshErrors'))}</dt><dd>${escapeHtml(String(directory.groupSyncErrors ?? 0))}</dd></div>
        <div class="tt-info-row"><dt>${escapeHtml(t('pages.tickets.colUpdated'))}</dt><dd>${escapeHtml(String(directory.updatedAt || '').slice(0, 16).replace('T', ' '))} UTC</dd></div>
      </dl>`
    : '';
  const canManage = canOperation('core_platform', 'manage_directory', overview, { capabilityFallback: ['core:admin.auth', 'core:admin.tenant'] });
  const configured = Boolean(directory);
  const handler = auth.handler || 'local';
  let controls = '';
  if (canManage) {
    controls = `<div class="d-flex flex-wrap gap-2 mt-3" data-auth-actions>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-platform-action="configure-directory"><i class="bi bi-sliders me-1" aria-hidden="true"></i>${configured ? escapeHtml(t('ui.platformWidgets.editDirectory')) : escapeHtml(t('ui.platformWidgets.configureDirectory'))}</button>
        ${configured ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-platform-action="test-directory"><i class="bi bi-plug me-1" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.testConnection'))}</button>` : ''}
        ${configured ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-platform-action="sync-directory-groups"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.refreshDirectoryGroups'))}</button>` : ''}
        <button type="button" class="btn btn-outline-secondary btn-sm" data-platform-action="role-mappings"><i class="bi bi-person-badge me-1" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.adGroupMappings'))}</button>
        ${handler === 'ldap'
          ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-platform-action="switch-backend-local"><i class="bi bi-person-lock me-1" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.switchLocalSignIn'))}</button>`
          : `<button type="button" class="btn btn-primary btn-sm" data-platform-action="switch-backend" data-backend="ldap"${configured ? '' : ' disabled'}><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.switchLdapSignIn'))}</button>`}
      </div>
      ${handler !== 'ldap' && !configured ? `<p class="small text-body-secondary mt-2 mb-0">${escapeHtml(t('ui.platformWidgets.configureLdapBeforeSwitch'))}</p>` : ''}
      ${handler === 'ldap' ? `<p class="small text-body-secondary mt-2 mb-0">${escapeHtml(t('ui.platformWidgets.switchLocalNote'))}</p>` : ''}
      <div class="mt-3" data-directory-test-result aria-live="polite"></div>`;
    if (authConfig) {
      const oidc = authConfig.oidc || {};
      const session = authConfig.session || {};
      const mfa = authConfig.mfa || {};
      controls += `<div class="border-top mt-3 pt-3" data-auth-security-summary>
        <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center mb-2">
          <strong><i class="bi bi-fingerprint me-1" aria-hidden="true"></i>${escapeHtml(t('pages.platform.authSecurityTitle'))}</strong>
          <button type="button" class="btn btn-outline-secondary btn-sm" data-platform-action="configure-auth-security"><i class="bi bi-sliders me-1" aria-hidden="true"></i>${escapeHtml(t('pages.platform.configureAuthSecurity'))}</button>
        </div>
        <dl class="tt-info-list">
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.platform.oidcStatus'))}</dt><dd>${oidc.enabled ? badge(t('pages.platform.enabled'), 'success', 'bi-shield-check') : badge(t('pages.platform.disabled'), 'secondary', 'bi-slash-circle')}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.platform.oidcIssuerLabel'))}</dt><dd class="tt-mono small">${escapeHtml(oidc.issuer || '-')}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.platform.sessionTimeouts'))}</dt><dd>${escapeHtml(t('pages.platform.sessionTimeoutsValue', { idle: Number(session.idleTimeoutMinutes ?? 0) || t('pages.platform.disabled'), absolute: Number(session.absoluteTimeoutMinutes ?? 0) || t('pages.platform.disabled') }))}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.platform.mfaPolicy'))}</dt><dd>${escapeHtml(t('pages.platform.mfaPolicyValue', { all: mfa.required ? t('pages.platform.enabled') : t('pages.platform.disabled'), privileged: mfa.requireForPrivileged ? t('pages.platform.enabled') : t('pages.platform.disabled') }))}</dd></div>
        </dl>
      </div>`;
      const identity = authConfig.identityFederation && typeof authConfig.identityFederation === 'object' ? authConfig.identityFederation : {};
      const idProviders = Array.isArray(identity.providers) ? identity.providers : [];
      const providerRows = idProviders.map((provider) => `<div class="border rounded p-2 mt-2 small" data-identity-provider="${escapeHtml(provider.id || '')}">
        <div class="d-flex flex-wrap gap-2 align-items-center mb-1"><strong>${escapeHtml(provider.label || provider.id || '')}</strong>${provider.enabled === false ? badge(t('ui.platformWidgets.disabled'), 'secondary', 'bi-slash-circle') : badge(t('ui.platformWidgets.enabled'), 'success', 'bi-check2-circle')}${renderChip({ contentHtml: `<span class="tt-mono">${escapeHtml(provider.id || '')}</span>` })}</div>
        <div class="text-body-secondary"><span class="tt-mono">${escapeHtml(provider.issuer || '')}</span> - ${escapeHtml(t('pages.platform.federationCallingApp'))} <span class="tt-mono">${escapeHtml(provider.clientId || '')}</span></div>
        <div class="text-body-secondary">${escapeHtml(t('pages.platform.identityFederationAudience'))} <span class="tt-mono">${escapeHtml(Array.isArray(provider.audience) ? provider.audience.join(', ') : '')}</span> - ${provider.hasClientSecret ? escapeHtml(t('pages.platform.identityFederationSecretStored')) : escapeHtml(t('pages.platform.identityFederationJwks'))}</div>
        <div class="text-body-secondary">${escapeHtml(t('pages.platform.identityFederationAllowedScopes'))} <span class="tt-mono">${escapeHtml(Array.isArray(provider.allowedScopes) && provider.allowedScopes.length ? provider.allowedScopes.join(', ') : '-')}</span>${provider.peerInstallId ? ` - ${escapeHtml(t('pages.platform.identityFederationPeer'))} <span class="tt-mono">${escapeHtml(provider.peerInstallId)}</span>` : ''}</div>
      </div>`).join('');
      controls += `<div class="border-top mt-3 pt-3" data-identity-federation-summary>
        <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center mb-2">
          <div><strong><i class="bi bi-person-badge me-1" aria-hidden="true"></i>${escapeHtml(t('pages.platform.identityFederationTitle'))}</strong> <span class="small text-body-secondary">${escapeHtml(t('pages.platform.identityFederationSubtitle'))}</span></div>
          <div class="d-flex flex-wrap gap-2 align-items-center">${identity.enabled ? badge(t('pages.platform.identityFederationEnabled'), 'success', 'bi-shield-check') : badge(t('pages.platform.disabled'), 'secondary', 'bi-slash-circle')}<button type="button" class="btn btn-outline-secondary btn-sm" data-platform-action="configure-identity-federation"><i class="bi bi-sliders me-1" aria-hidden="true"></i>${escapeHtml(t('pages.platform.identityFederationManage'))}</button></div>
        </div>
        ${providerRows || `<div class="small text-body-secondary">${escapeHtml(t('pages.platform.identityFederationNoProviders'))}</div>`}
      </div>`;
      const rows = Array.isArray(authEvents) ? authEvents : [];
      controls += `<div class="border-top mt-3 pt-3" data-auth-events>
        <div class="small fw-semibold mb-2">${escapeHtml(t('pages.platform.authEventsTitle'))}</div>
        ${rows.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" aria-label="${escapeHtml(t('pages.platform.authEventsTitle'))}"><thead><tr><th>${escapeHtml(t('pages.platform.authEventTime'))}</th><th>${escapeHtml(t('pages.platform.authEventName'))}</th><th>${escapeHtml(t('pages.platform.authEventOutcome'))}</th><th>${escapeHtml(t('pages.platform.authEventActor'))}</th></tr></thead><tbody>${rows.slice(0, 25).map((row) => `<tr data-auth-event="${escapeHtml(row.id || '')}"><td class="small text-body-secondary">${escapeHtml(String(row.at || '').slice(0, 19).replace('T', ' '))} UTC</td><td class="small">${escapeHtml(row.event || '')}</td><td>${badge(String(row.outcome || ''), row.outcome === 'failed' || row.outcome === 'throttled' ? 'danger' : row.outcome === 'warning' ? 'warning' : 'success')}</td><td class="small">${escapeHtml(row.email || row.userId || '-')}</td></tr>`).join('')}</tbody></table></div>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.platform.authEventsEmpty'))}</div>`}
      </div>`;
    }
  } else {
    controls = `<div class="d-flex flex-wrap gap-2 mt-3">
        ${canOperation('core_platform', 'manage_plugins', overview, { capabilityFallback: ['core:admin.tenant'] }) ? `<a class="btn btn-outline-secondary btn-sm" href="#/admin/users"><i class="bi bi-people me-1" aria-hidden="true"></i>${escapeHtml(t('shell.usersRoles'))}</a>` : ''}
        <a class="btn btn-outline-secondary btn-sm" href="#/admin/tenants"><i class="bi bi-buildings me-1" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.workspaceDirectory'))}</a>
      </div>`;
  }
  return `<div class="d-flex flex-wrap align-items-center gap-2 mb-2">
      ${badge(authHandlerLabel(auth.handler), auth.handler === 'ldap' ? 'info' : 'secondary', auth.handler === 'ldap' ? 'bi-shield-lock' : 'bi-person-lock')}
      ${renderChip({ contentHtml: `<i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(overview.tenant?.name || '')}` })}
    </div>
    <p class="small text-body-secondary">${escapeHtml(t('ui.platformWidgets.authIntro'))}</p>
    <dl class="tt-info-list">
      <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.activeHandler'))}</dt><dd>${escapeHtml(authHandlerLabel(auth.handler))}</dd></div>
      <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.browserSession'))}</dt><dd>${escapeHtml(auth.session || '')}</dd></div>
      <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.apiAuthentication'))}</dt><dd>${escapeHtml(auth.apiTokens || '')}</dd></div>
      <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.availableHandlers'))}</dt><dd>${(auth.availableHandlers || []).map((h) => `${renderChip({ className: "me-1", contentHtml: `${escapeHtml(h.label)}` })}`).join('')}</dd></div>
    </dl>
    ${details}
    ${controls}`;
}

function standaloneDeploymentHtml(app) {
  const deployment = app.standaloneDeployment;
  if (!deployment || typeof deployment !== 'object') return '';
  const statusBadge = deployment.status === 'ok'
    ? badge(t('ui.platformWidgets.standaloneReady'), 'success', 'bi-check2-circle')
    : deployment.status === 'action_required'
      ? badge(t('ui.platformWidgets.standaloneActionRequired'), 'warning', 'bi-exclamation-triangle')
      : badge(t('ui.platformWidgets.disabled'), 'secondary', 'bi-slash-circle');
  const origin = deployment.origin ? escapeHtml(deployment.origin) : escapeHtml(t('ui.platformWidgets.standaloneSameOrigin'));
  const origins = Array.isArray(deployment.allowedOrigins) ? deployment.allowedOrigins.join(', ') : '';
  const redirects = Array.isArray(deployment.redirectUris) ? deployment.redirectUris.join(', ') : '';
  return `<div class="mt-3 border-top pt-2 small" data-standalone-deployment="${escapeHtml(app.id)}" data-standalone-status="${escapeHtml(deployment.status || '')}">
    <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center mb-2">
      <div><strong>${escapeHtml(t('ui.platformWidgets.standaloneDeploymentTitle'))}</strong> <span class="text-body-secondary">${escapeHtml(t('ui.platformWidgets.standaloneDeploymentSubtitle'))}</span></div>
      ${statusBadge}
    </div>
    <dl class="tt-info-list mb-0">
      <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.standaloneMode'))}</dt><dd><span class="tt-mono">${escapeHtml(deployment.mode || 'bundled')}</span></dd></div>
      <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.standaloneOrigin'))}</dt><dd class="tt-mono">${origin}</dd></div>
      <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.standaloneEntry'))}</dt><dd class="tt-mono">${escapeHtml(deployment.entry || '')}</dd></div>
      <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.standaloneAllowedOrigins'))}</dt><dd class="tt-mono">${escapeHtml(origins || '-')}</dd></div>
      <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.standaloneRedirectUris'))}</dt><dd class="tt-mono">${escapeHtml(redirects || '-')}</dd></div>
      <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.standaloneBootstrapUrl'))}</dt><dd class="tt-mono text-break">${escapeHtml(deployment.bootstrapUrl || '')}</dd></div>
      <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.standaloneHealthUrl'))}</dt><dd class="tt-mono text-break">${escapeHtml(deployment.healthUrl || '')}</dd></div>
      <div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.standaloneCacheKey'))}</dt><dd class="tt-mono">${escapeHtml(deployment.cacheBusting || '')}</dd></div>
    </dl>
  </div>`;
}

function manifestHtml(app) {
  const manifest = app.manifest || {};
  const scopes = Array.isArray(manifest.exposedScopes) ? manifest.exposedScopes : [];
  const grants = Array.isArray(manifest.requestedGrants) ? manifest.requestedGrants : [];
  return `<div class="d-flex flex-wrap gap-2 align-items-center mb-2">
      ${renderChip({ contentHtml: `<i class="bi bi-code-slash" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.manifestVersion', { version: String(manifest.manifestVersion ?? 1) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-braces" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.apiVersion', { version: String(manifest.apiVersion || 'v1') }))}` })}
      ${manifest.authModel ? `${renderChip({ contentHtml: `<i class="bi bi-shield-check" aria-hidden="true"></i>${escapeHtml(String(manifest.authModel))}` })}` : ''}
      ${manifest.runtime ? `${renderChip({ contentHtml: `<i class="bi bi-box" aria-hidden="true"></i>${escapeHtml(String(manifest.runtime))}` })}` : ''}
    </div>
    ${scopes.length ? `<div class="small text-body-secondary mt-2"><strong>${escapeHtml(t('ui.platformWidgets.exposedScopes'))}</strong> <div class="d-flex flex-wrap gap-1 mt-1">${scopes.map((s) => `${renderChip({ className: "tt-chip-wrap", contentHtml: `${escapeHtml(s)}` })}`).join('')}</div></div>` : ''}
    ${grants.length ? `<div class="small text-body-secondary mt-2"><strong>${escapeHtml(t('ui.platformWidgets.requestedGrants'))}</strong> <div class="d-flex flex-wrap gap-1 mt-1" data-requested-grants>${grants.map((g) => `${renderChip({ className: "tt-chip-wrap", contentHtml: `${escapeHtml(String(g.app || ''))} - ${escapeHtml((g.scopes || []).join(', '))}` })}`).join('')}</div></div>` : ''}`;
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
      ? badge(t('ui.platformWidgets.customGrant'), 'info', 'bi-sliders')
      : badge(t('ui.platformWidgets.manifestDefaults'), 'secondary', 'bi-shield-check');
    const updatedDate = String(grant.updatedAt || '').slice(0, 16).replace('T', ' ');
    const updated = grant.explicit && grant.updatedAt
      ? `<span class="small text-body-secondary">${escapeHtml(grant.updatedByName
        ? t('ui.platformWidgets.grantUpdatedBy', { date: updatedDate, name: grant.updatedByName })
        : t('ui.platformWidgets.grantUpdatedAt', { date: updatedDate }))}</span>`
      : `<span class="small text-body-secondary">${escapeHtml(t('ui.platformWidgets.usingManifestDefaults'))}</span>`;
    return `<div class="mt-3 border-top pt-2" data-grant-provider="${escapeHtml(provider)}" data-grant-app="${escapeHtml(app.id)}">
      <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center">
        <div class="small"><strong>${escapeHtml(t('ui.platformWidgets.crossAppGrantsFrom', { provider: providerLabel(provider) }))}</strong> ${meta}</div>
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
      ${scopes.some((scope) => scope.description) ? `<div class="small text-body-secondary mt-1">${scopes.map((scope) => scope.description ? `<div><span class="tt-mono">${escapeHtml(scope.id || '')}</span> - ${escapeHtml(scope.description)}</div>` : '').join('')}</div>` : ''}
      ${canManage ? `<button type="button" class="btn btn-sm btn-outline-primary mt-2" data-platform-action="save-grants" data-app-id="${escapeHtml(app.id)}" data-provider="${escapeHtml(provider)}"><i class="bi bi-shield-check me-1" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.saveGrants'))}</button>` : ''}
    </div>`;
  }).join('');
}

function appCredentialsHtml(app, overview) {
  const credentials = Array.isArray(app.credentials) ? app.credentials : [];
  const grants = Array.isArray(app.grants) ? app.grants : [];
  if (!credentials.length && !grants.length) return '';
  const canManage = Boolean(app.canToggle);
  const rows = credentials.map((cred) => {
    const status = cred.active ? badge(t('domain.drawer.manifest.active'), 'success', 'bi-check-circle') : badge(t('domain.drawer.manifest.revoked'), 'secondary', 'bi-slash-circle');
    const scopes = Array.isArray(cred.scopes) ? cred.scopes.join(', ') : '';
    const createdLabel = t('ui.platformWidgets.createdAt', { date: String(cred.createdAt || '').slice(0, 16).replace('T', ' ') });
    const lastUsedLabel = cred.lastUsedAt ? ` - ${t('ui.platformWidgets.lastUsedAt', { date: String(cred.lastUsedAt).slice(0, 16).replace('T', ' ') })}` : '';
    const revokedLabel = cred.revokedAt ? ` - ${t('ui.platformWidgets.revokedAt', { date: String(cred.revokedAt).slice(0, 16).replace('T', ' ') })}` : '';
    return `<div class="border rounded p-2 mt-2 small" data-app-credential="${escapeHtml(cred.id)}" data-credential-app="${escapeHtml(app.id)}">
      <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
        <div class="min-w-0">
          <div class="d-flex flex-wrap gap-2 align-items-center mb-1"><strong>${escapeHtml(cred.name || t('ui.platformWidgets.serviceCredential'))}</strong>${status}${renderChip({ contentHtml: `${escapeHtml(providerLabel(cred.provider || app.id))}` })}</div>
          <div class="text-body-secondary">${escapeHtml(t('ui.platformWidgets.clientId'))} <span class="tt-mono">${escapeHtml(cred.clientId || cred.id || '')}</span> - ${escapeHtml(t('ui.platformWidgets.actor'))} <strong>${cred.actorless ? escapeHtml(t('ui.platformWidgets.actorlessPrincipal')) : escapeHtml(cred.serviceUserName || cred.serviceUserId || '-')}</strong>${!cred.actorless && cred.serviceUserEmail ? ` (${escapeHtml(cred.serviceUserEmail)})` : ''}</div>
          <div class="text-body-secondary">${escapeHtml(t('ui.platformWidgets.scopes'))} <span class="tt-mono">${escapeHtml(scopes || '-')}</span></div>
          <div class="text-body-secondary">${escapeHtml(`${createdLabel}${lastUsedLabel}${revokedLabel}`)}</div>
        </div>
        ${canManage && cred.active ? `<div class="d-flex flex-wrap gap-1">
          <button type="button" class="btn btn-sm btn-outline-secondary" data-platform-action="rotate-app-credential" data-app-id="${escapeHtml(app.id)}" data-credential-id="${escapeHtml(cred.id)}">${escapeHtml(t('ui.platformWidgets.rotate'))}</button>
          <button type="button" class="btn btn-sm btn-outline-danger" data-platform-action="revoke-app-credential" data-app-id="${escapeHtml(app.id)}" data-credential-id="${escapeHtml(cred.id)}">${escapeHtml(t('ui.platformWidgets.revoke'))}</button>
        </div>` : ''}
      </div>
    </div>`;
  }).join('');
  return `<div class="mt-3 border-top pt-2" data-app-credentials data-credentials-app="${escapeHtml(app.id)}">
    <div class="d-flex flex-wrap justify-content-between gap-2 align-items-center">
      <div class="small"><strong>${escapeHtml(t('ui.platformWidgets.serviceCredentialsTitle'))}</strong> <span class="text-body-secondary">${escapeHtml(t('ui.platformWidgets.serviceCredentialsSubtitle'))}</span></div>
      ${canManage ? `<button type="button" class="btn btn-sm btn-outline-primary" data-platform-action="new-app-credential" data-app-id="${escapeHtml(app.id)}"><i class="bi bi-key me-1" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.newCredential'))}</button>` : ''}
    </div>
    ${rows || `<div class="small text-body-secondary mt-2">${escapeHtml(t('ui.platformWidgets.noCredentials'))}</div>`}
  </div>`;
}


function appProviderEndpointsHtml(app) {
  const endpoints = Array.isArray(app.providerEndpoints) ? app.providerEndpoints : [];
  if (!endpoints.length) return '';
  const rows = endpoints.map((endpoint) => `<div class="border rounded p-2 mt-2 small" data-app-provider-endpoint="${escapeHtml(endpoint.id)}">
      <div class="d-flex flex-wrap gap-2 align-items-center mb-1"><strong>${escapeHtml(providerLabel(endpoint.provider || ''))}</strong>${badge(endpoint.active === false ? t('ui.platformWidgets.disabled') : t('ui.platformWidgets.enabled'), endpoint.active === false ? 'secondary' : 'success')}${renderChip({ contentHtml: `<span class="tt-mono">${escapeHtml(endpoint.baseUrl || '')}</span>` })}</div>
      <div class="text-body-secondary">${escapeHtml(t('ui.platformWidgets.providerEndpointHosts'))} <span class="tt-mono">${escapeHtml((endpoint.allowedHosts || []).join(', ') || '-')}</span> - HTTP ${Number(endpoint.timeoutSeconds || 0)}s / ${Number(endpoint.maxResponseBytes || 0)} B / ${Number(endpoint.maxRetries || 0)} retries - TLS ${endpoint.verifyTls === false ? 'off' : 'on'}${endpoint.hasCredentials ? ` - ${escapeHtml(t('ui.platformWidgets.providerEndpointHasCredentials'))}` : ''}</div>
    </div>`).join('');
  return `<div class="mt-3 border-top pt-2" data-app-provider-endpoints data-endpoints-app="${escapeHtml(app.id)}">
    <div class="small"><strong>${escapeHtml(t('ui.platformWidgets.providerEndpointsTitle'))}</strong> <span class="text-body-secondary">${escapeHtml(t('ui.platformWidgets.providerEndpointsSubtitle'))}</span></div>
    ${rows}
  </div>`;
}

export function federationPeersHtml(overview) {
  if (!overview || (!overview.permissions?.canManageFederation && !Array.isArray(overview.federationPeers))) return '';
  const peers = Array.isArray(overview.federationPeers) ? overview.federationPeers : [];
  const identity = overview.federationIdentity;
  const canManage = Boolean(overview.permissions?.canManageFederation);
  const rows = peers.map((peer) => {
    const status = peer.active === false
      ? badge(t('ui.platformWidgets.federationPeerDisabled'), 'secondary', 'bi-slash-circle')
      : badge(t('ui.platformWidgets.federationPeerActive'), 'success', 'bi-check2-circle');
    const direction = badge(peer.direction === 'inbound' ? t('ui.platformWidgets.federationDirectionInbound') : t('ui.platformWidgets.federationDirectionOutbound'), peer.direction === 'inbound' ? 'info' : 'primary', peer.direction === 'inbound' ? 'bi-box-arrow-in-down' : 'bi-box-arrow-up-right');
    const health = peer.lastHealth && typeof peer.lastHealth === 'object' && Object.keys(peer.lastHealth).length
      ? `${escapeHtml(String(peer.lastHealth.status || ''))} - ${escapeHtml(String(peer.lastHealth.at || '').slice(0, 16).replace('T', ' '))} UTC${peer.lastHealth.errorCode ? ` (${escapeHtml(String(peer.lastHealth.errorCode))})` : ''}`
      : t('ui.platformWidgets.federationHealthUnknown');
    const lastCall = peer.lastCall && typeof peer.lastCall === 'object' && Object.keys(peer.lastCall).length
      ? `<span class="tt-mono">${escapeHtml(String(peer.lastCall.operation || ''))}</span> - ${escapeHtml(String(peer.lastCall.outcome || ''))}${peer.lastCall.errorCode ? ` (${escapeHtml(String(peer.lastCall.errorCode))})` : ''}`
      : '-';
    return `<div class="border rounded p-2 mt-2 small" data-federation-peer="${escapeHtml(peer.id)}" data-peer-direction="${escapeHtml(peer.direction || 'outbound')}" data-peer-active="${peer.active === false ? '0' : '1'}">
      <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
        <div class="min-w-0">
          <div class="d-flex flex-wrap gap-2 align-items-center mb-1"><strong>${escapeHtml(peer.name || peer.installId || '')}</strong>${status}${direction}${renderChip({ contentHtml: `<span class="tt-mono">${escapeHtml(peer.installId || '')}</span>` })}${renderChip({ contentHtml: `API ${escapeHtml(peer.apiVersion || 'v1')}` })}</div>
          <div class="text-body-secondary"><span class="tt-mono">${escapeHtml(peer.baseUrl || '')}</span>${peer.remoteTenantSlug || peer.remoteTenantId ? ` - ${escapeHtml(peer.remoteTenantSlug || peer.remoteTenantId)}` : ''}</div>
          <div class="text-body-secondary">${escapeHtml(providerLabel(peer.callingApp || ''))} -> ${escapeHtml(providerLabel(peer.providerApp || ''))} - ${escapeHtml(t('ui.platformWidgets.federationAllowedScopes'))} <span class="tt-mono">${escapeHtml(Array.isArray(peer.allowedScopes) ? peer.allowedScopes.join(', ') : '')}</span></div>
          <div class="text-body-secondary">${escapeHtml(t('ui.platformWidgets.federationAuthMode'))} <span class="tt-mono">${escapeHtml(peer.authMode || 'client_credentials')}</span> - ${escapeHtml(t('ui.platformWidgets.federationHealth'))}: ${health} - ${escapeHtml(t('ui.platformWidgets.federationLastCall'))}: ${lastCall}</div>
          <div class="text-body-secondary">${escapeHtml(t('ui.platformWidgets.federationCredentialState'))}: ${peer.direction === 'inbound' ? (peer.trustBound ? escapeHtml(t('ui.platformWidgets.federationTrustBound')) : escapeHtml(t('ui.platformWidgets.federationTrustUnbound'))) : (peer.hasCredentials ? escapeHtml(t('ui.platformWidgets.federationHasCredentials')) : escapeHtml(t('ui.platformWidgets.federationNoCredentials')))}${peer.credentialRef ? ` - <span class="tt-mono">${escapeHtml(peer.credentialRef)}</span>` : ''}</div>
        </div>
        ${canManage ? `<div class="d-flex flex-wrap gap-1">
          <button type="button" class="btn btn-sm btn-outline-secondary" data-platform-action="handshake-federation-peer" data-peer-id="${escapeHtml(peer.id)}">${escapeHtml(t('ui.platformWidgets.federationHandshake'))}</button>
          ${peer.active !== false ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-platform-action="rotate-federation-peer" data-peer-id="${escapeHtml(peer.id)}">${escapeHtml(t('ui.platformWidgets.rotate'))}</button>` : ''}
          <button type="button" class="btn btn-sm btn-outline-${peer.active === false ? 'success' : 'danger'}" data-platform-action="toggle-federation-peer" data-peer-id="${escapeHtml(peer.id)}">${escapeHtml(peer.active === false ? t('ui.platformWidgets.enable') : t('ui.platformWidgets.disable'))}</button>
          <button type="button" class="btn btn-sm btn-outline-danger" data-platform-action="delete-federation-peer" data-peer-id="${escapeHtml(peer.id)}">${escapeHtml(t('ui.platformWidgets.delete'))}</button>
        </div>` : ''}
      </div>
    </div>`;
  }).join('');
  return `<section class="tt-card tt-table-card mt-4" aria-labelledby="platform-federation-peers-title" data-federation-peers>${renderCardHead({
    titleHtml: `<i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.federationPeersTitle'))}`,
    subtitleHtml: escapeHtml(t('ui.platformWidgets.federationPeersSubtitle')),
    headingId: 'platform-federation-peers-title',
    actionsHtml: canManage ? `<button type="button" class="btn btn-sm btn-primary" data-platform-action="new-federation-peer"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.federationNewPeer'))}</button>` : '',
  })}<div class="tt-card-body pt-2">
    ${identity ? `<div class="small text-body-secondary mb-2" data-federation-identity>${escapeHtml(t('ui.platformWidgets.federationIdentityLabel'))} <span class="tt-mono">${escapeHtml(identity.id || '')}</span> - ${escapeHtml(identity.name || '')} ${escapeHtml(identity.version || '')}</div>` : ''}
    <p class="small text-body-secondary mb-0">${escapeHtml(t('ui.platformWidgets.federationPeersNote'))}</p>
    ${rows || `<div class="small text-body-secondary mt-2">${escapeHtml(t('ui.platformWidgets.federationPeersEmpty'))}</div>`}
  </div></section>`;
}
export function grantAuditHtml(overview) {
  const entries = Array.isArray(overview.grantAudit) ? overview.grantAudit : [];
  if (!entries.length) return '';
  const rows = entries.slice(0, 20).map((entry) => {
    const isCredential = entry.type === 'app_credential';
    const typeLabel = entry.type === 'grant_updated'
      ? t('ui.platformWidgets.grantUpdatedEvent')
      : (isCredential ? t('ui.platformWidgets.credentialEvent', { outcome: entry.outcome || 'updated' }) : t('ui.platformWidgets.apiCall'));
    const tone = entry.outcome === 'denied' ? 'danger' : (entry.outcome === 'updated' || entry.outcome === 'created' || entry.outcome === 'rotated') ? 'info' : (entry.outcome === 'revoked' ? 'warning' : 'success');
    return `<tr data-grant-audit-entry>
      <td class="small text-body-secondary">${escapeHtml(String(entry.at || '').slice(0, 16).replace('T', ' '))} UTC</td>
      <td>${badge(typeLabel, tone, entry.type === 'grant_updated' ? 'bi-sliders' : (isCredential ? 'bi-key' : 'bi-plug'))}</td>
      <td class="small"><span class="tt-mono">${escapeHtml(String(entry.app || ''))}</span> -> <span class="tt-mono">${escapeHtml(String(entry.provider || ''))}</span></td>
      <td class="small">${escapeHtml(String(entry.actorName || entry.actorId || t('pages.problemDetail.system')))}</td>
      <td class="small">${escapeHtml(String(entry.action || entry.outcome || ''))}</td>
      <td class="small">${escapeHtml(Array.isArray(entry.scopes) ? entry.scopes.join(', ') : '')}</td>
    </tr>`;
  }).join('');
  return `<section class="tt-card tt-table-card mt-4" aria-labelledby="platform-grant-audit-title">${renderCardHead({ titleHtml: `<i class="bi bi-shield-check" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.grantAuditTitle'))}`, subtitleHtml: escapeHtml(t('ui.platformWidgets.grantAuditSubtitle')), headingId: "platform-grant-audit-title" })}<div class="tt-card-body"><div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" aria-label="${escapeHtml(t('ui.platformWidgets.grantAuditAria'))}"><thead><tr><th>${escapeHtml(t('ui.platformWidgets.colAt'))}</th><th>${escapeHtml(t('ui.platformWidgets.colEvent'))}</th><th>${escapeHtml(t('ui.platformWidgets.colCallingApp'))}</th><th>${escapeHtml(t('ui.platformWidgets.colActor'))}</th><th>${escapeHtml(t('ui.platformWidgets.colAction'))}</th><th>${escapeHtml(t('ui.platformWidgets.colScopes'))}</th></tr></thead><tbody>${rows}</tbody></table></div></div></section>`;
}

export function appsCardsHtml(overview) {
  return `<div class="tt-plugin-grid">${(overview.apps || []).map((app) => {
    const enabled = Boolean(app.enabled);
    const statusBadge = enabled ? badge(t('ui.platformWidgets.enabled'), 'success', 'bi-check2-circle') : badge(t('ui.platformWidgets.disabled'), 'secondary', 'bi-slash-circle');
    const builtInBadge = app.builtIn ? badge(t('ui.platformWidgets.builtInApp'), 'primary', 'bi-box-seam') : '';
    let toggle = '';
    if (app.canToggle) {
      toggle = `<button type="button" class="btn btn-sm ${enabled ? 'btn-outline-danger' : 'btn-primary'}" data-platform-action="toggle-plugin" data-plugin-id="${escapeHtml(app.id)}" data-enabled="${enabled ? '1' : '0'}"><i class="bi ${enabled ? 'bi-slash-circle' : 'bi-check2-circle'} me-1" aria-hidden="true"></i>${enabled ? escapeHtml(t('ui.platformWidgets.disable')) : escapeHtml(t('ui.platformWidgets.enable'))}</button>`;
    }
    const open = enabled ? `<a class="btn btn-sm btn-outline-secondary" href="#${escapeHtml(app.entryRoute)}"><i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.openApp'))}</a>` : '';
    return `<div class="tt-plugin-card" data-plugin-id="${escapeHtml(app.id)}" data-app-kind="${escapeHtml(app.kind)}">
      <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
        <div class="min-w-0">
          <div class="d-flex flex-wrap align-items-center gap-2 mb-1"><strong><i class="bi ${escapeHtml(app.railIcon || 'bi-puzzle')} me-1" aria-hidden="true"></i>${escapeHtml(app.brand || app.label)}</strong>${statusBadge}${builtInBadge}${renderChip({ contentHtml: `v${escapeHtml(app.version || '1.0.0')}` })}</div>
          <p class="small text-body-secondary mb-1">${escapeHtml(app.description || '')}</p>
          <div class="small text-body-secondary"><span class="tt-mono">${escapeHtml(app.id)}</span> - ${escapeHtml(app.kind)} - ${escapeHtml(t('ui.platformWidgets.entryLabel'))} <span class="tt-mono">${escapeHtml(app.entryRoute)}</span></div>
        </div>
        <div class="d-flex flex-wrap gap-1">${open}${toggle}</div>
      </div>
      ${manifestHtml(app)}
      ${standaloneDeploymentHtml(app)}
      ${appGrantsHtml(app)}
      ${appCredentialsHtml(app, overview)}
      ${appProviderEndpointsHtml(app)}
    </div>`;
  }).join('')}</div>`;
}

function sharedAdminHtml(overview) {
  const items = Array.isArray(overview.sharedAdmin) ? overview.sharedAdmin : [];
  if (!items.length) return '';
  return `<div class="col-12"><section class="tt-card" aria-labelledby="platform-shared-admin-title">${renderCardHead({ titleHtml: `<i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.sharedAdminTitle'))}`, subtitleHtml: escapeHtml(t('ui.platformWidgets.sharedAdminSubtitle')), headingId: "platform-shared-admin-title" })}<div class="tt-card-body pt-1"><div class="tt-plugin-grid">${items.map((entry) => `<a class="tt-rule-test-result text-decoration-none d-block" href="#${escapeHtml(entry.href || '/admin/overview')}"><strong><i class="bi ${escapeHtml(entry.icon || 'bi-box-arrow-up-right')} me-1" aria-hidden="true"></i>${escapeHtml(entry.label || entry.id)}</strong><span class="small text-body-secondary d-block mt-1">${escapeHtml(entry.description || '')}</span></a>`).join('')}</div></div></section></div>`;
}

export function quotaSummaryHtml(quotaConfig) {
  if (!quotaConfig) return '';
  const limits = quotaConfig.limits || {};
  const usage = quotaConfig.usage || {};
  const row = (labelKey, usageValue, limitKey) => `<tr><td>${escapeHtml(t(labelKey))}</td><td class="text-end">${escapeHtml(String(usageValue ?? 0))}</td><td class="text-end">${escapeHtml(Number(limits[limitKey] ?? 0) > 0 ? String(limits[limitKey]) : t('pages.platform.unlimited'))}</td></tr>`;
  return `<section class="tt-card tt-table-card mt-4" data-tenant-quotas-summary aria-labelledby="platform-quotas-title">${renderCardHead({ titleHtml: `<i class="bi bi-speedometer2" aria-hidden="true"></i>${escapeHtml(t('pages.platform.quotasTitle'))}`, subtitleHtml: escapeHtml(t('pages.platform.quotasSubtitle')), headingId: "platform-quotas-title", actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-platform-action="configure-quotas"><i class="bi bi-sliders me-1" aria-hidden="true"></i>${escapeHtml(t('pages.platform.configureQuotas'))}</button>` })}<div class="tt-card-body"><div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" aria-label="${escapeHtml(t('pages.platform.quotasTitle'))}"><thead><tr><th>${escapeHtml(t('pages.platform.colQuota'))}</th><th class="text-end">${escapeHtml(t('pages.platform.colUsed'))}</th><th class="text-end">${escapeHtml(t('pages.platform.colLimit'))}</th></tr></thead><tbody>
    ${row('pages.platform.quotaUsers', usage.users, 'maxUsers')}
    ${row('pages.platform.quotaTickets', usage.tickets, 'maxTickets')}
    ${row('pages.platform.quotaAttachments', usage.attachments, 'maxAttachments')}
    <tr><td>${escapeHtml(t('pages.platform.quotaAttachmentBytes'))}</td><td class="text-end">${escapeHtml(String(usage.attachmentBytes ?? 0))}</td><td class="text-end">${escapeHtml(Number(limits.maxAttachmentBytes ?? 0) > 0 ? String(limits.maxAttachmentBytes) : t('pages.platform.unlimited'))}</td></tr>
    <tr><td>${escapeHtml(t('pages.platform.quotaStorageBytes'))}</td><td class="text-end">${escapeHtml(String(usage.storageBytes ?? 0))}</td><td class="text-end">${escapeHtml(Number(limits.maxStorageBytes ?? 0) > 0 ? String(limits.maxStorageBytes) : t('pages.platform.unlimited'))}</td></tr>
    <tr><td>${escapeHtml(t('pages.platform.quotaApiRate'))}</td><td class="text-end">-</td><td class="text-end">${escapeHtml(Number(limits.apiRequestsPerMinute ?? 0) > 0 ? String(limits.apiRequestsPerMinute) + '/min' : t('pages.platform.unlimited'))}</td></tr>
    <tr><td>${escapeHtml(t('pages.platform.quotaScimRate'))}</td><td class="text-end">-</td><td class="text-end">${escapeHtml(Number(limits.scimRequestsPerMinute ?? 0) > 0 ? String(limits.scimRequestsPerMinute) + '/min' : t('pages.platform.unlimited'))}</td></tr>
  </tbody></table></div></div></section>`;
}

export function overviewHtml(overview) {
  const auth = overview.auth || {};
  const storage = overview.storage || {};
  const enabled = (overview.apps || []).filter((a) => a.enabled);
  return `<div class="row g-3">
    <div class="col-lg-6"><section class="tt-card h-100">${renderCardHead({ titleHtml: `<i class="bi bi-shield-lock" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.authHandlerTitle'))}`, subtitleHtml: escapeHtml(t('ui.platformWidgets.authHandlerSubtitle')), actionsHtml: `${badge(authHandlerLabel(auth.handler), auth.handler === 'ldap' ? 'info' : 'secondary', 'bi-person-lock')}` })}<div class="tt-card-body pt-1"><p class="small text-body-secondary">${escapeHtml(t(auth.handler === 'ldap' ? 'ui.platformWidgets.authLdapBody' : 'ui.platformWidgets.authLocalBody'))}</p><a class="btn btn-sm btn-outline-secondary" href="#/admin/auth">${escapeHtml(t('ui.platformWidgets.authDetails'))}</a></div></section></div>
    <div class="col-lg-6"><section class="tt-card h-100">${renderCardHead({ titleHtml: `<i class="bi bi-puzzle" aria-hidden="true"></i>${escapeHtml(t('shell.appsPlugins'))}`, subtitleHtml: escapeHtml(t('ui.platformWidgets.appsOverviewSubtitle')), actionsHtml: `${renderChip({ contentHtml: `<i class="bi bi-grid" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.enabledCount', { count: enabled.length }))}` })}` })}<div class="tt-card-body pt-1"><div class="d-flex flex-wrap gap-2 mb-3">${enabled.map((app) => `${renderChip({ contentHtml: `<i class="bi ${escapeHtml(app.railIcon || 'bi-puzzle')}" aria-hidden="true"></i>${escapeHtml(app.label)}` })}`).join('')}</div><a class="btn btn-sm btn-outline-secondary" href="#/admin/apps">${escapeHtml(t('ui.platformWidgets.configureApps'))}</a></div></section></div>
    ${sharedAdminHtml(overview)}
    <div class="col-lg-6"><section class="tt-card h-100">${renderCardHead({ titleHtml: `<i class="bi bi-database-lock" aria-hidden="true"></i>${escapeHtml(t('ui.platformWidgets.storageBoundaryTitle'))}`, subtitleHtml: escapeHtml(t('ui.platformWidgets.storageBoundarySubtitle')) })}<div class="tt-card-body pt-1"><dl class="tt-info-list"><div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.storageDriver'))}</dt><dd>${renderChip({ contentHtml: `${escapeHtml(String(storage.driver || 'json'))}` })}</dd></div><div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.transactions'))}</dt><dd>${storage.transactions ? escapeHtml(t('ui.platformWidgets.supported')) : escapeHtml(t('ui.platformWidgets.notSupported'))}</dd></div><div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.concurrentWriters'))}</dt><dd>${storage.multiWriter ? escapeHtml(t('ui.platformWidgets.supported')) : escapeHtml(t('ui.platformWidgets.singleWriter'))}</dd></div><div class="tt-info-row"><dt>${escapeHtml(t('ui.platformWidgets.tenantIsolation'))}</dt><dd>${storage.tenantScopedTree ? escapeHtml(t('ui.platformWidgets.tenantDataTree')) : escapeHtml(t('ui.platformWidgets.tenantKeyedTables'))}</dd></div></dl><p class="small text-body-secondary mb-0">${escapeHtml(t('ui.platformWidgets.storageBoundaryNote'))}</p></div></section></div>
  </div>`;
}

const DIRECTORY_DEFAULTS = {
  enabled: true, host: '', port: 389, encryption: 'starttls', tlsVerify: true, baseDn: '', bindDn: '', bindPassword: '',
  userFilter: '(|(mail={login})(userPrincipalName={login})(uid={login})(sAMAccountName={login}))',
  nameAttribute: 'displayName', emailAttribute: 'mail', idAttribute: 'entryUUID',
  titleAttribute: 'title', phoneAttribute: 'telephoneNumber', locationAttribute: 'physicalDeliveryOfficeName',
  autoProvision: true, defaultRole: 'app:tiny_tickets:service_requester', organisationName: '', organisationAttribute: 'company', groupAttribute: 'memberOf',
};

export function directoryFormValues(current) {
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
