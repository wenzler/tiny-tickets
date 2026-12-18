/**
 * Setup hub (sprocket app in the application rail): shared authentication
 * handler summary, app/plugin manifest configuration and the signed-in user's
 * main-app selection. Admin actions are gated by server-provided permissions.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast } from '../core/dom.js';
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
  const manageLink = overview.permissions?.canManageDirectory
    ? '<a class="btn btn-outline-secondary btn-sm" href="#/admin/tenants"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>Directory settings</a>'
    : (overview.permissions?.canManagePlugins ? '<a class="btn btn-outline-secondary btn-sm" href="#/admin/users"><i class="bi bi-people me-1" aria-hidden="true"></i>Users & roles</a>' : '');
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
    <div class="d-flex flex-wrap gap-2 mt-3">
      ${manageLink}
      <a class="btn btn-outline-secondary btn-sm" href="#/platform/apps"><i class="bi bi-puzzle me-1" aria-hidden="true"></i>Apps &amp; plugins</a>
    </div>`;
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

  shell.contentEl.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-platform-action]');
    if (!button) return;
    const action = button.dataset.platformAction;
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
