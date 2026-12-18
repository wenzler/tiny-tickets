export default {
  app: 'tiny_tickets',
  id: 'problems',
  routes: [
    { path: '/problems', load: () => import('../pages/problems.js'), exportName: 'renderProblemsPage', permissions: ['problems.viewAll', 'problems.create', 'problems.manage'] },
    { path: '/problems/:id', load: () => import('../pages/problem-detail.js'), exportName: 'renderProblemDetailPage', permissions: ['problems.viewAll', 'problems.create', 'problems.manage'] },
  ],
  nav: [
    { section: 'workspace', order: 40, item: { route: '/problems', label: 'Problems', icon: 'bi-life-preserver', match: '/problems', anyPermission: ['problems.viewAll', 'problems.create', 'problems.manage'] } },
  ],
};
