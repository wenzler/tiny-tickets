export default {
  app: 'tiny_tickets',
  id: 'problems',
  routes: [
    { path: '/problems', load: () => import('../pages/problems.js'), exportName: 'renderProblemsPage', permissions: ['app:tiny_tickets:problems.viewAll', 'app:tiny_tickets:problems.create', 'app:tiny_tickets:problems.manage'] },
    { path: '/problems/:id', load: () => import('../pages/problem-detail.js'), exportName: 'renderProblemDetailPage', permissions: ['app:tiny_tickets:problems.viewAll', 'app:tiny_tickets:problems.create', 'app:tiny_tickets:problems.manage'] },
  ],
  nav: [
    { section: 'service_desk', order: 40, item: { route: '/problems', label: 'Problems', icon: 'bi-life-preserver', match: '/problems', anyPermission: ['app:tiny_tickets:problems.viewAll', 'app:tiny_tickets:problems.create', 'app:tiny_tickets:problems.manage'] } },
  ],
};
