/** Tiny Tickets notification bindings to central mail accounts (Administration -> Messaging). */
export default {
  id: 'notification_settings',
  app: 'tiny_tickets',
  routes: [
    { path: '/admin/notification-settings', app: 'tiny_tickets', load: () => import('../pages/notification-settings.js'), exportName: 'renderNotificationSettingsPage', permissions: ['core:admin.notifications', 'core:admin.mail', 'core:admin.tenant', 'core:delegated.mail'] },
  ],
  nav: [],
};
