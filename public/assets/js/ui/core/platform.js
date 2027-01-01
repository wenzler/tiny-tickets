/**
 * Administration console: installation/tenant administration overview,
 * authentication handler with directory configuration/backend switching and
 * app/plugin manifest configuration. Gated to master and tenant admins.
 */
import { coreDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { canOperation } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { escapeHtml, badge, toast, confirmDialog } from '../../core/dom.js';
import { openFormModal, openModal } from '../modal.js';
import { pageErrorHtml } from '../page-error.js';
import { authHandlerLabel, providerLabel } from '../meta.js';
import { renderAlert, renderChip, renderCardHead } from '../components.js';
import { SECTIONS, authSummaryHtml, grantAuditHtml, appsCardsHtml, federationPeersHtml, overviewHtml, quotaSummaryHtml, directoryFormValues } from '../platform-widgets.js';
import { t } from '../../i18n/messages.js';

export async function renderPlatformPage(navCtx) {
  const path = navCtx.path || '/admin/overview';
  const meta = SECTIONS[path] || SECTIONS['/admin/overview'];
  const section = path === '/admin/auth' || path === '/admin/apps' ? path.slice('/admin'.length) : '/';
  let overview;
  let authConfig = null;
  let authEvents = [];
  let quotaConfig = null;
  try {
    overview = await dataSource.getPlatformOverview();
    if (section === '/' || section === '/auth') {
      const quotaResult = await Promise.allSettled([dataSource.getTenantQuotas(overview.tenant.id)]);
      quotaConfig = quotaResult[0].status === 'fulfilled' ? quotaResult[0].value : null;
    }
    if (section === '/auth') {
      const extras = await Promise.allSettled([
        dataSource.getTenantAuthConfig(overview.tenant.id),
        dataSource.listAuthEvents({ limit: 50 }),
      ]);
      authConfig = extras[0].status === 'fulfilled' ? extras[0].value : null;
      authEvents = extras[1].status === 'fulfilled' && Array.isArray(extras[1].value?.items) ? extras[1].value.items : [];
    }
  } catch (error) {
    if (navCtx.isCurrent()) renderShell({ path, title: meta.heading, subtitle: meta.subtitle, contentHtml: pageErrorHtml(error, t('pages.platform.unableLoad')) });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const shell = renderShell({
    path,
    title: meta.heading,
    subtitle: meta.subtitle,
    actionsHtml: '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.platform.loading'))}</div></div>`,
  });

  function render() {
    if (!navCtx.isCurrent()) return;
    let html;
    if (section === '/auth') {
      html = `<section class="tt-card tt-table-card" aria-labelledby="platform-auth-title">${renderCardHead({ titleHtml: `<i class="bi bi-shield-lock" aria-hidden="true"></i>${escapeHtml(t('pages.platform.authCardTitle'))}`, subtitleHtml: escapeHtml(t('pages.platform.authCardSubtitle')), headingId: "platform-auth-title" })}<div class="tt-card-body pt-1">${authSummaryHtml(overview, authConfig, authEvents)}</div></section>`;
    } else if (section === '/apps') {
      const canManage = canOperation('core_platform', 'manage_plugins', overview, { capabilityFallback: ['core:admin.tenant'] });
      html = `${canManage ? '' : renderAlert({ tone: "info", icon: "bi-info-circle", contentHtml: escapeHtml(t('pages.platform.pluginsInfo')) })}${appsCardsHtml(overview)}${federationPeersHtml(overview)}${grantAuditHtml(overview)}`;
    } else {
      html = overviewHtml(overview) + quotaSummaryHtml(quotaConfig);
    }
    shell.contentEl.innerHTML = html;
  }
  render();

  async function reloadOverview() {
    overview = await dataSource.getPlatformOverview();
    if (section === '/' || section === '/auth') {
      const quotaResult = await Promise.allSettled([dataSource.getTenantQuotas(overview.tenant.id)]);
      quotaConfig = quotaResult[0].status === 'fulfilled' ? quotaResult[0].value : null;
    }
    if (section === '/auth') {
      const [configResult, eventsResult] = await Promise.allSettled([
        dataSource.getTenantAuthConfig(overview.tenant.id),
        dataSource.listAuthEvents({ limit: 50 }),
      ]);
      authConfig = configResult.status === 'fulfilled' ? configResult.value : null;
      authEvents = eventsResult.status === 'fulfilled' && Array.isArray(eventsResult.value?.items) ? eventsResult.value.items : [];
    }
    const context = await dataSource.getContext();
    store.applyContext(context);
    render();
  }

  async function openQuotaConfig() {
    if (!quotaConfig) return;
    const limits = quotaConfig.limits || {};
    const values = {};
    for (const key of quotaConfig.keys || ['maxUsers', 'maxTickets', 'maxAttachments', 'maxAttachmentBytes', 'maxStorageBytes', 'apiRequestsPerMinute', 'scimRequestsPerMinute']) {
      values[key] = Number(limits[key] ?? 0);
    }
    try {
      const saved = await openFormModal({
        title: t('pages.platform.configureQuotas'),
        formName: 'tenant_quotas',
        size: 'modal-lg',
        values,
        submitLabel: t('pages.platform.saveQuotas'),
        busyLabel: t('pages.platform.savingDirectory'),
        onSubmit: async (formValues) => {
          const payload = { limits: {} };
          for (const key of Object.keys(values)) {
            const raw = formValues[key];
            payload.limits[key] = raw === '' || raw === null || raw === undefined ? 0 : Number(raw);
          }
          return dataSource.saveTenantQuotas(overview.tenant.id, payload);
        },
      });
      if (saved) {
        quotaConfig = saved;
        toast(t('pages.platform.quotasSavedToast'), { type: 'success', title: t('pages.platform.quotasTitle') });
        await reloadOverview();
      }
    } catch (error) {
      toast(Object.values(error?.fields || {})[0] || error.message || t('pages.platform.quotasSaveFailed'), { type: 'danger', title: t('pages.platform.quotasTitle') });
    }
  }

  async function openAuthSecurityConfig() {
    if (!authConfig) return;
    const oidc = authConfig.oidc || {};
    const session = authConfig.session || {};
    const mfa = authConfig.mfa || {};
    const mappings = Object.entries(oidc.roleMappings || {}).map(([group, role]) => `${group}=${role}`).join('\n');
    try {
      const saved = await openFormModal({
        title: t('pages.platform.configureAuthSecurity'),
        formName: 'auth_security',
        size: 'modal-xl',
        values: {
          oidcEnabled: Boolean(oidc.enabled),
          oidcDisplayName: oidc.displayName || 'Single sign-on',
          oidcIssuer: oidc.issuer || '',
          oidcClientId: oidc.clientId || '',
          oidcClientSecret: '',
          oidcScopes: oidc.scopes || 'openid email profile',
          oidcAllowedDomains: Array.isArray(oidc.allowedDomains) ? oidc.allowedDomains.join(', ') : '',
          oidcGroupClaim: oidc.groupClaim || 'groups',
          oidcDefaultRole: oidc.defaultRole || 'app:tiny_tickets:service_requester',
          oidcAutoProvision: oidc.autoProvision !== false,
          oidcRoleMappings: mappings,
          sessionIdleTimeoutMinutes: Number(session.idleTimeoutMinutes ?? 0),
          sessionAbsoluteTimeoutMinutes: Number(session.absoluteTimeoutMinutes ?? 720),
          mfaRequired: Boolean(mfa.required),
          mfaRequireForPrivileged: Boolean(mfa.requireForPrivileged),
        },
        submitLabel: t('pages.platform.saveAuthSecurity'),
        busyLabel: t('pages.platform.savingDirectory'),
        onSubmit: async (values) => {
          const roleMappings = {};
          String(values.oidcRoleMappings || '').split(/\r?\n/).forEach((line) => {
            const index = line.indexOf('=');
            if (index <= 0) return;
            const group = line.slice(0, index).trim();
            const role = line.slice(index + 1).trim();
            if (group && role) roleMappings[group] = role;
          });
          const payload = {
            oidc: {
              enabled: Boolean(values.oidcEnabled),
              displayName: values.oidcDisplayName || 'Single sign-on',
              issuer: values.oidcIssuer || '',
              clientId: values.oidcClientId || '',
              scopes: values.oidcScopes || 'openid email profile',
              allowedDomains: String(values.oidcAllowedDomains || ''),
              groupClaim: values.oidcGroupClaim || 'groups',
              defaultRole: values.oidcDefaultRole || 'app:tiny_tickets:service_requester',
              autoProvision: Boolean(values.oidcAutoProvision),
              roleMappings,
            },
            session: {
              idleTimeoutMinutes: Number(values.sessionIdleTimeoutMinutes || 0),
              absoluteTimeoutMinutes: Number(values.sessionAbsoluteTimeoutMinutes ?? 720),
            },
            mfa: {
              required: Boolean(values.mfaRequired),
              requireForPrivileged: Boolean(values.mfaRequireForPrivileged),
            },
          };
          if (values.oidcClientSecret) payload.oidc.clientSecret = values.oidcClientSecret;
          return dataSource.saveTenantAuthConfig(overview.tenant.id, payload);
        },
      });
      if (saved) {
        toast(t('pages.platform.authSecuritySavedToast'), { type: 'success', title: t('pages.platform.authSecurityTitle') });
        await reloadOverview();
      }
    } catch (error) {
      toast(Object.values(error?.fields || {})[0] || error.message || t('pages.platform.authSecuritySaveFailed'), { type: 'danger', title: t('pages.platform.authSecurityTitle') });
    }
  }

  async function openIdentityFederationModal() {
    const identity = authConfig?.identityFederation && typeof authConfig.identityFederation === 'object' ? authConfig.identityFederation : {};
    const providers = Array.isArray(identity.providers) ? identity.providers.map((provider) => ({ ...provider })) : [];
    const roleList = (store.state.meta?.roles || []).filter((role) => role?.id && !['core:master_administrator', 'core:platform_administrator', 'core:tenant_administrator'].includes(role.id));
    if (!roleList.some((role) => role.id === 'app:tiny_tickets:service_requester')) {
      roleList.push({ id: 'app:tiny_tickets:service_requester', label: 'Service requester' });
    }
    const roleOptions = (selected) => '<option value="">' + escapeHtml(t('pages.platform.selectRole')) + '</option>' + roleList.map((role) => `<option value="${escapeHtml(role.id)}"${role.id === selected ? ' selected' : ''}>${escapeHtml(role.label || role.id)}</option>`).join('');
    let counter = 0;
    const providerHtml = (provider = {}) => {
      counter += 1;
      const id = String(provider.id || `provider_${counter}`);
      const roleMappings = provider.roleMappings && typeof provider.roleMappings === 'object'
        ? Object.entries(provider.roleMappings).map(([group, role]) => `${group}=${role}`).join('\n')
        : '';
      return `<div class="border rounded p-3 mb-3" data-idfed-provider="${escapeHtml(id)}">
        <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
          <strong>${escapeHtml(t('pages.platform.identityFederationProviderLabel'))}</strong>
          <button type="button" class="btn btn-sm btn-outline-danger" data-idfed-remove>${escapeHtml(t('pages.platform.identityFederationRemove'))}</button>
        </div>
        <div class="row g-2">
          <div class="col-md-4"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.fieldName'))}</label><input class="form-control form-control-sm" data-idfed-id value="${escapeHtml(provider.id || '')}" placeholder="shared-idp"></div>
          <div class="col-md-4"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderLabel'))}</label><input class="form-control form-control-sm" data-idfed-label value="${escapeHtml(provider.label || '')}"></div>
          <div class="col-md-4 d-flex align-items-end"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" data-idfed-enabled${provider.enabled === false ? '' : ' checked'}><label class="form-check-label small fw-semibold">${escapeHtml(t('ui.platformWidgets.enabled'))}</label></div></div>
          <div class="col-md-6"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderIssuer'))}</label><input class="form-control form-control-sm tt-mono" data-idfed-issuer value="${escapeHtml(provider.issuer || '')}" placeholder="https://idp.example.com/realms/main"></div>
          <div class="col-md-6"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderClientId'))}</label><input class="form-control form-control-sm tt-mono" data-idfed-client-id value="${escapeHtml(provider.clientId || '')}"></div>
          <div class="col-md-6"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderAudience'))}</label><input class="form-control form-control-sm tt-mono" data-idfed-audience value="${escapeHtml(Array.isArray(provider.audience) ? provider.audience.join(', ') : '')}"></div>
          <div class="col-md-6"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderJwks'))}</label><input class="form-control form-control-sm tt-mono" data-idfed-jwks value="${escapeHtml(provider.jwksUri || '')}"></div>
          <div class="col-md-6"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderSecret'))}</label><input class="form-control form-control-sm tt-mono" type="password" autocomplete="new-password" data-idfed-secret placeholder="${provider.hasClientSecret ? escapeHtml(t('pages.platform.identityFederationSecretStored')) : ''}"><div class="form-text">${escapeHtml(t('pages.platform.identityFederationProviderSecretHelp'))}</div></div>
          <div class="col-md-6"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderDomains'))}</label><input class="form-control form-control-sm" data-idfed-domains value="${escapeHtml(Array.isArray(provider.allowedDomains) ? provider.allowedDomains.join(', ') : '')}"></div>
          <div class="col-md-4"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderDefaultRole'))}</label><select class="form-select form-select-sm" data-idfed-default-role>${roleOptions(provider.defaultRole || 'app:tiny_tickets:service_requester')}</select></div>
          <div class="col-md-4"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderGroupClaim'))}</label><input class="form-control form-control-sm tt-mono" data-idfed-group-claim value="${escapeHtml(provider.groupClaim || 'groups')}"></div>
          <div class="col-md-4"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderPeer'))}</label><input class="form-control form-control-sm tt-mono" data-idfed-peer value="${escapeHtml(provider.peerInstallId || '')}" placeholder="inst_..."></div>
          <div class="col-md-6"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderScopes'))}</label><input class="form-control form-control-sm tt-mono" data-idfed-scopes value="${escapeHtml(Array.isArray(provider.allowedScopes) ? provider.allowedScopes.join(', ') : '')}"></div>
          <div class="col-md-2"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderMaxAge'))}</label><input class="form-control form-control-sm" type="number" min="30" max="3600" data-idfed-max-age value="${escapeHtml(String(provider.maxAssertionAgeSeconds ?? 300))}"></div>
          <div class="col-md-4 d-flex align-items-end"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" data-idfed-auto-provision${provider.autoProvision === false ? '' : ' checked'}><label class="form-check-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderAutoProvision'))}</label></div></div>
          <div class="col-12"><label class="form-label small fw-semibold">${escapeHtml(t('pages.platform.identityFederationProviderRoleMappings'))}</label><textarea class="form-control form-control-sm" rows="2" data-idfed-role-mappings>${escapeHtml(roleMappings)}</textarea></div>
        </div>
      </div>`;
    };
    const modal = openModal({
      title: t('pages.platform.identityFederationModalTitle'),
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: `<div class="alert alert-danger small d-none" data-idfed-error role="alert"></div>
        <p class="small text-body-secondary">${escapeHtml(t('pages.platform.identityFederationModalHelp'))}</p>
        <div class="form-check form-switch mb-3"><input class="form-check-input" type="checkbox" id="idfed-enabled" data-idfed-global-enabled${identity.enabled ? ' checked' : ''}><label class="form-check-label fw-semibold" for="idfed-enabled">${escapeHtml(t('pages.platform.identityFederationAllow'))}</label></div>
        <div id="idfed-providers">${providers.map((provider) => providerHtml(provider)).join('')}</div>
        <button type="button" class="btn btn-sm btn-outline-primary" data-idfed-add><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.platform.identityFederationAddProvider'))}</button>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-primary" data-save-idfed><i class="bi bi-save me-1" aria-hidden="true"></i>${escapeHtml(t('pages.platform.identityFederationSave'))}</button>`,
    });
    const bindRemove = (scope) => {
      scope.querySelectorAll('[data-idfed-remove]').forEach((button) => {
        button.addEventListener('click', () => button.closest('[data-idfed-provider]')?.remove());
      });
    };
    bindRemove(modal.el);
    modal.el.querySelector('[data-idfed-add]').addEventListener('click', () => {
      const host = modal.el.querySelector('#idfed-providers');
      host.insertAdjacentHTML('beforeend', providerHtml());
      bindRemove(host.lastElementChild);
    });
    modal.el.querySelector('[data-save-idfed]').addEventListener('click', async (event) => {
      const button = event.currentTarget;
      const errorEl = modal.el.querySelector('[data-idfed-error]');
      errorEl.classList.add('d-none');
      const providerPayload = Array.from(modal.el.querySelectorAll('[data-idfed-provider]')).map((el) => {
        const roleMappings = {};
        String(el.querySelector('[data-idfed-role-mappings]').value || '').split(/\r?\n/).forEach((line) => {
          const index = line.indexOf('=');
          if (index > 0) {
            const group = line.slice(0, index).trim();
            const role = line.slice(index + 1).trim();
            if (group && role) roleMappings[group] = role;
          }
        });
        const split = (value) => String(value || '').split(',').map((part) => part.trim()).filter(Boolean);
        const provider = {
          id: el.querySelector('[data-idfed-id]').value.trim(),
          label: el.querySelector('[data-idfed-label]').value.trim(),
          enabled: Boolean(el.querySelector('[data-idfed-enabled]').checked),
          issuer: el.querySelector('[data-idfed-issuer]').value.trim(),
          clientId: el.querySelector('[data-idfed-client-id]').value.trim(),
          audience: split(el.querySelector('[data-idfed-audience]').value),
          jwksUri: el.querySelector('[data-idfed-jwks]').value.trim(),
          allowedDomains: split(el.querySelector('[data-idfed-domains]').value),
          defaultRole: el.querySelector('[data-idfed-default-role]').value || 'app:tiny_tickets:service_requester',
          groupClaim: el.querySelector('[data-idfed-group-claim]').value.trim() || 'groups',
          peerInstallId: el.querySelector('[data-idfed-peer]').value.trim(),
          allowedScopes: split(el.querySelector('[data-idfed-scopes]').value),
          maxAssertionAgeSeconds: Number(el.querySelector('[data-idfed-max-age]').value || 300),
          autoProvision: Boolean(el.querySelector('[data-idfed-auto-provision]').checked),
          roleMappings,
        };
        const secret = el.querySelector('[data-idfed-secret]').value;
        if (secret) provider.clientSecret = secret;
        return provider;
      });
      button.disabled = true;
      try {
        await dataSource.saveTenantAuthConfig(overview.tenant.id, {
          identityFederation: {
            enabled: Boolean(modal.el.querySelector('[data-idfed-global-enabled]').checked),
            providers: providerPayload,
          },
        });
        modal.hide();
        toast(t('pages.platform.identityFederationSavedToast'), { type: 'success', title: t('pages.platform.identityFederationSavedTitle') });
        await reloadOverview();
      } catch (error) {
        const fields = error?.fields || {};
        errorEl.textContent = Object.values(fields)[0] || error.message || t('pages.platform.identityFederationSaveFailed');
        errorEl.classList.remove('d-none');
        button.disabled = false;
      }
    });
    modal.show();
  }

  async function openRoleMappingsModal() {
    if (!canOperation('core_platform', 'manage_directory', overview, { capabilityFallback: ['core:admin.auth', 'core:admin.tenant'] })) return;
    let current = null;
    try {
      current = await dataSource.getTenantDirectory(overview.tenant.id);
    } catch (error) {
      toast(error.message || t('pages.platform.directoryLoadFailed'), { type: 'danger', title: t('pages.platform.directoryUnavailableTitle') });
      return;
    }
    if (!current) {
      toast(t('pages.platform.directoryNotConfiguredMessage'), { type: 'info', title: t('pages.platform.directoryNotConfiguredTitle'), delay: 6000 });
      return;
    }
    const roles = (store.state.meta.roles || []).filter((r) => !['core:master_administrator', 'core:platform_administrator', 'core:tenant_administrator'].includes(r.id));
    const roleOptions = roles.map((r) => `<option value="${escapeHtml(r.id)}">${escapeHtml(r.label || r.id)}</option>`).join('');
    const rowHtml = (mapping = {}) => `<div class="d-flex flex-wrap gap-2 align-items-center mb-2" data-mapping-row>
      <input class="form-control form-control-sm flex-grow-1 tt-min-w-220"  data-map-group placeholder="${escapeHtml(t('pages.platform.adGroupPlaceholder'))}" value="${escapeHtml(mapping.group || '')}">
      <select class="form-select form-select-sm tt-max-w-260"  data-map-role><option value="">${escapeHtml(t('pages.platform.selectRole'))}</option>${roleOptions}</select>
      <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-remove-mapping aria-label="${escapeHtml(t('pages.platform.removeMappingAria'))}" title="${escapeHtml(t('pages.platform.removeMappingTitle'))}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    </div>`;
    const modal = openModal({
      title: t('pages.platform.roleMappingsTitle', { tenant: overview.tenant.name }),
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `
        ${renderAlert({ tone: "info", icon: "bi-diagram-2", contentHtml: `<div>${escapeHtml(t('pages.platform.roleMappingsInfoBefore'))}<code>${escapeHtml(current.groupAttribute || 'memberOf')}</code>${escapeHtml(t('pages.platform.roleMappingsInfoAfter'))}</div>` })}
        <div class="small text-body-secondary mb-2">${escapeHtml(t('pages.platform.directoryScopeLabel'))}<span class="tt-mono">${escapeHtml(current.baseDn || '-')}</span>${escapeHtml(t('pages.platform.directoryDefaultRoleLabel'))}<strong>${escapeHtml(current.defaultRole || 'app:tiny_tickets:service_requester')}</strong></div>
        <div data-mapping-rows>${(current.roleMappings || []).map(rowHtml).join('') || rowHtml({})}</div>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-add-mapping><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.platform.addMapping'))}</button>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-primary" data-save-mappings><i class="bi bi-check2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.platform.saveMappings'))}</button>`,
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
        const savedBody = rows.length === 1
          ? t('pages.platform.roleMappingsSavedOne', { count: rows.length, tenant: overview.tenant.name })
          : t('pages.platform.roleMappingsSavedMany', { count: rows.length, tenant: overview.tenant.name });
        toast(savedBody, { type: 'success', title: t('pages.platform.roleMappingsSavedTitle') });
        modal.hide();
      } catch (error) {
        toast(error.message || t('pages.platform.roleMappingsSaveFailed'), { type: 'danger', title: t('pages.routing.saveFailedTitle') });
        save.disabled = false;
      }
    });
    modal.show();
  }

  function showCredentialSecret(result, rotated = false) {
    const credential = result.credential || {};
    const modal = openModal({
      title: rotated ? t('pages.platform.credentialRotatedTitle') : t('pages.platform.credentialCreatedTitle'),
      size: 'modal-lg',
      bodyHtml: `${renderAlert({ tone: "warning", icon: "bi-exclamation-triangle", contentHtml: escapeHtml(t('pages.platform.credentialSecretWarning')) })}
        <dl class="tt-info-list">
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.platform.fieldName'))}</dt><dd>${escapeHtml(credential.name || '')}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.platform.fieldProvider'))}</dt><dd>${escapeHtml(providerLabel(credential.provider || ''))}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.platform.fieldServiceActor'))}</dt><dd>${credential.actorless ? escapeHtml(t('ui.platformWidgets.actorlessPrincipal')) : escapeHtml(credential.serviceUserName || credential.serviceUserId || '-')}</dd></div>
        </dl>
        <div class="mb-2"><label class="form-label small fw-semibold" for="credential-client-id">${escapeHtml(t('pages.platform.clientId'))}</label><input class="form-control form-control-sm tt-mono" id="credential-client-id" readonly value="${escapeHtml(result.clientId || credential.clientId || credential.id || '')}"></div>
        <div class="mb-2"><label class="form-label small fw-semibold" for="credential-client-secret">${escapeHtml(t('pages.platform.clientSecret'))}</label><input class="form-control form-control-sm tt-mono" id="credential-client-secret" readonly value="${escapeHtml(result.clientSecret || '')}"></div>
        <p class="small text-body-secondary mb-0">${escapeHtml(t('pages.platform.exchangeAtBefore'))}<span class="tt-mono">POST /api/platform/app-tokens/client-credentials</span>${escapeHtml(t('pages.platform.exchangeAtWith'))}<span class="tt-mono">clientId</span>${escapeHtml(t('pages.platform.exchangeAtAnd'))}<span class="tt-mono">clientSecret</span>${escapeHtml(t('pages.platform.exchangeAtAfter'))}</p>`,
      footerHtml: `<button type="button" class="btn btn-primary" data-bs-dismiss="modal">${escapeHtml(t('domain.improvement.action.done'))}</button>`,
    });
    modal.show();
  }

  function showFederationBootstrapSecret(result) {
    const peer = result.peer || {};
    const credential = result.bootstrapCredential || {};
    const modal = openModal({
      title: t('pages.platform.federationBootstrapTitle'),
      size: 'modal-lg',
      bodyHtml: `${renderAlert({ tone: "warning", icon: "bi-exclamation-triangle", contentHtml: escapeHtml(t('pages.platform.federationBootstrapWarning')) })}
        <dl class="tt-info-list">
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.platform.fieldName'))}</dt><dd>${escapeHtml(peer.name || '')}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('pages.platform.federationInstallId'))}</dt><dd class="tt-mono">${escapeHtml(peer.installId || '')}</dd></div>
        </dl>
        <div class="mb-2"><label class="form-label small fw-semibold" for="peer-bootstrap-client-id">${escapeHtml(t('pages.platform.clientId'))}</label><input class="form-control form-control-sm tt-mono" id="peer-bootstrap-client-id" readonly value="${escapeHtml(credential.clientId || '')}"></div>
        <div class="mb-2"><label class="form-label small fw-semibold" for="peer-bootstrap-client-secret">${escapeHtml(t('pages.platform.clientSecret'))}</label><input class="form-control form-control-sm tt-mono" id="peer-bootstrap-client-secret" readonly value="${escapeHtml(credential.clientSecret || '')}"></div>
        <p class="small text-body-secondary mb-0">${escapeHtml(t('pages.platform.federationBootstrapHelp'))}</p>`,
      footerHtml: `<button type="button" class="btn btn-primary" data-bs-dismiss="modal">${escapeHtml(t('domain.improvement.action.done'))}</button>`,
    });
    modal.show();
  }

  function openCreateFederationPeerModal() {
    const apps = (overview.apps || []).filter((app) => app.id);
    if (!apps.length) {
      toast(t('pages.platform.federationNoApps'), { type: 'info', title: t('ui.platformWidgets.federationPeersTitle') });
      return;
    }
    const appOptions = apps.map((app) => `<option value="${escapeHtml(app.id)}">${escapeHtml(app.brand || app.label || app.id)}</option>`).join('');
    const defaultCalling = apps.some((app) => app.id === 'scope_crepe') ? 'scope_crepe' : apps[0].id;
    const defaultProvider = apps.some((app) => app.id === 'tiny_tickets') ? 'tiny_tickets' : apps[0].id;
    const modal = openModal({
      title: t('pages.platform.federationNewPeerTitle'),
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: `<div class="alert alert-danger small d-none" data-federation-peer-error role="alert"></div>
        <div class="row g-2">
          <div class="col-md-6"><label class="form-label small fw-semibold" for="federation-peer-name">${escapeHtml(t('pages.platform.fieldName'))}</label><input class="form-control form-control-sm" id="federation-peer-name" placeholder="${escapeHtml(t('pages.platform.federationPeerNamePlaceholder'))}"></div>
          <div class="col-md-3"><label class="form-label small fw-semibold" for="federation-peer-direction">${escapeHtml(t('pages.platform.federationDirection'))}</label><select class="form-select form-select-sm" id="federation-peer-direction"><option value="outbound">${escapeHtml(t('ui.platformWidgets.federationDirectionOutbound'))}</option><option value="inbound">${escapeHtml(t('ui.platformWidgets.federationDirectionInbound'))}</option></select></div>
          <div class="col-md-3"><label class="form-label small fw-semibold" for="federation-peer-api-version">${escapeHtml(t('pages.platform.federationApiVersion'))}</label><input class="form-control form-control-sm tt-mono" id="federation-peer-api-version" value="v1" readonly></div>
          <div class="col-md-6"><label class="form-label small fw-semibold" for="federation-peer-install">${escapeHtml(t('pages.platform.federationInstallId'))}</label><input class="form-control form-control-sm tt-mono" id="federation-peer-install" placeholder="inst_..."></div>
          <div class="col-md-6"><label class="form-label small fw-semibold" for="federation-peer-base-url">${escapeHtml(t('pages.platform.federationBaseUrl'))}</label><input class="form-control form-control-sm tt-mono" id="federation-peer-base-url" placeholder="https://remote.example"></div>
          <div class="col-md-6"><label class="form-label small fw-semibold" for="federation-peer-calling">${escapeHtml(t('pages.platform.federationCallingApp'))}</label><select class="form-select form-select-sm" id="federation-peer-calling">${appOptions}</select></div>
          <div class="col-md-6"><label class="form-label small fw-semibold" for="federation-peer-provider">${escapeHtml(t('pages.platform.federationProviderApp'))}</label><select class="form-select form-select-sm" id="federation-peer-provider">${appOptions}</select></div>
          <div class="col-md-6"><label class="form-label small fw-semibold" for="federation-peer-remote-tenant-id">${escapeHtml(t('pages.platform.federationRemoteTenantId'))}</label><input class="form-control form-control-sm tt-mono" id="federation-peer-remote-tenant-id" placeholder="ten_..."></div>
          <div class="col-md-6"><label class="form-label small fw-semibold" for="federation-peer-remote-tenant-slug">${escapeHtml(t('pages.platform.federationRemoteTenantSlug'))}</label><input class="form-control form-control-sm tt-mono" id="federation-peer-remote-tenant-slug" placeholder="remote-tenant"></div>
          <div class="col-12"><label class="form-label small fw-semibold" for="federation-peer-allowed-hosts">${escapeHtml(t('pages.platform.federationAllowedHosts'))}</label><input class="form-control form-control-sm tt-mono" id="federation-peer-allowed-hosts" placeholder="central.example, *.example"><div class="form-text">${escapeHtml(t('pages.platform.federationAllowedHostsHelp'))}</div></div>
          <div class="col-12"><div class="small fw-semibold mb-1">${escapeHtml(t('pages.platform.allowedScopes'))}</div><div class="d-flex flex-wrap gap-3" id="federation-peer-scopes"></div></div>
          <div class="col-12" data-federation-outbound-fields>
            <div class="border-top pt-2 mt-2"><div class="small fw-semibold mb-1">${escapeHtml(t('pages.platform.federationOutboundCredentials'))}</div>
              <div class="row g-2">
                <div class="col-md-6"><label class="form-label small fw-semibold" for="federation-peer-client-id">${escapeHtml(t('pages.platform.clientId'))}</label><input class="form-control form-control-sm tt-mono" id="federation-peer-client-id" autocomplete="off"></div>
                <div class="col-md-6"><label class="form-label small fw-semibold" for="federation-peer-client-secret">${escapeHtml(t('pages.platform.clientSecret'))}</label><input class="form-control form-control-sm tt-mono" id="federation-peer-client-secret" type="password" autocomplete="new-password"></div>
              </div>
              <div class="form-text">${escapeHtml(t('pages.platform.federationOutboundCredentialsHelp'))}</div>
            </div>
          </div>
          <div class="col-12 d-none" data-federation-inbound-fields>
            <div class="border-top pt-2 mt-2">
              <div class="form-check"><input class="form-check-input" type="checkbox" id="federation-peer-bootstrap" checked><label class="form-check-label small fw-semibold" for="federation-peer-bootstrap">${escapeHtml(t('pages.platform.federationBootstrap'))}</label><div class="form-text">${escapeHtml(t('pages.platform.federationBootstrapOptionHelp'))}</div></div>
              <div class="mt-2"><label class="form-label small fw-semibold" for="federation-peer-credential-ref">${escapeHtml(t('pages.platform.federationCredentialRef'))}</label><input class="form-control form-control-sm tt-mono" id="federation-peer-credential-ref" placeholder="appcred_..."><div class="form-text">${escapeHtml(t('pages.platform.federationCredentialRefHelp'))}</div></div>
            </div>
          </div>
          <div class="col-12"><div class="form-check"><input class="form-check-input" type="checkbox" id="federation-peer-active" checked><label class="form-check-label small fw-semibold" for="federation-peer-active">${escapeHtml(t('pages.platform.federationActive'))}</label></div></div>
        </div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-primary" data-save-federation-peer><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.platform.federationCreateSubmit'))}</button>`,
    });
    const callingSelect = modal.el.querySelector('#federation-peer-calling');
    const providerSelect = modal.el.querySelector('#federation-peer-provider');
    const directionSelect = modal.el.querySelector('#federation-peer-direction');
    const bootstrapCheck = modal.el.querySelector('#federation-peer-bootstrap');
    const credentialRefInput = modal.el.querySelector('#federation-peer-credential-ref');
    callingSelect.value = defaultCalling;
    providerSelect.value = defaultProvider;
    const renderScopes = () => {
      const calling = apps.find((app) => app.id === callingSelect.value);
      const provider = apps.find((app) => app.id === providerSelect.value);
      const exposed = Array.isArray(provider?.manifest?.exposedScopes) ? provider.manifest.exposedScopes : [];
      const grants = Array.isArray(calling?.manifest?.requestedGrants) ? calling.manifest.requestedGrants : [];
      const requested = Array.isArray(grants.find((grant) => (grant.app || grant.provider) === provider?.id)?.scopes)
        ? grants.find((grant) => (grant.app || grant.provider) === provider?.id).scopes
        : [];
      const available = requested.length ? exposed.filter((scope) => requested.includes(scope)) : exposed;
      modal.el.querySelector('#federation-peer-scopes').innerHTML = available.length
        ? available.map((scope, index) => `<div class="form-check small"><input class="form-check-input" type="checkbox" id="federation-peer-scope-${index}" data-peer-scope value="${escapeHtml(scope)}" checked><label class="form-check-label" for="federation-peer-scope-${index}">${escapeHtml(scope)}</label></div>`).join('')
        : `<span class="small text-body-secondary">${escapeHtml(t('pages.platform.noScopesAvailable'))}</span>`;
    };
    const syncMode = () => {
      const outbound = directionSelect.value === 'outbound';
      modal.el.querySelector('[data-federation-outbound-fields]').classList.toggle('d-none', !outbound);
      modal.el.querySelector('[data-federation-inbound-fields]').classList.toggle('d-none', outbound);
      credentialRefInput.disabled = !outbound && bootstrapCheck.checked;
      if (!outbound && bootstrapCheck.checked) credentialRefInput.value = '';
    };
    renderScopes();
    syncMode();
    callingSelect.addEventListener('change', renderScopes);
    providerSelect.addEventListener('change', renderScopes);
    directionSelect.addEventListener('change', syncMode);
    bootstrapCheck.addEventListener('change', syncMode);
    modal.el.querySelector('[data-save-federation-peer]').addEventListener('click', async (event) => {
      const button = event.currentTarget;
      const errorEl = modal.el.querySelector('[data-federation-peer-error]');
      errorEl.classList.add('d-none');
      const direction = directionSelect.value;
      const allowedHosts = String(modal.el.querySelector('#federation-peer-allowed-hosts').value || '')
        .split(',').map((host) => host.trim()).filter(Boolean);
      const scopes = Array.from(modal.el.querySelectorAll('[data-peer-scope]:checked')).map((input) => input.value);
      const payload = {
        name: modal.el.querySelector('#federation-peer-name').value.trim(),
        installId: modal.el.querySelector('#federation-peer-install').value.trim(),
        baseUrl: modal.el.querySelector('#federation-peer-base-url').value.trim(),
        direction,
        callingApp: callingSelect.value,
        providerApp: providerSelect.value,
        remoteTenantId: modal.el.querySelector('#federation-peer-remote-tenant-id').value.trim(),
        remoteTenantSlug: modal.el.querySelector('#federation-peer-remote-tenant-slug').value.trim(),
        allowedHosts,
        allowedScopes: scopes,
        active: Boolean(modal.el.querySelector('#federation-peer-active').checked),
        apiVersion: 'v1',
      };
      if (direction === 'inbound') {
        payload.bootstrap = Boolean(bootstrapCheck.checked);
        if (!payload.bootstrap) payload.credentialRef = credentialRefInput.value.trim();
      } else {
        payload.credentials = {
          clientId: modal.el.querySelector('#federation-peer-client-id').value.trim(),
          clientSecret: modal.el.querySelector('#federation-peer-client-secret').value.trim(),
        };
      }
      button.disabled = true;
      try {
        const result = await dataSource.createFederationPeer(payload);
        modal.hide();
        if (result.bootstrapCredential) {
          showFederationBootstrapSecret(result);
        }
        await reloadOverview();
        toast(t('pages.platform.federationCreatedToast', { name: result.peer?.name || payload.name }), { type: 'success', title: t('pages.platform.federationCreatedTitle') });
      } catch (error) {
        const fields = error?.fields || {};
        errorEl.textContent = Object.values(fields)[0] || error.message || t('pages.platform.federationCreateFailed');
        errorEl.classList.remove('d-none');
        button.disabled = false;
      }
    });
    modal.show();
  }

  function openRotateOutboundPeerModal(peer) {
    const modal = openModal({
      title: t('pages.platform.federationRotateTitle', { name: peer.name || peer.installId || '' }),
      size: 'modal-lg',
      bodyHtml: `<div class="alert alert-danger small d-none" data-federation-peer-error role="alert"></div>
        <p class="small text-body-secondary">${escapeHtml(t('pages.platform.federationRotateHelp'))}</p>
        <div class="mb-2"><label class="form-label small fw-semibold" for="federation-rotate-client-id">${escapeHtml(t('pages.platform.clientId'))}</label><input class="form-control form-control-sm tt-mono" id="federation-rotate-client-id" value="${escapeHtml(peer.credentialRef || '')}" autocomplete="off"></div>
        <div class="mb-2"><label class="form-label small fw-semibold" for="federation-rotate-client-secret">${escapeHtml(t('pages.platform.clientSecret'))}</label><input class="form-control form-control-sm tt-mono" id="federation-rotate-client-secret" type="password" autocomplete="new-password"></div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-primary" data-save-federation-rotate>${escapeHtml(t('pages.platform.federationRotateSubmit'))}</button>`,
    });
    modal.el.querySelector('[data-save-federation-rotate]').addEventListener('click', async (event) => {
      const button = event.currentTarget;
      const errorEl = modal.el.querySelector('[data-federation-peer-error]');
      errorEl.classList.add('d-none');
      const clientId = modal.el.querySelector('#federation-rotate-client-id').value.trim();
      const clientSecret = modal.el.querySelector('#federation-rotate-client-secret').value.trim();
      button.disabled = true;
      try {
        await dataSource.rotateFederationPeerCredential(peer.id, { credentials: { clientId, clientSecret } });
        modal.hide();
        await reloadOverview();
        toast(t('pages.platform.federationRotatedToast'), { type: 'success', title: t('pages.platform.federationRotatedTitle') });
      } catch (error) {
        const fields = error?.fields || {};
        errorEl.textContent = Object.values(fields)[0] || error.message || t('pages.platform.federationRotateFailed');
        errorEl.classList.remove('d-none');
        button.disabled = false;
      }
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
      toast(t('pages.platform.noGrantedScopesMessage'), { type: 'info', title: t('pages.platform.noGrantedScopesTitle') });
      return;
    }
    const accounts = Array.isArray(overview.serviceAccounts) ? overview.serviceAccounts : [];
    const accountOptions = accounts.map((account) => `<option value="${escapeHtml(account.id)}">${escapeHtml(account.name || account.email || account.id)} - ${escapeHtml(account.email || '')}</option>`).join('');
    const providerOptions = providers.map((provider) => `<option value="${escapeHtml(provider.id)}">${escapeHtml(provider.label)}</option>`).join('');
    const modal = openModal({
      title: t('pages.platform.newCredentialTitle', { app: app.brand || app.label || app.id }),
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `<div class="alert alert-danger small d-none" data-credential-error role="alert"></div>
        <div class="mb-3"><label class="form-label small fw-semibold" for="credential-name">${escapeHtml(t('pages.platform.credentialName'))}</label><input class="form-control form-control-sm" id="credential-name" placeholder="${escapeHtml(t('pages.platform.credentialNamePlaceholder'))}"></div>
        <div class="mb-3"><label class="form-label small fw-semibold" for="credential-provider">${escapeHtml(t('pages.platform.providerApp'))}</label><select class="form-select form-select-sm" id="credential-provider">${providerOptions}</select></div>
        <div class="form-check mb-3"><input class="form-check-input" type="checkbox" id="credential-actorless" data-credential-actorless><label class="form-check-label small fw-semibold" for="credential-actorless">${escapeHtml(t('pages.platform.actorlessCredential'))}</label><div class="form-text">${escapeHtml(t('pages.platform.actorlessCredentialHelp'))}</div></div>
        <div class="mb-3"><label class="form-label small fw-semibold" for="credential-service-user">${escapeHtml(t('pages.platform.serviceAccountActor'))}</label><select class="form-select form-select-sm" id="credential-service-user"${accounts.length ? '' : ' disabled'}><option value="">${escapeHtml(t(accounts.length ? 'pages.platform.selectServiceAccount' : 'pages.platform.createServiceAccountFirst'))}</option>${accountOptions}</select><div class="form-text">${escapeHtml(t('pages.platform.serviceAccountHelp'))}</div></div>
        <div class="mb-2"><div class="small fw-semibold mb-1">${escapeHtml(t('pages.platform.allowedScopes'))}</div><div class="d-flex flex-wrap gap-3" id="credential-scopes"></div></div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-primary" data-save-app-credential><i class="bi bi-key me-1" aria-hidden="true"></i>${escapeHtml(t('pages.platform.createCredential'))}</button>`,
    });
    const renderScopes = () => {
      const provider = modal.el.querySelector('#credential-provider').value;
      const scopes = providers.find((row) => row.id === provider)?.scopes || [];
      modal.el.querySelector('#credential-scopes').innerHTML = scopes.length
        ? scopes.map((scope, index) => `<div class="form-check small"><input class="form-check-input" type="checkbox" id="credential-scope-${index}" data-credential-scope value="${escapeHtml(scope)}" checked><label class="form-check-label" for="credential-scope-${index}">${escapeHtml(scope)}</label></div>`).join('')
        : `<span class="small text-body-secondary">${escapeHtml(t('pages.platform.noScopesAvailable'))}</span>`;
    };
    renderScopes();
    modal.el.querySelector('#credential-provider').addEventListener('change', renderScopes);
    const actorlessCheck = modal.el.querySelector('[data-credential-actorless]');
    const serviceSelect = modal.el.querySelector('#credential-service-user');
    actorlessCheck.addEventListener('change', () => {
      serviceSelect.disabled = actorlessCheck.checked || !accounts.length;
      if (actorlessCheck.checked) serviceSelect.value = '';
    });
    modal.el.querySelector('[data-save-app-credential]').addEventListener('click', async (event) => {
      const button = event.currentTarget;
      const errorEl = modal.el.querySelector('[data-credential-error]');
      errorEl.classList.add('d-none');
      const scopes = Array.from(modal.el.querySelectorAll('[data-credential-scope]:checked')).map((input) => input.value);
      const actorless = Boolean(actorlessCheck.checked);
      const payload = {
        name: modal.el.querySelector('#credential-name').value.trim(),
        providerApp: modal.el.querySelector('#credential-provider').value,
        scopes,
      };
      if (actorless) {
        payload.actorless = true;
      } else {
        payload.serviceUserId = modal.el.querySelector('#credential-service-user').value;
      }
      button.disabled = true;
      try {
        const result = await dataSource.createPlatformAppCredential(app.id, payload);
        modal.hide();
        showCredentialSecret(result, false);
        await reloadOverview();
        toast(t('pages.platform.credentialCreatedToast', { name: result.credential?.name || payload.name }), { type: 'success', title: t('pages.platform.credentialCreatedToastTitle') });
      } catch (error) {
        const fields = error?.fields || {};
        errorEl.textContent = Object.values(fields)[0] || error.message || t('pages.platform.credentialCreateFailed');
        errorEl.classList.remove('d-none');
        button.disabled = false;
      }
    });
    modal.show();
  }

  async function openDirectoryConfig() {
    if (!canOperation('core_platform', 'manage_directory', overview, { capabilityFallback: ['core:admin.auth', 'core:admin.tenant'] })) return;
    let current;
    try {
      current = await dataSource.getTenantDirectory(overview.tenant.id);
    } catch (error) {
      toast(error.message || t('pages.platform.directoryLoadFailed'), { type: 'danger', title: t('pages.platform.directoryUnavailableTitle') });
      return;
    }
    try {
      const saved = await openFormModal({
        title: t('pages.platform.directoryModalTitle', { tenant: overview.tenant.name }),
        formName: 'directory',
        size: 'modal-xl',
        values: directoryFormValues(current),
        context: { isCreate: !current },
        submitLabel: t('pages.platform.saveDirectory'),
        busyLabel: t('pages.platform.savingDirectory'),
        onSubmit: async (payload) => dataSource.saveTenantDirectory(overview.tenant.id, payload),
      });
      if (saved) {
        toast(t('pages.platform.directorySavedToast', { tenant: overview.tenant.name }), { type: 'success', title: t('pages.platform.directorySavedTitle') });
        await reloadOverview();
      }
    } catch (error) {
      toast(Object.values(error?.fields || {})[0] || error.message || t('pages.platform.directorySaveFailed'), { type: 'danger', title: t('pages.platform.directoryFailedTitle') });
    }
  }

  async function syncDirectoryGroups(button) {
    const resultEl = shell.contentEl.querySelector('[data-directory-test-result]');
    if (resultEl) resultEl.innerHTML = `<div class="small text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.platform.refreshingDirectoryGroups'))}</div>`;
    button.disabled = true;
    try {
      const result = await dataSource.syncTenantDirectoryGroups(overview.tenant.id);
      const failed = Number(result?.failed || 0);
      const errors = Array.isArray(result?.errors) ? result.errors : [];
      if (resultEl) {
        const synced = String(result?.synced ?? 0);
        const processed = String(result?.processed ?? 0);
        const summary = failed
          ? t('pages.platform.refreshedUsersWithFailures', { synced, processed, failed: String(failed) })
          : t('pages.platform.refreshedUsersOk', { synced, processed });
        resultEl.innerHTML = renderAlert({ tone: failed ? 'warning' : 'success', icon: failed ? 'bi-exclamation-triangle' : 'bi-check2-circle', role: 'status', className: 'mb-0', dataAttrs: { 'data-directory-sync-result': '' }, contentHtml: `${escapeHtml(summary)}${errors.length ? `<ul class="mb-0 mt-1 ps-3">${errors.slice(0, 5).map((err) => `<li><span class="tt-mono">${escapeHtml(err.email || err.userId || '')}</span>: ${escapeHtml(err.message || t('pages.platform.directoryRefreshFailedMessage'))}</li>`).join('')}</ul>` : ''}` });
      }
      toast(failed ? t('pages.platform.directorySyncFailedToast', { failed }) : t('pages.platform.directorySyncSuccessToast'), { type: failed ? 'warning' : 'success', title: t('pages.platform.directorySyncTitle') });
      await reloadOverview();
    } catch (error) {
      const fields = error?.fields || {};
      const message = Object.values(fields)[0] || error.message || t('pages.platform.directoryRefreshFailed');
      if (resultEl) resultEl.innerHTML = renderAlert({ tone: "danger", icon: "bi-exclamation-triangle", role: "alert", className: "mb-0", contentHtml: `${escapeHtml(message)}` });
      toast(message, { type: 'danger', title: t('pages.platform.directorySyncFailedTitle') });
    } finally {
      if (button.isConnected) button.disabled = false;
    }
  }

  async function testDirectory(button) {
    const resultEl = shell.contentEl.querySelector('[data-directory-test-result]');
    if (!resultEl) return;
    button.disabled = true;
    resultEl.innerHTML = `<div class="small text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.platform.testingDirectory'))}</div>`;
    try {
      const result = await dataSource.testTenantDirectory(overview.tenant.id);
      const ok = Boolean(result?.ok);
      resultEl.innerHTML = renderAlert({ tone: ok ? 'success' : 'danger', icon: ok ? 'bi-check2-circle' : 'bi-exclamation-triangle', role: ok ? 'status' : 'alert', className: 'mb-0', contentHtml: `${escapeHtml(result?.message || t(ok ? 'pages.platform.connectionSuccessful' : 'pages.platform.connectionFailed'))}` });
    } catch (error) {
      const fields = error?.fields || {};
      resultEl.innerHTML = renderAlert({ tone: "danger", icon: "bi-exclamation-triangle", role: "alert", className: "mb-0", contentHtml: `${escapeHtml(Object.values(fields)[0] || error.message || t('pages.platform.directoryTestFailed'))}` });
    } finally {
      button.disabled = false;
    }
  }

  async function openSwitchLocalModal() {
    let users = [];
    try {
      users = (await dataSource.listUsers()).rows || [];
    } catch (error) {
      toast(error.message || t('pages.platform.tenantAdminsLoadFailed'), { type: 'danger', title: t('pages.platform.cannotSwitchBackendTitle') });
      return;
    }
    const candidates = users.filter((user) => user.active && !user.apiOnly && user.accountType !== 'service'
      && Array.isArray(user.roles) && user.roles.includes('core:tenant_administrator'));
    const options = candidates.map((user) => `<option value="${escapeHtml(user.email)}">${escapeHtml(user.name)} - ${escapeHtml(user.email)}</option>`).join('');
    const modal = openModal({
      title: t('pages.platform.switchLocalTitle', { tenant: overview.tenant.name }),
      size: 'modal-lg',
      bodyHtml: `${renderAlert({ tone: "warning", icon: "bi-exclamation-triangle", contentHtml: `<div>${escapeHtml(t('pages.platform.switchLocalWarning'))}</div>` })}
        <div class="alert alert-danger small d-none" data-switch-local-error role="alert"></div>
        ${candidates.length ? '' : renderAlert({ tone: "info", icon: "bi-info-circle", contentHtml: escapeHtml(t('pages.platform.noActiveTenantAdmins')) })}
        <div class="mb-3"><label class="form-label fw-semibold" for="auth-local-admin">${escapeHtml(t('pages.platform.keepLocalAccessLabel'))}</label>
          <select class="form-select" id="auth-local-admin"${candidates.length ? '' : ' disabled'}>${options || `<option value="">${escapeHtml(t('pages.platform.noActiveTenantAdminOption'))}</option>`}</select>
        </div>
        <div class="mb-3"><label class="form-label fw-semibold" for="auth-local-password">${escapeHtml(t('pages.platform.newLocalPassword'))}</label>
          <input class="form-control" type="password" id="auth-local-password" autocomplete="new-password" placeholder="${escapeHtml(t('pages.platform.passwordPlaceholder'))}">
          <div class="form-text">${escapeHtml(t('pages.platform.localPasswordHelp'))}</div>
        </div>
        <div class="mb-2"><label class="form-label fw-semibold" for="auth-local-password-confirm">${escapeHtml(t('pages.platform.confirmLocalPassword'))}</label>
          <input class="form-control" type="password" id="auth-local-password-confirm" autocomplete="new-password">
        </div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('catalogue.fields.cancel'))}</button><button type="button" class="btn btn-primary" data-switch-local-save${candidates.length ? '' : ' disabled'}><i class="bi bi-person-lock me-1" aria-hidden="true"></i>${escapeHtml(t('pages.platform.switchLocalSubmit'))}</button>`,
    });
    modal.el.querySelector('[data-switch-local-save]').addEventListener('click', async (event) => {
      const button = event.currentTarget;
      const errorEl = modal.el.querySelector('[data-switch-local-error]');
      errorEl.classList.add('d-none');
      const adminEmail = modal.el.querySelector('#auth-local-admin').value;
      const adminPassword = modal.el.querySelector('#auth-local-password').value;
      const confirmPassword = modal.el.querySelector('#auth-local-password-confirm').value;
      if (adminPassword !== confirmPassword) {
        errorEl.textContent = t('pages.platform.passwordMismatch');
        errorEl.classList.remove('d-none');
        return;
      }
      button.disabled = true;
      try {
        await dataSource.switchTenantAuthBackend(overview.tenant.id, { backend: 'local', adminEmail, adminPassword });
        modal.hide();
        toast(t('pages.platform.switchedToLocalToast', { tenant: overview.tenant.name }), { type: 'success', title: t('pages.platform.authBackendSwitchedTitle') });
        await reloadOverview();
      } catch (error) {
        const fields = error?.fields || {};
        errorEl.textContent = Object.values(fields)[0] || error.message || t('pages.platform.switchLocalFailed');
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
    if (action === 'configure-quotas') {
      button.disabled = true;
      await openQuotaConfig();
      if (button.isConnected) button.disabled = false;
      return;
    }
    if (action === 'configure-auth-security') {
      button.disabled = true;
      await openAuthSecurityConfig();
      if (button.isConnected) button.disabled = false;
      return;
    }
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
        toast(t('pages.platform.switchedToLdapToast', { tenant: overview.tenant.name }), { type: 'success', title: t('pages.platform.authBackendSwitchedTitle') });
        await reloadOverview();
      } catch (error) {
        button.disabled = false;
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error.message || t('pages.platform.switchAuthBackendFailed'), { type: 'danger' });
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
    if (action === 'configure-identity-federation') {
      button.disabled = true;
      await openIdentityFederationModal();
      if (button.isConnected) button.disabled = false;
      return;
    }
    if (action === 'new-federation-peer') {
      openCreateFederationPeerModal();
      return;
    }
    if (action === 'handshake-federation-peer') {
      button.disabled = true;
      try {
        await dataSource.handshakeFederationPeer(button.dataset.peerId || '');
        await reloadOverview();
        toast(t('pages.platform.federationHandshakeToast'), { type: 'success', title: t('pages.platform.federationHandshakeTitle') });
      } catch (error) {
        button.disabled = false;
        toast(error.message || t('pages.platform.federationHandshakeFailed'), { type: 'danger', title: t('pages.platform.federationHandshakeTitle') });
      }
      return;
    }
    if (action === 'rotate-federation-peer') {
      const peer = (overview.federationPeers || []).find((row) => row.id === button.dataset.peerId);
      if (!peer) return;
      if (peer.direction === 'outbound') {
        openRotateOutboundPeerModal(peer);
        return;
      }
      button.disabled = true;
      try {
        const result = await dataSource.rotateFederationPeerCredential(peer.id, {});
        if (result.bootstrapCredential) showFederationBootstrapSecret(result);
        await reloadOverview();
        toast(t('pages.platform.federationRotatedToast'), { type: 'success', title: t('pages.platform.federationRotatedTitle') });
      } catch (error) {
        button.disabled = false;
        toast(error.message || t('pages.platform.federationRotateFailed'), { type: 'danger', title: t('pages.platform.federationRotatedTitle') });
      }
      return;
    }
    if (action === 'toggle-federation-peer') {
      const peer = (overview.federationPeers || []).find((row) => row.id === button.dataset.peerId);
      if (!peer) return;
      button.disabled = true;
      try {
        await dataSource.updateFederationPeer(peer.id, { active: !(peer.active !== false) });
        await reloadOverview();
        toast(t('pages.platform.federationUpdatedToast'), { type: 'success', title: t('pages.platform.federationUpdatedTitle') });
      } catch (error) {
        button.disabled = false;
        toast(error.message || t('pages.platform.federationUpdateFailed'), { type: 'danger' });
      }
      return;
    }
    if (action === 'delete-federation-peer') {
      const peer = (overview.federationPeers || []).find((row) => row.id === button.dataset.peerId);
      if (!peer) return;
      const confirmed = await confirmDialog({
        title: t('pages.platform.federationDeleteConfirmTitle'),
        message: t('pages.platform.federationDeleteConfirmMessage', { name: peer.name || peer.installId || '' }),
        confirmLabel: t('pages.platform.federationDeleteSubmit'),
        variant: 'danger',
        iconName: 'bi-trash',
      });
      if (!confirmed) return;
      button.disabled = true;
      try {
        await dataSource.deleteFederationPeer(peer.id);
        await reloadOverview();
        toast(t('pages.platform.federationDeletedToast'), { type: 'success', title: t('pages.platform.federationDeletedTitle') });
      } catch (error) {
        button.disabled = false;
        toast(error.message || t('pages.platform.federationDeleteFailed'), { type: 'danger' });
      }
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
        toast(t('pages.platform.credentialRotatedToast'), { type: 'success', title: t('pages.platform.credentialRotatedToastTitle') });
      } catch (error) {
        button.disabled = false;
        toast(error.message || t('pages.platform.credentialRotateFailed'), { type: 'danger' });
      }
      return;
    }
    if (action === 'revoke-app-credential') {
      button.disabled = true;
      try {
        await dataSource.revokePlatformAppCredential(button.dataset.appId, button.dataset.credentialId);
        await reloadOverview();
        toast(t('pages.platform.credentialRevokedToast'), { type: 'success', title: t('pages.platform.credentialRevokedToastTitle') });
      } catch (error) {
        button.disabled = false;
        toast(error.message || t('pages.platform.credentialRevokeFailed'), { type: 'danger' });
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
        toast(t('pages.platform.grantsSavedToast', { appId, provider }), { type: 'success', title: t('pages.platform.grantsUpdatedTitle') });
      } catch (error) {
        button.disabled = false;
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error.message || t('pages.platform.grantsUpdateFailed'), { type: 'danger' });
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
        toast(t(enable ? 'pages.platform.pluginEnabledToast' : 'pages.platform.pluginDisabledToast', { plugin: pluginId }), { type: 'success', title: t('pages.platform.appConfigUpdatedTitle') });
      } catch (error) {
        button.disabled = false;
        toast(error.message || t('pages.platform.appConfigUpdateFailed'), { type: 'danger' });
      }
      return;
    }

  });
}
