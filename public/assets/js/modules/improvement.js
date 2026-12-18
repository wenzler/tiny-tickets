export default {
  app: 'tiny_tickets',
  id: 'improvement',
  routes: [
    { path: '/improvement', load: () => import('../pages/improvement.js'), exportName: 'renderImprovementPage', permissions: ['improvement.view', 'improvement.manage', 'tickets.viewAll'] },
  ],
  nav: [
    { section: 'workspace', order: 90, item: { route: '/improvement', label: 'Improvement', icon: 'bi-graph-up-arrow', match: '/improvement', anyPermission: ['improvement.view', 'improvement.manage', 'tickets.viewAll'] } },
  ],
};
