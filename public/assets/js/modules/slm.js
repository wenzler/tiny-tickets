export default {
  app: 'tiny_tickets',
  id: 'slm',
  routes: [
    { path: '/services', load: () => import('../pages/services.js'), exportName: 'renderServicesPage' },
    { path: '/services/:id', load: () => import('../pages/services.js'), exportName: 'renderServiceProfilePage' },
    { path: '/operations', load: () => import('../pages/operations.js'), exportName: 'renderOperationsPage' },
    { path: '/reports', load: () => import('../pages/reports.js'), exportName: 'renderReportsPage' },
    { path: '/admin/sla', load: () => import('../pages/sla.js'), exportName: 'renderSlaPage', permissions: ['admin.sla'] },
  ],
  nav: [
    { section: 'workspace', order: 67, item: { route: '/operations', label: 'Operations', icon: 'bi-activity', match: '/operations', anyPermission: ['assets.view', 'assets.manage', 'admin.sla', 'tickets.viewAll', 'changes.viewAll', 'problems.viewAll', 'service_requests.viewAll', 'knowledge.viewAll', 'improvement.view'] } },
    { section: 'workspace', order: 68, item: { route: '/services', label: 'Services', icon: 'bi-diagram-3', match: '/services', anyPermission: ['assets.view', 'assets.manage', 'admin.sla', 'tickets.viewAll', 'changes.viewAll', 'problems.viewAll', 'service_requests.viewAll', 'knowledge.viewAll', 'improvement.view'] } },
    { section: 'workspace', order: 70, item: { route: '/reports', label: 'Service report', icon: 'bi-graph-up-arrow', match: '/reports' } },
    { section: 'administration', order: 60, item: { route: '/admin/sla', label: 'SLA levels', icon: 'bi-speedometer2', match: '/admin/sla', permission: 'admin.sla' } },
  ],
};
