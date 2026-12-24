/** Administration shell app: overview, auth handler and app manifests/config. */
export default {
  id: 'platform',
  routes: [
    { path: '/admin/overview', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage', permissions: ['core:admin.users', 'core:admin.tenant', 'core:admin.tenants', 'core:delegated.users', 'core:delegated.groups', 'core:delegated.mail', 'core:delegated.audit'] },
    { path: '/admin', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage', permissions: ['core:admin.users', 'core:admin.tenant', 'core:admin.tenants', 'core:delegated.users', 'core:delegated.groups', 'core:delegated.mail', 'core:delegated.audit'] },
    { path: '/admin/auth', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage', permissions: ['core:admin.users', 'core:admin.tenant', 'core:admin.tenants', 'core:delegated.audit'] },
    { path: '/admin/apps', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage', permissions: ['core:admin.users', 'core:admin.tenant', 'core:admin.tenants'] },
    { path: '/admin/storage', load: () => import('../pages/tenant-storage.js'), exportName: 'renderTenantStoragePage', permissions: ['core:admin.storage', 'core:admin.tenant', 'core:admin.users'] },
    { path: '/admin/i18n', load: () => import('../pages/i18n.js'), exportName: 'renderI18nPage', permissions: ['core:admin.i18n'] },
  ],
  nav: [],
};
