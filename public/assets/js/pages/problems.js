import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, relativeTime } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { initServerTable, refreshServerTable } from '../ui/table.js';

const TABS = [
  ['open', 'Open'],
  ['knownErrors', 'Known errors'],
  ['past', 'Past'],
];

function normalizeBucket(value) {
  if (value === 'known_errors' || value === 'knownErrors') return 'knownErrors';
  return TABS.some(([key]) => key === value) ? value : 'open';
}

function normalizePage(data, bucket) {
  const rows = Array.isArray(data?.rows)
    ? data.rows
    : Array.isArray(data?.items)
      ? data.items
      : Array.isArray(data?.[bucket])
        ? data[bucket]
        : [];
  return { total: typeof data?.total === 'number' ? data.total : rows.length, rows };
}

function statusTone(status) {
  if (status === 'known_error') return 'warning';
  if (status === 'resolved' || status === 'closed') return 'success';
  return 'info';
}

export async function renderProblemsPage(navCtx) {
  const canCreate = store.can('app:tiny_tickets:problems.create') || store.can('app:tiny_tickets:problems.manage');
  const shell = renderShell({
    path: '/problems', title: 'Problems', subtitle: 'Problem management, known errors, workarounds and root causes.',
    actionsHtml: canCreate ? '<button type="button" class="btn btn-primary" data-action="new-problem"><i class="bi bi-plus-lg me-1"></i>New problem</button>' : '',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">Loading problems...</div></div>',
  });
  const openedBy = navCtx.query?.openedBy === 'me' ? 'me' : '';
  const openedFilter = openedBy === 'me' ? { openedBy: 'me' } : {};
  let activeTab = normalizeBucket(navCtx.query?.tab || 'open');
  let meta;
  try {
    meta = await dataSource.listProblems({ ...openedFilter, table: '1', bucket: activeTab, limit: 1, offset: 0 });
  } catch (e) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(e, 'Unable to load problems');
    return;
  }
  if (!navCtx.isCurrent()) return;
  const counts = meta.counts || { open: 0, knownErrors: 0, past: 0 };

  const columns = [
    {
      field: 'reference',
      title: 'Problem',
      sortable: true,
      class: 'tt-col-problem',
      formatter: (value, row) => {
        const href = `#/problems/${encodeURIComponent(row.id)}`;
        const assets = Array.isArray(row.assets) ? row.assets : [];
        return `
          <div data-problem-card="${escapeHtml(row.id)}">
            <a class="tt-ticket-number" href="${href}">${escapeHtml(row.reference)}</a>
            <div class="tt-change-card-title mt-2"><a class="tt-ticket-link" href="${href}">${escapeHtml(row.title)}</a></div>
            <div class="tt-change-card-desc">${escapeHtml(row.description || '')}</div>
            ${row.workaround ? `<div class="tt-change-reason"><strong>Workaround:</strong> ${escapeHtml(row.workaround)}</div>` : ''}
            ${assets.length ? `<div class="tt-asset-chip-list mt-2">${assets.map((a) => `<span class="tt-chip">${escapeHtml(a.ciNumber)} &middot; ${escapeHtml(a.name)}</span>`).join('')}</div>` : ''}
          </div>`;
      },
    },
    {
      field: 'status',
      title: 'Status',
      sortable: true,
      class: 'tt-col-status',
      width: 170,
      formatter: (value, row) => `${badge(String(row.status || '').replace(/_/g, ' '), statusTone(row.status), 'bi-life-preserver')}
        <span class="d-block mt-1">${badge(row.priorityLabel, 'secondary', 'bi-flag')}</span>
        ${row.ownerName ? `<span class="tt-cell-sub">Owner: ${escapeHtml(row.ownerName)}</span>` : ''}`,
    },
    {
      field: 'updatedAt',
      title: 'Updated',
      sortable: true,
      class: 'tt-col-updated',
      width: 110,
      formatter: (value, row) => `<span class="tt-cell-sub" title="${escapeHtml(row.updatedAt || '')}">${escapeHtml(relativeTime(row.updatedAt, store.nowMs(), store.timezone()))}</span>`,
    },
    {
      field: 'id',
      title: '',
      sortable: false,
      align: 'right',
      class: 'tt-col-action',
      width: 64,
      formatter: (value, row) => `<a class="btn btn-sm btn-outline-secondary tt-icon-btn" href="#/problems/${encodeURIComponent(row.id)}" aria-label="Open problem ${escapeHtml(row.reference)}" title="Open problem"><i class="bi bi-arrow-right" aria-hidden="true"></i></a>`,
    },
  ];

  const renderTabs = () => TABS.map(([key, label]) => `<button type="button" class="tt-change-tab${activeTab === key ? ' active' : ''}" data-problem-tab="${key}" role="tab" aria-selected="${activeTab === key ? 'true' : 'false'}">${label} <span class="tt-change-tab-count">${escapeHtml(String(counts[key] ?? 0))}</span></button>`).join('');

  shell.contentEl.innerHTML = `<div class="tt-filter-bar" role="search" aria-label="Filter problems">
      <div class="tt-filter">
        <label for="problems-opened-by">Opened by</label>
        <select class="form-select" id="problems-opened-by">
          <option value="">Anyone</option>
          <option value="me"${openedBy === 'me' ? ' selected' : ''}>Opened by me</option>
        </select>
      </div>
    </div>
    <div class="tt-change-tabs" role="tablist" aria-label="Problem views">${renderTabs()}</div>
    <section class="tt-card tt-table-card" aria-label="Problems list">
      <div class="tt-card-body tt-card-body-flush">
        <table id="problems-table" aria-label="Problems"></table>
      </div>
    </section>`;

  initServerTable('#problems-table', {
    entityLabel: 'problems',
    tableClass: 'tt-table-stack',
    columns,
    searchPlaceholder: 'Search problems...',
    queryParams: () => ({ ...openedFilter, bucket: activeTab }),
    rowAttributes: (row) => ({ 'data-problem-row': row.id }),
    fetchPage: (params) => dataSource.listProblems({ ...params, table: '1', bucket: activeTab, ...openedFilter }).then((page) => normalizePage(page, activeTab)),
    onError: (error) => {
      if (error && error.status !== 401) window.console.error('Unable to load problems', error);
    },
  });

  shell.contentEl.addEventListener('click', (e) => {
    const b = e.target.closest('[data-problem-tab]');
    if (!b) return;
    activeTab = normalizeBucket(b.dataset.problemTab);
    shell.contentEl.querySelectorAll('[data-problem-tab]').forEach((button) => {
      const selected = button.dataset.problemTab === activeTab;
      button.classList.toggle('active', selected);
      button.setAttribute('aria-selected', selected ? 'true' : 'false');
    });
    const q = new URLSearchParams();
    if (activeTab !== 'open') q.set('tab', activeTab);
    if (openedBy === 'me') q.set('openedBy', 'me');
    const nextHash = `#/problems${q.toString() ? '?' + q.toString() : ''}`;
    if (window.location.hash !== nextHash) window.history.replaceState(null, '', nextHash);
    refreshServerTable('#problems-table', { resetPage: true });
  });
  shell.contentEl.addEventListener('change', (e) => {
    if (e.target.id !== 'problems-opened-by') return;
    const q = new URLSearchParams();
    if (activeTab !== 'open') q.set('tab', activeTab);
    if (e.target.value === 'me') q.set('openedBy', 'me');
    window.location.hash = `#/problems${q.toString() ? '?' + q.toString() : ''}`;
  });
  shell.app.addEventListener('click', async (e) => {
    if (!e.target.closest('[data-action="new-problem"]')) return;
    try {
      const created = await openFormModal({ title: 'New problem', formName: 'problem', values: { category: 'other', priority: 'medium', assetIds: [] }, submitLabel: 'Create problem', onSubmit: (v) => dataSource.createProblem(v) });
      if (created) { toast(`${created.reference} created.`, { type: 'success', title: 'Problem created' }); window.location.hash = `#/problems/${encodeURIComponent(created.id)}`; }
    } catch (err) { toast(err.message || 'Unable to create problem.', { type: 'danger', title: 'Create failed' }); }
  });
}
