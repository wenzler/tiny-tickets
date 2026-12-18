/** Setup hub shell app: auth handler, plugin manifests/config and main-app selection. */
export default {
  id: 'platform',
  routes: [
    { path: '/platform', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage' },
    { path: '/platform/auth', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage' },
    { path: '/platform/apps', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage' },
    { path: '/platform/main-app', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage' },
  ],
  nav: [],
};
