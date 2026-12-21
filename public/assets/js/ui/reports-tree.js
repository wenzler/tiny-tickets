/** Shared Reports workspace tree (service reports, operations, improvement). */
import { escapeHtml } from '../core/dom.js';
import { t } from '../i18n/messages.js';

export function reportsTreeHtml(active = 'service') {
  const links = [
    { id: 'service', href: '#/reports', label: t('ui.reportsTree.serviceReports'), icon: 'bi-diagram-3' },
    { id: 'kpis', href: '#/reports/kpis', label: t('ui.reportsTree.kpiReport'), icon: 'bi-bar-chart-line' },
    { id: 'operations', href: '#/reports/operations', label: t('ui.reportsTree.operations'), icon: 'bi-activity' },
    { id: 'improvement', href: '#/reports/improvement', label: t('ui.reportsTree.improvement'), icon: 'bi-graph-up-arrow' },
  ];
  return `<nav class="tt-plugin-tree tt-project-tree tt-reports-tree mb-3" aria-label="${escapeHtml(t('ui.reportsTree.navigation'))}" data-reports-tree>
    <div class="tt-tree-group">
      <div class="tt-tree-label"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i>${escapeHtml(t('nav.reports'))}</div>
      <div class="tt-tree-links">
        ${links.map((link) => `<a class="tt-tree-link${active === link.id ? ' active' : ''}" href="${link.href}"${active === link.id ? ' aria-current="page"' : ''}><i class="bi ${link.icon}" aria-hidden="true"></i><span>${escapeHtml(link.label)}</span></a>`).join('')}
      </div>
    </div>
  </nav>`;
}
