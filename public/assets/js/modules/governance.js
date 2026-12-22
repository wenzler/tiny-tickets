/** Built-in Governance app: lifecycle/archive, compliance assessments, service dossiers and legal holds. */
export default {
  id: 'governance',
  plugin: 'governance',
  brand: 'Governance',
  routes: [
    { path: '/governance', load: () => import('../pages/governance.js'), exportName: 'renderGovernancePage', permissions: ['core:governance.view', 'core:governance.manage'] },
    { path: '/governance/compliance', load: () => import('../pages/governance-compliance.js'), exportName: 'renderGovernanceCompliancePage', permissions: ['core:governance.view', 'core:governance.manage', 'core:governance.review', 'core:governance.approve', 'core:governance.audit', 'core:governance.respond'] },
    { path: '/governance/services', load: () => import('../pages/governance-service-dossier.js'), exportName: 'renderGovernanceServiceDossiersPage', permissions: ['core:governance.view', 'core:governance.manage', 'core:governance.review', 'core:governance.approve', 'core:governance.audit', 'core:governance.respond'] },
    { path: '/governance/services/:id', load: () => import('../pages/governance-service-dossier.js'), exportName: 'renderGovernanceServiceDossierPage', permissions: ['core:governance.view', 'core:governance.manage', 'core:governance.review', 'core:governance.approve', 'core:governance.audit', 'core:governance.respond'] },
  ],
  nav: [],
};
