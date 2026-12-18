export default {
  id: 'admin',
  routes: [
    { path: '/admin/users', load: () => import('../pages/users.js'), exportName: 'renderUsersPage', permissions: ['admin.users'] },
    { path: '/admin/groups', load: () => import('../pages/groups.js'), exportName: 'renderGroupsPage', permissions: ['admin.groups'] },
    { path: '/admin/routing', app: 'tiny_tickets', load: () => import('../pages/routing.js'), exportName: 'renderRoutingPage', permissions: ['admin.routing'] },
    { path: '/admin/tenants', load: () => import('../pages/tenants.js'), exportName: 'renderTenantsPage', permissions: ['admin.tenants', 'admin.tenant'] },
    { path: '/admin/notifications', load: () => import('../pages/notifications.js'), exportName: 'renderNotificationsPage', permissions: ['admin.notifications'] },
    { path: '/admin/mail', load: () => import('../pages/mail.js'), exportName: 'renderMailPage', permissions: ['admin.mail', 'admin.notifications'] },
  ],
  nav: [
    { section: 'administration', order: 10, item: { route: '/admin/users', label: 'Users & roles', icon: 'bi-people-fill', match: '/admin/users', permission: 'admin.users' } },
    { section: 'administration', order: 20, item: { route: '/admin/groups', label: 'Support groups', icon: 'bi-diagram-3-fill', match: '/admin/groups', permission: 'admin.groups' } },
    { section: 'administration', order: 80, app: 'tiny_tickets', item: { route: '/admin/routing', label: 'Routing rules', icon: 'bi-signpost-split-fill', match: '/admin/routing', permission: 'admin.routing' } },
    { section: 'administration', order: 90, item: { route: '/admin/tenants', label: 'Tenants', tenantAdminLabel: 'Organisation', icon: 'bi-buildings-fill', match: '/admin/tenants', anyPermission: ['admin.tenants', 'admin.tenant'] } },
    { section: 'administration', order: 100, item: { route: '/admin/notifications', label: 'Email log', icon: 'bi-envelope-check-fill', match: '/admin/notifications', permission: 'admin.notifications' } },
    { section: 'administration', order: 110, item: { route: '/admin/mail', label: 'Mail queues', icon: 'bi-envelope-arrow-up-fill', match: '/admin/mail', anyPermission: ['admin.mail', 'admin.notifications'] } },
  ],
};
