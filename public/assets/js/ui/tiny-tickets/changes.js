/**
 * Change overview: current, upcoming and past changes.
 *
 * Change roles (app:tiny_tickets:changes.viewAll) get the full overview and can create changes.
 * Everyone else gets a basic read-only overview limited to approved / past
 * changes affecting configuration items they own.
 */
import { tinyTicketsDataSource as dataSource } from './data.js';
import { normalizePagedRows } from '../../ui/data-shapes.js';
import { store } from '../../core/store.js';
import { hasCapability } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { escapeHtml, badge, relativeTime } from '../../core/dom.js';
import { toChangeView } from '../../transformers/view-models.js';
import { pageErrorHtml } from '../../ui/page-error.js';
import { renderStatCard, renderFilterBar, renderAlert, renderChip } from '../../ui/components.js';
import { metaLabel, metaIcon } from '../../ui/meta.js';
import { initServerTable, refreshServerTable } from '../../ui/table.js';
import { renderDecoration } from '../../ui/decoration.js';
import { changeRiskBadge, changeStatusBadge, changeTypeBadge } from '../../ui/decorators/changes.js';
import { t } from '../../i18n/messages.js';

const TAB_META = {
  current: { label: 'Current', labelKey: 'pages.changes.tabCurrent', icon: 'bi-lightning-charge-fill' },
  upcoming: { label: 'Upcoming', labelKey: 'pages.changes.tabUpcoming', icon: 'bi-calendar2-range' },
  past: { label: 'Past', labelKey: 'pages.changes.tabPast', icon: 'bi-clock-history' },
};

function changeColumns(scope) {
  const full = scope === 'full';
  return [
    {
      field: 'reference',
      title: t('pages.changes.colChange'),
      sortable: true,
      class: 'tt-col-change',
      formatter: (value, row) => {
        const vm = toChangeView(row);
        const href = `#/changes/${encodeURIComponent(vm.id)}`;
        const assets = Array.isArray(vm.assets) ? vm.assets : [];
        const collisionBadge = full && vm.hasCollisions
          ? badge(t(vm.collisionCount === 1 ? 'pages.changes.collisionOne' : 'pages.changes.collisionMany', { count: vm.collisionCount }), 'danger', 'bi-exclamation-octagon-fill')
          : '';
        const freezeBadge = full && vm.hasFreezeConflict
          ? badge(t(vm.freezeCount === 1 ? 'pages.changes.freezeConflictOne' : 'pages.changes.freezeConflictMany', { count: vm.freezeCount }), 'danger', 'bi-snow')
          : '';
        return `
          <div data-change-card="${escapeHtml(vm.id)}">
            <div class="d-flex flex-wrap align-items-center gap-2">
              <a class="tt-ticket-number" href="${href}">${escapeHtml(vm.reference)}</a>
              ${renderDecoration(changeTypeBadge(vm))}
              ${renderDecoration(changeStatusBadge(vm))}
              ${full ? renderDecoration(changeRiskBadge(vm)) : ''}
              ${collisionBadge}
              ${freezeBadge}
            </div>
            <div class="tt-change-card-title mt-2"><a class="tt-ticket-link" href="${href}">${escapeHtml(vm.title)}</a></div>
            <div class="tt-change-card-desc">${escapeHtml(vm.description || '')}</div>
            ${assets.length ? `<div class="tt-asset-chip-list mt-2">${assets.map((asset) => `${renderChip({ contentHtml: `<i class="bi ${escapeHtml(metaIcon('assetTypes', asset.type, 'bi-hdd-stack') || 'bi-hdd-stack')}" aria-hidden="true"></i>${escapeHtml(asset.ciNumber)} - ${escapeHtml(asset.name)}` })}`).join('')}</div>` : ''}
            ${!full ? `<div class="tt-change-reason"><strong>${escapeHtml(t('pages.changes.reason'))}</strong> ${escapeHtml(vm.reason || '-')}</div>` : ''}
          </div>`;
      },
    },
    {
      field: 'plannedStart',
      title: t('pages.changes.colSchedule'),
      sortable: true,
      class: 'tt-col-schedule',
      formatter: (value, row) => {
        const vm = toChangeView(row);
        return `<div class="tt-change-meta flex-column align-items-start gap-1">
          <span><i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(vm.windowLabel)}</span>
          ${full ? `<span><i class="bi bi-person" aria-hidden="true"></i>${escapeHtml(vm.createdByName || t('pages.changes.unknownCreator'))}</span>` : ''}
          <span><i class="bi bi-speedometer2" aria-hidden="true"></i>${escapeHtml(t('pages.changes.impact'))}: ${escapeHtml(vm.impact ? metaLabel('changeImpacts', vm.impact, vm.impact, { short: true }) : '-')}</span>
        </div>`;
      },
    },
    {
      field: 'updatedAt',
      title: t('pages.changes.colUpdated'),
      sortable: true,
      class: 'tt-col-updated',
      formatter: (value, row) => {
        const label = relativeTime(row.updatedAt, store.nowMs(), store.timezone());
        return `<span class="tt-cell-sub" title="${escapeHtml(row.updatedAt || '')}">${escapeHtml(label)}</span>`;
      },
    },
  ];
}

export async function renderChangesPage(navCtx) {
  const full = hasCapability('app:tiny_tickets:changes.viewAll');
  const shell = renderShell({
    path: '/changes',
    title: full ? t('pages.changes.title') : t('pages.changes.titleMine'),
    subtitle: full ? t('pages.changes.subtitle') : t('pages.changes.subtitleMine'),
    actionsHtml: full
      ? `${hasCapability('app:tiny_tickets:changes.manage') ? `<a class="btn btn-outline-secondary" href="#/change-templates"><i class="bi bi-file-earmark-text me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changes.templates'))}</a> ` : ''}<a class="btn btn-outline-secondary" href="#/change-calendar"><i class="bi bi-calendar3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changes.calendar'))}</a> <a class="btn btn-outline-secondary" href="#/releases"><i class="bi bi-rocket-takeoff me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changes.releases'))}</a> ${hasCapability('app:tiny_tickets:changes.manage') ? `<a class="btn btn-primary" href="#/changes/new"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changes.newChange'))}</a>` : ''}`
      : '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.changes.loading'))}</div></div>`,
  });

  const openedBy = navCtx.query?.openedBy === 'me' ? 'me' : '';
  const openedFilter = openedBy === 'me' ? { openedBy: 'me' } : {};
  let meta;
  try {
    meta = await dataSource.listChanges({ ...openedFilter, table: '1', bucket: 'current', limit: 1, offset: 0 });
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.changes.unableLoad'));
    return;
  }
  if (!navCtx.isCurrent()) return;

  const scope = meta.scope || (full ? 'full' : 'basic');
  const counts = meta.counts || { current: 0, upcoming: 0, past: 0 };

  // Header may need the owner links once we know the scope from the server.
  if (scope === 'basic') {
    const actions = [];
    if ((meta.ownedCiCount || 0) > 0 && !hasCapability('app:tiny_tickets:assets.view')) {
      actions.push(`<a class="btn btn-outline-secondary" href="#/my-cis"><i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>${escapeHtml(t('pages.changes.myCis'))}</a>`);
    }
    shell.setHeader({ actionsHtml: actions.join('') });
  }

  if (scope === 'basic' && (meta.ownedCiCount || 0) === 0) {
    shell.contentEl.innerHTML = `
      <div class="tt-card">
        <div class="tt-card-body tt-error-page">
          <span class="tt-stat-icon tt-stat-icon-hero mx-auto mb-3"><i class="bi bi-hdd-stack" aria-hidden="true"></i></span>
          <h2 class="h5 fw-bold mb-2">${escapeHtml(t('pages.changes.noCisTitle'))}</h2>
          <p class="text-body-secondary mb-0">${escapeHtml(t('pages.changes.noCisMessage'))}</p>
        </div>
      </div>`;
    return;
  }

  const collisionCount = scope === 'full' ? (meta.collisionCount || 0) : 0;
  let activeTab = counts.current > 0 ? 'current' : counts.upcoming > 0 ? 'upcoming' : counts.past > 0 ? 'past' : 'upcoming';
  if (!TAB_META[activeTab]) activeTab = 'upcoming';

  const statsHtml = scope === 'full'
    ? `<div class="row g-3 mb-4">
        ${renderStatCard({ tone: 'warning', icon: 'bi-lightning-charge', label: t('pages.changes.statCurrent'), value: counts.current || 0, hint: t('pages.changes.statCurrentHint'), columnClass: 'col-6 col-xl-3' })}
        ${renderStatCard({ tone: 'primary', icon: 'bi-calendar2-range', label: t('pages.changes.statUpcoming'), value: counts.upcoming || 0, hint: t('pages.changes.statUpcomingHint'), columnClass: 'col-6 col-xl-3' })}
        ${renderStatCard({ tone: 'success', icon: 'bi-clock-history', label: t('pages.changes.statPast'), value: counts.past || 0, hint: t('pages.changes.statPastHint'), columnClass: 'col-6 col-xl-3' })}
        ${renderStatCard({ tone: collisionCount > 0 ? 'danger' : 'primary', icon: 'bi-exclamation-octagon', label: t('pages.changes.statCollisions'), value: collisionCount, hint: collisionCount > 0 ? t('pages.changes.statCollisionsHint') : t('pages.changes.statCollisionsHintNone'), columnClass: 'col-6 col-xl-3' })}
      </div>`
    : renderAlert({ tone: "info", icon: "bi-info-circle", className: "mb-4", contentHtml: `<div>${escapeHtml(t('pages.changes.basicInfo'))}</div>` });

  const tabsHtml = ['current', 'upcoming', 'past'].map((key) => `
    <button type="button" class="tt-change-tab${activeTab === key ? ' active' : ''}" data-change-tab="${key}" role="tab" aria-selected="${activeTab === key ? 'true' : 'false'}">
      <i class="bi ${TAB_META[key].icon}" aria-hidden="true"></i>${escapeHtml(t(TAB_META[key].labelKey))}
      <span class="tt-change-tab-count">${escapeHtml(String(counts[key] ?? 0))}</span>
    </button>`).join('');

  shell.contentEl.innerHTML = `
    ${full ? renderFilterBar({
      ariaLabel: t('pages.changes.filterAria'),
      filtersHtml: `<div class="tt-filter">
        <label for="changes-opened-by">${escapeHtml(t('pages.changes.openedBy'))}</label>
        <select class="form-select" id="changes-opened-by">
          <option value="">${escapeHtml(t('pages.changes.anyone'))}</option>
          <option value="me"${openedBy === 'me' ? ' selected' : ''}>${escapeHtml(t('pages.changes.openedByMe'))}</option>
        </select>
      </div>`,
    }) : ''}
    ${statsHtml}
    <div class="tt-change-tabs" role="tablist" aria-label="${escapeHtml(t('pages.changes.overviewAria'))}">${tabsHtml}</div>
    <section class="tt-card tt-table-card" aria-label="${escapeHtml(t('pages.changes.listAria'))}">
      <div class="tt-card-body tt-card-body-flush">
        <table id="changes-table" aria-label="${escapeHtml(t('pages.changes.tableAria'))}"></table>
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
    entityLabel: t('pages.changes.entity'),
    tableClass: 'tt-table-stack',
    columns: changeColumns(scope),
    searchPlaceholder: t('pages.changes.searchPlaceholder'),
    pageSize: 10,
    rowAttributes: (row) => ({ 'data-change-row': row.id }),
    rowHref: (row) => `#/changes/${encodeURIComponent(row.id)}`,
    queryParams: () => ({ ...openedFilter, bucket: activeTab }),
    fetchPage: (params) => dataSource.listChanges({ ...params, table: '1', bucket: activeTab, ...openedFilter }).then((page) => normalizePagedRows(page, activeTab)),
    onError: (error) => {
      if (error && error.status !== 401) window.console.error(t('pages.changes.unableLoad'), error);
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
