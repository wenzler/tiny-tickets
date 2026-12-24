/**
 * Shared Data administration route/module descriptor. The route is core (not
 * gated by the Tiny Tickets app) so built-in apps/plugins can contribute
 * option lists and data-admin resources; Tiny Tickets still contributes the
 * Data sidebar entries while enabled.
 */
const dataAdminPermissions = [
  'core:data.manage',
  'core:data.approve',
  'app:tiny_tickets:data.manage',
  'app:tiny_tickets:data.approve',
  'app:tiny_tickets:service_catalog.manage',
  'app:tiny_tickets:service_catalog.manageOwn',
];
export default {
  id: 'data_admin',
  routes: [
    { path: '/data', load: () => import('../pages/categories.js'), exportName: 'renderCategoriesPage', permissions: dataAdminPermissions },
    { path: '/data/groups', load: () => import('../pages/groups.js'), exportName: 'renderGroupsPage', permissions: ['core:data.manage', 'core:data.approve', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'core:delegated.groups'] },
  ],
  nav: [
    { section: 'data', order: 10, item: { route: '/data', label: 'Data management', icon: 'bi-tags-fill', match: '/data', anyPermission: dataAdminPermissions } },
    { section: 'data', order: 40, item: { route: '/data/groups', label: 'Teams & groups', icon: 'bi-diagram-3-fill', match: '/data/groups', anyPermission: ['core:data.manage', 'core:data.approve', 'app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'core:delegated.groups'] } },
  ],
};
