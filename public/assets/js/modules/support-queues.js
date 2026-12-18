/** Tiny Tickets support queue configuration (app-owned over shared teams). */
export default {
  id: 'support_queues',
  app: 'tiny_tickets',
  routes: [
    { path: '/admin/support-queues', app: 'tiny_tickets', load: () => import('../pages/support-queues.js'), exportName: 'renderSupportQueuesPage', permissions: ['admin.routing', 'admin.groups', 'admin.tenant'] },
  ],
  nav: [
    { section: 'administration', order: 82, app: 'tiny_tickets', item: { route: '/admin/support-queues', label: 'Support queues', icon: 'bi-inboxes-fill', match: '/admin/support-queues', anyPermission: ['admin.routing', 'admin.groups', 'admin.tenant'] } },
  ],
};
