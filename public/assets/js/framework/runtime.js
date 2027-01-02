/**
 * Framework-owned browser UI runtime (#139).
 *
 * Renders generic app shell/rail/object tree/breadcrumbs/context switcher,
 * registers routes from projected screens, enforces screen/method decisions
 * from the effective-access projection, and renders generic list/detail/
 * create/edit/action/custom-slot screens through the generic method client.
 * It never reads roles/permissions or hard-codes app-specific route/sidebar
 * metadata; the server remains the enforcement boundary.
 */
import { store } from '../core/store.js';
import { escapeHtml, toast, confirmDialog } from '../core/dom.js';
import { hasAnyCapability } from '../core/authorization.js';
import { t, tOptional, getLocale } from '../i18n/messages.js';
import { renderEmptyState, renderAlert, renderChip, renderLoadingCard } from '../ui/components.js';
import { FormRenderer } from '../ui/form-renderer.js';
import { renderShell as renderAppShell, primaryActionLabel, canUsePrimaryAction } from '../ui/shell.js';
import { getFrameworkSlot } from './slots.js';
import {
  EffectiveAccessClient,
  CONTEXT_KEYS,
  normalizeFrameworkContext,
  parseHashQuery,
  buildFrameworkQuery,
  hashWithContext,
} from './effective-access.js';
import { FrameworkMethodClient, FrameworkQueryError, FrameworkAccessError, validateQueryIntent } from './method-client.js';

function isObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function text(key, fallback, vars = {}) {
  return tOptional(key, vars) ?? fallback;
}

function translated(label, labelKey, fallback = '') {
  if (labelKey) {
    const value = tOptional(labelKey);
    if (value) return value;
  }
  if (typeof label === 'string' && label !== '') return label;
  if (isObject(label)) {
    return label.en || label.de || label.ru || fallback;
  }
  return fallback;
}

function fieldLabel(field, fallback = '') {
  const meta = field?.metadata || field || {};
  return translated(meta.label, meta.labelKey, meta.name || field?.name || fallback);
}

function displayValue(value) {
  if (value === null || value === undefined) return '';
  if (Array.isArray(value)) return value.map((entry) => (isObject(entry) ? JSON.stringify(entry) : String(entry))).join(', ');
  if (isObject(value)) return JSON.stringify(value);
  if (typeof value === 'boolean') return value ? 'Yes' : 'No';
  return String(value);
}

function routeHref(route, context) {
  return hashWithContext(route, {}, context);
}

function findScreenForObject(app, objectType, kinds = []) {
  for (const screen of Object.values(app?.screens || {})) {
    if (screen?.object === objectType && kinds.includes(screen.kind) && typeof screen.route === 'string') return screen;
  }
  return null;
}

function screenPath(path) {
  return String(path || '').replace(/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/g, ':$1').replace(/\/+$/, '') || '/';
}

function pathSpecificity(path) {
  return String(path || '').split('/').filter(Boolean).reduce((score, part) => score + (part.startsWith(':') ? 1 : 10), 0);
}

const DEFAULT_PRIMARY_ACTIONS = {
  tiny_tickets: { id: 'new-incident', label: 'New incident', labelKey: 'shell.defaultNewIncident', icon: 'bi-plus-lg', href: '/tickets/new', permission: 'app:tiny_tickets:tickets.create' },
  scope_crepe: { id: 'new-project', label: 'New project', labelKey: 'pages.projects.newProject', icon: 'bi-plus-lg', href: '/projects?new=1', permission: 'projects.manage' },
  doc_drawer: { id: 'new-drawer', label: 'New drawer', labelKey: 'pages.drawer.newDrawer', icon: 'bi-plus-lg', href: '/drawer?new=1', permission: 'app:doc_drawer:drawer.manage' },
  sale_sail: { id: 'new-lead', label: 'New lead', labelKey: 'pages.saleSail.newLead', icon: 'bi-plus-lg', href: '/sale-sail?new=1', permission: 'app:sale_sail:manage' },
  skywriter: { id: 'add-site', label: 'Add site', labelKey: 'pages.skywriter.addSite', icon: 'bi-plus-lg', href: '/skywriter/sites?new=1', permission: 'app:skywriter:site.manage' },
};

const NAV_LABEL_KEYS = {
  Dashboard: 'nav.dashboard',
  Incidents: 'nav.incidents',
  Changes: 'nav.changes',
  'Configuration items': 'nav.configurationItems',
  Customers: 'nav.customers',
  'Data management': 'nav.dataManagement',
  'Data resources': 'nav.dataResources',
  DCIM: 'nav.dcim',
  Knowledge: 'nav.knowledge',
  Problems: 'nav.problems',
  Projects: 'nav.projects',
  Releases: 'nav.releases',
  Reports: 'nav.reports',
  'Routing rules': 'nav.routingRules',
  'Service requests': 'nav.serviceRequests',
  Services: 'nav.services',
  'SLA & calendars': 'nav.slaCalendars',
  'Support queues': 'nav.supportQueues',
  'Teams & groups': 'nav.teamsGroups',
  Views: 'nav.views',
};

function navLabel(link) {
  const label = link?.label;
  const labelKey = link?.labelKey || NAV_LABEL_KEYS[String(label || '')] || '';
  return translated(label, labelKey, link?.key || link?.screen || '');
}

function navRouteScore(route, path) {
  const cleanRoute = String(route || '').split('?')[0].replace(/\/+$/, '') || '/';
  const cleanPath = String(path || '').split('?')[0].replace(/\/+$/, '') || '/';
  if (cleanRoute === '/') return cleanPath === '/' ? 5000 : 0;
  if (cleanPath === cleanRoute) return 10000 + cleanRoute.length;
  if (cleanPath.startsWith(cleanRoute + '/')) return 1000 + cleanRoute.length;
  const regexSource = cleanRoute.split('/').map((part) => (part.startsWith(':') || part.startsWith('{') ? '[^/]+' : part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))).join('/');
  try {
    if (new RegExp('^' + regexSource + '$').test(cleanPath)) return 9000 + cleanRoute.length;
  } catch (error) { /* ignore malformed route patterns */ }
  return 0;
}

function rowHref(app, objectType, rowId, context) {
  if (!rowId) return null;
  const detail = findScreenForObject(app, objectType, ['detail', 'edit']);
  if (!detail) return null;
  const path = String(detail.route).replace(/\{id\}|:id/g, encodeURIComponent(String(rowId)));
  return routeHref(path, context);
}

function methodQueryIntentFromUrl(query = {}) {
  const intent = {};
  for (const [key, value] of Object.entries(query || {})) {
    if (['activeTeamId', 'workspaceId', 'workspaceType'].includes(key) || value === undefined || value === null || value === '') continue;
    intent[key] = value;
  }
  return intent;
}

export class FrameworkRuntime {
  constructor({ router = null, dataSource = null, root = null } = {}) {
    this.router = router;
    this.dataSource = dataSource;
    this.root = root;
    this.accessClient = dataSource ? new EffectiveAccessClient(dataSource) : null;
    this.projection = null;
    this.context = {};
    this.projectionContextKey = '';
    this.appProjections = new Map();
    this.forceProjectionRefresh = false;
    this.currentNav = null;
    this.currentRoute = null;
    this.registeredPaths = new Map();
    this.isRendering = false;
  }

  setRouter(router) {
    this.router = router;
    return this;
  }

  setDataSource(dataSource) {
    this.dataSource = dataSource;
    this.accessClient = new EffectiveAccessClient(dataSource);
    return this;
  }

  contextKey(context = this.context) {
    return CONTEXT_KEYS.map((key) => `${key}=${context?.[key] ?? ''}`).join('&');
  }

  hasAppDetail(appId, projection = this.projection) {
    const app = projection?.apps?.[appId];
    if (!isObject(app) || !isObject(app.objects)) return false;
    return Object.values(app.objects).some((object) => isObject(object?.methods));
  }

  mergeAppProjection(appProjection, appId) {
    if (!isObject(this.projection) || !isObject(appProjection)) return this.projection;
    const app = appProjection?.apps?.[appId];
    if (!isObject(app)) return this.projection;
    this.projection = {
      ...this.projection,
      etag: appProjection.etag || this.projection.etag,
      cache: isObject(appProjection.cache) ? appProjection.cache : this.projection.cache,
      apps: { ...(this.projection.apps || {}), [appId]: app },
      routes: { ...(this.projection.routes || {}), ...(appProjection.routes || {}) },
    };
    if (isObject(store?.state)) {
      store.state.frameworkAccess = this.projection;
    }
    return this.projection;
  }

  async ensureAppProjection(appId, { force = false } = {}) {
    if (!this.accessClient) throw new Error('Framework runtime requires a data source.');
    if (!appId) return this.projection;
    const cacheKey = `${this.projectionContextKey}|${appId}`;
    if (!force && this.appProjections.has(cacheKey)) {
      return this.mergeAppProjection(this.appProjections.get(cacheKey), appId);
    }
    const appProjection = await this.accessClient.fetch(this.context, { app: appId });
    this.appProjections.set(cacheKey, appProjection);
    return this.mergeAppProjection(appProjection, appId);
  }

  async loadProjection(context = {}, { force = false, view = 'shell' } = {}) {
    if (!this.accessClient) throw new Error('Framework runtime requires a data source.');
    const next = normalizeFrameworkContext({ ...this.context, ...context });
    const nextKey = this.contextKey(next);
    const contextChanged = nextKey !== this.projectionContextKey;
    this.context = next;
    if (!force && !contextChanged && this.projection) {
      return this.projection;
    }
    const options = view === 'shell' ? { view: 'shell' } : {};
    const projection = await this.accessClient.fetch(this.context, options);
    this.projection = projection;
    this.projectionContextKey = nextKey;
    this.appProjections.clear();
    if (isObject(store?.state)) {
      store.state.frameworkAccess = projection;
    }
    return projection;
  }

  contextFromLocation() {
    if (typeof window === 'undefined') return {};
    const parsed = parseHashQuery(window.location.hash || '');
    return normalizeFrameworkContext(parsed.query);
  }

  compileRoutes(projection) {
    const routes = [];
    for (const [appId, app] of Object.entries(projection?.apps || {})) {
      if (!isObject(app) || app.enabled === false) continue;
      for (const screen of Object.values(app.screens || {})) {
        if (!isObject(screen) || typeof screen.route !== 'string' || !screen.route.startsWith('/')) continue;
        routes.push({
          path: screenPath(screen.route),
          appId,
          objectType: screen.object,
          screenId: screen.id,
          screen,
        });
      }
    }
    routes.sort((a, b) => {
      const spec = pathSpecificity(b.path) - pathSpecificity(a.path);
      if (spec !== 0) return spec;
      return a.path.localeCompare(b.path);
    });
    return routes;
  }

  registerRoutes(router = this.router, projection = this.projection) {
    if (!router || !projection) return [];
    const compiled = this.compileRoutes(projection);
    for (const entry of compiled) {
      const key = entry.path;
      if (this.registeredPaths.has(key)) continue;
      this.registeredPaths.set(key, entry);
      router.add(entry.path, async (navCtx) => {
        await this.handleRoute({ ...navCtx, framework: entry });
      });
    }
    return compiled;
  }

  async bootstrap(router = this.router) {
    if (router) this.router = router;
    this.context = this.contextFromLocation();
    const projection = await this.loadProjection(this.context, { force: true, view: 'shell' });
    this.registerRoutes(this.router, projection);
    return projection;
  }

  findScreen(projection, navCtx) {
    const binding = navCtx?.framework;
    const app = binding?.appId ? projection?.apps?.[binding.appId] : null;
    if (app && binding?.screenId && app.screens?.[binding.screenId]) {
      return { appId: binding.appId, app, screen: app.screens[binding.screenId], binding };
    }
    const wantedPath = screenPath(navCtx?.path || '');
    for (const [appId, candidate] of Object.entries(projection?.apps || {})) {
      for (const screen of Object.values(candidate?.screens || {})) {
        if (screen?.route && screenPath(screen.route) === wantedPath) {
          return { appId, app: candidate, screen, binding: { appId, screenId: screen.id, objectType: screen.object, path: screenPath(screen.route) } };
        }
      }
    }
    return null;
  }

  createRoot() {
    if (this.root) {
      this.root.innerHTML = '';
      return this.root;
    }
    const current = typeof document !== 'undefined' ? document.getElementById('app') : null;
    if (!current) return document.body;
    const next = current.cloneNode(false);
    current.replaceWith(next);
    return next;
  }

  appRailHtml(projection, activeAppId) {
    const meta = store.state.meta || {};
    const available = meta?.workspacePlugins?.available || {};
    const enabled = Array.isArray(meta?.workspacePlugins?.enabled) ? meta.workspacePlugins.enabled : [];
    const candidates = isObject(projection?.apps) ? projection.apps : {};
    const orderedIds = [];
    const addId = (id) => {
      if (!id || orderedIds.includes(id) || !isObject(candidates[id])) return;
      if (candidates[id].enabled === false && id !== 'core') return;
      const pluginMeta = isObject(available[id]) ? available[id] : {};
      if (pluginMeta.frontend?.mode === 'remote' || pluginMeta.standaloneDeployment?.mode === 'remote') return;
      orderedIds.push(id);
    };
    addId('tiny_tickets');
    for (const id of enabled) {
      if (id === 'tiny_tickets' || id === 'core') continue;
      addId(id);
    }
    for (const id of Object.keys(candidates)) {
      if (id !== 'core') addId(id);
    }
    if (meta?.platform?.canAccessSetup !== false && isObject(candidates.core)) {
      orderedIds.push('core');
    }
    const items = orderedIds.map((id) => {
      const candidate = candidates[id] || {};
      const entry = isObject(available[id]) ? available[id] : {};
      const isCore = id === 'core';
      const label = isCore
        ? text('shell.administration', 'Administration')
        : (entry.label || entry.brand || candidate.label || candidate.brand || id);
      const icon = isCore ? 'bi-gear-wide-connected' : (entry.railIcon || entry.icon || candidate.icon || 'bi-grid');
      const route = isCore ? '/admin/overview' : (candidate.landing?.route || entry.entryRoute || '/');
      const shortLabel = isCore ? '' : (entry.railShortLabel || String(candidate.brand || candidate.label || id).split(/\s+/).map((part) => part[0]).join('').slice(0, 2).toUpperCase());
      const active = id === activeAppId;
      const href = route ? routeHref(route, this.context) : '#';
      return `<a class="tt-app-rail-link${active ? ' active' : ''}${isCore ? ' tt-app-rail-setup' : ''}" data-framework-app="${escapeHtml(id)}" href="${escapeHtml(href)}" title="${escapeHtml(label)}" aria-label="${escapeHtml(label)}"${active ? ' aria-current="true"' : ''}>
        <span class="tt-app-rail-icon"><i class="bi ${escapeHtml(icon)}" aria-hidden="true"></i></span>
        ${shortLabel ? `<span class="tt-app-rail-code">${escapeHtml(shortLabel)}</span>` : ''}
      </a>`;
    }).join('');
    return `<nav class="tt-app-rail tt-framework-app-rail" data-framework-app-rail aria-label="${escapeHtml(text('framework.appRail', 'Applications'))}">${items}</nav>`;
  }

  navigationGroups(appId, app) {
    const groups = (Array.isArray(app?.navigation) ? app.navigation : [])
      .filter((group) => isObject(group))
      .map((group) => ({
        id: String(group.id || group.label || 'general'),
        label: group.label || group.id || '',
        labelKey: group.labelKey || '',
        icon: group.icon || 'bi-folder2',
        links: (Array.isArray(group.links) ? group.links : []).filter((link) => isObject(link) && link.route).map((link) => ({ ...link })),
      }));
    const ensureGroup = (id, label, icon = 'bi-folder2') => {
      let group = groups.find((candidate) => candidate.id === id || candidate.label.toLowerCase() === String(label).toLowerCase());
      if (!group) {
        group = { id, label, labelKey: '', icon, links: [] };
        groups.push(group);
      }
      return group;
    };
    if (appId === 'tiny_tickets') {
      const dataGroup = ensureGroup('data', 'Data', 'bi-database');
      const insertBefore = (route, link) => {
        const index = dataGroup.links.findIndex((candidate) => String(candidate.route || '') === route);
        if (index >= 0) dataGroup.links.splice(index, 0, link);
        else dataGroup.links.push(link);
      };
      if (hasAnyCapability(['core:data.manage', 'core:data.approve', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:service_catalog.manage', 'app:tiny_tickets:service_catalog.manageOwn'])) {
        if (!dataGroup.links.some((link) => link.route === '/data')) {
          insertBefore('/data/routing', { key: 'data', route: '/data', label: 'Data management', labelKey: 'nav.dataManagement', icon: 'bi-tags-fill' });
        }
      }
      if (hasAnyCapability(['core:data.manage', 'core:data.approve', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'core:delegated.groups'])) {
        if (!dataGroup.links.some((link) => link.route === '/data/groups')) {
          insertBefore('/customers', { key: 'groups', route: '/data/groups', label: 'Teams & groups', labelKey: 'nav.teamsGroups', icon: 'bi-diagram-3-fill' });
        }
      }
    }
    if (appId === 'core') {
      const sections = Array.isArray(store.state.meta?.platform?.adminSections) ? store.state.meta.platform.adminSections : [];
      for (const section of sections) {
        if (!isObject(section) || typeof section.href !== 'string' || !section.href) continue;
        const permissions = Array.isArray(section.permissions) ? section.permissions : [];
        if (permissions.length && !hasAnyCapability(permissions)) continue;
        const groupId = String(section.group || 'Apps').toLowerCase().replace(/[^a-z0-9]+/g, '_');
        const group = ensureGroup(groupId, String(section.group || 'Apps'), section.icon || 'bi-grid');
        if (!group.links.some((link) => link.route === section.href)) {
          group.links.push({
            key: String(section.id || section.href),
            route: section.href,
            label: String(section.label || section.id || section.href),
            icon: section.icon || 'bi-grid',
          });
        }
      }
    }
    const activeScores = new Map();
    let best = { score: 0, key: null };
    const path = this.currentNav?.path || '';
    for (const group of groups) {
      for (const link of group.links) {
        const score = navRouteScore(link.route, path);
        activeScores.set(link, score);
        if (score > best.score) best = { score, key: link };
      }
    }
    return groups.filter((group) => group.links.length).map((group) => ({
      ...group,
      links: group.links.map((link) => ({ ...link, active: link === best.key && best.score > 0 })),
    }));
  }

  sidebarHtml(app, appId, projection, path) {
    if (!appId || !isObject(app)) return null;
    const meta = store.state.meta || {};
    const plugin = isObject(meta?.workspacePlugins?.available?.[appId]) ? meta.workspacePlugins.available[appId] : {};
    const isCore = appId === 'core';
    const isTiny = appId === 'tiny_tickets';
    const pluginLike = !isCore && !isTiny;
    const tenant = store.state.tenant || {};
    const brand = isCore
      ? text('shell.administration', 'Administration')
      : (plugin.brand || plugin.label || app.brand || app.label || appId);
    const icon = isCore ? 'bi-gear-wide-connected' : (plugin.railIcon || app.icon || 'bi-grid');
    const landing = isCore ? '/admin/overview' : (app.landing?.route || plugin.entryRoute || '/');
    const sidebarNote = isCore
      ? text('shell.installationTenantAdmin', 'Installation & tenant administration')
      : (plugin.sidebarNote || text('shell.defaultSidebarNote', 'Service desk workspace'));
    let action = isObject(plugin.primaryAction) ? plugin.primaryAction : (DEFAULT_PRIMARY_ACTIONS[appId] || null);
    if (!action && isTiny) action = DEFAULT_PRIMARY_ACTIONS.tiny_tickets;
    const actionHtml = action && canUsePrimaryAction(action, meta, appId)
      ? `<a class="btn btn-primary tt-new-btn" data-plugin-primary-action="${escapeHtml(action.id || '')}" href="#${escapeHtml(action.href || landing)}"><i class="bi ${escapeHtml(action.icon || 'bi-plus-lg')}" aria-hidden="true"></i><span>${escapeHtml(primaryActionLabel(action))}</span></a>`
      : '';
    const head = `<div class="tt-sidebar-head${pluginLike ? ' tt-plugin-sidebar-head' : ''}">
      <a class="tt-brand" href="${escapeHtml(routeHref(landing, {}))}" aria-label="${escapeHtml(pluginLike ? text('ui.pluginSidebar.brandOverview', '{{brand}} overview', { brand }) : brand)}">
        <span class="tt-brand-mark${pluginLike ? ' tt-plugin-brand-mark' : ''}"><i class="bi ${escapeHtml(icon)}" aria-hidden="true"></i></span>
        <span class="tt-brand-text">
          <span class="tt-brand-name">${escapeHtml(brand)}</span>
          <span class="tt-brand-tenant" title="${escapeHtml(tenant?.name || '')}">${escapeHtml(tenant?.name || '')}</span>
        </span>
      </a>
      ${actionHtml}
    </div>`;
    const actor = projection?.actor || {};
    const teamIds = Array.from(new Set([
      ...(Array.isArray(actor.teamIds) ? actor.teamIds : []),
      ...(Array.isArray(actor.memberTeamIds) ? actor.memberTeamIds : []),
      ...(this.context.activeTeamId ? [this.context.activeTeamId] : []),
    ])).filter(Boolean);
    const activeTeam = this.context.activeTeamId || actor.activeTeamId || '';
    const teamHtml = teamIds.length
      ? `<div class="tt-sidebar-context px-2 pb-2" data-framework-context-switcher>
          <label class="form-label small fw-semibold" for="tt-framework-team">${escapeHtml(text('framework.context.team', 'Team context'))}</label>
          <select class="form-select form-select-sm" id="tt-framework-team" data-framework-context-team aria-label="${escapeHtml(text('framework.context.team', 'Team context'))}">${['', ...teamIds].map((id) => `<option value="${escapeHtml(id)}"${id === activeTeam ? ' selected' : ''}>${escapeHtml(id || text('framework.context.defaultTeam', 'All teams'))}</option>`).join('')}</select>
        </div>`
      : '';
    const groups = this.navigationGroups(appId, app);
    const navClass = pluginLike ? 'tt-tree-group' : 'tt-nav-section';
    const groupsHtml = groups.map((group) => {
      const groupLabel = translated(group.label, group.labelKey, group.id);
      const linksHtml = group.links.map((link) => {
        const screen = link.screen ? app.screens?.[link.screen] : null;
        const objectId = screen?.object || '';
        const href = routeHref(link.route, this.context);
        const attrs = `data-framework-nav="${escapeHtml(link.key || link.screen || link.route)}"${objectId ? ` data-framework-tree-node="${escapeHtml(objectId)}"` : ''} href="${escapeHtml(href)}"${link.active ? ' aria-current="page"' : ''}`;
        if (pluginLike) {
          return `<a class="tt-tree-link${link.active ? ' active' : ''}" ${attrs}><i class="bi ${escapeHtml(link.icon || 'bi-square')}" aria-hidden="true"></i><span>${escapeHtml(navLabel(link))}</span></a>`;
        }
        return `<a class="tt-nav-link${link.active ? ' active' : ''}" ${attrs}><i class="bi ${escapeHtml(link.icon || 'bi-square')}" aria-hidden="true"></i><span>${escapeHtml(navLabel(link))}</span></a>`;
      }).join('');
      if (pluginLike) {
        return `<div class="${navClass}" data-framework-nav-group="${escapeHtml(group.id)}">
          <div class="tt-tree-label"><i class="bi ${escapeHtml(group.icon || 'bi-folder2')}" aria-hidden="true"></i>${escapeHtml(groupLabel)}</div>
          <div class="tt-tree-links">${linksHtml}</div>
        </div>`;
      }
      return `<div class="${navClass}" data-framework-nav-group="${escapeHtml(group.id)}">
        <div class="tt-nav-label">${escapeHtml(pluginLike ? groupLabel : (group.labelKey ? translated(group.label, group.labelKey, group.label) : groupLabel))}</div>
        <nav class="nav flex-column gap-1" aria-label="${escapeHtml(groupLabel)}">${linksHtml}</nav>
      </div>`;
    }).join('');
    const navHtml = `<div class="tt-sidebar-nav${pluginLike ? ' tt-plugin-sidebar-nav' : ''}" data-framework-sidebar-nav>${teamHtml}${groupsHtml}</div>`;
    const noteIcon = isCore ? 'bi-gear-wide-connected' : (pluginLike ? 'bi-people' : 'bi-shield-lock');
    const noteSub = isTiny
      ? `${text('locale.' + getLocale(), getLocale())} - v${store.state.meta?.app?.version || '1.0.0'}`
      : (pluginLike ? text('ui.pluginSidebar.workspacePluginNote', 'Workspace plugin') : text('shell.installationTenantAdmin', 'Installation & tenant administration'));
    const foot = `<div class="tt-sidebar-foot"><div class="tt-sidebar-note"><i class="bi ${noteIcon}" aria-hidden="true"></i><span>${escapeHtml(sidebarNote)}<br><span class="text-body-secondary">${escapeHtml(noteSub)}</span></span></div></div>`;
    return head + navHtml + foot;
  }

  renderShell({ app, appId, projection, screen, object, title, subtitle, actionsHtml = '', contentHtml = '', denied = false }) {
    const path = this.currentNav?.path || screen?.route || '';
    let shellAppId = appId;
    let shellApp = app;
    if (appId === 'core' && !String(path || '').startsWith('/admin')) {
      const tinyApp = projection?.apps?.tiny_tickets;
      if (isObject(tinyApp) && tinyApp.enabled !== false && Object.values(tinyApp.objects || {}).some((candidate) => isObject(candidate?.methods))) {
        shellAppId = 'tiny_tickets';
        shellApp = tinyApp;
      }
    }
    const contextMeta = JSON.stringify({ activeTeamId: this.context.activeTeamId || null, workspaceId: this.context.workspaceId || null, workspaceType: this.context.workspaceType || null, scopeType: this.context.scopeType || null });
    const sidebarHtml = shellAppId === 'core' ? null : this.sidebarHtml(shellApp, shellAppId, projection, path);
    const appRailHtml = Object.keys(projection?.apps || {}).length ? this.appRailHtml(projection, shellAppId) : null;
    const shell = renderAppShell({
      path,
      title,
      subtitle,
      actionsHtml,
      contentHtml,
      appId: shellAppId || null,
      sidebarHtml,
      appRailHtml,
      framework: {
        appId: appId || '',
        etag: projection?.etag || '',
        fingerprint: projection?.contextFingerprint || '',
        context: contextMeta,
      },
      onTenantChanged: () => {
        this.forceProjectionRefresh = true;
        this.appProjections.clear();
      },
    });
    const shellEl = shell.app.querySelector('[data-framework-shell]');
    if (shellEl && denied) shellEl.classList.add('is-framework-denied');
    shell.titleEl?.setAttribute('data-framework-title', '');
    shell.subtitleEl?.setAttribute('data-framework-subtitle', '');
    shell.actionsEl?.setAttribute('data-framework-page-actions', '');
    shell.contentEl?.removeAttribute('data-page-body');
    shell.contentEl?.setAttribute('data-framework-content', '');
    const breadcrumbsHtml = [
      app ? `<a href="${escapeHtml(routeHref(app.landing?.route || '/', this.context))}" data-framework-breadcrumb="app">${escapeHtml(translated(app.label, '', appId))}</a>` : '',
      object ? `<span data-framework-breadcrumb="object">${escapeHtml(translated(object.label, '', object.id))}</span>` : '',
      screen ? `<span data-framework-breadcrumb="screen">${escapeHtml(translated(screen.title, screen.titleKey, screen.id))}</span>` : '',
    ].filter(Boolean).join('<span class="mx-1">/</span>');
    const topbar = shell.app.querySelector('.tt-topbar');
    let breadcrumbsEl = null;
    if (topbar && breadcrumbsHtml) {
      breadcrumbsEl = document.createElement('nav');
      breadcrumbsEl.className = 'visually-hidden';
      breadcrumbsEl.setAttribute('data-framework-breadcrumbs', '');
      breadcrumbsEl.setAttribute('aria-label', text('framework.breadcrumbs', 'Breadcrumb'));
      breadcrumbsEl.innerHTML = breadcrumbsHtml;
      topbar.appendChild(breadcrumbsEl);
    }
    const teamSelect = shell.app.querySelector('[data-framework-context-team]');
    if (teamSelect) {
      teamSelect.addEventListener('change', async () => {
        await this.switchContext({ activeTeamId: teamSelect.value || null });
      });
    }
    return {
      root: shell.app,
      contentEl: shell.contentEl,
      actionsEl: shell.actionsEl,
      titleEl: shell.titleEl,
      subtitleEl: shell.subtitleEl,
      breadcrumbsEl,
    };
  }

  renderDenied({ app, appId, screen, projection, reason, notFound = false }) {
    const title = notFound
      ? text('framework.notFoundTitle', 'Page not found')
      : text('framework.deniedTitle', 'Access denied');
    const message = notFound
      ? text('framework.notFoundMessage', 'The requested framework screen is not available.')
      : text('framework.deniedMessage', 'Your current context does not allow this screen.');
    const html = `<div class="tt-card" data-framework-denied data-framework-reason="${escapeHtml(reason || (notFound ? 'not_found' : 'denied_default'))}">
      <div class="tt-card-body tt-error-page">
        <div class="display-4 text-body-secondary mb-2">${notFound ? '404' : '403'}</div>
        <h2 class="h5 fw-bold mb-2">${escapeHtml(title)}</h2>
        <p class="text-body-secondary mb-2">${escapeHtml(message)}</p>
        <p class="small text-body-secondary mb-0" data-framework-denial-code>${escapeHtml(String(reason || (notFound ? 'not_found' : 'denied_default')))}</p>
      </div>
    </div>`;
    return this.renderShell({ app, appId, projection, screen, object: null, title, subtitle: '', contentHtml: html, denied: true });
  }

  async handleRoute(navCtx) {
    if (this.isRendering) return;
    this.isRendering = true;
    try {
      this.currentNav = { ...navCtx };
      const fromQuery = normalizeFrameworkContext(navCtx?.query || {});
      const fromHash = this.contextFromLocation();
      const nextContext = normalizeFrameworkContext({ ...this.context, ...fromHash, ...fromQuery });
      const contextChanged = this.contextKey(nextContext) !== this.projectionContextKey;
      const force = this.forceProjectionRefresh || contextChanged || !this.projection;
      this.context = nextContext;
      let projection;
      try {
        if (force) {
          this.forceProjectionRefresh = false;
          projection = await this.loadProjection(this.context, { force: true, view: 'shell' });
        } else {
          projection = this.projection;
        }
      } catch (error) {
        this.renderShell({
          app: null,
          appId: '',
          projection: this.projection || {},
          screen: null,
          object: null,
          title: text('framework.loadErrorTitle', 'Unable to load effective access'),
          subtitle: '',
          contentHtml: renderAlert({ tone: 'danger', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(error?.message || text('framework.loadError', 'The page could not be loaded.')) }),
          denied: true,
        });
        return;
      }
      let found = this.findScreen(projection, navCtx);
      if (found && !this.hasAppDetail(found.appId, projection)) {
        try {
          projection = await this.ensureAppProjection(found.appId);
          if (found.appId === 'core' && !String(navCtx?.path || '').startsWith('/admin') && projection?.apps?.tiny_tickets?.enabled !== false) {
            try { projection = await this.ensureAppProjection('tiny_tickets'); } catch (error) { /* keep core shell */ }
          }
          found = this.findScreen(projection, navCtx) || found;
        } catch (error) {
          this.renderShell({
            app: null,
            appId: '',
            projection: this.projection || {},
            screen: null,
            object: null,
            title: text('framework.loadErrorTitle', 'Unable to load effective access'),
            subtitle: '',
            contentHtml: renderAlert({ tone: 'danger', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(error?.message || text('framework.loadError', 'The page could not be loaded.')) }),
            denied: true,
          });
          return;
        }
      }
      if (!found) {
        this.renderDenied({ app: null, appId: '', screen: null, projection, reason: 'not_found', notFound: true });
        return;
      }
      const { app, appId, screen } = found;
      const object = app.objects?.[screen.object] || null;
      this.currentRoute = { ...found, navCtx, projection };
      if (screen.allowed !== true) {
        this.renderDenied({ app, appId, screen, projection, reason: screen.reason || 'denied_default' });
        return;
      }
      if (!object) {
        this.renderDenied({ app, appId, screen, projection, reason: 'object_unavailable', notFound: true });
        return;
      }
      const client = new FrameworkMethodClient(this.dataSource, projection);
      const title = translated(screen.title, screen.titleKey, '');
      const subtitle = translated(screen.subtitle, screen.subtitleKey, '');
      const shell = this.renderShell({
        app,
        appId,
        projection,
        screen,
        object,
        title,
        subtitle,
        contentHtml: renderLoadingCard({ title: text('framework.loading', 'Loading…') }),
      });
      await this.renderScreen({ app, appId, object, screen, projection, client, shell, navCtx: { ...navCtx, ...found } });
    } finally {
      this.isRendering = false;
    }
  }

  async renderScreen({ app, appId, object, screen, projection, client, shell, navCtx }) {
    const slots = async () => this.mountSlots({ app, appId, object, screen, projection, client, shell, navCtx });
    try {
      if (screen.kind === 'list') {
        await this.renderList({ app, appId, object, screen, projection, client, shell, navCtx, slots });
      } else if (screen.kind === 'detail') {
        await this.renderDetail({ app, appId, object, screen, projection, client, shell, navCtx, slots });
      } else if (screen.kind === 'create') {
        await this.renderFormScreen({ app, appId, object, screen, projection, client, shell, navCtx, mode: 'create', slots });
      } else if (screen.kind === 'edit') {
        await this.renderFormScreen({ app, appId, object, screen, projection, client, shell, navCtx, mode: 'edit', slots });
      } else if (screen.kind === 'action') {
        await this.renderActionScreen({ app, appId, object, screen, projection, client, shell, navCtx, slots });
      } else {
        shell.contentEl.innerHTML = `<div class="tt-card" data-framework-screen data-screen-kind="${escapeHtml(screen.kind)}" data-screen-id="${escapeHtml(screen.id)}"><div class="tt-card-body"><h2 class="h5">${escapeHtml(translated(screen.title, screen.titleKey, screen.id))}</h2><p class="text-body-secondary mb-0">${escapeHtml(translated(screen.subtitle, screen.subtitleKey, ''))}</p></div></div>`;
        await slots();
      }
    } catch (error) {
      if (error instanceof FrameworkAccessError) {
        shell.contentEl.innerHTML = `<div class="tt-card" data-framework-denied data-framework-reason="${escapeHtml(error.reason)}"><div class="tt-card-body tt-error-page"><h2 class="h5 fw-bold mb-2">${escapeHtml(text('framework.deniedTitle', 'Access denied'))}</h2><p class="text-body-secondary mb-0">${escapeHtml(error.message)}</p></div></div>`;
      } else if (error instanceof FrameworkQueryError) {
        shell.contentEl.innerHTML = this.validationHtml(error.fields);
      } else {
        shell.contentEl.innerHTML = renderAlert({ tone: 'danger', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(error?.message || text('framework.loadError', 'The page could not be loaded.')) });
      }
    }
  }

  validationHtml(fields = {}) {
    const list = Object.entries(fields || {}).map(([field, message]) => `<li><strong>${escapeHtml(field)}</strong>: ${escapeHtml(String(message))}</li>`).join('');
    return `<div class="tt-card" data-framework-query-errors><div class="tt-card-body">${renderAlert({ tone: 'danger', icon: 'bi-exclamation-triangle', contentHtml: `<strong>${escapeHtml(text('framework.validationTitle', 'Check the query fields'))}</strong><ul class="mb-0 mt-2">${list}</ul>` })}</div></div>`;
  }

  methodSummaryHtml(method) {
    if (!method) return '';
    const badges = [];
    for (const obligation of Array.isArray(method.obligations) ? method.obligations : []) {
      badges.push(`<span data-framework-obligation="${escapeHtml(obligation)}">${escapeHtml(obligation)}</span>`);
    }
    if (method.requiresApproval && !badges.some((b) => b.includes('require_approval'))) badges.push('<span data-framework-obligation="require_approval">require_approval</span>');
    if (method.fields?.readOnly) badges.push(`<span data-framework-read-only>${escapeHtml(text('framework.readOnly', 'Read-only'))}</span>`);
    return badges.length ? `<div class="d-flex flex-wrap gap-2" data-framework-obligations>${badges.join('')}</div>` : '';
  }

  globalActionsHtml({ app, object, projection, context, client, shell }) {
    const actions = (object.actions || []).filter((action) => action.allowed === true && (action.placement === 'global' || action.placement === 'detail' || action.placement === 'row'));
    return actions.map((action) => {
      const method = object.methods?.[action.operation];
      const actionMeta = action.action || method?.action || {};
      const label = translated(actionMeta.label, actionMeta.labelKey, action.operation);
      if (action.placement === 'global') {
        if (method?.operation === 'create' || method?.operation === 'list' || method?.operation === 'count' || method?.operation === 'export') {
          return '';
        }
        const createScreen = findScreenForObject(app, object.id, ['create']);
        const existingCreate = method?.operation === 'create' ? createScreen : null;
        if (existingCreate?.route) return `<a class="btn btn-primary btn-sm" data-framework-action="${escapeHtml(action.operation)}" href="${escapeHtml(routeHref(existingCreate.route, context))}"><i class="bi ${escapeHtml(actionMeta.icon || 'bi-plus-lg')}" aria-hidden="true"></i> ${escapeHtml(label)}</a>`;
        if (method?.operation === 'create') return '';
        return `<button type="button" class="btn btn-primary btn-sm" data-framework-action="${escapeHtml(action.operation)}" data-object-type="${escapeHtml(object.id)}"><i class="bi ${escapeHtml(actionMeta.icon || 'bi-lightning-charge')}" aria-hidden="true"></i> ${escapeHtml(label)}</button>`;
      }
      return '';
    }).join('');
  }

  async renderList({ app, appId, object, screen, projection, client, shell, navCtx, slots }) {
    const listMethod = (screen?.operation && object.methods?.[screen.operation]) || object.methods?.list || null;
    if (!listMethod || listMethod.allowed !== true) {
      shell.contentEl.innerHTML = `<div class="tt-card" data-framework-denied data-framework-reason="${escapeHtml(listMethod?.reason || 'method_unavailable')}"><div class="tt-card-body tt-error-page"><h2 class="h5 fw-bold mb-2">${escapeHtml(text('framework.deniedTitle', 'Access denied'))}</h2><p class="text-body-secondary mb-0">${escapeHtml(listMethod?.reason || 'method_unavailable')}</p></div></div>`;
      return;
    }
    const contract = listMethod.query || null;
    const initialIntent = methodQueryIntentFromUrl(navCtx?.query || {});
    const createScreen = findScreenForObject(app, object.id, ['create']);
    const createMethod = object.methods?.create || null;
    const actionsHtml = (createMethod?.allowed === true && createScreen?.route)
      ? `<a class="btn btn-primary" data-framework-new href="${escapeHtml(routeHref(createScreen.route, this.context))}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(translated(createScreen.title, createScreen.titleKey, createMethod.action?.label || 'New'))}</a>`
      : this.globalActionsHtml({ app, object, projection, context: this.context, client, shell });
    if (shell.actionsEl) shell.actionsEl.innerHTML = actionsHtml;

    const filterFields = contract && isObject(contract.filters) ? Object.entries(contract.filters) : [];
    const filtersHtml = filterFields.map(([name, def]) => {
      const fieldName = def?.field || name;
      const field = object.fields?.[fieldName] || {};
      const options = field?.metadata?.enum || field?.metadata?.options;
      let control;
      if (Array.isArray(options) && options.length) {
        control = `<select class="form-select" data-framework-filter="${escapeHtml(name)}"><option value="">${escapeHtml(text('framework.filter.any', 'Any'))}</option>${options.map((opt) => `<option value="${escapeHtml(String(opt))}"${String(initialIntent[name] ?? '') === String(opt) ? ' selected' : ''}>${escapeHtml(String(opt))}</option>`).join('')}</select>`;
      } else {
        control = `<input class="form-control" data-framework-filter="${escapeHtml(name)}" value="${escapeHtml(String(initialIntent[name] ?? ''))}">`;
      }
      return `<div class="tt-filter"><label class="form-label small">${escapeHtml(fieldLabel(field, name))}</label>${control}</div>`;
    }).join('');
    const searchHtml = contract && Array.isArray(contract.search) && contract.search.length
      ? `<div class="tt-filter tt-filter-grow"><label class="form-label small">${escapeHtml(text('framework.search', 'Search'))}</label><input class="form-control" type="search" data-framework-search value="${escapeHtml(String(initialIntent.search ?? ''))}" placeholder="${escapeHtml(text('framework.searchPlaceholder', 'Search…'))}"></div>`
      : '';
    const sortAllowed = Array.isArray(contract?.sorts) ? contract.sorts : [];
    const sortHtml = sortAllowed.length
      ? `<div class="tt-filter"><label class="form-label small">${escapeHtml(text('framework.sort', 'Sort'))}</label><select class="form-select" data-framework-sort>${sortAllowed.map((sort) => `<option value="${escapeHtml(sort)}"${(initialIntent.sort || contract.defaultSort) === sort ? ' selected' : ''}>${escapeHtml(sort)}</option>`).join('')}</select></div>
         <div class="tt-filter"><label class="form-label small">${escapeHtml(text('framework.order', 'Order'))}</label><select class="form-select" data-framework-order><option value="asc"${(initialIntent.order || contract.defaultOrder) === 'asc' ? ' selected' : ''}>${escapeHtml(text('framework.asc', 'Ascending'))}</option><option value="desc"${(initialIntent.order || contract.defaultOrder) === 'desc' ? ' selected' : ''}>${escapeHtml(text('framework.desc', 'Descending'))}</option></select></div>`
      : '';
    const scopeAllowed = Array.isArray(contract?.scopeKinds) ? contract.scopeKinds : [];
    const scopeHtml = scopeAllowed.length
      ? `<div class="tt-filter"><label class="form-label small">${escapeHtml(text('framework.scope', 'Scope'))}</label><select class="form-select" data-framework-scope>${scopeAllowed.map((scope) => `<option value="${escapeHtml(scope)}"${(initialIntent.scopeType || contract.scopeKinds[0]) === scope ? ' selected' : ''}>${escapeHtml(scope)}</option>`).join('')}</select></div>
         <div class="tt-filter"><label class="form-label small">${escapeHtml(text('framework.scopeId', 'Scope id'))}</label><input class="form-control" data-framework-scope-id value="${escapeHtml(String(initialIntent.scopeId ?? ''))}"></div>`
      : '';
    const limitHtml = contract
      ? `<input type="hidden" data-framework-limit value="${escapeHtml(String(initialIntent.limit ?? contract.defaultLimit ?? ''))}"><input type="hidden" data-framework-offset value="${escapeHtml(String(initialIntent.offset ?? '0'))}">`
      : '';
    shell.contentEl.innerHTML = `<section class="tt-framework-list" data-framework-screen data-screen-kind="list" data-screen-id="${escapeHtml(screen.id)}" data-object-type="${escapeHtml(object.id)}">
      <form class="tt-filter-bar" data-framework-query-form>
        <div class="d-flex flex-wrap gap-2 align-items-end">${filtersHtml}${searchHtml}${sortHtml}${scopeHtml}</div>
        <div class="tt-filter-actions"><button type="submit" class="btn btn-outline-primary btn-sm" data-framework-filter-submit>${escapeHtml(text('framework.applyFilter', 'Apply'))}</button></div>
        ${limitHtml}
      </form>
      ${this.methodSummaryHtml(listMethod)}
      <div data-framework-query-errors-host></div>
      <div class="tt-card mt-3"><div class="tt-card-body" data-framework-list-host>${renderLoadingCard({ title: text('framework.loading', 'Loading…') })}</div></div>
    </section>`;

    const loadRows = async (intent) => {
      const host = shell.contentEl.querySelector('[data-framework-list-host]');
      const errorsHost = shell.contentEl.querySelector('[data-framework-query-errors-host]');
      if (!contract) {
        errorsHost.innerHTML = '';
      } else {
        const validation = validateQueryIntent(contract, intent);
        if (!validation.valid) {
          errorsHost.innerHTML = this.validationHtml(validation.errors);
          return;
        }
        errorsHost.innerHTML = '';
      }
      try {
        const payload = await client.list(appId, object.id, listMethod.operation, { query: intent });
        this.syncQueryToUrl(navCtx?.path || screen.route, intent);
        if (!payload.rows.length) {
          host.innerHTML = renderEmptyState({ icon: 'bi-inbox', title: text('framework.emptyTitle', 'No records'), message: text('framework.emptyMessage', 'No records match the current projection and filters.') });
          return;
        }
        host.innerHTML = this.listTableHtml({ app, appId, object, screen, projection, client, payload, context: this.context });
      } catch (error) {
        host.innerHTML = error instanceof FrameworkQueryError
          ? this.validationHtml(error.fields)
          : renderAlert({ tone: 'danger', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(error?.message || text('framework.loadError', 'The page could not be loaded.')) });
      }
    };
    const form = shell.contentEl.querySelector('[data-framework-query-form]');
    form?.addEventListener('submit', async (event) => {
      event.preventDefault();
      const intent = {};
      shell.contentEl.querySelectorAll('[data-framework-filter]').forEach((input) => {
        if (input.value !== '') intent[input.dataset.frameworkFilter] = input.value;
      });
      const searchInput = shell.contentEl.querySelector('[data-framework-search]');
      if (searchInput?.value) intent.search = searchInput.value;
      const sort = shell.contentEl.querySelector('[data-framework-sort]');
      if (sort?.value) intent.sort = sort.value;
      const order = shell.contentEl.querySelector('[data-framework-order]');
      if (order?.value) intent.order = order.value;
      const scope = shell.contentEl.querySelector('[data-framework-scope]');
      if (scope?.value) intent.scopeType = scope.value;
      const scopeId = shell.contentEl.querySelector('[data-framework-scope-id]');
      if (scopeId?.value) intent.scopeId = scopeId.value;
      const limit = shell.contentEl.querySelector('[data-framework-limit]');
      if (limit?.value) intent.limit = limit.value;
      await loadRows(intent);
    });
    shell.contentEl.addEventListener('click', async (event) => {
      const actionBtn = event.target.closest('[data-framework-action]');
      if (!actionBtn) return;
      const operation = actionBtn.dataset.frameworkAction;
      try {
        if (await this.confirmIfNeeded(object.methods?.[operation])) {
          const result = await client.mutate(appId, object.id, operation, { body: {} });
          toast(text('framework.saved', 'Action completed.'), { type: 'success' });
          shell.contentEl.querySelector('[data-framework-action-result]')?.remove();
          const pre = document.createElement('pre');
          pre.dataset.frameworkActionResult = '';
          pre.textContent = JSON.stringify(result, null, 2);
          shell.contentEl.prepend(pre);
        }
      } catch (error) {
        toast(error?.message || text('framework.actionFailed', 'Action failed.'), { type: 'danger' });
      }
    });
    await loadRows(initialIntent);
    await slots();
  }

  listTableHtml({ app, object, top, payload, context }) {
    const method = object.methods?.list || null;
    const contract = method?.query || null;
    const fields = this.readableFields(method, object);
    const actions = (object.actions || []).some((a) => a.allowed === true && a.placement === 'row');
    const columns = fields.length ? fields : Object.keys(object.fields || {}).filter((name) => name !== 'id').slice(0, 5).map((name) => ({ name }));
    const header = columns.map((field) => `<th scope="col">${escapeHtml(fieldLabel(field, field.name))}</th>`).join('') + (actions ? `<th scope="col" class="text-end">${escapeHtml(text('framework.columns.actions', 'Actions'))}</th>` : '');
    const rows = payload.rows.map((row) => {
      const cells = columns.map((field) => {
        const value = displayValue(row[field.name]);
        const redacted = field.redacted === true;
        return `<td data-field="${escapeHtml(field.name)}">${redacted ? '<span data-framework-redacted>—</span>' : escapeHtml(value === '' ? '—' : value)}</td>`;
      }).join('');
      const href = rowHref(app, object.id, row.id, context);
      const rowActions = (object.actions || []).filter((a) => a.allowed === true && a.placement === 'row').map((a) => `<button type="button" class="btn btn-sm btn-outline-secondary" data-framework-row-action="${escapeHtml(a.operation)}" data-row-id="${escapeHtml(String(row.id ?? ''))}">${escapeHtml(translated(a.action?.label, a.action?.labelKey, a.operation))}</button>`).join('');
      return `<tr data-framework-row="${escapeHtml(String(row.id ?? ''))}">${cells}${actions ? `<td class="text-end">${href ? `<a class="btn btn-sm btn-outline-secondary me-1" href="${escapeHtml(href)}">${escapeHtml(text('framework.open', 'Open'))}</a>` : ''}${rowActions}</td>` : ''}</tr>`;
    }).join('');
    return `<div class="d-flex justify-content-between align-items-center mb-2"><span data-framework-total data-total="${escapeHtml(String(payload.total ?? payload.rows.length))}">${escapeHtml(String(payload.total ?? payload.rows.length))}</span>${contract?.maxLimit ? `<span class="small text-body-secondary">${escapeHtml(text('framework.maxRows', `max ${contract.maxLimit} per page`))}</span>` : ''}</div>
      <div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-framework-table><thead><tr>${header}</tr></thead><tbody>${rows}</tbody></table></div>`;
  }

  readableFields(method, object) {
    const entries = Object.values(method?.fields?.fields || {});
    const fields = entries.filter((field) => field && field.readable === true);
    if (fields.length) return fields;
    const contract = method?.fields || {};
    const allowed = Array.isArray(contract.readableFields) ? new Set(contract.readableFields) : null;
    const redacted = new Set(Array.isArray(contract.redactedFields) ? contract.redactedFields : []);
    return Object.values(object.fields || {})
      .filter((field) => field && (allowed ? allowed.has(field.name) : field.readable !== false) && !redacted.has(field.name))
      .map((field) => ({ ...field, redacted: redacted.has(field.name) || field.redacted === true }));
  }

  renderFieldValues(method, object, data) {
    const fields = this.readableFields(method, object);
    return fields.map((field) => {
      const value = data?.[field.name];
      return `<div class="col-md-6" data-framework-field="${escapeHtml(field.name)}"><div class="small text-body-secondary">${escapeHtml(fieldLabel(field, field.name))}</div><div class="fw-semibold">${field.redacted ? '<span data-framework-redacted>—</span>' : escapeHtml(displayValue(value) || '—')}</div></div>`;
    }).join('');
  }

  async renderDetail({ app, appId, object, screen, projection, client, shell, navCtx, slots }) {
    const method = object.methods?.read || object.methods?.detail || object.methods?.get || null;
    const objectId = navCtx?.params?.id || navCtx?.query?.objectId || this.context.objectId || null;
    if (!method || method.allowed !== true) {
      shell.contentEl.innerHTML = `<div class="tt-card" data-framework-denied data-framework-reason="${escapeHtml(method?.reason || 'method_unavailable')}"><div class="tt-card-body tt-error-page"><h2 class="h5 fw-bold mb-2">${escapeHtml(text('framework.deniedTitle', 'Access denied'))}</h2><p class="text-body-secondary mb-0">${escapeHtml(method?.reason || 'method_unavailable')}</p></div></div>`;
      return;
    }
    if (!objectId) {
      shell.contentEl.innerHTML = this.validationHtml({ id: 'A record id is required.' });
      return;
    }
    const data = await client.read(appId, object.id, method.operation, { params: { id: objectId } });
    const editMethod = object.methods?.update || null;
    const editScreen = findScreenForObject(app, object.id, ['edit']);
    const actionsHtml = [
      editMethod?.allowed === true && editScreen?.route ? `<a class="btn btn-outline-secondary btn-sm" data-framework-edit href="${escapeHtml(routeHref(editScreen.route.replace(/\{id\}|:id/g, encodeURIComponent(objectId)), this.context))}">${escapeHtml(text('framework.edit', 'Edit'))}</a>` : '',
      this.globalActionsHtml({ app, object, projection, context: this.context, client, shell }),
    ].join('');
    if (shell.actionsEl) shell.actionsEl.innerHTML = actionsHtml;
    shell.contentEl.innerHTML = `<section class="tt-framework-detail" data-framework-screen data-screen-kind="detail" data-screen-id="${escapeHtml(screen.id)}" data-object-type="${escapeHtml(object.id)}" data-object-id="${escapeHtml(objectId)}">
      ${this.methodSummaryHtml(method)}
      <div class="tt-card mt-3"><div class="tt-card-body"><div class="row g-3" data-framework-record>${this.renderFieldValues(method, object, data)}</div></div></div>
    </section>`;
    await slots();
  }

  async renderFormScreen({ app, appId, object, screen, projection, client, shell, navCtx, mode, slots }) {
    const operation = mode === 'create' ? 'create' : 'update';
    const method = object.methods?.[operation] || null;
    if (!method || method.allowed !== true) {
      shell.contentEl.innerHTML = `<div class="tt-card" data-framework-denied data-framework-reason="${escapeHtml(method?.reason || 'method_unavailable')}"><div class="tt-card-body tt-error-page"><h2 class="h5 fw-bold mb-2">${escapeHtml(text('framework.deniedTitle', 'Access denied'))}</h2><p class="text-body-secondary mb-0">${escapeHtml(method?.reason || 'method_unavailable')}</p></div></div>`;
      return;
    }
    const objectId = navCtx?.params?.id || navCtx?.query?.objectId || null;
    let values = {};
    if (mode === 'edit') {
      const readMethod = object.methods?.read || object.methods?.detail || object.methods?.get || null;
      if (readMethod?.allowed === true && objectId) {
        values = await client.read(appId, object.id, readMethod.operation, { params: { id: objectId } });
      }
    }
    const formName = screen.form || object.fields?.form || '';
    let template = null;
    if (formName) {
      try { template = await this.dataSource.getForm(formName); } catch (error) { template = null; }
    }
    shell.contentEl.innerHTML = `<section class="tt-framework-form-screen" data-framework-screen data-screen-kind="${escapeHtml(mode)}" data-screen-id="${escapeHtml(screen.id)}" data-object-type="${escapeHtml(object.id)}">
      ${this.methodSummaryHtml(method)}
      <div class="tt-card mt-3"><div class="tt-card-body"><div data-framework-form-host></div><div data-framework-form-result></div></div></div>
    </section>`;
    const host = shell.contentEl.querySelector('[data-framework-form-host]');
    const resultHost = shell.contentEl.querySelector('[data-framework-form-result]');
    if (!template) {
      resultHost.innerHTML = `<div data-framework-form-unavailable class="small text-body-secondary">${escapeHtml(text('framework.noForm', 'No form template is available for this method.'))}</div>`;
      await slots();
      return;
    }
    const renderer = new FormRenderer({
      form: template,
      meta: store.state.meta || {},
      permissions: [],
      values: method.fields?.readOnly ? {} : values,
      context: { isCreate: mode === 'create' },
      submitLabel: translated(screen.title, screen.titleKey, mode === 'create' ? text('framework.create', 'Create') : text('framework.save', 'Save')),
      onSubmit: async (payload) => {
        if (mode === 'create') {
          const result = await client.mutate(appId, object.id, 'create', { body: payload });
          toast(text('framework.saved', 'Saved.'), { type: 'success' });
          resultHost.innerHTML = `<pre data-framework-saved-record>${escapeHtml(JSON.stringify(result, null, 2))}</pre>`;
        } else {
          const result = await client.mutate(appId, object.id, 'update', { params: { id: objectId }, body: payload });
          toast(text('framework.saved', 'Saved.'), { type: 'success' });
          resultHost.innerHTML = `<pre data-framework-saved-record>${escapeHtml(JSON.stringify(result, null, 2))}</pre>`;
        }
      },
    });
    renderer.mount(host);
    await slots();
  }

  async renderActionScreen({ app, appId, object, screen, projection, client, shell, navCtx, slots }) {
    let operation = screen.operation || screen.metadata?.operation || screen.metadata?.method || null;
    let method = operation ? object.methods?.[operation] : null;
    if (!method) {
      const actionMethod = Object.values(object.methods || {}).find((candidate) => candidate?.action && candidate.allowed === true);
      method = actionMethod || null;
      operation = method?.operation || operation;
    }
    if (!method) {
      shell.contentEl.innerHTML = `<div class="tt-card" data-framework-denied data-framework-reason="method_unavailable"><div class="tt-card-body tt-error-page"><h2 class="h5 fw-bold mb-2">${escapeHtml(text('framework.deniedTitle', 'Access denied'))}</h2><p class="text-body-secondary mb-0">method_unavailable</p></div></div>`;
      return;
    }
    const allowed = method.allowed === true;
    const objectId = navCtx?.params?.id || navCtx?.query?.objectId || null;
    shell.contentEl.innerHTML = `<section class="tt-framework-action-screen" data-framework-screen data-screen-kind="action" data-screen-id="${escapeHtml(screen.id)}" data-object-type="${escapeHtml(object.id)}" data-operation="${escapeHtml(operation || '')}">
      ${this.methodSummaryHtml(method)}
      <div class="tt-card mt-3"><div class="tt-card-body">
        ${allowed ? `<button type="button" class="btn btn-primary" data-framework-action-run>${escapeHtml(translated(method.action?.label, method.action?.labelKey, text('framework.runAction', 'Run action')))}</button>` : `<div data-framework-denied data-framework-reason="${escapeHtml(method.reason || 'denied_default')}"><p class="text-body-secondary mb-0">${escapeHtml(method.reason || 'denied_default')}</p></div>`}
        <pre data-framework-action-result class="mt-3 d-none"></pre>
      </div></div>
    </section>`;
    const runBtn = shell.contentEl.querySelector('[data-framework-action-run]');
    if (runBtn && allowed) {
      runBtn.addEventListener('click', async () => {
        try {
          if (!(await this.confirmIfNeeded(method))) return;
          const params = objectId ? { id: objectId } : {};
          const body = ['GET', 'HEAD', 'DELETE'].includes(String(method.httpMethod || 'GET').toUpperCase()) ? undefined : {};
          const result = await client.invoke(appId, object.id, operation, { params, body });
          const pre = shell.contentEl.querySelector('[data-framework-action-result]');
          pre.classList.remove('d-none');
          pre.textContent = JSON.stringify(result?.data !== undefined ? result.data : result, null, 2);
          toast(text('framework.actionCompleted', 'Action completed.'), { type: 'success' });
        } catch (error) {
          const pre = shell.contentEl.querySelector('[data-framework-action-result]');
          pre.classList.remove('d-none');
          pre.textContent = error?.message || text('framework.actionFailed', 'Action failed.');
          toast(error?.message || text('framework.actionFailed', 'Action failed.'), { type: 'danger' });
        }
      });
    }
    await slots();
  }

  async confirmIfNeeded(method) {
    const confirmation = method?.action?.confirmation || method?.ui?.confirmation || null;
    if (!confirmation) return true;
    if (typeof confirmDialog === 'function') {
      return confirmDialog({
        title: translated(method.action?.label, method.action?.labelKey, text('framework.confirmTitle', 'Confirm action')),
        message: translated(confirmation, method.action?.confirmationKey, text('framework.confirmMessage', 'Run this action?')),
        confirmLabel: text('framework.confirm', 'Confirm'),
      });
    }
    return true;
  }

  async mountSlots({ app, appId, object, screen, projection, client, shell, navCtx = {} }) {
    const slots = Array.isArray(screen.slots) ? screen.slots : [];
    if (!slots.length) return;
    const host = shell.contentEl;
    for (const slot of slots) {
      const container = Array.from(host.querySelectorAll('[data-framework-slot]')).find((element) => element.dataset.frameworkSlot === String(slot.id)) || null;
      const target = container || host.appendChild(document.createElement('div'));
      if (!container) {
        target.setAttribute('data-framework-slot', String(slot.id));
        target.setAttribute('data-framework-slot-region', String(slot.region || 'main'));
      }
      const component = getFrameworkSlot(slot.component);
      if (!component) {
        target.innerHTML = `<div class="small text-body-secondary" data-framework-slot-missing>${escapeHtml(text('framework.slotMissing', 'Custom component unavailable.'))}</div>`;
        continue;
      }
      const method = object.methods?.[screen.operation] || null;
      const routeParams = Object.freeze({ ...(navCtx?.params || {}) });
      const routeQuery = Object.freeze({ ...(navCtx?.query || {}) });
      const objectId = routeParams.id || routeParams.objectId || this.context.objectId || null;
      const api = Object.freeze({
        slot: Object.freeze({ ...slot }),
        objectId,
        routeParams,
        routeQuery,
        app: Object.freeze({ id: app.id, label: app.label, modelVersion: app.modelVersion }),
        object: Object.freeze({ id: object.id, label: object.label, fields: Object.freeze({ ...(object.fields || {}) }), access: Object.freeze({ ...(object.access || {}) }) }),
        screen: Object.freeze({ ...screen }),
        projection: Object.freeze({ schema: projection.schema, schemaVersion: projection.schemaVersion, contextFingerprint: projection.contextFingerprint, etag: projection.etag, cache: Object.freeze({ ...(projection.cache || {}) }) }),
        method: method ? Object.freeze({ ...method, obligations: Object.freeze([...(method.obligations || [])]), fields: Object.freeze({ ...(method.fields || {}) }), query: method.query ? Object.freeze({ ...method.query }) : null }) : null,
        access: Object.freeze({ ...(object.access || {}) }),
        obligations: Object.freeze([...(method?.obligations || [])]),
        query: method?.query ? Object.freeze({ ...method.query }) : null,
        context: Object.freeze({ ...this.context }),
        methodClient: client,
        navigate: (path) => {
          const href = hashWithContext(path, {}, this.context);
          if (typeof window !== 'undefined') window.location.hash = href;
        },
        requestRefresh: () => this.refresh(),
        toast: (message, options = {}) => toast(message, options),
      });
      try {
        const rendered = await component(api);
        if (rendered && typeof rendered === 'object' && 'nodeType' in rendered) {
          target.replaceChildren(rendered);
        } else if (typeof rendered === 'string') {
          target.innerHTML = rendered;
        } else if (rendered !== undefined && rendered !== null) {
          target.textContent = String(rendered);
        }
        target.setAttribute('data-framework-slot-mounted', 'true');
      } catch (error) {
        target.innerHTML = renderAlert({ tone: 'danger', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(error?.message || 'Custom component failed.') });
        target.setAttribute('data-framework-slot-error', 'true');
      }
    }
  }

  syncQueryToUrl(path, intent) {
    if (typeof window === 'undefined' || !window.history || typeof window.history.replaceState !== 'function') return;
    const query = {};
    for (const [key, value] of Object.entries(intent || {})) {
      if (value !== undefined && value !== null && String(value) !== '') query[key] = String(value);
    }
    const hash = hashWithContext(path || '/', query, this.context);
    window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}${hash}`);
  }

  async switchContext(patch = {}) {
    const next = { ...this.context, ...normalizeFrameworkContext(patch) };
    if (patch && Object.prototype.hasOwnProperty.call(patch, 'activeTeamId') && !patch.activeTeamId) delete next.activeTeamId;
    this.context = normalizeFrameworkContext(next);
    this.forceProjectionRefresh = true;
    const current = this.currentNav;
    if (current?.path) {
      const query = buildFrameworkQuery({ ...(current.query || {}), ...this.context }, this.context);
      if (typeof window !== 'undefined' && window.history && typeof window.history.replaceState === 'function') {
        const hash = `#${current.path}${new URLSearchParams(query).toString() ? `?${new URLSearchParams(query).toString()}` : ''}`;
        window.history.replaceState(null, '', `${window.location.pathname}${window.location.search}${hash}`);
      }
      await this.handleRoute({ ...current, query });
    } else {
      await this.loadProjection(this.context);
    }
  }

  async refresh() {
    this.forceProjectionRefresh = true;
    if (this.currentNav?.path) {
      await this.handleRoute(this.currentNav);
    } else {
      await this.loadProjection(this.context, { force: true, view: 'shell' });
    }
  }
}

export function createFrameworkRuntime(options = {}) {
  return new FrameworkRuntime(options);
}
