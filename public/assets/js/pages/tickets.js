/**
 * Incident queue: filter bar + server-side bootstrap-table. All requests go
 * through dataSource.listTickets so pagination, search, sorting and filters
 * are handled by the backend repository abstraction.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { initServerTable } from '../ui/table.js';
import { escapeHtml, badge } from '../core/dom.js';
import { toTicketView } from '../transformers/view-models.js';
import { statusBadge, priorityBadge, slaCellHtml } from '../ui/ticket-widgets.js';

export async function renderTicketsPage(navCtx) {
  const path = '/tickets';
  const isStaff = store.can('app:tiny_tickets:tickets.viewAll') || store.can('app:tiny_tickets:tickets.viewGroup') || store.can('app:tiny_tickets:tickets.update');
  const groups = store.list('groups');
  const assignable = store.list('assignableUsers');
  const statuses = store.list('statuses');
  const priorities = store.list('priorities');
  const query = navCtx.query || {};

  const initialStatus = statuses.some((s) => s.id === query.status) ? query.status : '';
  const initialPriority = priorities.some((p) => p.id === query.priority) ? query.priority : '';
  const initialGroup = groups.some((g) => g.id === query.groupId) ? query.groupId : '';
  let initialAssignee = '';
  if (isStaff && query.assigneeId) {
    if (query.assigneeId === 'me') initialAssignee = 'me';
    else if (assignable.some((u) => u.id === query.assigneeId)) initialAssignee = query.assigneeId;
  }
  if (isStaff && (query.unassigned === '1' || query.unassigned === 'true')) initialAssignee = 'unassigned';
  const initialSearch = typeof query.search === 'string' ? query.search : '';
  const initialOpenedBy = isStaff && query.openedBy === 'me' ? 'me' : '';
  const initialArchived = ['include', 'only'].includes(query.archived) ? query.archived : '';

  const shell = renderShell({
    path,
    title: isStaff ? 'Incidents' : 'My incidents',
    subtitle: isStaff
      ? 'Every incident in your scope. Search, filter and open an incident to work its timeline.'
      : 'Incidents you have reported. Open one to follow progress or reply to the service desk.',
    actionsHtml: store.can('app:tiny_tickets:tickets.create')
      ? '<a class="btn btn-primary" href="#/tickets/new"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New incident</a>'
      : '',
    contentHtml: `
      <div class="tt-filter-bar" role="search" aria-label="Filter incidents">
        <div class="tt-filter">
          <label for="filter-status">Status</label>
          <select class="form-select" id="filter-status">
            <option value="">All statuses</option>
            ${statuses.map((s) => `<option value="${escapeHtml(s.id)}"${s.id === initialStatus ? ' selected' : ''}>${escapeHtml(s.label)}</option>`).join('')}
          </select>
        </div>
        ${isStaff ? `
        <div class="tt-filter">
          <label for="filter-opened-by">Opened by</label>
          <select class="form-select" id="filter-opened-by">
            <option value="">Anyone</option>
            <option value="me"${initialOpenedBy === 'me' ? ' selected' : ''}>Opened by me</option>
          </select>
        </div>
        <div class="tt-filter">
          <label for="filter-priority">Priority</label>
          <select class="form-select" id="filter-priority">
            <option value="">All priorities</option>
            ${priorities.map((p) => `<option value="${escapeHtml(p.id)}"${p.id === initialPriority ? ' selected' : ''}>${escapeHtml(p.label)}</option>`).join('')}
          </select>
        </div>` : ''}
        ${isStaff && groups.length ? `
        <div class="tt-filter">
          <label for="filter-group">Support group</label>
          <select class="form-select" id="filter-group">
            <option value="">All groups</option>
            ${groups.map((g) => `<option value="${escapeHtml(g.id)}"${g.id === initialGroup ? ' selected' : ''}>${escapeHtml(g.name)}${g.active === false ? ' (inactive)' : ''}</option>`).join('')}
          </select>
        </div>` : ''}
        ${isStaff ? `
        <div class="tt-filter">
          <label for="filter-assignee">Assignee</label>
          <select class="form-select" id="filter-assignee">
            <option value="">All assignees</option>
            <option value="me"${initialAssignee === 'me' ? ' selected' : ''}>Assigned to me</option>
            <option value="unassigned"${initialAssignee === 'unassigned' ? ' selected' : ''}>Unassigned</option>
            ${assignable.map((u) => `<option value="${escapeHtml(u.id)}"${u.id === initialAssignee ? ' selected' : ''}>${escapeHtml(u.name)}${u.active === false ? ' (inactive)' : ''}</option>`).join('')}
          </select>
        </div>` : ''}
        <div class="tt-filter">
          <label for="filter-archived">Archived</label>
          <select class="form-select" id="filter-archived">
            <option value="">Hide archived</option>
            <option value="include"${initialArchived === 'include' ? ' selected' : ''}>Include archived</option>
            <option value="only"${initialArchived === 'only' ? ' selected' : ''}>Archived only</option>
          </select>
        </div>
        <div class="tt-filter-actions">
          <button type="button" class="btn btn-outline-secondary" id="filter-clear"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>Clear</button>
        </div>
      </div>
      <section class="tt-card tt-table-card" aria-labelledby="queue-title">
        <div class="tt-card-head">
          <div>
            <h2 class="tt-card-title" id="queue-title"><i class="bi bi-ticket-perforated" aria-hidden="true"></i>Incident queue</h2>
            <p class="tt-card-subtitle">${isStaff ? 'Agents see incidents assigned to them, routed to their support groups, or requested by them unless they can view all.' : 'Only incidents requested with your email address are shown.'}</p>
          </div>
          ${initialAssignee || initialStatus || initialPriority || initialGroup || initialSearch || initialOpenedBy || initialArchived ? badge('Filtered view', 'info', 'bi-funnel-fill') : ''}
        </div>
        <div class="tt-card-body tt-card-body-flush">
          <table id="tickets-table" aria-label="Incidents"></table>
        </div>
      </section>`,
  });

  const statusEl = shell.app.querySelector('#filter-status');
  const openedByEl = shell.app.querySelector('#filter-opened-by');
  const archivedEl = shell.app.querySelector('#filter-archived');
  const priorityEl = shell.app.querySelector('#filter-priority');
  const groupEl = shell.app.querySelector('#filter-group');
  const assigneeEl = shell.app.querySelector('#filter-assignee');
  const clearBtn = shell.app.querySelector('#filter-clear');

  const activeFilters = () => {
    const filters = {};
    if (statusEl && statusEl.value) filters.status = statusEl.value;
    if (openedByEl && openedByEl.value) filters.openedBy = openedByEl.value;
    if (archivedEl && archivedEl.value) filters.archived = archivedEl.value;
    if (priorityEl && priorityEl.value) filters.priority = priorityEl.value;
    if (groupEl && groupEl.value) filters.groupId = groupEl.value;
    if (assigneeEl && assigneeEl.value) {
      if (assigneeEl.value === 'me') filters.assigneeId = 'me';
      else if (assigneeEl.value === 'unassigned') filters.unassigned = true;
      else filters.assigneeId = assigneeEl.value;
    }
    return filters;
  };

  const columns = [
    {
      field: 'number',
      title: 'Incident',
      sortable: true,
      formatter: (value, row) => {
        const vm = toTicketView(row);
        const href = `#/tickets/${encodeURIComponent(row.id)}`;
        return `<a class="tt-ticket-number" href="${href}">${escapeHtml(vm.number)}</a>${row.archived ? ' <span class="tt-chip ms-1">Archived</span>' : ''}
          <span class="d-block mt-1"><a class="tt-ticket-link" href="${href}">${vm.isMajor ? '<i class="bi bi-exclamation-octagon-fill text-danger me-1" aria-hidden="true"></i>' : ''}${escapeHtml(vm.title)}</a></span>
          <span class="tt-cell-sub">${escapeHtml(vm.requesterName)} · ${escapeHtml(vm.categoryFullLabel)}</span>`;
      },
    },
    {
      field: 'status',
      title: 'Status',
      sortable: true,
      width: 112,
      formatter: (value, row) => statusBadge(toTicketView(row)),
    },
    {
      field: 'priority',
      title: 'Priority',
      sortable: true,
      width: 122,
      formatter: (value, row) => priorityBadge(toTicketView(row)),
    },
  ];

  if (isStaff) {
    columns.push({
      field: 'groupName',
      title: 'Ownership',
      sortable: false,
      width: 150,
      formatter: (value, row) => {
        const vm = toTicketView(row);
        const assets = Array.isArray(vm.assets) ? vm.assets : [];
        const ciLine = assets.length
          ? `<span class="tt-cell-sub" title="${escapeHtml(assets.map((a) => `${a.ciNumber} ${a.name}`).join(', '))}"><i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>${escapeHtml(assets[0].ciNumber)}${assets.length > 1 ? ` +${assets.length - 1}` : ''}</span>`
          : '';
        return `<span class="tt-cell-main">${vm.groupId ? escapeHtml(vm.groupName) : '<span class="text-body-secondary fw-normal">Unrouted</span>'}</span>
          <span class="tt-cell-sub">${vm.assigneeId ? escapeHtml(vm.assigneeName) : '<i class="bi bi-person-dash me-1" aria-hidden="true"></i>Unassigned'}</span>${ciLine}`;
      },
    });
  }

  columns.push(
    {
      field: 'sla',
      title: 'SLA',
      sortable: false,
      formatter: (value, row) => slaCellHtml(toTicketView(row)),
    },
    {
      field: 'updatedAt',
      title: 'Updated',
      sortable: true,
      width: 108,
      formatter: (value, row) => {
        const vm = toTicketView(row);
        return `<span title="${escapeHtml(vm.updatedFull)}">${escapeHtml(vm.updatedLabel)}</span>`;
      },
    },
    {
      field: 'id',
      title: '',
      sortable: false,
      align: 'right',
      width: 64,
      formatter: (value, row) => `<a class="btn btn-sm btn-outline-secondary tt-icon-btn" href="#/tickets/${encodeURIComponent(row.id)}" aria-label="Open incident ${escapeHtml(row.number)}" title="Open incident"><i class="bi bi-arrow-right" aria-hidden="true"></i></a>`,
    },
  );

  initServerTable('#tickets-table', {
    entityLabel: 'incidents',
    tableClass: 'tt-table-wide',
    columns,
    sortName: query.sort && ['number', 'title', 'status', 'priority', 'updatedAt', 'createdAt'].includes(query.sort) ? query.sort : 'updatedAt',
    sortOrder: query.order === 'asc' ? 'asc' : 'desc',
    pageSize: [10, 25, 50].includes(Number(query.limit)) ? Number(query.limit) : 10,
    searchText: initialSearch,
    searchPlaceholder: 'Search incidents…',
    queryParams: activeFilters,
    fetchPage: (params) => dataSource.listTickets(params),
    onError: (error) => {
      if (error && error.status !== 401) {
        window.console.error('Unable to load incidents', error);
      }
    },
  });

  const reload = () => {
    const $table = window.jQuery('#tickets-table');
    if (!$table.data('bootstrap.table')) return;
    const page = $table.bootstrapTable('getOptions').pageNumber;
    if (page > 1) $table.bootstrapTable('selectPage', 1);
    else $table.bootstrapTable('refresh');
  };

  [statusEl, priorityEl, groupEl, assigneeEl, openedByEl, archivedEl].filter(Boolean).forEach((el) => {
    el.addEventListener('change', reload);
  });

  clearBtn.addEventListener('click', () => {
    [statusEl, priorityEl, groupEl, assigneeEl, openedByEl, archivedEl].filter(Boolean).forEach((el) => { el.value = ''; });
    const $table = window.jQuery('#tickets-table');
    if ($table.data('bootstrap.table')) {
      const searchInput = $table.closest('.bootstrap-table').find('.fixed-table-toolbar input').first();
      if (searchInput.length && searchInput.val()) {
        searchInput.val('');
        $table.bootstrapTable('refreshOptions', { searchText: '', pageNumber: 1 });
      } else {
        reload();
      }
    }
  });
}
