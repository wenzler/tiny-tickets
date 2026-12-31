/**
 * Cross-service operations dashboard: incident trends, major/escalation
 * priorities, SLA risk, support workload and service health for visible services.
 */
import { serviceDeskDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { renderShell } from './shell.js';
import { escapeHtml, badge, formatDateTime } from '../../core/dom.js';
import { pageErrorHtml } from '../page-error.js';
import { reportsTreeHtml } from '../reports-tree.js';
import { initDataTable } from '../table.js';
import { renderDecoration } from '../decoration.js';
import { priorityBadge, severityBadge, workflowStatusBadge } from '../decorators/operations.js';
import { renderCardHead } from '../components.js';
import { t } from '../../i18n/messages.js';
function label(v) { return String(v || '').replace(/_/g, ' '); }
function text(v, fallback = '-') { return v === null || v === undefined || v === '' ? `<span class="text-body-secondary">${escapeHtml(fallback)}</span>` : escapeHtml(String(v)); }
function hrefFor(type, id) {
  if (type === 'incidents') return `#/tickets/${encodeURIComponent(id)}`;
  if (type === 'changes') return `#/changes/${encodeURIComponent(id)}`;
  if (type === 'problems') return `#/problems/${encodeURIComponent(id)}`;
  if (type === 'serviceRequests') return `#/service-requests?open=${encodeURIComponent(id)}`;
  return '#/dashboard';
}
function serviceHref(id) { return `#/services/${encodeURIComponent(id)}`; }
function pct(v) { return v === null || v === undefined ? '-' : `${v}%`; }

export async function renderOperationsPage(navCtx) {
  const shell = renderShell({
    path: '/reports/operations',
    title: t('pages.operations.title'),
    subtitle: t('pages.operations.subtitle'),
    actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/services"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.operations.servicesAction'))}</a>`,
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.operations.loading'))}</div></div>`,
  });
  let d;
  try {
    d = await dataSource.getOperationsDashboard();
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.operations.unableLoad'));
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
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.operations.metricOpenIncidents'))}</span><span class="tt-stat-icon"><i class="bi bi-ticket-perforated"></i></span></div><div class="tt-stat-value">${escapeHtml(String(m.openIncidents ?? 0))}</div><div class="tt-stat-hint">${escapeHtml(t('pages.operations.openIncidentsHint', { major: m.majorOpenIncidents ?? 0, breached: m.breachedOpenIncidents ?? 0, unassigned: m.unassignedOpenIncidents ?? 0 }))}</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.operations.metricResolutionSlo', { year: new Date().getUTCFullYear() }))}</span><span class="tt-stat-icon"><i class="bi bi-stopwatch"></i></span></div><div class="tt-stat-value">${pct(slo.resolutionCompliance)}</div><div class="tt-stat-hint">${escapeHtml(t('pages.operations.sloHint', { total: slo.total ?? 0, response: pct(slo.responseCompliance), below: m.servicesBelowSlo90 ?? 0 }))}</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.operations.metricRiskExposure'))}</span><span class="tt-stat-icon"><i class="bi bi-exclamation-triangle"></i></span></div><div class="tt-stat-value">${escapeHtml(String(rc.high ?? 0))}</div><div class="tt-stat-hint">${escapeHtml(t('pages.operations.riskExposureHint', { services: m.services ?? 0, high: rc.high ?? 0, medium: rc.medium ?? 0, vulnerabilities: vuln.total ?? 0 }))}</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.operations.metricChangeLoad'))}</span><span class="tt-stat-icon"><i class="bi bi-arrow-left-right"></i></span></div><div class="tt-stat-value">${escapeHtml(String(m.activeChanges ?? 0))}</div><div class="tt-stat-hint">${escapeHtml(t('pages.operations.changeLoadHint', { problems: m.openProblems ?? 0, requests: m.openServiceRequests ?? 0 }))}</div></div></div>
      </div>

      <div class="row g-4">
        <div class="col-xl-6">
          <section class="tt-card mb-4" data-ops-risks>
            ${renderCardHead({ titleHtml: `<i class="bi bi-shield-exclamation me-2" aria-hidden="true"></i>${escapeHtml(t('pages.operations.risksTitle', { count: risks.length }))}`, subtitleHtml: escapeHtml(t('pages.operations.risksSubtitle')) })}
            <div class="tt-card-body">
              ${risks.length ? `<div class="tt-report-list">${risks.map((r) => `<div class="tt-report-item" data-risk-type="${escapeHtml(r.type)}">${renderDecoration(severityBadge(r.severity))} <span class="tt-report-item-main"><a href="${serviceHref(r.serviceId)}" class="fw-semibold">${escapeHtml(r.serviceName || '')}</a> - <strong>${escapeHtml(r.title || '')}</strong> <span class="text-body-secondary">${escapeHtml(r.detail || '')}</span></span></div>`).join('')}</div>` : `<span class="text-body-secondary small">${escapeHtml(t('pages.operations.risksEmpty'))}</span>`}
            </div>
          </section>

          <section class="tt-card mb-4" data-ops-risk-summary>
            ${renderCardHead({ titleHtml: `<i class="bi bi-pie-chart me-2" aria-hidden="true"></i>${escapeHtml(t('pages.operations.reliabilityTitle'))}` })}
            <div class="tt-card-body">
              <div class="d-flex flex-wrap gap-2 mb-3">
                ${badge(t('pages.operations.highRisks', { count: rc.high ?? 0 }), 'danger', 'bi-exclamation-octagon')}
                ${badge(t('pages.operations.mediumRisks', { count: rc.medium ?? 0 }), 'warning', 'bi-exclamation-triangle')}
                ${badge(t('pages.operations.kcsGaps', { count: m.servicesKcsGap ?? 0 }), 'warning', 'bi-journal-x')}
                ${badge(t('pages.operations.servicesWithRisks', { count: m.servicesWithRisks ?? 0 }), 'info', 'bi-diagram-3')}
              </div>
              <dl class="tt-info-list mb-0">
                <div class="tt-info-row"><dt>${escapeHtml(t('pages.operations.customerSatisfaction'))}</dt><dd>${sat.responses ? escapeHtml(t('pages.operations.satisfactionSummary', { percent: sat.satisfactionPercent, average: sat.averageScore, responses: sat.responses })) : text(null, t('pages.operations.noFeedback'))}</dd></div>
                <div class="tt-info-row"><dt>${escapeHtml(t('pages.operations.vulnerabilities'))}</dt><dd>${badge(t('pages.operations.findingCount', { count: vuln.total ?? 0 }), 'warning', 'bi-shield-exclamation')} <span class="small text-body-secondary">${escapeHtml(t('pages.operations.vulnBreakdown', { critical: vuln.bySeverity?.critical ?? 0, high: vuln.bySeverity?.high ?? 0, affected: vuln.affectedCiCount ?? 0 }))}</span></dd></div>
                <div class="tt-info-row"><dt>${escapeHtml(t('pages.operations.onHoldIncidents'))}</dt><dd>${text(m.onHoldIncidents ?? 0)}</dd></div>
              </dl>
            </div>
          </section>

          <section class="tt-card mb-4" data-ops-workload>
            ${renderCardHead({ titleHtml: `<i class="bi bi-people me-2" aria-hidden="true"></i>${escapeHtml(t('pages.operations.workloadTitle'))}` })}
            <div class="tt-card-body">
              ${groups.length ? `<div class="mb-3">${groups.map((g) => `<div class="mb-2" data-workload-group="${escapeHtml(g.groupId || 'unrouted')}"><div class="d-flex flex-wrap align-items-center justify-content-between gap-2 small"><span class="fw-semibold">${escapeHtml(g.groupName || t('pages.tickets.unrouted'))}</span><span>${escapeHtml(t('pages.operations.groupOpen', { count: g.open }))}${g.unassigned ? ` - ${escapeHtml(t('pages.operations.groupUnassigned', { count: g.unassigned }))}` : ''}${g.major ? ` - ${escapeHtml(t('pages.operations.groupMajor', { count: g.major }))}` : ''}${g.onHold ? ` - ${escapeHtml(t('pages.operations.groupOnHold', { count: g.onHold }))}` : ''}</span></div><div class="tt-progress mt-1"><span style="width:${Math.round((g.open / maxGroup) * 100)}%"></span></div></div>`).join('')}</div>` : `<span class="text-body-secondary small">${escapeHtml(t('pages.operations.workloadEmpty'))}</span>`}
              ${assignees.length ? `<div class="small text-body-secondary">${escapeHtml(t('pages.operations.topAssignees'))} ${assignees.slice(0, 6).map((a) => `${escapeHtml(a.name)} (${escapeHtml(String(a.open))})`).join(' - ')}</div>` : ''}
            </div>
          </section>
        </div>

        <div class="col-xl-6">
          <section class="tt-card tt-table-card mb-4" data-ops-incidents>
            ${renderCardHead({ titleHtml: `<i class="bi bi-exclamation-diamond me-2" aria-hidden="true"></i>${escapeHtml(t('pages.operations.priorityIncidentsTitle', { count: incidents.length }))}`, subtitleHtml: escapeHtml(t('pages.operations.priorityIncidentsSubtitle')) })}
            ${incidents.length ? `<div class="tt-card-body tt-card-body-flush"><table id="ops-priority-incidents-table" aria-label="${escapeHtml(t('pages.operations.priorityIncidentsAria'))}"></table></div>` : `<div class="tt-card-body"><span class="text-body-secondary small">${escapeHtml(t('pages.operations.priorityIncidentsEmpty'))}</span></div>`}
          </section>

          <section class="tt-card tt-table-card mb-4" data-ops-services>
            ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3 me-2" aria-hidden="true"></i>${escapeHtml(t('pages.operations.serviceHealthTitle', { count: services.length }))}` })}
            ${services.length ? `<div class="tt-card-body tt-card-body-flush"><table id="ops-service-health-table" aria-label="${escapeHtml(t('pages.operations.serviceHealthAria'))}"></table></div>` : `<div class="tt-card-body"><span class="text-body-secondary small">${escapeHtml(t('pages.operations.serviceHealthEmpty'))}</span></div>`}
          </section>

          <section class="tt-card mb-4" data-ops-changes>
            ${renderCardHead({ titleHtml: `<i class="bi bi-arrow-left-right me-2" aria-hidden="true"></i>${escapeHtml(t('pages.operations.activeChangesTitle', { count: changes.length }))}` })}
            <div class="tt-card-body">
              ${changes.length ? `<div class="tt-report-list">${changes.map((c) => `<a class="tt-report-item" href="${hrefFor('changes', c.id)}"><span class="tt-report-item-main"><strong>${escapeHtml(c.reference || '')}</strong> - ${escapeHtml(c.title || '')} ${renderDecoration(workflowStatusBadge(c.status))} <span class="text-body-secondary small">${c.plannedStart ? escapeHtml(formatDateTime(c.plannedStart, store.timezone())) : ''}</span></span><i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i></a>`).join('')}</div>` : `<span class="text-body-secondary small">${escapeHtml(t('pages.operations.activeChangesEmpty'))}</span>`}
            </div>
          </section>
        </div>
      </div>
    </div>`;

  if (incidents.length) {
    initDataTable('#ops-priority-incidents-table', {
      data: incidents,
      entityLabel: t('pages.operations.priorityIncidentsEntity'),
      search: false,
      pagination: incidents.length > 10,
      sortName: null,
      rowAttributes: (row) => ({ 'data-priority-incident': row.id, ...(row.majorIncident || row.breached ? { class: 'table-danger' } : {}) }),
      rowHref: (row) => hrefFor('incidents', row.id),
      columns: [
        {
          field: 'reference',
          title: t('pages.tickets.colIncident'),
          sortable: true,
          formatter: (value, row) => `<a class="fw-semibold" href="${hrefFor('incidents', row.id)}"><span class="tt-mono">${escapeHtml(row.reference || '')}</span> - ${escapeHtml(row.title || '')}</a>`,
        },
        {
          field: 'priority',
          title: t('pages.tickets.priority'),
          sortable: true,
          formatter: (value, row) => `<div>${renderDecoration(priorityBadge(row.priority || 'medium'))}</div><div class="mt-1">${renderDecoration(workflowStatusBadge(row.status))}</div>`,
        },
        {
          field: 'groupName',
          title: t('pages.operations.colQueueOwner'),
          sortable: false,
          formatter: (value, row) => `${escapeHtml(row.groupName || t('pages.tickets.unrouted'))}<div class="text-body-secondary">${row.assigneeName ? escapeHtml(row.assigneeName) : escapeHtml(t('pages.tickets.unassigned'))}</div>`,
        },
        {
          field: 'majorIncident',
          title: t('pages.operations.colFlags'),
          sortable: false,
          formatter: (value, row) => `${row.majorIncident ? badge(t('pages.operations.majorBadge'), 'danger', 'bi-exclamation-octagon-fill') : ''} ${row.breached ? badge(t('pages.operations.slaBreached'), 'danger', 'bi-stopwatch') : ''}${!row.majorIncident && !row.breached && row.assigneeId === null ? badge(t('pages.tickets.unassigned'), 'warning', 'bi-person-dash') : ''}`,
        },
      ],
    });
  }
  if (services.length) {
    initDataTable('#ops-service-health-table', {
      data: services,
      entityLabel: t('pages.operations.servicesEntity'),
      search: false,
      pagination: services.length > 10,
      sortName: null,
      rowAttributes: (row) => ({ 'data-ops-service': row.id }),
      rowHref: (row) => serviceHref(row.id),
      columns: [
        {
          field: 'name',
          title: t('domain.asset.type.service'),
          sortable: true,
          formatter: (value, s) => `<a class="fw-semibold" href="${serviceHref(s.id)}">${escapeHtml(s.name)}</a><div class="small text-body-secondary"><span class="tt-mono">${escapeHtml(s.ciNumber || '')}</span> - ${escapeHtml(label(s.criticality))} - ${escapeHtml(s.supportGroupName || t('pages.operations.noGroup'))}</div>`,
        },
        {
          field: 'openIncidents',
          title: t('pages.problems.tabOpen'),
          sortable: true,
          formatter: (value, s) => `${escapeHtml(t('pages.operations.incidentsCount', { count: s.openIncidents ?? 0 }))}${s.majorOpenIncidents ? ` <span class="text-danger">${escapeHtml(t('pages.operations.majorInParens', { count: s.majorOpenIncidents }))}</span>` : ''}<div class="text-body-secondary">${escapeHtml(t('pages.operations.serviceRowActivity', { changes: s.activeChanges ?? 0, problems: s.openProblems ?? 0 }))}</div>`,
        },
        {
          field: 'resolutionCompliance',
          title: t('pages.operations.colSlo'),
          sortable: true,
          formatter: (value, s) => pct(s.resolutionCompliance),
        },
        {
          field: 'satisfactionResponses',
          title: t('pages.operations.colCsat'),
          sortable: true,
          formatter: (value, s) => (s.satisfactionResponses ? `${escapeHtml(String(s.satisfactionPercent))}% <span class="text-body-secondary">(${escapeHtml(String(s.satisfactionResponses))})</span>` : text(null, t('pages.operations.noCsat'))),
        },
        {
          field: 'vulnerabilityCount',
          title: t('pages.operations.colRisksVulns'),
          sortable: true,
          formatter: (value, s) => `${s.riskCounts?.high ? badge(t('pages.operations.highCount', { count: s.riskCounts.high }), 'danger', 'bi-exclamation-triangle') : ''} ${s.riskCounts?.medium ? badge(t('pages.operations.medCount', { count: s.riskCounts.medium }), 'warning') : ''} <div class="text-body-secondary">${escapeHtml(t('pages.operations.vulnCount', { count: s.vulnerabilityCount ?? 0 }))}</div>`,
        },
      ],
    });
  }
}
