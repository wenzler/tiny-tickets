export default {
  app: 'tiny_tickets',
  id: 'assets',
  routes: [
    { path: '/admin/assets', load: () => import('../pages/assets.js'), exportName: 'renderAssetsPage', permissions: ['assets.view'] },
    { path: '/my-cis', load: () => import('../pages/assets.js'), exportName: 'renderAssetsPage' },
    { path: '/dcim', load: () => import('../pages/dcim.js'), exportName: 'renderDcimPage', permissions: ['assets.view'] },
  ],
  nav: [
    { section: 'administration', order: 30, item: { route: '/admin/assets', label: 'Assets & CIs', icon: 'bi-hdd-stack-fill', match: '/admin/assets', permission: 'assets.view' } },
    { section: 'administration', order: 40, item: { route: '/dcim', label: 'DCIM / Racks', icon: 'bi-hdd-rack-fill', match: '/dcim', permission: 'assets.view' } },
    { section: 'administration', order: 70, item: { route: '/my-cis', label: 'My CIs', icon: 'bi-hdd-stack', match: '/my-cis', ownerOnly: true } },
  ],
};
