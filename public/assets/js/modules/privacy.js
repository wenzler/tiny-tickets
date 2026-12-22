export default {
  id: 'privacy',
  routes: [
    { path: '/privacy', load: () => import('../pages/privacy.js'), exportName: 'renderPrivacyPage' },
  ],
  nav: [],
};
