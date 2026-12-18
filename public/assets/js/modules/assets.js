export default {
  app: 'tiny_tickets',
  id: 'assets',
  routes: [
    { path: '/configuration', load: () => import('../pages/assets.js'), exportName: 'renderAssetsPage', permissions: ['app:tiny_tickets:assets.view'] },
    { path: '/my-cis', load: () => import('../pages/assets.js'), exportName: 'renderAssetsPage' },
    { path: '/dcim', load: () => import('../pages/dcim.js'), exportName: 'renderDcimPage', permissions: ['app:tiny_tickets:assets.view'] },
  ],
  nav: [
    { section: 'service_management', order: 30, item: { route: '/configuration', label: 'Configuration items', icon: 'bi-hdd-stack-fill', match: '/configuration', permission: 'app:tiny_tickets:assets.view' } },
    { section: 'service_management', order: 50, item: { route: '/dcim', label: 'DCIM', icon: 'bi-hdd-rack-fill', match: '/dcim', permission: 'app:tiny_tickets:assets.view' } },
  ],
};
