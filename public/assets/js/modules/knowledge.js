export default {
  app: 'tiny_tickets',
  id: 'knowledge',
  routes: [
    { path: '/knowledge', load: () => import('../pages/knowledge.js'), exportName: 'renderKnowledgePage', permissions: ['app:tiny_tickets:knowledge.viewAll', 'app:tiny_tickets:knowledge.viewPublished', 'app:tiny_tickets:knowledge.create', 'app:tiny_tickets:knowledge.manage'] },
  ],
  nav: [
    { section: 'service_desk', order: 60, item: { route: '/knowledge', label: 'Knowledge', icon: 'bi-journal-bookmark', match: '/knowledge', anyPermission: ['app:tiny_tickets:knowledge.viewAll', 'app:tiny_tickets:knowledge.viewPublished', 'app:tiny_tickets:knowledge.create', 'app:tiny_tickets:knowledge.manage'] } },
  ],
};
