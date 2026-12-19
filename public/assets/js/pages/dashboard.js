/**
 * Dashboard page: KPI cards, bootstrap-table of recent incidents and lists of
 * incidents that need attention / are assigned to the current user.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { initDataTable } from '../ui/table.js';
import { escapeHtml, badge, formatDuration, formatDateTime } from '../core/dom.js';
import { toTicketView } from '../transformers/view-models.js';
import { statusBadge, priorityBadge, majorBadge, emptyState } from '../ui/ticket-widgets.js';
import { pageErrorHtml } from '../ui/page-error.js';

function statCard({ tone, iconName, label, value, hint }) {
  return `
    <div class="col-6 col-xl-3">
      <div class="tt-card tt-stat-card tt-stat-${tone}">
        <div class="tt-stat-top">
          <span class="tt-stat-label">${escapeHtml(label)}</span>
          <span class="tt-stat-icon"><i class="bi ${iconName}" aria-hidden="true"></i></span>
        </div>
        <div class="tt-stat-value">${escapeHtml(value)}</div>
        <div class="tt-stat-hint">${escapeHtml(hint)}</div>
      </div>
    </div>`;
}

function majorIncidentItem(vm) {
  const statusLabel = vm.majorStatus ? String(vm.majorStatus).replace(/_/g, ' ') : 'declared';
  return `
    <a class="tt-attention-item" href="#/tickets/${encodeURIComponent(vm.id)}" data-dashboard-major="${escapeHtml(vm.id)}">
      <span class="tt-timeline-marker" style="background: color-mix(in srgb, var(--bs-danger) 16%, transparent); color: var(--bs-danger); border-color: transparent;">
        <i class="bi bi-exclamation-octagon-fill" aria-hidden="true"></i>
      </span>
      <span class="tt-attention-main">
        <span class="tt-attention-title d-block">${escapeHtml(vm.number)} · ${escapeHtml(vm.title)}</span>
        <span class="tt-attention-meta">
          ${statusBadge(vm)} ${priorityBadge(vm)}
          <span class="tt-chip">${escapeHtml(statusLabel)}</span>
          ${vm.nextUpdateDueAt ? `<span class="tt-sla-line"><i class="bi bi-clock" aria-hidden="true"></i>Next update ${escapeHtml(formatDateTime(vm.nextUpdateDueAt, store.timezone()))}</span>` : ''}
          ${vm.incidentCommanderName ? `<span class="tt-sla-line"><i class="bi bi-person-badge" aria-hidden="true"></i>${escapeHtml(vm.incidentCommanderName)}</span>` : ''}
        </span>
      </span>
      <i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i>
    </a>`;
}

function sideTicketItem(vm) {
  const slaTone = vm.sla ? vm.sla.tone : 'secondary';
  const slaLabel = vm.sla ? vm.sla.resolutionLabel : '—';
  return `
    <a class="tt-attention-item" href="#/tickets/${encodeURIComponent(vm.id)}">
      <span class="tt-timeline-marker" style="background: color-mix(in srgb, var(--bs-${slaTone === 'danger' ? 'danger' : slaTone === 'warning' ? 'warning' : slaTone === 'success' ? 'success' : 'primary'}) 16%, transparent); color: var(--bs-${slaTone === 'danger' ? 'danger' : slaTone === 'warning' ? 'warning' : slaTone === 'success' ? 'success' : 'primary'}); border-color: transparent;">
        <i class="bi ${escapeHtml(vm.sla ? vm.sla.badgeIcon : 'bi-ticket')}" aria-hidden="true"></i>
      </span>
      <span class="tt-attention-main">
        <span class="tt-attention-title d-block">${escapeHtml(vm.number)} · ${escapeHtml(vm.title)}</span>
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
  const firstName = (user?.name || 'there').split(/\s+/)[0];
  const shell = renderShell({
    path: '/dashboard',
    title: `Welcome back, ${firstName}`,
    subtitle: `Here is what is happening across ${store.state.tenant.name}.`,
    actionsHtml: `
      <a class="btn btn-outline-secondary" href="#/tickets"><i class="bi bi-list-ul me-1" aria-hidden="true"></i>All incidents</a>
      ${store.can('app:tiny_tickets:tickets.create') ? '<a class="btn btn-primary" href="#/tickets/new"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New incident</a>' : ''}`,
    contentHtml: `
      <div class="row g-3 mb-4">
        ${[1, 2, 3, 4].map(() => '<div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-skeleton tt-skeleton-lg mb-3" style="width:45%"></div><div class="tt-skeleton" style="width:28%;height:2rem"></div></div></div>').join('')}
      </div>
      <div class="tt-card tt-card-body"><div class="tt-skeleton mb-3" style="width:30%"></div><div class="tt-skeleton mb-2"></div><div class="tt-skeleton mb-2" style="width:88%"></div><div class="tt-skeleton" style="width:72%"></div></div>`,
  });

  let data;
  try {
    data = await dataSource.getDashboard();
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load your dashboard');
    return;
  }
  if (!navCtx.isCurrent()) return;

  const stats = data.stats || {};
  const recent = (data.recent || []).map(toTicketView);
  const attention = (data.attention || []).map(toTicketView);
  const myOpen = (data.myOpen || []).map(toTicketView);
  const majorIncidents = (data.majorIncidents || []).map(toTicketView);
  const isStaff = store.can('app:tiny_tickets:tickets.update') || store.can('app:tiny_tickets:tickets.viewGroup') || store.can('app:tiny_tickets:tickets.viewAll');
  const openHint = stats.myOpen > 0 ? `${stats.myOpen} assigned to you` : (stats.majorOpen > 0 ? `${stats.majorOpen} major incident${stats.majorOpen === 1 ? '' : 's'} open` : 'Currently being worked');
  const breachHint = stats.atRisk > 0 ? `${stats.atRisk} more at risk` : 'No other incidents at risk';

  shell.contentEl.innerHTML = `
    <div class="row g-3 mb-4">
      ${statCard({ tone: 'primary', iconName: 'bi-ticket-detailed', label: 'Open incidents', value: stats.open ?? 0, hint: openHint })}
      ${statCard({ tone: 'warning', iconName: 'bi-person-dash', label: 'Unassigned', value: stats.unassigned ?? 0, hint: 'Waiting for an owner' })}
      ${statCard({ tone: 'danger', iconName: 'bi-alarm', label: 'SLA breached', value: stats.breached ?? 0, hint: breachHint })}
      ${statCard({ tone: 'success', iconName: 'bi-check2-circle', label: 'Resolved today', value: stats.resolvedToday ?? 0, hint: 'UTC calendar day' })}
    </div>
    <div class="row g-4">
      <div class="col-xl-7">
        <section class="tt-card tt-table-card" aria-labelledby="recent-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="recent-title"><i class="bi bi-clock-history" aria-hidden="true"></i>Recent incidents</h2>
              <p class="tt-card-subtitle">Latest activity in your scope, most recently updated first.</p>
            </div>
            <a class="btn btn-sm btn-outline-secondary" href="#/tickets">View all</a>
          </div>
          <div class="tt-card-body tt-card-body-flush">
            <table id="dash-recent" aria-label="Recent incidents"></table>
          </div>
        </section>
      </div>
      <div class="col-xl-5">
        <section class="tt-card mb-4" aria-labelledby="major-incidents-title" data-dashboard-major-incidents>
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="major-incidents-title"><i class="bi bi-exclamation-octagon-fill text-danger" aria-hidden="true"></i>Major incidents</h2>
              <p class="tt-card-subtitle">Open declared major incidents in your scope, with command status and next update.</p>
            </div>
            ${majorIncidents.length ? badge(`${majorIncidents.length} open`, 'danger', 'bi-exclamation-octagon') : badge('None', 'secondary', 'bi-check2-circle')}
          </div>
          <div class="tt-card-body pt-1">
            ${majorIncidents.length ? majorIncidents.map(majorIncidentItem).join('') : emptyState('bi-shield-check', 'No open major incidents', 'Declared major incidents in your scope appear here for command and communications tracking.')}
          </div>
        </section>
        <section class="tt-card mb-4" aria-labelledby="attention-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="attention-title"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i>Needs attention</h2>
              <p class="tt-card-subtitle">Breached or at-risk open incidents, most urgent first.</p>
            </div>
            ${(stats.breached || 0) + (stats.atRisk || 0) > 0 ? badge(`${(stats.breached || 0) + (stats.atRisk || 0)} flagged`, 'danger', 'bi-flag-fill') : ''}
          </div>
          <div class="tt-card-body pt-1">
            ${attention.length ? attention.map(sideTicketItem).join('') : emptyState('bi-shield-check', 'Nothing needs attention', 'No breached or at-risk incidents in your scope right now.')}
          </div>
        </section>
        ${isStaff ? `
        <section class="tt-card" aria-labelledby="mine-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="mine-title"><i class="bi bi-person-check" aria-hidden="true"></i>Assigned to you</h2>
              <p class="tt-card-subtitle">${escapeHtml(String(stats.myOpen ?? 0))} open incident${(stats.myOpen ?? 0) === 1 ? '' : 's'} in your queue.</p>
            </div>
            <a class="btn btn-sm btn-outline-secondary" href="#/tickets?assigneeId=me">Open queue</a>
          </div>
          <div class="tt-card-body pt-1">
            ${myOpen.length ? myOpen.map(sideTicketItem).join('') : emptyState('bi-inbox', 'Your queue is clear', 'Nothing is currently assigned to you.')}
          </div>
        </section>` : ''}
      </div>
    </div>`;

  initDataTable('#dash-recent', {
    entityLabel: 'incidents',
    pagination: false,
    search: false,
    pageSize: 25,
    data: recent,
    columns: [
      {
        field: 'number',
        title: 'Incident',
        formatter: (value, row) => {
          const href = `#/tickets/${encodeURIComponent(row.id)}`;
          return `<a class="tt-ticket-number" href="${href}">${escapeHtml(row.number)}</a>
            <span class="d-block mt-1"><a class="tt-ticket-link" href="${href}">${row.isMajor ? '<i class="bi bi-exclamation-octagon-fill text-danger me-1" aria-hidden="true"></i>' : ''}${escapeHtml(row.title)}</a></span>
            <span class="tt-cell-sub">${escapeHtml(row.categoryFullLabel)} · Updated ${escapeHtml(row.updatedLabel)}</span>`;
        },
      },
      {
        field: 'status',
        title: 'Status',
        width: 112,
        formatter: (value, row) => statusBadge(row),
      },
      {
        field: 'priority',
        title: 'Priority',
        width: 122,
        formatter: (value, row) => priorityBadge(row),
      },
    ],
  });
}
