export default {
  id: 'privacy',
  routes: [
    { path: '/privacy', load: () => import('../ui/governance/privacy.js'), exportName: 'renderPrivacyPage' },
  ],
  nav: [],
};
