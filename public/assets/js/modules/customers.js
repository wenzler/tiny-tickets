export default {
  app: 'tiny_tickets',
  id: 'customers',
  routes: [
    { path: '/customers', load: () => import('../pages/customers.js'), exportName: 'renderCustomersPage', permissions: ['customers.view', 'contracts.view'] },
  ],
  nav: [
    { section: 'workspace', order: 85, item: { route: '/customers', label: 'Customers', icon: 'bi-buildings', match: '/customers', anyPermission: ['customers.view', 'contracts.view'] } },
  ],
};
