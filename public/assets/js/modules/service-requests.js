export default {
  app: 'tiny_tickets',
  id: 'service_requests',
  routes: [
    { path: '/service-requests', load: () => import('../pages/service-requests.js'), exportName: 'renderServiceRequestsPage', permissions: ['service_requests.viewAll', 'service_requests.viewOwn', 'service_requests.create', 'service_requests.manage'] },
  ],
  nav: [
    { section: 'workspace', order: 50, item: { route: '/service-requests', label: 'Service requests', icon: 'bi-cart-check', match: '/service-requests', anyPermission: ['service_requests.viewAll', 'service_requests.viewOwn', 'service_requests.create', 'service_requests.manage'] } },
  ],
};
