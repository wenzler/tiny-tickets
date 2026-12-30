/**
 * Plugin-app navigation chrome (Option B): a slim application rail swaps the
 * whole context sidebar between Tiny Tickets and enabled workspace plugins.
 * Plugin routes show the plugin's own sidebar tree; Tiny Tickets entries stay
 * hidden behind the rail's Tiny Tickets icon.
 */
import { store } from '../core/store.js';
import { escapeHtml, badge } from '../core/dom.js';
import { activePluginForPath, appEnabled } from '../modules/index.js';
import { hasCapability, canOperation } from '../core/authorization.js';
import { t, tOptional } from '../i18n/messages.js';

const PRIMARY_ACTION_LABEL_KEYS = {
  'new-incident': 'shell.defaultNewIncident',
  'new-project': 'pages.projects.newProject',
  'new-drawer': 'pages.drawer.newDrawer',
  'new-document': 'pages.drawer.newDocument',
  'new-lead': 'pages.saleSail.newLead',
};

export function primaryActionLabel(action) {
  if (!action) return '';
  const key = action.labelKey || PRIMARY_ACTION_LABEL_KEYS[action.id] || '';
  const translated = key ? tOptional(key) : null;
  return translated ?? String(action.label || '');
}

const TT_RAIL = {
  id: 'tiny_tickets',
  label: 'Tiny Tickets',
  shortLabel: 'TT',
  icon: 'bi-ticket-perforated-fill',
  route: '/dashboard',
};

function pluginEntryFromManifest(id, plugin) {
  if (!plugin) return null;
  return {
    id: plugin.id || id,
    label: plugin.label || plugin.brand || id,
    brand: plugin.brand || plugin.label || id,
    shortLabel: plugin.railShortLabel || (plugin.brand || plugin.label || id).split(/\s+/).map((part) => part[0]).join('').slice(0, 2).toUpperCase(),
    icon: plugin.railIcon || 'bi-puzzle',
    route: plugin.entryRoute || '/projects',
    description: plugin.description || '',
    sidebarNote: plugin.sidebarNote || t('ui.pluginSidebar.workspacePlugin'),
    primaryAction: plugin.primaryAction || null,
  };
}

function pluginEntries(meta = store.state.meta) {
  const available = meta?.workspacePlugins?.available || {};
  const enabled = Array.isArray(meta?.workspacePlugins?.enabled) ? meta.workspacePlugins.enabled : [];
  const entries = [];
  for (const id of enabled) {
    const plugin = available[id];
    if (!plugin || plugin.enabled === false || id === 'tiny_tickets') continue;
    if (plugin.frontend?.mode === 'remote' || plugin.standaloneDeployment?.mode === 'remote') continue;
    const entry = pluginEntryFromManifest(id, plugin);
    if (entry) entries.push(entry);
  }
  return entries;
}

export function enabledPluginEntries(meta = store.state.meta) {
  return pluginEntries(meta);
}

export function pluginById(pluginId, meta = store.state.meta, { includeDisabled = false } = {}) {
  const enabledEntry = pluginEntries(meta).find((plugin) => plugin.id === pluginId);
  if (enabledEntry || !includeDisabled) return enabledEntry || null;
  const plugin = meta?.workspacePlugins?.available?.[pluginId];
  return plugin ? pluginEntryFromManifest(pluginId, plugin) : null;
}

const SETUP_RAIL = {
  id: 'platform',
  labelKey: 'shell.administration',
  icon: 'bi-gear-wide-connected',
  route: '/admin/overview',
};

export function renderAppRail(path, meta = store.state.meta, forcedPluginId = '') {
  const plugins = pluginEntries(meta);
  const activePlugin = activePluginForPath(path, meta) || forcedPluginId || null;
  const setupActive = path === '/admin' || path.startsWith('/admin/');
  const ttEnabled = appEnabled('tiny_tickets', meta);
  const ttMeta = meta?.workspacePlugins?.available?.tiny_tickets || {};
  const ttItem = {
    ...TT_RAIL,
    label: ttMeta.label || TT_RAIL.label,
    shortLabel: ttMeta.railShortLabel || TT_RAIL.shortLabel,
    icon: ttMeta.railIcon || TT_RAIL.icon,
    route: ttMeta.entryRoute || TT_RAIL.route,
    active: activePlugin === null && !setupActive && ttEnabled,
  };
  const setupVisible = meta?.platform?.canAccessSetup !== false;
  const setupItem = {
    id: SETUP_RAIL.id,
    label: t(SETUP_RAIL.labelKey),
    icon: SETUP_RAIL.icon,
    route: SETUP_RAIL.route,
    active: setupActive,
    setup: true,
  };
  const items = [
    ...(ttEnabled ? [ttItem] : []),
    ...plugins.map((plugin) => ({ ...plugin, active: activePlugin === plugin.id })),
    ...(setupVisible ? [setupItem] : []),
  ];
  return `<nav class="tt-app-rail" aria-label="${escapeHtml(t('ui.pluginSidebar.applicationsAria'))}">
    ${items.map((item) => `<a class="tt-app-rail-link${item.active ? ' active' : ''}${item.setup ? ' tt-app-rail-setup' : ''}" href="#${escapeHtml(item.route)}" title="${escapeHtml(item.label)}" aria-label="${escapeHtml(item.label)}"${item.active ? ' aria-current="true"' : ''}>
      <span class="tt-app-rail-icon"><i class="bi ${escapeHtml(item.icon)}" aria-hidden="true"></i></span>
      ${item.shortLabel ? `<span class="tt-app-rail-code">${escapeHtml(item.shortLabel)}</span>` : ''}
    </a>`).join('')}
  </nav>`;
}

function canUsePrimaryAction(action, meta) {
  if (!action) return false;
  if (action.id === 'new-document' && meta?.drawerPermissions) {
    return canOperation('drawer', 'edit_any', meta.drawerPermissions, { capabilityFallback: ['app:doc_drawer:drawer.edit', 'app:doc_drawer:drawer.manage'] });
  }
  if (action.id === 'new-drawer' && meta?.drawerPermissions) {
    return canOperation('drawer', 'manage_drawers', meta.drawerPermissions, { capabilityFallback: ['app:doc_drawer:drawer.manage'] });
  }
  return !action.permission || hasCapability(action.permission);
}

export function pluginSidebarHeadHtml(plugin, tenant, meta = store.state.meta) {
  const action = plugin.primaryAction;
  const actionLabel = primaryActionLabel(action);
  const actionHtml = canUsePrimaryAction(action, meta)
    ? `<a class="btn btn-primary tt-new-btn" href="#${escapeHtml(action.href)}" data-plugin-primary-action="${escapeHtml(action.id)}" title="${escapeHtml(actionLabel)}"><i class="bi ${escapeHtml(action.icon || 'bi-plus-lg')}" aria-hidden="true"></i><span>${escapeHtml(actionLabel)}</span></a>`
    : '';
  return `<div class="tt-sidebar-head tt-plugin-sidebar-head">
    <a class="tt-brand" href="#${escapeHtml(plugin.route)}" aria-label="${escapeHtml(t('ui.pluginSidebar.brandOverview', { brand: plugin.brand }))}">
      <span class="tt-brand-mark tt-plugin-brand-mark"><i class="bi ${escapeHtml(plugin.icon)}" aria-hidden="true"></i></span>
      <span class="tt-brand-text">
        <span class="tt-brand-name">${escapeHtml(plugin.brand)}</span>
        <span class="tt-brand-tenant" title="${escapeHtml(tenant?.name || '')}">${escapeHtml(tenant?.name || '')}</span>
      </span>
    </a>
    ${actionHtml}
  </div>`;
}

const PLUGIN_NOTE_KEYS = {
  tiny_tickets: 'ui.pluginSidebar.noteTinyTickets',
  scope_crepe: 'ui.pluginSidebar.noteProjects',
  doc_drawer: 'ui.pluginSidebar.noteDocDrawer',
  governance: 'ui.pluginSidebar.noteGovernance',
};

export function pluginSidebarNoteLabel(plugin) {
  const id = String(plugin?.id || '');
  const key = plugin?.sidebarNoteKey || PLUGIN_NOTE_KEYS[id] || '';
  const translated = key ? tOptional(key) : null;
  return translated ?? String(plugin?.sidebarNote || '');
}

export function pluginSidebarFootHtml(plugin, meta = store.state.meta) {
  return `<div class="tt-sidebar-foot">
    <div class="tt-sidebar-note">
      <i class="bi bi-puzzle" aria-hidden="true"></i>
      <span>${escapeHtml(pluginSidebarNoteLabel(plugin))}<br><span class="text-body-secondary">${escapeHtml(t('ui.pluginSidebar.workspacePluginNote'))}</span></span>
    </div>
  </div>`;
}

export function pluginSidebarPlaceholderHtml(plugin = null) {
  const label = plugin?.brand || plugin?.label || '';
  const note = label
    ? t('ui.pluginSidebar.loadingNamed', { label })
    : t('ui.pluginSidebar.loading');
  return `<div class="tt-sidebar-loading" data-plugin-sidebar-loading>
    <div class="tt-skeleton mb-2"></div>
    <div class="tt-skeleton mb-2" style="width:82%"></div>
    <div class="tt-skeleton mb-2" style="width:68%"></div>
    <div class="tt-sidebar-loading-note">${escapeHtml(note)}</div>
  </div>`;
}

/** Governance app navigation tree (used by the app and non-403 error pages). */
export function governanceSidebarBodyHtml({ active = 'lifecycle' } = {}) {
  const canViewGovernance = store.can('core:governance.view') || store.can('core:governance.manage') || store.can('core:governance.audit');
  const canUseCompliance = canViewGovernance || store.can('core:governance.risk.manage') || store.can('core:governance.review') || store.can('core:governance.approve') || store.can('core:governance.respond') || store.can('core:governance.respond.assigned');
  const canAuditLedger = store.can('core:governance.view') || store.can('core:governance.manage') || store.can('core:governance.risk.manage') || store.can('core:governance.review') || store.can('core:governance.approve') || store.can('core:governance.audit');
  const links = [
    ...(canViewGovernance ? [
      { key: 'lifecycle', href: '#/governance', label: t('pages.governance.tabLifecycle'), icon: 'bi-archive' },
      { key: 'compliance', href: '#/governance/compliance', label: t('pages.governance.tabCompliance'), icon: 'bi-clipboard2-check' },
      { key: 'services', href: '#/governance/services', label: t('pages.governance.tabServices'), icon: 'bi-diagram-3' },
    ] : []),
    ...(canUseCompliance && !canViewGovernance ? [
      { key: 'compliance', href: '#/governance/compliance', label: t('pages.governance.tabCompliance'), icon: 'bi-clipboard2-check' },
      { key: 'services', href: '#/governance/services', label: t('pages.governance.tabServices'), icon: 'bi-diagram-3' },
    ] : []),
    ...(canAuditLedger ? [
      { key: 'audit', href: '#/governance/audit', label: t('pages.governance.tabAudit'), icon: 'bi-journal-check' },
    ] : []),
    ...(store.can('core:governance.privacy.manage') ? [
      { key: 'privacy', href: '#/governance/privacy', label: t('pages.governance.tabPrivacy'), icon: 'bi-person-lock' },
    ] : []),
  ];
  return `<nav class="tt-plugin-tree tt-project-tree" aria-label="${escapeHtml(t('pages.governance.navigation'))}" data-governance-sidebar>
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-shield-check" aria-hidden="true"></i>${escapeHtml(t('pages.governance.title'))}</div>
      <div class="tt-tree-links">${links.map((link) => `<a class="tt-tree-link${link.key === active ? ' active' : ''}" href="${link.href}"${link.key === active ? ' aria-current="page"' : ''} data-governance-nav="${link.key}"><i class="bi ${link.icon}" aria-hidden="true"></i><span>${escapeHtml(link.label)}</span></a>`).join('')}</div>
    </div>
  </nav>`;
}

export function renderGovernanceSidebar(shell, active = 'lifecycle') {
  if (!shell?.sidebarBodyEl) return;
  shell.sidebarBodyEl.innerHTML = governanceSidebarBodyHtml({ active });
}

export function hydratePluginSidebar(shell, path = '', pluginId = '') {
  if (!shell?.sidebarBodyEl) return false;
  const meta = store.state.meta || {};
  const id = pluginId || activePluginForPath(path, meta);
  if (!id) return false;
  if (!appEnabled(id, meta)) {
    shell.sidebarBodyEl.innerHTML = `<div class="tt-sidebar-loading-note p-3 text-body-secondary" data-plugin-sidebar-unavailable>${escapeHtml(t('errors.code.plugin_disabled'))}</div>`;
    return true;
  }
  if (id === 'governance') {
    const active = path.startsWith('/governance/audit') ? 'audit' : (path.startsWith('/governance/compliance') ? 'compliance' : (path.startsWith('/governance/services') ? 'services' : (path.startsWith('/governance/privacy') ? 'privacy' : 'lifecycle')));
    renderGovernanceSidebar(shell, active);
    return true;
  }
  return false;
}
