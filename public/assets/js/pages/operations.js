/**
 * Cross-service operations dashboard: incident trends, major/escalation
 * priorities, SLA risk, support workload and service health for visible services.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, formatDateTime } from '../core/dom.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { reportsTreeHtml } from '../ui/reports-tree.js';
import { initDataTable } from '../ui/table.js';

const SEVERITY_TONE = { high: 'danger', critical: 'danger', medium: 'warning', low: 'info' };
const CRITICALITY_TONE = { critical: 'danger', high: 'warning', medium: 'info', low: 'secondary' };
const STATUS_TONE = {
  new: 'info', assigned: 'info', in_progress: 'primary', on_hold: 'warning', resolved: 'success', closed: 'secondary', cancelled: 'secondary',
  draft: 'secondary', submitted: 'info', approved: 'success', rejected: 'danger', completed: 'success', failed: 'danger',
  identified: 'info', known_error: 'warning', fulfilled: 'success', archived: 'secondary',
};
function label(v) { return String(v || '').replace(/_/g, ' '); }
function text(v, fallback = '—') { return v === null || v === undefined || v === '' ? `<span class="text-body-secondary">${escapeHtml(fallback)}</span>` : escapeHtml(String(v)); }
function statusBadge(status, map = STATUS_TONE) { return badge(label(status) || 'unknown', map[status] || 'secondary', 'bi-circle'); }
function hrefFor(type, id) {
  if (type === 'incidents') return `#/tickets/${encodeURIComponent(id)}`;
  if (type === 'changes') return `#/changes/${encodeURIComponent(id)}`;
  if (type === 'problems') return `#/problems/${encodeURIComponent(id)}`;
  if (type === 'serviceRequests') return `#/service-requests?open=${encodeURIComponent(id)}`;
  return '#/dashboard';
}
function serviceHref(id) { return `#/services/${encodeURIComponent(id)}`; }
function pct(v) { return v === null || v === undefined ? '—' : `${v}%`; }

export async function renderOperationsPage(navCtx) {
  const shell = renderShell({
    path: '/reports/operations',
    title: 'Operations report',
    subtitle: 'Cross-service operational health, incidents, escalations, SLA risk, workload and active change pipeline.',
    actionsHtml: '<a class="btn btn-outline-secondary btn-sm" href="#/services"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>Services</a>',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading operations dashboard…</div></div>',
  });
  let d;
  try {
    d = await dataSource.getOperationsDashboard();
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load the operations dashboard');
    return;
  }
  if (!navCtx.isCurrent()) return;
  const m = d.metrics || {};
  const risks = Array.isArray(d.risks) ? d.risks : [];
  const services = Array.isArray(d.serviceHealth) ? d.serviceHealth : [];
  const groups = Array.isArray(d.workload?.groups) ? d.workload.groups : [];
  const assignees = Array.isArray(d.workload?.assignees) ? d.workload.assignees : [];
  const incidents = Array.isArray(d.priorityIncidents) ? d.priorityIncidents : [];
  const changes = Array.isArray(d.activeChanges) ? d.activeChanges : [];
  const rc = m.riskCounts || {};
  const slo = m.sloCurrentYear || {};
  const sat = d.satisfaction || {};
  const vuln = d.vulnerabilities?.summary || {};
  const maxGroup = Math.max(1, ...groups.map((g) => g.open || 0));

  shell.contentEl.innerHTML = `${reportsTreeHtml('operations')}

    <div data-operations-dashboard>
      <div class="row g-3 mb-4" data-ops-metrics>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Open incidents</span><span class="tt-stat-icon"><i class="bi bi-ticket-perforated"></i></span></div><div class="tt-stat-value">${escapeHtml(String(m.openIncidents ?? 0))}</div><div class="tt-stat-hint">${escapeHtml(String(m.majorOpenIncidents ?? 0))} major · ${escapeHtml(String(m.breachedOpenIncidents ?? 0))} SLA breached · ${escapeHtml(String(m.unassignedOpenIncidents ?? 0))} unassigned</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Resolution SLO (${escapeHtml(String(new Date().getUTCFullYear()))})</span><span class="tt-stat-icon"><i class="bi bi-stopwatch"></i></span></div><div class="tt-stat-value">${pct(slo.resolutionCompliance)}</div><div class="tt-stat-hint">${escapeHtml(String(slo.total ?? 0))} incidents · response ${pct(slo.responseCompliance)} · ${escapeHtml(String(m.servicesBelowSlo90 ?? 0))} service(s) below 90%</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Service risk &amp; exposure</span><span class="tt-stat-icon"><i class="bi bi-exclamation-triangle"></i></span></div><div class="tt-stat-value">${escapeHtml(String(rc.high ?? 0))}</div><div class="tt-stat-hint">${escapeHtml(String(m.services ?? 0))} visible service(s) · ${escapeHtml(String(rc.high ?? 0))} high / ${escapeHtml(String(rc.medium ?? 0))} medium risks · ${escapeHtml(String(vuln.total ?? 0))} vulnerabilities</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Change, problem &amp; request load</span><span class="tt-stat-icon"><i class="bi bi-arrow-left-right"></i></span></div><div class="tt-stat-value">${escapeHtml(String(m.activeChanges ?? 0))}</div><div class="tt-stat-hint">active changes · ${escapeHtml(String(m.openProblems ?? 0))} open problems · ${escapeHtml(String(m.openServiceRequests ?? 0))} open requests</div></div></div>
      </div>

      <div class="row g-4">
        <div class="col-xl-6">
          <section class="tt-card mb-4" data-ops-risks>
            <div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi bi-shield-exclamation me-2" aria-hidden="true"></i>Top risks across services (${risks.length})</h2><p class="tt-card-subtitle">Derived from CMDB deadlines/compliance, vulnerabilities, KCS gaps, major incidents and open SLA breaches.</p></div></div>
            <div class="tt-card-body">
              ${risks.length ? `<div class="tt-report-list">${risks.map((r) => `<div class="tt-report-item" data-risk-type="${escapeHtml(r.type)}">${badge(label(r.severity), SEVERITY_TONE[r.severity] || 'secondary', 'bi-flag')} <span class="tt-report-item-main"><a href="${serviceHref(r.serviceId)}" class="fw-semibold">${escapeHtml(r.serviceName || '')}</a> · <strong>${escapeHtml(r.title || '')}</strong> <span class="text-body-secondary">${escapeHtml(r.detail || '')}</span></span></div>`).join('')}</div>` : '<span class="text-body-secondary small">No service risks detected in your visible scope.</span>'}
            </div>
          </section>

          <section class="tt-card mb-4" data-ops-risk-summary>
            <div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-pie-chart me-2" aria-hidden="true"></i>Reliability summary</h2></div>
            <div class="tt-card-body">
              <div class="d-flex flex-wrap gap-2 mb-3">
                ${badge(`${rc.high ?? 0} high risks`, 'danger', 'bi-exclamation-octagon')}
                ${badge(`${rc.medium ?? 0} medium risks`, 'warning', 'bi-exclamation-triangle')}
                ${badge(`${m.servicesKcsGap ?? 0} KCS gaps`, 'warning', 'bi-journal-x')}
                ${badge(`${m.servicesWithRisks ?? 0} service(s) with risks`, 'info', 'bi-diagram-3')}
              </div>
              <dl class="tt-info-list mb-0">
                <div class="tt-info-row"><dt>Customer satisfaction</dt><dd>${sat.responses ? `${escapeHtml(String(sat.satisfactionPercent))}% satisfied · ${escapeHtml(String(sat.averageScore))} / 5 avg · ${escapeHtml(String(sat.responses))} responses` : text(null, 'No feedback responses yet')}</dd></div>
                <div class="tt-info-row"><dt>Vulnerabilities</dt><dd>${badge(`${vuln.total ?? 0} findings`, 'warning', 'bi-shield-exclamation')} <span class="small text-body-secondary">${escapeHtml(String(vuln.bySeverity?.critical ?? 0))} critical · ${escapeHtml(String(vuln.bySeverity?.high ?? 0))} high · ${escapeHtml(String(vuln.affectedCiCount ?? 0))} affected CI(s)</span></dd></div>
                <div class="tt-info-row"><dt>Open incidents on hold</dt><dd>${text(m.onHoldIncidents ?? 0)}</dd></div>
              </dl>
            </div>
          </section>

          <section class="tt-card mb-4" data-ops-workload>
            <div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-people me-2" aria-hidden="true"></i>Support workload</h2></div>
            <div class="tt-card-body">
              ${groups.length ? `<div class="mb-3">${groups.map((g) => `<div class="mb-2" data-workload-group="${escapeHtml(g.groupId || 'unrouted')}"><div class="d-flex flex-wrap align-items-center justify-content-between gap-2 small"><span class="fw-semibold">${escapeHtml(g.groupName || 'Unrouted')}</span><span>${escapeHtml(String(g.open))} open${g.unassigned ? ` · ${escapeHtml(String(g.unassigned))} unassigned` : ''}${g.major ? ` · ${escapeHtml(String(g.major))} major` : ''}${g.onHold ? ` · ${escapeHtml(String(g.onHold))} on hold` : ''}</span></div><div class="tt-progress mt-1"><span style="width:${Math.round((g.open / maxGroup) * 100)}%"></span></div></div>`).join('')}</div>` : '<span class="text-body-secondary small">No open incidents in your visible scope.</span>'}
              ${assignees.length ? `<div class="small text-body-secondary">Top assignees: ${assignees.slice(0, 6).map((a) => `${escapeHtml(a.name)} (${escapeHtml(String(a.open))})`).join(' · ')}</div>` : ''}
            </div>
          </section>
        </div>

        <div class="col-xl-6">
          <section class="tt-card mb-4" data-ops-incidents>
            <div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi bi-exclamation-diamond me-2" aria-hidden="true"></i>Priority incidents (${incidents.length})</h2><p class="tt-card-subtitle">Major, SLA-breached, unassigned and high-priority open incidents linked to visible services.</p></div></div>
            ${incidents.length ? '<div class="tt-card-body tt-card-body-flush"><table id="ops-priority-incidents-table" aria-label="Priority incidents"></table></div>' : '<div class="tt-card-body"><span class="text-body-secondary small">No open incidents in your visible service scope.</span></div>'}
          </section>

          <section class="tt-card mb-4" data-ops-services>
            <div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-diagram-3 me-2" aria-hidden="true"></i>Service health (${services.length})</h2></div>
            ${services.length ? '<div class="tt-card-body tt-card-body-flush"><table id="ops-service-health-table" aria-label="Service health"></table></div>' : '<div class="tt-card-body"><span class="text-body-secondary small">No visible services.</span></div>'}
          </section>

          <section class="tt-card mb-4" data-ops-changes>
            <div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-arrow-left-right me-2" aria-hidden="true"></i>Active change pipeline (${changes.length})</h2></div>
            <div class="tt-card-body">
              ${changes.length ? `<div class="tt-report-list">${changes.map((c) => `<a class="tt-report-item" href="${hrefFor('changes', c.id)}"><span class="tt-report-item-main"><strong>${escapeHtml(c.reference || '')}</strong> · ${escapeHtml(c.title || '')} ${statusBadge(c.status)} <span class="text-body-secondary small">${c.plannedStart ? escapeHtml(formatDateTime(c.plannedStart, store.timezone())) : ''}</span></span><i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i></a>`).join('')}</div>` : '<span class="text-body-secondary small">No active changes linked to visible services.</span>'}
            </div>
          </section>
        </div>
      </div>
    </div>`;

  if (incidents.length) {
    initDataTable('#ops-priority-incidents-table', {
      data: incidents,
      entityLabel: 'priority incidents',
      search: false,
      pagination: incidents.length > 10,
      sortName: null,
      rowAttributes: (row) => ({ 'data-priority-incident': row.id, ...(row.majorIncident || row.breached ? { class: 'table-danger' } : {}) }),
      rowHref: (row) => hrefFor('incidents', row.id),
      columns: [
        {
          field: 'reference',
          title: 'Incident',
          sortable: true,
          formatter: (value, t) => `<a class="fw-semibold" href="${hrefFor('incidents', t.id)}"><span class="tt-mono">${escapeHtml(t.reference || '')}</span> - ${escapeHtml(t.title || '')}</a>`,
        },
        {
          field: 'priority',
          title: 'Priority',
          sortable: true,
          formatter: (value, t) => `<div>${badge(label(t.priority || 'medium'), t.priority === 'critical' ? 'danger' : t.priority === 'high' ? 'warning' : 'secondary', 'bi-flag')}</div><div class="mt-1">${statusBadge(t.status)}</div>`,
        },
        {
          field: 'groupName',
          title: 'Queue / owner',
          sortable: false,
          formatter: (value, t) => `${escapeHtml(t.groupName || 'Unrouted')}<div class="text-body-secondary">${t.assigneeName ? escapeHtml(t.assigneeName) : 'Unassigned'}</div>`,
        },
        {
          field: 'majorIncident',
          title: 'Flags',
          sortable: false,
          formatter: (value, t) => `${t.majorIncident ? badge('Major', 'danger', 'bi-exclamation-octagon-fill') : ''} ${t.breached ? badge('SLA breached', 'danger', 'bi-stopwatch') : ''}${!t.majorIncident && !t.breached && t.assigneeId === null ? badge('Unassigned', 'warning', 'bi-person-dash') : ''}`,
        },
      ],
    });
  }
  if (services.length) {
    initDataTable('#ops-service-health-table', {
      data: services,
      entityLabel: 'services',
      search: false,
      pagination: services.length > 10,
      sortName: null,
      rowAttributes: (row) => ({ 'data-ops-service': row.id }),
      rowHref: (row) => serviceHref(row.id),
      columns: [
        {
          field: 'name',
          title: 'Service',
          sortable: true,
          formatter: (value, s) => `<a class="fw-semibold" href="${serviceHref(s.id)}">${escapeHtml(s.name)}</a><div class="small text-body-secondary"><span class="tt-mono">${escapeHtml(s.ciNumber || '')}</span> - ${escapeHtml(label(s.criticality))} - ${escapeHtml(s.supportGroupName || 'No group')}</div>`,
        },
        {
          field: 'openIncidents',
          title: 'Open',
          sortable: true,
          formatter: (value, s) => `${escapeHtml(String(s.openIncidents ?? 0))} incidents${s.majorOpenIncidents ? ` <span class="text-danger">(${escapeHtml(String(s.majorOpenIncidents))} major)</span>` : ''}<div class="text-body-secondary">${escapeHtml(String(s.activeChanges ?? 0))} changes - ${escapeHtml(String(s.openProblems ?? 0))} problems</div>`,
        },
        {
          field: 'resolutionCompliance',
          title: 'SLO',
          sortable: true,
          formatter: (value, s) => pct(s.resolutionCompliance),
        },
        {
          field: 'satisfactionResponses',
          title: 'CSAT',
          sortable: true,
          formatter: (value, s) => (s.satisfactionResponses ? `${escapeHtml(String(s.satisfactionPercent))}% <span class="text-body-secondary">(${escapeHtml(String(s.satisfactionResponses))})</span>` : text(null, 'No CSAT')),
        },
        {
          field: 'vulnerabilityCount',
          title: 'Risks / vulns',
          sortable: true,
          formatter: (value, s) => `${s.riskCounts?.high ? badge(`${s.riskCounts.high} high`, 'danger', 'bi-exclamation-triangle') : ''} ${s.riskCounts?.medium ? badge(`${s.riskCounts.medium} med`, 'warning') : ''} <div class="text-body-secondary">${escapeHtml(String(s.vulnerabilityCount ?? 0))} vulnerabilities</div>`,
        },
      ],
    });
  }
}
