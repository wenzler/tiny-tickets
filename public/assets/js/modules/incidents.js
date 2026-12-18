export default {
  app: 'tiny_tickets',
  id: 'incidents',
  routes: [
    { path: '/dashboard', load: () => import('../pages/dashboard.js'), exportName: 'renderDashboardPage' },
    { path: '/tickets', load: () => import('../pages/tickets.js'), exportName: 'renderTicketsPage' },
    { path: '/tickets/new', load: () => import('../pages/ticket-new.js'), exportName: 'renderTicketNewPage', permissions: ['tickets.create'] },
    { path: '/tickets/:id', load: () => import('../pages/ticket-detail.js'), exportName: 'renderTicketDetailPage' },
  ],
  nav: [
    { section: 'workspace', order: 10, item: { route: '/dashboard', label: 'Dashboard', icon: 'bi-grid-1x2-fill', match: '/dashboard' } },
    { section: 'workspace', order: 20, item: { route: '/tickets', label: 'Incidents', icon: 'bi-ticket-perforated-fill', match: '/tickets' } },
  ],
};
