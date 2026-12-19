export default {
  id: 'sale_sail',
  plugin: 'sale_sail',
  app: 'sale_sail',
  brand: 'Sale Sail',
  routes: [
    { path: '/sale-sail', load: () => import('../pages/sale-sail.js'), exportName: 'renderSaleSailPage', permissions: [] },
    { path: '/sale-sail/cold-calling', load: () => import('../pages/sale-sail.js'), exportName: 'renderSaleSailPage', permissions: [] },
    { path: '/sale-sail/leads', load: () => import('../pages/sale-sail.js'), exportName: 'renderSaleSailPage', permissions: [] },
    { path: '/sale-sail/leads/:id', load: () => import('../pages/sale-sail.js'), exportName: 'renderSaleSailPage', permissions: [] },
    { path: '/sale-sail/pipeline', load: () => import('../pages/sale-sail.js'), exportName: 'renderSaleSailPage', permissions: [] },
    { path: '/sale-sail/opportunities/:id', load: () => import('../pages/sale-sail.js'), exportName: 'renderSaleSailPage', permissions: [] },
    { path: '/sale-sail/companies', load: () => import('../pages/sale-sail.js'), exportName: 'renderSaleSailPage', permissions: [] },
    { path: '/sale-sail/activities', load: () => import('../pages/sale-sail.js'), exportName: 'renderSaleSailPage', permissions: [] },
    { path: '/sale-sail/customers', load: () => import('../pages/sale-sail.js'), exportName: 'renderSaleSailPage', permissions: [] },
    { path: '/sale-sail/reports', load: () => import('../pages/sale-sail.js'), exportName: 'renderSaleSailPage', permissions: [] },
  ],
  nav: [],
};
