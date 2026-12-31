/**
 * Dedicated sidebar-free Privacy & data page for all apps plus the
 * Governance privacy staff queue page. Public/auth requester intake and
 * signed verification/status tracking live at #/privacy; handlers use
 * #/governance/privacy.
 */
import { renderDecoration } from '../decoration.js';
import { PRIVACY_REQUEST_STATUSES, privacyRequestStatusBadge, privacyRequestStatusLabel } from '../decorators/privacy.js';
import { dataSource, apiBaseUrl } from '../../data/index.js';
import { governanceDataSource } from './data.js';
import { store } from '../../core/store.js';
import { canOperation, hasCapability } from '../../core/authorization.js';
import { renderShell } from './shell.js';
import { renderPublicLayout } from '../shell.js';
import { escapeHtml, badge, toast } from '../../core/dom.js';
import { emptyBlock } from '../project-widgets.js';
import { openModal } from '../modal.js';
import { formatDateTimeUtc } from '../formatters.js';
import { renderFilterBar, renderAlert, renderChip, renderCardHead } from '../components.js';
import { renderGovernanceSidebar } from './sidebar.js';
import { initDataTable } from '../table.js';
import { t, tOptional } from '../../i18n/messages.js';

function supportLabel(supportEmail, publicView) {
  return supportEmail
    ? `<a href="mailto:${escapeHtml(supportEmail)}" class="fw-semibold">${escapeHtml(supportEmail)}</a>`
    : escapeHtml(t(publicView ? 'pages.privacy.supportEmailFallbackPublic' : 'pages.privacy.supportEmailFallbackStaff'));
}

function privacyCards(supportEmail, publicView) {
  const contact = supportLabel(supportEmail, publicView);
  return [
    {
      icon: 'bi-database-lock',
      title: t('pages.privacy.storesTitle'),
      items: [
        `<strong>${escapeHtml(t('pages.privacy.storesRequesterTitle'))}</strong> ${escapeHtml(t('pages.privacy.storesRequesterBody'))}`,
        `<strong>${escapeHtml(t('pages.privacy.storesIncidentTitle'))}</strong> ${escapeHtml(t('pages.privacy.storesIncidentBody'))}`,
        `<strong>${escapeHtml(t('pages.privacy.storesConversationTitle'))}</strong> ${escapeHtml(t('pages.privacy.storesConversationBody'))}`,
        `<strong>${escapeHtml(t('pages.privacy.storesEmailTitle'))}</strong> ${escapeHtml(t('pages.privacy.storesEmailBody'))}`,
      ],
      footer: t('pages.privacy.storesFooter'),
    },
    {
      icon: 'bi-folder2',
      title: t('pages.privacy.whereTitle'),
      items: [
        `${escapeHtml(t('pages.privacy.whereDocsBefore'))} <code>data/</code> ${escapeHtml(t('pages.privacy.whereDocsAfter'))}`,
        `${escapeHtml(t('pages.privacy.whereSecretsBefore'))} <code>secrets.json</code>${escapeHtml(t('pages.privacy.whereSecretsMid'))} <code>password_hash()</code> ${escapeHtml(t('pages.privacy.whereSecretsAfter'))}`,
        `${escapeHtml(t('pages.privacy.whereRulesBefore'))} <code>secrets.json</code> ${escapeHtml(t('pages.privacy.whereRulesAfter'))}`,
        escapeHtml(t('pages.privacy.whereBundled')),
      ],
    },
    {
      icon: 'bi-envelope-check',
      title: t('pages.privacy.emailTitle'),
      items: [
        `<strong>${escapeHtml(t('pages.privacy.emailLawfulTitle'))}</strong> ${escapeHtml(t('pages.privacy.emailLawfulBody'))}`,
        escapeHtml(t('pages.privacy.emailOnlyRequester')),
        `<strong>${escapeHtml(t('pages.privacy.emailNeverTitle'))}</strong> ${escapeHtml(t('pages.privacy.emailNeverBody'))}`,
        escapeHtml(t('pages.privacy.emailNoTracking')),
        escapeHtml(t('pages.privacy.emailUnsubscribe')),
        escapeHtml(t('pages.privacy.emailInternalNever')),
      ],
    },
    {
      icon: 'bi-person-check',
      title: t('pages.privacy.rightsTitle'),
      items: [
        `<strong>${escapeHtml(t('pages.privacy.rightsAccessTitle'))}</strong> ${escapeHtml(t('pages.privacy.rightsAccessBody'))}`,
        `<strong>${escapeHtml(t('pages.privacy.rightsErasureTitle'))}</strong> ${escapeHtml(t('pages.privacy.rightsErasureBody'))}`,
        `<strong>${escapeHtml(t('pages.privacy.rightsWithdrawTitle'))}</strong> ${escapeHtml(t('pages.privacy.rightsWithdrawBody'))}`,
        `<strong>${escapeHtml(t('pages.privacy.rightsComplaintsTitle'))}</strong> ${escapeHtml(t('pages.privacy.rightsComplaintsBody'))}`,
      ],
      footer: t('pages.privacy.rightsFooter'),
    },
    {
      icon: 'bi-clock-history',
      title: t('pages.privacy.securityTitle'),
      items: [
        escapeHtml(t('pages.privacy.securityRetention')),
        escapeHtml(t('pages.privacy.securityVerification')),
        escapeHtml(t('pages.privacy.securityAccess')),
        escapeHtml(t('pages.privacy.securityIsolation')),
      ],
    },
  ].map((card) => `
    <section class="tt-card tt-privacy-card">
      ${renderCardHead({ titleHtml: `<i class="bi ${card.icon}" aria-hidden="true"></i>${escapeHtml(card.title)}` })}
      <div class="tt-card-body pt-0">
        <ul>${card.items.map((item) => `<li>${item}</li>`).join('')}</ul>
        ${card.footer ? `<p class="small text-body-secondary mt-3 mb-0">${escapeHtml(card.footer)}</p>` : ''}
      </div>
    </section>`).join('');
}

function routeQuery() {
  const hash = String(window.location.hash || '');
  const idx = hash.indexOf('?');
  return new URLSearchParams(idx >= 0 ? hash.slice(idx + 1) : '');
}



function privacyEventMessage(event) {
  const type = String(event?.type || '');
  const meta = event?.meta && typeof event.meta === 'object' ? event.meta : {};
  const fallback = event?.summary || type;
  const optional = (key, params) => tOptional(key, params);
  if (type === 'submitted') return optional('events.privacy.submitted') ?? fallback;
  if (type === 'identity_verified') {
    if (meta.method) return optional('events.privacy.identityVerifiedManual', { method: String(meta.method) }) ?? fallback;
    return optional('events.privacy.identityVerifiedLink') ?? fallback;
  }
  if (type === 'export_prepared') {
    const key = meta.includeInternalNotes ? 'events.privacy.exportPreparedInternal' : 'events.privacy.exportPreparedExternal';
    return optional(key) ?? fallback;
  }
  if (type === 'erasure_preview' && meta.counts && typeof meta.counts === 'object') {
    return optional('events.privacy.erasurePreview', {
      tickets: meta.counts.tickets ?? 0,
      serviceRequests: meta.counts.serviceRequests ?? 0,
      contacts: meta.counts.contacts ?? 0,
      attachments: meta.counts.attachments ?? 0,
    }) ?? fallback;
  }
  if (type === 'legal_hold_override' && meta.reason) return optional('events.privacy.legalHoldOverride', { reason: String(meta.reason) }) ?? fallback;
  if (type === 'erasure_executed') return optional('events.privacy.erasureExecuted') ?? fallback;
  if (type === 'status_completed') return optional('events.privacy.completed') ?? fallback;
  if (type === 'deadline_extended' && meta.days !== undefined && meta.reason !== undefined) {
    return optional('events.privacy.deadlineExtended', { days: meta.days, reason: String(meta.reason) }) ?? fallback;
  }
  if (type === 'clock_stopped' && meta.reason !== undefined) return optional('events.privacy.clockStopped', { reason: String(meta.reason) }) ?? fallback;
  if (type === 'clock_resumed' && meta.pausedDays !== undefined) return optional('events.privacy.clockResumed', { days: meta.pausedDays }) ?? fallback;
  if (type === 'rectification_applied' && Array.isArray(meta.fields)) {
    return optional('events.privacy.rectificationApplied', { count: meta.fields.length }) ?? fallback;
  }
  if (type === 'restriction_applied' && meta.tickets !== undefined && meta.contacts !== undefined) {
    return optional('events.privacy.restrictionApplied', { tickets: meta.tickets, contacts: meta.contacts }) ?? fallback;
  }
  if (type === 'restriction_lifted') return optional('events.privacy.restrictionLifted') ?? fallback;
  if (type === 'consent_withdrawn' && meta.tickets !== undefined) return optional('events.privacy.consentWithdrawn', { tickets: meta.tickets }) ?? fallback;
  if (type === 'export_released') return optional('events.privacy.exportReleased') ?? fallback;
  if (type.startsWith('status_')) {
    const status = String(meta.status || type.slice('status_'.length));
    const statusLabel = optional(`domain.privacy.status.${status}`) ?? status;
    return optional('events.privacy.statusChanged', { status: statusLabel }) ?? fallback;
  }
  return fallback;
}

function permissionList(perms = {}) {
  const keys = ['view', 'edit', 'review', 'publish', 'manage'].filter((key) => perms[key]);
  return keys.length ? keys.join(', ') : t('pages.privacy.none');
}

function requesterStatusHtml(status) {
  const events = Array.isArray(status.events) ? status.events : [];
  const verifyButton = status.verified
    ? badge(t('pages.privacy.identityVerified'), 'success', 'bi-person-check')
    : `<button type="button" class="btn btn-sm btn-primary" data-privacy-verify-token><i class="bi bi-envelope-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.verifyMyEmail'))}</button>`;
  const download = status.exportReady
    ? `<a class="btn btn-sm btn-success" data-privacy-download-export href="${escapeHtml(apiBaseUrl() + (status.downloadPath || ''))}"><i class="bi bi-download me-1" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.downloadMyExport'))}</a>`
    : '';
  return `<div class="d-flex flex-wrap justify-content-between gap-2 align-items-start mb-3">
      <div>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
          <span class="tt-mono fw-semibold" data-privacy-status-reference>${escapeHtml(status.reference || '')}</span>
          ${renderDecoration(privacyRequestStatusBadge(status.status))}
          ${status.overdue ? badge(t('pages.privacy.overdue'), 'danger', 'bi-exclamation-octagon') : ''}
        </div>
        <div class="small text-body-secondary">${escapeHtml(t('pages.privacy.typeLabel'))} <strong>${escapeHtml(String(status.type || '').replace(/_/g, ' '))}</strong> - ${escapeHtml(t('pages.privacy.submittedOn', { timestamp: formatDateTimeUtc(status.submittedAt) }))} - ${escapeHtml(t('pages.privacy.dueOn', { timestamp: formatDateTimeUtc(status.dueAt) }))}</div>
      </div>
      <div class="d-flex flex-wrap gap-2">${verifyButton} ${download}</div>
    </div>
    ${status.outcomeMessage ? renderAlert({ tone: "info", icon: null, dataAttrs: { "data-privacy-outcome": "" }, contentHtml: `${escapeHtml(status.outcomeMessage)}` }) : ''}
    <dl class="tt-info-list mb-3">
      <div class="tt-info-row"><dt>${escapeHtml(t('pages.privacy.verificationLabel'))}</dt><dd>${status.verified ? escapeHtml(t('domain.privacy.status.verified')) : escapeHtml(t('pages.privacy.pendingVerification'))}</dd></div>
      <div class="tt-info-row"><dt>${escapeHtml(t('pages.privacy.responseTarget'))}</dt><dd>${escapeHtml(t('pages.privacy.responseTargetDays', { days: status.policy?.responseTargetDays ?? 30 }))}</dd></div>
      ${status.extendedAt ? `<div class="tt-info-row"><dt>${escapeHtml(t('pages.privacy.deadlineExtended'))}</dt><dd>${escapeHtml(formatDateTimeUtc(status.extendedAt))}</dd></div>` : ''}
      ${status.clockStoppedAt ? `<div class="tt-info-row"><dt>${escapeHtml(t('pages.privacy.clockStopped'))}</dt><dd>${escapeHtml(formatDateTimeUtc(status.clockStoppedAt))}</dd></div>` : ''}
    </dl>
    <h3 class="h6 fw-bold">${escapeHtml(t('pages.privacy.progressHeading'))}</h3>
    <div class="small" data-privacy-status-events>${events.length ? events.map((event) => `<div class="border-bottom py-1"><span class="text-body-secondary">${escapeHtml(formatDateTimeUtc(event.at))}</span> - ${escapeHtml(privacyEventMessage(event))}</div>`).join('') : `<span class="text-body-secondary">${escapeHtml(t('pages.privacy.noProgressEvents'))}</span>`}</div>`;
}

function renderRequestFormHtml(options) {
  const types = Array.isArray(options.requestTypes) ? options.requestTypes : [];
  const contactEmail = options.contactEmail || options.supportEmail || '';
  return `${renderAlert({ tone: "info", icon: "bi-shield-check", contentHtml: `<div>
        ${escapeHtml(t('pages.privacy.introBeforeTenant'))} <strong>${escapeHtml(options.tenant?.name || t('pages.privacy.thisServiceDesk'))}</strong>${escapeHtml(t('pages.privacy.introAfterTenant'))} <strong>${escapeHtml(String(options.responseTargetDays ?? 30))}</strong> ${escapeHtml(t('pages.privacy.introAfterDays'))}
        ${contactEmail ? `<div class="mt-1">${escapeHtml(t('pages.privacy.privacyContactLabel'))} <a href="mailto:${escapeHtml(contactEmail)}">${escapeHtml(contactEmail)}</a></div>` : ''}
      </div>` })}
    <form class="row g-3" data-privacy-request-form novalidate>
      <div class="tt-honeypot" aria-hidden="true">
        <label for="privacy-request-website">${escapeHtml(t('domain.saleSail.source.web'))}</label>
        <input id="privacy-request-website" name="website" type="text" tabindex="-1" autocomplete="off">
      </div>
      <input type="hidden" name="tenant" value="${escapeHtml(options.tenant?.slug || '')}">
      <div class="col-md-6"><label class="form-label fw-semibold" for="privacy-req-name">${escapeHtml(t('pages.privacy.yourName'))}</label><input class="form-control" id="privacy-req-name" name="name" maxlength="120" required></div>
      <div class="col-md-6"><label class="form-label fw-semibold" for="privacy-req-email">${escapeHtml(t('pages.privacy.emailAddress'))}</label><input class="form-control" id="privacy-req-email" name="email" type="email" maxlength="200" required></div>
      <div class="col-md-6"><label class="form-label fw-semibold" for="privacy-req-type">${escapeHtml(t('pages.privacy.requestType'))}</label><select class="form-select" id="privacy-req-type" name="type" required>${types.map((type) => `<option value="${escapeHtml(type.id)}">${escapeHtml(type.label || type.id)}</option>`).join('')}</select></div>
      <div class="col-md-6"><label class="form-label fw-semibold" for="privacy-req-contact">${escapeHtml(t('pages.privacy.preferredContact'))}</label><select class="form-select" id="privacy-req-contact" name="preferredContact"><option value="email">${escapeHtml(t('catalogue.fields.type.email'))}</option><option value="phone">${escapeHtml(t('catalogue.fields.type.tel'))}</option><option value="portal">${escapeHtml(t('pages.privacy.contactPortal'))}</option></select></div>
      <div class="col-12"><label class="form-label fw-semibold" for="privacy-req-refs">${escapeHtml(t('pages.privacy.incidentRefsLabel'))}</label><input class="form-control" id="privacy-req-refs" name="incidentReferences" placeholder="${escapeHtml(t('pages.privacy.incidentRefsPlaceholder'))}" maxlength="1000"></div>
      <div class="col-12"><label class="form-label fw-semibold" for="privacy-req-details">${escapeHtml(t('pages.privacy.requestDetails'))}</label><textarea class="form-control" id="privacy-req-details" name="details" rows="4" maxlength="4000" required placeholder="${escapeHtml(t('pages.privacy.requestDetailsPlaceholder'))}"></textarea></div>
      <div class="col-12 d-flex flex-wrap gap-2 align-items-center"><button type="submit" class="btn btn-primary" data-privacy-submit><i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.submitRequest'))}</button><span class="small text-body-secondary">${escapeHtml(t('pages.privacy.verificationNote'))}</span></div>
    </form>
    <div class="mt-3" data-privacy-submit-result aria-live="polite"></div>`;
}

function staffQueueHtml(data) {
  const canManageQueue = canOperation('governance_privacy_request', 'manage', data, { capabilityFallback: ['app:governance:privacy.manage'] });
  if (!canManageQueue) {
    return `<div class="tt-card-body">${renderAlert({ tone: 'danger', icon: null, role: 'alert', className: 'mb-0', contentHtml: escapeHtml(t('errors.code.forbidden')) })}</div>`;
  }
  const rows = Array.isArray(data.requests) ? data.requests : [];
  const counts = data.counts || {};
  const filters = `${renderFilterBar({ ariaLabel: t('pages.privacy.filterAria'), filtersHtml: `      <div class="tt-filter"><label for="privacy-queue-status">${escapeHtml(t('pages.tickets.status'))}</label><select class="form-select" id="privacy-queue-status">
        <option value="">${escapeHtml(t('pages.tickets.allStatuses'))}</option>
        ${PRIVACY_REQUEST_STATUSES.map((s) => `<option value="${s}">${escapeHtml(privacyRequestStatusLabel(s))} (${escapeHtml(String(counts[s] ?? 0))})</option>`).join('')}
      </select></div>
      <div class="tt-filter tt-filter-grow"><label>${escapeHtml(t('pages.privacy.summaryLabel'))}</label><div class="d-flex flex-wrap gap-2 pt-1">
        ${renderChip({ dataAttrs: { 'data-privacy-total': '' }, contentHtml: escapeHtml(t('pages.privacy.shown', { count: data.total ?? rows.length })) })}
        ${renderChip({ contentHtml: `<i class="bi bi-exclamation-octagon" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.overdueCount', { count: counts.overdue ?? 0 }))}` })}
        ${renderChip({ contentHtml: `<i class="bi bi-person-check" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.dayTarget', { count: data.policy?.responseTargetDays ?? 30 }))}` })}
      </div></div>
    ` })}`;
  if (!rows.length) {
    return `<div class="tt-card-body">${filters}${emptyBlock('bi-shield-check', t('pages.privacy.queueEmptyTitle'), t('pages.privacy.queueEmptyMessage'))}</div>`;
  }
  return `<div class="tt-card-body pb-0">${filters}</div><div class="tt-card-body tt-card-body-flush" data-privacy-queue><table id="privacy-requests-table" aria-label="${escapeHtml(t('pages.privacy.staffCardTitle'))}"></table></div>`;
}

function initPrivacyQueue(rows) {
  if (!document.querySelector('#privacy-requests-table')) return;
  initDataTable('#privacy-requests-table', {
    entityLabel: t('pages.privacy.staffCardTitle'),
    data: rows,
    pagination: rows.length > 10,
    rowAttributes: (row) => ({ 'data-privacy-request-id': row.id || '', 'data-privacy-status': row.status || '' }),
    columns: [
      { field: 'reference', title: t('pages.privacy.colReference'), sortable: true, formatter: (value, row) => `<span class="tt-mono fw-semibold">${escapeHtml(row.reference)}</span><div class="small text-body-secondary">${escapeHtml(formatDateTimeUtc(row.submittedAt))}</div>` },
      { field: 'requesterName', title: t('pages.privacy.colRequester'), sortable: true, formatter: (value, row) => `${escapeHtml(row.requesterName)}<div class="small text-body-secondary">${escapeHtml(row.requesterEmail)}</div>` },
      { field: 'type', title: t('catalogue.fields.fieldType'), sortable: true, formatter: (value) => escapeHtml(String(value || '').replace(/_/g, ' ')) },
      { field: 'status', title: t('pages.tickets.status'), sortable: true, formatter: (value, row) => `${renderDecoration(privacyRequestStatusBadge(row.status))} ${row.overdue ? badge(t('pages.privacy.overdue'), 'danger', 'bi-exclamation-octagon') : ''}` },
      { field: 'dueAt', title: t('pages.privacy.colDue'), sortable: true, formatter: (value) => `<span class="small">${escapeHtml(formatDateTimeUtc(value))}</span>` },
      { field: 'exportReleased', title: t('pages.privacy.colExport'), formatter: (value, row) => row.exportReleased ? badge(t('pages.privacy.exportReleased'), 'success') : (row.hasExport ? badge(t('domain.saleSail.offerStatus.prepared'), 'info') : '<span class="text-body-secondary">-</span>') },
      { field: 'id', title: '', sortable: false, align: 'right', formatter: (value, row) => `<button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-open="${escapeHtml(row.id)}" data-privacy-action="open-request">${escapeHtml(t('domain.improvement.action.open'))}</button>` },
    ],
  });
}

function privacyProviderLabel(provider) {
  const id = String(provider?.id || '');
  const translated = id ? tOptional(`pages.privacy.provider.${id}`) : null;
  return translated ?? String(provider?.label || id || '');
}

function privacyProviderRowsHtml(providers) {
  const rows = Array.isArray(providers) ? providers : [];
  return rows.map((provider) => {
    const holds = Number(provider?.holds || 0);
    return `<div class="small" data-privacy-provider-count="${escapeHtml(provider?.id || '')}">${escapeHtml(privacyProviderLabel(provider))}: ${escapeHtml(t('pages.privacy.providerRecords', { count: String(provider?.total ?? 0) }))}${holds > 0 ? ` ${badge(t('pages.privacy.legalHoldCount', { count: String(holds) }), 'danger', 'bi-lock')}` : ''}</div>`;
  }).join('');
}

function privacyProviderCoverageHtml(providers) {
  const rows = Array.isArray(providers) ? providers : [];
  if (!rows.length) return '';
  return `<div class="d-flex flex-wrap gap-2" data-privacy-providers>${rows.map((provider) => `<span class="tt-chip" data-privacy-provider="${escapeHtml(provider.id)}"><i class="bi bi-plug" aria-hidden="true"></i>${escapeHtml(privacyProviderLabel(provider))}</span>`).join('')}</div>`;
}

function privacyDetailHtml(request) {
  const canManage = canOperation('governance_privacy_request', 'manage', request, { capabilityFallback: ['app:governance:privacy.manage'] });
  const events = Array.isArray(request.events) ? request.events : [];
  const linked = request.linked || {};
  const counts = linked.counts || {};
  const archiveTotal = Number(counts.archiveRecords || 0) + Number(counts.archiveStage2Records || 0) + Number(counts.archiveDrawers || 0) + Number(counts.archiveStage2Drawers || 0);
  const archiveCountsLine = archiveTotal > 0 ? `<div class="small text-body-secondary mt-1">${escapeHtml(t('pages.privacy.archiveCounts', { stage1: String(counts.archiveRecords || 0), stage2: String(counts.archiveStage2Records || 0), drawers: String(counts.archiveDrawers || 0), stage2Drawers: String(counts.archiveStage2Drawers || 0) }))}</div>` : '';
  const exportData = request.export || null;
  const statusOptions = PRIVACY_REQUEST_STATUSES.map((s) => `<option value="${s}"${s === request.status ? ' selected' : ''}>${escapeHtml(privacyRequestStatusLabel(s))}</option>`).join('');
  const restrictions = Array.isArray(request.restrictions) ? request.restrictions : [];
  const isRestricted = restrictions.some((row) => String(row.email || '').toLowerCase() === String(request.requesterEmail || '').toLowerCase());
  const erasureUi = request.type === 'erasure' ? `<hr><h3 class="h6 fw-bold">${escapeHtml(t('pages.privacy.erasureHeading'))}</h3>
      <p class="small text-body-secondary">${escapeHtml(t('pages.privacy.erasureHelp'))}</p>
      <button type="button" class="btn btn-sm btn-outline-danger" data-privacy-action="erasure-preview"><i class="bi bi-search me-1" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.previewErasure'))}</button>
      <div class="mt-2" data-privacy-erasure-host></div>` : '';
  const restrictionUi = request.type === 'restriction' || request.type === 'consent_withdrawal'
    ? `<hr><h3 class="h6 fw-bold">${escapeHtml(t('pages.privacy.restrictionHeading'))}</h3>
       <div class="d-flex flex-wrap gap-2">
         ${request.type === 'consent_withdrawal'
            ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-action="withdraw-consent">${escapeHtml(t('pages.privacy.withdrawEmailUpdates'))}</button>`
            : `<button type="button" class="btn btn-sm btn-outline-warning" data-privacy-action="apply-restriction">${escapeHtml(t('pages.privacy.applyRestriction'))}</button>
               <button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-action="lift-restriction">${escapeHtml(t('pages.privacy.liftRestriction'))}</button>`}
       </div>
       <div class="small text-body-secondary mt-1">${escapeHtml(t('pages.privacy.currentStatusLabel'))} ${escapeHtml(isRestricted ? t('pages.privacy.restrictionActive') : t('pages.privacy.restrictionInactive'))}</div>` : '';
  const rectificationUi = request.type === 'rectification' ? `<hr><h3 class="h6 fw-bold">${escapeHtml(t('pages.privacy.rectificationHeading'))}</h3>
      <div class="row g-2">
        <div class="col-md-4"><label class="form-label small mb-0" for="privacy-fix-name">${escapeHtml(t('pages.privacy.fieldName'))}</label><input class="form-control form-control-sm" id="privacy-fix-name" data-privacy-fix="name" value="${escapeHtml(request.requesterName || '')}"></div>
        <div class="col-md-4"><label class="form-label small mb-0" for="privacy-fix-email">${escapeHtml(t('catalogue.fields.type.email'))}</label><input class="form-control form-control-sm" id="privacy-fix-email" data-privacy-fix="email" value="${escapeHtml(request.requesterEmail || '')}"></div>
        <div class="col-md-4"><label class="form-label small mb-0" for="privacy-fix-phone">${escapeHtml(t('catalogue.fields.type.tel'))}</label><input class="form-control form-control-sm" id="privacy-fix-phone" data-privacy-fix="phone" value=""></div>
        <div class="col-md-6"><label class="form-label small mb-0" for="privacy-fix-title">${escapeHtml(t('pages.privacy.fieldJobTitle'))}</label><input class="form-control form-control-sm" id="privacy-fix-title" data-privacy-fix="jobTitle" value=""></div>
        <div class="col-md-6"><label class="form-label small mb-0" for="privacy-fix-location">${escapeHtml(t('pages.privacy.fieldLocation'))}</label><input class="form-control form-control-sm" id="privacy-fix-location" data-privacy-fix="location" value=""></div>
        <div class="col-12"><button type="button" class="btn btn-sm btn-outline-primary" data-privacy-action="apply-rectification">${escapeHtml(t('pages.privacy.applyCorrection'))}</button></div>
      </div>` : '';
  const exportReleaseStatus = exportData?.releasedAt ? t('pages.privacy.exportReleasedAt', { timestamp: formatDateTimeUtc(exportData.releasedAt) }) : t('pages.privacy.notReleased');
  return `<div data-privacy-detail-modal="${escapeHtml(request.id)}">
    <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start mb-3">
      <div>
        <div class="d-flex flex-wrap gap-2 align-items-center mb-1">
          <span class="tt-mono fw-semibold">${escapeHtml(request.reference)}</span>
          ${renderDecoration(privacyRequestStatusBadge(request.status))}
          ${badge(String(request.type || '').replace(/_/g, ' '), 'info')}
          ${request.overdue ? badge(t('pages.privacy.overdue'), 'danger', 'bi-exclamation-octagon') : ''}
          ${request.verified ? badge(t('domain.privacy.status.verified'), 'success', 'bi-person-check') : badge(t('pages.privacy.unverified'), 'warning', 'bi-hourglass-split')}
        </div>
        <div class="small text-body-secondary">${escapeHtml(request.requesterName)} - ${escapeHtml(request.requesterEmail)} - ${escapeHtml(t('pages.privacy.submittedLower', { timestamp: formatDateTimeUtc(request.submittedAt) }))} - ${escapeHtml(t('pages.privacy.dueLower', { timestamp: formatDateTimeUtc(request.dueAt) }))}</div>
      </div>
      ${canManage && !request.verified ? `<button type="button" class="btn btn-sm btn-primary" data-privacy-action="verify-manually"><i class="bi bi-person-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.verifyManually'))}</button>` : ''}
    </div>
    <div class="mb-3"><div class="small fw-semibold">${escapeHtml(t('pages.privacy.requesterDetails'))}</div><div class="small tt-prose">${escapeHtml(request.details || '')}</div>${(request.incidentReferences || []).length ? `<div class="small text-body-secondary mt-1">${escapeHtml(t('pages.privacy.references', { references: (request.incidentReferences || []).join(', ') }))}</div>` : ''}</div>
    <div class="row g-2 mb-3 small">
      <div class="col-md-6"><div class="border rounded p-2 h-100"><div class="fw-semibold mb-1">${escapeHtml(t('pages.privacy.linkedDataPreview'))}</div>${escapeHtml(t('pages.privacy.linkedCounts', { tickets: counts.tickets ?? 0, serviceRequests: counts.serviceRequests ?? 0, contacts: counts.contacts ?? 0, attachments: counts.attachments ?? 0, outbox: counts.outbox ?? 0, feedback: counts.feedback ?? 0 }))}${archiveCountsLine}<div class="mt-1" data-privacy-linked-providers>${privacyProviderRowsHtml(linked.providers)}</div></div></div>
      <div class="col-md-6"><div class="border rounded p-2 h-100"><div class="fw-semibold mb-1">${escapeHtml(t('pages.privacy.restrictionsTitle'))}</div>${isRestricted ? badge(t('pages.privacy.outboundRestricted'), 'warning', 'bi-slash-circle') : escapeHtml(t('pages.privacy.noActiveRestriction'))} ${(linked.legalHolds || []).length ? badge(t('pages.privacy.legalHoldCount', { count: linked.legalHolds.length }), 'danger', 'bi-lock') : escapeHtml(t('pages.privacy.noLegalHolds'))}</div></div>
    </div>
    ${canManage ? `<div class="border rounded p-3 mb-3" data-privacy-status-update>
      <h3 class="h6 fw-bold">${escapeHtml(t('pages.privacy.statusUpdateTitle'))}</h3>
      <div class="row g-2">
        <div class="col-md-4"><label class="form-label small mb-0" for="privacy-update-status">${escapeHtml(t('pages.tickets.status'))}</label><select class="form-select form-select-sm" id="privacy-update-status" data-privacy-update-status>${statusOptions}</select></div>
        <div class="col-md-8"><label class="form-label small mb-0" for="privacy-update-outcome">${escapeHtml(t('pages.privacy.outcomeLabel'))}</label><input class="form-control form-control-sm" id="privacy-update-outcome" data-privacy-update-outcome maxlength="4000" value="${escapeHtml(request.outcomeMessage || '')}"></div>
        <div class="col-12"><label class="form-label small mb-0" for="privacy-update-note">${escapeHtml(t('pages.privacy.internalNoteLabel'))}</label><textarea class="form-control form-control-sm" id="privacy-update-note" data-privacy-update-note rows="2" maxlength="4000"></textarea></div>
        <div class="col-12 d-flex flex-wrap gap-2 align-items-end">
          <button type="button" class="btn btn-sm btn-primary" data-privacy-action="update-status">${escapeHtml(t('pages.privacy.saveStatusOutcome'))}</button>
          <div class="d-flex gap-1 align-items-end"><div><label class="form-label small mb-0" for="privacy-extend-days">${escapeHtml(t('pages.privacy.extendDaysLabel'))}</label><input class="form-control form-control-sm" id="privacy-extend-days" data-privacy-extend-days type="number" min="1" max="90" value="14" class="tt-max-w-90"></div><div><label class="form-label small mb-0" for="privacy-extend-reason">${escapeHtml(t('pages.privacy.reasonLabel'))}</label><input class="form-control form-control-sm" id="privacy-extend-reason" data-privacy-extend-reason maxlength="300" placeholder="${escapeHtml(t('pages.privacy.reasonLabel'))}"></div><button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-action="extend">${escapeHtml(t('pages.privacy.extendAction'))}</button></div>
          ${request.clockStoppedAt ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-action="clock-resume">${escapeHtml(t('pages.privacy.resumeClock'))}</button>` : `<button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-action="clock-stop">${escapeHtml(t('pages.privacy.stopClock'))}</button>`}
        </div>
      </div>
    </div>
    <div class="border rounded p-3 mb-3" data-privacy-export-panel>
      <h3 class="h6 fw-bold">${escapeHtml(t('pages.privacy.exportBundleTitle'))}</h3>
      <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
        <div class="form-check small"><input class="form-check-input" type="checkbox" id="privacy-export-internal" data-privacy-export-internal><label class="form-check-label" for="privacy-export-internal">${escapeHtml(t('pages.privacy.includeInternalNotes'))}</label></div>
        <button type="button" class="btn btn-sm btn-outline-primary" data-privacy-action="prepare-export">${escapeHtml(exportData ? t('pages.privacy.rebuildExport') : t('pages.privacy.prepareExport'))}</button>
        ${exportData ? `<button type="button" class="btn btn-sm btn-success" data-privacy-action="release-export">${escapeHtml(t('pages.privacy.releaseExport'))}</button><button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-action="download-export"><i class="bi bi-download me-1" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.downloadForReview'))}</button>` : ''}
      </div>
      ${exportData ? `<div class="small text-body-secondary" data-privacy-export-meta>${escapeHtml(t('pages.privacy.exportMeta', { preparedAt: formatDateTimeUtc(exportData.preparedAt), preparedBy: exportData.preparedByName || t('pages.privacy.handlerFallback'), expiresAt: formatDateTimeUtc(exportData.expiresAt), downloads: exportData.downloadCount ?? 0, releaseStatus: exportReleaseStatus }))}</div>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.privacy.noExportNote'))}</div>`}
    </div>` : ''}
    ${canManage ? restrictionUi : ''}
    ${canManage ? rectificationUi : ''}
    ${canManage ? erasureUi : ''}
    <hr>
    <h3 class="h6 fw-bold">${escapeHtml(t('pages.privacy.auditHistoryTitle'))}</h3>
    <div class="small" data-privacy-detail-events>${events.length ? events.slice().reverse().map((event) => `<div class="border-bottom py-1"><span class="text-body-secondary">${escapeHtml(formatDateTimeUtc(event.at))}</span> ${badge(event.visibility === 'requester' ? t('pages.privacy.requesterVisible') : t('pages.privacy.internal'), event.visibility === 'requester' ? 'info' : 'secondary')} <strong>${escapeHtml(event.byName || t('pages.problemDetail.system'))}</strong> - ${escapeHtml(privacyEventMessage(event))}</div>`).join('') : `<span class="text-body-secondary">${escapeHtml(t('pages.privacy.noAuditEvents'))}</span>`}</div>
  </div>`;
}

async function initPrivacyPage(host, context) {
  const statusHost = host.querySelector('[data-privacy-status-host]');
  const formHost = host.querySelector('[data-privacy-request-form-host]');
  const options = await dataSource.getPrivacyRequestOptions(context.tenantSlug ? { tenant: context.tenantSlug } : {}).catch(() => null);
  if (options && formHost) {
    formHost.innerHTML = renderRequestFormHtml(options);
    const form = formHost.querySelector('[data-privacy-request-form]');
    form.addEventListener('submit', async (event) => {
      event.preventDefault();
      const resultEl = formHost.querySelector('[data-privacy-submit-result]');
      resultEl.innerHTML = '';
      const payload = {
        tenant: form.querySelector('[name="tenant"]')?.value || options.tenant?.slug || '',
        name: form.querySelector('[name="name"]').value.trim(),
        email: form.querySelector('[name="email"]').value.trim(),
        type: form.querySelector('[name="type"]').value,
        preferredContact: form.querySelector('[name="preferredContact"]').value,
        incidentReferences: form.querySelector('[name="incidentReferences"]').value.trim(),
        details: form.querySelector('[name="details"]').value.trim(),
        website: form.querySelector('[name="website"]').value,
      };
      const button = form.querySelector('[data-privacy-submit]');
      button.disabled = true;
      try {
        const result = await dataSource.submitPrivacyRequest(payload);
        const acknowledgement = result.messageCode === 'privacy_request_received'
          ? t('pages.privacy.submitAckFallback')
          : (result.message || t('pages.privacy.submitAckFallback'));
        const message = escapeHtml(acknowledgement);
        const reference = result.reference ? ` ${escapeHtml(t('pages.privacy.referenceLabel'))} <strong class="tt-mono">${escapeHtml(result.reference)}</strong>.` : '';
        resultEl.innerHTML = `${renderAlert({ tone: "success", icon: null, role: "status", className: "mb-0", dataAttrs: {"data-privacy-submit-ack": ""}, contentHtml: `${message}${reference}` })}`;
        form.reset();
      } catch (error) {
        const fields = error?.fields || {};
        resultEl.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(Object.values(fields)[0] || error.message || t('pages.privacy.submitFailed'))}` });
      } finally {
        button.disabled = false;
      }
    });
  } else if (formHost) {
    formHost.innerHTML = renderAlert({ tone: "secondary", icon: null, className: "mb-0", contentHtml: escapeHtml(t('pages.privacy.intakeUnavailable')) });
  }

  const loadStatus = async () => {
    if (!statusHost || !context.token) return;
    try {
      let status = await dataSource.getPrivacyRequestStatus(context.token);
      const render = () => {
        statusHost.innerHTML = requesterStatusHtml(status);
        const verifyBtn = statusHost.querySelector('[data-privacy-verify-token]');
        if (verifyBtn) {
          verifyBtn.addEventListener('click', async () => {
            verifyBtn.disabled = true;
            try {
              status = await dataSource.verifyPrivacyRequest(context.token);
              toast(t('pages.privacy.emailVerifiedToast'), { type: 'success', title: t('pages.privacy.requestToastTitle') });
              render();
            } catch (error) {
              toast(error.message || t('pages.privacy.verifyFailed'), { type: 'danger' });
              verifyBtn.disabled = false;
            }
          });
        }
      };
      render();
    } catch (error) {
      statusHost.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(error.message || t('pages.privacy.invalidLink'))}` });
    }
  };

  await loadStatus();
}

async function initPrivacyStaff(staffHost, providersHost) {
  if (!staffHost) return;
  let staffState = { status: '', requests: [] };
  const loadStaff = async () => {
    if (!staffHost) return;
    try {
      const data = await governanceDataSource.listPrivacyRequests(staffState.status ? { status: staffState.status } : {});
      staffState.requests = data.requests || [];
      if (providersHost) {
        providersHost.innerHTML = privacyProviderCoverageHtml(data.providers || []);
      }
      staffHost.innerHTML = staffQueueHtml(data);
      if (staffState.requests.length) initPrivacyQueue(staffState.requests);
      const select = staffHost.querySelector('#privacy-queue-status');
      if (select) {
        select.value = staffState.status;
        select.addEventListener('change', () => { staffState.status = select.value; loadStaff(); });
      }
    } catch (error) {
      staffHost.innerHTML = `<div class="tt-card-body">${renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(error.message || t('pages.privacy.loadQueueFailed'))}` })}</div>`;
    }
  };

  const downloadBlob = (blob, filename) => {
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = filename || 'privacy-export.json';
    document.body.appendChild(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
  };

  const openRequest = async (id) => {
    let request;
    try {
      request = await governanceDataSource.getPrivacyRequest(id);
    } catch (error) {
      toast(error.message || t('pages.privacy.loadRequestFailed'), { type: 'danger' });
      return;
    }
    const modal = openModal({
      title: t('pages.privacy.modalTitle', { reference: request.reference }),
      size: 'modal-xl',
      scrollable: true,
      bodyHtml: privacyDetailHtml(request),
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.routing.close'))}</button>`,
    });
    const afterAction = async (message) => {
      toast(message, { type: 'success' });
      modal.hide();
      await loadStaff();
    };
    const callUpdate = async (payload, message) => {
      try {
        await governanceDataSource.updatePrivacyRequest(id, payload);
        await afterAction(message);
      } catch (error) {
        const fields = error?.fields || {};
        toast(Object.values(fields)[0] || error?.message || t('pages.privacy.updateFailed'), { type: 'danger' });
      }
    };
    modal.el.addEventListener('click', async (event) => {
      const btn = event.target.closest('[data-privacy-action]');
      if (!btn) return;
      const action = btn.dataset.privacyAction;
      const body = modal.el;
      if (action === 'verify-manually') {
        btn.disabled = true;
        try {
          await governanceDataSource.verifyPrivacyRequestStaff(id, { method: 'manual', note: body.querySelector('[data-privacy-update-note]')?.value.trim() || '' });
          await afterAction(t('pages.privacy.identityVerifiedToast'));
        } catch (error) { toast(error.message || t('pages.privacy.verifyRequestFailed'), { type: 'danger' }); btn.disabled = false; }
        return;
      }
      if (action === 'update-status') {
        const status = body.querySelector('[data-privacy-update-status]')?.value || '';
        const outcomeMessage = body.querySelector('[data-privacy-update-outcome]')?.value.trim() || '';
        const note = body.querySelector('[data-privacy-update-note]')?.value.trim() || '';
        await callUpdate({ action: 'update_status', status, outcomeMessage, note }, t('pages.privacy.statusUpdatedToast'));
        return;
      }
      if (action === 'extend') {
        await callUpdate({ action: 'extend', days: Number(body.querySelector('[data-privacy-extend-days]')?.value || 0), reason: body.querySelector('[data-privacy-extend-reason]')?.value.trim() || '' }, t('pages.privacy.deadlineExtendedToast'));
        return;
      }
      if (action === 'clock-stop' || action === 'clock-resume') {
        const note = body.querySelector('[data-privacy-update-note]')?.value.trim() || body.querySelector('[data-privacy-extend-reason]')?.value.trim() || '';
        await callUpdate({ action: action === 'clock-stop' ? 'clock_stop' : 'clock_resume', reason: note, note }, action === 'clock-stop' ? t('pages.privacy.clockStoppedToast') : t('pages.privacy.clockResumedToast'));
        return;
      }
      if (action === 'prepare-export') {
        btn.disabled = true;
        try {
          await governanceDataSource.preparePrivacyExport(id, { includeInternalNotes: Boolean(body.querySelector('[data-privacy-export-internal]')?.checked) });
          await afterAction(t('pages.privacy.exportPreparedToast'));
        } catch (error) {
          const fields = error?.fields || {};
          toast(Object.values(fields)[0] || error?.message || t('pages.privacy.prepareExportFailed'), { type: 'danger' });
          btn.disabled = false;
        }
        return;
      }
      if (action === 'release-export') {
        await callUpdate({ action: 'release_export' }, t('pages.privacy.exportReleasedToast'));
        return;
      }
      if (action === 'download-export') {
        try {
          const result = await governanceDataSource.downloadPrivacyExport(id);
          downloadBlob(result.blob, result.filename);
          toast(t('pages.privacy.exportDownloadedToast'), { type: 'success' });
        } catch (error) { toast(error.message || t('pages.privacy.downloadExportFailed'), { type: 'danger' }); }
        return;
      }
      if (action === 'erasure-preview') {
        btn.disabled = true;
        try {
          const result = await governanceDataSource.previewPrivacyErasure(id);
          const preview = result.preview || {};
          const hostEl = body.querySelector('[data-privacy-erasure-host]');
          const holds = Array.isArray(preview.legalHolds) ? preview.legalHolds : [];
          const archiveTotal = Number(preview.counts?.archiveRecords || 0) + Number(preview.counts?.archiveStage2Records || 0) + Number(preview.counts?.archiveDrawers || 0) + Number(preview.counts?.archiveStage2Drawers || 0);
          const archiveLine = archiveTotal > 0 ? `<div class="small">${escapeHtml(t('pages.privacy.archiveCounts', { stage1: String(preview.counts?.archiveRecords || 0), stage2: String(preview.counts?.archiveStage2Records || 0), drawers: String(preview.counts?.archiveDrawers || 0), stage2Drawers: String(preview.counts?.archiveStage2Drawers || 0) }))}</div>` : '';
          const providerRows = privacyProviderRowsHtml(preview.providers);
          hostEl.innerHTML = `${renderAlert({ tone: "warning", icon: null, role: "alert", dataAttrs: {"data-privacy-erasure-preview": ""}, contentHtml: `<strong>${escapeHtml(t('pages.privacy.erasurePreviewTitle'))}</strong> ${escapeHtml(t('pages.privacy.erasurePreviewCounts', { tickets: preview.counts?.tickets ?? 0, serviceRequests: preview.counts?.serviceRequests ?? 0, contacts: preview.counts?.contacts ?? 0, outbox: preview.counts?.outbox ?? 0, feedback: preview.counts?.feedback ?? 0, attachments: preview.counts?.attachments ?? 0, users: preview.counts?.users ?? 0 }))}${archiveLine}${providerRows ? `<div class="mt-1" data-privacy-erasure-providers>${providerRows}</div>` : ''}
            ${holds.length ? `<div class="mt-1 text-danger"><strong>${escapeHtml(t('pages.privacy.legalHoldBlocksTitle'))}</strong> ${holds.map((h) => escapeHtml(h.reference || h.id)).join(', ')}${escapeHtml(t('pages.privacy.legalHoldBlocksAfter'))}</div>` : ''}
            <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="privacy-erasure-confirm" data-privacy-erasure-confirm><label class="form-check-label small" for="privacy-erasure-confirm">${escapeHtml(t('pages.privacy.erasureConfirmLabel'))}</label></div>
            ${holds.length ? `<div class="form-check mt-1"><input class="form-check-input" type="checkbox" id="privacy-erasure-override" data-privacy-erasure-override><label class="form-check-label small" for="privacy-erasure-override">${escapeHtml(t('pages.privacy.erasureOverrideLabel'))}</label></div><input class="form-control form-control-sm mt-1" data-privacy-erasure-reason maxlength="500" placeholder="${escapeHtml(t('pages.privacy.erasureOverridePlaceholder'))}">` : ''}
            <button type="button" class="btn btn-sm btn-danger mt-2" data-privacy-action="erasure-execute">${escapeHtml(t('pages.privacy.erasureExecute'))}</button>` })}`;
        } catch (error) { toast(error.message || t('pages.privacy.previewErasureFailed'), { type: 'danger' }); btn.disabled = false; }
        return;
      }
      if (action === 'erasure-execute') {
        if (!body.querySelector('[data-privacy-erasure-confirm]')?.checked) {
          toast(t('pages.privacy.erasureConfirmRequired'), { type: 'warning' });
          return;
        }
        btn.disabled = true;
        try {
          await governanceDataSource.executePrivacyErasure(id, {
            confirm: true,
            overrideLegalHold: Boolean(body.querySelector('[data-privacy-erasure-override]')?.checked),
            overrideReason: body.querySelector('[data-privacy-erasure-reason]')?.value.trim() || '',
          });
          await afterAction(t('pages.privacy.erasureExecutedToast'));
        } catch (error) { toast(error.message || t('pages.privacy.erasureFailed'), { type: 'danger' }); btn.disabled = false; }
        return;
      }
      if (action === 'apply-restriction') {
        await callUpdate({ action: 'apply_restriction', note: body.querySelector('[data-privacy-update-note]')?.value.trim() || '' }, t('pages.privacy.restrictionAppliedToast'));
        return;
      }
      if (action === 'lift-restriction') {
        await callUpdate({ action: 'lift_restriction', note: body.querySelector('[data-privacy-update-note]')?.value.trim() || '' }, t('pages.privacy.restrictionLiftedToast'));
        return;
      }
      if (action === 'withdraw-consent') {
        await callUpdate({ action: 'withdraw_consent' }, t('pages.privacy.consentWithdrawnToast'));
        return;
      }
      if (action === 'apply-rectification') {
        const fields = {};
        body.querySelectorAll('[data-privacy-fix]').forEach((input) => { fields[input.dataset.privacyFix] = input.value.trim(); });
        await callUpdate({ action: 'apply_rectification', fields }, t('pages.privacy.rectificationAppliedToast'));
        return;
      }
    });
    modal.show();
  };

  staffHost.addEventListener('click', (event) => {
    const open = event.target.closest('[data-privacy-open]');
    if (open) openRequest(open.dataset.privacyOpen);
  });

  await loadStaff();
}

export async function renderGovernancePrivacyPage(navCtx) {
  const shell = renderShell({
    path: '/governance/privacy',
    title: t('pages.governancePrivacy.title'),
    subtitle: t('pages.governancePrivacy.subtitle'),
    actionsHtml: '',
    contentHtml: `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary">${escapeHtml(t('pages.privacy.loadingQueue'))}</div></div>`,
  });
  renderGovernanceSidebar(shell, 'privacy');
  const host = shell.contentEl;
  const canManage = hasCapability('app:governance:privacy.manage');
  if (!canManage) {
    host.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: escapeHtml(t('errors.code.forbidden')) });
    return;
  }
  host.innerHTML = `${renderAlert({ tone: 'info', icon: 'bi-shield-check', contentHtml: escapeHtml(t('pages.governancePrivacy.intro')) })}
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
      <div class="small text-body-secondary">${escapeHtml(t('pages.governancePrivacy.coverageLabel'))}</div>
      <a class="btn btn-sm btn-outline-secondary" href="#/privacy"><i class="bi bi-box-arrow-up-right me-1" aria-hidden="true"></i>${escapeHtml(t('pages.governancePrivacy.publicPageAction'))}</a>
    </div>
    <div class="mb-3" data-privacy-providers-host></div>
    <section class="tt-card tt-table-card mb-4" aria-labelledby="privacy-staff-title" data-privacy-staff-section>
      ${renderCardHead({ titleHtml: `<i class="bi bi-person-lock" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.staffCardTitle'))}`, subtitleHtml: escapeHtml(t('pages.privacy.staffCardSubtitle')), headingId: 'privacy-staff-title' })}
      <div data-privacy-staff-host><div class="tt-card-body"><div class="small text-body-secondary">${escapeHtml(t('pages.privacy.loadingQueue'))}</div></div></div>
    </section>`;
  const staffHost = host.querySelector('[data-privacy-staff-host]');
  const providersHost = host.querySelector('[data-privacy-providers-host]');
  await initPrivacyStaff(staffHost, providersHost);
  if (navCtx?.isCurrent && !navCtx.isCurrent()) return;
}

export function renderPrivacyPage() {
  const authenticated = Boolean(store.state.authenticated);
  const supportEmail = authenticated ? (store.state.tenant?.supportEmail || null) : null;
  const query = routeQuery();
  const token = query.get('token') || '';
  const tenantSlug = query.get('tenant') || (authenticated ? (store.state.tenant?.slug || '') : '');
  const canManage = authenticated && hasCapability('app:governance:privacy.manage');
  const statusCard = token
    ? `<section class="tt-card mb-4" aria-labelledby="privacy-status-title">${renderCardHead({ titleHtml: `<i class="bi bi-shield-check" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.statusCardTitle'))}`, subtitleHtml: escapeHtml(t('pages.privacy.statusCardSubtitle')), headingId: "privacy-status-title" })}<div class="tt-card-body" data-privacy-status-host><div class="small text-body-secondary">${escapeHtml(t('pages.privacy.loadingStatus'))}</div></div></section>`
    : '';
  const requestCard = `<section class="tt-card mb-4" aria-labelledby="privacy-request-title">${renderCardHead({ titleHtml: `<i class="bi bi-envelope-paper" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.requestCardTitle'))}`, subtitleHtml: escapeHtml(t('pages.privacy.requestCardSubtitle')), headingId: "privacy-request-title" })}<div class="tt-card-body" data-privacy-request-form-host><div class="small text-body-secondary">${escapeHtml(t('pages.privacy.loadingForm'))}</div></div></section>`;
  const managerNotice = canManage
    ? renderAlert({ tone: 'info', icon: 'bi-person-lock', contentHtml: `<div class="d-flex flex-wrap align-items-center justify-content-between gap-2"><span>${escapeHtml(t('pages.privacy.managerQueueHint'))}</span><a class="btn btn-sm btn-primary" href="#/governance/privacy" data-privacy-governance-link><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.managerQueueLink'))}</a></div>` })
    : '';
  const interactive = `<div data-privacy-request-centre>${statusCard}${requestCard}${managerNotice}</div>`;
  const content = `
    <div class="tt-card mb-4">
      <div class="tt-card-body d-flex flex-column flex-md-row gap-4 align-items-md-center">
        <span class="tt-stat-icon tt-stat-icon-xl"><i class="bi bi-shield-check" aria-hidden="true"></i></span>
        <div>
          <h2 class="h4 fw-bold mb-2">${escapeHtml(t('pages.privacy.heroTitle'))}</h2>
          <p class="text-body-secondary mb-0 tt-leading-relaxed" >${escapeHtml(t('pages.privacy.heroText'))}</p>
        </div>
      </div>
    </div>
    ${interactive}
    <div class="tt-privacy-grid mb-4">${privacyCards(supportEmail, !authenticated)}</div>
    <div class="tt-card">
      <div class="tt-card-body d-flex flex-column flex-md-row justify-content-between gap-3 align-items-md-center">
        <div>
          <h2 class="tt-card-title mb-1"><i class="bi bi-envelope-at" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.contactTitle'))}</h2>
          <p class="small text-body-secondary mb-0">${escapeHtml(t('pages.privacy.contactTextBefore'))} ${supportLabel(supportEmail, !authenticated)}.</p>
        </div>
        <div class="d-flex flex-wrap gap-2">
          ${!authenticated ? `<a class="btn btn-outline-secondary" href="#/login"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.backToSignIn'))}</a>` : ''}
          ${supportEmail && authenticated ? renderChip({ contentHtml: `<i class="bi bi-envelope" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.contactConfigured'))}` }) : ''}
        </div>
      </div>
    </div>`;
  const tenantName = authenticated ? String(store.state.tenant?.name || '') : '';
  const brandName = tenantName !== '' ? tenantName : t('shell.privacyData');
  const topRightHtml = authenticated
    ? `<button type="button" class="btn btn-sm btn-outline-secondary" data-privacy-back><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('pages.privacy.backToApp'))}</button>`
    : `<a class="btn btn-sm btn-primary" href="#/login"><i class="bi bi-box-arrow-in-right me-1" aria-hidden="true"></i>${escapeHtml(t('pages.login.signIn'))}</a>`;
  const app = renderPublicLayout({
    showBrandLink: !authenticated,
    brandHref: authenticated ? '#/' : '#/login',
    brandName,
    brandSubtitle: t('pages.privacy.brandSubtitle'),
    brandIcon: 'bi-shield-check',
    topRightHtml,
    footerNote: t('pages.privacy.footerNote'),
    contentHtml: `
      <div class="tt-public-card tt-public-card-wide tt-privacy-embed" data-privacy-dedicated-page>
        <div class="tt-setup-head tt-privacy-embed-head">
          <span class="tt-eyebrow">${escapeHtml(t('pages.privacy.trustCentre'))}</span>
          <h1>${escapeHtml(t('shell.privacyData'))}</h1>
          <p>${escapeHtml(t(authenticated ? 'pages.privacy.subtitleAuth' : 'pages.privacy.subtitlePublic'))}</p>
        </div>
        ${content}
      </div>`,
  });
  const back = app.querySelector('[data-privacy-back]');
  if (back) {
    back.addEventListener('click', () => {
      if (window.history.length > 1) window.history.back();
      else window.location.hash = '#/';
    });
  }
  const centre = app.querySelector('[data-privacy-request-centre]');
  if (centre) {
    initPrivacyPage(centre, { token, tenantSlug, canManage, authenticated }).catch((error) => {
      const formHost = centre.querySelector('[data-privacy-request-form-host]');
      if (formHost) formHost.innerHTML = renderAlert({ tone: "danger", icon: null, role: "alert", className: "mb-0", contentHtml: `${escapeHtml(error.message || t('pages.privacy.initFailed'))}` });
    });
  }
}
