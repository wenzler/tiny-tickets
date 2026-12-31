/**
 * Incident queue: filter bar + server-side bootstrap-table. All requests go
 * through dataSource.listTickets so pagination, search, sorting and filters
 * are handled by the backend repository abstraction.
 */
import { serviceDeskDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { hasCapability } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { initServerTable } from '../table.js';
import { renderFilterBar, renderChip, renderCardHead } from '../components.js';
import { escapeHtml, badge } from '../../core/dom.js';
import { metaLabel } from '../meta.js';
import { toTicketView } from '../../transformers/view-models.js';
import { slaCellHtml } from '../ticket-widgets.js';
import { t } from '../../i18n/messages.js';

export async function renderTicketsPage(navCtx) {
  const path = '/tickets';
  const isStaff = hasCapability('app:tiny_tickets:tickets.viewAll') || hasCapability('app:tiny_tickets:tickets.viewGroup') || hasCapability('app:tiny_tickets:tickets.update');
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
  const initialFrom = /^\d{4}-\d{2}-\d{2}$/.test(String(query.from || '')) ? String(query.from) : '';
  const initialTo = /^\d{4}-\d{2}-\d{2}$/.test(String(query.to || '')) ? String(query.to) : '';

  const shell = renderShell({
    path,
    title: isStaff ? t('pages.tickets.titleStaff') : t('pages.tickets.titleMine'),
    subtitle: isStaff ? t('pages.tickets.subtitleStaff') : t('pages.tickets.subtitleMine'),
    actionsHtml: hasCapability('app:tiny_tickets:tickets.create')
      ? `<a class="btn btn-primary" href="#/tickets/new"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.tickets.newIncident'))}</a>`
      : '',
    contentHtml: `
      ${renderFilterBar({
        ariaLabel: t('pages.tickets.filterAria'),
        filtersHtml: `
        <div class="tt-filter">
          <label for="filter-status">${escapeHtml(t('pages.tickets.status'))}</label>
          <select class="form-select" id="filter-status">
            <option value="">${escapeHtml(t('pages.tickets.allStatuses'))}</option>
            ${statuses.map((s) => `<option value="${escapeHtml(s.id)}"${s.id === initialStatus ? ' selected' : ''}>${escapeHtml(metaLabel('statuses', s.id, s.label))}</option>`).join('')}
          </select>
        </div>
        ${isStaff ? `
        <div class="tt-filter">
          <label for="filter-opened-by">${escapeHtml(t('pages.tickets.openedBy'))}</label>
          <select class="form-select" id="filter-opened-by">
            <option value="">${escapeHtml(t('pages.tickets.anyone'))}</option>
            <option value="me"${initialOpenedBy === 'me' ? ' selected' : ''}>${escapeHtml(t('pages.tickets.openedByMe'))}</option>
          </select>
        </div>
        <div class="tt-filter">
          <label for="filter-priority">${escapeHtml(t('pages.tickets.priority'))}</label>
          <select class="form-select" id="filter-priority">
            <option value="">${escapeHtml(t('pages.tickets.allPriorities'))}</option>
            ${priorities.map((p) => `<option value="${escapeHtml(p.id)}"${p.id === initialPriority ? ' selected' : ''}>${escapeHtml(metaLabel('priorities', p.id, p.label))}</option>`).join('')}
          </select>
        </div>` : ''}
        ${isStaff && groups.length ? `
        <div class="tt-filter">
          <label for="filter-group">${escapeHtml(t('pages.tickets.supportGroup'))}</label>
          <select class="form-select" id="filter-group">
            <option value="">${escapeHtml(t('pages.tickets.allGroups'))}</option>
            ${groups.map((g) => `<option value="${escapeHtml(g.id)}"${g.id === initialGroup ? ' selected' : ''}>${escapeHtml(g.name)}${g.active === false ? ' (inactive)' : ''}</option>`).join('')}
          </select>
        </div>` : ''}
        ${isStaff ? `
        <div class="tt-filter">
          <label for="filter-assignee">${escapeHtml(t('pages.tickets.assignee'))}</label>
          <select class="form-select" id="filter-assignee">
            <option value="">${escapeHtml(t('pages.tickets.allAssignees'))}</option>
            <option value="me"${initialAssignee === 'me' ? ' selected' : ''}>${escapeHtml(t('pages.tickets.assignedToMe'))}</option>
            <option value="unassigned"${initialAssignee === 'unassigned' ? ' selected' : ''}>${escapeHtml(t('pages.tickets.unassigned'))}</option>
            ${assignable.map((u) => `<option value="${escapeHtml(u.id)}"${u.id === initialAssignee ? ' selected' : ''}>${escapeHtml(u.name)}${u.active === false ? ' (inactive)' : ''}</option>`).join('')}
          </select>
        </div>` : ''}
        <div class="tt-filter">
          <label for="filter-archived">${escapeHtml(t('pages.tickets.archived'))}</label>
          <select class="form-select" id="filter-archived">
            <option value="">${escapeHtml(t('pages.tickets.hideArchived'))}</option>
            <option value="include"${initialArchived === 'include' ? ' selected' : ''}>${escapeHtml(t('pages.tickets.includeArchived'))}</option>
            <option value="only"${initialArchived === 'only' ? ' selected' : ''}>${escapeHtml(t('pages.tickets.archivedOnly'))}</option>
          </select>
        </div>
        <div class="tt-filter">
          <label for="filter-from">${escapeHtml(t('pages.tickets.fromDate'))}</label>
          <input class="form-control" id="filter-from" type="date" value="${escapeHtml(initialFrom)}">
        </div>
        <div class="tt-filter">
          <label for="filter-to">${escapeHtml(t('pages.tickets.toDate'))}</label>
          <input class="form-control" id="filter-to" type="date" value="${escapeHtml(initialTo)}">
        </div>`,
        actionsHtml: `<button type="button" class="btn btn-outline-secondary" id="filter-clear"><i class="bi bi-x-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.tickets.clear'))}</button>`,
      })}
      <section class="tt-card tt-table-card" aria-labelledby="queue-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-ticket-perforated" aria-hidden="true"></i>${escapeHtml(t('pages.tickets.queueTitle'))}`, subtitleHtml: escapeHtml(isStaff ? t('pages.tickets.queueSubtitleStaff') : t('pages.tickets.queueSubtitleMine')), actionsHtml: `${initialAssignee || initialStatus || initialPriority || initialGroup || initialSearch || initialOpenedBy || initialArchived || initialFrom || initialTo ? badge(t('pages.tickets.filteredView'), 'info', 'bi-funnel-fill') : ''}`, headingId: "queue-title" })}
        <div class="tt-card-body tt-card-body-flush">
          <table id="tickets-table" aria-label="${escapeHtml(t('pages.tickets.tableAria'))}"></table>
        </div>
      </section>`,
  });

  const statusEl = shell.app.querySelector('#filter-status');
  const openedByEl = shell.app.querySelector('#filter-opened-by');
  const archivedEl = shell.app.querySelector('#filter-archived');
  const fromEl = shell.app.querySelector('#filter-from');
  const toEl = shell.app.querySelector('#filter-to');
  const priorityEl = shell.app.querySelector('#filter-priority');
  const groupEl = shell.app.querySelector('#filter-group');
  const assigneeEl = shell.app.querySelector('#filter-assignee');
  const clearBtn = shell.app.querySelector('#filter-clear');

  const activeFilters = () => {
    const filters = {};
    if (statusEl && statusEl.value) filters.status = statusEl.value;
    if (openedByEl && openedByEl.value) filters.openedBy = openedByEl.value;
    if (archivedEl && archivedEl.value) filters.archived = archivedEl.value;
    if (fromEl && fromEl.value) filters.from = fromEl.value;
    if (toEl && toEl.value) filters.to = toEl.value;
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
      title: t('pages.tickets.colIncident'),
      sortable: true,
      formatter: (value, row) => {
        const vm = toTicketView(row);
        const href = `#/tickets/${encodeURIComponent(row.id)}`;
        return `<a class="tt-ticket-number" href="${href}">${escapeHtml(vm.number)}</a>${row.archived ? ` ${renderChip({ className: "ms-1", contentHtml: t('pages.tickets.archivedBadge') })}` : ''}
          <span class="d-block mt-1"><a class="tt-ticket-link" href="${href}">${vm.isMajor ? '<i class="bi bi-exclamation-octagon-fill text-danger me-1" aria-hidden="true"></i>' : ''}${escapeHtml(vm.title)}</a></span>
          <span class="tt-cell-sub">${escapeHtml(vm.requesterName)} - ${escapeHtml(vm.categoryFullLabel)}</span>`;
      },
    },
    {
      field: 'status',
      title: t('pages.tickets.status'),
      sortable: true,
      width: 112,
      cell: { renderer: 'incident.status' },
    },
    {
      field: 'priority',
      title: t('pages.tickets.priority'),
      sortable: true,
      width: 122,
      cell: { renderer: 'incident.priority' },
    },
  ];

  if (isStaff) {
    columns.push({
      field: 'groupName',
      title: t('pages.tickets.colOwnership'),
      sortable: false,
      width: 150,
      formatter: (value, row) => {
        const vm = toTicketView(row);
        const assets = Array.isArray(vm.assets) ? vm.assets : [];
        const ciLine = assets.length
          ? `<span class="tt-cell-sub" title="${escapeHtml(assets.map((a) => `${a.ciNumber} ${a.name}`).join(', '))}"><i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>${escapeHtml(assets[0].ciNumber)}${assets.length > 1 ? ` +${assets.length - 1}` : ''}</span>`
          : '';
        return `<span class="tt-cell-main">${vm.groupId ? escapeHtml(vm.groupName) : `<span class="text-body-secondary fw-normal">${escapeHtml(t('pages.tickets.unrouted'))}</span>`}</span>
          <span class="tt-cell-sub">${vm.assigneeId ? escapeHtml(vm.assigneeName) : `<i class="bi bi-person-dash me-1" aria-hidden="true"></i>${escapeHtml(t('pages.tickets.unassigned'))}`}</span>${ciLine}`;
      },
    });
  }

  columns.push(
    {
      field: 'sla',
      title: t('pages.tickets.colSla'),
      sortable: false,
      formatter: (value, row) => slaCellHtml(toTicketView(row)),
    },
    {
      field: 'updatedAt',
      title: t('pages.tickets.colUpdated'),
      sortable: true,
      width: 108,
      formatter: (value, row) => {
        const vm = toTicketView(row);
        return `<span title="${escapeHtml(vm.updatedFull)}">${escapeHtml(vm.updatedLabel)}</span>`;
      },
    },
  );

  initServerTable('#tickets-table', {
    entityLabel: t('pages.tickets.entity'),
    tableClass: 'tt-table-wide',
    columns,
    sortName: query.sort && ['number', 'title', 'status', 'priority', 'updatedAt', 'createdAt'].includes(query.sort) ? query.sort : 'updatedAt',
    sortOrder: query.order === 'asc' ? 'asc' : 'desc',
    pageSize: [10, 25, 50].includes(Number(query.limit)) ? Number(query.limit) : 10,
    searchText: initialSearch,
    searchPlaceholder: t('pages.tickets.searchPlaceholder'),
    rowHref: (row) => `#/tickets/${encodeURIComponent(row.id)}`,
    queryParams: activeFilters,
    fetchPage: (params) => dataSource.listTickets(params),
    onError: (error) => {
      if (error && error.status !== 401) {
        window.console.error(t('pages.tickets.unableLoad'), error);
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

  [statusEl, priorityEl, groupEl, assigneeEl, openedByEl, archivedEl, fromEl, toEl].filter(Boolean).forEach((el) => {
    el.addEventListener('change', reload);
  });

  clearBtn.addEventListener('click', () => {
    [statusEl, priorityEl, groupEl, assigneeEl, openedByEl, archivedEl, fromEl, toEl].filter(Boolean).forEach((el) => { el.value = ''; });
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
