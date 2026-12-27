/**
 * Frontend module registry. Each management sub-system describes its own
 * routes (lazy page chunks) and navigation entries; app.js and navigation.js
 * consume the registry instead of hard-coding imports and route tables.
 */
import incidents from './incidents.js';
import views from './views.js';
import changes from './changes.js';
import releases from './releases.js';
import problems from './problems.js';
import serviceRequests from './service-requests.js';
import knowledge from './knowledge.js';
import improvement from './improvement.js';
import customers from './customers.js';
import slm from './slm.js';
import admin from './admin.js';
import assets from './assets.js';
import categories from './categories.js';
import privacy from './privacy.js';
import projects from './projects.js';
import docDrawer from './doc-drawer.js';
import workPlaza from './work-plaza.js';
import saleSail from './sale-sail.js';
import skywriter from './skywriter.js';
import platform from './platform.js';
import routing from './routing.js';
import supportQueues from './support-queues.js';
import notificationSettings from './notification-settings.js';
import governance from './governance.js';
import integrations from './integrations.js';

export const MODULES = [
  incidents,
  views,
  changes,
  releases,
  problems,
  serviceRequests,
  knowledge,
  improvement,
  customers,
  slm,
  admin,
  assets,
  categories,
  privacy,
  projects,
  docDrawer,
  workPlaza,
  saleSail,
  skywriter,
  platform,
  routing,
  supportQueues,
  notificationSettings,
  governance,
  integrations,
];

export function appEnabled(appId, meta) {
  if (!appId) return true;
  const available = meta?.workspacePlugins?.available || {};
  const app = available[appId];
  // Remote/standalone apps run on their own origin and are intentionally not
  // merged into the in-shell navigation/module registry.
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
function moduleMatchesPath(module, path) {
  const matches = [...(module.routes || []).map((r) => r.path), ...(module.nav || []).map((n) => n.item?.match).filter(Boolean)];
  for (const route of matches) {
    const prefix = route.replace(/\/[^/]*:.*$/, '');
    if (path === route || path.startsWith(prefix + '/') || (route.includes(':') && path.startsWith(prefix))) return true;
  }
  return false;
}

export function activePluginForPath(path, meta = null) {
  for (const module of MODULES) {
    if (!module.plugin || !moduleEnabled(module, meta)) continue;
    if (moduleMatchesPath(module, path)) return module.plugin;
  }
  return null;
}

export function brandForPath(path, meta) {
  for (const module of MODULES) {
    if (!module.brand || !moduleEnabled(module, meta)) continue;
    if (moduleMatchesPath(module, path)) return module.brand;
  }
  return null;
}
