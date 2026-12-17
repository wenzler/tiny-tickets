export default {
  id: 'privacy',
  routes: [
    { path: '/privacy', load: () => import('../pages/privacy.js'), exportName: 'renderPrivacyPage' },
  ],
  nav: [
    { section: 'trust', order: 10, item: { route: '/privacy', label: 'Privacy & data', icon: 'bi-shield-check', match: '/privacy' } },
  ],
};
