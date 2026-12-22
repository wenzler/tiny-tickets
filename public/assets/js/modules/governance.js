/** Built-in Governance app (phase 1: records and data lifecycle). */
export default {
  id: 'governance',
  plugin: 'governance',
  brand: 'Governance',
  routes: [
    { path: '/governance', load: () => import('../pages/governance.js'), exportName: 'renderGovernancePage', permissions: ['core:governance.view', 'core:governance.manage'] },
  ],
  nav: [],
};
