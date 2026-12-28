/**
 * Generic UI gatekeeping projection consumer.
 *
 * The server derives `access.ui` from shared object policies and role
 * definitions; this module only reads that projection for navigation, route
 * guards and view decisions. It never re-implements roles, permissions or
 * object policies, and API endpoints remain the security boundary.
 */
import { store } from './store.js';

function isObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

export function getGatekeepingProjection() {
  const projection = store.state.access?.ui;
  return isObject(projection) ? projection : null;
}

export function getSharedRoleDefinitions() {
  const roles = store.state.access?.roles;
  return isObject(roles) ? roles : {};
}

export function getRoleDefinition(roleId) {
  if (!roleId) return null;
  const definitions = getSharedRoleDefinitions();
  const definition = definitions[String(roleId)];
  return isObject(definition) ? definition : null;
}

export function getAppGate(appId) {
  if (!appId) return null;
  const app = getGatekeepingProjection()?.apps?.[String(appId)];
  return isObject(app) ? app : null;
}

export function getViewDecision(viewId, appId = '') {
  if (!viewId) return null;
  const projection = getGatekeepingProjection();
  if (!projection) return null;
  if (appId) {
    const view = getAppGate(appId)?.views?.[String(viewId)];
    return isObject(view) ? view : null;
  }
  for (const app of Object.values(projection.apps || {})) {
    const view = app?.views?.[String(viewId)];
    if (isObject(view)) return view;
  }
  return null;
}

export function canSeeView(viewId, appId = '') {
  const view = getViewDecision(viewId, appId);
  if (!view) return null;
  return view.allowed === true;
}

export function appNavigation(appId) {
  const app = getAppGate(appId);
  const groups = Array.isArray(app?.navigation)
    ? app.navigation
    : (Array.isArray(app?.groups) ? app.groups : null);
  return groups || null;
}

export function appLandingRoute(appId) {
  const route = getAppGate(appId)?.defaultRoute;
  return typeof route === 'string' && route !== '' ? route : null;
}

function patternToRegex(pattern) {
  const clean = String(pattern || '').replace(/\/+$/, '') || '/';
  const source = clean
    .split('/')
    .map((part) => (part.startsWith(':') ? '[^/]+' : part.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')))
    .join('/');
  return new RegExp(`^${source}$`);
}

function pathMatches(pattern, path) {
  const cleanPath = String(path || '').replace(/\/+$/, '') || '/';
  return patternToRegex(pattern).test(cleanPath);
}

function specificity(pattern) {
  const clean = String(pattern || '');
  return clean.includes(':') ? 1 : 2;
}

/** Resolve a view projection for a concrete route path. */
export function gateForPath(path, appId = '') {
  const projection = getGatekeepingProjection();
  if (!projection || !path) return null;
  const apps = appId ? [getAppGate(appId)].filter(Boolean) : Object.values(projection.apps || {}).filter(isObject);
  let best = null;
  let bestScore = -1;
  for (const app of apps) {
    for (const view of Object.values(app.views || {})) {
      for (const pattern of Array.isArray(view.routePatterns) ? view.routePatterns : [view.route]) {
        if (!pathMatches(pattern, path)) continue;
        const score = specificity(pattern) * 1000 + String(pattern).length;
        if (score > bestScore) {
          bestScore = score;
          best = { ...view, app: app.id, pattern };
        }
      }
    }
  }
  return best;
}

/** Return a gate route decision only when a projected view matches the route/path. */
export function gateRouteDecision(route = {}, path = '') {
  const appId = route.app || route.plugin || '';
  if (route.view) {
    const view = getViewDecision(route.view, appId);
    if (view) {
      return {
        allowed: view.allowed === true,
        reason: view.allowed === true ? null : (view.reason || 'forbidden'),
        viewId: view.id,
        pluginId: appId || view.app || '',
      };
    }
  }
  const resolvedPath = path || route.path || '';
  const view = gateForPath(resolvedPath, appId);
  if (!view) return null;
  return {
    allowed: view.allowed === true,
    reason: view.allowed === true ? null : (view.reason || 'forbidden'),
    viewId: view.id,
    pluginId: appId || view.app || '',
  };
}

export function gateAllowsOperation(objectType, operation, object = null) {
  const capabilities = getGatekeepingProjection()?.actor?.capabilities;
  if (!isObject(capabilities?.[objectType])) return null;
  const access = object && isObject(object.access) ? object.access : null;
  if (access && Object.prototype.hasOwnProperty.call(access, operation)) {
    return Boolean(access[operation]);
  }
  if (Object.prototype.hasOwnProperty.call(capabilities[objectType], operation)) {
    return Boolean(capabilities[objectType][operation]);
  }
  return null;
}
