/** Tiny Tickets notification bindings to central mail accounts. */
export default {
  id: 'notification_settings',
  app: 'tiny_tickets',
  routes: [
    { path: '/admin/notification-settings', app: 'tiny_tickets', load: () => import('../pages/notification-settings.js'), exportName: 'renderNotificationSettingsPage', permissions: ['admin.notifications', 'admin.mail', 'admin.routing', 'admin.groups'] },
  ],
  nav: [
    { section: 'administration', order: 83, app: 'tiny_tickets', item: { route: '/admin/notification-settings', label: 'Notification settings', icon: 'bi-envelope-gear', match: '/admin/notification-settings', anyPermission: ['admin.notifications', 'admin.mail', 'admin.routing', 'admin.groups'] } },
  ],
};
