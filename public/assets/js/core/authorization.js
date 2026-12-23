/**
 * Shared frontend authorization and visibility helpers.
 *
 * The backend resolver is authoritative. This module reads the versioned JSON
 * security catalog from /api/auth/context (stored on `store.state.access`) and
 * the standard per-object `access` map returned by server responses. It never
 * invents role or ACL rules. Legacy `permissions` maps are read only as a
 * temporary migration fallback; object-gated actions deny by default when
 * neither shape provides an explicit decision.
 */
import { store } from './store.js';
import { appEnabled } from '../modules/index.js';

const OPERATION_ALIASES = {
  read: ['view'],
  view: ['read'],
  update: ['edit'],
  edit: ['update'],
  delete: ['remove'],
};

const LEGACY_KEYS = {
  read: ['canView', 'canRead', 'view', 'read'],
  view: ['canView', 'canRead', 'view', 'read'],
  update: ['canEdit', 'canUpdate', 'canManage', 'edit', 'update'],
  edit: ['canEdit', 'canUpdate', 'edit', 'update'],
  delete: ['canDelete', 'canRemove', 'delete'],
  comment: ['canComment', 'comment'],
  comment_internal: ['canCommentInternal', 'commentInternal'],
  major_manage: ['canManageMajor', 'canManage', 'majorManage'],
  create: ['canCreate', 'create'],
  manage: ['canManage', 'manage'],
  manage_risk: ['canManageRisk', 'manageRisk'],
  respond: ['canRespond', 'respond'],
  audit: ['canAudit', 'audit'],
  extend: ['canExtend', 'extend'],
  upload_evidence: ['canUpload', 'canEdit', 'uploadEvidence'],
  migrate: ['canMigrate2022', 'canMigrate', 'migrate'],
  manage_findings: ['canManageFindings', 'manageFindings'],
  accept: ['canAccept', 'accept'],
  create_improvement: ['canCreateImprovement', 'createImprovement'],
  create_task: ['canCreateTask', 'createTask'],
  review_pack: ['canView', 'canManage', 'reviewPack'],
  preview: ['canManage', 'preview'],
  run: ['canManage', 'run'],
  create_hold: ['canManage', 'createHold'],
  release_hold: ['canManage', 'releaseHold'],
  request_approval: ['canManage', 'requestApproval'],
  decide_approval: ['canApprove', 'canDecide', 'decideApproval'],
  acknowledge: ['canAcknowledge', 'canManageRisk', 'evidenceOwner', 'acknowledge'],
  assign: ['canAssign', 'canExtend', 'assign'],
  setup_access: ['canAccessSetup', 'setupAccess'],
  manage_plugins: ['canManagePlugins', 'managePlugins', 'canManage'],
  manage_directory: ['canManageDirectory', 'manageDirectory', 'canManage'],
  manage_grants: ['canManageGrants', 'manageGrants', 'canManage'],
  manage_credentials: ['canManageCredentials', 'manageCredentials', 'canManage'],
  deactivate: ['canDeactivate', 'deactivate'],
  work: ['canWork', 'work'],
  ceremony: ['canCeremonies', 'canCeremony', 'ceremony'],
  edit: ['canEdit', 'edit'],
  facilitate: ['canFacilitate', 'facilitate'],
  refine_items: ['canRefineItems', 'refineItems'],
  start_new: ['canStartNew', 'startNew'],
  prepare: ['canPrepare', 'prepare'],
  moderate: ['canModerate', 'moderate'],
  set_order: ['canSetOrder', 'setOrder'],
  restore: ['canRestore', 'canManage', 'restore'],
  access_manage: ['canManage', 'accessManage'],
  approve: ['canApprove', 'canApproveOffers', 'approve'],
  reject: ['canReject', 'reject'],
  compose: ['canCompose', 'compose'],
  send: ['canSend', 'canSendOffer', 'send'],
  retry: ['canRetry', 'retry'],
  request_changes: ['canRequestChanges', 'requestChanges'],
  mark_accepted: ['canMarkAccepted', 'markAccepted'],
  mark_declined: ['canMarkDeclined', 'markDeclined'],
  supersede: ['canSupersede', 'supersede'],
  checklist: ['canChecklist', 'checklist', 'canManage'],
  reports_read: ['canViewReports', 'reportsRead'],
  submit_request: ['canSubmitRequests', 'submitRequest'],
  view_approvals: ['canViewApprovals', 'viewApprovals'],
  decide_approvals: ['canDecideApprovals', 'decideApprovals'],
  reply_incidents: ['canReplyIncidents', 'replyIncidents'],
  manage_products: ['canManageProducts', 'manageProducts'],
  view_all: ['canViewAll', 'viewAll'],
  download: ['canDownload', 'download', 'canView'],
  export: ['canExport', 'export'],
  request: ['canRequest', 'request'],
  submit: ['canSubmit', 'submit'],
  start: ['canStart', 'start'],
  complete: ['canComplete', 'complete'],
  cancel: ['canCancel', 'cancel'],
  decide: ['canDecide', 'decide'],
  claim: ['canClaim', 'claim'],
  assign: ['canAssign', 'assign'],
  transfer: ['canTransfer', 'transfer'],
  message: ['canMessage', 'message'],
  reply: ['canReply', 'reply'],
  fulfill: ['canFulfill', 'fulfill'],
  reopen: ['canReopen', 'reopen'],
  post_update: ['canPostUpdate', 'postUpdate'],
  post_internal: ['canPostInternal', 'postInternal'],
  mark_ready: ['canMarkReady', 'markReady'],
  record_outcome: ['canRecordOutcome', 'recordOutcome'],
  link_pir: ['canLinkPir', 'linkPir'],
  link_improvement: ['canLinkImprovement', 'linkImprovement'],
  submit_review: ['canSubmitReview', 'submitReview'],
  publish: ['canPublish', 'publish'],
  archive: ['canArchive', 'canManage', 'archive'],
  decommission: ['canDecommission', 'decommission'],
  reactivate: ['canReactivate', 'reactivate'],
  upload_attachment: ['canUpload', 'upload'],
  delete_attachment: ['canDelete', 'delete'],
  close: ['canClose', 'close'],
  review: ['canReview', 'review'],
  resolve: ['canResolve', 'resolve'],
  withdraw: ['canWithdraw', 'withdraw'],
  manifest_create: ['canCreate', 'canCreateManifest', 'manifest_create'],
  manifest_sign: ['canSign', 'canCreateManifest', 'manifest_sign'],
  manifest_revoke: ['canRevoke', 'canManage', 'manifest_revoke'],
  manifest_verify: ['canVerify', 'canView', 'manifest_verify'],
  connector_invoke: ['canInvoke', 'connectorInvoke'],
  manage_drawers: ['canManageDrawers', 'canManage', 'manage_drawers'],
  edit_any: ['canEditAny', 'canEdit', 'edit_any'],
  template_manage: ['canManage', 'templateManage'],
  connector_manage: ['canManage', 'connectorManage'],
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

function readLegacyPermission(permissions, operation) {
  if (!isPlainObject(permissions)) return undefined;
  const keys = [operation, ...(LEGACY_KEYS[operation] || []), ...(OPERATION_ALIASES[operation] || [])];
  for (const key of [...new Set(keys)]) {
    if (Object.prototype.hasOwnProperty.call(permissions, key)) {
      const decision = booleanDecision(permissions[key]);
      if (decision !== undefined) return decision;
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
 * Object metadata wins; legacy permissions are a temporary migration fallback;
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
    if (options.legacySource && typeof options.legacySource === 'object' && !Array.isArray(options.legacySource)) {
      const sourceAccess = isPlainObject(options.legacySource.access)
        ? options.legacySource.access
        : (isPlainObject(options.legacySource.accessMap) ? options.legacySource.accessMap : null);
      if (sourceAccess) {
        const decision = readAccessMapValue(sourceAccess, op);
        if (decision !== undefined) {
          return { allowed: decision, reason: decision ? 'access_allowed' : 'access_denied', source: 'access' };
        }
      }
    }
    if (options.legacy !== false && isPlainObject(object.permissions)) {
      const decision = readLegacyPermission(object.permissions, op);
      if (decision !== undefined) {
        return { allowed: decision, reason: decision ? 'legacy_allowed' : 'legacy_denied', source: 'legacy' };
      }
      return { allowed: false, reason: 'legacy_missing_operation', source: 'legacy' };
    }
    if (options.legacy !== false && isPlainObject(object.capabilities)) {
      const decision = readLegacyPermission(object.capabilities, op);
      if (decision !== undefined) {
        return { allowed: decision, reason: decision ? 'legacy_allowed' : 'legacy_denied', source: 'legacy' };
      }
    }
    if (options.legacy !== false) {
      const directKeys = [...new Set([op, ...(LEGACY_KEYS[op] || [])])];
      for (const key of directKeys) {
        if (Object.prototype.hasOwnProperty.call(object, key)) {
          const decision = booleanDecision(object[key]);
          if (decision !== undefined) {
            return { allowed: decision, reason: decision ? 'legacy_allowed' : 'legacy_denied', source: 'legacy' };
          }
        }
      }
    }
    if (options.legacy !== false && options.legacySource && typeof options.legacySource === 'object' && !Array.isArray(options.legacySource)) {
      const sourcePermissions = isPlainObject(options.legacySource.permissions)
        ? options.legacySource.permissions
        : (isPlainObject(options.legacySource.capabilities) ? options.legacySource.capabilities : null);
      if (sourcePermissions) {
        const decision = readLegacyPermission(sourcePermissions, op);
        if (decision !== undefined) {
          return { allowed: decision, reason: decision ? 'legacy_allowed' : 'legacy_denied', source: 'legacy' };
        }
      }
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
    return { allowed, reason: allowed ? 'capability_fallback_allowed' : 'capability_fallback_denied', source: 'legacy' };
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
  if (options.legacy !== false && isPlainObject(object.permissions)) {
    const decision = readLegacyPermission(object.permissions, 'read');
    if (decision !== undefined) return decision;
    return false;
  }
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
