export default {
  app: 'tiny_tickets',
  id: 'service_requests',
  routes: [
    { path: '/service-requests', load: () => import('../pages/service-requests.js'), exportName: 'renderServiceRequestsPage', permissions: ['app:tiny_tickets:service_requests.viewAll', 'app:tiny_tickets:service_requests.viewOwn', 'app:tiny_tickets:service_requests.create', 'app:tiny_tickets:service_requests.manage'] },
  ],
  nav: [
    { section: 'service_desk', order: 50, item: { route: '/service-requests', label: 'Service requests', icon: 'bi-cart-check', match: '/service-requests', anyPermission: ['app:tiny_tickets:service_requests.viewAll', 'app:tiny_tickets:service_requests.viewOwn', 'app:tiny_tickets:service_requests.create', 'app:tiny_tickets:service_requests.manage'] } },
  ],
};
