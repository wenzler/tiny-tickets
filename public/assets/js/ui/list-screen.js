/**
 * Standard list-screen controller.
 *
 * Page descriptors are static browser-cached JSON files describing page
 * chrome (stable message keys, actions and table settings). Pages supply the
 * table columns, data fetch and page-specific actions. Custom/bespoke screens
 * remain normal JS page modules.
 */
import { t } from '../i18n/messages.js';
import { escapeHtml } from '../core/dom.js';
import { renderShell } from './shell.js';
import { initDataTable, initServerTable } from './table.js';
import { renderAlert, renderTableCard } from './components.js';
import { loadPageDescriptor, registerPageDescriptor } from './page-descriptors.js';

export { loadPageDescriptor, registerPageDescriptor };

function actionHtml(action, params) {
  if (!action || !action.href) return '';
  const label = action.labelKey ? t(action.labelKey, params) : String(action.label || '');
  const icon = action.icon ? `<i class="bi ${escapeHtml(action.icon)} me-1" aria-hidden="true"></i>` : '';
  const className = action.className || 'btn-outline-secondary';
  return `<a class="btn ${escapeHtml(className)}" href="${escapeHtml(action.href)}">${icon}${escapeHtml(label)}</a>`;
}

export async function renderListScreen(name, navCtx, {
  params = {},
  columns = [],
  fetchPage = null,
  data = null,
  tableOptions = {},
  onError = null,
  shellOptions = {},
  introHtml = null,
  shellRenderer = renderShell,
} = {}) {
  const descriptor = await loadPageDescriptor(name);
  const table = descriptor.table || {};
  const path = descriptor.path || shellOptions.path || '';
  const title = descriptor.titleKey ? t(descriptor.titleKey, params) : String(descriptor.title || '');
  const subtitle = descriptor.subtitleKey ? t(descriptor.subtitleKey, params) : String(descriptor.subtitle || '');
  const actionsHtml = (descriptor.actions || []).map((action) => actionHtml(action, params)).join(' ');
  const shell = shellRenderer({ path, title, subtitle, actionsHtml, contentHtml: '', ...shellOptions });
  const tableId = table.id || `${descriptor.id}-table`;
  const headingId = `${tableId}-title`;
  const resolvedIntroHtml = introHtml !== null
    ? renderAlert({
      tone: descriptor.introTone || 'info',
      icon: descriptor.introIcon || 'bi-info-circle',
      contentHtml: introHtml,
    })
    : descriptor.introKey
      ? renderAlert({
        tone: descriptor.introTone || 'info',
        icon: descriptor.introIcon || 'bi-info-circle',
        contentHtml: escapeHtml(t(descriptor.introKey, params)),
      })
      : '';
  const tableHtml = renderTableCard({
    id: table.sectionId || '',
    headingId,
    title: table.titleKey ? t(table.titleKey, params) : String(table.title || ''),
    subtitle: table.subtitleKey ? t(table.subtitleKey, params) : String(table.subtitle || ''),
    icon: table.icon || null,
    contentHtml: `<table id="${escapeHtml(tableId)}" aria-label="${escapeHtml(table.ariaLabelKey ? t(table.ariaLabelKey, params) : (table.ariaLabel || title))}"></table>`,
  });
  shell.contentEl.innerHTML = `${resolvedIntroHtml}${tableHtml}`;
  const entityLabel = table.entityLabelKey ? t(table.entityLabelKey, params) : (table.entityLabel || t('ui.table.entityRecords'));
  const common = {
    entityLabel,
    tableClass: table.tableClass || '',
    columns,
    sortName: table.sortName || 'updatedAt',
    sortOrder: table.sortOrder || 'desc',
    pageSize: table.pageSize || 10,
    searchPlaceholder: table.searchPlaceholderKey ? t(table.searchPlaceholderKey, params) : (table.searchPlaceholder || t('ui.table.searchPlaceholder')),
    ...tableOptions,
  };
  if (table.mode === 'client' || Array.isArray(data)) {
    const setRows = (nextData = []) => {
      initDataTable(`#${tableId}`, {
        ...common,
        data: Array.isArray(nextData) ? nextData : [],
        sortName: table.sortName || null,
        sortOrder: table.sortOrder || 'asc',
      });
    };
    setRows(data || []);
    return { shell, descriptor, tableId, setRows };
  }
  initServerTable(`#${tableId}`, {
    ...common,
    fetchPage,
    onError: (error) => {
      if (typeof onError === 'function') onError(error);
    },
  });
  return { shell, descriptor, tableId };
}
