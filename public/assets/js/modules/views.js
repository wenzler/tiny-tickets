export default {
  app: 'tiny_tickets',
  id: 'views',
  routes: [
    { path: '/views', load: () => import('../pages/views.js'), exportName: 'renderViewsPage' },
  ],
  nav: [
    { section: 'service_desk', order: 15, item: { route: '/views', label: 'Views', icon: 'bi-collection', match: '/views' } },
  ],
};
