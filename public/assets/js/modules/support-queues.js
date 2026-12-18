/** Tiny Tickets support queue configuration (Data management). */
export default {
  id: 'support_queues',
  app: 'tiny_tickets',
  routes: [
    { path: '/data/support-queues', app: 'tiny_tickets', load: () => import('../pages/support-queues.js'), exportName: 'renderSupportQueuesPage', permissions: ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'] },
  ],
  nav: [
    { section: 'data', order: 30, app: 'tiny_tickets', item: { route: '/data/support-queues', label: 'Support queues', icon: 'bi-inboxes-fill', match: '/data/support-queues', anyPermission: ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'] } },
  ],
};
