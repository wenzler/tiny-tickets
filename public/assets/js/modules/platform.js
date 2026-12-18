/** Setup hub shell app: auth handler and plugin manifests/config. */
export default {
  id: 'platform',
  routes: [
    { path: '/platform', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage' },
    { path: '/platform/auth', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage' },
    { path: '/platform/apps', load: () => import('../pages/platform.js'), exportName: 'renderPlatformPage' },
  ],
  nav: [],
};
