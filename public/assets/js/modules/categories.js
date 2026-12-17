export default {
  id: 'categories',
  routes: [
    { path: '/admin/categories', load: () => import('../pages/categories.js'), exportName: 'renderCategoriesPage', permissions: ['admin.categories'] },
  ],
  nav: [
    { section: 'administration', order: 50, item: { route: '/admin/categories', label: 'Category management', icon: 'bi-tags-fill', match: '/admin/categories', permission: 'admin.categories' } },
  ],
};
