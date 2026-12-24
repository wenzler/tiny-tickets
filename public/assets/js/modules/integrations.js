/** Core administration: outbound webhook integrations and delivery log. */
export default {
  id: 'integrations',
  routes: [
    { path: '/admin/integrations', load: () => import('../pages/integrations.js'), exportName: 'renderIntegrationsPage', permissions: ['core:admin.integrations', 'core:admin.tenant'] },
  ],
  nav: [],
};
