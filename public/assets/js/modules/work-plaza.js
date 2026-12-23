export const WORK_PLAZA_TAB_ROUTES = {
  offerings: '/plaza',
  requests: '/plaza/requests',
  products: '/plaza/products',
  incidents: '/plaza/incidents',
  approvals: '/plaza/approvals',
  feedback: '/plaza/feedback',
  help: '/plaza/help',
};

export function workPlazaPath(tab = 'offerings') {
  return WORK_PLAZA_TAB_ROUTES[tab] || WORK_PLAZA_TAB_ROUTES.offerings;
}

export function workPlazaTabFromPath(path = '/plaza') {
  const normalized = String(path || '/plaza').replace(/\/+$/, '') || '/plaza';
  for (const [tab, route] of Object.entries(WORK_PLAZA_TAB_ROUTES)) {
    if (route === normalized) return tab;
  }
  return 'offerings';
}

const loadPage = () => import('../pages/work-plaza.js');

export default {
  id: 'work_plaza',
  plugin: 'work_plaza',
  brand: 'Work Plaza',
  routes: Object.values(WORK_PLAZA_TAB_ROUTES).map((path) => ({
    path,
    load: loadPage,
    exportName: 'renderWorkPlazaPage',
    permissions: [],
  })),
  nav: [],
};
