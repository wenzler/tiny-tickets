/**
 * Change overview: current, upcoming and past changes.
 *
 * Change roles (app:tiny_tickets:changes.viewAll) get the full overview and can create changes.
 * Everyone else gets a basic read-only overview limited to approved / past
 * changes affecting configuration items they own.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, relativeTime } from '../core/dom.js';
import { toChangeView } from '../transformers/view-models.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { initServerTable, refreshServerTable } from '../ui/table.js';

const TAB_META = {
  current: { label: 'Current', icon: 'bi-lightning-charge-fill' },
  upcoming: { label: 'Upcoming', icon: 'bi-calendar2-range' },
  past: { label: 'Past', icon: 'bi-clock-history' },
};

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

function statCard(tone, iconName, label, value, hint) {
  return `
    <div class="col-6 col-xl-3">
      <div class="tt-card tt-stat-card tt-stat-${tone}">
        <div class="tt-stat-top">
          <span class="tt-stat-label">${escapeHtml(label)}</span>
          <span class="tt-stat-icon"><i class="bi ${iconName}" aria-hidden="true"></i></span>
        </div>
        <div class="tt-stat-value">${escapeHtml(String(value))}</div>
        <div class="tt-stat-hint">${escapeHtml(hint)}</div>
      </div>
    </div>`;
}

function changeColumns(scope) {
  const full = scope === 'full';
  return [
    {
      field: 'reference',
      title: 'Change',
      sortable: true,
      class: 'tt-col-change',
      formatter: (value, row) => {
        const vm = toChangeView(row);
        const href = `#/changes/${encodeURIComponent(vm.id)}`;
        const assets = Array.isArray(vm.assets) ? vm.assets : [];
        const collisionBadge = full && vm.hasCollisions
          ? badge(`${vm.collisionCount} collision${vm.collisionCount === 1 ? '' : 's'}`, 'danger', 'bi-exclamation-octagon-fill')
          : '';
        const freezeBadge = full && vm.hasFreezeConflict
          ? badge(`${vm.freezeCount} freeze conflict${vm.freezeCount === 1 ? '' : 's'}`, 'danger', 'bi-snow')
          : '';
        return `
          <div data-change-card="${escapeHtml(vm.id)}">
            <div class="d-flex flex-wrap align-items-center gap-2">
              <a class="tt-ticket-number" href="${href}">${escapeHtml(vm.reference)}</a>
              ${badge(vm.typeLabel, vm.typeColor, vm.typeIcon)}
              ${badge(vm.statusLabel, vm.statusColor, vm.statusIcon)}
              ${full ? badge(`Risk: ${vm.riskLabel}`, vm.riskColor, vm.riskIcon) : ''}
              ${collisionBadge}
              ${freezeBadge}
            </div>
            <div class="tt-change-card-title mt-2"><a class="tt-ticket-link" href="${href}">${escapeHtml(vm.title)}</a></div>
            <div class="tt-change-card-desc">${escapeHtml(vm.description || '')}</div>
            ${assets.length ? `<div class="tt-asset-chip-list mt-2">${assets.map((asset) => `<span class="tt-chip"><i class="bi ${escapeHtml(asset.typeIcon || 'bi-hdd-stack')}" aria-hidden="true"></i>${escapeHtml(asset.ciNumber)} &middot; ${escapeHtml(asset.name)}</span>`).join('')}</div>` : ''}
            ${!full ? `<div class="tt-change-reason"><strong>Reason:</strong> ${escapeHtml(vm.reason || '-')}</div>` : ''}
          </div>`;
      },
    },
    {
      field: 'plannedStart',
      title: 'Schedule',
      sortable: true,
      class: 'tt-col-schedule',
      formatter: (value, row) => {
        const vm = toChangeView(row);
        return `<div class="tt-change-meta flex-column align-items-start gap-1">
          <span><i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(vm.windowLabel)}</span>
          ${full ? `<span><i class="bi bi-person" aria-hidden="true"></i>${escapeHtml(vm.createdByName || 'Unknown creator')}</span>` : ''}
          <span><i class="bi bi-speedometer2" aria-hidden="true"></i>Impact: ${escapeHtml(vm.impactShortLabel || '-')}</span>
        </div>`;
      },
    },
    {
      field: 'updatedAt',
      title: 'Updated',
      sortable: true,
      class: 'tt-col-updated',
      formatter: (value, row) => {
        const label = relativeTime(row.updatedAt, store.nowMs(), store.timezone());
        return `<span class="tt-cell-sub" title="${escapeHtml(row.updatedAt || '')}">${escapeHtml(label)}</span>`;
      },
    },
    {
      field: 'id',
      title: '',
      sortable: false,
      align: 'right',
      class: 'tt-col-action',
      width: 64,
      formatter: (value, row) => `<a class="btn btn-sm btn-outline-secondary tt-icon-btn" href="#/changes/${encodeURIComponent(row.id)}" aria-label="Open change ${escapeHtml(row.reference)}" title="Open change"><i class="bi bi-arrow-right" aria-hidden="true"></i></a>`,
    },
  ];
}

export async function renderChangesPage(navCtx) {
  const full = store.can('app:tiny_tickets:changes.viewAll');
  const shell = renderShell({
    path: '/changes',
    title: full ? 'Changes' : 'My CI changes',
    subtitle: full
      ? 'Current implementations, upcoming schedule and past outcomes - with approval and collision handling.'
      : 'Basic information about approved and past changes affecting the configuration items you own.',
    actionsHtml: full
      ? `${store.can('app:tiny_tickets:changes.manage') ? '<a class="btn btn-outline-secondary" href="#/change-templates"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>Templates</a> ' : ''}<a class="btn btn-outline-secondary" href="#/change-calendar"><i class="bi bi-calendar3 me-1" aria-hidden="true"></i>Calendar</a> <a class="btn btn-outline-secondary" href="#/releases"><i class="bi bi-rocket-takeoff me-1" aria-hidden="true"></i>Releases</a> ${store.can('app:tiny_tickets:changes.manage') ? '<a class="btn btn-primary" href="#/changes/new"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New change</a>' : ''}`
      : '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading changes...</div></div>`,
  });

  const openedBy = navCtx.query?.openedBy === 'me' ? 'me' : '';
  const openedFilter = openedBy === 'me' ? { openedBy: 'me' } : {};
  let meta;
  try {
    meta = await dataSource.listChanges({ ...openedFilter, table: '1', bucket: 'current', limit: 1, offset: 0 });
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load changes');
    return;
  }
  if (!navCtx.isCurrent()) return;

  const scope = meta.scope || (full ? 'full' : 'basic');
  const counts = meta.counts || { current: 0, upcoming: 0, past: 0 };

  // Header may need the owner links once we know the scope from the server.
  if (scope === 'basic') {
    const actions = [];
    if ((meta.ownedCiCount || 0) > 0 && !store.can('app:tiny_tickets:assets.view')) {
      actions.push('<a class="btn btn-outline-secondary" href="#/my-cis"><i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>My CIs</a>');
    }
    shell.setHeader({ actionsHtml: actions.join('') });
  }

  if (scope === 'basic' && (meta.ownedCiCount || 0) === 0) {
    shell.contentEl.innerHTML = `
      <div class="tt-card">
        <div class="tt-card-body tt-error-page">
          <span class="tt-stat-icon mx-auto mb-3" style="--stat-color:#4f8cff;width:56px;height:56px;font-size:1.5rem;"><i class="bi bi-hdd-stack" aria-hidden="true"></i></span>
          <h2 class="h5 fw-bold mb-2">You do not own any configuration items yet</h2>
          <p class="text-body-secondary mb-0">CI owners receive basic information here about approved and past changes that affect their services, software or servers. Ask an asset manager to record you as the owner of a CI.</p>
        </div>
      </div>`;
    return;
  }

  const collisionCount = scope === 'full' ? (meta.collisionCount || 0) : 0;
  let activeTab = counts.current > 0 ? 'current' : counts.upcoming > 0 ? 'upcoming' : counts.past > 0 ? 'past' : 'upcoming';
  if (!TAB_META[activeTab]) activeTab = 'upcoming';

  const statsHtml = scope === 'full'
    ? `<div class="row g-3 mb-4">
        ${statCard('warning', 'bi-lightning-charge', 'Current', counts.current || 0, 'Being implemented now')}
        ${statCard('primary', 'bi-calendar2-range', 'Upcoming', counts.upcoming || 0, 'Draft, submitted or approved')}
        ${statCard('success', 'bi-clock-history', 'Past', counts.past || 0, 'Completed, failed, rejected, cancelled')}
        ${statCard(collisionCount > 0 ? 'danger' : 'primary', 'bi-exclamation-octagon', 'Collisions', collisionCount, collisionCount > 0 ? 'Active changes sharing CIs in overlapping windows' : 'No collisions in current or upcoming changes')}
      </div>`
    : `<div class="alert alert-info small d-flex gap-2 align-items-start mb-4" role="note">
        <i class="bi bi-info-circle mt-1" aria-hidden="true"></i>
        <div>You are seeing <strong>basic information only</strong>: changes that are approved, in progress, completed or failed and affect a CI you own. Implementation plans, risk assessments, approval notes, collisions and audit history are visible to change management roles. Only your own CIs are listed.</div>
      </div>`;

  const tabsHtml = ['current', 'upcoming', 'past'].map((key) => `
    <button type="button" class="tt-change-tab${activeTab === key ? ' active' : ''}" data-change-tab="${key}" role="tab" aria-selected="${activeTab === key ? 'true' : 'false'}">
      <i class="bi ${TAB_META[key].icon}" aria-hidden="true"></i>${TAB_META[key].label}
      <span class="tt-change-tab-count">${escapeHtml(String(counts[key] ?? 0))}</span>
    </button>`).join('');

  shell.contentEl.innerHTML = `
    ${full ? `<div class="tt-filter-bar" role="search" aria-label="Filter changes">
      <div class="tt-filter">
        <label for="changes-opened-by">Opened by</label>
        <select class="form-select" id="changes-opened-by">
          <option value="">Anyone</option>
          <option value="me"${openedBy === 'me' ? ' selected' : ''}>Opened by me</option>
        </select>
      </div>
    </div>` : ''}
    ${statsHtml}
    <div class="tt-change-tabs" role="tablist" aria-label="Change overview">${tabsHtml}</div>
    <section class="tt-card tt-table-card" aria-label="Changes list">
      <div class="tt-card-body tt-card-body-flush">
        <table id="changes-table" aria-label="Changes"></table>
      </div>
    </section>`;

  const syncTabs = () => {
    shell.contentEl.querySelectorAll('[data-change-tab]').forEach((button) => {
      const selected = button.dataset.changeTab === activeTab;
      button.classList.toggle('active', selected);
      button.setAttribute('aria-selected', selected ? 'true' : 'false');
    });
  };

  initServerTable('#changes-table', {
    entityLabel: 'changes',
    tableClass: 'tt-table-stack',
    columns: changeColumns(scope),
    searchPlaceholder: 'Search changes...',
    pageSize: 10,
    rowAttributes: (row) => ({ 'data-change-row': row.id }),
    queryParams: () => ({ ...openedFilter, bucket: activeTab }),
    fetchPage: (params) => dataSource.listChanges({ ...params, table: '1', bucket: activeTab, ...openedFilter }).then((page) => normalizePage(page, activeTab)),
    onError: (error) => {
      if (error && error.status !== 401) window.console.error('Unable to load changes', error);
    },
  });

  shell.contentEl.addEventListener('click', (event) => {
    const tab = event.target.closest('[data-change-tab]');
    if (!tab) return;
    activeTab = tab.dataset.changeTab;
    syncTabs();
    refreshServerTable('#changes-table', { resetPage: true });
  });
  const openedEl = shell.app.querySelector('#changes-opened-by');
  if (openedEl) {
    openedEl.addEventListener('change', () => {
      window.location.hash = openedEl.value === 'me' ? '#/changes?openedBy=me' : '#/changes';
    });
  }
}
