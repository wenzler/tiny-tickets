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
import { renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { SECTIONS, authSummaryHtml, grantAuditHtml, appsCardsHtml, overviewHtml, directoryFormValues } from '../ui/platform-widgets.js';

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
      html = `<section class="tt-card" aria-labelledby="platform-auth-title">${renderCardHead({ titleHtml: `<i class="bi bi-shield-lock" aria-hidden="true"></i>Authentication handler`, subtitleHtml: `The shell authenticates users and plugins share the resulting user and tenant context.`, headingId: "platform-auth-title" })}<div class="tt-card-body pt-1">${authSummaryHtml(overview)}</div></section>`;
    } else if (section === '/apps') {
      const canManage = Boolean(overview.permissions?.canManagePlugins);
      html = `${canManage ? '' : renderAlert({ tone: "info", icon: "bi-info-circle", contentHtml: "Only master administrators or tenant administrators can enable or disable workspace plugins." })}${appsCardsHtml(overview)}${grantAuditHtml(overview)}`;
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
      <input class="form-control form-control-sm flex-grow-1 tt-min-w-220"  data-map-group placeholder="AD group name or DN (e.g. TinyTickets-Agents)" value="${escapeHtml(mapping.group || '')}">
      <select class="form-select form-select-sm tt-max-w-260"  data-map-role><option value="">Select role…</option>${roleOptions}</select>
      <button type="button" class="btn btn-sm btn-outline-danger tt-icon-btn" data-remove-mapping aria-label="Remove mapping" title="Remove"><i class="bi bi-x-lg" aria-hidden="true"></i></button>
    </div>`;
    const modal = openModal({
      title: `AD group → role mappings — ${overview.tenant.name}`,
      size: 'modal-lg',
      scrollable: true,
      bodyHtml: `
        ${renderAlert({ tone: "info", icon: "bi-diagram-2", contentHtml: `<div>When a directory user signs in or is selected by an agent, their <code>${escapeHtml(current.groupAttribute || 'memberOf')}</code> groups are matched against these entries and the mapped tenant roles are applied automatically. Mappings match a full group DN or the group CN/name (case-insensitive). Manual role assignments are preserved. Directory users are never bulk-imported; only users who sign in or are added through an agent action are created. Privileged roles (master/tenant administrator) cannot be mapped here.</div>` })}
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
      bodyHtml: `${renderAlert({ tone: "warning", icon: "bi-exclamation-triangle", contentHtml: `The client secret is shown only once. Store it now; it cannot be retrieved later.` })}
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
        resultEl.innerHTML = renderAlert({ tone: failed ? 'warning' : 'success', icon: failed ? 'bi-exclamation-triangle' : 'bi-check2-circle', role: 'status', className: 'mb-0', dataAttrs: { 'data-directory-sync-result': '' }, contentHtml: `Refreshed ${escapeHtml(String(result?.synced ?? 0))} of ${escapeHtml(String(result?.processed ?? 0))} directory user(s)${failed ? `; ${escapeHtml(String(failed))} failed` : ''}.${errors.length ? `<ul class="mb-0 mt-1 ps-3">${errors.slice(0, 5).map((err) => `<li><span class="tt-mono">${escapeHtml(err.email || err.userId || '')}</span>: ${escapeHtml(err.message || 'Directory refresh failed.')}</li>`).join('')}</ul>` : ''}` });
      }
      toast(failed ? `Directory groups refreshed with ${failed} failure(s).` : 'Directory groups refreshed.', { type: failed ? 'warning' : 'success', title: 'Directory sync' });
      await reloadOverview();
    } catch (error) {
      const fields = error?.fields || {};
      const message = Object.values(fields)[0] || error.message || 'Unable to refresh directory groups.';
      if (resultEl) resultEl.innerHTML = renderAlert({ tone: "danger", icon: "bi-exclamation-triangle", role: "alert", className: "mb-0", contentHtml: `${escapeHtml(message)}` });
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
      resultEl.innerHTML = renderAlert({ tone: ok ? 'success' : 'danger', icon: ok ? 'bi-check2-circle' : 'bi-exclamation-triangle', role: ok ? 'status' : 'alert', className: 'mb-0', contentHtml: `${escapeHtml(result?.message || (ok ? 'Connection successful.' : 'Connection failed.'))}` });
    } catch (error) {
      const fields = error?.fields || {};
      resultEl.innerHTML = renderAlert({ tone: "danger", icon: "bi-exclamation-triangle", role: "alert", className: "mb-0", contentHtml: `${escapeHtml(Object.values(fields)[0] || error.message || 'Directory test failed.')}` });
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
      bodyHtml: `${renderAlert({ tone: "warning", icon: "bi-exclamation-triangle", contentHtml: `<div>Switching to local accounts disables this tenant’s LDAP / Active Directory connection and converts the selected tenant administrator to a local password account. Other directory-sourced accounts will no longer be able to sign in until an administrator re-provisions them as local accounts.</div>` })}
        <div class="alert alert-danger small d-none" data-switch-local-error role="alert"></div>
        ${candidates.length ? '' : renderAlert({ tone: "info", icon: "bi-info-circle", contentHtml: "No active tenant administrator accounts were found. Add or restore one from the directory before switching to local accounts." })}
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
