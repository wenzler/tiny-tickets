/**
 * Releases & deployment management list. Change roles see releases in their
 * scoped CI/queue perimeter, create planned releases and open detail pages for
 * go/no-go checks, deployment start, outcome/rollback and linked PIRs/actions.
 */
import { tinyTicketsDataSource as dataSource } from './data.js';
import { normalizePagedRows } from '../../ui/data-shapes.js';
import { store } from '../../core/store.js';
import { renderShell } from './shell.js';
import { escapeHtml, badge, toast, relativeTime } from '../../core/dom.js';
import { toReleaseView } from '../../transformers/view-models.js';
import { pageErrorHtml } from '../../ui/page-error.js';
import { renderStatCard } from '../../ui/components.js';
import { openReleaseEditor } from '../../ui/release-editor.js';
import { initServerTable, refreshServerTable } from '../../ui/table.js';
import { renderDecoration } from '../../ui/decoration.js';
import { releaseOutcomeBadge, releaseStatusBadge } from '../../ui/decorators/changes.js';
import { t } from '../../i18n/messages.js';

export async function renderReleasesPage(navCtx) {
  const canManage = store.can('app:tiny_tickets:changes.manage');
  const shell = renderShell({
    path: '/releases',
    title: t('pages.releases.title'),
    subtitle: t('pages.releases.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary" href="#/change-calendar"><i class="bi bi-calendar3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releases.calendar'))}</a> ${canManage ? `<button type="button" class="btn btn-primary" data-action="new-release"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releases.newRelease'))}</button>` : ''}`,
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.releases.loading'))}</div></div>`,
  });

  let activeTab = ['all', 'active', 'past'].includes(navCtx.query?.tab) ? navCtx.query.tab : 'all';
  let meta;
  try {
    meta = await dataSource.listReleases({ table: '1', tab: activeTab, limit: 1, offset: 0 });
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.releases.unableLoad'));
    return;
  }
  if (!navCtx.isCurrent()) return;

  const counts = meta.counts || {};
  const columns = [
    {
      field: 'reference',
      title: t('pages.releases.colRelease'),
      sortable: true,
      class: 'tt-col-release',
      formatter: (value, row) => {
        const vm = toReleaseView(row);
        const href = `#/releases/${encodeURIComponent(vm.id)}`;
        return `
          <div>
            <div class="d-flex flex-wrap align-items-center gap-2">
              <a class="tt-ticket-number" href="${href}">${escapeHtml(vm.reference)}</a>
              ${renderDecoration(releaseStatusBadge(vm))}
              ${vm.version ? badge(`v${vm.version}`, 'secondary', 'bi-tag') : ''}
              ${vm.hasFreezeConflict ? badge(t(vm.freezeCount === 1 ? 'pages.releases.freezeConflictOne' : 'pages.releases.freezeConflictMany', { count: vm.freezeCount }), 'danger', 'bi-snow') : ''}
              ${vm.hasCollisions ? badge(t(vm.collisionCount === 1 ? 'pages.releases.collisionOne' : 'pages.releases.collisionMany', { count: vm.collisionCount }), 'danger', 'bi-exclamation-octagon-fill') : ''}
              ${vm.outcome ? renderDecoration(releaseOutcomeBadge(vm)) : ''}
            </div>
            <div class="tt-change-card-title mt-2"><a class="tt-ticket-link" href="${href}">${escapeHtml(vm.name)}</a></div>
            <div class="tt-change-card-desc">${escapeHtml(vm.description || '')}</div>
          </div>`;
      },
    },
    {
      field: 'plannedStart',
      title: t('pages.releases.colWindow'),
      sortable: true,
      class: 'tt-col-schedule',
      formatter: (value, row) => {
        const vm = toReleaseView(row);
        return `<div class="tt-change-meta flex-column align-items-start gap-1">
          <span><i class="bi bi-calendar2-range" aria-hidden="true"></i>${escapeHtml(vm.windowLabel)} <span class="text-body-secondary">(UTC)</span></span>
          <span><i class="bi bi-person" aria-hidden="true"></i>${escapeHtml(vm.ownerName || t('pages.releases.unassignedOwner'))}</span>
          <span><i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(vm.supportGroupName || t('pages.releases.noSupportGroup'))}</span>
          <span><i class="bi bi-diagram-2" aria-hidden="true"></i>${escapeHtml(String(vm.changeCount || 0))} ${escapeHtml(t((vm.changeCount || 0) === 1 ? 'pages.releases.changeOne' : 'pages.releases.changeMany'))}</span>
          <span><i class="bi bi-clipboard-check" aria-hidden="true"></i>${escapeHtml(String(vm.goNoGoCompleted || 0))}/${escapeHtml(String(vm.goNoGoTotal || 0))} ${escapeHtml(t('pages.releases.goNoGo'))}</span>
        </div>`;
      },
    },
    {
      field: 'updatedAt',
      title: t('pages.releases.colUpdated'),
      sortable: true,
      class: 'tt-col-updated',
      width: 110,
      formatter: (value, row) => `<span class="tt-cell-sub" title="${escapeHtml(row.updatedAt || '')}">${escapeHtml(relativeTime(row.updatedAt, store.nowMs(), store.timezone()))}</span>`,
    },
    ...(canManage ? [{
      field: 'id',
      title: '',
      sortable: false,
      align: 'right',
      class: 'tt-col-action',
      width: 106,
      formatter: (value, row) => (['planned', 'ready'].includes(row.status)
        ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-release-edit="${escapeHtml(row.id)}"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('pages.releases.edit'))}</button>`
        : ''),
    }] : []),
  ];

  shell.contentEl.innerHTML = `
    <div class="row g-3 mb-4">
      ${renderStatCard({ tone: 'primary', icon: 'bi-rocket-takeoff', label: t('pages.releases.statActive'), value: counts.active ?? ((counts.planned || 0) + (counts.ready || 0) + (counts.deploying || 0)), hint: t('pages.releases.statActiveHint', { planned: counts.planned || 0, ready: counts.ready || 0, deploying: counts.deploying || 0 }), columnClass: 'col-6 col-xl-3' })}
      ${renderStatCard({ tone: 'success', icon: 'bi-check2-circle', label: t('pages.releases.statDeployed'), value: counts.deployed || 0, hint: t('pages.releases.statDeployedHint'), columnClass: 'col-6 col-xl-3' })}
      ${renderStatCard({ tone: (counts.rolledBack || 0) > 0 ? 'danger' : 'warning', icon: 'bi-arrow-counterclockwise', label: t('pages.releases.statRolledBack'), value: counts.rolledBack || 0, hint: t((counts.failed || 0) === 1 ? 'pages.releases.failedOne' : 'pages.releases.failedMany', { count: counts.failed || 0 }), columnClass: 'col-6 col-xl-3' })}
      ${renderStatCard({ tone: 'secondary', icon: 'bi-slash-circle', label: t('pages.releases.statCancelled'), value: counts.cancelled || 0, hint: t('pages.releases.statCancelledHint'), columnClass: 'col-6 col-xl-3' })}
    </div>
    <div class="tt-change-tabs" role="tablist" aria-label="${escapeHtml(t('pages.releases.filtersAria'))}">
      ${[['all', 'pages.releases.tabAll', 'bi-collection'], ['active', 'pages.releases.tabActive', 'bi-rocket-takeoff'], ['past', 'pages.releases.tabPast', 'bi-clock-history']].map(([key, labelKey, icon]) => `<button type="button" class="tt-change-tab${activeTab === key ? ' active' : ''}" data-release-tab="${key}" role="tab" aria-selected="${activeTab === key ? 'true' : 'false'}"><i class="bi ${icon}" aria-hidden="true"></i>${escapeHtml(t(labelKey))} <span class="tt-change-tab-count">${key === 'all' ? (counts.total || 0) : key === 'active' ? ((counts.planned || 0) + (counts.ready || 0) + (counts.deploying || 0)) : ((counts.deployed || 0) + (counts.rolledBack || 0) + (counts.cancelled || 0))}</span></button>`).join('')}
    </div>
    <section class="tt-card tt-table-card" aria-label="${escapeHtml(t('pages.releases.listAria'))}">
      <div class="tt-card-body tt-card-body-flush">
        <table id="releases-table" aria-label="${escapeHtml(t('pages.releases.tableAria'))}"></table>
      </div>
    </section>`;

  initServerTable('#releases-table', {
    entityLabel: t('pages.releases.entity'),
    tableClass: 'tt-table-stack',
    columns,
    searchPlaceholder: t('pages.releases.searchPlaceholder'),
    rowAttributes: (row) => ({ 'data-release-card': row.id }),
    rowHref: (row) => `#/releases/${encodeURIComponent(row.id)}`,
    queryParams: () => ({ tab: activeTab }),
    fetchPage: (params) => dataSource.listReleases({ ...params, table: '1', tab: activeTab }).then(normalizePagedRows),
    onError: (error) => {
      if (error && error.status !== 401) window.console.error(t('pages.releases.unableLoad'), error);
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
          toast(t('pages.releases.savedToast', { name: saved.name }), { type: 'success', title: t('pages.releases.savedTitle') });
          await renderReleasesPage(navCtx);
        }
      } catch (error) {
        toast(error.message || t('pages.releases.saveFailedMessage'), { type: 'danger', title: t('pages.releases.saveFailedTitle') });
      }
    }
  });

  shell.actionsEl?.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action="new-release"]');
    if (!button) return;
    try {
      const created = await openReleaseEditor(null);
      if (created) {
        toast(t('pages.releases.createdToast', { reference: created.reference }), { type: 'success', title: t('pages.releases.createdTitle') });
        window.location.hash = `#/releases/${encodeURIComponent(created.id)}`;
      }
    } catch (error) {
      toast(error.message || t('pages.releases.createFailedMessage'), { type: 'danger', title: t('pages.releases.createFailedTitle') });
    }
  });
}
