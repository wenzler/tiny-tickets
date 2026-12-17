export default {
  id: 'slm',
  routes: [
    { path: '/reports', load: () => import('../pages/reports.js'), exportName: 'renderReportsPage' },
    { path: '/admin/sla', load: () => import('../pages/sla.js'), exportName: 'renderSlaPage', permissions: ['admin.sla'] },
  ],
  nav: [
    { section: 'workspace', order: 70, item: { route: '/reports', label: 'Service report', icon: 'bi-graph-up-arrow', match: '/reports' } },
    { section: 'administration', order: 60, item: { route: '/admin/sla', label: 'SLA levels', icon: 'bi-speedometer2', match: '/admin/sla', permission: 'admin.sla' } },
  ],
};
