export default {
  app: 'tiny_tickets',
  id: 'categories',
  routes: [
    { path: '/admin/categories', load: () => import('../pages/categories.js'), exportName: 'renderCategoriesPage', permissions: ['admin.categories'] },
    { path: '/admin/data', load: () => import('../pages/categories.js'), exportName: 'renderCategoriesPage', permissions: ['admin.categories'] },
  ],
  nav: [
    { section: 'administration', order: 50, item: { route: '/admin/categories', label: 'Data management', icon: 'bi-tags-fill', match: '/admin/categories', permission: 'admin.categories' } },
  ],
};
