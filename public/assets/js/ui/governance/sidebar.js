/**
 * Governance dynamic sidebar component. Data/permissions come from app-owned
 * Governance capabilities; navigation is projected by the framework in slot mode.
 */
import { escapeHtml } from '../../core/dom.js';
import { store } from '../../core/store.js';
import { t } from '../../i18n/messages.js';

/** Governance app navigation tree (used by the app and non-403 error pages). */
export function governanceSidebarBodyHtml({ active = 'lifecycle' } = {}) {
  const canViewGovernance = store.can('app:governance:view') || store.can('app:governance:manage') || store.can('app:governance:audit');
  const canUseCompliance = canViewGovernance || store.can('app:governance:risk.manage') || store.can('app:governance:review') || store.can('app:governance:approve') || store.can('app:governance:respond') || store.can('app:governance:respond.assigned');
  const canAuditLedger = store.can('app:governance:view') || store.can('app:governance:manage') || store.can('app:governance:risk.manage') || store.can('app:governance:review') || store.can('app:governance:approve') || store.can('app:governance:audit');
  const links = [
    ...(canViewGovernance ? [
      { key: 'lifecycle', href: '#/governance', label: t('pages.governance.tabLifecycle'), icon: 'bi-archive' },
      { key: 'compliance', href: '#/governance/compliance', label: t('pages.governance.tabCompliance'), icon: 'bi-clipboard2-check' },
      { key: 'services', href: '#/governance/services', label: t('pages.governance.tabServices'), icon: 'bi-diagram-3' },
    ] : []),
    ...(canUseCompliance && !canViewGovernance ? [
      { key: 'compliance', href: '#/governance/compliance', label: t('pages.governance.tabCompliance'), icon: 'bi-clipboard2-check' },
      { key: 'services', href: '#/governance/services', label: t('pages.governance.tabServices'), icon: 'bi-diagram-3' },
    ] : []),
    ...(canAuditLedger ? [
      { key: 'audit', href: '#/governance/audit', label: t('pages.governance.tabAudit'), icon: 'bi-journal-check' },
    ] : []),
    ...(store.can('app:governance:privacy.manage') ? [
      { key: 'privacy', href: '#/governance/privacy', label: t('pages.governance.tabPrivacy'), icon: 'bi-person-lock' },
    ] : []),
  ];
  return `<nav class="tt-plugin-tree tt-project-tree" aria-label="${escapeHtml(t('pages.governance.navigation'))}" data-governance-sidebar>
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-shield-check" aria-hidden="true"></i>${escapeHtml(t('pages.governance.title'))}</div>
      <div class="tt-tree-links">${links.map((link) => `<a class="tt-tree-link${link.key === active ? ' active' : ''}" href="${link.href}"${link.key === active ? ' aria-current="page"' : ''} data-governance-nav="${link.key}"><i class="bi ${link.icon}" aria-hidden="true"></i><span>${escapeHtml(link.label)}</span></a>`).join('')}</div>
    </div>
  </nav>`;
}

export function renderGovernanceSidebar(shell, active = 'lifecycle') {
  if (!shell?.sidebarBodyEl) return;
  shell.sidebarBodyEl.innerHTML = governanceSidebarBodyHtml({ active });
}
