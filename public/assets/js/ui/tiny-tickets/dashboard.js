/**
 * Dashboard page: KPI cards, bootstrap-table of recent incidents and lists of
 * incidents that need attention / are assigned to the current user.
 */
import { serviceDeskDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { renderShell } from './shell.js';
import { initDataTable } from '../table.js';
import { escapeHtml, badge, formatDuration, formatDateTime } from '../../core/dom.js';
import { toTicketView } from '../../transformers/view-models.js';
import { statusBadge, priorityBadge, majorBadge, emptyState } from '../ticket-widgets.js';
import { pageErrorHtml } from '../page-error.js';
import { renderStatCard, renderLoadingCard, renderChip, renderCardHead } from '../components.js';
import { t } from '../../i18n/messages.js';

function majorIncidentItem(vm) {
  const statusLabel = vm.majorStatus ? String(vm.majorStatus).replace(/_/g, ' ') : t('pages.dashboard.declared');
  return `
    <a class="tt-attention-item" href="#/tickets/${encodeURIComponent(vm.id)}" data-dashboard-major="${escapeHtml(vm.id)}">
      <span class="tt-timeline-marker tt-timeline-marker--danger">
        <i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i>
      </span>
      <span class="tt-attention-main">
        <span class="tt-attention-title d-block">${escapeHtml(vm.number)} - ${escapeHtml(vm.title)}</span>
        <span class="tt-attention-meta">
          ${statusBadge(vm)} ${priorityBadge(vm)}
          ${renderChip({ contentHtml: `${escapeHtml(statusLabel)}` })}
          ${vm.nextUpdateDueAt ? `<span class="tt-sla-line"><i class="bi bi-clock" aria-hidden="true"></i>${escapeHtml(t('pages.dashboard.nextUpdate', { when: formatDateTime(vm.nextUpdateDueAt, store.timezone()) }))}</span>` : ''}
          ${vm.incidentCommanderName ? `<span class="tt-sla-line"><i class="bi bi-person-badge" aria-hidden="true"></i>${escapeHtml(vm.incidentCommanderName)}</span>` : ''}
        </span>
      </span>
      <i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i>
    </a>`;
}

function sideTicketItem(vm) {
  const slaTone = vm.sla ? vm.sla.tone : 'secondary';
  const slaLabel = vm.sla ? vm.sla.resolutionLabel : '-';
  return `
    <a class="tt-attention-item" href="#/tickets/${encodeURIComponent(vm.id)}">
      <span class="tt-timeline-marker tt-timeline-marker--${slaTone === 'danger' ? 'danger' : slaTone === 'warning' ? 'warning' : slaTone === 'success' ? 'success' : 'primary'}">
        <i class="bi ${escapeHtml(vm.sla ? vm.sla.badgeIcon : 'bi-ticket')}" aria-hidden="true"></i>
      </span>
      <span class="tt-attention-main">
        <span class="tt-attention-title d-block">${escapeHtml(vm.number)} - ${escapeHtml(vm.title)}</span>
        <span class="tt-attention-meta">
          ${statusBadge(vm)} ${priorityBadge(vm)}
          <span class="tt-sla-line"><i class="bi bi-hourglass-split" aria-hidden="true"></i>${escapeHtml(slaLabel)}</span>
        </span>
      </span>
      <i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i>
    </a>`;
}

export async function renderDashboardPage(navCtx) {
  const user = store.state.user;
  const firstName = (user?.name || t('pages.dashboard.fallbackName')).split(/\s+/)[0];
  const shell = renderShell({
    path: '/dashboard',
    title: t('pages.dashboard.welcome', { name: firstName }),
    subtitle: t('pages.dashboard.subtitle', { tenant: store.state.tenant.name }),
    actionsHtml: `
      <a class="btn btn-outline-secondary" href="#/tickets"><i class="bi bi-list-ul me-1" aria-hidden="true"></i>${escapeHtml(t('pages.dashboard.allIncidents'))}</a>
      ${store.can('app:tiny_tickets:tickets.create') ? `<a class="btn btn-primary" href="#/tickets/new"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.dashboard.newIncident'))}</a>` : ''}`,
    contentHtml: `
      <div class="row g-3 mb-4">
        ${[1, 2, 3, 4].map(() => `<div class="col-6 col-xl-3">${renderLoadingCard({ lines: [45, 28], className: 'tt-stat-card h-100' })}</div>`).join('')}
      </div>
      ${renderLoadingCard({ lines: [30, 100, 88, 72] })}`,
  });

  let data;
  try {
    data = await dataSource.getDashboard();
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.dashboard.unableLoad'));
    return;
  }
  if (!navCtx.isCurrent()) return;

  const stats = data.stats || {};
  const recent = (data.recent || []).map(toTicketView);
  const attention = (data.attention || []).map(toTicketView);
  const myOpen = (data.myOpen || []).map(toTicketView);
  const majorIncidents = (data.majorIncidents || []).map(toTicketView);
  const isStaff = store.can('app:tiny_tickets:tickets.update') || store.can('app:tiny_tickets:tickets.viewGroup') || store.can('app:tiny_tickets:tickets.viewAll');
  const openHint = stats.myOpen > 0
    ? t('pages.dashboard.assignedToYou', { count: stats.myOpen })
    : (stats.majorOpen > 0
      ? t(stats.majorOpen === 1 ? 'pages.dashboard.majorOpenOne' : 'pages.dashboard.majorOpenMany', { count: stats.majorOpen })
      : t('pages.dashboard.beingWorked'));
  const breachHint = stats.atRisk > 0 ? t('pages.dashboard.atRiskMore', { count: stats.atRisk }) : t('pages.dashboard.noOtherAtRisk');

  shell.contentEl.innerHTML = `
    <div class="row g-3 mb-4">
      ${renderStatCard({ tone: 'primary', icon: 'bi-ticket-detailed', label: t('pages.dashboard.openIncidents'), value: stats.open ?? 0, hint: openHint, columnClass: 'col-6 col-xl-3' })}
      ${renderStatCard({ tone: 'warning', icon: 'bi-person-dash', label: t('pages.dashboard.unassigned'), value: stats.unassigned ?? 0, hint: t('pages.dashboard.waitingOwner'), columnClass: 'col-6 col-xl-3' })}
      ${renderStatCard({ tone: 'danger', icon: 'bi-alarm', label: t('pages.dashboard.slaBreached'), value: stats.breached ?? 0, hint: breachHint, columnClass: 'col-6 col-xl-3' })}
      ${renderStatCard({ tone: 'success', icon: 'bi-check2-circle', label: t('pages.dashboard.resolvedToday'), value: stats.resolvedToday ?? 0, hint: t('pages.dashboard.utcCalendarDay'), columnClass: 'col-6 col-xl-3' })}
    </div>
    <div class="row g-4">
      <div class="col-xl-7">
        <section class="tt-card tt-table-card" aria-labelledby="recent-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-clock-history" aria-hidden="true"></i>${escapeHtml(t('pages.dashboard.recentIncidents'))}`, subtitleHtml: escapeHtml(t('pages.dashboard.recentSubtitle')), actionsHtml: `<a class="btn btn-sm btn-outline-secondary" href="#/tickets">${escapeHtml(t('pages.dashboard.viewAll'))}</a>`, headingId: "recent-title" })}
          <div class="tt-card-body tt-card-body-flush">
            <table id="dash-recent" aria-label="${escapeHtml(t('pages.dashboard.recentIncidents'))}"></table>
          </div>
        </section>
      </div>
      <div class="col-xl-5">
        <section class="tt-card mb-4" aria-labelledby="major-incidents-title" data-dashboard-major-incidents>
          ${renderCardHead({ titleHtml: `<i class="bi bi-exclamation-octagon-fill text-danger" aria-hidden="true"></i>${escapeHtml(t('pages.dashboard.majorIncidents'))}`, subtitleHtml: escapeHtml(t('pages.dashboard.majorSubtitle')), actionsHtml: `${majorIncidents.length ? badge(t('pages.dashboard.majorOpenBadge', { count: majorIncidents.length }), 'danger', 'bi-exclamation-octagon') : badge(t('pages.dashboard.none'), 'secondary', 'bi-check2-circle')}`, headingId: "major-incidents-title" })}
          <div class="tt-card-body pt-1">
            ${majorIncidents.length ? majorIncidents.map(majorIncidentItem).join('') : emptyState('bi-shield-check', t('pages.dashboard.noMajorTitle'), t('pages.dashboard.noMajorMessage'))}
          </div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="attention-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-exclamation-triangle" aria-hidden="true"></i>${escapeHtml(t('pages.dashboard.needsAttention'))}`, subtitleHtml: escapeHtml(t('pages.dashboard.attentionSubtitle')), actionsHtml: `${(stats.breached || 0) + (stats.atRisk || 0) > 0 ? badge(t('pages.dashboard.flaggedBadge', { count: (stats.breached || 0) + (stats.atRisk || 0) }), 'danger', 'bi-flag-fill') : ''}`, headingId: "attention-title" })}
          <div class="tt-card-body pt-1">
            ${attention.length ? attention.map(sideTicketItem).join('') : emptyState('bi-shield-check', t('pages.dashboard.nothingAttentionTitle'), t('pages.dashboard.nothingAttentionMessage'))}
          </div>
        </section>
        ${isStaff ? `
        <section class="tt-card" aria-labelledby="mine-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-person-check" aria-hidden="true"></i>${escapeHtml(t('pages.dashboard.assignedToYouTitle'))}`, subtitleHtml: escapeHtml(t((stats.myOpen ?? 0) === 1 ? 'pages.dashboard.assignedSubtitleOne' : 'pages.dashboard.assignedSubtitleMany', { count: stats.myOpen ?? 0 })), actionsHtml: `<a class="btn btn-sm btn-outline-secondary" href="#/tickets?assigneeId=me">${escapeHtml(t('pages.dashboard.openQueue'))}</a>`, headingId: "mine-title" })}
          <div class="tt-card-body pt-1">
            ${myOpen.length ? myOpen.map(sideTicketItem).join('') : emptyState('bi-inbox', t('pages.dashboard.queueClearTitle'), t('pages.dashboard.queueClearMessage'))}
          </div>
        </section>` : ''}
      </div>
    </div>`;

  initDataTable('#dash-recent', {
    entityLabel: t('pages.dashboard.entity'),
    pagination: false,
    search: false,
    pageSize: 25,
    data: recent,
    columns: [
      {
        field: 'number',
        title: t('pages.dashboard.colIncident'),
        formatter: (value, row) => {
          const href = `#/tickets/${encodeURIComponent(row.id)}`;
          return `<a class="tt-ticket-number" href="${href}">${escapeHtml(row.number)}</a>
            <span class="d-block mt-1"><a class="tt-ticket-link" href="${href}">${row.isMajor ? '<i class="bi bi-exclamation-octagon-fill text-danger me-1" aria-hidden="true"></i>' : ''}${escapeHtml(row.title)}</a></span>
            <span class="tt-cell-sub">${escapeHtml(row.categoryFullLabel)} - ${escapeHtml(t('pages.dashboard.updated', { when: row.updatedLabel }))}</span>`;
        },
      },
      {
        field: 'status',
        title: t('pages.dashboard.colStatus'),
        width: 112,
        formatter: (value, row) => statusBadge(row),
      },
      {
        field: 'priority',
        title: t('pages.dashboard.colPriority'),
        width: 122,
        formatter: (value, row) => priorityBadge(row),
      },
    ],
  });
}
