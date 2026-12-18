/** Tiny Tickets incident routing rules (owned by the tiny_tickets app). */
export default {
  id: 'routing_rules',
  app: 'tiny_tickets',
  routes: [
    { path: '/admin/routing', app: 'tiny_tickets', load: () => import('../pages/routing.js'), exportName: 'renderRoutingPage', permissions: ['admin.routing'] },
  ],
  nav: [
    { section: 'administration', order: 80, app: 'tiny_tickets', item: { route: '/admin/routing', label: 'Routing rules', icon: 'bi-signpost-split-fill', match: '/admin/routing', permission: 'admin.routing' } },
  ],
};
