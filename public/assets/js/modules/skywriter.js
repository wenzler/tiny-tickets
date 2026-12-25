/** Built-in Skywriter infrastructure control-plane app shell. */
export default {
  id: 'skywriter',
  plugin: 'skywriter',
  app: 'skywriter',
  brand: 'Skywriter',
  routes: [
    { path: '/skywriter', load: () => import('../pages/skywriter.js'), exportName: 'renderSkywriterPage', permissions: ['app:skywriter:view'] },
    { path: '/skywriter/sites', load: () => import('../pages/skywriter.js'), exportName: 'renderSkywriterPage', permissions: ['app:skywriter:view'] },
    { path: '/skywriter/sites/:id', load: () => import('../pages/skywriter.js'), exportName: 'renderSkywriterPage', permissions: ['app:skywriter:view'] },
    { path: '/skywriter/hosts', load: () => import('../pages/skywriter.js'), exportName: 'renderSkywriterPage', permissions: ['app:skywriter:view'] },
    { path: '/skywriter/virtual-machines', load: () => import('../pages/skywriter.js'), exportName: 'renderSkywriterPage', permissions: ['app:skywriter:view'] },
    { path: '/skywriter/storage', load: () => import('../pages/skywriter.js'), exportName: 'renderSkywriterPage', permissions: ['app:skywriter:view'] },
    { path: '/skywriter/networks', load: () => import('../pages/skywriter.js'), exportName: 'renderSkywriterPage', permissions: ['app:skywriter:view'] },
    { path: '/skywriter/templates', load: () => import('../pages/skywriter.js'), exportName: 'renderSkywriterPage', permissions: ['app:skywriter:view'] },
    { path: '/skywriter/images', load: () => import('../pages/skywriter.js'), exportName: 'renderSkywriterPage', permissions: ['app:skywriter:view'] },
    { path: '/skywriter/operations', load: () => import('../pages/skywriter.js'), exportName: 'renderSkywriterPage', permissions: ['app:skywriter:view'] },
    { path: '/skywriter/operations/:id', load: () => import('../pages/skywriter.js'), exportName: 'renderSkywriterPage', permissions: ['app:skywriter:view'] },
    { path: '/skywriter/approvals', load: () => import('../pages/skywriter.js'), exportName: 'renderSkywriterPage', permissions: ['app:skywriter:view'] },
    { path: '/skywriter/audit-log', load: () => import('../pages/skywriter.js'), exportName: 'renderSkywriterPage', permissions: ['app:skywriter:view'] },
    { path: '/admin/skywriter/settings', app: 'skywriter', load: () => import('../pages/skywriter-settings.js'), exportName: 'renderSkywriterSettingsPage', permissions: ['app:skywriter:view', 'app:skywriter:settings.read', 'app:skywriter:settings.manage', 'core:admin.tenant', 'core:admin.platform'] },
  ],
  nav: [],
};
