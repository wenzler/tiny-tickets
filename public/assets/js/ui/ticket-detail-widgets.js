/**
 * Presentation builders for incident detail: SLA/timeline panels, description,
 * major-incident command panel, customer/contract and improvement sections.
 * Kept separate from the page controller so the detail page owns loading,
 * actions and event wiring.
 */
import { formatTargetMinutes as formatTarget } from '../ui/formatters.js';
import { store } from '../core/store.js';
import { canOperation, hasCapability } from '../core/authorization.js';
import { escapeHtml, badge, avatar, formatDuration, formatDateTime } from '../core/dom.js';
import { statusBadge, priorityBadge, majorBadge, timelineHtml, emptyState } from '../ui/ticket-widgets.js';
import { contactButton } from '../ui/contacts.js';
import { renderDecoration } from '../ui/decoration.js';
import { incidentStatusBadge, majorStatusBadge, majorUpdateVisibilityBadge } from '../ui/decorators/incidents.js';
import { assetCriticalityBadge, assetLifecycleBadge } from '../ui/decorators/assets.js';
import { changeStatusBadge } from '../ui/decorators/changes.js';
import { problemStatusBadge } from '../ui/decorators/problems.js';
import { improvementPirStatusBadge } from '../ui/decorators/improvement.js';
import { metaLabel, metaSubcategoryLabel, metaIcon } from '../ui/meta.js';
import { renderAlert, renderChip, renderLinkChip, renderCardHead } from '../ui/components.js';
import { t } from '../i18n/messages.js';

const MAJOR_CHANNEL_LABELS = {
  portal: 'ui.ticketDetailWidgets.channelPortal',
  email: 'catalogue.fields.type.email',
  phone: 'catalogue.fields.type.tel',
  status_page: 'ui.ticketDetailWidgets.channelStatusPage',
  other: 'ui.ticketDetailWidgets.channelOther',
};

export function majorChannelLabel(channel) {
  return MAJOR_CHANNEL_LABELS[channel] ? t(MAJOR_CHANNEL_LABELS[channel]) : metaLabel('channels', channel, channel || '');
}

function clamp(value, min, max) {
  return Math.min(max, Math.max(min, value));
}

function slaCardHtml(vm) {
  const sla = vm.sla;
  if (!sla) return '';

  const buildBlock = (kind) => {
    const isResponse = kind === 'response';
    const targetMs = Math.max(1, (isResponse ? sla.responseTargetMinutes : sla.resolutionTargetMinutes) * 60000);
    let percent = 0;
    let tone = 'info';
    let detail = '';
    let stateLabel = '';
    if (isResponse) {
      stateLabel = sla.responseState;
      if (sla.responseState === 'met') {
        percent = 100;
        tone = 'success';
        detail = t('ui.ticketDetailWidgets.slaMetWithToSpare', { duration: formatDuration(Math.abs(sla.responseRemainingMs)) });
      } else if (sla.responseState === 'breached') {
        percent = 0;
        tone = 'danger';
        detail = t('ui.ticketDetailWidgets.slaMissedBy', { duration: formatDuration(Math.abs(sla.responseRemainingMs)) });
      } else {
        percent = clamp((sla.responseRemainingMs / targetMs) * 100, 0, 100);
        detail = sla.responseBreached
          ? t('ui.ticketDetailWidgets.slaMissedBy', { duration: formatDuration(Math.abs(sla.responseRemainingMs)) })
          : t('ui.ticketDetailWidgets.slaRemaining', { duration: formatDuration(sla.responseRemainingMs) });
        tone = sla.responseBreached ? 'danger' : 'info';
      }
    } else {
      stateLabel = sla.resolutionState;
      if (sla.resolutionState === 'cancelled') {
        percent = 0;
        tone = 'secondary';
        detail = t('ui.ticketDetailWidgets.slaNotApplicable');
      } else if (sla.resolutionState === 'met') {
        percent = 100;
        tone = 'success';
        detail = t('ui.ticketDetailWidgets.slaMetWithToSpare', { duration: formatDuration(Math.abs(sla.resolutionRemainingMs)) });
      } else if (sla.resolutionState === 'breached') {
        percent = 0;
        tone = 'danger';
        detail = t('ui.ticketDetailWidgets.slaMissedBy', { duration: formatDuration(Math.abs(sla.resolutionRemainingMs)) });
      } else if (sla.paused) {
        percent = clamp((sla.resolutionRemainingMs / targetMs) * 100, 0, 100);
        tone = 'secondary';
        detail = t('ui.ticketDetailWidgets.slaClockPaused', { duration: formatDuration(sla.resolutionRemainingMs) });
      } else {
        percent = clamp((sla.resolutionRemainingMs / targetMs) * 100, 0, 100);
        tone = sla.atRisk ? 'warning' : 'info';
        detail = t('ui.ticketDetailWidgets.slaRemaining', { duration: formatDuration(sla.resolutionRemainingMs) });
      }
    }

    const title = isResponse ? t('ui.ticketWidgets.response') : t('ui.ticketWidgets.resolution');
    const target = formatTarget(isResponse ? sla.responseTargetMinutes : sla.resolutionTargetMinutes);
    const due = isResponse ? sla.responseDueLabel : sla.resolutionDueLabel;
    const doneAt = isResponse ? sla.firstResponseAt : sla.resolvedAt;
    const doneLabel = doneAt ? formatDateTime(doneAt, store.timezone()) : null;

    return `
      <div class="tt-sla-block">
        <div class="tt-sla-head">
          <strong>${escapeHtml(title)} <span class="fw-normal text-body-secondary">${escapeHtml(t('ui.ticketDetailWidgets.slaTarget', { target: target || '' }))}</span></strong>
          <span class="small ${tone === 'danger' ? 'tt-sla-danger' : tone === 'warning' ? 'tt-sla-warning' : tone === 'success' ? 'tt-sla-success' : 'text-body-secondary'}">${escapeHtml(stateLabel === 'pending' ? t('ui.ticketDetailWidgets.slaStateRunning') : stateLabel === 'met' ? t('ui.ticketDetailWidgets.slaStateMet') : stateLabel === 'breached' ? t('ui.ticketDetailWidgets.slaStateBreached') : t('ui.ticketDetailWidgets.slaStateCancelled'))}</span>
        </div>
        <div class="tt-sla-progress" role="progressbar" aria-label="${escapeHtml(t('ui.ticketDetailWidgets.slaProgressAria', { title }))}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${Math.round(percent)}">
          <div class="progress-bar bg-${tone}" style="width: ${percent.toFixed(1)}%"></div>
        </div>
        <div class="tt-sla-note d-flex flex-wrap justify-content-between gap-1">
          <span>${escapeHtml(detail)}</span>
          <span>${doneLabel ? escapeHtml(t('ui.ticketDetailWidgets.slaCompleted', { date: doneLabel })) : escapeHtml(t('ui.ticketDetailWidgets.slaDue', { date: due || '' }))}</span>
        </div>
      </div>`;
  };

  const pausedNote = sla.paused && sla.pausedAt
    ? renderAlert({ tone: "warning", icon: "bi-pause-circle", className: "mt-3 mb-0 py-2", contentHtml: escapeHtml(t('ui.ticketDetailWidgets.slaPausedNote', { at: formatDateTime(sla.pausedAt, store.timezone()), duration: formatDuration(sla.pausedMs) })) })
    : '';
  const sourceLabels = {
    contract: 'ui.ticketDetailWidgets.sourceContract',
    service_ci_matrix: 'ui.ticketDetailWidgets.sourceServiceCiMatrix',
    priority_sla: 'ui.ticketDetailWidgets.sourcePrioritySla',
    service_request_policy: 'ui.ticketDetailWidgets.sourceServiceRequestPolicy',
    change_policy: 'ui.ticketDetailWidgets.sourceChangePolicy',
  };
  const sourceLabel = sourceLabels[sla.policySource]
    ? t(sourceLabels[sla.policySource])
    : (sla.policySource || t('ui.ticketDetailWidgets.sourcePrioritySla'));
  const basisLabel = `${sourceLabel} - ${t('ui.ticketDetailWidgets.calendarBasis', {
    calendar: sla.calendarName || t('ui.ticketDetailWidgets.calendarFallback'),
    timezone: sla.calendarTimezone || 'UTC',
  })}`;
  const history = Array.isArray(sla.pauseHistory) ? sla.pauseHistory : [];
  const historyHtml = history.length
    ? `<div class="small text-body-secondary mt-2" data-sla-pause-history><strong>${escapeHtml(t('ui.ticketDetailWidgets.pauseHistory'))}</strong> ${history.map((entry) => {
      const status = String(entry.status || '').replace(/_/g, ' ');
      const at = formatDateTime(entry.pausedAt, store.timezone());
      const label = entry.resumedAt
        ? t('ui.ticketDetailWidgets.pauseEntryResumed', { status, at, resumedAt: formatDateTime(entry.resumedAt, store.timezone()), duration: formatDuration(entry.durationMs || 0) })
        : t('ui.ticketDetailWidgets.pauseEntryOngoing', { status, at });
      return escapeHtml(label);
    }).join(' - ')}</div>`
    : '';

  return `
    <section class="tt-card mb-4" aria-labelledby="sla-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-hourglass-split" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.serviceLevels'))}`, subtitleHtml: escapeHtml(t('ui.ticketDetailWidgets.serviceLevelsSubtitle', { priority: metaLabel('priorities', vm.priority, vm.priority) })), extraHtml: `<div class="small text-body-secondary mt-1" data-sla-basis>${escapeHtml(basisLabel)}</div>`, actionsHtml: `${badge(sla.badgeLabel, sla.tone, sla.badgeIcon)}`, headingId: "sla-title" })}
      <div class="tt-card-body pt-1">
        ${buildBlock('response')}
        ${buildBlock('resolution')}
        ${pausedNote}
        ${historyHtml}
        <div class="tt-sla-note mt-3">
          ${escapeHtml(t(sla.resolutionState === 'met'
            ? 'ui.ticketDetailWidgets.slaNoteResolved'
            : sla.paused
              ? 'ui.ticketDetailWidgets.slaNotePaused'
              : 'ui.ticketDetailWidgets.slaNoteDefault'))}
        </div>
      </div>
    </section>`;
}

function resolutionHtml(vm) {
  if (!vm.resolutionCode && !vm.resolutionNotes) return '';
  const canSeeInternal = hasCapability('app:tiny_tickets:tickets.commentInternal');
  const notes = vm.resolutionNotes
    ? `<div class="tt-prose">${escapeHtml(vm.resolutionNotes)}</div>`
    : `<p class="small text-body-secondary mb-0">${escapeHtml(t('ui.ticketDetailWidgets.resolutionFallbackNote'))}</p>`;
  return `
    <div class="mt-4 pt-4 border-top tt-border-soft" >
      <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <h2 class="tt-card-title mb-0"><i class="bi bi-patch-check" aria-hidden="true"></i>${escapeHtml(t('ui.ticketWidgets.resolution'))}</h2>
        ${vm.resolutionCode ? `${renderChip({ contentHtml: `<i class="bi bi-check2" aria-hidden="true"></i>${escapeHtml(metaLabel('resolutionCodes', vm.resolutionCode, vm.resolutionCode))}` })}` : ''}
        ${vm.resolvedAt ? `${renderChip({ contentHtml: `<i class="bi bi-calendar-check" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.resolvedOn', { date: vm.resolvedLabel || '' }))}` })}` : ''}
      </div>
      ${notes}
      ${canSeeInternal && vm.resolutionNotes ? `<div class="small text-body-secondary mt-2"><i class="bi bi-lock me-1" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.internalRecordNote'))}</div>` : ''}
    </div>`;
}

function assetLinksHtml(vm) {
  const assets = Array.isArray(vm.assets) ? vm.assets : [];
  const canViewAssets = hasCapability('app:tiny_tickets:assets.view');
  const empty = canViewAssets
    ? emptyState('bi-hdd-stack', t('ui.ticketDetailWidgets.noCisLinkedTitle'), t('ui.ticketDetailWidgets.noCisMessageEdit'))
    : emptyState('bi-hdd-stack', t('ui.ticketDetailWidgets.noCisLinkedTitle'), t('ui.ticketDetailWidgets.noCisMessageReadOnly'));

  return `
    <section class="tt-card mb-4" aria-labelledby="cis-title">
      ${renderCardHead({ titleHtml: `<i class="bi bi-hdd-stack" aria-hidden="true"></i>${escapeHtml(t('nav.configurationItems'))}`, subtitleHtml: escapeHtml(t('ui.ticketDetailWidgets.cisSubtitle')), actionsHtml: `${assets.length ? `${renderChip({ contentHtml: `<i class="bi bi-link-45deg" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.linkedCount', { count: assets.length }))}` })}` : ''}`, headingId: "cis-title" })}
      <div class="tt-card-body pt-1">
        ${assets.length ? `<div class="tt-list-tight">${assets.map((asset) => {
          const inner = `
            <span class="tt-asset-linked-icon"><i class="bi ${escapeHtml(metaIcon('assetTypes', asset.type, 'bi-hdd-stack') || 'bi-hdd-stack')}" aria-hidden="true"></i></span>
            <span class="tt-asset-linked-main">
              <span class="tt-asset-linked-name d-block">${escapeHtml(asset.name)}</span>
              <span class="tt-cell-sub mt-1"><span class="tt-mono">${escapeHtml(asset.ciNumber)}</span> - ${escapeHtml(metaLabel('assetTypes', asset.type, asset.type))}${asset.isDecommissioned ? ` - ${escapeHtml(t('ui.ticketDetailWidgets.decommissioned'))}` : ''}</span>
              <span class="tt-asset-linked-meta">
                ${renderDecoration(assetLifecycleBadge(asset))}
                ${renderDecoration(assetCriticalityBadge(asset))}
              </span>
            </span>
            ${canViewAssets ? '<i class="bi bi-chevron-right text-body-secondary mt-2" aria-hidden="true"></i>' : ''}`;
          const classes = `tt-asset-linked${asset.isDecommissioned ? ' is-decommissioned' : ''}`;
          return canViewAssets
            ? `<a class="${classes}" href="#/configuration?view=${encodeURIComponent(asset.id)}" title="${escapeHtml(t('ui.ticketDetailWidgets.viewCiTitle'))}">${inner}</a>`
            : `<div class="${classes}">${inner}</div>`;
        }).join('')}</div>` : empty}
        ${assets.some((asset) => asset.isDecommissioned) ? `<div class="tt-sla-note mt-2"><i class="bi bi-archive me-1" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.decommissionedNote'))}</div>` : ''}
      </div>
    </section>`;
}


function majorUpdateHtml(update) {
  const visibility = update.visibility || 'public';
  return `<article class="border-bottom py-3" data-major-update="${escapeHtml(update.id)}" data-update-visibility="${escapeHtml(visibility)}">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
      <div class="d-flex flex-wrap align-items-center gap-2">
        ${renderDecoration(majorUpdateVisibilityBadge(update))}
        ${update.channel ? `${renderChip({ contentHtml: `<i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(majorChannelLabel(update.channel))}` })}` : ''}
        <strong class="small">${escapeHtml(update.title || t('ui.ticketDetailWidgets.majorUpdateDefaultTitle'))}</strong>
      </div>
      <span class="small text-body-secondary">${escapeHtml(update.authorName || t('pages.problemDetail.unknown'))} - ${escapeHtml(formatDateTime(update.createdAt, store.timezone()))}</span>
    </div>
    <div class="small tt-pre-wrap" >${escapeHtml(update.body || '')}</div>
    ${update.nextUpdateDueAt ? `<div class="small text-body-secondary mt-1"><i class="bi bi-clock me-1" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.nextUpdateDueAt', { date: formatDateTime(update.nextUpdateDueAt, store.timezone()) }))}</div>` : ''}
  </article>`;
}

export function majorIncidentPanelHtml(panel) {
  if (!panel) return '';
  const canManageMajor = canOperation('major_incident', 'manage', panel);
  const canPostUpdate = canOperation('major_incident', 'post_update', panel);
  if (!panel.majorIncident) {
    if (!canManageMajor) return '';
    return `<section class="tt-card mb-4" data-major-incident-panel data-major-declared="false">
      ${renderCardHead({ titleHtml: `<i class="bi bi-exclamation-octagon me-1" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.majorCommandTitle'))}`, subtitleHtml: escapeHtml(t('ui.ticketDetailWidgets.majorDeclareSubtitle')), actionsHtml: `<button type="button" class="btn btn-danger btn-sm" data-action="declare-major"><i class="bi bi-exclamation-octagon-fill me-1" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.declareMajor'))}</button>` })}
    </section>`;
  }

  const links = panel.links || {};
  const problems = Array.isArray(links.problems) ? links.problems : [];
  const knownErrors = Array.isArray(links.knownErrors) ? links.knownErrors : [];
  const changes = Array.isArray(links.changes) ? links.changes : [];
  const freezes = Array.isArray(links.changeFreezes) ? links.changeFreezes : [];
  const cis = Array.isArray(links.cis) ? links.cis : [];
  const children = Array.isArray(links.children) ? links.children : [];
  const availableChildren = Array.isArray(panel.availableChildIncidents) ? panel.availableChildIncidents : [];
  const updates = Array.isArray(panel.updates) ? panel.updates.slice().reverse() : [];
  const nextDueOverdue = panel.nextUpdateDueAt && new Date(panel.nextUpdateDueAt).getTime() < Date.now() && panel.majorStatus !== 'resolved';

  const roleRow = (label, name) => `<div class="tt-info-row"><dt>${escapeHtml(label)}</dt><dd>${name ? escapeHtml(name) : `<span class="text-body-secondary fw-normal">${escapeHtml(t('pages.tickets.unassigned'))}</span>`}</dd></div>`;
  const roleRows = [
    roleRow(t('ui.ticketDetailWidgets.roleCommander'), panel.incidentCommanderName),
    roleRow(t('ui.ticketDetailWidgets.roleCommsLead'), panel.commsLeadName),
    roleRow(t('ui.ticketDetailWidgets.roleScribe'), panel.scribeName),
  ].join('');

  const problemRows = problems.length ? problems.map((p) => `<div class="d-flex flex-wrap align-items-center gap-2 py-1 border-bottom" data-major-problem="${escapeHtml(p.id)}">
      <a class="tt-ticket-number" href="#/problems/${encodeURIComponent(p.id)}">${escapeHtml(p.reference)}</a>
      <a class="small fw-semibold" href="#/problems/${encodeURIComponent(p.id)}">${escapeHtml(p.title)}</a>
      ${renderDecoration(problemStatusBadge(p))}
      ${p.isKnownError ? renderChip({ contentHtml: escapeHtml(t('domain.problem.status.known_error')) }) : ''}
    </div>`).join('') : `<span class="small text-body-secondary">${escapeHtml(t('ui.ticketDetailWidgets.noLinkedProblems'))}</span>`;

  const changeRows = changes.length ? changes.map((c) => `<div class="py-1 border-bottom" data-major-change="${escapeHtml(c.id)}">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <a class="tt-ticket-number" href="#/changes/${encodeURIComponent(c.id)}">${escapeHtml(c.reference)}</a>
        <a class="small fw-semibold" href="#/changes/${encodeURIComponent(c.id)}">${escapeHtml(c.title)}</a>
        ${renderDecoration(changeStatusBadge(c))}
        ${(c.freezeConflicts || []).length ? badge(t('ui.ticketDetailWidgets.freezeConflict', { name: (c.freezeConflicts || [])[0].name || t('ui.ticketDetailWidgets.freezeWindowFallback') }), 'danger', 'bi-snow') : ''}
      </div>
      <div class="small text-body-secondary">${escapeHtml(metaLabel('changeTypes', c.type, c.type || ''))} - ${escapeHtml(metaLabel('changeRisks', c.risk, c.risk || ''))}${c.plannedStart ? ` - ${escapeHtml(formatDateTime(c.plannedStart, store.timezone()))} - ${escapeHtml(formatDateTime(c.plannedEnd, store.timezone()))}` : ''}</div>
    </div>`).join('') : `<span class="small text-body-secondary">${escapeHtml(t('ui.ticketDetailWidgets.noRelatedChanges'))}</span>`;

  const freezeHtml = freezes.length ? `<div class="d-flex flex-wrap gap-2">${freezes.map((w) => badge(`${w.name || t('ui.ticketDetailWidgets.freezeFallback')} - ${formatDateTime(w.start, store.timezone())} - ${formatDateTime(w.end, store.timezone())}`, 'danger', 'bi-snow')).join('')}</div>` : `<span class="small text-body-secondary">${escapeHtml(t('ui.ticketDetailWidgets.noActiveFreezes'))}</span>`;

  const ciRows = cis.length ? `<div class="d-flex flex-wrap gap-2">${cis.map((a) => renderLinkChip({ href: `#/configuration?view=${encodeURIComponent(a.id)}`, label: `${a.ciNumber} - ${a.name}` })).join('')}</div>` : `<span class="small text-body-secondary">${escapeHtml(t('ui.ticketDetailWidgets.noLinkedCis'))}</span>`;

  const childRows = children.length ? children.map((child) => `<div class="d-flex flex-wrap align-items-center gap-2 py-1 border-bottom" data-major-child="${escapeHtml(child.id)}">
      <a class="tt-ticket-number" href="#/tickets/${encodeURIComponent(child.id)}">${escapeHtml(child.number || child.reference)}</a>
      <a class="small fw-semibold" href="#/tickets/${encodeURIComponent(child.id)}">${escapeHtml(child.title)}</a>
      ${renderDecoration(incidentStatusBadge(child))}
      ${canManageMajor ? `<button type="button" class="btn btn-sm btn-outline-danger ms-auto" data-action="unlink-major-child" data-child-id="${escapeHtml(child.id)}" aria-label="${escapeHtml(t('ui.ticketDetailWidgets.unlinkChildAria', { reference: child.number || child.reference || '' }))}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>` : ''}
    </div>`).join('') : `<span class="small text-body-secondary">${escapeHtml(t('ui.ticketDetailWidgets.noChildIncidents'))}</span>`;

  const linkComposer = canManageMajor ? `<div class="d-flex flex-wrap gap-2 align-items-end mt-2" data-major-child-link>
      <div class="flex-grow-1 tt-min-w-220" ><label class="form-label small mb-1" for="major-child-select">${escapeHtml(t('ui.ticketDetailWidgets.linkChildLabel'))}</label>
        <select class="form-select form-select-sm" id="major-child-select"${availableChildren.length ? '' : ' disabled'}><option value="">${escapeHtml(t('ui.ticketDetailWidgets.selectIncidentPlaceholder'))}</option>${availableChildren.map((c) => `<option value="${escapeHtml(c.id)}">${escapeHtml(c.reference || c.id)} - ${escapeHtml(c.title)}</option>`).join('')}</select></div>
      <button type="button" class="btn btn-outline-secondary btn-sm" data-action="link-major-child"${availableChildren.length ? '' : ' disabled'}><i class="bi bi-link-45deg me-1" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.linkIncident'))}</button>
    </div>` : '';

  const staffLinks = panel.majorIncident && (canManageMajor || hasCapability('app:tiny_tickets:tickets.update') || hasCapability('app:tiny_tickets:tickets.viewAll'))
    ? `<div class="row g-3 mt-1" data-major-links>
        <div class="col-lg-6"><div class="small fw-semibold text-body-secondary mb-1">${escapeHtml(t('ui.ticketDetailWidgets.problemsKnownErrors'))}</div>${problemRows}</div>
        <div class="col-lg-6"><div class="small fw-semibold text-body-secondary mb-1">${escapeHtml(t('ui.ticketDetailWidgets.relatedChanges'))}</div>${changeRows}</div>
        <div class="col-lg-6"><div class="small fw-semibold text-body-secondary mb-1">${escapeHtml(t('ui.ticketDetailWidgets.freezeContext'))}</div>${freezeHtml}</div>
        <div class="col-lg-6"><div class="small fw-semibold text-body-secondary mb-1">${escapeHtml(t('pages.problemDetail.affectedCis'))}</div>${ciRows}</div>
        <div class="col-12"><div class="small fw-semibold text-body-secondary mb-1">${escapeHtml(t('ui.ticketDetailWidgets.childIncidents'))}</div>${childRows}${linkComposer}</div>
        ${panel.pir ? `<div class="col-12"><div class="small fw-semibold text-body-secondary mb-1">${escapeHtml(t('ui.ticketDetailWidgets.outcomePir'))}</div><div data-major-pir><a href="#/improvement" class="text-decoration-none">${renderDecoration(improvementPirStatusBadge(panel.pir.status || 'draft'))} <span class="small">${escapeHtml(panel.pir.title || t('ui.ticketDetailWidgets.pirFallbackTitle'))}</span></a></div></div>` : ''}
      </div>`
    : '';

  return `<section class="tt-card mb-4" data-major-incident-panel data-major-declared="true" data-major-status="${escapeHtml(panel.majorStatus || 'declared')}">
    ${renderCardHead({ titleHtml: `<i class="bi bi-exclamation-octagon-fill text-danger me-1" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.majorCommandTitle'))}`, subtitleHtml: escapeHtml(t('ui.ticketDetailWidgets.majorCommandSubtitle', { reference: panel.reference || '' })), actionsHtml: `<div class="d-flex flex-wrap align-items-center gap-2">
        ${renderDecoration(majorStatusBadge(panel))}
        ${canPostUpdate ? `<button type="button" class="btn btn-primary btn-sm" data-action="post-major-update"><i class="bi bi-megaphone me-1" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.postUpdate'))}</button>` : ''}
        ${canManageMajor ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-action="edit-major"><i class="bi bi-pencil me-1" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.editCommand'))}</button>` : ''}
        ${canManageMajor ? `<button type="button" class="btn btn-outline-danger btn-sm" data-action="undeclare-major"><i class="bi bi-x-octagon me-1" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.undeclare'))}</button>` : ''}
      </div>` })}
    <div class="tt-card-body pt-1">
      ${panel.stakeholderSummary ? renderAlert({ tone: "warning", icon: null, className: "mb-3", dataAttrs: { "data-major-summary": "" }, contentHtml: `<strong>${escapeHtml(t('ui.ticketDetailWidgets.stakeholderSummary'))}</strong> ${escapeHtml(panel.stakeholderSummary)}` }) : ''}
      <div class="row g-3 mb-3">
        <div class="col-lg-5"><dl class="tt-info-list mb-0">
          ${roleRows}
          <div class="tt-info-row"><dt>${escapeHtml(t('ui.ticketDetailWidgets.declared'))}</dt><dd>${panel.majorIncidentDeclaredAt ? `${escapeHtml(formatDateTime(panel.majorIncidentDeclaredAt, store.timezone()))}${panel.majorIncidentDeclaredByName ? ` - ${escapeHtml(panel.majorIncidentDeclaredByName)}` : ''}` : '-'}</dd></div>
          <div class="tt-info-row"><dt>${escapeHtml(t('ui.ticketDetailWidgets.nextUpdateDue'))}</dt><dd>${panel.nextUpdateDueAt ? `${escapeHtml(formatDateTime(panel.nextUpdateDueAt, store.timezone()))} ${nextDueOverdue ? badge(t('ui.ticketDetailWidgets.overdue'), 'danger', 'bi-alarm') : ''}` : `<span class="text-body-secondary fw-normal">${escapeHtml(t('ui.ticketDetailWidgets.notScheduled'))}</span>`}</dd></div>
        </dl></div>
        <div class="col-lg-7">
          <div class="small fw-semibold text-body-secondary mb-1">${escapeHtml(t('ui.ticketDetailWidgets.statusUpdates'))} ${renderChip({ contentHtml: `${escapeHtml(String(updates.length))}` })}</div>
          <div data-major-update-feed>${updates.length ? updates.map(majorUpdateHtml).join('') : `<div class="small text-body-secondary">${escapeHtml(t('ui.ticketDetailWidgets.noMajorUpdates'))}</div>`}</div>
        </div>
      </div>
      ${staffLinks}
    </div>
  </section>`;
}

export function detailHtml(vm) {
  const canSeeInternal = canOperation('incident', 'comment_internal', vm);
  const canComment = canOperation('incident', 'comment', vm);
  const requesterNotify = Boolean(vm.requester && vm.requester.notifyRequester);
  const tz = store.timezone();
  const sla = vm.sla;

  const timelineComposer = canComment
    ? `<div class="tt-comment-composer">
         <span><i class="bi bi-chat-left-text me-1" aria-hidden="true"></i>${escapeHtml(t(canSeeInternal
           ? 'ui.ticketDetailWidgets.commentComposerInternal'
           : 'ui.ticketDetailWidgets.commentComposerPublic'))}</span>
         <button type="button" class="btn btn-primary btn-sm" data-action="comment"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t(canSeeInternal ? 'ui.ticketDetailWidgets.addUpdate' : 'ui.ticketDetailWidgets.reply'))}</button>
       </div>`
    : renderAlert({ tone: "secondary", icon: "bi-slash-circle", className: "mb-3", contentHtml: escapeHtml(t('ui.ticketDetailWidgets.cancelledCommentNote')) });

  const resolution = resolutionHtml(vm);
  const clarificationRows = [
    [t('pages.problemDetail.category'), escapeHtml(metaLabel('categories', vm.category, vm.category || ''))],
    [t('ui.ticketDetailWidgets.subcategory'), escapeHtml(vm.subcategory ? metaSubcategoryLabel(vm.category, vm.subcategory, vm.subcategory) : '-')],
    [t('ui.ticketDetailWidgets.channel'), escapeHtml(metaLabel('channels', vm.channel, vm.channel || ''))],
    [t('pages.changes.impact'), escapeHtml(metaLabel('impacts', vm.impact, vm.impact || ''))],
    [t('ui.ticketDetailWidgets.urgency'), escapeHtml(metaLabel('urgencies', vm.urgency, vm.urgency || ''))],
    [t('pages.tickets.priority'), priorityBadge(vm)],
    [t('domain.majorIncident'), vm.isMajor ? `<span class="text-danger fw-semibold">${escapeHtml(t('ui.ticketDetailWidgets.yes'))}</span>` : escapeHtml(t('ui.ticketDetailWidgets.no'))],
  ];

  const auditRows = [
    [t('ui.ticketDetailWidgets.created'), escapeHtml(vm.createdLabel)],
    [t('ui.ticketDetailWidgets.lastUpdated'), escapeHtml(vm.updatedFull)],
    [t('domain.incident.status.resolved'), escapeHtml(vm.resolvedLabel)],
    [t('domain.incident.status.closed'), escapeHtml(vm.closedLabel)],
    [t('ui.ticketDetailWidgets.resolutionCode'), escapeHtml(vm.resolutionCode ? metaLabel('resolutionCodes', vm.resolutionCode, vm.resolutionCode) : '-')],
    [t('ui.ticketDetailWidgets.version'), `v${escapeHtml(String(vm.version))}`],
    [t('ui.ticketDetailWidgets.incidentId'), `<span class="tt-mono small">${escapeHtml(vm.id)}</span>`],
  ];

  return `
    <div class="tt-breadcrumb"><a href="#/tickets"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(t('nav.incidents'))}</a><span aria-hidden="true">/</span><span class="tt-mono">${escapeHtml(vm.number)}</span></div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card mb-4" aria-labelledby="summary-title">
          <div class="tt-card-body">
            <div class="tt-detail-badges mb-3">
              ${statusBadge(vm)}
              ${priorityBadge(vm)}
              ${vm.isMajor ? majorBadge() : ''}
              ${sla ? badge(sla.badgeLabel, sla.tone, sla.badgeIcon) : ''}
              ${vm.archived ? badge(t('ui.projectWidgets.archivedReadOnly'), 'secondary', 'bi-archive') : ''}
              ${!vm.requester.notifyRequester ? badge(t('ui.ticketDetailWidgets.requesterEmailsOff'), 'secondary', 'bi-envelope-slash') : ''}
            </div>
            <div class="tt-detail-meta">
              <span><i class="bi bi-hash" aria-hidden="true"></i><span class="tt-mono">${escapeHtml(vm.number)}</span></span>
              <span><i class="bi bi-person" aria-hidden="true"></i>${contactButton(vm.requesterUserId, vm.requesterName)}</span>
              <span><i class="bi bi-clock" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.createdOn', { date: vm.createdLabel || '' }))}</span>
              <span><i class="bi bi-arrow-repeat" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.updatedOn', { date: vm.updatedFull || '' }))}</span>
            </div>
            <hr class="my-3 tt-hr-soft">
            <h2 class="tt-card-title mb-2" id="summary-title"><i class="bi bi-card-text" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.description'))}</h2>
            <div class="tt-prose">${escapeHtml(vm.description || '')}</div>
            ${resolution}
          </div>
        </section>

        <div data-major-incident-host></div>
        <div data-knowledge-panel></div>

        <section class="tt-card" aria-labelledby="timeline-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-clock-history" aria-hidden="true"></i>${escapeHtml(t('pages.problemDetail.timeline'))}`, subtitleHtml: escapeHtml(t('ui.ticketDetailWidgets.timelineSubtitle')), headingId: "timeline-title" })}
          <div class="tt-card-body pt-2">
            ${timelineComposer}
            ${timelineHtml(vm.timeline)}
          </div>
        </section>
      </div>

      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="people-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-people" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.people'))}`, headingId: "people-title" })}
          <div class="tt-card-body pt-1">
            <div class="tt-person mb-3">
              ${avatar(vm.requesterName, 'accent', 'lg')}
              <div class="min-w-0">
                <div class="tt-person-name">${contactButton(vm.requesterUserId, vm.requesterName)}</div>
                <div class="tt-person-sub">${escapeHtml(vm.requesterEmail)}</div>
                ${vm.requesterJobTitle ? `<div class="tt-person-sub">${escapeHtml(vm.requesterJobTitle)}</div>` : ''}
                ${vm.requesterPhone ? `<div class="tt-person-sub"><i class="bi bi-telephone me-1" aria-hidden="true"></i>${escapeHtml(vm.requesterPhone)}</div>` : ''}
                ${vm.requesterLocation ? `<div class="tt-person-sub"><i class="bi bi-geo-alt me-1" aria-hidden="true"></i>${escapeHtml(vm.requesterLocation)}</div>` : ''}
                <div class="mt-1">${badge(requesterNotify ? t('ui.ticketDetailWidgets.updateEmailsOn') : t('ui.ticketDetailWidgets.updateEmailsOff'), requesterNotify ? 'success' : 'secondary', requesterNotify ? 'bi-envelope-check' : 'bi-envelope-slash')}</div>
              </div>
            </div>
            <div class="mb-3">
              <div class="small text-body-secondary mb-1">${escapeHtml(t('pages.tickets.assignee'))}</div>
              ${vm.assigneeId
                ? `<div class="tt-person">${avatar(vm.assigneeName || '?', 'accent')}<div class="min-w-0"><div class="tt-person-name">${contactButton(vm.assigneeId, vm.assigneeName || t('pages.problemDetail.unknown'))}</div>${vm.assigneeEmail ? `<div class="tt-person-sub">${escapeHtml(vm.assigneeEmail)}</div>` : ''}</div></div>`
                : `<div class="text-body-secondary small"><i class="bi bi-person-dash me-1" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.unassignedWaiting'))}</div>`}
            </div>
            <div class="tt-info-list">
              <div class="tt-info-row">
                <dt>${escapeHtml(t('pages.tickets.supportGroup'))}</dt>
                <dd>${vm.groupId ? escapeHtml(vm.groupLabel) : `<span class="text-body-secondary fw-normal">${escapeHtml(t('pages.tickets.unrouted'))}</span>`}</dd>
              </div>
              <div class="tt-info-row">
                <dt>${escapeHtml(t('ui.ticketDetailWidgets.emailPreference'))}</dt>
                <dd class="fw-normal small text-body-secondary">${escapeHtml(vm.requester.emailPreferenceUpdatedAt ? formatDateTime(vm.requester.emailPreferenceUpdatedAt, tz, { dateOnly: true }) : '-')}${vm.requester.emailPreferenceSource ? ` - ${escapeHtml(vm.requester.emailPreferenceSource.replace(/_/g, ' '))}` : ''}</dd>
              </div>
            </div>
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="classification-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-tags" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.classification'))}`, headingId: "classification-title" })}
          <div class="tt-card-body pt-1">
            <dl class="tt-info-list mb-0">
              ${clarificationRows.map(([label, value]) => `<div class="tt-info-row"><dt>${escapeHtml(label)}</dt><dd>${value}</dd></div>`).join('')}
            </dl>
          </div>
        </section>

        ${assetLinksHtml(vm)}

        ${customerHtml(vm)}

        ${slaCardHtml(vm)}

        ${improvementHtml(vm)}

        <section class="tt-card" aria-labelledby="audit-title">
          ${renderCardHead({ titleHtml: `<i class="bi bi-fingerprint" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.auditDetails'))}`, headingId: "audit-title" })}
          <div class="tt-card-body pt-1">
            <dl class="tt-info-list mb-0">
              ${auditRows.map(([label, value]) => `<div class="tt-info-row"><dt>${escapeHtml(label)}</dt><dd>${value}</dd></div>`).join('')}
            </dl>
          </div>
        </section>
      </div>
    </div>`;
}

function customerLabel(key, id) {
  if (!id) return '';
  const options = store.state.meta?.[key];
  if (Array.isArray(options)) {
    const found = options.find((item) => String(item.id) === String(id));
    if (found) return found.label || found.name || id;
  }
  return id;
}

function customerHtml(vm) {
  const rows = [];
  if (vm.customerOrganisationId) rows.push([t('ui.ticketDetailWidgets.customerOrganisation'), escapeHtml(customerLabel('customerOrganisations', vm.customerOrganisationId))]);
  if (vm.customerContactId) rows.push([t('ui.ticketDetailWidgets.customerContact'), escapeHtml(customerLabel('customerContacts', vm.customerContactId))]);
  if (vm.siteId) rows.push([t('ui.ticketDetailWidgets.customerSite'), escapeHtml(customerLabel('customerSites', vm.siteId))]);
  if (vm.contractId) rows.push([t('ui.ticketDetailWidgets.customerContract'), escapeHtml(customerLabel('contracts', vm.contractId))]);
  if (!rows.length) return '';
  return `<section class="tt-card mb-4" aria-labelledby="customer-title">${renderCardHead({ titleHtml: `<i class="bi bi-buildings" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.customerContractTitle'))}`, subtitleHtml: escapeHtml(t(vm.contractId ? 'ui.ticketDetailWidgets.customerContractSubtitleWithContract' : 'ui.ticketDetailWidgets.customerContractSubtitle')), headingId: "customer-title" })}<div class="tt-card-body pt-1"><dl class="tt-info-list mb-0">${rows.map(([label, value]) => `<div class="tt-info-row"><dt>${escapeHtml(label)}</dt><dd>${value}</dd></div>`).join('')}</dl></div></section>`;
}

function improvementHtml(vm) {
  if (!vm.feedback && !vm.pir) return '';
  const feedback = vm.feedback;
  const score = feedback && feedback.score ? `${feedback.score} / 5` : null;
  const feedbackHtml = feedback
    ? `<div class="tt-info-row"><dt>${escapeHtml(t('ui.ticketDetailWidgets.feedback'))}</dt><dd>${feedback.status === 'submitted'
        ? `${badge(score, feedback.score >= 4 ? 'success' : feedback.score === 3 ? 'warning' : 'danger', 'bi-star-fill')}${feedback.resolved === true ? ` <span class="small text-success">${escapeHtml(t('ui.ticketDetailWidgets.resolvedFirstTime'))}</span>` : feedback.resolved === false ? ` <span class="small text-warning">${escapeHtml(t('ui.ticketDetailWidgets.notFullyResolved'))}</span>` : ''}<div class="small text-body-secondary mt-1">${escapeHtml(feedback.submittedAt ? formatDateTime(feedback.submittedAt, store.timezone()) : '')}</div>${feedback.comment ? `<div class="small mt-1">${escapeHtml(feedback.comment)}</div>` : ''}${feedback.consentContact ? `<div class="small text-success mt-1">${escapeHtml(t('ui.ticketDetailWidgets.consentFollowUp'))}</div>` : ''}`
        : `${badge(feedback.expiresAt && new Date(feedback.expiresAt).getTime() < Date.now() ? t('ui.ticketDetailWidgets.invitationExpired') : t('ui.ticketDetailWidgets.awaitingResponse'), feedback.expiresAt && new Date(feedback.expiresAt).getTime() < Date.now() ? 'secondary' : 'info', 'bi-chat-heart')}<div class="small text-body-secondary mt-1">${escapeHtml(t('ui.ticketDetailWidgets.linkExpires', { date: feedback.expiresAt ? formatDateTime(feedback.expiresAt, store.timezone()) : '-' }))}</div>`}</dd></div>`
    : '';
  const pirHtml = vm.pir
    ? `<div class="tt-info-row"><dt>PIR</dt><dd><a href="#/improvement" class="text-decoration-none">${renderDecoration(improvementPirStatusBadge(vm.pir.status || 'draft'))} <span class="small">${escapeHtml(vm.pir.title || t('ui.ticketDetailWidgets.pirFallbackTitle'))}</span></a></dd></div>`
    : '';
  return `<section class="tt-card mb-4" aria-labelledby="improvement-title">${renderCardHead({ titleHtml: `<i class="bi bi-graph-up-arrow" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.feedbackImprovementTitle'))}`, subtitleHtml: escapeHtml(t('ui.ticketDetailWidgets.feedbackImprovementSubtitle')), headingId: "improvement-title" })}<div class="tt-card-body pt-1"><dl class="tt-info-list mb-0">${feedbackHtml}${pirHtml}${(canOperation('incident', 'update', vm) || vm.resolutionCode) ? `<div class="mt-2"><a class="small" href="#/improvement">${escapeHtml(t('ui.ticketDetailWidgets.openImprovement'))}</a></div>` : ''}</dl></div></section>`;
}

export function headerActions(vm) {
  const parts = [];
  const canUpdate = canOperation('incident', 'update', vm);
  const canComment = canOperation('incident', 'comment', vm);
  const canCommentInternal = canOperation('incident', 'comment_internal', vm);
  const canAssign = canOperation('incident', 'assign', vm);
  if (canUpdate) {
    parts.push(`<button type="button" class="btn btn-primary" data-action="edit"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.editIncident'))}</button>`);
  }
  if (canComment) {
    parts.push(`<button type="button" class="btn btn-outline-secondary" data-action="comment"><i class="bi bi-chat-left-text me-1" aria-hidden="true"></i>${escapeHtml(t(canCommentInternal ? 'ui.ticketDetailWidgets.addUpdate' : 'ui.ticketDetailWidgets.reply'))}</button>`);
  }
  if (canAssign && vm.isOpen && vm.assigneeId !== store.state.user.id) {
    parts.push(`<button type="button" class="btn btn-outline-secondary" data-action="assign-me"><i class="bi bi-person-check me-1" aria-hidden="true"></i>${escapeHtml(t('ui.ticketDetailWidgets.assignToMe'))}</button>`);
  }
  return parts.join('');
}
