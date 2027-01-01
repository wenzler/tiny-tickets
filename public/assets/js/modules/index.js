/**
 * Legacy frontend module registry. All built-in administration, workspace and
 * domain routes now come from framework AppModel projections and custom slots;
 * MODULES stays empty so shell/legacy helper imports remain explicit no-ops.
 */
export const MODULES = [];

export function appEnabled(appId, meta) {
  if (!appId) return true;
  const available = meta?.workspacePlugins?.available || {};
  const app = available[appId];
  if (app && (app.frontend?.mode === 'remote' || app.standaloneDeployment?.mode === 'remote')) return false;
  if (app && typeof app.enabled === 'boolean') return app.enabled;
  if (!app && appId === 'tiny_tickets') return true;
  const enabled = Array.isArray(meta?.workspacePlugins?.enabled) ? meta.workspacePlugins.enabled : null;
  if (enabled) return enabled.includes(appId);
  return false;
}

export function moduleEnabled(module, meta) {
  if (!module) return true;
  const appId = module.app || module.plugin || null;
  return appEnabled(appId, meta);
}

export function activePluginForPath(_path, _meta = null) {
  return null;
}

export function brandForPath(_path, _meta = null) {
  return null;
}
