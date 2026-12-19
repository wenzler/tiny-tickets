/**
 * Thin bootstrap-table helpers.
 *
 * Server-side tables use a custom `ajax` adapter that calls the supplied
 * `fetchPage(params)` function (which in turn uses dataSource -> HttpClient),
 * so bootstrap-table never bypasses our data layer or error handling.
 */
const $ = (...args) => window.jQuery(...args);

function baseOptions(selector) {
  return {
    iconsPrefix: 'bi',
    classes: 'table table-hover align-middle mb-0 tt-table',
    theadClasses: 'tt-table-head',
    undefinedText: '—',
    formatLoadingMessage: () => '<div class="py-4 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading…</div>',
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
  searchPlaceholder = 'Search…',
  search = true,
  searchText = '',
  showRefresh = true,
  entityLabel = 'records',
  tableClass = '',
  onLoadSuccess = null,
  onError = null,
  rowAttributes = null,
} = {}) {
  const $table = destroyExisting(selector);
  $table.bootstrapTable({
    ...baseOptions(selector),
    ...(typeof rowAttributes === 'function' ? { rowAttributes } : {}),
    classes: `table table-hover align-middle mb-0 tt-table${tableClass ? ' ' + tableClass : ''}`,
    onLoadSuccess: (data) => {
      toggleEmptyPagination($table, data);
      if (typeof onLoadSuccess === 'function') onLoadSuccess(data);
    },
    columns,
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
    searchText,
    searchPlaceholder,
    showRefresh,
    showFullscreen: false,
    showColumns: false,
    showToggle: false,
    uniqueId: 'id',
    queryParamsType: 'limit',
    formatNoMatches: () => `<div class="tt-empty py-5 text-center text-body-secondary"><i class="bi bi-inbox fs-2 d-block mb-2" aria-hidden="true"></i>No matching ${String(entityLabel).replace(/[<>&"]/g, '')} found.</div>`,
    ajax: (request) => {
      const params = { ...(request.data || {}), ...(queryParams ? queryParams() : {}) };
      Promise.resolve(fetchPage(params))
        .then((result) => request.success(result))
        .catch((error) => {
          if (typeof onError === 'function') onError(error);
          request.error({ status: error && error.status ? error.status : 0, responseJSON: { error: { message: error && error.message ? error.message : 'Loading failed' } } });
        });
    },
  });
  return $table;
}

/**
 * Client-side table for small data sets (users, groups, routing rules, tenants…).
 * Re-initialising after data changes is intentional: these lists are tiny.
 */
export function initDataTable(selector, {
  columns,
  data = [],
  pageSize = 10,
  pageList = [10, 25, 50],
  searchPlaceholder = 'Search…',
  search = true,
  pagination = true,
  sortName = null,
  sortOrder = 'asc',
  entityLabel = 'records',
  tableClass = '',
  onLoadSuccess = null,
  onError = null,
  rowAttributes = null,
} = {}) {
  const $table = destroyExisting(selector);
  const options = {
    ...baseOptions(selector),
    ...(typeof rowAttributes === 'function' ? { rowAttributes } : {}),
    classes: `table table-hover align-middle mb-0 tt-table${tableClass ? ' ' + tableClass : ''}`,
    columns,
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
    searchPlaceholder,
    sortName: sortName || undefined,
    sortOrder,
    showRefresh: false,
    showFullscreen: false,
    showColumns: false,
    showToggle: false,
    uniqueId: 'id',
    formatNoMatches: () => `<div class="tt-empty py-5 text-center text-body-secondary"><i class="bi bi-inbox fs-2 d-block mb-2" aria-hidden="true"></i>No ${String(entityLabel).replace(/[<>&"]/g, '')} yet.</div>`,
  };
  $table.bootstrapTable(options);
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
