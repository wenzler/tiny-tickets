/** Governance service compliance dossiers: per-service accountability, obligations, assessments, findings and evidence. */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { canOperation } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, formatDateTime } from '../core/dom.js';
import { renderAlert, renderChip, renderCardHead } from '../ui/components.js';
import { openFormModal } from '../ui/modal.js';
import { renderPluginLoadError } from '../ui/page-error.js';
import { renderGovernanceSidebar } from '../ui/plugin-sidebar.js';
import { initDataTable } from '../ui/table.js';
import { t } from '../i18n/messages.js';
import { openGovernanceAssessmentModal } from './governance-compliance.js';

const STATUS_TONES = {
  draft: 'secondary', submitted: 'info', in_review: 'primary', changes_requested: 'warning',
  approved: 'success', rejected: 'danger', expired: 'dark', withdrawn: 'secondary',
};

function statusLabel(status) {
  const key = `pages.governanceCompliance.status.${status}`;
  const translated = t(key);
  return translated === key ? String(status || '').replace(/_/g, ' ') : translated;
}

function downloadBlob(blob, filename) {
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = filename || 'download';
  document.body.appendChild(a);
  a.click();
  a.remove();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

export async function renderGovernanceServiceDossiersPage(navCtx) {
  const shell = renderShell({
    path: '/governance/services',
    title: t('pages.governanceDossier.title'),
    subtitle: t('pages.governanceDossier.subtitle'),
    actionsHtml: '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.governanceDossier.loading'))}</div></div>`,
  });
  renderGovernanceSidebar(shell, 'services');
  let data;
  try {
    data = await dataSource.getGovernanceServiceDossiers();
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/governance/services', title: t('pages.governanceDossier.unableLoad') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const services = Array.isArray(data.services) ? data.services : [];
  const exceptions = Array.isArray(data.exceptions) ? data.exceptions : [];
  const exceptionHtml = exceptions.length ? renderAlert({
    tone: 'warning', icon: 'bi-exclamation-triangle',
    contentHtml: `<strong>${escapeHtml(t('pages.governanceCompliance.exceptionsTitle'))}</strong><ul class="small mb-0 mt-1">${exceptions.map((ex) => `<li>${escapeHtml(ex.serviceName || '')}: ${escapeHtml(ex.message || ex.type || '')}</li>`).join('')}</ul>`,
  }) : '';
  shell.contentEl.innerHTML = `${renderAlert({ tone: 'info', icon: 'bi-diagram-3', contentHtml: escapeHtml(t('pages.governanceDossier.intro')) })}
    ${exceptionHtml}
    <section class="tt-card tt-table-card" aria-labelledby="governance-service-dossiers-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.dossiersTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceCompliance.dossiersSubtitle')), headingId: 'governance-service-dossiers-title' })}
      <div class="tt-card-body tt-card-body-flush"><table id="governance-services-table" aria-label="${escapeHtml(t('pages.governanceCompliance.dossiersTitle'))}"></table></div>
    </section>`;
  initDataTable('#governance-services-table', {
    entityLabel: t('pages.governanceCompliance.dossiersTitle'),
    data: services,
    pagination: services.length > 10,
    search: true,
    rowAttributes: (row) => ({ 'data-governance-service-row': row.id || '' }),
    columns: [
      { field: 'name', title: t('pages.governanceCompliance.colService'), sortable: true, formatter: (value, row) => `<strong>${escapeHtml(row.name || '')}</strong><div class="small text-body-secondary">${escapeHtml(row.ciNumber || '')} - ${escapeHtml(row.criticality || '')} / ${escapeHtml(row.environment || '')}</div>` },
      { field: 'ownerName', title: t('pages.governanceCompliance.colOwner'), formatter: (value, row) => `<span class="small">${escapeHtml(row.ownerName || t('pages.governanceCompliance.unassigned'))}${row.unowned ? ` ${badge(t('pages.governanceCompliance.unowned'), 'danger')}` : ''}${row.ownerChanged ? ` ${badge(t('pages.governanceDossier.ownerChanged'), 'warning')}` : ''}</span>` },
      { field: 'openAssessmentCount', title: t('pages.governanceCompliance.colAssessments'), formatter: (value, row) => `<span class="small">${escapeHtml(String(row.openAssessmentCount || 0))} / ${escapeHtml(String(row.assessmentCount || 0))}${row.overdueAssessmentCount ? ` - ${badge(t('pages.governanceCompliance.overdueCount', { count: String(row.overdueAssessmentCount) }), 'danger')}` : ''}</span>` },
      { field: 'openFindingCount', title: t('pages.governanceCompliance.colFindings'), formatter: (value) => `<span class="small">${escapeHtml(String(value || 0))}</span>` },
      { field: 'maxRiskScore', title: t('pages.governanceCompliance.colRisk'), sortable: true, formatter: (value) => `<span class="small">${value !== null && value !== undefined ? escapeHtml(String(value)) : '-'}</span>` },
      { field: 'nextDueAt', title: t('pages.governanceCompliance.colNextDue'), sortable: true, formatter: (value) => `<span class="small">${value ? escapeHtml(formatDateTime(value, store.timezone())) : '-'}</span>` },
      { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => `<a class="btn btn-sm btn-outline-primary" href="#/governance/services/${encodeURIComponent(row.id || '')}" data-governance-open-service="${escapeHtml(row.id || '')}">${escapeHtml(t('pages.governanceCompliance.openDossierAction'))}</a>` },
    ],
  });
}

export async function renderGovernanceServiceDossierPage(navCtx) {
  const id = navCtx.params?.id || navCtx.query?.id || '';
  const shell = renderShell({
    path: '/governance/services',
    title: t('pages.governanceDossier.detailTitle'),
    subtitle: t('pages.governanceDossier.loading'),
    actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/governance/services"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.dossiersTitle'))}</a>`,
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.governanceDossier.loading'))}</div></div>`,
  });
  renderGovernanceSidebar(shell, 'services');
  if (!id) {
    if (navCtx.isCurrent()) shell.contentEl.innerHTML = renderAlert({ tone: 'warning', icon: null, contentHtml: escapeHtml(t('pages.governanceDossier.selectService')) });
    return;
  }
  let dossier;
  try {
    dossier = await dataSource.getGovernanceServiceDossier(id);
  } catch (error) {
    if (navCtx.isCurrent()) renderPluginLoadError(navCtx, error, { path: navCtx.path || '/governance/services', title: t('pages.governanceDossier.unableLoad') });
    return;
  }
  if (!navCtx.isCurrent()) return;
  const render = () => {
    const s = dossier.service || {};
    const ops = dossier.operations || {};
    const assessments = Array.isArray(dossier.assessments) ? dossier.assessments : [];
    const findings = Array.isArray(dossier.findings) ? dossier.findings : [];
    const schedules = Array.isArray(dossier.schedules) ? dossier.schedules : [];
    const evidence = Array.isArray(dossier.evidence) ? dossier.evidence : [];
    const frameworks = Array.isArray(dossier.frameworks) ? dossier.frameworks : [];
    const exceptions = Array.isArray(dossier.exceptions) ? dossier.exceptions : [];
    const history = Array.isArray(dossier.history) ? dossier.history : [];
    const canManage = canOperation('governance_service_dossier', 'manage', dossier, { capabilityFallback: ['core:governance.manage'] });
    const canReviewPack = canOperation('governance_service_dossier', 'review_pack', dossier, { capabilityFallback: ['core:governance.view', 'core:governance.manage'] });
    shell.setHeader({
      title: s.name || t('pages.governanceDossier.detailTitle'),
      subtitle: t('pages.governanceDossier.detailSubtitle', { ci: s.ciNumber || '', owner: s.ownerName || t('pages.governanceCompliance.unassigned') }),
      actionsHtml: `${canManage ? `<button type="button" class="btn btn-primary btn-sm" data-governance-dossier-action="apply-preset" data-service-id="${escapeHtml(s.id || id)}"><i class="bi bi-calendar2-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.applyPresetAction'))}</button> ` : ''}${canReviewPack ? `<button type="button" class="btn btn-outline-primary btn-sm" data-governance-dossier-action="download-review-pack" data-service-id="${escapeHtml(s.id || id)}"><i class="bi bi-file-earmark-pdf me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.downloadReviewPackAction'))}</button> ` : ''}<a class="btn btn-outline-secondary btn-sm" href="#/governance/services"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.dossiersTitle'))}</a> <a class="btn btn-outline-secondary btn-sm" href="#/governance/compliance"><i class="bi bi-clipboard2-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governance.tabCompliance'))}</a>`,
    });
    const chips = `<div class="d-flex flex-wrap gap-2 mb-3">
      ${renderChip({ contentHtml: `<i class="bi bi-person-badge" aria-hidden="true"></i>${escapeHtml(s.ownerName || t('pages.governanceCompliance.unassigned'))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-exclamation-octagon" aria-hidden="true"></i>${escapeHtml(t('pages.governanceDossier.openIncidentsChip', { count: String(ops.openIncidents || 0) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-arrow-left-right" aria-hidden="true"></i>${escapeHtml(t('pages.governanceDossier.activeChangesChip', { count: String(ops.activeChanges || 0) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-clipboard2-check" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.openChip', { count: String((dossier.openAssessments || []).length) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-shield-exclamation" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.findingsChip', { count: String((dossier.openFindings || []).length) }))}` })}
      ${renderChip({ contentHtml: `<i class="bi bi-bug" aria-hidden="true"></i>${escapeHtml(t('pages.governanceDossier.vulnerabilitiesChip', { count: String(ops.vulnerabilities?.total ?? 0) }))}` })}
    </div>`;
    const exceptionHtml = exceptions.length ? renderAlert({
      tone: 'warning', icon: 'bi-exclamation-triangle',
      contentHtml: `<strong>${escapeHtml(t('pages.governanceDossier.exceptionsTitle'))}</strong><ul class="small mb-0 mt-1">${exceptions.map((ex) => `<li>${escapeHtml(ex.message || ex.type || '')}</li>`).join('')}</ul>`,
    }) : '';
    const clocksHtml = (clocks) => (Array.isArray(clocks) && clocks.length)
      ? clocks.map((clock) => `<span class="tt-chip me-1 mb-1" data-governance-dossier-clock="${escapeHtml(clock.id || '')}">${escapeHtml(clock.label || clock.stage || '')} - ${escapeHtml(String(clock.hours || 0))}h${clock.recipient ? ` - ${escapeHtml(clock.recipient)}` : ''}</span>`).join('')
      : '';
    const obligationRows = frameworks.length ? frameworks.map((fw) => `<tr data-governance-dossier-framework="${escapeHtml(fw.id || '')}">
      <td><strong>${escapeHtml(fw.label || '')}</strong><div class="small text-body-secondary">v${escapeHtml(fw.version || '')}</div></td>
      <td class="small">${(fw.obligations || []).length ? `<ul class="mb-0 ps-3">${(fw.obligations || []).map((ob) => `<li data-governance-dossier-obligation="${escapeHtml(ob.id || '')}"><strong>${escapeHtml(ob.title || '')}</strong> - ${escapeHtml(ob.reference || '')} - ${escapeHtml(ob.recurrence || '')}${ob.regulator ? ` - ${escapeHtml(t('pages.governanceDossier.regulatorLabel'))}: ${escapeHtml(ob.regulator)}` : ''}${ob.evidenceOwnerName ? ` - ${escapeHtml(t('pages.governanceDossier.evidenceOwnerLabel'))}: ${escapeHtml(ob.evidenceOwnerName)}` : ''}${ob.evidence ? `<div class="text-body-secondary">${escapeHtml(t('pages.governanceDossier.evidenceExpectationLabel'))}: ${escapeHtml(ob.evidence)}</div>` : ''}${clocksHtml(ob.notificationClocks) ? `<div class="small text-body-secondary">${escapeHtml(t('pages.governanceDossier.clocksLabel'))}</div>${clocksHtml(ob.notificationClocks)}` : ''}</li>`).join('')}</ul>` : `<span class="text-body-secondary">${escapeHtml(fw.baselineNote || '')}</span>`}</td>
    </tr>`).join('') : `<tr><td colspan="2" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governanceDossier.noFrameworks'))}</td></tr>`;
    const assessmentRows = assessments.length ? assessments.map((a) => `<tr data-governance-dossier-assessment="${escapeHtml(a.id || '')}">
      <td><strong>${escapeHtml(a.reference || '')}</strong><div class="small">${escapeHtml(a.title || '')}</div></td>
      <td class="small">${escapeHtml(a.frameworkLabel || '')}<div class="text-body-secondary">${escapeHtml(a.templateTitle || '')} v${escapeHtml(String(a.templateVersion || 1))}</div></td>
      <td>${badge(statusLabel(a.status), STATUS_TONES[a.status] || 'secondary')} ${a.overdue ? badge(t('pages.governanceCompliance.overdue'), 'danger') : ''}</td>
      <td class="small">${a.dueAt ? escapeHtml(formatDateTime(a.dueAt, store.timezone())) : '-'}</td>
      <td class="small">${a.riskScore !== null && a.riskScore !== undefined ? `${escapeHtml(String(a.riskScore))} (${escapeHtml(a.riskLevel || '')})` : '-'}</td>
      <td class="text-end"><button type="button" class="btn btn-sm btn-outline-primary" data-governance-dossier-action="open-assessment" data-id="${escapeHtml(a.id || '')}">${escapeHtml(t('pages.governanceCompliance.openAction'))}</button></td>
    </tr>`).join('') : `<tr><td colspan="6" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governanceCompliance.noAssessments'))}</td></tr>`;
    const scheduleRows = schedules.length ? schedules.map((row) => `<tr data-governance-dossier-schedule="${escapeHtml(row.id || '')}">
      <td><strong>${escapeHtml(row.title || '')}</strong>${row.presetId ? ` ${badge(t('pages.governanceCompliance.presetBadge'), 'info')}` : ''}<div class="small text-body-secondary">${escapeHtml(row.templateTitle || row.templateId || '')}</div></td>
      <td class="small">${escapeHtml(String(row.interval || '').replace(/_/g, ' '))}${row.intervalDays ? ` (${escapeHtml(String(row.intervalDays))} d)` : ''}</td>
      <td class="small">${row.nextDueAt ? escapeHtml(formatDateTime(row.nextDueAt, store.timezone())) : '-'}${row.overdue ? ` ${badge(t('pages.governanceCompliance.overdue'), 'danger')}` : ''}</td>
      <td>${row.active ? badge(t('pages.governanceDossier.scheduleActive'), 'success') : badge(t('pages.governanceDossier.schedulePaused'), 'secondary')}</td>
      <td class="small text-body-secondary">${row.lastRunAt ? escapeHtml(formatDateTime(row.lastRunAt, store.timezone())) : '-'}</td>
    </tr>`).join('') : `<tr><td colspan="5" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governanceDossier.noSchedules'))}</td></tr>`;
    const findingRows = findings.length ? findings.map((f) => `<tr>
      <td><strong>${escapeHtml(f.reference || '')}</strong><div class="small">${escapeHtml(f.title || '')}</div></td>
      <td>${badge(String(f.status || '').replace(/_/g, ' '), f.status === 'closed' ? 'success' : 'warning')}</td>
      <td class="small">${escapeHtml(f.ownerName || t('pages.governanceCompliance.unassigned'))}</td>
      <td class="small">${f.dueDate ? escapeHtml(String(f.dueDate)) : ''}${f.overdue ? ` ${badge(t('pages.governanceCompliance.overdue'), 'danger')}` : ''}</td>
      <td class="small">${f.riskScore !== null && f.riskScore !== undefined ? escapeHtml(String(f.riskScore)) : '-'}</td>
    </tr>`).join('') : `<tr><td colspan="5" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governanceCompliance.noFindings'))}</td></tr>`;
    const evidenceRows = evidence.length ? evidence.map((ev) => `<tr data-governance-dossier-evidence="${escapeHtml(ev.manifestId || '')}">
      <td><strong>${escapeHtml(ev.reference || '')}</strong><div class="small text-body-secondary">${escapeHtml(ev.assessmentId || '')}</div></td>
      <td class="small">${escapeHtml(ev.status || '')}</td>
      <td>${ev.verified ? badge(t('pages.governanceCompliance.evidenceVerified'), 'success', 'bi-patch-check') : badge(t('pages.governanceCompliance.evidencePending'), 'warning')}</td>
      <td class="small tt-mono">${escapeHtml(String(ev.manifestId || ''))}</td>
      <td class="text-end">${ev.manifestId ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-governance-dossier-action="download-evidence" data-manifest-id="${escapeHtml(ev.manifestId)}">${escapeHtml(t('pages.governanceCompliance.downloadEvidence'))}</button>` : ''}</td>
    </tr>`).join('') : `<tr><td colspan="5" class="text-center text-body-secondary py-3">${escapeHtml(t('pages.governanceDossier.noEvidence'))}</td></tr>`;
    const historyHtml = history.length ? `<ul class="small mb-0">${history.slice(0, 20).map((h) => `<li><span class="text-body-secondary">${escapeHtml(formatDateTime(h.at, store.timezone()))}</span> <strong>${escapeHtml(h.byName || '')}</strong> - ${escapeHtml(h.summary || h.type || '')}${h.reference ? ` - ${escapeHtml(h.reference)}` : ''}</li>`).join('')}</ul>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.governanceDossier.noHistory'))}</div>`;

    shell.contentEl.innerHTML = `${renderAlert({ tone: 'info', icon: 'bi-diagram-3', contentHtml: escapeHtml(t('pages.governanceDossier.detailIntro')) })}
      ${chips}${exceptionHtml}
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-dossier-frameworks-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-bank" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.frameworksTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceDossier.frameworksSubtitle')), headingId: 'governance-dossier-frameworks-title' })}
        <div class="tt-card-body tt-card-body-flush"><table id="governance-dossier-frameworks-table" aria-label="${escapeHtml(t('pages.governanceCompliance.frameworksTitle'))}"></table></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-dossier-schedules-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-calendar2-week" aria-hidden="true"></i>${escapeHtml(t('pages.governanceDossier.schedulesTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceDossier.schedulesSubtitle')), headingId: 'governance-dossier-schedules-title' })}
        <div class="tt-card-body tt-card-body-flush"><table id="governance-dossier-schedules-table" aria-label="${escapeHtml(t('pages.governanceDossier.schedulesTitle'))}"></table></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-dossier-assessments-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-clipboard2-check" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.assessmentsTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceCompliance.assessmentsSubtitle')), headingId: 'governance-dossier-assessments-title' })}
        <div class="tt-card-body tt-card-body-flush"><table id="governance-dossier-assessments-table" aria-label="${escapeHtml(t('pages.governanceCompliance.assessmentsTitle'))}"></table></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-dossier-findings-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-exclamation-triangle" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.findingsTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceCompliance.findingsSubtitle')), headingId: 'governance-dossier-findings-title' })}
        <div class="tt-card-body tt-card-body-flush"><table id="governance-dossier-findings-table" aria-label="${escapeHtml(t('pages.governanceCompliance.findingsTitle'))}"></table></div>
      </section>
      <section class="tt-card tt-table-card mb-3" aria-labelledby="governance-dossier-evidence-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-patch-check" aria-hidden="true"></i>${escapeHtml(t('pages.governanceCompliance.evidenceTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceDossier.evidenceSubtitle')), headingId: 'governance-dossier-evidence-title' })}
        <div class="tt-card-body tt-card-body-flush"><table id="governance-dossier-evidence-table" aria-label="${escapeHtml(t('pages.governanceCompliance.evidenceTitle'))}"></table></div>
      </section>
      <section class="tt-card" aria-labelledby="governance-dossier-history-title">
        ${renderCardHead({ titleHtml: `<i class="bi bi-clock-history" aria-hidden="true"></i>${escapeHtml(t('pages.governanceDossier.historyTitle'))}`, subtitleHtml: escapeHtml(t('pages.governanceDossier.historySubtitle')), headingId: 'governance-dossier-history-title' })}
        <div class="tt-card-body">${historyHtml}</div>
      </section>`;
    initDataTable('#governance-dossier-frameworks-table', {
      entityLabel: t('pages.governanceCompliance.frameworksTitle'),
      data: frameworks,
      pagination: frameworks.length > 10,
      rowAttributes: (row) => ({ 'data-governance-dossier-framework': row.id || '' }),
      columns: [
        { field: 'label', title: t('pages.governanceCompliance.colFramework'), formatter: (value, row) => `<strong>${escapeHtml(row.label || '')}</strong><div class="small text-body-secondary">v${escapeHtml(row.version || '')}</div>` },
        { field: 'obligations', title: t('pages.governanceDossier.colObligations'), formatter: (value, row) => `<span class="small">${(row.obligations || []).length ? `<ul class="mb-0 ps-3">${(row.obligations || []).map((ob) => `<li data-governance-dossier-obligation="${escapeHtml(ob.id || '')}"><strong>${escapeHtml(ob.title || '')}</strong> - ${escapeHtml(ob.reference || '')} - ${escapeHtml(ob.recurrence || '')}${ob.regulator ? ` - ${escapeHtml(t('pages.governanceDossier.regulatorLabel'))}: ${escapeHtml(ob.regulator)}` : ''}${ob.evidenceOwnerName ? ` - ${escapeHtml(t('pages.governanceDossier.evidenceOwnerLabel'))}: ${escapeHtml(ob.evidenceOwnerName)}` : ''}${ob.evidence ? `<div class="text-body-secondary">${escapeHtml(t('pages.governanceDossier.evidenceExpectationLabel'))}: ${escapeHtml(ob.evidence)}</div>` : ''}${clocksHtml(ob.notificationClocks) ? `<div class="small text-body-secondary">${escapeHtml(t('pages.governanceDossier.clocksLabel'))}</div>${clocksHtml(ob.notificationClocks)}` : ''}</li>`).join('')}</ul>` : `<span class="text-body-secondary">${escapeHtml(row.baselineNote || '')}</span>`}</span>` },
      ],
    });
    initDataTable('#governance-dossier-schedules-table', {
      entityLabel: t('pages.governanceDossier.schedulesTitle'),
      data: schedules,
      pagination: schedules.length > 10,
      rowAttributes: (row) => ({ 'data-governance-dossier-schedule': row.id || '' }),
      columns: [
        { field: 'title', title: t('pages.governanceCompliance.colSchedule'), formatter: (value, row) => `<strong>${escapeHtml(row.title || '')}</strong>${row.presetId ? ` ${badge(t('pages.governanceCompliance.presetBadge'), 'info')}` : ''}<div class="small text-body-secondary">${escapeHtml(row.templateTitle || row.templateId || '')}</div>` },
        { field: 'interval', title: t('pages.governanceCompliance.colInterval'), formatter: (value, row) => `<span class="small">${escapeHtml(String(row.interval || '').replace(/_/g, ' '))}${row.intervalDays ? ` (${escapeHtml(String(row.intervalDays))} d)` : ''}</span>` },
        { field: 'nextDueAt', title: t('pages.governanceCompliance.colNextDue'), formatter: (value, row) => `<span class="small">${row.nextDueAt ? escapeHtml(formatDateTime(row.nextDueAt, store.timezone())) : '-'}${row.overdue ? ` ${badge(t('pages.governanceCompliance.overdue'), 'danger')}` : ''}</span>` },
        { field: 'active', title: t('pages.governanceCompliance.colStatus'), formatter: (value, row) => row.active ? badge(t('pages.governanceDossier.scheduleActive'), 'success') : badge(t('pages.governanceDossier.schedulePaused'), 'secondary') },
        { field: 'lastRunAt', title: t('pages.governanceDossier.colLastRun'), formatter: (value) => `<span class="small text-body-secondary">${value ? escapeHtml(formatDateTime(value, store.timezone())) : '-'}</span>` },
      ],
    });
    initDataTable('#governance-dossier-assessments-table', {
      entityLabel: t('pages.governanceCompliance.assessmentsTitle'),
      data: assessments,
      pagination: assessments.length > 10,
      rowAttributes: (row) => ({ 'data-governance-dossier-assessment': row.id || '' }),
      columns: [
        { field: 'reference', title: t('pages.governanceCompliance.colAssessment'), formatter: (value, row) => `<strong>${escapeHtml(row.reference || '')}</strong><div class="small">${escapeHtml(row.title || '')}</div>` },
        { field: 'frameworkLabel', title: t('pages.governanceCompliance.colFramework'), formatter: (value, row) => `<span class="small">${escapeHtml(row.frameworkLabel || '')}<div class="text-body-secondary">${escapeHtml(row.templateTitle || '')} v${escapeHtml(String(row.templateVersion || 1))}</div></span>` },
        { field: 'status', title: t('pages.governanceCompliance.colStatus'), formatter: (value, row) => `${badge(statusLabel(row.status), STATUS_TONES[row.status] || 'secondary')} ${row.overdue ? badge(t('pages.governanceCompliance.overdue'), 'danger') : ''}` },
        { field: 'dueAt', title: t('pages.governanceCompliance.colDue'), formatter: (value) => `<span class="small">${value ? escapeHtml(formatDateTime(value, store.timezone())) : '-'}</span>` },
        { field: 'riskScore', title: t('pages.governanceCompliance.colRisk'), formatter: (value, row) => `<span class="small">${row.riskScore !== null && row.riskScore !== undefined ? `${escapeHtml(String(row.riskScore))} (${escapeHtml(row.riskLevel || '')})` : '-'}</span>` },
        { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => `<button type="button" class="btn btn-sm btn-outline-primary" data-governance-dossier-action="open-assessment" data-id="${escapeHtml(row.id || '')}">${escapeHtml(t('pages.governanceCompliance.openAction'))}</button>` },
      ],
    });
    initDataTable('#governance-dossier-findings-table', {
      entityLabel: t('pages.governanceCompliance.findingsTitle'),
      data: findings,
      pagination: findings.length > 10,
      columns: [
        { field: 'reference', title: t('pages.governanceCompliance.colFinding'), formatter: (value, row) => `<strong>${escapeHtml(row.reference || '')}</strong><div class="small">${escapeHtml(row.title || '')}</div>` },
        { field: 'status', title: t('pages.governanceCompliance.colStatus'), formatter: (value, row) => badge(String(row.status || '').replace(/_/g, ' '), row.status === 'closed' ? 'success' : 'warning') },
        { field: 'ownerName', title: t('pages.governanceCompliance.colOwner'), formatter: (value, row) => `<span class="small">${escapeHtml(row.ownerName || t('pages.governanceCompliance.unassigned'))}</span>` },
        { field: 'dueDate', title: t('pages.governanceCompliance.colDue'), formatter: (value, row) => `<span class="small">${row.dueDate ? escapeHtml(String(row.dueDate)) : ''}${row.overdue ? ` ${badge(t('pages.governanceCompliance.overdue'), 'danger')}` : ''}</span>` },
        { field: 'riskScore', title: t('pages.governanceCompliance.colRisk'), formatter: (value, row) => `<span class="small">${row.riskScore !== null && row.riskScore !== undefined ? escapeHtml(String(row.riskScore)) : '-'}</span>` },
      ],
    });
    initDataTable('#governance-dossier-evidence-table', {
      entityLabel: t('pages.governanceCompliance.evidenceTitle'),
      data: evidence,
      pagination: evidence.length > 10,
      rowAttributes: (row) => ({ 'data-governance-dossier-evidence': row.manifestId || '' }),
      columns: [
        { field: 'reference', title: t('pages.governanceCompliance.colAssessment'), formatter: (value, row) => `<strong>${escapeHtml(row.reference || '')}</strong><div class="small text-body-secondary">${escapeHtml(row.assessmentId || '')}</div>` },
        { field: 'status', title: t('pages.governanceCompliance.colStatus'), formatter: (value) => `<span class="small">${escapeHtml(value || '')}</span>` },
        { field: 'verified', title: t('pages.governanceCompliance.colEvidence'), formatter: (value) => value ? badge(t('pages.governanceCompliance.evidenceVerified'), 'success', 'bi-patch-check') : badge(t('pages.governanceCompliance.evidencePending'), 'warning') },
        { field: 'manifestId', title: t('pages.governanceDossier.colManifest'), formatter: (value) => `<span class="small tt-mono">${escapeHtml(String(value || ''))}</span>` },
        { field: 'manifestId', title: '', sortable: false, align: 'right', formatter: (value, row) => row.manifestId ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-governance-dossier-action="download-evidence" data-manifest-id="${escapeHtml(row.manifestId)}">${escapeHtml(t('pages.governanceCompliance.downloadEvidence'))}</button>` : '' },
      ],
    });
  };
  const reload = async () => {
    dossier = await dataSource.getGovernanceServiceDossier(id);
    if (navCtx.isCurrent()) render();
  };
  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-governance-dossier-action]');
    if (!button) return;
    const action = button.dataset.governanceDossierAction;
    if (action === 'apply-preset') {
      const service = dossier.service || {};
      try {
        const created = await openFormModal({
          title: t('pages.governanceCompliance.applyPresetTitle'),
          formName: 'governance_schedule_preset',
          values: { presetId: 'service_owner_yearly', subjectType: 'service', subjectId: service.id || id, subjectName: service.name || '', assignedUserId: service.ownerId || '', interval: 'yearly' },
          submitLabel: t('pages.governanceCompliance.applyPresetAction'),
          onSubmit: (values) => dataSource.applyGovernanceSchedulePreset(values.presetId || 'service_owner_yearly', {
            subjectType: values.subjectType || 'service',
            subjectId: values.subjectId || service.id || id,
            subjectName: values.subjectName || service.name || '',
            assignedUserId: values.assignedUserId || '',
            nextDueAt: values.nextDueAt || '',
            interval: values.interval || 'yearly',
            intervalDays: values.interval === 'custom' && values.intervalDays ? Number(values.intervalDays) : undefined,
          }),
        });
        if (created) {
          toast(t('pages.governanceCompliance.presetAppliedToast', { created: String(created.created?.length || 0), skipped: String(created.skipped?.length || 0) }), { type: 'success' });
          await reload();
        }
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.governanceCompliance.saveFailed'), { type: 'danger' });
      }
    } else if (action === 'open-assessment') {
      await openGovernanceAssessmentModal(button.dataset.id || '', reload);
    } else if (action === 'download-evidence') {
      try {
        const result = await dataSource.downloadGovernanceEvidenceBundle(button.dataset.manifestId || '');
        downloadBlob(result.blob, result.filename || 'governance-evidence.json');
      } catch (error) { toast(error?.message || t('pages.governanceCompliance.evidenceDownloadFailed'), { type: 'danger' }); }
    } else if (action === 'download-review-pack') {
      try {
        const result = await dataSource.downloadGovernanceManagementReviewPack(button.dataset.serviceId || id);
        downloadBlob(result.blob, result.filename || 'management-review-pack.pdf');
        toast(t('pages.governanceCompliance.reviewPackDownloadedToast'), { type: 'success' });
      } catch (error) { toast(error?.message || t('pages.governanceCompliance.reviewPackDownloadFailed'), { type: 'danger' }); }
    }
  });
  render();
}
