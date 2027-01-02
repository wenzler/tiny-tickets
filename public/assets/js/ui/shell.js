/**
 * Shared fallback shell and public layout renderer. Authenticated application
 * screens are rendered by the framework runtime from the effective-access
 * projection; page components rendered directly (tests/embeds) use this
 * lightweight generic container without app-specific navigation metadata.
 */
import { dataSource } from '../data/index.js';
import { coreDataSource } from './core/data.js';
import { store } from '../core/store.js';
import { appEnabled, canOperation, hasAnyCapability, hasCapability } from '../core/authorization.js';
import { escapeHtml, initials, toast } from '../core/dom.js';
import { bindThemeToggles } from '../core/theme.js';
import { initNotificationInbox } from './notification-inbox.js';
import { renderTemplate } from './view.js';
import { t, tOptional, getLocale, setLocale, loadCatalog, SUPPORTED_LOCALES } from '../i18n/messages.js';
import { metaLabel } from './meta.js';

function freshAppRoot() {
  const current = document.getElementById('app');
  if (!current) return document.body.appendChild(Object.assign(document.createElement('div'), { id: 'app' }));
  const next = current.cloneNode(true );
  next.innerHTML = '';
  current.replaceWith(next);
  return next;
}

export function localeSelectHtml(className = '') {
  const selected = getLocale();
  return `<select class="${escapeHtml(className)}" data-locale-select aria-label="${escapeHtml(t('shell.language'))}">${SUPPORTED_LOCALES.map((entry) => `<option value="${escapeHtml(entry.id)}"${entry.id === selected ? ' selected' : ''}>${escapeHtml(entry.label)}</option>`).join('')}</select>`;
}

export function bindLocaleSelectors(root) {
  root.querySelectorAll('[data-locale-select]').forEach((select) => {
    if (select.dataset.localeBound === '1') return;
    select.dataset.localeBound = '1';
    select.addEventListener('change', async () => {
      select.disabled = true;
      try {
        await loadCatalog(select.value);
        setLocale(select.value);
        window.dispatchEvent(new CustomEvent('tt:locale-changed', { detail: { locale: select.value } }));
      } catch (error) {
        console.error('Locale change failed', error);
      } finally {
        if (select.isConnected) select.disabled = false;
      }
    });
  });
}

export function primaryActionLabel(action) {
  if (!action) return '';
  const labelKey = action.labelKey || ({ 'new-incident': 'shell.defaultNewIncident' }[action.id] || '');
  const translated = labelKey ? tOptional(labelKey) : null;
  return translated ?? String(action.label || '');
}

function pluginEntries(meta) {
  const available = meta?.workspacePlugins?.available || {};
  const enabled = Array.isArray(meta?.workspacePlugins?.enabled) ? meta.workspacePlugins.enabled : [];
  const entries = [];
  for (const id of enabled) {
    if (id === 'tiny_tickets') continue;
    const plugin = available[id];
    if (!plugin || plugin.enabled === false) continue;
    if (plugin.frontend?.mode === 'remote' || plugin.standaloneDeployment?.mode === 'remote') continue;
    entries.push({
      id: plugin.id || id,
      label: plugin.label || plugin.brand || id,
      brand: plugin.brand || plugin.label || id,
      shortLabel: plugin.railShortLabel || (plugin.brand || plugin.label || id).split(/\s+/).map((part) => part[0]).join('').slice(0, 2).toUpperCase(),
      icon: plugin.railIcon || 'bi-puzzle',
      route: plugin.entryRoute || '/',
      sidebarNote: plugin.sidebarNote || t('ui.pluginSidebar.workspacePlugin'),
      primaryAction: plugin.primaryAction || null,
    });
  }
  return entries;
}

function pluginEntryFromManifest(id, plugin) {
  if (!plugin) return null;
  return {
    id: plugin.id || id,
    label: plugin.label || plugin.brand || id,
    brand: plugin.brand || plugin.label || id,
    shortLabel: plugin.railShortLabel || (plugin.brand || plugin.label || id).split(/\s+/).map((part) => part[0]).join('').slice(0, 2).toUpperCase(),
    icon: plugin.railIcon || 'bi-puzzle',
    route: plugin.entryRoute || metaEntryRoute(id, plugin),
    sidebarNote: plugin.sidebarNote || t('ui.pluginSidebar.workspacePlugin'),
    primaryAction: plugin.primaryAction || null,
  };
}

function metaEntryRoute(id, plugin) {
  return plugin.entryRoute || (id === 'tiny_tickets' ? '/dashboard' : '/');
}

function activePluginEntry(meta, forcedPluginId = '') {
  if (!forcedPluginId || forcedPluginId === 'tiny_tickets') return null;
  const available = meta?.workspacePlugins?.available || {};
  const enabledEntry = pluginEntries(meta).find((entry) => entry.id === forcedPluginId);
  if (enabledEntry) return enabledEntry;
  return pluginEntryFromManifest(forcedPluginId, available[forcedPluginId]);
}

export function renderAppRail(path, meta = store.state.meta, forcedPluginId = '', activeAppId = null) {
  const plugins = pluginEntries(meta);
  const activePlugin = activePluginEntry(meta, forcedPluginId);
  const setupActive = activeAppId === 'core' || path === '/admin' || String(path || '').startsWith('/admin/');
  const ttEnabled = appEnabled('tiny_tickets', meta);
  const ttMeta = meta?.workspacePlugins?.available?.tiny_tickets || {};
  const ttItem = {
    id: 'tiny_tickets',
    label: ttMeta.label || 'Tiny Tickets',
    shortLabel: ttMeta.railShortLabel || 'TT',
    icon: ttMeta.railIcon || 'bi-ticket-perforated-fill',
    route: ttMeta.entryRoute || '/dashboard',
    active: activeAppId !== null ? activeAppId === 'tiny_tickets' : (activePlugin === null && !setupActive && ttEnabled),
  };
  const setupVisible = meta?.platform?.canAccessSetup !== false;
  const items = [
    ...(ttEnabled ? [ttItem] : []),
    ...plugins.map((plugin) => ({ ...plugin, active: activeAppId !== null ? activeAppId === plugin.id : (activePlugin?.id === plugin.id) })),
    ...(setupVisible ? [{ id: 'platform', label: t('shell.administration'), icon: 'bi-gear-wide-connected', route: '/admin/overview', active: setupActive, setup: true }] : []),
  ];
  return `<nav class="tt-app-rail" aria-label="${escapeHtml(t('ui.pluginSidebar.applicationsAria'))}">
    ${items.map((item) => `<a class="tt-app-rail-link${item.active ? ' active' : ''}${item.setup ? ' tt-app-rail-setup' : ''}" href="#${escapeHtml(item.route)}" title="${escapeHtml(item.label)}" aria-label="${escapeHtml(item.label)}"${item.active ? ' aria-current="true"' : ''}>
      <span class="tt-app-rail-icon"><i class="bi ${escapeHtml(item.icon)}" aria-hidden="true"></i></span>
      ${item.shortLabel ? `<span class="tt-app-rail-code">${escapeHtml(item.shortLabel)}</span>` : ''}
    </a>`).join('')}
  </nav>`;
}

export function canUsePrimaryAction(action, meta = store.state.meta, appId = '') {
  if (!action) return false;
  if (action.id === 'new-document' && meta?.drawerPermissions) {
    return canOperation('drawer', 'edit_any', meta.drawerPermissions, { capabilityFallback: ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.manage'] });
  }
  if (action.id === 'new-drawer' && meta?.drawerPermissions) {
    return canOperation('drawer', 'manage_drawers', meta.drawerPermissions, { capabilityFallback: ['app:doc_drawer:drawer.manage'] });
  }
  const permission = String(action.permission || '').trim();
  if (!permission) return true;
  if (hasCapability(permission)) return true;
  if (!permission.includes(':') && appId) return hasCapability('app:' + appId + ':' + permission);
  return false;
}

function pluginSidebarHeadHtml(plugin, tenant, meta = store.state.meta) {
  const action = plugin?.primaryAction;
  const showAction = canUsePrimaryAction(action, meta, plugin?.id || '');
  const label = primaryActionLabel(action);
  return `<div class="tt-sidebar-head tt-plugin-sidebar-head">
    <a class="tt-brand" href="#${escapeHtml(plugin?.route || '/')}" aria-label="${escapeHtml(t('ui.pluginSidebar.brandOverview', { brand: plugin?.brand || plugin?.label || '' }))}">
      <span class="tt-brand-mark"><i class="bi ${escapeHtml(plugin?.icon || 'bi-grid')}" aria-hidden="true"></i></span>
      <span class="tt-brand-text">
        <span class="tt-brand-name">${escapeHtml(plugin?.brand || plugin?.label || '')}</span>
        <span class="tt-brand-tenant" title="${escapeHtml(tenant?.name || '')}">${escapeHtml(tenant?.name || '')}</span>
      </span>
    </a>
    ${showAction ? `<a class="btn btn-primary tt-new-btn" data-plugin-primary-action="${escapeHtml(action.id || '')}" href="#${escapeHtml(action.href || plugin?.route || '/')}"><i class="bi ${escapeHtml(action.icon || 'bi-plus-lg')}" aria-hidden="true"></i><span>${escapeHtml(label)}</span></a>` : ''}
  </div>`;
}

function pluginSidebarFootHtml(plugin) {
  return `<div class="tt-sidebar-foot">
    <div class="tt-sidebar-note">
      <i class="bi bi-people" aria-hidden="true"></i>
      <span>${escapeHtml(plugin?.sidebarNote || t('ui.pluginSidebar.workspacePlugin'))}<br><span class="text-body-secondary">${escapeHtml(t('ui.pluginSidebar.workspacePluginNote'))}</span></span>
    </div>
  </div>`;
}

function pluginSidebarPlaceholderHtml(plugin = null) {
  const label = plugin?.brand || plugin?.label || '';
  return `<div class="tt-sidebar-loading" data-plugin-sidebar-loading>
    <span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(label ? t('ui.pluginSidebar.loadingNamed', { label }) : t('ui.pluginSidebar.loading'))}
  </div>`;
}

function applyActiveLink(links, path) {
  const score = (route) => {
    const clean = String(route || '').replace(/\/+$/, '');
    if (!clean) return 0;
    if (path === clean) return 10000 + clean.length;
    if (String(path || '').startsWith(clean + '/')) return 1000 + clean.length;
    return 0;
  };
  let best = -1;
  let bestScore = 0;
  links.forEach((link, index) => {
    const raw = link.match || link.path || String(link.href || '').replace(/^#/, '');
    const value = score(raw);
    if (value > bestScore) { bestScore = value; best = index; }
  });
  return links.map((link, index) => ({ ...link, active: index === best }));
}

function buildTenantSwitcher() {
  if (!store.isMasterAdmin() || !Array.isArray(store.state.tenants) || store.state.tenants.length < 1) return '';
  return `
    <div class="tt-tenant-switcher d-none d-md-flex align-items-center gap-2">
      <i class="bi bi-buildings text-body-secondary" aria-hidden="true"></i>
      <label class="visually-hidden" for="tt-tenant-select">${escapeHtml(t('shell.activeTenant'))}</label>
      <select class="form-select form-select-sm" id="tt-tenant-select" aria-label="${escapeHtml(t('shell.activeTenant'))}">
        ${store.state.tenants.map((tenant) => `<option value="${escapeHtml(tenant.id)}"${tenant.id === store.state.tenant.id ? ' selected' : ''}>${escapeHtml(tenant.name)}</option>`).join('')}
      </select>
    </div>`;
}

/**
 * Generic authenticated fallback shell for direct component rendering. The
 * framework runtime owns real navigation/screens; this container deliberately
 * renders no app-specific sidebar or route metadata.
 */
export function renderShell({
  path,
  title = '',
  subtitle = '',
  actionsHtml = '',
  contentHtml = '',
  pluginId: forcedPluginId = '',
  hideSidebar = false,
  appId = null,
  sidebarHtml = null,
  appRailHtml = null,
  framework = null,
  onTenantChanged = null,
  onMainAppChanged = null,
} = {}) {
  const app = freshAppRoot();
  const user = store.state.user;
  const tenant = store.state.tenant;
  const roleLabel = metaLabel('roles', user?.role, '');
  const meta = store.state.meta || {};
  const resolvedAppId = appId || forcedPluginId || null;
  const setupMode = resolvedAppId === 'core' || path === '/admin' || String(path || '').startsWith('/admin/');
  const activePlugin = activePluginEntry(meta, resolvedAppId || forcedPluginId);
  const pluginMode = activePlugin !== null && !setupMode;
  const ttEnabled = appEnabled('tiny_tickets', meta);
  const ttApp = meta?.workspacePlugins?.available?.tiny_tickets || {};
  const ttPrimary = ttApp.primaryAction || { id: 'new-incident', label: t('shell.defaultNewIncident'), labelKey: 'shell.defaultNewIncident', icon: 'bi-plus-lg', href: '/tickets/new', permission: 'app:tiny_tickets:tickets.create' };
  const ttPrimaryLabel = primaryActionLabel(ttPrimary) || t('shell.defaultNewIncident');
  const ttPrimaryVisible = ttEnabled && canUsePrimaryAction(ttPrimary, meta, 'tiny_tickets');
  const setupFallback = setupMode || (!pluginMode && !ttEnabled);

  const primarySidebar = `<div class="tt-sidebar-head">
      <a class="tt-brand" href="#${escapeHtml(ttApp.entryRoute || '/dashboard')}" aria-label="${escapeHtml(ttApp.brand || ttApp.label || 'Tiny Tickets')}">
        <span class="tt-brand-mark"><i class="bi ${escapeHtml(ttApp.railIcon || 'bi-ticket-perforated-fill')}" aria-hidden="true"></i></span>
        <span class="tt-brand-text">
          <span class="tt-brand-name">${escapeHtml(ttApp.brand || ttApp.label || 'Tiny Tickets')}</span>
          <span class="tt-brand-tenant" title="${escapeHtml(tenant?.name || '')}">${escapeHtml(tenant?.name || '')}</span>
        </span>
      </a>
      ${ttPrimaryVisible ? `<a class="btn btn-primary tt-new-btn" href="#${escapeHtml(ttPrimary.href || '/tickets/new')}"><i class="bi ${escapeHtml(ttPrimary.icon || 'bi-plus-lg')}" aria-hidden="true"></i><span>${escapeHtml(ttPrimaryLabel)}</span></a>` : ''}
    </div>
    <div class="tt-sidebar-nav"></div>
    <div class="tt-sidebar-foot">
      <div class="tt-sidebar-note">
        <i class="bi bi-shield-lock" aria-hidden="true"></i>
        <span>${escapeHtml(t('shell.defaultSidebarNote'))}<br><span class="text-body-secondary">${escapeHtml(t('locale.' + getLocale()))} - v${escapeHtml(meta.app?.version || '1.0.0')}</span></span>
      </div>
    </div>`;
  const pluginSidebar = pluginMode ? `${pluginSidebarHeadHtml(activePlugin, tenant, meta)}
    <div class="tt-sidebar-nav tt-plugin-sidebar-nav">
      <div data-plugin-sidebar-body>${pluginSidebarPlaceholderHtml(activePlugin)}</div>
    </div>
    ${pluginSidebarFootHtml(activePlugin)}` : '';

  const canAnyPermission = (permissions = []) => hasAnyCapability(permissions);
  const setupLinks = [
    { href: '#/admin/overview', path: '/admin/overview', matchAliases: ['/admin'], label: 'Overview', labelKey: 'shell.overview', icon: 'bi-grid-1x2', permissions: ['core:admin.users', 'core:admin.tenant', 'core:admin.tenants', 'core:admin.auth', 'core:delegated.users', 'core:delegated.groups', 'core:delegated.mail', 'core:delegated.audit'] },
    { href: '#/admin/auth', path: '/admin/auth', label: 'Authentication', labelKey: 'shell.authentication', icon: 'bi-shield-lock', permissions: ['core:admin.auth', 'core:admin.users', 'core:admin.tenant', 'core:delegated.audit'] },
    { href: '#/admin/apps', path: '/admin/apps', label: 'Apps & plugins', labelKey: 'shell.appsPlugins', icon: 'bi-puzzle', permissions: ['core:admin.users', 'core:admin.tenant', 'core:admin.tenants'] },
  ].filter((link) => canAnyPermission(link.permissions));
  const overviewLinks = setupLinks.filter((link) => link.path === '/admin/overview');
  const tenantLinks = setupLinks.filter((link) => link.path !== '/admin/overview');
  const mkLink = (href, linkPath, label, icon, permissions, group = '', labelKey = null) => ({ href, path: linkPath, label, labelKey, icon, permissions, group });
  const installationLinksVisible = store.isPlatformAdmin()
    ? [mkLink('#/admin/tenants', '/admin/tenants', 'Tenants', 'bi-buildings-fill', ['core:admin.tenants'], 'Installation', 'shell.tenants'),
      mkLink('#/admin/i18n', '/admin/i18n', 'Translations', 'bi-translate', ['core:admin.i18n'], 'Installation', 'shell.translations')]
        .filter((link) => canAnyPermission(link.permissions))
    : [];
  const sharedAdminLinks = [
    mkLink('#/admin/users', '/admin/users', 'Users & roles', 'bi-people-fill', ['core:admin.users', 'core:delegated.users'], '', 'shell.usersRoles'),
    mkLink('#/admin/storage', '/admin/storage', 'Storage', 'bi-hdd-network', ['core:admin.storage'], '', 'shell.storage'),
    mkLink('#/admin/integrations', '/admin/integrations', 'Integrations & webhooks', 'bi-broadcast', ['core:admin.integrations', 'core:admin.tenant'], '', 'shell.integrations'),
    ...(store.isMasterAdmin() ? [] : [mkLink('#/admin/tenants', '/admin/tenants', 'Workspace settings', 'bi-buildings-fill', ['core:admin.tenant', 'core:admin.users'], '', 'shell.workspaceSettings')]),
  ].filter((link) => canAnyPermission(link.permissions));
  const messagingLinks = [
    mkLink('#/admin/mail', '/admin/mail', 'Mail accounts & delivery agents', 'bi-envelope-arrow-up-fill', ['core:admin.mail', 'core:admin.notifications', 'core:delegated.mail'], '', 'shell.mailAccounts'),
    mkLink('#/admin/notifications', '/admin/notifications', 'Outbox & email log', 'bi-envelope-check-fill', ['core:admin.notifications'], '', 'shell.outboxEmail'),
  ].filter((link) => canAnyPermission(link.permissions));
  const adminGroups = [
    { label: 'Overview', labelKey: 'shell.overview', links: overviewLinks },
    { label: 'Installation', labelKey: 'shell.installation', links: installationLinksVisible },
    { label: 'Tenant administration', labelKey: 'shell.tenantAdministration', links: [...tenantLinks, ...sharedAdminLinks] },
    { label: 'Messaging', labelKey: 'shell.messaging', links: messagingLinks },
  ].filter((group) => group.links.length);
  const contributedSections = Array.isArray(meta?.platform?.adminSections) ? meta.platform.adminSections : [];
  for (const section of contributedSections) {
    if (!section || !section.href || !section.label) continue;
    const permissions = Array.isArray(section.permissions) ? section.permissions : [];
    if (permissions.length && !canAnyPermission(permissions)) continue;
    const link = { href: `#${String(section.href)}`, path: String(section.href), label: String(section.label), icon: section.icon || 'bi-grid' };
    const groupLabel = String(section.group || 'Apps');
    let group = adminGroups.find((candidate) => candidate.label === groupLabel);
    if (!group) {
      group = { label: groupLabel, links: [] };
      adminGroups.push(group);
    }
    group.links.push(link);
  }
  for (const group of adminGroups) group.links = applyActiveLink(group.links, path);
  const navSectionHtml = (label, labelKey, links) => links.length ? `<div class="tt-nav-section" data-admin-section="${escapeHtml(label)}">
        <div class="tt-nav-label">${escapeHtml(labelKey && tOptional(labelKey) ? tOptional(labelKey) : label)}</div>
        <nav class="nav flex-column gap-1" aria-label="${escapeHtml(labelKey && tOptional(labelKey) ? tOptional(labelKey) : label)}">
          ${links.map((link) => `<a class="tt-nav-link${link.active ? ' active' : ''}" href="${escapeHtml(link.href)}"${link.active ? ' aria-current="page"' : ''}><i class="bi ${escapeHtml(link.icon)}" aria-hidden="true"></i><span>${escapeHtml(link.labelKey && tOptional(link.labelKey) ? tOptional(link.labelKey) : link.label)}</span></a>`).join('')}
        </nav>
      </div>` : '';
  const setupSidebar = `<div class="tt-sidebar-head">
      <a class="tt-brand" href="#/admin/overview" aria-label="${escapeHtml(t('shell.administrationOverviewAria'))}">
        <span class="tt-brand-mark tt-plugin-brand-mark"><i class="bi bi-gear-wide-connected" aria-hidden="true"></i></span>
        <span class="tt-brand-text">
          <span class="tt-brand-name">${escapeHtml(t('shell.administration'))}</span>
          <span class="tt-brand-tenant" title="${escapeHtml(tenant?.name || '')}">${escapeHtml(tenant?.name || '')}</span>
        </span>
      </a>
    </div>
    <div class="tt-sidebar-nav">
      ${adminGroups.map((group) => navSectionHtml(group.label, group.labelKey, group.links)).join('')}
    </div>
    <div class="tt-sidebar-foot">
      <div class="tt-sidebar-note">
        <i class="bi bi-gear-wide-connected" aria-hidden="true"></i>
        <span>${escapeHtml(t('shell.administration'))}<br><span class="text-body-secondary">${escapeHtml(t('shell.installationTenantAdmin'))}</span></span>
      </div>
    </div>`;

  const mainApp = meta?.platform?.mainApp || {};
  const mainAppOptions = Array.isArray(mainApp.options) ? mainApp.options : [];
  const canDataAdmin = hasAnyCapability(['core:data.manage', 'core:data.approve', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve']);
  const userMainAppMenu = mainAppOptions.length > 1
    ? `<li class="px-3 py-2">
        <label class="form-label small fw-semibold mb-1" for="tt-user-main-app"><i class="bi bi-window-stack me-1" aria-hidden="true"></i>${escapeHtml(t('shell.mainApp'))}</label>
        <select class="form-select form-select-sm" id="tt-user-main-app" data-user-main-app aria-label="${escapeHtml(t('shell.mainApp'))}">
          ${mainAppOptions.map((option) => `<option value="${escapeHtml(option.id)}"${option.id === mainApp.current ? ' selected' : ''}>${escapeHtml(option.label || option.id)}</option>`).join('')}
        </select>
        <div class="form-text">${escapeHtml(t('shell.opensAfterSignIn'))}</div>
      </li>
      <li><hr class="dropdown-divider"></li>`
    : '';
  const resolvedAppMeta = resolvedAppId ? (meta?.workspacePlugins?.available?.[resolvedAppId] || null) : null;
  const contextBrand = setupFallback ? t('shell.administration') : (activePlugin?.brand || resolvedAppMeta?.brand || resolvedAppMeta?.label || meta?.app?.name || 'Tiny Tickets');
  const frameworkAttrs = framework
    ? ` data-framework-shell data-framework-app="${escapeHtml(framework.appId || resolvedAppId || '')}" data-framework-projection-etag="${escapeHtml(framework.etag || '')}" data-framework-context-fingerprint="${escapeHtml(framework.fingerprint || '')}" data-framework-context="${escapeHtml(framework.context || '')}"`
    : '';
  app.innerHTML = `
    <div class="tt-shell has-app-rail${pluginMode ? ' is-plugin-app' : ''}${setupFallback ? ' is-setup-app' : ''}${hideSidebar ? ' is-sidebar-hidden' : ''}${framework ? ' tt-framework-shell' : ''}" data-workspace-app="${setupFallback ? 'platform' : escapeHtml(activePlugin?.id || resolvedAppId || 'tiny_tickets')}"${frameworkAttrs}>
      ${appRailHtml || renderAppRail(path, meta, forcedPluginId, resolvedAppId)}
      ${hideSidebar ? '' : `<aside class="tt-sidebar${pluginMode ? ' tt-sidebar-plugin' : ''}${framework ? ' tt-framework-sidebar' : ''}" id="tt-sidebar" aria-label="${setupFallback ? escapeHtml(t('shell.administrationNavigation')) : escapeHtml(contextBrand + ' navigation')}">
        ${sidebarHtml || (setupFallback ? setupSidebar : (pluginMode ? pluginSidebar : primarySidebar))}
      </aside>
      <div class="tt-sidebar-backdrop" id="tt-sidebar-backdrop" hidden></div>`}
      <div class="tt-main">
        <header class="tt-topbar">
          <div class="d-flex align-items-center gap-2 min-w-0">
            ${hideSidebar ? '' : `<button type="button" class="btn btn-outline-secondary btn-sm tt-icon-btn d-lg-none" id="tt-sidebar-toggle" aria-label="${escapeHtml(t('shell.openNavigation'))}" aria-controls="tt-sidebar" aria-expanded="false">
              <i class="bi bi-list" aria-hidden="true"></i>
            </button>`}
            <div class="tt-topbar-context text-truncate">
              <i class="bi bi-buildings me-1" aria-hidden="true"></i><span class="d-none d-sm-inline">${escapeHtml(tenant?.name || '')}</span>
              <span class="tt-topbar-dot d-none d-sm-inline" aria-hidden="true">-</span>
              <span class="text-body-secondary" data-context-brand>${escapeHtml(contextBrand)}</span>
            </div>
          </div>
          <div class="d-flex align-items-center gap-2">
            ${buildTenantSwitcher()}
            <div class="dropdown tt-notification-menu">
              <button type="button" class="btn btn-outline-secondary btn-sm tt-icon-btn tt-notification-toggle" id="tt-notification-toggle" data-notification-toggle data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false" aria-label="${escapeHtml(t('shell.notifications'))}" title="${escapeHtml(t('shell.notifications'))}">
                <i class="bi bi-bell" aria-hidden="true"></i>
                <span class="tt-notification-badge d-none" data-notification-badge></span>
              </button>
              <div class="dropdown-menu dropdown-menu-end tt-notification-panel" role="region" aria-label="${escapeHtml(t('shell.notifications'))}">
                <div class="tt-notification-head">
                  <span class="fw-semibold"><i class="bi bi-bell me-1" aria-hidden="true"></i>${escapeHtml(t('shell.notifications'))}</span>
                  <button type="button" class="btn btn-link btn-sm p-0 text-decoration-none" data-notification-read-all disabled>${escapeHtml(t('shell.markAllRead'))}</button>
                </div>
                <div class="tt-notification-list" data-notification-list></div>
              </div>
            </div>
            <div class="dropdown">
              <button class="btn btn-sm tt-user-btn dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                <span class="tt-avatar tt-avatar-sm" aria-hidden="true">${escapeHtml(initials(user?.name || '?'))}</span>
                <span class="tt-user-meta d-none d-sm-flex">
                  <span class="tt-user-name">${escapeHtml(user?.name || '')}</span>
                  <span class="tt-user-role">${escapeHtml(roleLabel)}</span>
                </span>
              </button>
              <ul class="dropdown-menu dropdown-menu-end tt-user-menu">
                <li class="px-3 py-2">
                  <div class="fw-semibold">${escapeHtml(user?.name || '')}</div>
                  <div class="small text-body-secondary">${escapeHtml(user?.email || '')}</div>
                  <div class="small text-body-secondary mt-1">${escapeHtml(roleLabel)}</div>
                </li>
                <li><hr class="dropdown-divider"></li>
                <li class="px-3 py-2">
                  <label class="form-label small fw-semibold mb-1" for="tt-user-locale"><i class="bi bi-translate me-1" aria-hidden="true"></i>${escapeHtml(t('shell.language'))}</label>
                  ${localeSelectHtml('form-select form-select-sm').replace('<select ', '<select id="tt-user-locale" ')}
                </li>
                <li class="px-3 py-2">
                  <div class="d-flex align-items-center justify-content-between gap-3">
                    <span class="small fw-semibold"><i class="bi bi-circle-half me-1" aria-hidden="true"></i>${escapeHtml(t('shell.colourMode'))}</span>
                    <button type="button" class="btn btn-outline-secondary btn-sm tt-icon-btn" data-theme-toggle aria-label="${escapeHtml(t('shell.toggleColourMode'))}"></button>
                  </div>
                </li>
                ${userMainAppMenu}
                ${canDataAdmin ? `<li><a class="dropdown-item" href="#/data" data-user-data-admin><i class="bi bi-tags-fill me-2" aria-hidden="true"></i>${escapeHtml(t('shell.dataManagement'))}</a></li>` : ''}
                <li><a class="dropdown-item" href="#/account/security"><i class="bi bi-shield-lock me-2" aria-hidden="true"></i>${escapeHtml(t('shell.security'))}</a></li>
                <li><a class="dropdown-item" href="#/privacy"><i class="bi bi-shield-check me-2" aria-hidden="true"></i>${escapeHtml(t('shell.privacyData'))}</a></li>
                <li><button class="dropdown-item text-danger" type="button" data-action="logout"><i class="bi bi-box-arrow-right me-2" aria-hidden="true"></i>${escapeHtml(t('shell.signOut'))}</button></li>
              </ul>
            </div>
          </div>
        </header>
        <main class="tt-content" id="tt-main-content">
          <div class="tt-content-inner">
            <div data-page-layout-host></div>
          </div>
        </main>
        <footer class="tt-footer">
          <span>${escapeHtml(t('shell.footerTagline'))}</span>
          <span class="d-none d-md-inline">${escapeHtml(t('shell.footerPrivacy'))}</span>
        </footer>
      </div>
    </div>`;

  const layoutHost = app.querySelector('[data-page-layout-host]');
  const layout = renderTemplate('tt-page-layout', { title, subtitle, actions: actionsHtml, content: contentHtml });
  if (layout) {
    const nodes = Array.from(layout.childNodes);
    layoutHost.replaceWith(...nodes);
  } else {
    layoutHost.outerHTML = `<div class="tt-page-head">
        <div class="min-w-0"><h1 class="tt-page-title" data-page-title></h1><p class="tt-page-subtitle" data-page-subtitle></p></div>
        <div class="tt-page-actions" data-page-actions></div>
      </div>
      <div class="tt-page-body" data-page-body>${contentHtml}</div>`;
  }
  const contentEl = app.querySelector('[data-page-body]');
  const titleEl = app.querySelector('[data-page-title]');
  const subtitleEl = app.querySelector('[data-page-subtitle]');
  const actionsEl = app.querySelector('[data-page-actions]');
  const setHeader = ({ title: nextTitle, subtitle: nextSubtitle, actionsHtml: nextActions } = {}) => {
    if (nextTitle !== undefined && titleEl) titleEl.textContent = nextTitle;
    if (nextSubtitle !== undefined && subtitleEl) subtitleEl.textContent = nextSubtitle;
    if (nextActions !== undefined && actionsEl) actionsEl.innerHTML = nextActions;
  };
  setHeader({ title, subtitle, actionsHtml });
  bindThemeToggles(app);
  bindLocaleSelectors(app);
  void initNotificationInbox(app);
  const sidebar = app.querySelector('#tt-sidebar');
  const sidebarBodyEl = app.querySelector('[data-plugin-sidebar-body]') || app.querySelector('.tt-framework-sidebar .tt-sidebar-nav') || app.querySelector('#tt-sidebar .tt-sidebar-nav');
  const backdrop = app.querySelector('#tt-sidebar-backdrop');
  const toggle = app.querySelector('#tt-sidebar-toggle');
  const setSidebar = (open) => {
    if (!sidebar || !backdrop || !toggle) return;
    sidebar.classList.toggle('open', open);
    backdrop.hidden = !open;
    backdrop.classList.toggle('show', open);
    toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
  };
  if (sidebar && backdrop && toggle) {
    toggle.addEventListener('click', () => setSidebar(!sidebar.classList.contains('open')));
    backdrop.addEventListener('click', () => setSidebar(false));
    sidebar.addEventListener('click', (event) => {
      if (event.target.closest('a')) setSidebar(false);
    });
  }
  const logoutButton = app.querySelector('[data-action="logout"]');
  if (logoutButton) {
    logoutButton.addEventListener('click', async () => {
      try { await dataSource.logout(); } catch (error) { /* clear local session regardless */ }
      store.clearAuth();
      dataSource.clearFormCache();
      window.location.hash = '#/login';
      window.location.reload();
    });
  }
  const userMainApp = app.querySelector('#tt-user-main-app');
  if (userMainApp) {
    userMainApp.addEventListener('change', async () => {
      const nextId = userMainApp.value;
      const nextLabel = userMainApp.options[userMainApp.selectedIndex]?.textContent || nextId;
      const previous = store.state.meta?.platform?.mainApp?.current || '';
      userMainApp.disabled = true;
      try {
        await coreDataSource.setPlatformMainApp(nextId);
        const context = await dataSource.getContext();
        store.applyContext(context);
        if (typeof onMainAppChanged === 'function') onMainAppChanged(context);
        toast(t('shell.mainAppUpdated', { name: nextLabel }), { type: 'success', title: t('shell.mainAppUpdatedTitle') });
        userMainApp.disabled = false;
      } catch (error) {
        userMainApp.value = previous;
        userMainApp.disabled = false;
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error.message || t('shell.unableSaveMainApp'), { type: 'danger' });
      }
    });
  }
  const tenantSelect = app.querySelector('#tt-tenant-select');
  if (tenantSelect) {
    tenantSelect.addEventListener('change', async () => {
      const previous = store.state.tenant.id;
      const nextId = tenantSelect.value;
      tenantSelect.disabled = true;
      try {
        const context = await dataSource.switchTenant(nextId);
        store.applyContext(context);
        dataSource.clearFormCache();
        if (typeof onTenantChanged === 'function') onTenantChanged(context);
        toast(t('shell.tenantChanged', { name: store.state.tenant.name }), { type: 'success', title: t('shell.tenantChangedTitle') });
        if (window.location.hash === '#/dashboard') window.dispatchEvent(new HashChangeEvent('hashchange'));
        else window.location.hash = '#/dashboard';
      } catch (error) {
        tenantSelect.value = previous;
        tenantSelect.disabled = false;
        toast(error.message || t('shell.unableSwitchTenant'), { type: 'danger' });
      }
    });
  }
  const setSidebarBody = (html) => { if (sidebarBodyEl) sidebarBodyEl.innerHTML = html; };
  return { app, contentEl, titleEl, subtitleEl, actionsEl, setHeader, sidebarBodyEl, setSidebarBody, pluginId: activePlugin?.id || '', closeSidebar: () => setSidebar(false) };
}

/** Full-page layout for unauthenticated screens (login, setup, unsubscribe, public privacy). */
export function renderPublicLayout({ contentHtml = '', showBrandLink = false, topRightHtml = '', showBrand = true, footerNote = '', brandHref = '#/login', brandName = 'Tiny Tickets', brandSubtitle = '', brandIcon = 'bi-ticket-perforated-fill' } = {}) {
  const app = freshAppRoot();
  const resolvedSubtitle = brandSubtitle !== '' ? brandSubtitle : t('shell.defaultSidebarNote');
  const brandInner = `<span class="tt-brand-mark"><i class="bi ${escapeHtml(brandIcon)}" aria-hidden="true"></i></span><span class="tt-brand-text"><span class="tt-brand-name">${escapeHtml(brandName)}</span><span class="tt-brand-tenant">${escapeHtml(resolvedSubtitle)}</span></span>`;
  const brandHtml = showBrand
    ? (showBrandLink
      ? `<a class="tt-brand" href="${escapeHtml(brandHref)}" data-public-brand>${brandInner}</a>`
      : `<div class="tt-brand" data-public-brand>${brandInner}</div>`)
    : '<div aria-hidden="true"></div>';
  const headerHtml = `${brandHtml}
        <div class="d-flex align-items-center gap-2">
          ${topRightHtml}
          ${localeSelectHtml('form-select form-select-sm tt-locale-select')}
          <button type="button" class="btn btn-outline-secondary btn-sm tt-icon-btn" data-theme-toggle aria-label="${escapeHtml(t('shell.toggleColourMode'))}"></button>
        </div>`;
  const footerHtml = `<span>${escapeHtml(footerNote || t('public.footerNote'))}</span>
        <span>${escapeHtml(t('locale.' + getLocale()))}</span>`;
  const layout = renderTemplate('tt-public-layout', { top: headerHtml, content: contentHtml, footer: footerHtml });
  if (layout) {
    app.replaceChildren(layout);
  } else {
    app.innerHTML = `
      <div class="tt-public">
        <div class="tt-public-bg" aria-hidden="true"><span></span><span></span><span></span></div>
        <header class="tt-public-top">${headerHtml}</header>
        <main class="tt-public-main">${contentHtml}</main>
        <footer class="tt-public-foot">${footerHtml}</footer>
      </div>`;
  }
  bindThemeToggles(app);
  bindLocaleSelectors(app);
  return app;
}
