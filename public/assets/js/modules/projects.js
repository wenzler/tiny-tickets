export default {
  id: 'projects',
  plugin: 'scope_crepe',
  brand: 'Scope Crepe',
  routes: [
    { path: '/projects', load: () => import('../pages/projects.js'), exportName: 'renderProjectsPage', permissions: ['app:scope_crepe:projects.view'] },
    { path: '/roadmap', load: () => import('../pages/roadmap.js'), exportName: 'renderRoadmapPage', permissions: ['app:scope_crepe:projects.view'] },
    { path: '/portfolio/roadmap', load: () => import('../pages/roadmap.js'), exportName: 'renderPortfolioRoadmapPage', permissions: ['app:scope_crepe:projects.view'] },
    { path: '/portfolio/report', load: () => import('../pages/portfolio-report.js'), exportName: 'renderPortfolioReportPage', permissions: ['app:scope_crepe:projects.view'] },
    { path: '/projects/:id', load: () => import('../pages/project-overview.js'), exportName: 'renderProjectOverviewPage', permissions: ['app:scope_crepe:projects.view'] },
    { path: '/projects/:id/backlog', load: () => import('../pages/project-backlog.js'), exportName: 'renderProjectBacklogPage', permissions: ['app:scope_crepe:projects.view'] },
    { path: '/projects/:id/board', load: () => import('../pages/project-board.js'), exportName: 'renderProjectBoardPage', permissions: ['app:scope_crepe:projects.view'] },
    { path: '/projects/:id/planning', load: () => import('../pages/project-planning.js'), exportName: 'renderProjectPlanningPage', permissions: ['app:scope_crepe:projects.view'] },
    { path: '/projects/:id/standup', load: () => import('../pages/project-standup.js'), exportName: 'renderProjectStandupPage', permissions: ['app:scope_crepe:projects.view'] },
    { path: '/projects/:id/ceremonies', load: () => import('../pages/project-ceremonies.js'), exportName: 'renderProjectCeremoniesPage', permissions: ['app:scope_crepe:projects.view'] },
    { path: '/projects/:id/ceremonies/records', load: () => import('../pages/project-ceremony-records.js'), exportName: 'renderProjectCeremonyRecordsPage', permissions: ['app:scope_crepe:projects.view'] },
    { path: '/projects/:id/prince2', load: () => import('../pages/project-prince2.js'), exportName: 'renderProjectPrince2Page', permissions: ['app:scope_crepe:projects.view'] },
    { path: '/sprints/:id/review', load: () => import('../pages/sprint-review.js'), exportName: 'renderSprintReviewPage', permissions: ['app:scope_crepe:projects.view'] },
    { path: '/work-items/:id', load: () => import('../pages/work-item-detail.js'), exportName: 'renderWorkItemDetailPage', permissions: ['app:scope_crepe:projects.view'] },
  ],
  nav: [
    { section: 'workspace', order: 34, item: { route: '/projects', label: 'Projects', icon: 'bi-kanban-fill', match: '/projects', anyPermission: ['app:scope_crepe:projects.view'] } },
  ],
};
