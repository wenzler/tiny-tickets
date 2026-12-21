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

export function isNavItemActive(item, path) {
  if (item.match === '/tickets') {
    return path === '/tickets' || path.startsWith('/tickets/');
  }
  if (item.match === '/changes') {
    return path === '/changes' || path.startsWith('/changes/') || path.startsWith('/change-templates') || path.startsWith('/change-calendar');
  }
  return path === item.match || path.startsWith(item.match + '/');
}
