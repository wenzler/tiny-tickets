export default {
  app: 'tiny_tickets',
  id: 'categories',
  routes: [
    { path: '/data', load: () => import('../pages/categories.js'), exportName: 'renderCategoriesPage', permissions: ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:service_catalog.manage', 'app:tiny_tickets:service_catalog.manageOwn'] },
    { path: '/data/groups', load: () => import('../pages/groups.js'), exportName: 'renderGroupsPage', permissions: ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'] },
  ],
  nav: [
    { section: 'data', order: 10, item: { route: '/data', label: 'Data management', icon: 'bi-tags-fill', match: '/data', anyPermission: ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:service_catalog.manage', 'app:tiny_tickets:service_catalog.manageOwn'] } },
    { section: 'data', order: 40, item: { route: '/data/groups', label: 'Teams & groups', icon: 'bi-diagram-3-fill', match: '/data/groups', anyPermission: ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'] } },
  ],
};
