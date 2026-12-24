export default {
  id: 'admin',
  routes: [
    { path: '/admin/users', load: () => import('../pages/users.js'), exportName: 'renderUsersPage', permissions: ['core:admin.users', 'core:delegated.users'] },
    { path: '/admin/tenants', load: () => import('../pages/tenants.js'), exportName: 'renderTenantsPage', permissions: ['core:admin.tenants', 'core:admin.tenant', 'core:admin.users'] },
    { path: '/admin/notifications', load: () => import('../pages/notifications.js'), exportName: 'renderNotificationsPage', permissions: ['core:admin.notifications'] },
    { path: '/admin/mail', load: () => import('../pages/mail.js'), exportName: 'renderMailPage', permissions: ['core:admin.mail', 'core:admin.notifications', 'core:delegated.mail'] },
    { path: '/account/security', load: () => import('../pages/account-security.js'), exportName: 'renderAccountSecurityPage', permissions: [] },
  ],
  nav: [],
};
