export default {
  app: 'tiny_tickets',
  id: 'knowledge',
  routes: [
    { path: '/knowledge', load: () => import('../pages/knowledge.js'), exportName: 'renderKnowledgePage', permissions: ['knowledge.viewAll', 'knowledge.viewPublished', 'knowledge.create', 'knowledge.manage'] },
  ],
  nav: [
    { section: 'workspace', order: 60, item: { route: '/knowledge', label: 'Knowledge', icon: 'bi-journal-bookmark', match: '/knowledge', anyPermission: ['knowledge.viewAll', 'knowledge.viewPublished', 'knowledge.create', 'knowledge.manage'] } },
  ],
};
