export default {
  id: 'work_plaza',
  plugin: 'work_plaza',
  brand: 'Work Plaza',
  routes: [
    { path: '/plaza', load: () => import('../pages/work-plaza.js'), exportName: 'renderWorkPlazaPage', permissions: [] },
  ],
  nav: [],
};
