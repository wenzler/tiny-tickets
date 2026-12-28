/**
 * Shared frontend authorization and visibility helpers.
 *
 * The backend resolver is authoritative. This module reads the versioned JSON
 * security catalog from /api/auth/context (stored on `store.state.access`) and
 * the standard per-object `access`/`accessMap` returned by server responses. It
 * never invents role or ACL rules; legacy `permissions` maps are ignored and
 * object-gated actions deny by default when no standard decision exists.
 */
import { store } from './store.js';
import { appEnabled } from '../modules/index.js';
import { gateRouteDecision } from './gatekeeping.js';

const OPERATION_ALIASES = {
  read: ['view'],
  view: ['read'],
  update: ['edit'],
  edit: ['update'],
  delete: ['remove'],
};

function normalizeOperation(operation) {
  return String(operation || '').trim().toLowerCase();
}

function isPlainObject(value) {
  return value !== null && typeof value === 'object' && !Array.isArray(value);
}

function permissionList(value) {
  if (Array.isArray(value)) return value.filter((entry) => typeof entry === 'string' && entry.trim() !== '');
  if (typeof value === 'string' && value.trim() !== '') return [value.trim()];
  return [];
}

function booleanDecision(value) {
  if (typeof value === 'boolean') return value;
  if (isPlainObject(value) && Object.prototype.hasOwnProperty.call(value, 'allowed')) {
    return Boolean(value.allowed);
  }
  return undefined;
}

function readAccessMapValue(map, operation) {
  if (!isPlainObject(map)) return undefined;
  const keys = [operation, ...(OPERATION_ALIASES[operation] || [])];
  for (const key of keys) {
    if (Object.prototype.hasOwnProperty.call(map, key)) {
      const decision = booleanDecision(map[key]);
      if (decision !== undefined) return decision;
    }
  }
  for (const nestedKey of ['operations', 'decisions']) {
    if (isPlainObject(map[nestedKey])) {
      for (const key of keys) {
        if (Object.prototype.hasOwnProperty.call(map[nestedKey], key)) {
          const decision = booleanDecision(map[nestedKey][key]);
          if (decision !== undefined) return decision;
        }
      }
    }
  }
  return undefined;
}

export function getAuthorizationCatalog() {
  return isPlainObject(store.state.access) ? store.state.access : null;
}

/** Effective capability check backed by the security catalog when available. */
export function hasCapability(permission) {
  if (typeof permission !== 'string' || permission.trim() === '') return false;
  const catalog = getAuthorizationCatalog();
  const catalogPermissions = catalog && isPlainObject(catalog.actor) && Array.isArray(catalog.actor.permissions)
    ? catalog.actor.permissions
    : null;
  const permissions = catalogPermissions || (Array.isArray(store.state.permissions) ? store.state.permissions : []);
  return permissions.includes('*') || permissions.includes(permission);
}

export function hasAnyCapability(permissions = []) {
  const list = permissionList(permissions);
  return list.length === 0 || list.some((permission) => hasCapability(permission));
}

export function hasAllCapabilities(permissions = []) {
  return permissionList(permissions).every((permission) => hasCapability(permission));
}

function catalogCapability(objectType, operation) {
  const catalog = getAuthorizationCatalog();
  const capabilities = catalog?.actor?.capabilities;
  if (!isPlainObject(capabilities) || !isPlainObject(capabilities[objectType])) return undefined;
  const value = readAccessMapValue(capabilities[objectType], operation);
  return value;
}

/**
 * Resolve one object/type operation decision with provenance for diagnostics.
 * Object metadata is authoritative; legacy permission maps are ignored and
 * missing object metadata denies by default. Without an object, the actor's
 * catalog capabilities are used for type-level checks.
 */
export function operationAccess(objectType, operation, object = null, options = {}) {
  const type = String(objectType || '').trim().toLowerCase();
  const op = normalizeOperation(operation);
  if (!op) return { allowed: false, reason: 'missing_operation', source: 'none' };
  if (object !== null && object !== undefined) {
    if (typeof object !== 'object' || Array.isArray(object)) {
      return { allowed: false, reason: 'invalid_object', source: 'none' };
    }
    if (isPlainObject(object.access)) {
      const decision = readAccessMapValue(object.access, op);
      if (decision !== undefined) {
        return { allowed: decision, reason: decision ? 'access_allowed' : 'access_denied', source: 'access' };
      }
      return { allowed: false, reason: 'access_missing_operation', source: 'access' };
    }
    if (isPlainObject(object.accessMap)) {
      const decision = readAccessMapValue(object.accessMap, op);
      if (decision !== undefined) {
        return { allowed: decision, reason: decision ? 'access_allowed' : 'access_denied', source: 'accessMap' };
      }
      return { allowed: false, reason: 'access_missing_operation', source: 'accessMap' };
    }
    const fallback = permissionList(options.capabilityFallback);
    if (fallback.length) {
      const allowed = fallback.some((permission) => hasCapability(permission));
      return { allowed, reason: allowed ? 'capability_fallback_allowed' : 'capability_fallback_denied', source: 'catalog' };
    }
    return { allowed: false, reason: 'missing_object_access', source: 'none' };
  }
  const capability = catalogCapability(type, op);
  if (capability !== undefined) {
    return { allowed: capability, reason: capability ? 'catalog_capability_allowed' : 'catalog_capability_denied', source: 'catalog' };
  }
  const fallback = permissionList(options.capabilityFallback);
  if (fallback.length) {
    const allowed = fallback.some((permission) => hasCapability(permission));
    return { allowed, reason: allowed ? 'capability_fallback_allowed' : 'capability_fallback_denied', source: 'catalog' };
  }
  return { allowed: false, reason: 'missing_catalog_capability', source: 'catalog' };
}

/** Check a server-provided object `access` map operation (or catalog capability when object is omitted). */
export function canOperation(objectType, operation, object = null, options = {}) {
  return operationAccess(objectType, operation, object, options).allowed;
}

export function canAnyOperation(objectType, operations = [], object = null, options = {}) {
  return permissionList(operations).some((operation) => canOperation(objectType, operation, object, options));
}

/** Objects are visible only with an explicit read/view decision. */
export function isVisible(object, options = {}) {
  if (!object || typeof object !== 'object' || Array.isArray(object)) return false;
  if (object.hidden === true || object.visible === false) return false;
  if (isPlainObject(object.access)) {
    const decision = readAccessMapValue(object.access, 'read');
    if (decision !== undefined) return decision;
    return false;
  }
  if (isPlainObject(object.accessMap)) {
    const decision = readAccessMapValue(object.accessMap, 'read');
    if (decision !== undefined) return decision;
    return false;
  }
  if (object.visible === true) return true;
  return options.allowUnannotated === true;
}

export function visibleObjects(objects, options = {}) {
  const list = Array.isArray(objects) ? objects : (objects && typeof objects[Symbol.iterator] === 'function' ? Array.from(objects) : []);
  return list.filter((object) => isVisible(object, options));
}

export function isAppEnabled(appId, meta = store.state.meta) {
  if (!appId) return true;
  return appEnabled(appId, meta);
}

/**
 * Route guard decision. Checks app enablement first, then coarse any-of/all-of
 * capabilities from the shared catalog. Route guards are UX only; server
 * endpoints remain the security boundary.
 */
export function routeDecision(route = {}, options = {}) {
  const appId = options.app || route.app || options.plugin || route.plugin || null;
  if (appId && !isAppEnabled(appId)) {
    return { allowed: false, reason: 'disabled', pluginId: appId };
  }
  const gateDecision = gateRouteDecision(route, options.path || route.path || '');
  if (gateDecision !== null) {
    return {
      allowed: gateDecision.allowed,
      reason: gateDecision.allowed ? null : (gateDecision.reason || 'forbidden'),
      pluginId: gateDecision.pluginId || appId || '',
      viewId: gateDecision.viewId || null,
    };
  }
  const anyPermissions = [
    ...permissionList(options.permissions),
    ...permissionList(route.permissions),
    ...permissionList(route.anyPermission),
    ...permissionList(route.anyPermissions),
  ];
  const allPermissions = [
    ...permissionList(route.permission),
    ...permissionList(route.allPermissions),
  ];
  if (allPermissions.length && !allPermissions.every((permission) => hasCapability(permission))) {
    return { allowed: false, reason: 'forbidden', pluginId: appId || '' };
  }
  if (anyPermissions.length && !anyPermissions.some((permission) => hasCapability(permission))) {
    return { allowed: false, reason: 'forbidden', pluginId: appId || '' };
  }
  return { allowed: true, reason: null, pluginId: appId || '' };
}

export function canAccessRoute(route = {}, options = {}) {
  return routeDecision(route, options).allowed;
}

/** Shared navigation entry evaluator (capability, owner-only and app enablement). */
export function canSeeNavItem(item) {
  if (!item || typeof item !== 'object') return false;
  const appId = item.app || item.plugin || null;
  if (appId && !isAppEnabled(appId)) return false;
  if (item.ownerOnly) {
    const ownedAssets = Array.isArray(store.state.meta?.ownedAssets) ? store.state.meta.ownedAssets : [];
    return !hasCapability('app:tiny_tickets:assets.view') && ownedAssets.length > 0;
  }
  if (item.permission && !hasCapability(item.permission)) return false;
  if (Array.isArray(item.anyPermission) && item.anyPermission.length && !item.anyPermission.some((permission) => hasCapability(permission))) return false;
  if (Array.isArray(item.anyPermissions) && item.anyPermissions.length && !item.anyPermissions.some((permission) => hasCapability(permission))) return false;
  if (Array.isArray(item.allPermissions) && item.allPermissions.length && !item.allPermissions.every((permission) => hasCapability(permission))) return false;
  return true;
}
