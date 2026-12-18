/**
 * Navigation is configuration, not markup: module descriptors register their
 * own items and the shell filters them by the current user's permissions.
 */
import { MODULES } from '../modules/index.js';

const SECTIONS = [
  { id: 'service_desk', label: 'Service desk' },
  { id: 'service_management', label: 'Service management' },
  { id: 'data', label: 'Data' },
  { id: 'reports', label: 'Reports' },
  { id: 'trust', label: 'Trust' },
];

export const NAV_SECTIONS = SECTIONS.map((section) => {
  const entries = [];
  for (const module of MODULES) {
    for (const entry of module.nav || []) {
      if (entry.section === section.id) entries.push({ ...entry, plugin: entry.plugin || module.plugin || entry.item?.plugin || null, app: entry.app || module.app || entry.item?.app || null });
    }
  }
  entries.sort((a, b) => (a.order ?? 100) - (b.order ?? 100));
  return { ...section, items: entries.map((entry) => ({ ...entry.item, plugin: entry.plugin || entry.item?.plugin || null, app: entry.app || entry.item?.app || null })) };
});

export function isNavItemActive(item, path) {
  if (item.match === '/tickets') {
    return path === '/tickets' || path.startsWith('/tickets/');
  }
  if (item.match === '/changes') {
    return path === '/changes' || path.startsWith('/changes/') || path.startsWith('/change-templates') || path.startsWith('/change-calendar');
  }
  return path === item.match || path.startsWith(item.match + '/');
}
