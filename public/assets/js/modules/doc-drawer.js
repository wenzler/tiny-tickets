export default {
  id: 'drawer',
  plugin: 'doc_drawer',
  brand: 'Doc Drawer',
  routes: [
    { path: '/drawer', load: () => import('../pages/drawer.js'), exportName: 'renderDrawerHomePage', permissions: [] },
    { path: '/drawer/drawers/:id', load: () => import('../pages/drawer-space.js'), exportName: 'renderDrawerSpacePage', permissions: [] },
    { path: '/drawer/pages/:id', load: () => import('../pages/drawer-page.js'), exportName: 'renderDrawerPagePage', permissions: [] },
    { path: '/drawer/pages/:id/edit', load: () => import('../pages/drawer-editor.js'), exportName: 'renderDrawerEditorPage', permissions: [] },
    { path: '/drawer/pages/:id/history', load: () => import('../pages/drawer-history.js'), exportName: 'renderDrawerHistoryPage', permissions: [] },
    { path: '/drawer/files/:id', load: () => import('../pages/drawer-file.js'), exportName: 'renderDrawerFilePage', permissions: [] },
  ],
  nav: [],
};
