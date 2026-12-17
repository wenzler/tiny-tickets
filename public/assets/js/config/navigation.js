/**
 * Navigation is configuration, not markup: the shell filters these entries by
 * the current user's permissions and assembles the sidebar in the browser.
 */
export const NAV_SECTIONS = [
  {
    id: 'workspace',
    label: 'Workspace',
    items: [
      { route: '/dashboard', label: 'Dashboard', icon: 'bi-grid-1x2-fill', match: '/dashboard' },
      { route: '/tickets', label: 'Incidents', icon: 'bi-ticket-perforated-fill', match: '/tickets' },
      {
        route: '/changes',
        label: 'Changes',
        ownerLabel: 'My CI changes',
        icon: 'bi-arrow-left-right',
        match: '/changes',
        anyPermission: ['changes.viewAll', 'changes.viewBasic'],
      },
      { route: '/problems', label: 'Problems', icon: 'bi-life-preserver', match: '/problems', anyPermission: ['problems.viewAll', 'problems.create', 'problems.manage'] },
      { route: '/service-requests', label: 'Service requests', icon: 'bi-cart-check', match: '/service-requests', anyPermission: ['service_requests.viewAll', 'service_requests.viewOwn', 'service_requests.create', 'service_requests.manage'] },
      { route: '/knowledge', label: 'Knowledge', icon: 'bi-journal-bookmark', match: '/knowledge', anyPermission: ['knowledge.viewAll', 'knowledge.viewPublished', 'knowledge.create', 'knowledge.manage'] },
      { route: '/reports', label: 'Service report', icon: 'bi-graph-up-arrow', match: '/reports' },
    ],
  },
  {
    id: 'administration',
    label: 'Administration',
    items: [
      { route: '/admin/users', label: 'Users & roles', icon: 'bi-people-fill', match: '/admin/users', permission: 'admin.users' },
      { route: '/admin/groups', label: 'Support groups', icon: 'bi-diagram-3-fill', match: '/admin/groups', permission: 'admin.groups' },
      { route: '/admin/assets', label: 'Assets & CIs', icon: 'bi-hdd-stack-fill', match: '/admin/assets', permission: 'assets.view' },
      { route: '/dcim', label: 'DCIM / Racks', icon: 'bi-hdd-rack-fill', match: '/dcim', permission: 'assets.view' },
      { route: '/admin/categories', label: 'Category management', icon: 'bi-tags-fill', match: '/admin/categories', permission: 'admin.categories' },
      { route: '/admin/sla', label: 'SLA levels', icon: 'bi-speedometer2', match: '/admin/sla', permission: 'admin.sla' },
      { route: '/my-cis', label: 'My CIs', icon: 'bi-hdd-stack', match: '/my-cis', ownerOnly: true },
      { route: '/admin/routing', label: 'Routing rules', icon: 'bi-signpost-split-fill', match: '/admin/routing', permission: 'admin.routing' },
      {
        route: '/admin/tenants',
        label: 'Tenants',
        tenantAdminLabel: 'Organisation',
        icon: 'bi-buildings-fill',
        match: '/admin/tenants',
        anyPermission: ['admin.tenants', 'admin.tenant'],
      },
      { route: '/admin/notifications', label: 'Email log', icon: 'bi-envelope-check-fill', match: '/admin/notifications', permission: 'admin.notifications' },
      { route: '/admin/mail', label: 'Mail queues', icon: 'bi-envelope-arrow-up-fill', match: '/admin/mail', anyPermission: ['admin.mail', 'admin.notifications'] },
    ],
  },
  {
    id: 'trust',
    label: 'Trust',
    items: [{ route: '/privacy', label: 'Privacy & data', icon: 'bi-shield-check', match: '/privacy' }],
  },
];

export function isNavItemActive(item, path) {
  if (item.match === '/tickets') {
    return path === '/tickets' || path.startsWith('/tickets/');
  }
  if (item.match === '/changes') {
    return path === '/changes' || path.startsWith('/changes/');
  }
  return path === item.match || path.startsWith(item.match + '/');
}
