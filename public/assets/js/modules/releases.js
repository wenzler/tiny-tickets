export default {
  app: 'tiny_tickets',
  id: 'releases',
  routes: [
    { path: '/releases', load: () => import('../pages/releases.js'), exportName: 'renderReleasesPage', permissions: ['app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:changes.manage'] },
    { path: '/releases/:id', load: () => import('../pages/release-detail.js'), exportName: 'renderReleaseDetailPage', permissions: ['app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:changes.manage'] },
  ],
  nav: [
    { section: 'service_desk', order: 31, item: { route: '/releases', label: 'Releases', icon: 'bi-rocket-takeoff', match: '/releases', anyPermission: ['app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:changes.manage'] } },
  ],
};
