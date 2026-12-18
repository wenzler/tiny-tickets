/** Tiny Tickets incident routing rules (Data management). */
export default {
  id: 'routing_rules',
  app: 'tiny_tickets',
  routes: [
    { path: '/data/routing', app: 'tiny_tickets', load: () => import('../pages/routing.js'), exportName: 'renderRoutingPage', permissions: ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'] },
  ],
  nav: [
    { section: 'data', order: 20, app: 'tiny_tickets', item: { route: '/data/routing', label: 'Routing rules', icon: 'bi-signpost-split-fill', match: '/data/routing', anyPermission: ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'] } },
  ],
};
