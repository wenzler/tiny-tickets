import { tinyTicketsDataSource as dataSource } from './data.js';
import { normalizePagedRows } from '../../ui/data-shapes.js';
import { store } from '../../core/store.js';
import { canOperation } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { openFormModal } from '../../ui/modal.js';
import { escapeHtml, badge, toast, relativeTime } from '../../core/dom.js';
import { pageErrorHtml } from '../../ui/page-error.js';
import { initServerTable, refreshServerTable } from '../../ui/table.js';
import { renderDecoration } from '../../ui/decoration.js';
import { renderFilterBar, renderChip } from '../../ui/components.js';
import { problemStatusBadge } from '../../ui/decorators/problems.js';
import { metaLabel, metaColor } from '../../ui/meta.js';
import { t } from '../../i18n/messages.js';

const TABS = [
  ['open', 'pages.problems.tabOpen'],
  ['knownErrors', 'pages.problems.tabKnownErrors'],
  ['past', 'pages.problems.tabPast'],
];

function normalizeBucket(value) {
  if (value === 'known_errors' || value === 'knownErrors') return 'knownErrors';
  return TABS.some(([key]) => key === value) ? value : 'open';
}

export async function renderProblemsPage(navCtx) {
  const canCreate = canOperation('problem', 'create', null, { capabilityFallback: ['app:tiny_tickets:problems.create', 'app:tiny_tickets:problems.manage'] });
  const shell = renderShell({
    path: '/problems', title: t('pages.problems.title'), subtitle: t('pages.problems.subtitle'),
    actionsHtml: canCreate ? `<button type="button" class="btn btn-primary" data-action="new-problem"><i class="bi bi-plus-lg me-1"></i>${escapeHtml(t('pages.problems.newProblem'))}</button>` : '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.problems.loading'))}</div></div>`,
  });
  const openedBy = navCtx.query?.openedBy === 'me' ? 'me' : '';
  const openedFilter = openedBy === 'me' ? { openedBy: 'me' } : {};
  let activeTab = normalizeBucket(navCtx.query?.tab || 'open');
  let meta;
  try {
    meta = await dataSource.listProblems({ ...openedFilter, table: '1', bucket: activeTab, limit: 1, offset: 0 });
  } catch (e) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(e, t('pages.problems.unableLoad'));
    return;
  }
  if (!navCtx.isCurrent()) return;
  const counts = meta.counts || { open: 0, knownErrors: 0, past: 0 };

  const columns = [
    {
      field: 'reference',
      title: t('pages.problems.colProblem'),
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
            ${row.workaround ? `<div class="tt-change-reason"><strong>${escapeHtml(t('pages.problems.workaround'))}</strong> ${escapeHtml(row.workaround)}</div>` : ''}
            ${assets.length ? `<div class="tt-asset-chip-list mt-2">${assets.map((a) => `${renderChip({ contentHtml: `${escapeHtml(a.ciNumber)} - ${escapeHtml(a.name)}` })}`).join('')}</div>` : ''}
          </div>`;
      },
    },
    {
      field: 'status',
      title: t('pages.problems.colStatus'),
      sortable: true,
      class: 'tt-col-status',
      width: 170,
      formatter: (value, row) => `${renderDecoration(problemStatusBadge(row))}
        <span class="d-block mt-1">${badge(metaLabel('priorities', row.priority, row.priority || '-'), metaColor('priorities', row.priority, 'secondary'), 'bi-flag')}</span>
        ${row.ownerName ? `<span class="tt-cell-sub">${escapeHtml(t('pages.problems.owner', { name: row.ownerName }))}</span>` : ''}`,
    },
    {
      field: 'updatedAt',
      title: t('pages.problems.colUpdated'),
      sortable: true,
      class: 'tt-col-updated',
      width: 110,
      formatter: (value, row) => `<span class="tt-cell-sub" title="${escapeHtml(row.updatedAt || '')}">${escapeHtml(relativeTime(row.updatedAt, store.nowMs(), store.timezone()))}</span>`,
    },
  ];

  const renderTabs = () => TABS.map(([key, label]) => `<button type="button" class="tt-change-tab${activeTab === key ? ' active' : ''}" data-problem-tab="${key}" role="tab" aria-selected="${activeTab === key ? 'true' : 'false'}">${escapeHtml(t(label))} <span class="tt-change-tab-count">${escapeHtml(String(counts[key] ?? 0))}</span></button>`).join('');

  shell.contentEl.innerHTML = `${renderFilterBar({
      ariaLabel: t('pages.problems.filterAria'),
      filtersHtml: `<div class="tt-filter">
        <label for="problems-opened-by">${escapeHtml(t('pages.problems.openedBy'))}</label>
        <select class="form-select" id="problems-opened-by">
          <option value="">${escapeHtml(t('pages.problems.anyone'))}</option>
          <option value="me"${openedBy === 'me' ? ' selected' : ''}>${escapeHtml(t('pages.problems.openedByMe'))}</option>
        </select>
      </div>`,
    })}
    <div class="tt-change-tabs" role="tablist" aria-label="${escapeHtml(t('pages.problems.viewsAria'))}">${renderTabs()}</div>
    <section class="tt-card tt-table-card" aria-label="${escapeHtml(t('pages.problems.listAria'))}">
      <div class="tt-card-body tt-card-body-flush">
        <table id="problems-table" aria-label="${escapeHtml(t('pages.problems.listAria'))}"></table>
      </div>
    </section>`;

  initServerTable('#problems-table', {
    entityLabel: t('pages.problems.entity'),
    tableClass: 'tt-table-stack',
    columns,
    searchPlaceholder: t('pages.problems.searchPlaceholder'),
    queryParams: () => ({ ...openedFilter, bucket: activeTab }),
    rowAttributes: (row) => ({ 'data-problem-row': row.id }),
    rowHref: (row) => `#/problems/${encodeURIComponent(row.id)}`,
    fetchPage: (params) => dataSource.listProblems({ ...params, table: '1', bucket: activeTab, ...openedFilter }).then((page) => normalizePagedRows(page, activeTab)),
    onError: (error) => {
      if (error && error.status !== 401) window.console.error(t('pages.problems.unableLoad'), error);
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
      const created = await openFormModal({ title: t('pages.problems.newProblem'), formName: 'problem', values: { category: 'other', priority: 'medium', assetIds: [] }, submitLabel: t('pages.problems.createSubmit'), onSubmit: (v) => dataSource.createProblem(v) });
      if (created) { toast(t('pages.problems.createdToast', { reference: created.reference }), { type: 'success', title: t('pages.problems.createdTitle') }); window.location.hash = `#/problems/${encodeURIComponent(created.id)}`; }
    } catch (err) { toast(err.message || t('pages.problems.createFailedMessage'), { type: 'danger', title: t('pages.problems.createFailedTitle') }); }
  });
}
