/**
 * Navigation is configuration, not markup: module descriptors register their
 * own items and the shell filters them by the current user's permissions.
 */
import { MODULES } from '../modules/index.js';

const SECTIONS = [
  { id: 'service_desk', label: 'Service desk', labelKey: 'nav.section.service_desk' },
  { id: 'service_management', label: 'Service management', labelKey: 'nav.section.service_management' },
  { id: 'data', label: 'Data', labelKey: 'nav.section.data' },
  { id: 'reports', label: 'Reports', labelKey: 'nav.section.reports' },
  { id: 'trust', label: 'Trust', labelKey: 'nav.section.trust' },
];

const NAV_LABEL_KEYS = {
  'Dashboard': 'nav.dashboard',
  'Incidents': 'nav.incidents',
  'Changes': 'nav.changes',
  'Configuration items': 'nav.configurationItems',
  'Customers': 'nav.customers',
  'Data management': 'nav.dataManagement',
  'DCIM': 'nav.dcim',
  'Knowledge': 'nav.knowledge',
  'Privacy & data': 'nav.privacyData',
  'Problems': 'nav.problems',
  'Projects': 'nav.projects',
  'Releases': 'nav.releases',
  'Reports': 'nav.reports',
  'Routing rules': 'nav.routingRules',
  'Service requests': 'nav.serviceRequests',
  'Services': 'nav.services',
  'SLA & calendars': 'nav.slaCalendars',
  'Support queues': 'nav.supportQueues',
  'Teams & groups': 'nav.teamsGroups',
  'Views': 'nav.views',
};

export const NAV_SECTIONS = SECTIONS.map((section) => {
  const entries = [];
  for (const module of MODULES) {
    for (const entry of module.nav || []) {
      if (entry.section === section.id) entries.push({ ...entry, plugin: entry.plugin || module.plugin || entry.item?.plugin || null, app: entry.app || module.app || entry.item?.app || null });
    }
  }
  entries.sort((a, b) => (a.order ?? 100) - (b.order ?? 100));
  return {
    ...section,
    items: entries.map((entry) => ({
      ...entry.item,
      labelKey: entry.item?.labelKey || NAV_LABEL_KEYS[entry.item?.label] || null,
      plugin: entry.plugin || entry.item?.plugin || null,
      app: entry.app || entry.item?.app || null,
    })),
  };
});

function normalizeMatchPath(value) {
  const raw = String(value || '').trim();
  if (!raw) return '';
  const withoutHash = raw.startsWith('#') ? raw.slice(1) : raw;
  return withoutHash.length > 1 ? withoutHash.replace(/\/+$/, '') : withoutHash;
}

function matchPatternScore(pattern, path) {
  const clean = normalizeMatchPath(pattern);
  if (!clean) return 0;
  if (path === clean) {
    return 100000 + clean.length;
  }
  if (path.startsWith(clean + '/')) {
    const segments = clean.split('/').filter(Boolean);
    return 1000 + segments.length * 100 + clean.length;
  }
  return 0;
}

/**
 * Score one nav item against a path. An exact match always beats a prefix;
 * among overlapping prefix matches the most specific static prefix wins.
 */
export function navItemMatchScore(item, path) {
  if (!item || typeof path !== 'string') return 0;
  const primary = item.match || item.route || item.path;
  const patterns = [primary, ...(Array.isArray(item.matchAliases) ? item.matchAliases : [])].filter(Boolean);
  let best = 0;
  for (const pattern of patterns) {
    best = Math.max(best, matchPatternScore(pattern, path));
  }
  return best;
}

export function isNavItemActive(item, path) {
  return navItemMatchScore(item, path) > 0;
}

/**
 * Return exactly one active item from a nav/sidebar list using deterministic
 * specificity: exact match > most specific prefix; ties keep the first item.
 */
export function resolveActiveNavItem(items, path) {
  const list = Array.isArray(items) ? items : [];
  let bestIndex = -1;
  let bestScore = 0;
  list.forEach((item, index) => {
    const score = navItemMatchScore(item, path);
    if (score > bestScore) {
      bestScore = score;
      bestIndex = index;
    }
  });
  return bestIndex >= 0 ? list[bestIndex] : null;
}

export function applyResolvedNavActive(items, path) {
  const list = Array.isArray(items) ? items : [];
  const active = resolveActiveNavItem(list, path);
  return list.map((item) => ({ ...item, active: item === active }));
}
