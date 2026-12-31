export default {
  app: 'tiny_tickets',
  id: 'slm',
  routes: [
    { path: '/reports', load: () => import('../pages/reports.js'), exportName: 'renderReportsPage', permissions: ['app:tiny_tickets:reports.view'] },
    { path: '/reports/kpis', load: () => import('../pages/report-kpis.js'), exportName: 'renderKpiReportPage', permissions: ['app:tiny_tickets:reports.view'] },
  ],
  nav: [
    { section: 'reports', order: 10, item: { route: '/reports', label: 'Reports', icon: 'bi-graph-up-arrow', match: '/reports', permission: 'app:tiny_tickets:reports.view' } },
  ],
};
