/**
 * Service profile workspace: service-centric read view for service managers,
 * operations, product-area/portfolio roles. Composes live CMDB, SLA, incident,
 * change, problem, request, knowledge, CSAT, vulnerability and improvement data.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, formatDateTime, toast } from '../core/dom.js';
import { openFormModal } from '../ui/modal.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { initDataTable } from '../ui/table.js';

const SEVERITY_TONE = { high: 'danger', critical: 'danger', medium: 'warning', low: 'info' };
const CRITICALITY_TONE = { critical: 'danger', high: 'warning', medium: 'info', low: 'secondary' };
const STATUS_TONE = {
  new: 'info', assigned: 'info', in_progress: 'primary', on_hold: 'warning', resolved: 'success', closed: 'secondary', cancelled: 'secondary',
  draft: 'secondary', submitted: 'info', approved: 'success', rejected: 'danger', completed: 'success', failed: 'danger',
  identified: 'info', known_error: 'warning', open: 'warning', fulfilled: 'success', archived: 'secondary', in_review: 'info', published: 'success',
};

function text(value, fallback = '-') {
  return value === null || value === undefined || value === '' ? `<span class="text-body-secondary">${escapeHtml(fallback)}</span>` : escapeHtml(String(value));
}
function label(value) { return String(value || '').replace(/_/g, ' '); }
function statusBadge(status, toneMap = STATUS_TONE, icon = 'bi-circle') {
  const key = String(status || '');
  return badge(label(key) || 'unknown', toneMap[key] || 'secondary', icon);
}
function assetHref(id) {
  return `#/${store.can('app:tiny_tickets:assets.view') ? 'configuration' : 'my-cis'}?view=${encodeURIComponent(id)}`;
}
function serviceHref(id) { return `#/services/${encodeURIComponent(id)}`; }
function itemHref(type, id) {
  if (type === 'incidents') return `#/tickets/${encodeURIComponent(id)}`;
  if (type === 'changes') return `#/changes/${encodeURIComponent(id)}`;
  if (type === 'problems') return `#/problems/${encodeURIComponent(id)}`;
  if (type === 'serviceRequests') return `#/service-requests?open=${encodeURIComponent(id)}`;
  return '#/dashboard';
}
function percent(value) { return value === null || value === undefined ? '-' : `${value}%`; }
function infoRow(title, valueHtml) {
  return `<div class="tt-info-row"><dt>${escapeHtml(title)}</dt><dd>${valueHtml}</dd></div>`;
}

export async function renderServicesPage(navCtx) {
  const canManage = store.can('app:tiny_tickets:assets.manage');
  const shell = renderShell({
    path: '/services',
    title: 'Services',
    subtitle: 'Service-centric profiles combining ownership, commitments, operations, risk, customer contracts and improvement.',
    actionsHtml: `${canManage ? '<button type="button" class="btn btn-primary" data-action="new-service"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New service</button>' : ''}<a class="btn btn-outline-secondary btn-sm" href="#/reports"><i class="bi bi-graph-up-arrow me-1" aria-hidden="true"></i>Service reports</a>`,
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading services...</div></div>',
  });
  let data;
  try {
    data = await dataSource.listServiceProfiles();
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load services');
    return;
  }
  if (!navCtx.isCurrent()) return;
  const items = Array.isArray(data?.items) ? data.items : [];
  if (!items.length) {
    shell.contentEl.innerHTML = `<div class="tt-empty text-center py-5" data-service-profile-list><i class="bi bi-diagram-3 fs-1 d-block mb-2" aria-hidden="true"></i><div class="fw-semibold mb-1">No service profiles visible</div><div class="small text-body-secondary">Service CIs owned by you or covered by your asset scope appear here.</div>${canManage ? '<button type="button" class="btn btn-primary mt-3" data-action="new-service"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>New service</button>' : ''}</div>`;
  } else {
    shell.contentEl.innerHTML = `
    <section class="tt-card tt-table-card" data-service-profile-list aria-label="Services list">
      <div class="tt-card-body tt-card-body-flush">
        <table id="services-table" aria-label="Services"></table>
      </div>
    </section>`;
    initDataTable('#services-table', {
      data: items,
      tableClass: 'tt-table-stack',
      entityLabel: 'services',
      searchPlaceholder: 'Search services...',
      pagination: items.length > 10,
      rowAttributes: (row) => ({ 'data-service-id': row.id, 'data-service-row': row.id }),
      rowHref: (row) => serviceHref(row.id),
      columns: [
        {
          field: 'name',
          title: 'Service',
          sortable: true,
          class: 'tt-col-service',
          formatter: (value, s) => `<div data-service-card="${escapeHtml(s.id)}">
            <a class="fw-semibold" href="${serviceHref(s.id)}">${escapeHtml(s.name)}</a>
            <div class="tt-cell-sub"><span class="tt-mono">${escapeHtml(s.ciNumber)}</span> &middot; ${badge(label(s.criticality), CRITICALITY_TONE[s.criticality] || 'secondary')} ${badge(label(s.environment), 'secondary')} ${badge(label(s.lifecycleStatus), s.lifecycleStatus === 'active' ? 'success' : 'secondary')}</div>
          </div>`,
        },
        {
          field: 'ownerName',
          title: 'Ownership',
          sortable: true,
          class: 'tt-col-owner',
          formatter: (value, s) => `${s.ownerName ? escapeHtml(s.ownerName) : '<span class="text-body-secondary">Unassigned</span>'}
            <div class="tt-cell-sub">${escapeHtml(s.supportGroupName || 'No support group')}</div>`,
        },
        {
          field: 'openIncidents',
          title: 'Health',
          sortable: true,
          class: 'tt-col-health',
          formatter: (value, s) => `Open incidents <strong>${escapeHtml(String(s.openIncidents ?? 0))}</strong>
            <div class="tt-cell-sub">Changes ${escapeHtml(String(s.activeChanges ?? 0))} &middot; Problems ${escapeHtml(String(s.openProblems ?? 0))} &middot; Requests ${escapeHtml(String(s.openServiceRequests ?? 0))}</div>`,
        },
        {
          field: 'resolutionCompliance',
          title: 'SLO / CSAT',
          sortable: true,
          class: 'tt-col-slo',
          formatter: (value, s) => `Resolution SLO <strong>${percent(s.resolutionCompliance)}</strong>
            <div class="tt-cell-sub">${s.satisfactionResponses ? `${escapeHtml(String(s.satisfactionPercent))}% satisfied &middot; ${escapeHtml(String(s.satisfactionResponses))} response${s.satisfactionResponses === 1 ? '' : 's'}` : 'No CSAT responses yet'}</div>`,
        },
        {
          field: 'vulnerabilityCount',
          title: 'Exposure',
          sortable: true,
          class: 'tt-col-exposure',
          formatter: (value, s) => `${s.vulnerabilityCount ? badge(`${s.vulnerabilityCount} vulnerability finding${s.vulnerabilityCount === 1 ? '' : 's'}`, 'warning', 'bi-shield-exclamation') : '<span class="text-body-secondary">No vulnerability findings</span>'}${s.kcsMissingCoverage ? ` <div class="mt-1">${badge('KCS gap', 'warning', 'bi-journal-x')}</div>` : ''}`,
        },
      ],
    });
  }
  shell.app.addEventListener('click', async (event) => {
    if (!event.target.closest('[data-action="new-service"]')) return;
    try {
      const created = await openFormModal({
        title: 'New service',
        formName: 'asset',
        size: 'modal-xl',
        values: { type: 'service', lifecycleStatus: 'active', criticality: 'medium', environment: 'production', ownerId: store.state.user?.id || '' },
        submitLabel: 'Create service',
        busyLabel: 'Creating service...',
        onSubmit: (values) => dataSource.createAsset(values),
      });
      if (created?.id) {
        toast(`${created.ciNumber || 'Service'} - ${created.name || 'Service'} created.`, { type: 'success', title: 'Service created' });
        window.location.hash = `#/services/${encodeURIComponent(created.id)}`;
      }
    } catch (error) {
      toast(error.message || 'Unable to create the service.', { type: 'danger', title: 'Create failed' });
    }
  });

}

export async function renderServiceProfilePage(navCtx) {
  const id = navCtx.params?.id || navCtx.query?.id || '';
  const shell = renderShell({
    path: '/services',
    title: 'Service profile',
    subtitle: 'Loading service profile...',
    actionsHtml: '<a class="btn btn-outline-secondary btn-sm" href="#/services"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Services</a>',
    contentHtml: '<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Loading service profile...</div></div>',
  });
  if (!id) {
    shell.contentEl.innerHTML = pageErrorHtml({ message: 'Select a service from the services list.' }, 'No service selected');
    return;
  }
  let p;
  try {
    p = await dataSource.getServiceProfile(id);
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to load service profile');
    return;
  }
  if (!navCtx.isCurrent()) return;
  const s = p.service || {};
  const c = p.counts || {};
  const cur = p.years?.[p.trend?.currentYear] || {};
  const last = p.years?.[p.trend?.lastYear] || {};
  const sat = p.satisfaction || {};
  const vulns = p.vulnerabilities?.summary || {};
  const sev = vulns.bySeverity || {};
  const commitments = p.commitments || {};
  const contract = commitments.contract;
  const risks = Array.isArray(p.risks) ? p.risks : [];
  const actions = Array.isArray(p.improvementActions) ? p.improvementActions : [];
  const dependencies = p.dependencies || { dependsOn: [], dependents: [] };
  const backlog = p.backlog || {};
  const recent = p.recent || {};
  shell.setHeader({
    title: s.name || 'Service profile',
    subtitle: `${s.ciNumber || ''} - service profile and ownership workspace`,
    actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/services"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Services</a> <a class="btn btn-outline-secondary btn-sm" href="${assetHref(s.id || id)}"><i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>Open CI</a> <a class="btn btn-outline-secondary btn-sm" href="#/reports?serviceId=${encodeURIComponent(s.id || id)}"><i class="bi bi-graph-up-arrow me-1" aria-hidden="true"></i>Service report</a>`,
  });
  const dependencyList = (items) => items.length
    ? `<div class="tt-report-list">${items.map((a) => `<a class="tt-report-item" href="${a.type === 'service' ? serviceHref(a.id) : assetHref(a.id)}"><span class="tt-report-item-main"><strong>${escapeHtml(a.ciNumber)}</strong> &middot; ${escapeHtml(a.name)} <span class="text-body-secondary">(${escapeHtml(label(a.type))}, ${escapeHtml(label(a.criticality))}, ${escapeHtml(label(a.lifecycleStatus))})</span></span><i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i></a>`).join('')}</div>`
    : '<span class="text-body-secondary small">None</span>';
  const backlogSection = (title, key) => {
    const rows = Array.isArray(backlog[key]) ? backlog[key] : [];
    return `<div class="tt-card mb-3"><div class="tt-card-head"><h2 class="tt-card-title">${escapeHtml(title)} (${rows.length})</h2></div><div class="tt-card-body">${rows.length ? `<div class="tt-report-list">${rows.map((x) => `<a class="tt-report-item" href="${itemHref(key, x.id)}"><span class="tt-report-item-main"><strong>${escapeHtml(x.reference || x.id)}</strong> &middot; ${escapeHtml(x.title || '')} ${statusBadge(x.status)}</span><i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i></a>`).join('')}</div>` : '<span class="text-body-secondary small">None</span>'}</div></div>`;
  };
  const recentSection = (title, key) => {
    const rows = Array.isArray(recent[key]) ? recent[key] : [];
    return `<div class="tt-card mb-3"><div class="tt-card-head"><h2 class="tt-card-title">${escapeHtml(title)} (${rows.length})</h2></div><div class="tt-card-body">${rows.length ? `<div class="tt-report-list">${rows.map((x) => `<a class="tt-report-item" href="${itemHref(key, x.id)}"><span class="tt-report-item-main"><strong>${escapeHtml(x.reference || x.id)}</strong> &middot; ${escapeHtml(x.title || '')} ${x.status ? statusBadge(x.status) : ''}${x.updatedAt ? ` <span class="text-body-secondary small">${escapeHtml(formatDateTime(x.updatedAt, store.timezone()))}</span>` : ''}</span><i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i></a>`).join('')}</div>` : '<span class="text-body-secondary small">None</span>'}</div></div>`;
  };

  shell.contentEl.innerHTML = `
    <div data-service-profile data-service-id="${escapeHtml(s.id || id)}">
      <div class="tt-card mb-4">
        <div class="tt-card-body">
          <div class="d-flex flex-wrap align-items-start justify-content-between gap-3">
            <div>
              <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <span class="tt-mono">${escapeHtml(s.ciNumber || '')}</span>
                ${badge(label(s.criticality || 'medium'), CRITICALITY_TONE[s.criticality] || 'secondary', 'bi-exclamation-diamond')}
                ${badge(label(s.environment || 'production'), 'secondary', 'bi-hdd-network')}
                ${badge(label(s.lifecycleStatus || 'active'), s.lifecycleStatus === 'active' ? 'success' : 'secondary', 'bi-check-circle')}
                ${s.category ? badge(label(s.category), 'info') : ''}
              </div>
              <div class="text-body-secondary">${escapeHtml(s.description || 'No description recorded.')}</div>
              <dl class="tt-info-list mt-3 mb-0">
                ${infoRow('Service owner', s.owner ? `${escapeHtml(s.owner.name)} <span class="text-body-secondary small">${escapeHtml(s.owner.email || '')}</span>` : text(null, 'Unassigned'))}
                ${infoRow('Support group', s.supportGroup ? `${escapeHtml(s.supportGroup.name)} <span class="tt-mono small text-body-secondary">${escapeHtml(s.supportGroup.code || '')}</span>` : text(null, 'None'))}
                ${infoRow('Location', text([s.location, s.country].filter(Boolean).join(', ')))}
                ${infoRow('Customer organisation', commitments.customerOrganisation ? escapeHtml(commitments.customerOrganisation.name) : text(null))}
                ${infoRow('Site', commitments.site ? `${escapeHtml(commitments.site.name)}${commitments.site.location ? ' &middot; ' + escapeHtml(commitments.site.location) : ''}` : text(null))}
              </dl>
            </div>
          </div>
        </div>
      </div>

      <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Open incidents</span><span class="tt-stat-icon"><i class="bi bi-ticket-perforated"></i></span></div><div class="tt-stat-value">${escapeHtml(String(c.openIncidents ?? 0))}</div><div class="tt-stat-hint">${escapeHtml(String(c.incidentsTotal ?? 0))} total linked incidents</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Resolution SLO</span><span class="tt-stat-icon"><i class="bi bi-stopwatch"></i></span></div><div class="tt-stat-value">${percent(cur.resolutionCompliance)}</div><div class="tt-stat-hint">${escapeHtml(String(cur.total ?? 0))} incidents in ${escapeHtml(String(p.trend?.currentYear ?? ''))} - last year ${percent(last.resolutionCompliance)}</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Customer satisfaction</span><span class="tt-stat-icon"><i class="bi bi-emoji-smile"></i></span></div><div class="tt-stat-value">${sat.responses ? `${escapeHtml(String(sat.satisfactionPercent))}%` : '-'}</div><div class="tt-stat-hint">${sat.responses ? `${escapeHtml(String(sat.averageScore))} / 5 average - ${escapeHtml(String(sat.responses))} response${sat.responses === 1 ? '' : 's'}` : 'No feedback responses yet'}</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">Vulnerability findings</span><span class="tt-stat-icon"><i class="bi bi-shield-exclamation"></i></span></div><div class="tt-stat-value">${escapeHtml(String(vulns.total ?? 0))}</div><div class="tt-stat-hint">${escapeHtml(String(sev.critical ?? 0))} critical, ${escapeHtml(String(sev.high ?? 0))} high, ${escapeHtml(String(vulns.affectedCiCount ?? 0))} affected CI${(vulns.affectedCiCount ?? 0) === 1 ? '' : 's'}</div></div></div>
      </div>

      <div class="row g-4">
        <div class="col-xl-6">
          <section class="tt-card mb-4" data-profile-risks>
            <div class="tt-card-head"><div><h2 class="tt-card-title"><i class="bi bi-exclamation-triangle me-2" aria-hidden="true"></i>Attention &amp; risks (${risks.length})</h2><p class="tt-card-subtitle">Live signals from CMDB dates, compliance, vulnerabilities, SLA and knowledge coverage.</p></div></div>
            <div class="tt-card-body">
              ${risks.length ? `<div class="tt-report-list">${risks.map((r) => `<div class="tt-report-item" data-risk-type="${escapeHtml(r.type)}">${badge(label(r.severity), SEVERITY_TONE[r.severity] || 'secondary', 'bi-flag')} <span class="tt-report-item-main"><strong>${escapeHtml(r.title)}</strong> <span class="text-body-secondary">${escapeHtml(r.detail || '')}</span></span></div>`).join('')}</div>` : '<span class="text-body-secondary small">No attention items detected.</span>'}
            </div>
          </section>

          <section class="tt-card mb-4" data-profile-commitments>
            <div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-file-earmark-check me-2" aria-hidden="true"></i>Commitments &amp; contract</h2></div>
            <div class="tt-card-body">
              <dl class="tt-info-list mb-0">
                ${infoRow('SLA level', p.slaLevel ? `${escapeHtml(p.slaLevel.name)} &middot; ${escapeHtml(String(p.slaLevel.responseMinutes))}m response / ${escapeHtml(String(p.slaLevel.resolutionMinutes))}m resolution${p.slaLevel.availabilityTarget ? ' &middot; ' + escapeHtml(p.slaLevel.availabilityTarget) : ''}` : text(null, 'Not configured'))}
                ${infoRow('Service hours', text(commitments.serviceHoursLabel || commitments.serviceHours))}
                ${infoRow('Availability target', text(commitments.availabilityTargetLabel || commitments.availabilityTarget))}
                ${infoRow('Contract', contract ? `${escapeHtml(contract.name)} <span class="tt-mono small">${escapeHtml(contract.reference)}</span> ${badge(label(contract.status), contract.status === 'active' ? 'success' : 'secondary')}` : text(null, 'No contract linked'))}
                ${contract ? infoRow('Contract hours / target', `${text(contract.serviceHoursLabel || contract.serviceHours)} &middot; ${text(contract.availabilityTargetLabel || contract.availabilityTarget)}`) : ''}
                ${contract && (contract.incidentResponseMinutes || contract.incidentResolutionMinutes) ? infoRow('Contract SLA override', `Response ${escapeHtml(String(contract.incidentResponseMinutes ?? '-'))} min &middot; Resolution ${escapeHtml(String(contract.incidentResolutionMinutes ?? '-'))} min`) : ''}
                ${commitments.site ? infoRow('Site hours', text(commitments.site.serviceHours)) : ''}
              </dl>
            </div>
          </section>

          <section class="tt-card mb-4" data-profile-dependencies>
            <div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-diagram-2 me-2" aria-hidden="true"></i>Dependencies</h2></div>
            <div class="tt-card-body">
              <div class="small fw-semibold mb-1">Depends on (${dependencies.dependsOn?.length || 0})</div>
              ${dependencyList(dependencies.dependsOn || [])}
              <div class="small fw-semibold mt-3 mb-1">Used by / dependents (${dependencies.dependents?.length || 0})</div>
              ${dependencyList(dependencies.dependents || [])}
            </div>
          </section>

          <section class="tt-card mb-4" data-profile-vulnerabilities>
            <div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-shield-exclamation me-2" aria-hidden="true"></i>Vulnerabilities (service + dependencies)</h2></div>
            <div class="tt-card-body">
              ${(p.vulnerabilities?.findings || []).length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th>CVE</th><th>Severity</th><th>CI</th><th>Summary</th></tr></thead><tbody>${(p.vulnerabilities.findings || []).slice(0, 12).map((f) => `<tr><td class="tt-mono">${escapeHtml(f.cveId)}</td><td>${badge(`${label(f.severity)}${f.cvssScore !== null && f.cvssScore !== undefined ? ' - ' + Number(f.cvssScore).toFixed(1) : ''}`, SEVERITY_TONE[f.severity] || 'secondary', 'bi-shield-exclamation')}</td><td><a href="${assetHref(f.asset.id)}"><span class="tt-mono">${escapeHtml(f.asset.ciNumber)}</span> &middot; ${escapeHtml(f.asset.name)}</a></td><td class="small">${escapeHtml(f.title || '')}</td></tr>`).join('')}</tbody></table></div>` : '<span class="text-body-secondary small">No vulnerability findings match this service or its dependencies.</span>'}
            </div>
          </section>
        </div>

        <div class="col-xl-6">
          <section class="tt-card mb-4" data-profile-kcs>
            <div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-journal-bookmark me-2" aria-hidden="true"></i>Knowledge &amp; PIRs</h2></div>
            <div class="tt-card-body">
              <div class="small mb-2">${p.kcs?.missingCoverage ? badge('Missing KCS coverage', 'danger', 'bi-exclamation-triangle') : badge('Published knowledge covers this service', 'success', 'bi-check-circle')} <span class="text-body-secondary">${escapeHtml(String(c.knowledgePublished ?? 0))} published &middot; ${escapeHtml(String(c.knowledgeDraft ?? 0))} draft/in review</span></div>
              ${(p.kcs?.published || []).length ? `<div class="tt-report-list mb-2">${p.kcs.published.slice(0, 5).map((k) => `<a class="tt-report-item" href="#/knowledge"><span class="tt-report-item-main"><span class="tt-mono">${escapeHtml(k.reference || '')}</span> &middot; ${escapeHtml(k.title)}</span><i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i></a>`).join('')}</div>` : ''}
              <div class="small fw-semibold mb-1">Linked post-incident reviews (${(recent.pirs || []).length})</div>
              ${(recent.pirs || []).length ? `<div class="tt-report-list">${recent.pirs.map((pir) => `<a class="tt-report-item" href="#/improvement"><span class="tt-report-item-main"><strong>${escapeHtml(pir.title || 'PIR')}</strong> ${statusBadge(pir.status)} ${pir.ticketNumber ? `<span class="tt-mono small text-body-secondary">${escapeHtml(pir.ticketNumber)}</span>` : ''}</span><i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i></a>`).join('')}</div>` : '<span class="text-body-secondary small">No linked PIRs.</span>'}
            </div>
          </section>

          <section class="tt-card mb-4" data-profile-actions>
            <div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-clipboard2-check me-2" aria-hidden="true"></i>Improvement actions (${actions.length})</h2></div>
            <div class="tt-card-body">
              ${actions.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th>Action</th><th>Owner</th><th>Status</th><th>Due</th></tr></thead><tbody>${actions.map((a) => `<tr class="${a.overdue ? 'table-danger' : ''}"><td><div class="fw-semibold small">${escapeHtml(a.title)}</div><div class="small text-body-secondary">${escapeHtml(a.sourceLabel || label(a.sourceType))}</div></td><td class="small">${text(a.ownerName, 'Unassigned')}</td><td>${statusBadge(a.status, { open: 'warning', in_progress: 'info', done: 'success', cancelled: 'secondary' })}</td><td class="small">${escapeHtml(a.dueDate || '-')}${a.overdue ? '<div class="text-danger">Overdue</div>' : ''}</td></tr>`).join('')}</tbody></table></div>` : '<span class="text-body-secondary small">No improvement actions linked to this service yet.</span>'}
            </div>
          </section>

          <section class="tt-card mb-4" data-profile-backlog>
            <div class="tt-card-head"><h2 class="tt-card-title"><i class="bi bi-list-task me-2" aria-hidden="true"></i>Current backlog &amp; recent activity</h2></div>
            <div class="tt-card-body">
              <div class="small text-body-secondary mb-2">Open incidents ${escapeHtml(String(c.openIncidents ?? 0))} &middot; Active changes ${escapeHtml(String(c.activeChanges ?? 0))} &middot; Open problems ${escapeHtml(String(c.openProblems ?? 0))} &middot; Open requests ${escapeHtml(String(c.openServiceRequests ?? 0))}</div>
              ${backlogSection('Open incidents', 'incidents')}
              ${backlogSection('Active changes', 'changes')}
              ${backlogSection('Open problems', 'problems')}
              ${backlogSection('Open service requests', 'serviceRequests')}
            </div>
          </section>
        </div>
      </div>

      <div class="row g-4">
        <div class="col-xl-6">${recentSection('Recent incidents', 'incidents')}</div>
        <div class="col-xl-6">${recentSection('Recent changes', 'changes')}</div>
        <div class="col-xl-6">${recentSection('Recent problems', 'problems')}</div>
        <div class="col-xl-6">${recentSection('Recent service requests', 'serviceRequests')}</div>
      </div>
    </div>`;
}
