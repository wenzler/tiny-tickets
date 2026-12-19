export default {
  app: 'tiny_tickets',
  id: 'slm',
  routes: [
    { path: '/services', load: () => import('../pages/services.js'), exportName: 'renderServicesPage' },
    { path: '/services/:id', load: () => import('../pages/services.js'), exportName: 'renderServiceProfilePage' },
    { path: '/reports/operations', load: () => import('../pages/operations.js'), exportName: 'renderOperationsPage', permissions: ['app:tiny_tickets:reports.view'] },
    { path: '/reports', load: () => import('../pages/reports.js'), exportName: 'renderReportsPage', permissions: ['app:tiny_tickets:reports.view'] },
    { path: '/sla', load: () => import('../pages/sla.js'), exportName: 'renderSlaPage', permissions: ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:reports.view'] },
    { path: '/reports/kpis', load: () => import('../pages/report-kpis.js'), exportName: 'renderKpiReportPage', permissions: ['app:tiny_tickets:reports.view'] },
  ],
  nav: [
    { section: 'service_management', order: 45, item: { route: '/sla', label: 'SLA & calendars', icon: 'bi-hourglass-split', match: '/sla', anyPermission: ['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve', 'app:tiny_tickets:reports.view'] } },
    { section: 'service_management', order: 40, item: { route: '/services', label: 'Services', icon: 'bi-diagram-3', match: '/services', anyPermission: ['app:tiny_tickets:assets.view', 'app:tiny_tickets:assets.manage', 'app:tiny_tickets:tickets.viewAll', 'app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:problems.viewAll', 'app:tiny_tickets:service_requests.viewAll', 'app:tiny_tickets:knowledge.viewAll'] } },
    { section: 'reports', order: 10, item: { route: '/reports', label: 'Reports', icon: 'bi-graph-up-arrow', match: '/reports', permission: 'app:tiny_tickets:reports.view' } },
  ],
};
