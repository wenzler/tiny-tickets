/** Administration shell app: overview, auth handler and app manifests/config. */
export default {
  id: 'platform',
  routes: [
    { path: '/admin/overview', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage', permissions: ['core:admin.users', 'core:admin.tenant', 'core:admin.tenants'] },
    { path: '/admin', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage', permissions: ['core:admin.users', 'core:admin.tenant', 'core:admin.tenants'] },
    { path: '/admin/auth', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage', permissions: ['core:admin.users', 'core:admin.tenant', 'core:admin.tenants'] },
    { path: '/admin/apps', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage', permissions: ['core:admin.users', 'core:admin.tenant', 'core:admin.tenants'] },
  ],
  nav: [],
};
