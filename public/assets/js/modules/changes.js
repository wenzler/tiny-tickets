export default {
  app: 'tiny_tickets',
  id: 'changes',
  routes: [
    { path: '/changes', load: () => import('../pages/changes.js'), exportName: 'renderChangesPage', permissions: ['app:tiny_tickets:changes.viewBasic', 'app:tiny_tickets:changes.viewAll'] },
    { path: '/changes/new', load: () => import('../pages/change-new.js'), exportName: 'renderChangeNewPage', permissions: ['app:tiny_tickets:changes.manage'] },
    { path: '/change-templates', load: () => import('../pages/change-templates.js'), exportName: 'renderChangeTemplatesPage', permissions: ['app:tiny_tickets:changes.manage'] },
    { path: '/change-calendar', load: () => import('../pages/change-calendar.js'), exportName: 'renderChangeCalendarPage', permissions: ['app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:changes.manage'] },
    { path: '/changes/:id', load: () => import('../pages/change-detail.js'), exportName: 'renderChangeDetailPage', permissions: ['app:tiny_tickets:changes.viewBasic', 'app:tiny_tickets:changes.viewAll'] },
  ],
  nav: [
    { section: 'service_desk', order: 30, item: { route: '/changes', label: 'Changes', ownerLabel: 'My CI changes', icon: 'bi-arrow-left-right', match: '/changes', matchAliases: ['/change-templates', '/change-calendar'], anyPermission: ['app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:changes.viewBasic'] } },
  ],
};
