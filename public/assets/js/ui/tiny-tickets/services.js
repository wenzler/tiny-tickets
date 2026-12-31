/**
 * Service profile workspace: service-centric read view for service managers,
 * operations, product-area/portfolio roles. Composes live CMDB, SLA, incident,
 * change, problem, request, knowledge, CSAT, vulnerability and improvement data.
 */
import { serviceDeskDataSource as dataSource } from './data.js';
import { store } from '../../core/store.js';
import { canOperation, hasCapability } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { escapeHtml, badge, formatDateTime, toast } from '../../core/dom.js';
import { openFormModal } from '../modal.js';
import { pageErrorHtml } from '../page-error.js';
import { initDataTable } from '../table.js';
import { infoRow, renderEmptyState, renderCardHead } from '../components.js';
import { renderDecoration } from '../decoration.js';
import { criticalityBadge, severityBadge, workflowStatusBadge } from '../decorators/operations.js';
import { improvementActionStatusBadge, improvementPirStatusBadge } from '../decorators/improvement.js';
import { metaLabel } from '../meta.js';
import { t } from '../../i18n/messages.js';

function text(value, fallback = '-') {
  return value === null || value === undefined || value === '' ? `<span class="text-body-secondary">${escapeHtml(fallback)}</span>` : escapeHtml(String(value));
}
function label(value) { return String(value || '').replace(/_/g, ' '); }
function assetHref(id) {
  return `#/${hasCapability('app:tiny_tickets:assets.view') ? 'configuration' : 'my-cis'}?view=${encodeURIComponent(id)}`;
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

export async function renderServicesPage(navCtx) {
  const canManage = canOperation('asset', 'create', null, { capabilityFallback: ['app:tiny_tickets:assets.manage', 'app:tiny_tickets:ci.register'] });
  const shell = renderShell({
    path: '/services',
    title: t('pages.services.title'),
    subtitle: t('pages.services.subtitle'),
    actionsHtml: `${canManage ? `<button type="button" class="btn btn-primary" data-action="new-service"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.services.newService'))}</button>` : ''}<a class="btn btn-outline-secondary btn-sm" href="#/reports"><i class="bi bi-graph-up-arrow me-1" aria-hidden="true"></i>${escapeHtml(t('pages.services.serviceReports'))}</a>`,
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.services.loading'))}</div></div>`,
  });
  let data;
  try {
    data = await dataSource.listServiceProfiles();
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.services.unableLoad'));
    return;
  }
  if (!navCtx.isCurrent()) return;
  const items = Array.isArray(data?.items) ? data.items : [];
  if (!items.length) {
    shell.contentEl.innerHTML = renderEmptyState({
      icon: 'bi-diagram-3',
      title: t('pages.services.emptyTitle'),
      message: t('pages.services.emptyMessage'),
      actionsHtml: canManage ? `<button type="button" class="btn btn-primary" data-action="new-service"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.services.newService'))}</button>` : '',
      className: 'py-5',
      dataAttrs: { 'data-service-profile-list': '' },
    });
  } else {
    shell.contentEl.innerHTML = `
    <section class="tt-card tt-table-card" data-service-profile-list aria-label="${escapeHtml(t('pages.services.listAria'))}">
      <div class="tt-card-body tt-card-body-flush">
        <table id="services-table" aria-label="${escapeHtml(t('pages.services.tableAria'))}"></table>
      </div>
    </section>`;
    initDataTable('#services-table', {
      data: items,
      tableClass: 'tt-table-stack',
      entityLabel: t('pages.services.entity'),
      searchPlaceholder: t('pages.services.searchPlaceholder'),
      pagination: items.length > 10,
      rowAttributes: (row) => ({ 'data-service-id': row.id, 'data-service-row': row.id }),
      rowHref: (row) => serviceHref(row.id),
      columns: [
        {
          field: 'name',
          title: t('pages.services.colService'),
          sortable: true,
          class: 'tt-col-service',
          formatter: (value, s) => `<div data-service-card="${escapeHtml(s.id)}">
            <a class="fw-semibold" href="${serviceHref(s.id)}">${escapeHtml(s.name)}</a>
            <div class="tt-cell-sub"><span class="tt-mono">${escapeHtml(s.ciNumber)}</span> - ${renderDecoration(criticalityBadge(s.criticality, { icon: null }))} ${badge(label(s.environment), 'secondary')} ${renderDecoration(workflowStatusBadge(s.lifecycleStatus))}</div>
          </div>`,
        },
        {
          field: 'ownerName',
          title: t('pages.services.colOwnership'),
          sortable: true,
          class: 'tt-col-owner',
          formatter: (value, s) => `${s.ownerName ? escapeHtml(s.ownerName) : `<span class="text-body-secondary">${escapeHtml(t('pages.services.unassigned'))}</span>`}
            <div class="tt-cell-sub">${escapeHtml(s.supportGroupName || t('pages.services.noSupportGroup'))}</div>`,
        },
        {
          field: 'openIncidents',
          title: t('pages.services.colHealth'),
          sortable: true,
          class: 'tt-col-health',
          formatter: (value, s) => `${escapeHtml(t('pages.services.openIncidents'))} <strong>${escapeHtml(String(s.openIncidents ?? 0))}</strong>
            <div class="tt-cell-sub">${escapeHtml(t('pages.services.healthCounts', { changes: s.activeChanges ?? 0, problems: s.openProblems ?? 0, requests: s.openServiceRequests ?? 0 }))}</div>`,
        },
        {
          field: 'resolutionCompliance',
          title: t('pages.services.colSloCsat'),
          sortable: true,
          class: 'tt-col-slo',
          formatter: (value, s) => `${escapeHtml(t('pages.services.resolutionSlo'))} <strong>${percent(s.resolutionCompliance)}</strong>
            <div class="tt-cell-sub">${s.satisfactionResponses ? escapeHtml(t(s.satisfactionResponses === 1 ? 'pages.services.satisfiedOne' : 'pages.services.satisfiedMany', { percent: s.satisfactionPercent, count: s.satisfactionResponses })) : escapeHtml(t('pages.services.noCsat'))}</div>`,
        },
        {
          field: 'vulnerabilityCount',
          title: t('pages.services.colExposure'),
          sortable: true,
          class: 'tt-col-exposure',
          formatter: (value, s) => `${s.vulnerabilityCount ? badge(t(s.vulnerabilityCount === 1 ? 'pages.services.vulnerabilityOne' : 'pages.services.vulnerabilityMany', { count: s.vulnerabilityCount }), 'warning', 'bi-shield-exclamation') : `<span class="text-body-secondary">${escapeHtml(t('pages.services.noVulnerabilities'))}</span>`}${s.kcsMissingCoverage ? ` <div class="mt-1">${badge(t('pages.services.kcsGap'), 'warning', 'bi-journal-x')}</div>` : ''}`,
        },
      ],
    });
  }
  shell.app.addEventListener('click', async (event) => {
    if (!event.target.closest('[data-action="new-service"]')) return;
    try {
      const created = await openFormModal({
        title: t('pages.services.newService'),
        formName: 'asset',
        size: 'modal-xl',
        values: { type: 'service', lifecycleStatus: 'active', criticality: 'medium', environment: 'production', ownerId: store.state.user?.id || '' },
        submitLabel: t('pages.services.createSubmit'),
        busyLabel: t('pages.services.createBusy'),
        onSubmit: (values) => dataSource.createAsset(values),
      });
      if (created?.id) {
        toast(t('pages.services.createdToast', { ci: created.ciNumber || t('pages.services.serviceFallback'), name: created.name || t('pages.services.serviceFallback') }), { type: 'success', title: t('pages.services.createdTitle') });
        window.location.hash = `#/services/${encodeURIComponent(created.id)}`;
      }
    } catch (error) {
      toast(error.message || t('pages.services.createFailedMessage'), { type: 'danger', title: t('pages.services.createFailedTitle') });
    }
  });

}

export async function renderServiceProfilePage(navCtx) {
  const id = navCtx.params?.id || navCtx.query?.id || '';
  const shell = renderShell({
    path: '/services',
    title: t('pages.services.profileTitle'),
    subtitle: t('pages.services.profileLoading'),
    actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/services"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.services.title'))}</a>`,
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.services.profileLoading'))}</div></div>`,
  });
  if (!id) {
    shell.contentEl.innerHTML = pageErrorHtml({ message: t('pages.services.selectServiceMessage') }, t('pages.services.noServiceTitle'));
    return;
  }
  let p;
  try {
    p = await dataSource.getServiceProfile(id);
  } catch (error) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.services.profileUnableLoad'));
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
    title: s.name || t('pages.services.profileTitle'),
    subtitle: t('pages.services.profileSubtitle', { ci: s.ciNumber || '' }),
    actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/services"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.services.title'))}</a> <a class="btn btn-outline-secondary btn-sm" href="${assetHref(s.id || id)}"><i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>${escapeHtml(t('pages.services.openCi'))}</a> <a class="btn btn-outline-secondary btn-sm" href="#/reports?serviceId=${encodeURIComponent(s.id || id)}"><i class="bi bi-graph-up-arrow me-1" aria-hidden="true"></i>${escapeHtml(t('pages.services.serviceReport'))}</a>`,
  });
  const dependencyList = (items) => items.length
    ? `<div class="tt-report-list">${items.map((a) => `<a class="tt-report-item" href="${a.type === 'service' ? serviceHref(a.id) : assetHref(a.id)}"><span class="tt-report-item-main"><strong>${escapeHtml(a.ciNumber)}</strong> - ${escapeHtml(a.name)} <span class="text-body-secondary">(${escapeHtml(label(a.type))}, ${escapeHtml(label(a.criticality))}, ${escapeHtml(label(a.lifecycleStatus))})</span></span><i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i></a>`).join('')}</div>`
    : `<span class="text-body-secondary small">${escapeHtml(t('pages.services.none'))}</span>`;
  const backlogSection = (title, key) => {
    const rows = Array.isArray(backlog[key]) ? backlog[key] : [];
    return `<div class="tt-card mb-3">${renderCardHead({ titleHtml: `${escapeHtml(title)} (${rows.length})` })}<div class="tt-card-body">${rows.length ? `<div class="tt-report-list">${rows.map((x) => `<a class="tt-report-item" href="${itemHref(key, x.id)}"><span class="tt-report-item-main"><strong>${escapeHtml(x.reference || x.id)}</strong> - ${escapeHtml(x.title || '')} ${renderDecoration(workflowStatusBadge(x.status))}</span><i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i></a>`).join('')}</div>` : `<span class="text-body-secondary small">${escapeHtml(t('pages.services.none'))}</span>`}</div></div>`;
  };
  const recentSection = (title, key) => {
    const rows = Array.isArray(recent[key]) ? recent[key] : [];
    return `<div class="tt-card mb-3">${renderCardHead({ titleHtml: `${escapeHtml(title)} (${rows.length})` })}<div class="tt-card-body">${rows.length ? `<div class="tt-report-list">${rows.map((x) => `<a class="tt-report-item" href="${itemHref(key, x.id)}"><span class="tt-report-item-main"><strong>${escapeHtml(x.reference || x.id)}</strong> - ${escapeHtml(x.title || '')} ${x.status ? renderDecoration(workflowStatusBadge(x.status)) : ''}${x.updatedAt ? ` <span class="text-body-secondary small">${escapeHtml(formatDateTime(x.updatedAt, store.timezone()))}</span>` : ''}</span><i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i></a>`).join('')}</div>` : `<span class="text-body-secondary small">${escapeHtml(t('pages.services.none'))}</span>`}</div></div>`;
  };

  shell.contentEl.innerHTML = `
    <div data-service-profile data-service-id="${escapeHtml(s.id || id)}">
      <div class="tt-card mb-4">
        <div class="tt-card-body">
          <div class="d-flex flex-wrap align-items-start justify-content-between gap-3">
            <div>
              <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
                <span class="tt-mono">${escapeHtml(s.ciNumber || '')}</span>
                ${renderDecoration(criticalityBadge(s.criticality || 'medium'))}
                ${badge(label(s.environment || 'production'), 'secondary', 'bi-hdd-network')}
                ${badge(label(s.lifecycleStatus || 'active'), s.lifecycleStatus === 'active' ? 'success' : 'secondary', 'bi-check-circle')}
                ${s.category ? badge(label(s.category), 'info') : ''}
              </div>
              <div class="text-body-secondary">${escapeHtml(s.description || t('pages.services.profileNoDescription'))}</div>
              <dl class="tt-info-list mt-3 mb-0">
                ${infoRow(t('pages.services.serviceOwner'), s.owner ? `${escapeHtml(s.owner.name)} <span class="text-body-secondary small">${escapeHtml(s.owner.email || '')}</span>` : text(null, t('pages.services.unassigned')))}
                ${infoRow(t('pages.services.supportGroup'), s.supportGroup ? `${escapeHtml(s.supportGroup.name)} <span class="tt-mono small text-body-secondary">${escapeHtml(s.supportGroup.code || '')}</span>` : text(null, t('pages.services.none')))}
                ${infoRow(t('pages.services.location'), text([s.location, s.country].filter(Boolean).join(', ')))}
                ${infoRow(t('pages.services.customerOrganisation'), commitments.customerOrganisation ? escapeHtml(commitments.customerOrganisation.name) : text(null))}
                ${infoRow(t('pages.services.site'), commitments.site ? `${escapeHtml(commitments.site.name)}${commitments.site.location ? ' - ' + escapeHtml(commitments.site.location) : ''}` : text(null))}
              </dl>
            </div>
          </div>
        </div>
      </div>

      <div class="row g-3 mb-4">
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.services.openIncidents'))}</span><span class="tt-stat-icon"><i class="bi bi-ticket-perforated"></i></span></div><div class="tt-stat-value">${escapeHtml(String(c.openIncidents ?? 0))}</div><div class="tt-stat-hint">${escapeHtml(t('pages.services.totalLinked', { count: c.incidentsTotal ?? 0 }))}</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.services.resolutionSlo'))}</span><span class="tt-stat-icon"><i class="bi bi-stopwatch"></i></span></div><div class="tt-stat-value">${percent(cur.resolutionCompliance)}</div><div class="tt-stat-hint">${escapeHtml(t('pages.services.sloHint', { count: cur.total ?? 0, year: p.trend?.currentYear ?? '', last: percent(last.resolutionCompliance) }))}</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.services.customerSatisfaction'))}</span><span class="tt-stat-icon"><i class="bi bi-emoji-smile"></i></span></div><div class="tt-stat-value">${sat.responses ? `${escapeHtml(String(sat.satisfactionPercent))}%` : '-'}</div><div class="tt-stat-hint">${sat.responses ? escapeHtml(t(sat.responses === 1 ? 'pages.services.csatHintOne' : 'pages.services.csatHintMany', { avg: sat.averageScore, count: sat.responses })) : escapeHtml(t('pages.services.noFeedback'))}</div></div></div>
        <div class="col-6 col-xl-3"><div class="tt-card tt-stat-card"><div class="tt-stat-top"><span class="tt-stat-label">${escapeHtml(t('pages.services.vulnerabilityFindings'))}</span><span class="tt-stat-icon"><i class="bi bi-shield-exclamation"></i></span></div><div class="tt-stat-value">${escapeHtml(String(vulns.total ?? 0))}</div><div class="tt-stat-hint">${escapeHtml(t((vulns.affectedCiCount ?? 0) === 1 ? 'pages.services.vulnHintOne' : 'pages.services.vulnHintMany', { critical: sev.critical ?? 0, high: sev.high ?? 0, affected: vulns.affectedCiCount ?? 0 }))}</div></div></div>
      </div>

      <div class="row g-4">
        <div class="col-xl-6">
          <section class="tt-card mb-4" data-profile-risks>
            ${renderCardHead({ titleHtml: `<i class="bi bi-exclamation-triangle me-2" aria-hidden="true"></i>${escapeHtml(t('pages.services.risksTitle', { count: risks.length }))}`, subtitleHtml: escapeHtml(t('pages.services.risksSubtitle')) })}
            <div class="tt-card-body">
              ${risks.length ? `<div class="tt-report-list">${risks.map((r) => `<div class="tt-report-item" data-risk-type="${escapeHtml(r.type)}">${renderDecoration(severityBadge(r.severity))} <span class="tt-report-item-main"><strong>${escapeHtml(r.title)}</strong> <span class="text-body-secondary">${escapeHtml(r.detail || '')}</span></span></div>`).join('')}</div>` : `<span class="text-body-secondary small">${escapeHtml(t('pages.services.noRisks'))}</span>`}
            </div>
          </section>

          <section class="tt-card mb-4" data-profile-commitments>
            ${renderCardHead({ titleHtml: `<i class="bi bi-file-earmark-check me-2" aria-hidden="true"></i>${escapeHtml(t('pages.services.commitmentsTitle'))}` })}
            <div class="tt-card-body">
              <dl class="tt-info-list mb-0">
                ${infoRow(t('pages.services.slaLevel'), p.slaLevel ? `${escapeHtml(p.slaLevel.name)} - ${escapeHtml(t('pages.services.slaLevelDetail', { response: p.slaLevel.responseMinutes, resolution: p.slaLevel.resolutionMinutes }))}${p.slaLevel.availabilityTarget ? ' - ' + escapeHtml(p.slaLevel.availabilityTarget) : ''}` : text(null, t('pages.services.notConfigured')))}
                ${infoRow(t('pages.services.serviceHours'), text(commitments.serviceHours ? metaLabel('serviceHours', commitments.serviceHours, commitments.serviceHours) : null))}
                ${infoRow(t('pages.services.availabilityTarget'), text(commitments.availabilityTarget ? metaLabel('availabilityTargets', commitments.availabilityTarget, commitments.availabilityTarget) : null))}
                ${infoRow(t('pages.services.contract'), contract ? `${escapeHtml(contract.name)} <span class="tt-mono small">${escapeHtml(contract.reference)}</span> ${badge(label(contract.status), contract.status === 'active' ? 'success' : 'secondary')}` : text(null, t('pages.services.noContract')))}
                ${contract ? infoRow(t('pages.services.contractHoursTarget'), `${text(contract.serviceHours ? metaLabel('serviceHours', contract.serviceHours, contract.serviceHours) : null)} - ${text(contract.availabilityTarget ? metaLabel('availabilityTargets', contract.availabilityTarget, contract.availabilityTarget) : null)}`) : ''}
                ${contract && (contract.incidentResponseMinutes || contract.incidentResolutionMinutes) ? infoRow(t('pages.services.contractSlaOverride'), escapeHtml(t('pages.services.contractSlaDetail', { response: contract.incidentResponseMinutes ?? '-', resolution: contract.incidentResolutionMinutes ?? '-' }))) : ''}
                ${commitments.site ? infoRow(t('pages.services.siteHours'), text(commitments.site.serviceHours ? metaLabel('serviceHours', commitments.site.serviceHours, commitments.site.serviceHours) : null)) : ''}
              </dl>
            </div>
          </section>

          <section class="tt-card mb-4" data-profile-dependencies>
            ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-2 me-2" aria-hidden="true"></i>${escapeHtml(t('pages.services.dependenciesTitle'))}` })}
            <div class="tt-card-body">
              <div class="small fw-semibold mb-1">${escapeHtml(t('pages.services.dependsOn', { count: dependencies.dependsOn?.length || 0 }))}</div>
              ${dependencyList(dependencies.dependsOn || [])}
              <div class="small fw-semibold mt-3 mb-1">${escapeHtml(t('pages.services.usedBy', { count: dependencies.dependents?.length || 0 }))}</div>
              ${dependencyList(dependencies.dependents || [])}
            </div>
          </section>

          <section class="tt-card tt-table-card mb-4" data-profile-vulnerabilities>
            ${renderCardHead({ titleHtml: `<i class="bi bi-shield-exclamation me-2" aria-hidden="true"></i>${escapeHtml(t('pages.services.vulnerabilitiesTitle'))}` })}
            <div class="tt-card-body">
              ${(p.vulnerabilities?.findings || []).length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th>${escapeHtml(t('pages.services.colCve'))}</th><th>${escapeHtml(t('pages.services.colSeverity'))}</th><th>${escapeHtml(t('pages.services.colCi'))}</th><th>${escapeHtml(t('pages.services.colSummary'))}</th></tr></thead><tbody>${(p.vulnerabilities.findings || []).slice(0, 12).map((f) => `<tr><td class="tt-mono">${escapeHtml(f.cveId)}</td><td>${renderDecoration(severityBadge(f.severity, `${label(f.severity)}${f.cvssScore !== null && f.cvssScore !== undefined ? ' - ' + Number(f.cvssScore).toFixed(1) : ''}`))}</td><td><a href="${assetHref(f.asset.id)}"><span class="tt-mono">${escapeHtml(f.asset.ciNumber)}</span> - ${escapeHtml(f.asset.name)}</a></td><td class="small">${escapeHtml(f.title || '')}</td></tr>`).join('')}</tbody></table></div>` : `<span class="text-body-secondary small">${escapeHtml(t('pages.services.noVulnsProfile'))}</span>`}
            </div>
          </section>
        </div>

        <div class="col-xl-6">
          <section class="tt-card mb-4" data-profile-kcs>
            ${renderCardHead({ titleHtml: `<i class="bi bi-journal-bookmark me-2" aria-hidden="true"></i>${escapeHtml(t('pages.services.knowledgePirsTitle'))}` })}
            <div class="tt-card-body">
              <div class="small mb-2">${p.kcs?.missingCoverage ? badge(t('pages.services.missingKcsCoverage'), 'danger', 'bi-exclamation-triangle') : badge(t('pages.services.knowledgeCovers'), 'success', 'bi-check-circle')} <span class="text-body-secondary">${escapeHtml(t('pages.services.knowledgeCounts', { published: c.knowledgePublished ?? 0, draft: c.knowledgeDraft ?? 0 }))}</span></div>
              ${(p.kcs?.published || []).length ? `<div class="tt-report-list mb-2">${p.kcs.published.slice(0, 5).map((k) => `<a class="tt-report-item" href="#/knowledge"><span class="tt-report-item-main"><span class="tt-mono">${escapeHtml(k.reference || '')}</span> - ${escapeHtml(k.title)}</span><i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i></a>`).join('')}</div>` : ''}
              <div class="small fw-semibold mb-1">${escapeHtml(t('pages.services.linkedPirs', { count: (recent.pirs || []).length }))}</div>
              ${(recent.pirs || []).length ? `<div class="tt-report-list">${recent.pirs.map((pir) => `<a class="tt-report-item" href="#/improvement"><span class="tt-report-item-main"><strong>${escapeHtml(pir.title || 'PIR')}</strong> ${renderDecoration(improvementPirStatusBadge(pir.status))} ${pir.ticketNumber ? `<span class="tt-mono small text-body-secondary">${escapeHtml(pir.ticketNumber)}</span>` : ''}</span><i class="bi bi-chevron-right text-body-secondary" aria-hidden="true"></i></a>`).join('')}</div>` : `<span class="text-body-secondary small">${escapeHtml(t('pages.services.noLinkedPirs'))}</span>`}
            </div>
          </section>

          <section class="tt-card tt-table-card mb-4" data-profile-actions>
            ${renderCardHead({ titleHtml: `<i class="bi bi-clipboard2-check me-2" aria-hidden="true"></i>${escapeHtml(t('pages.services.improvementActionsTitle', { count: actions.length }))}` })}
            <div class="tt-card-body">
              ${actions.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th>${escapeHtml(t('pages.services.colAction'))}</th><th>${escapeHtml(t('pages.services.colOwner'))}</th><th>${escapeHtml(t('pages.services.colStatus'))}</th><th>${escapeHtml(t('pages.services.colDue'))}</th></tr></thead><tbody>${actions.map((a) => `<tr class="${a.overdue ? 'table-danger' : ''}"><td><div class="fw-semibold small">${escapeHtml(a.title)}</div><div class="small text-body-secondary">${escapeHtml(a.sourceLabel || label(a.sourceType))}</div></td><td class="small">${text(a.ownerName, t('pages.services.unassigned'))}</td><td>${renderDecoration(improvementActionStatusBadge(a.status))}</td><td class="small">${escapeHtml(a.dueDate || '-')}${a.overdue ? `<div class="text-danger">${escapeHtml(t('pages.services.overdue'))}</div>` : ''}</td></tr>`).join('')}</tbody></table></div>` : `<span class="text-body-secondary small">${escapeHtml(t('pages.services.noImprovementActions'))}</span>`}
            </div>
          </section>

          <section class="tt-card mb-4" data-profile-backlog>
            ${renderCardHead({ titleHtml: `<i class="bi bi-list-task me-2" aria-hidden="true"></i>${escapeHtml(t('pages.services.backlogTitle'))}` })}
            <div class="tt-card-body">
              <div class="small text-body-secondary mb-2">${escapeHtml(t('pages.services.backlogSummary', { incidents: c.openIncidents ?? 0, changes: c.activeChanges ?? 0, problems: c.openProblems ?? 0, requests: c.openServiceRequests ?? 0 }))}</div>
              ${backlogSection(t('pages.services.openIncidents'), 'incidents')}
              ${backlogSection(t('pages.services.activeChanges'), 'changes')}
              ${backlogSection(t('pages.services.openProblems'), 'problems')}
              ${backlogSection(t('pages.services.openServiceRequests'), 'serviceRequests')}
            </div>
          </section>
        </div>
      </div>

      <div class="row g-4">
        <div class="col-xl-6">${recentSection(t('pages.services.recentIncidents'), 'incidents')}</div>
        <div class="col-xl-6">${recentSection(t('pages.services.recentChanges'), 'changes')}</div>
        <div class="col-xl-6">${recentSection(t('pages.services.recentProblems'), 'problems')}</div>
        <div class="col-xl-6">${recentSection(t('pages.services.recentServiceRequests'), 'serviceRequests')}</div>
      </div>
    </div>`;
}
