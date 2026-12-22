/** Built-in Governance app: lifecycle/archive, compliance assessments, service dossiers and legal holds. */
export default {
  id: 'governance',
  plugin: 'governance',
  brand: 'Governance',
  routes: [
    { path: '/governance', load: () => import('../pages/governance.js'), exportName: 'renderGovernancePage', permissions: ['core:governance.view', 'core:governance.manage', 'core:governance.audit', 'core:governance.privacy.manage'] },
    { path: '/governance/compliance', load: () => import('../pages/governance-compliance.js'), exportName: 'renderGovernanceCompliancePage', permissions: ['core:governance.view', 'core:governance.manage', 'core:governance.risk.manage', 'core:governance.review', 'core:governance.approve', 'core:governance.audit', 'core:governance.respond', 'core:governance.respond.assigned'] },
    { path: '/governance/services', load: () => import('../pages/governance-service-dossier.js'), exportName: 'renderGovernanceServiceDossiersPage', permissions: ['core:governance.view', 'core:governance.manage', 'core:governance.risk.manage', 'core:governance.review', 'core:governance.approve', 'core:governance.audit', 'core:governance.respond', 'core:governance.respond.assigned'] },
    { path: '/governance/services/:id', load: () => import('../pages/governance-service-dossier.js'), exportName: 'renderGovernanceServiceDossierPage', permissions: ['core:governance.view', 'core:governance.manage', 'core:governance.risk.manage', 'core:governance.review', 'core:governance.approve', 'core:governance.audit', 'core:governance.respond', 'core:governance.respond.assigned'] },
    { path: '/governance/audit', load: () => import('../pages/governance-audit.js'), exportName: 'renderGovernanceAuditPage', permissions: ['core:governance.view', 'core:governance.manage', 'core:governance.risk.manage', 'core:governance.review', 'core:governance.approve', 'core:governance.audit'] },
    { path: '/governance/privacy', load: () => import('../pages/privacy.js'), exportName: 'renderGovernancePrivacyPage', permissions: ['core:governance.privacy.manage'] },
  ],
  nav: [],
};
