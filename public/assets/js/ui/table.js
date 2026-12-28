/**
 * Thin bootstrap-table helpers.
 *
 * Server-side tables use a custom `ajax` adapter that calls the supplied
 * `fetchPage(params)` function (which in turn uses dataSource -> HttpClient),
 * so bootstrap-table never bypasses our data layer or error handling.
 * Columns may declare a declarative `cell` renderer (see ui/decoration.js)
 * instead of a bespoke HTML formatter callback.
 */
import { createCellFormatter } from './decoration.js';
import { renderEmptyState } from './components.js';
import { escapeHtml } from '../core/dom.js';
import { t } from '../i18n/messages.js';

const $ = (...args) => window.jQuery(...args);

function normalizeColumns(columns) {
  if (!Array.isArray(columns)) return columns;
  return columns.map((column) => {
    if (!column || typeof column !== 'object' || !column.cell || typeof column.formatter === 'function') return column;
    const formatter = createCellFormatter(column);
    return formatter ? { ...column, formatter } : column;
  });
}

function baseOptions(selector) {
  return {
    iconsPrefix: 'bi',
    classes: 'table table-hover align-middle mb-0 tt-table',
    theadClasses: 'tt-table-head',
    undefinedText: '-',
    formatLoadingMessage: () => `<div class="py-4 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('ui.table.loading'))}</div>`,
  };
}

function resultCount(data) {
  if (Array.isArray(data)) return data.length;
  if (data && typeof data.total === 'number') return data.total;
  return data && Array.isArray(data.rows) ? data.rows.length : 0;
}

function toggleEmptyPagination($table, data) {
  $table.closest('.bootstrap-table').find('.fixed-table-pagination').toggleClass('d-none', resultCount(data) === 0);
}

function destroyExisting(selector) {
  const $table = $(selector);
  if ($table.data('bootstrap.table')) {
    $table.bootstrapTable('destroy');
  }
  return $table;
}

function mergedRowAttributes(rowAttributes, rowHref, onRowClick) {
  const clickable = typeof rowHref === 'function' || typeof onRowClick === 'function';
  if (!clickable && typeof rowAttributes !== 'function') return null;
  return (row, index) => {
    const base = typeof rowAttributes === 'function' ? (rowAttributes(row, index) || {}) : {};
    if (!clickable) return base;
    const classes = [base.class, 'tt-row-clickable'].filter(Boolean).join(' ');
    const href = typeof rowHref === 'function' ? String(rowHref(row) || '') : '';
    return {
      ...base,
      class: classes,
      ...(href ? { 'data-row-href': href } : {}),
    };
  };
}

function bindRowClicks($table, { rowHref, onRowClick }) {
  $table.off('click.ttRow', 'tbody tr[data-index]');
  if (typeof rowHref !== 'function' && typeof onRowClick !== 'function') return;
  $table.on('click.ttRow', 'tbody tr[data-index]', function (event) {
    if (event.defaultPrevented) return;
    const target = event.target && typeof event.target.closest === 'function' ? event.target : null;
    if (target && target.closest('a, button, input, select, textarea, label, [data-row-click="ignore"]')) return;
    const selection = typeof window.getSelection === 'function' ? window.getSelection() : null;
    if (selection && selection.isCollapsed === false && String(selection) !== '') return;
    const index = Number(this.getAttribute('data-index'));
    const rows = $table.bootstrapTable('getData');
    const row = Array.isArray(rows) ? rows[index] : null;
    if (!row) return;
    if (typeof onRowClick === 'function') {
      onRowClick(row, event);
      return;
    }
    const href = String(rowHref(row) || '');
    if (!href) return;
    event.preventDefault();
    if (/^https?:\/\//i.test(href)) {
      window.open(href, '_blank', 'noopener');
    } else if (href.startsWith('#')) {
      window.location.hash = href;
    } else {
      window.location.href = href;
    }
  });
}

/**
 * @param {string} selector
 * @param {Object} config
 * @param {Array} config.columns bootstrap-table column definitions
 * @param {(params: Object) => Promise<{total:number, rows:Array}>} config.fetchPage
 * @param {() => Object} [config.queryParams] extra filters merged into each request
 */
export function initServerTable(selector, {
  columns,
  fetchPage,
  queryParams = () => ({}),
  sortName = 'updatedAt',
  sortOrder = 'desc',
  pageSize = 10,
  pageList = [10, 25, 50],
  searchPlaceholder = t('ui.table.searchPlaceholder'),
  search = true,
  searchText = '',
  showRefresh = true,
  entityLabel = t('ui.table.entityRecords'),
  tableClass = '',
  onLoadSuccess = null,
  onError = null,
  rowAttributes = null,
  rowHref = null,
  onRowClick = null,
} = {}) {
  const $table = destroyExisting(selector);
  const rowAttrs = mergedRowAttributes(rowAttributes, rowHref, onRowClick);
  $table.bootstrapTable({
    ...baseOptions(selector),
    ...(rowAttrs ? { rowAttributes: rowAttrs } : {}),
    classes: `table table-hover align-middle mb-0 tt-table${tableClass ? ' ' + tableClass : ''}`,
    onLoadSuccess: (data) => {
      toggleEmptyPagination($table, data);
      if (typeof onLoadSuccess === 'function') onLoadSuccess(data);
    },
    columns: normalizeColumns(columns),
    sidePagination: 'server',
    pagination: true,
    paginationLoop: false,
    pageSize,
    pageList,
    sortName,
    sortOrder,
    search,
    searchable: true,
    searchDelay: 350,
    searchTimeOut: 350,
    searchText,
    searchPlaceholder,
    showRefresh,
    showFullscreen: false,
    showColumns: false,
    showToggle: false,
    uniqueId: 'id',
    queryParamsType: 'limit',
    formatNoMatches: () => renderEmptyState({ title: t('ui.table.noMatches', { entity: String(entityLabel).replace(/[<>&"]/g, '') }), className: 'py-5 text-body-secondary' }),
    ajax: (request) => {
      const params = { ...(request.data || {}), ...(queryParams ? queryParams() : {}) };
      Promise.resolve(fetchPage(params))
        .then((result) => request.success(result))
        .catch((error) => {
          if (typeof onError === 'function') onError(error);
          request.error({ status: error && error.status ? error.status : 0, responseJSON: { error: { message: error && error.message ? error.message : t('ui.table.loadingFailed') } } });
        });
    },
  });
  bindRowClicks($table, { rowHref, onRowClick });
  return $table;
}

/**
 * Client-side table for small data sets (users, groups, routing rules, tenants...).
 * Re-initialising after data changes is intentional: these lists are tiny.
 */
export function initDataTable(selector, {
  columns,
  data = [],
  pageSize = 10,
  pageList = [10, 25, 50],
  searchPlaceholder = t('ui.table.searchPlaceholder'),
  search = true,
  pagination = true,
  sortName = null,
  sortOrder = 'asc',
  entityLabel = t('ui.table.entityRecords'),
  tableClass = '',
  onLoadSuccess = null,
  onError = null,
  rowAttributes = null,
  rowHref = null,
  onRowClick = null,
  noRecordsText = '',
  showHeader = true,
} = {}) {
  const $table = destroyExisting(selector);
  const rowAttrs = mergedRowAttributes(rowAttributes, rowHref, onRowClick);
  const options = {
    ...baseOptions(selector),
    ...(rowAttrs ? { rowAttributes: rowAttrs } : {}),
    showHeader,
    classes: `table table-hover align-middle mb-0 tt-table${tableClass ? ' ' + tableClass : ''}`,
    columns: normalizeColumns(columns),
    onLoadSuccess: (loaded) => {
      toggleEmptyPagination($table, loaded);
      if (typeof onLoadSuccess === 'function') onLoadSuccess(loaded);
    },
    data: Array.isArray(data) ? data : [],
    pagination,
    paginationLoop: false,
    pageSize,
    pageList,
    search,
    searchDelay: 200,
    searchTimeOut: 200,
    searchPlaceholder,
    sortName: sortName || undefined,
    sortOrder,
    showRefresh: false,
    showFullscreen: false,
    showColumns: false,
    showToggle: false,
    uniqueId: 'id',
    formatNoMatches: () => renderEmptyState({ title: noRecordsText || t('ui.table.noRecords', { entity: String(entityLabel).replace(/[<>&"]/g, '') }), className: 'py-5 text-body-secondary' }),
  };
  $table.bootstrapTable(options);
  bindRowClicks($table, { rowHref, onRowClick });
  if (typeof onError === 'function') {
    $table.on('load-error.bs.table', (event, status, error) => onError(error || status));
  }
  return $table;
}

export function refreshServerTable(selector, { resetPage = false } = {}) {
  const $table = $(selector);
  if (!$table.data('bootstrap.table')) return;
  if (resetPage) {
    const page = $table.bootstrapTable('getOptions').pageNumber;
    if (page > 1) {
      $table.bootstrapTable('selectPage', 1);
      return;
    }
  }
  $table.bootstrapTable('refresh');
}

export function destroyTable(selector) {
  destroyExisting(selector);
}
