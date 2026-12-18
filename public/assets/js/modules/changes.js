export default {
  app: 'tiny_tickets',
  id: 'changes',
  routes: [
    { path: '/changes', load: () => import('../pages/changes.js'), exportName: 'renderChangesPage', permissions: ['changes.viewBasic', 'changes.viewAll'] },
    { path: '/changes/new', load: () => import('../pages/change-new.js'), exportName: 'renderChangeNewPage', permissions: ['changes.manage'] },
    { path: '/change-templates', load: () => import('../pages/change-templates.js'), exportName: 'renderChangeTemplatesPage', permissions: ['changes.manage'] },
    { path: '/change-calendar', load: () => import('../pages/change-calendar.js'), exportName: 'renderChangeCalendarPage', permissions: ['changes.viewAll', 'changes.manage'] },
    { path: '/changes/:id', load: () => import('../pages/change-detail.js'), exportName: 'renderChangeDetailPage', permissions: ['changes.viewBasic', 'changes.viewAll'] },
  ],
  nav: [
    { section: 'workspace', order: 30, item: { route: '/changes', label: 'Changes', ownerLabel: 'My CI changes', icon: 'bi-arrow-left-right', match: '/changes', anyPermission: ['changes.viewAll', 'changes.viewBasic'] } },
  ],
};
