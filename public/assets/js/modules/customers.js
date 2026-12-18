export default {
  app: 'tiny_tickets',
  id: 'customers',
  routes: [
    { path: '/customers', load: () => import('../pages/customers.js'), exportName: 'renderCustomersPage', permissions: ['app:tiny_tickets:customers.view', 'app:tiny_tickets:contracts.view'] },
  ],
  nav: [
    { section: 'data', order: 85, item: { route: '/customers', label: 'Customers', icon: 'bi-buildings', match: '/customers', anyPermission: ['app:tiny_tickets:customers.view', 'app:tiny_tickets:contracts.view'] } },
  ],
};
