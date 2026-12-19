/**
 * Releases & deployment management list. Change roles see releases in their
 * scoped CI/queue perimeter, create planned releases and open detail pages for
 * go/no-go checks, deployment start, outcome/rollback and linked PIRs/actions.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, relativeTime } from '../core/dom.js';
import { toReleaseView } from '../transformers/view-models.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { openReleaseEditor } from '../ui/release-editor.js';
import { initServerTable, refreshServerTable } from '../ui/table.js';

function normalizePage(data) {
  const rows = Array.isArray(data?.rows) ? data.rows : Array.isArray(data?.items) ? data.items : [];
  return { total: typeof data?.total === 'number' ? data.total : rows.length, rows };
}

function statCard(tone, iconName, label, value, hint) {
  return `
    <div class="col-6 col-xl-3">
      <div class="tt-card tt-stat-card tt-stat-${tone}">
        <div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(label)}</span><span class="tt-stat-icon"><i class="bi ${iconName}" aria-hidden="true"></i></span></div>
        <div class="tt-stat-value">${escapeHtml(String(value))}</div>
        <div class="tt-stat-hint">${escapeHtml(hint)}</div>
      </div>
    </div>`;
}

export async function renderReleasesPage(navCtx) {
  const canManage = store.can('app:tiny_tickets:changes.manage');
  const shell = renderShell({
    path: '/releases',
    title: 'Releases',
    subtitle: 'Group approved changes into releases, plan UTC deployment windows, run go/no-go checks and record deployment outcomes and rollbacks.',
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/change-calendar"><i class="bi bi-calendar3 me-1" aria-hidden="true"></i>Calendar</a> ${canManage ? '<button type="button" class="btn btn-primary" data-action="new-release"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New release</button>' : ''}`,
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading releases...</div></div>',
  });

  let activeTab = ['all', 'active', 'past'].includes(navCtx.query?.tab) ? navCtx.query.tab : 'all';
  let meta;
  try {
    meta = await dataSource.listReleases({ table: '1', tab: activeTab, limit: 1, offset: 0 });
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load releases');
    return;
  }
  if (!navCtx.isCurrent()) return;

  const counts = meta.counts || {};
  const columns = [
    {
      field: 'reference',
      title: 'Release',
      sortable: true,
      class: 'tt-col-release',
      formatter: (value, row) => {
        const vm = toReleaseView(row);
        const href = `#/releases/${encodeURIComponent(vm.id)}`;
        return `
          <div>
            <div class="d-flex flex-wrap align-items-center gap-2">
              <a class="tt-ticket-number" href="${href}">${escapeHtml(vm.reference)}</a>
              ${badge(vm.statusLabel, vm.statusColor, vm.statusIcon)}
              ${vm.version ? badge(`v${vm.version}`, 'secondary', 'bi-tag') : ''}
              ${vm.hasFreezeConflict ? badge(`${vm.freezeCount} freeze conflict${vm.freezeCount === 1 ? '' : 's'}`, 'danger', 'bi-snow') : ''}
              ${vm.hasCollisions ? badge(`${vm.collisionCount} collision${vm.collisionCount === 1 ? '' : 's'}`, 'danger', 'bi-exclamation-octagon-fill') : ''}
              ${vm.outcomeLabel ? badge(vm.outcomeLabel, vm.status === 'deployed' ? 'success' : 'danger', vm.status === 'deployed' ? 'bi-check2-circle' : 'bi-arrow-counterclockwise') : ''}
            </div>
            <div class="tt-change-card-title mt-2"><a class="tt-ticket-link" href="${href}">${escapeHtml(vm.name)}</a></div>
            <div class="tt-change-card-desc">${escapeHtml(vm.description || '')}</div>
          </div>`;
      },
    },
    {
      field: 'plannedStart',
      title: 'Window',
      sortable: true,
      class: 'tt-col-schedule',
      formatter: (value, row) => {
        const vm = toReleaseView(row);
        return `<div class="tt-change-meta flex-column align-items-start gap-1">
          <span><i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(vm.windowLabel)} <span class="text-body-secondary">(UTC)</span></span>
          <span><i class="bi bi-person" aria-hidden="true"></i>${escapeHtml(vm.ownerName || 'Unassigned owner')}</span>
          <span><i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(vm.supportGroupName || 'No support group')}</span>
          <span><i class="bi bi-diagram-2" aria-hidden="true"></i>${escapeHtml(String(vm.changeCount || 0))} change${(vm.changeCount || 0) === 1 ? '' : 's'}</span>
          <span><i class="bi bi-clipboard-check" aria-hidden="true"></i>${escapeHtml(String(vm.goNoGoCompleted || 0))}/${escapeHtml(String(vm.goNoGoTotal || 0))} go/no-go</span>
        </div>`;
      },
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
      width: 132,
      formatter: (value, row) => {
        const href = `#/releases/${encodeURIComponent(row.id)}`;
        const edit = canManage && ['planned', 'ready'].includes(row.status)
          ? `<button type="button" class="btn btn-sm btn-outline-secondary me-1" data-release-edit="${escapeHtml(row.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit</button>`
          : '';
        return `${edit}<a class="btn btn-sm btn-outline-primary tt-icon-btn" href="${href}" aria-label="Open release ${escapeHtml(row.reference)}" title="Open release"><i class="bi bi-arrow-right" aria-hidden="true"></i></a>`;
      },
    },
  ];

  shell.contentEl.innerHTML = `
    <div class="row g-3 mb-4">
      ${statCard('primary', 'bi-rocket-takeoff', 'Active releases', counts.active ?? ((counts.planned || 0) + (counts.ready || 0) + (counts.deploying || 0)), `${counts.planned || 0} planned / ${counts.ready || 0} ready / ${counts.deploying || 0} deploying`)}
      ${statCard('success', 'bi-check2-circle', 'Deployed', counts.deployed || 0, 'Completed deployment outcomes')}
      ${statCard((counts.rolledBack || 0) > 0 ? 'danger' : 'warning', 'bi-arrow-counterclockwise', 'Rolled back / failed', counts.rolledBack || 0, `${counts.failed || 0} failed outcome${(counts.failed || 0) === 1 ? '' : 's'}`)}
      ${statCard('secondary', 'bi-slash-circle', 'Cancelled', counts.cancelled || 0, 'Planned or ready releases cancelled')}
    </div>
    <div class="tt-change-tabs" role="tablist" aria-label="Release filters">
      ${[['all', 'All', 'bi-collection'], ['active', 'Active', 'bi-rocket-takeoff'], ['past', 'Past', 'bi-clock-history']].map(([key, label, icon]) => `<button type="button" class="tt-change-tab${activeTab === key ? ' active' : ''}" data-release-tab="${key}" role="tab" aria-selected="${activeTab === key ? 'true' : 'false'}"><i class="bi ${icon}" aria-hidden="true"></i>${label} <span class="tt-change-tab-count">${key === 'all' ? (counts.total || 0) : key === 'active' ? ((counts.planned || 0) + (counts.ready || 0) + (counts.deploying || 0)) : ((counts.deployed || 0) + (counts.rolledBack || 0) + (counts.cancelled || 0))}</span></button>`).join('')}
    </div>
    <section class="tt-card tt-table-card" aria-label="Releases list">
      <div class="tt-card-body tt-card-body-flush">
        <table id="releases-table" aria-label="Releases"></table>
      </div>
    </section>`;

  initServerTable('#releases-table', {
    entityLabel: 'releases',
    tableClass: 'tt-table-stack',
    columns,
    searchPlaceholder: 'Search releases...',
    rowAttributes: (row) => ({ 'data-release-card': row.id }),
    queryParams: () => ({ tab: activeTab }),
    fetchPage: (params) => dataSource.listReleases({ ...params, table: '1', tab: activeTab }).then(normalizePage),
    onError: (error) => {
      if (error && error.status !== 401) window.console.error('Unable to load releases', error);
    },
  });

  shell.contentEl.addEventListener('click', async (event) => {
    const tab = event.target.closest('[data-release-tab]');
    if (tab) {
      activeTab = tab.dataset.releaseTab;
      shell.contentEl.querySelectorAll('[data-release-tab]').forEach((button) => {
        const selected = button.dataset.releaseTab === activeTab;
        button.classList.toggle('active', selected);
        button.setAttribute('aria-selected', selected ? 'true' : 'false');
      });
      refreshServerTable('#releases-table', { resetPage: true });
      return;
    }
    const editButton = event.target.closest('[data-release-edit]');
    if (editButton) {
      event.preventDefault();
      try {
        const release = await dataSource.getRelease(editButton.dataset.releaseEdit);
        const saved = await openReleaseEditor(release);
        if (saved) {
          toast(`Release "${saved.name}" saved.`, { type: 'success', title: 'Release saved' });
          await renderReleasesPage(navCtx);
        }
      } catch (error) {
        toast(error.message || 'Unable to save the release.', { type: 'danger', title: 'Save failed' });
      }
    }
  });

  shell.actionsEl?.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action="new-release"]');
    if (!button) return;
    try {
      const created = await openReleaseEditor(null);
      if (created) {
        toast(`${created.reference} created as planned.`, { type: 'success', title: 'Release created' });
        window.location.hash = `#/releases/${encodeURIComponent(created.id)}`;
      }
    } catch (error) {
      toast(error.message || 'Unable to create the release.', { type: 'danger', title: 'Create failed' });
    }
  });
}
