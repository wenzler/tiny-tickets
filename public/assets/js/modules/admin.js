export default {
  id: 'admin',
  routes: [
    { path: '/admin/users', load: () => import('../pages/users.js'), exportName: 'renderUsersPage', permissions: ['admin.users'] },
    { path: '/admin/groups', load: () => import('../pages/groups.js'), exportName: 'renderGroupsPage', permissions: ['admin.groups'] },
    { path: '/admin/tenants', load: () => import('../pages/tenants.js'), exportName: 'renderTenantsPage', permissions: ['admin.tenants', 'admin.tenant'] },
    { path: '/admin/notifications', load: () => import('../pages/notifications.js'), exportName: 'renderNotificationsPage', permissions: ['admin.notifications'] },
    { path: '/admin/mail', load: () => import('../pages/mail.js'), exportName: 'renderMailPage', permissions: ['admin.mail', 'admin.notifications'] },
  ],
  nav: [],
};
