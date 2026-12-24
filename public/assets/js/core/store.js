/**
 * In-memory application state: session, current tenant, permissions and ITSM
 * metadata. Pages subscribe to changes or call store.set()/applyContext().
 */
const listeners = new Set();

const DEFAULT_ACCENT = '#4f8cff';

const state = {
  initialized: false,
  authenticated: false,
  csrfToken: null,
  user: null,
  tenant: null,
  tenants: [],
  permissions: [],
  access: null,
  meta: null,
  serverOffsetMs: 0,
  loginContext: null,
  platformAdmin: false,
  masterAdmin: false,
  mfaEnrollmentRequired: false,
};

function emit() {
  const snapshot = state;
  listeners.forEach((listener) => {
    try {
      listener(snapshot);
    } catch (error) {
      console.error('State listener failed', error);
    }
  });
}

function applyTenantTheme() {
  const accent = state.tenant && /^#[0-9a-fA-F]{6}$/.test(state.tenant.brandColor || '') ? state.tenant.brandColor : DEFAULT_ACCENT;
  document.documentElement.style.setProperty('--tt-accent', accent);
  document.title = state.tenant ? `${state.tenant.name} - Tiny Tickets` : 'Tiny Tickets';
}

export const store = {
  state,

  subscribe(listener) {
    listeners.add(listener);
    return () => listeners.delete(listener);
  },

  set(patch) {
    Object.assign(state, patch);
    if ('tenant' in patch || 'user' in patch) applyTenantTheme();
    emit();
  },

  /** Load the payload of /api/auth/context (or login / switch-tenant). */
  applyContext(data) {
    state.initialized = true;
    state.authenticated = true;
    state.user = data.user || null;
    state.tenant = data.tenant || null;
    state.tenants = Array.isArray(data.tenants) ? data.tenants : [];
    state.platformAdmin = typeof data.isPlatformAdmin === 'boolean' ? data.isPlatformAdmin : null;
    state.masterAdmin = typeof data.isMasterAdmin === 'boolean' ? data.isMasterAdmin : null;
    state.mfaEnrollmentRequired = Boolean(data.mfaEnrollmentRequired);
    state.permissions = Array.isArray(data.permissions) ? data.permissions : [];
    state.access = data.access && typeof data.access === 'object' && !Array.isArray(data.access) ? data.access : null;
    state.meta = data.meta || state.meta;
    if (data.csrfToken) state.csrfToken = data.csrfToken;
    state.serverOffsetMs = data.serverTime ? Date.parse(data.serverTime) - Date.now() : 0;
    applyTenantTheme();
    emit();
  },

  setSessionInfo({ initialized, authenticated, csrfToken, loginContext }) {
    if (typeof initialized === 'boolean') state.initialized = initialized;
    if (typeof authenticated === 'boolean') state.authenticated = authenticated;
    if (csrfToken) state.csrfToken = csrfToken;
    if (loginContext !== undefined) state.loginContext = loginContext;
  },

  applyAccessCatalog(catalog) {
    state.access = catalog && typeof catalog === 'object' && !Array.isArray(catalog) ? catalog : null;
    emit();
  },

  clearAuth() {
    state.authenticated = false;
    state.user = null;
    state.tenant = null;
    state.tenants = [];
    state.platformAdmin = false;
    state.masterAdmin = false;
    state.mfaEnrollmentRequired = false;
    state.permissions = [];
    state.access = null;
    state.meta = null;
    state.serverOffsetMs = 0;
    applyTenantTheme();
    emit();
  },

  effectivePermissions() {
    const catalogPermissions = state.access && state.access.actor && Array.isArray(state.access.actor.permissions)
      ? state.access.actor.permissions
      : null;
    return catalogPermissions || state.permissions;
  },

  can(permission) {
    const permissions = this.effectivePermissions();
    return permissions.includes('*') || permissions.includes(permission);
  },

  isPlatformAdmin() {
    if (state.platformAdmin === true) return true;
    const roles = Array.isArray(state.user?.roles) ? state.user.roles : [];
    return roles.includes('core:master_administrator') || roles.includes('core:platform_administrator');
  },

  isMasterAdmin() {
    if (state.masterAdmin === true) return true;
    const roles = Array.isArray(state.user?.roles) ? state.user.roles : [];
    return roles.includes('core:master_administrator');
  },

  nowMs() {
    return Date.now() + state.serverOffsetMs;
  },

  timezone() {
    return state.tenant?.timezone || 'UTC';
  },

  list(key) {
    return Array.isArray(state.meta?.[key]) ? state.meta[key] : [];
  },

  find(key, id) {
    return this.list(key).find((item) => item && item.id === id) || null;
  },

  status(id) {
    return this.find('statuses', id);
  },

  priority(id) {
    return this.find('priorities', id);
  },

  role(id) {
    return this.find('roles', id);
  },

  defaultAccent() {
    return DEFAULT_ACCENT;
  },
};
