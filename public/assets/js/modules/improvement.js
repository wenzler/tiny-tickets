export default {
  app: 'tiny_tickets',
  id: 'improvement',
  routes: [
    { path: '/improvement', load: () => import('../pages/improvement.js'), exportName: 'renderImprovementPage', permissions: ['app:tiny_tickets:improvement.view', 'app:tiny_tickets:improvement.manage', 'app:tiny_tickets:tickets.viewAll'] },
    { path: '/reports/improvement', load: () => import('../pages/improvement.js'), exportName: 'renderImprovementPage', permissions: ['app:tiny_tickets:reports.view'] },
  ],
  nav: [],
};
