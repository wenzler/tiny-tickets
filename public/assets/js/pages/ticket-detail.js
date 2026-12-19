/**
 * Incident detail page: summary, description, resolution, full timeline and
 * side panels for people, classification, SLA clocks and audit details.
 * Edit and comment dialogs use the data-driven ticket_update/comment forms.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { toTicketDetailView } from '../transformers/view-models.js';
import { escapeHtml, badge, avatar, formatDuration, formatDateTime, toast, confirmDialog } from '../core/dom.js';
import { statusBadge, priorityBadge, majorBadge, timelineHtml, emptyState } from '../ui/ticket-widgets.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { contactButton } from '../ui/contacts.js';
import { createAttachmentsPanel } from '../ui/attachments.js';
import { appendWorkflowPanel } from '../ui/workflow-panel.js';

function formatTarget(minutes) {
  const m = Number(minutes) || 0;
  if (m >= 60) {
    const hours = Math.floor(m / 60);
    const mins = m % 60;
    return mins ? `${hours} h ${mins} min` : `${hours} h`;
  }
  return `${m} min`;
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
        detail = `Met with ${formatDuration(Math.abs(sla.responseRemainingMs))} to spare`;
      } else if (sla.responseState === 'breached') {
        percent = 0;
        tone = 'danger';
        detail = `Missed by ${formatDuration(Math.abs(sla.responseRemainingMs))}`;
      } else {
        percent = clamp((sla.responseRemainingMs / targetMs) * 100, 0, 100);
        detail = sla.responseBreached ? `Missed by ${formatDuration(Math.abs(sla.responseRemainingMs))}` : `${formatDuration(sla.responseRemainingMs)} remaining`;
        tone = sla.responseBreached ? 'danger' : 'info';
      }
    } else {
      stateLabel = sla.resolutionState;
      if (sla.resolutionState === 'cancelled') {
        percent = 0;
        tone = 'secondary';
        detail = 'Not applicable — the incident was cancelled';
      } else if (sla.resolutionState === 'met') {
        percent = 100;
        tone = 'success';
        detail = `Met with ${formatDuration(Math.abs(sla.resolutionRemainingMs))} to spare`;
      } else if (sla.resolutionState === 'breached') {
        percent = 0;
        tone = 'danger';
        detail = `Missed by ${formatDuration(Math.abs(sla.resolutionRemainingMs))}`;
      } else if (sla.paused) {
        percent = clamp((sla.resolutionRemainingMs / targetMs) * 100, 0, 100);
        tone = 'secondary';
        detail = `Clock paused — ${formatDuration(sla.resolutionRemainingMs)} remaining when resumed`;
      } else {
        percent = clamp((sla.resolutionRemainingMs / targetMs) * 100, 0, 100);
        tone = sla.atRisk ? 'warning' : 'info';
        detail = `${formatDuration(sla.resolutionRemainingMs)} remaining`;
      }
    }

    const title = isResponse ? 'Response' : 'Resolution';
    const target = formatTarget(isResponse ? sla.responseTargetMinutes : sla.resolutionTargetMinutes);
    const due = isResponse ? sla.responseDueLabel : sla.resolutionDueLabel;
    const doneAt = isResponse ? sla.firstResponseAt : sla.resolvedAt;
    const doneLabel = doneAt ? formatDateTime(doneAt, store.timezone()) : null;

    return `
      <div class="tt-sla-block">
        <div class="tt-sla-head">
          <strong>${title} <span class="fw-normal text-body-secondary">· target ${escapeHtml(target)}</span></strong>
          <span class="small ${tone === 'danger' ? 'tt-sla-danger' : tone === 'warning' ? 'tt-sla-warning' : tone === 'success' ? 'tt-sla-success' : 'text-body-secondary'}">${escapeHtml(stateLabel === 'pending' ? 'Running' : stateLabel === 'met' ? 'Met' : stateLabel === 'breached' ? 'Breached' : 'Cancelled')}</span>
        </div>
        <div class="tt-sla-progress" role="progressbar" aria-label="${title} service level remaining" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${Math.round(percent)}">
          <div class="progress-bar bg-${tone}" style="width: ${percent.toFixed(1)}%"></div>
        </div>
        <div class="tt-sla-note d-flex flex-wrap justify-content-between gap-1">
          <span>${escapeHtml(detail)}</span>
          <span>${doneLabel ? 'Completed ' + escapeHtml(doneLabel) : 'Due ' + escapeHtml(due)}</span>
        </div>
      </div>`;
  };

  const pausedNote = sla.paused && sla.pausedAt
    ? `<div class="alert alert-warning small mt-3 mb-0 py-2" role="note"><i class="bi bi-pause-circle me-1" aria-hidden="true"></i>Resolution clock paused at ${escapeHtml(formatDateTime(sla.pausedAt, store.timezone()))} · ${escapeHtml(formatDuration(sla.pausedMs))} paused so far.</div>`
    : '';
  const sourceLabels = { contract: 'Contract entitlement', service_ci_matrix: 'Service / CI SLA matrix', priority_sla: 'Priority SLA', service_request_policy: 'Service request policy', change_policy: 'Change policy' };
  const basisLabel = `${sourceLabels[sla.policySource] || sla.policySource || 'Priority SLA'} · Calendar: ${sla.calendarName || '24/7 fallback'} (${sla.calendarTimezone || 'UTC'})`;
  const history = Array.isArray(sla.pauseHistory) ? sla.pauseHistory : [];
  const historyHtml = history.length
    ? `<div class="small text-body-secondary mt-2" data-sla-pause-history><strong>Pause history:</strong> ${history.map((entry) => `${escapeHtml(String(entry.status || '').replace(/_/g, ' '))} at ${escapeHtml(formatDateTime(entry.pausedAt, store.timezone()))}${entry.resumedAt ? ' → ' + escapeHtml(formatDateTime(entry.resumedAt, store.timezone())) + ' (' + escapeHtml(formatDuration(entry.durationMs || 0)) + ')' : ' (ongoing)'}`).join(' · ')}</div>`
    : '';

  return `
    <section class="tt-card mb-4" aria-labelledby="sla-title">
      <div class="tt-card-head">
        <div>
          <h2 class="tt-card-title" id="sla-title"><i class="bi bi-hourglass-split" aria-hidden="true"></i>Service levels</h2>
          <p class="tt-card-subtitle">${escapeHtml(vm.priorityLabel)} policy, snapshotted when the incident was created.</p>
          <div class="small text-body-secondary mt-1" data-sla-basis>${escapeHtml(basisLabel)}</div>
        </div>
        ${badge(sla.badgeLabel, sla.tone, sla.badgeIcon)}
      </div>
      <div class="tt-card-body pt-1">
        ${buildBlock('response')}
        ${buildBlock('resolution')}
        ${pausedNote}
        ${historyHtml}
        <div class="tt-sla-note mt-3">
          ${sla.resolutionState === 'met'
            ? 'Resolved incidents are measured against the resolution due date. Reopening extends the due date by the time spent Resolved or Closed.'
            : sla.paused
              ? 'On hold pauses only the resolution clock. The paused duration is added back when work resumes.'
              : 'Bars show the share of the SLA window still remaining. The first public agent reply stops the response clock.'}
        </div>
      </div>
    </section>`;
}

function resolutionHtml(vm) {
  if (!vm.resolutionCode && !vm.resolutionNotes) return '';
  const canSeeInternal = store.can('app:tiny_tickets:tickets.commentInternal');
  const notes = vm.resolutionNotes
    ? `<div class="tt-prose">${escapeHtml(vm.resolutionNotes)}</div>`
    : `<p class="small text-body-secondary mb-0">This incident was marked as resolved. If the issue returns, add a public reply and it will be reopened automatically.</p>`;
  return `
    <div class="mt-4 pt-4 border-top" style="border-color: var(--tt-border) !important;">
      <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
        <h2 class="tt-card-title mb-0"><i class="bi bi-patch-check" aria-hidden="true"></i>Resolution</h2>
        ${vm.resolutionCodeLabel ? `<span class="tt-chip"><i class="bi bi-check2" aria-hidden="true"></i>${escapeHtml(vm.resolutionCodeLabel)}</span>` : ''}
        ${vm.resolvedAt ? `<span class="tt-chip"><i class="bi bi-calendar-check" aria-hidden="true"></i>Resolved ${escapeHtml(vm.resolvedLabel)}</span>` : ''}
      </div>
      ${notes}
      ${canSeeInternal && vm.resolutionNotes ? '<div class="small text-body-secondary mt-2"><i class="bi bi-lock me-1" aria-hidden="true"></i>Internal record — resolution notes are never included in requester emails.</div>' : ''}
    </div>`;
}

function assetLinksHtml(vm) {
  const assets = Array.isArray(vm.assets) ? vm.assets : [];
  const canViewAssets = store.can('app:tiny_tickets:assets.view');
  const empty = canViewAssets
    ? emptyState('bi-hdd-stack', 'No CIs linked', 'Use Edit incident to relate affected services, software or servers.')
    : emptyState('bi-hdd-stack', 'No CIs linked', 'No configuration items are currently related to this incident.');

  return `
    <section class="tt-card mb-4" aria-labelledby="cis-title">
      <div class="tt-card-head">
        <div>
          <h2 class="tt-card-title" id="cis-title"><i class="bi bi-hdd-stack" aria-hidden="true"></i>Configuration items</h2>
          <p class="tt-card-subtitle">Services, software or servers affected by this incident.</p>
        </div>
        ${assets.length ? `<span class="tt-chip"><i class="bi bi-link-45deg" aria-hidden="true"></i>${escapeHtml(String(assets.length))} linked</span>` : ''}
      </div>
      <div class="tt-card-body pt-1">
        ${assets.length ? `<div class="tt-list-tight">${assets.map((asset) => {
          const inner = `
            <span class="tt-asset-linked-icon"><i class="bi ${escapeHtml(asset.typeIcon || 'bi-hdd-stack')}" aria-hidden="true"></i></span>
            <span class="tt-asset-linked-main">
              <span class="tt-asset-linked-name d-block">${escapeHtml(asset.name)}</span>
              <span class="tt-cell-sub mt-1"><span class="tt-mono">${escapeHtml(asset.ciNumber)}</span> · ${escapeHtml(asset.typeLabel)}${asset.isDecommissioned ? ' · decommissioned' : ''}</span>
              <span class="tt-asset-linked-meta">
                ${badge(asset.lifecycleLabel, asset.lifecycleColor, asset.lifecycleIcon)}
                ${badge(asset.criticalityLabel, asset.criticalityColor, asset.criticalityIcon)}
              </span>
            </span>
            ${canViewAssets ? '<i class="bi bi-chevron-right text-body-secondary mt-2" aria-hidden="true"></i>' : ''}`;
          const classes = `tt-asset-linked${asset.isDecommissioned ? ' is-decommissioned' : ''}`;
          return canViewAssets
            ? `<a class="${classes}" href="#/configuration?view=${encodeURIComponent(asset.id)}" title="View configuration item">${inner}</a>`
            : `<div class="${classes}">${inner}</div>`;
        }).join('')}</div>` : empty}
        ${assets.some((asset) => asset.isDecommissioned) ? '<div class="tt-sla-note mt-2"><i class="bi bi-archive me-1" aria-hidden="true"></i>Decommissioned CIs stay linked for history but cannot be selected for new incidents.</div>' : ''}
      </div>
    </section>`;
}

const MAJOR_STATUS_TONES = { declared: 'danger', monitoring: 'warning', resolving: 'info', resolved: 'success' };
const MAJOR_STATUS_LABELS = { declared: 'Declared', monitoring: 'Monitoring', resolving: 'Resolving', resolved: 'Resolved' };
const MAJOR_VISIBILITY_TONES = { public: 'info', stakeholder: 'primary', internal: 'secondary' };
const MAJOR_VISIBILITY_LABELS = { public: 'Public', stakeholder: 'Stakeholder', internal: 'Internal only' };

function majorStatusBadge(panel) {
  const status = panel.majorStatus || 'declared';
  return badge(panel.majorStatusLabel || MAJOR_STATUS_LABELS[status] || status, MAJOR_STATUS_TONES[status] || 'danger', 'bi-exclamation-octagon-fill');
}

function majorUpdateHtml(update) {
  const visibility = update.visibility || 'public';
  const tone = MAJOR_VISIBILITY_TONES[visibility] || 'secondary';
  const visibilityLabel = update.visibilityLabel || MAJOR_VISIBILITY_LABELS[visibility] || visibility;
  const icon = visibility === 'internal' ? 'bi-lock' : (visibility === 'stakeholder' ? 'bi-people' : 'bi-broadcast');
  return `<article class="border-bottom py-3" data-major-update="${escapeHtml(update.id)}" data-update-visibility="${escapeHtml(visibility)}">
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-1">
      <div class="d-flex flex-wrap align-items-center gap-2">
        ${badge(visibilityLabel, tone, icon)}
        ${update.channelLabel ? `<span class="tt-chip"><i class="bi bi-send me-1" aria-hidden="true"></i>${escapeHtml(update.channelLabel)}</span>` : ''}
        <strong class="small">${escapeHtml(update.title || 'Major incident update')}</strong>
      </div>
      <span class="small text-body-secondary">${escapeHtml(update.authorName || 'Unknown')} · ${escapeHtml(formatDateTime(update.createdAt, store.timezone()))}</span>
    </div>
    <div class="small" style="white-space:pre-wrap">${escapeHtml(update.body || '')}</div>
    ${update.nextUpdateDueAt ? `<div class="small text-body-secondary mt-1"><i class="bi bi-clock me-1" aria-hidden="true"></i>Next update due ${escapeHtml(formatDateTime(update.nextUpdateDueAt, store.timezone()))}</div>` : ''}
  </article>`;
}

function majorIncidentPanelHtml(panel) {
  if (!panel) return '';
  const perms = panel.permissions || {};
  if (!panel.majorIncident) {
    if (!perms.canManage) return '';
    return `<section class="tt-card mb-4" data-major-incident-panel data-major-declared="false">
      <div class="tt-card-head">
        <div>
          <h2 class="tt-card-title"><i class="bi bi-exclamation-octagon me-1" aria-hidden="true"></i>Major incident command</h2>
          <p class="tt-card-subtitle">Declare this incident as major to assign a commander, communications lead and scribe, and post structured updates.</p>
        </div>
        <button type="button" class="btn btn-danger btn-sm" data-action="declare-major"><i class="bi bi-exclamation-octagon-fill me-1" aria-hidden="true"></i>Declare major incident</button>
      </div>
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

  const roleRow = (label, name) => `<div class="tt-info-row"><dt>${escapeHtml(label)}</dt><dd>${name ? escapeHtml(name) : '<span class="text-body-secondary fw-normal">Unassigned</span>'}</dd></div>`;
  const roleRows = [
    roleRow('Incident commander', panel.incidentCommanderName),
    roleRow('Communications lead', panel.commsLeadName),
    roleRow('Scribe', panel.scribeName),
  ].join('');

  const problemRows = problems.length ? problems.map((p) => `<div class="d-flex flex-wrap align-items-center gap-2 py-1 border-bottom" data-major-problem="${escapeHtml(p.id)}">
      <a class="tt-ticket-number" href="#/problems/${encodeURIComponent(p.id)}">${escapeHtml(p.reference)}</a>
      <a class="small fw-semibold" href="#/problems/${encodeURIComponent(p.id)}">${escapeHtml(p.title)}</a>
      ${badge(p.statusLabel || p.status || 'open', p.isKnownError ? 'warning' : 'secondary', p.isKnownError ? 'bi-lightbulb' : 'bi-life-preserver')}
      ${p.isKnownError ? '<span class="tt-chip">Known error</span>' : ''}
    </div>`).join('') : '<span class="small text-body-secondary">No linked problems or known errors.</span>';

  const changeRows = changes.length ? changes.map((c) => `<div class="py-1 border-bottom" data-major-change="${escapeHtml(c.id)}">
      <div class="d-flex flex-wrap align-items-center gap-2">
        <a class="tt-ticket-number" href="#/changes/${encodeURIComponent(c.id)}">${escapeHtml(c.reference)}</a>
        <a class="small fw-semibold" href="#/changes/${encodeURIComponent(c.id)}">${escapeHtml(c.title)}</a>
        ${badge(c.statusLabel || c.status || 'draft', 'secondary', 'bi-arrow-left-right')}
        ${(c.freezeConflicts || []).length ? badge(`Freeze conflict: ${(c.freezeConflicts || [])[0].name || 'window'}`, 'danger', 'bi-snow') : ''}
      </div>
      <div class="small text-body-secondary">${escapeHtml(c.typeLabel || c.type || '')} · ${escapeHtml(c.riskLabel || c.risk || '')}${c.plannedStart ? ` · ${escapeHtml(formatDateTime(c.plannedStart, store.timezone()))} – ${escapeHtml(formatDateTime(c.plannedEnd, store.timezone()))}` : ''}</div>
    </div>`).join('') : '<span class="small text-body-secondary">No related changes affecting linked CIs.</span>';

  const freezeHtml = freezes.length ? `<div class="d-flex flex-wrap gap-2">${freezes.map((w) => badge(`${w.name || 'Change freeze'} · ${formatDateTime(w.start, store.timezone())} – ${formatDateTime(w.end, store.timezone())}`, 'danger', 'bi-snow')).join('')}</div>` : '<span class="small text-body-secondary">No active change freezes affecting linked CIs.</span>';

  const ciRows = cis.length ? `<div class="d-flex flex-wrap gap-2">${cis.map((a) => `<a class="tt-chip text-decoration-none" href="#/configuration?view=${encodeURIComponent(a.id)}">${escapeHtml(a.ciNumber)} · ${escapeHtml(a.name)}</a>`).join('')}</div>` : '<span class="small text-body-secondary">No linked CIs.</span>';

  const childRows = children.length ? children.map((child) => `<div class="d-flex flex-wrap align-items-center gap-2 py-1 border-bottom" data-major-child="${escapeHtml(child.id)}">
      <a class="tt-ticket-number" href="#/tickets/${encodeURIComponent(child.id)}">${escapeHtml(child.number || child.reference)}</a>
      <a class="small fw-semibold" href="#/tickets/${encodeURIComponent(child.id)}">${escapeHtml(child.title)}</a>
      ${badge(child.statusLabel || child.status || 'new', 'secondary', 'bi-ticket')}
      ${perms.canManage ? `<button type="button" class="btn btn-sm btn-outline-danger ms-auto" data-action="unlink-major-child" data-child-id="${escapeHtml(child.id)}" aria-label="Unlink ${escapeHtml(child.number || child.reference)}"><i class="bi bi-x-lg" aria-hidden="true"></i></button>` : ''}
    </div>`).join('') : '<span class="small text-body-secondary">No child or duplicate incidents linked.</span>';

  const linkComposer = perms.canManage ? `<div class="d-flex flex-wrap gap-2 align-items-end mt-2" data-major-child-link>
      <div class="flex-grow-1" style="min-width:220px"><label class="form-label small mb-1" for="major-child-select">Link child / duplicate incident</label>
        <select class="form-select form-select-sm" id="major-child-select"${availableChildren.length ? '' : ' disabled'}><option value="">Select incident…</option>${availableChildren.map((c) => `<option value="${escapeHtml(c.id)}">${escapeHtml(c.reference || c.id)} · ${escapeHtml(c.title)}</option>`).join('')}</select></div>
      <button type="button" class="btn btn-outline-secondary btn-sm" data-action="link-major-child"${availableChildren.length ? '' : ' disabled'}><i class="bi bi-link-45deg me-1" aria-hidden="true"></i>Link incident</button>
    </div>` : '';

  const staffLinks = panel.permissions && (panel.permissions.canManage || store.can('app:tiny_tickets:tickets.update') || store.can('app:tiny_tickets:tickets.viewAll'))
    ? `<div class="row g-3 mt-1" data-major-links>
        <div class="col-lg-6"><div class="small fw-semibold text-body-secondary mb-1">Problems &amp; known errors</div>${problemRows}</div>
        <div class="col-lg-6"><div class="small fw-semibold text-body-secondary mb-1">Related changes</div>${changeRows}</div>
        <div class="col-lg-6"><div class="small fw-semibold text-body-secondary mb-1">Change freeze context</div>${freezeHtml}</div>
        <div class="col-lg-6"><div class="small fw-semibold text-body-secondary mb-1">Affected CIs</div>${ciRows}</div>
        <div class="col-12"><div class="small fw-semibold text-body-secondary mb-1">Child / duplicate incidents</div>${childRows}${linkComposer}</div>
        ${panel.pir ? `<div class="col-12"><div class="small fw-semibold text-body-secondary mb-1">Outcome &amp; post-incident review</div><div data-major-pir><a href="#/improvement" class="text-decoration-none">${badge(panel.pir.status || 'draft', panel.pir.status === 'published' ? 'success' : 'info', 'bi-journal-text')} <span class="small">${escapeHtml(panel.pir.title || 'Post-incident review')}</span></a></div></div>` : ''}
      </div>`
    : '';

  return `<section class="tt-card mb-4" data-major-incident-panel data-major-declared="true" data-major-status="${escapeHtml(panel.majorStatus || 'declared')}">
    <div class="tt-card-head">
      <div>
        <h2 class="tt-card-title"><i class="bi bi-exclamation-octagon-fill text-danger me-1" aria-hidden="true"></i>Major incident command</h2>
        <p class="tt-card-subtitle">Structured command roles and stakeholder updates for ${escapeHtml(panel.reference || '')}.</p>
      </div>
      <div class="d-flex flex-wrap align-items-center gap-2">
        ${majorStatusBadge(panel)}
        ${perms.canPostUpdate ? '<button type="button" class="btn btn-primary btn-sm" data-action="post-major-update"><i class="bi bi-megaphone me-1" aria-hidden="true"></i>Post update</button>' : ''}
        ${perms.canManage ? '<button type="button" class="btn btn-outline-secondary btn-sm" data-action="edit-major"><i class="bi bi-pencil me-1" aria-hidden="true"></i>Edit command</button>' : ''}
        ${perms.canManage ? '<button type="button" class="btn btn-outline-danger btn-sm" data-action="undeclare-major"><i class="bi bi-x-octagon me-1" aria-hidden="true"></i>Undeclare</button>' : ''}
      </div>
    </div>
    <div class="tt-card-body pt-1">
      ${panel.stakeholderSummary ? `<div class="alert alert-warning small mb-3" role="note" data-major-summary><strong>Stakeholder summary:</strong> ${escapeHtml(panel.stakeholderSummary)}</div>` : ''}
      <div class="row g-3 mb-3">
        <div class="col-lg-5"><dl class="tt-info-list mb-0">
          ${roleRows}
          <div class="tt-info-row"><dt>Declared</dt><dd>${panel.majorIncidentDeclaredAt ? `${escapeHtml(formatDateTime(panel.majorIncidentDeclaredAt, store.timezone()))}${panel.majorIncidentDeclaredByName ? ` · ${escapeHtml(panel.majorIncidentDeclaredByName)}` : ''}` : '—'}</dd></div>
          <div class="tt-info-row"><dt>Next update due</dt><dd>${panel.nextUpdateDueAt ? `${escapeHtml(formatDateTime(panel.nextUpdateDueAt, store.timezone()))} ${nextDueOverdue ? badge('Overdue', 'danger', 'bi-alarm') : ''}` : '<span class="text-body-secondary fw-normal">Not scheduled</span>'}</dd></div>
        </dl></div>
        <div class="col-lg-7">
          <div class="small fw-semibold text-body-secondary mb-1">Status updates <span class="tt-chip">${escapeHtml(String(updates.length))}</span></div>
          <div data-major-update-feed>${updates.length ? updates.map(majorUpdateHtml).join('') : '<div class="small text-body-secondary">No major incident updates posted yet.</div>'}</div>
        </div>
      </div>
      ${staffLinks}
    </div>
  </section>`;
}

function detailHtml(vm) {
  const canSeeInternal = Boolean(vm.permissions && vm.permissions.canCommentInternal);
  const requesterNotify = Boolean(vm.requester && vm.requester.notifyRequester);
  const tz = store.timezone();
  const sla = vm.sla;

  const timelineComposer = vm.permissions && vm.permissions.canComment
    ? `<div class="tt-comment-composer">
         <span><i class="bi bi-chat-left-text me-1" aria-hidden="true"></i>${canSeeInternal
           ? 'Add a public reply (emailed to the requester unless opted out) or an internal note (never emailed).'
           : 'Reply to the service desk. Replying to a resolved or closed incident reopens it automatically.'}</span>
         <button type="button" class="btn btn-primary btn-sm" data-action="comment"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${canSeeInternal ? 'Add update' : 'Reply'}</button>
       </div>`
    : `<div class="alert alert-secondary small mb-3" role="note"><i class="bi bi-slash-circle me-1" aria-hidden="true"></i>This incident is cancelled and can no longer receive comments.</div>`;

  const resolution = resolutionHtml(vm);
  const clarificationRows = [
    ['Category', escapeHtml(vm.categoryLabel)],
    ['Subcategory', escapeHtml(vm.subcategoryLabel || '—')],
    ['Channel', escapeHtml(vm.channelLabel)],
    ['Impact', escapeHtml(vm.impactLabel)],
    ['Urgency', escapeHtml(vm.urgencyLabel)],
    ['Priority', priorityBadge(vm)],
    ['Major incident', vm.isMajor ? '<span class="text-danger fw-semibold">Yes</span>' : 'No'],
  ];

  const auditRows = [
    ['Created', escapeHtml(vm.createdLabel)],
    ['Last updated', escapeHtml(vm.updatedFull)],
    ['Resolved', escapeHtml(vm.resolvedLabel)],
    ['Closed', escapeHtml(vm.closedLabel)],
    ['Resolution code', escapeHtml(vm.resolutionCodeLabel || '—')],
    ['Version', `v${escapeHtml(String(vm.version))}`],
    ['Incident ID', `<span class="tt-mono small">${escapeHtml(vm.id)}</span>`],
  ];

  return `
    <div class="tt-breadcrumb"><a href="#/tickets"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Incidents</a><span aria-hidden="true">/</span><span class="tt-mono">${escapeHtml(vm.number)}</span></div>
    <div class="row g-4">
      <div class="col-xl-8">
        <section class="tt-card mb-4" aria-labelledby="summary-title">
          <div class="tt-card-body">
            <div class="tt-detail-badges mb-3">
              ${statusBadge(vm)}
              ${priorityBadge(vm)}
              ${vm.isMajor ? majorBadge() : ''}
              ${sla ? badge(sla.badgeLabel, sla.tone, sla.badgeIcon) : ''}
              ${vm.archived ? badge('Archived · read-only', 'secondary', 'bi-archive') : ''}
              ${!vm.requester.notifyRequester ? badge('Requester emails off', 'secondary', 'bi-envelope-slash') : ''}
            </div>
            <div class="tt-detail-meta">
              <span><i class="bi bi-hash" aria-hidden="true"></i><span class="tt-mono">${escapeHtml(vm.number)}</span></span>
              <span><i class="bi bi-person" aria-hidden="true"></i>${contactButton(vm.requesterUserId, vm.requesterName)}</span>
              <span><i class="bi bi-clock" aria-hidden="true"></i>Created ${escapeHtml(vm.createdLabel)}</span>
              <span><i class="bi bi-arrow-repeat" aria-hidden="true"></i>Updated ${escapeHtml(vm.updatedFull)}</span>
            </div>
            <hr class="my-3" style="border-color: var(--tt-border); opacity: 1;">
            <h2 class="tt-card-title mb-2" id="summary-title"><i class="bi bi-card-text" aria-hidden="true"></i>Description</h2>
            <div class="tt-prose">${escapeHtml(vm.description || '')}</div>
            ${resolution}
          </div>
        </section>

        <div data-major-incident-host></div>

        <section class="tt-card" aria-labelledby="timeline-title">
          <div class="tt-card-head">
            <div>
              <h2 class="tt-card-title" id="timeline-title"><i class="bi bi-clock-history" aria-hidden="true"></i>Timeline</h2>
              <p class="tt-card-subtitle">Public replies, internal notes and audit events in chronological order.</p>
            </div>
          </div>
          <div class="tt-card-body pt-2">
            ${timelineComposer}
            ${timelineHtml(vm.timeline)}
          </div>
        </section>
      </div>

      <div class="col-xl-4">
        <section class="tt-card mb-4" aria-labelledby="people-title">
          <div class="tt-card-head">
            <h2 class="tt-card-title" id="people-title"><i class="bi bi-people" aria-hidden="true"></i>People</h2>
          </div>
          <div class="tt-card-body pt-1">
            <div class="tt-person mb-3">
              ${avatar(vm.requesterName, 'accent', 'lg')}
              <div class="min-w-0">
                <div class="tt-person-name">${contactButton(vm.requesterUserId, vm.requesterName)}</div>
                <div class="tt-person-sub">${escapeHtml(vm.requesterEmail)}</div>
                ${vm.requesterJobTitle ? `<div class="tt-person-sub">${escapeHtml(vm.requesterJobTitle)}</div>` : ''}
                ${vm.requesterPhone ? `<div class="tt-person-sub"><i class="bi bi-telephone me-1" aria-hidden="true"></i>${escapeHtml(vm.requesterPhone)}</div>` : ''}
                ${vm.requesterLocation ? `<div class="tt-person-sub"><i class="bi bi-geo-alt me-1" aria-hidden="true"></i>${escapeHtml(vm.requesterLocation)}</div>` : ''}
                <div class="mt-1">${badge(requesterNotify ? 'Update emails on' : 'Update emails off', requesterNotify ? 'success' : 'secondary', requesterNotify ? 'bi-envelope-check' : 'bi-envelope-slash')}</div>
              </div>
            </div>
            <div class="mb-3">
              <div class="small text-body-secondary mb-1">Assignee</div>
              ${vm.assigneeId
                ? `<div class="tt-person">${avatar(vm.assigneeName || '?', 'accent')}<div class="min-w-0"><div class="tt-person-name">${contactButton(vm.assigneeId, vm.assigneeName || 'Unknown')}</div>${vm.assigneeEmail ? `<div class="tt-person-sub">${escapeHtml(vm.assigneeEmail)}</div>` : ''}</div></div>`
                : '<div class="text-body-secondary small"><i class="bi bi-person-dash me-1" aria-hidden="true"></i>Unassigned — waiting for an agent</div>'}
            </div>
            <div class="tt-info-list">
              <div class="tt-info-row">
                <dt>Support group</dt>
                <dd>${vm.groupId ? escapeHtml(vm.groupLabel) : '<span class="text-body-secondary fw-normal">Unrouted</span>'}</dd>
              </div>
              <div class="tt-info-row">
                <dt>Email preference</dt>
                <dd class="fw-normal small text-body-secondary">${escapeHtml(vm.requester.emailPreferenceUpdatedAt ? formatDateTime(vm.requester.emailPreferenceUpdatedAt, tz, { dateOnly: true }) : '—')}${vm.requester.emailPreferenceSource ? ` · ${escapeHtml(vm.requester.emailPreferenceSource.replace(/_/g, ' '))}` : ''}</dd>
              </div>
            </div>
          </div>
        </section>

        <section class="tt-card mb-4" aria-labelledby="classification-title">
          <div class="tt-card-head">
            <h2 class="tt-card-title" id="classification-title"><i class="bi bi-tags" aria-hidden="true"></i>Classification</h2>
          </div>
          <div class="tt-card-body pt-1">
            <dl class="tt-info-list mb-0">
              ${clarificationRows.map(([label, value]) => `<div class="tt-info-row"><dt>${label}</dt><dd>${value}</dd></div>`).join('')}
            </dl>
          </div>
        </section>

        ${assetLinksHtml(vm)}

        ${customerHtml(vm)}

        ${slaCardHtml(vm)}

        ${improvementHtml(vm)}

        <section class="tt-card" aria-labelledby="audit-title">
          <div class="tt-card-head">
            <h2 class="tt-card-title" id="audit-title"><i class="bi bi-fingerprint" aria-hidden="true"></i>Audit details</h2>
          </div>
          <div class="tt-card-body pt-1">
            <dl class="tt-info-list mb-0">
              ${auditRows.map(([label, value]) => `<div class="tt-info-row"><dt>${label}</dt><dd>${value}</dd></div>`).join('')}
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
  if (vm.customerOrganisationId) rows.push(['Organisation', escapeHtml(customerLabel('customerOrganisations', vm.customerOrganisationId))]);
  if (vm.customerContactId) rows.push(['Contact', escapeHtml(customerLabel('customerContacts', vm.customerContactId))]);
  if (vm.siteId) rows.push(['Site', escapeHtml(customerLabel('customerSites', vm.siteId))]);
  if (vm.contractId) rows.push(['Contract', escapeHtml(customerLabel('contracts', vm.contractId))]);
  if (!rows.length) return '';
  return `<section class="tt-card mb-4" aria-labelledby="customer-title"><div class="tt-card-head"><div><h2 class="tt-card-title" id="customer-title"><i class="bi bi-buildings" aria-hidden="true"></i>Customer &amp; contract</h2><p class="tt-card-subtitle">${vm.contractId ? 'SLA targets on this incident may come from the linked contract entitlement.' : 'Linked on this incident.'}</p></div></div><div class="tt-card-body pt-1"><dl class="tt-info-list mb-0">${rows.map(([label, value]) => `<div class="tt-info-row"><dt>${escapeHtml(label)}</dt><dd>${value}</dd></div>`).join('')}</dl></div></section>`;
}

function improvementHtml(vm) {
  if (!vm.feedback && !vm.pir) return '';
  const feedback = vm.feedback;
  const score = feedback && feedback.score ? `${feedback.score} / 5` : null;
  const feedbackHtml = feedback
    ? `<div class="tt-info-row"><dt>Feedback</dt><dd>${feedback.status === 'submitted'
        ? `${badge(score, feedback.score >= 4 ? 'success' : feedback.score === 3 ? 'warning' : 'danger', 'bi-star-fill')}${feedback.resolved === true ? ' <span class="small text-success">Resolved first time</span>' : feedback.resolved === false ? ' <span class="small text-warning">Not fully resolved</span>' : ''}<div class="small text-body-secondary mt-1">${escapeHtml(feedback.submittedAt ? formatDateTime(feedback.submittedAt, store.timezone()) : '')}</div>${feedback.comment ? `<div class="small mt-1">${escapeHtml(feedback.comment)}</div>` : ''}${feedback.consentContact ? '<div class="small text-success mt-1">Requester consented to follow-up contact</div>' : ''}`
        : `${badge(feedback.expiresAt && new Date(feedback.expiresAt).getTime() < Date.now() ? 'Invitation expired' : 'Awaiting response', feedback.expiresAt && new Date(feedback.expiresAt).getTime() < Date.now() ? 'secondary' : 'info', 'bi-chat-heart')}<div class="small text-body-secondary mt-1">Link expires ${escapeHtml(feedback.expiresAt ? formatDateTime(feedback.expiresAt, store.timezone()) : '—')}</div>`}</dd></div>`
    : '';
  const pirHtml = vm.pir
    ? `<div class="tt-info-row"><dt>PIR</dt><dd><a href="#/improvement" class="text-decoration-none">${badge(vm.pir.status ? vm.pir.status.replace('_', ' ') : 'draft', vm.pir.status === 'published' ? 'success' : 'info', 'bi-journal-text')} <span class="small">${escapeHtml(vm.pir.title || 'Post-incident review')}</span></a></dd></div>`
    : '';
  return `<section class="tt-card mb-4" aria-labelledby="improvement-title"><div class="tt-card-head"><div><h2 class="tt-card-title" id="improvement-title"><i class="bi bi-graph-up-arrow" aria-hidden="true"></i>Feedback &amp; improvement</h2><p class="tt-card-subtitle">Post-closure CSAT and post-incident review.</p></div></div><div class="tt-card-body pt-1"><dl class="tt-info-list mb-0">${feedbackHtml}${pirHtml}${vm.permissions && (vm.permissions.canUpdate || vm.resolutionCode) ? '<div class="mt-2"><a class="small" href="#/improvement">Open continual improvement →</a></div>' : ''}</dl></div></section>`;
}

function headerActions(vm) {
  const parts = [];
  if (vm.permissions && vm.permissions.canUpdate) {
    parts.push('<button type="button" class="btn btn-primary" data-action="edit"><i class="bi bi-pencil-square me-1" aria-hidden="true"></i>Edit incident</button>');
  }
  if (vm.permissions && vm.permissions.canComment) {
    parts.push(`<button type="button" class="btn btn-outline-secondary" data-action="comment"><i class="bi bi-chat-left-text me-1" aria-hidden="true"></i>${vm.permissions.canCommentInternal ? 'Add update' : 'Reply'}</button>`);
  }
  if (vm.permissions && vm.permissions.canAssign && vm.isOpen && vm.assigneeId !== store.state.user.id) {
    parts.push('<button type="button" class="btn btn-outline-secondary" data-action="assign-me"><i class="bi bi-person-check me-1" aria-hidden="true"></i>Assign to me</button>');
  }
  return parts.join('');
}

export async function renderTicketDetailPage(navCtx) {
  const id = navCtx.params.id;
  const shell = renderShell({
    path: '/tickets',
    title: 'Incident',
    subtitle: 'Loading incident details…',
    actionsHtml: '<a class="btn btn-outline-secondary" href="#/tickets"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Incidents</a>',
    contentHtml: `
      <div class="row g-4">
        <div class="col-xl-8"><div class="tt-card tt-card-body mb-4"><div class="tt-skeleton tt-skeleton-lg mb-3" style="width:38%"></div><div class="tt-skeleton mb-2" style="width:70%"></div><div class="tt-skeleton mb-2"></div><div class="tt-skeleton" style="width:82%"></div></div></div>
        <div class="col-xl-4"><div class="tt-card tt-card-body"><div class="tt-skeleton mb-3" style="width:45%"></div><div class="tt-skeleton mb-2"></div><div class="tt-skeleton" style="width:70%"></div></div></div>
      </div>`,
  });

  let current = null;
  let currentMajorPanel = null;

  async function refreshMajorPanel(ticket) {
    const ticketId = ticket.id;
    const host = shell.contentEl.querySelector('[data-major-incident-host]');
    if (!host) return;
    const canManageMajor = store.can('app:tiny_tickets:major_incidents.manage');
    if (!ticket.majorIncident && !canManageMajor) {
      host.innerHTML = '';
      currentMajorPanel = null;
      return;
    }
    try {
      const panel = await dataSource.getMajorIncident(ticketId);
      if (!navCtx.isCurrent() || !current || current.id !== ticketId) return;
      currentMajorPanel = panel;
      const target = shell.contentEl.querySelector('[data-major-incident-host]');
      if (target) target.innerHTML = majorIncidentPanelHtml(panel);
    } catch (error) {
      if (navCtx.isCurrent() && current && current.id === ticketId) {
        const target = shell.contentEl.querySelector('[data-major-incident-host]');
        if (target) target.innerHTML = '';
      }
    }
  }

  function renderTicket(ticket) {
    current = ticket;
    const vm = toTicketDetailView(ticket);
    shell.setHeader({
      title: vm.title,
      subtitle: `${vm.number} · Reported by ${vm.requesterName} · Updated ${vm.updatedLabel}`,
      actionsHtml: headerActions(vm),
    });
    shell.contentEl.innerHTML = detailHtml(vm);
    shell.contentEl.appendChild(createAttachmentsPanel({
      entityType: 'ticket',
      entityId: ticket.id,
      canUpload: store.can('app:tiny_tickets:tickets.update') || store.can('app:tiny_tickets:tickets.create'),
    }));
    appendWorkflowPanel(shell, { parentType: 'ticket', parentId: ticket.id });
    refreshMajorPanel(ticket);
  }

  async function refresh({ silent = false } = {}) {
    try {
      const ticket = await dataSource.getTicket(id);
      if (navCtx.isCurrent()) renderTicket(ticket);
    } catch (error) {
      if (!navCtx.isCurrent()) return;
      if (silent) toast(error.message || 'Unable to refresh the incident.', { type: 'danger' });
      else {
        shell.setHeader({ title: 'Incident not found', subtitle: 'It may have been moved or you may not have access to it.', actionsHtml: '<a class="btn btn-outline-secondary" href="#/tickets"><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>Back to incidents</a>' });
        shell.contentEl.innerHTML = pageErrorHtml(error, 'Unable to open this incident');
      }
    }
  }

  await refresh();
  if (!navCtx.isCurrent()) return;

  shell.app.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-action]');
    if (!button || !current) return;
    const action = button.dataset.action;
    if (!['edit', 'comment', 'assign-me', 'declare-major', 'undeclare-major', 'edit-major', 'post-major-update', 'link-major-child', 'unlink-major-child'].includes(action)) return;
    if (!shell.actionsEl.contains(button) && !shell.contentEl.contains(button)) return;
    event.preventDefault();

    if (action === 'edit') {
      const ticket = current;
      const values = {
        title: ticket.title,
        description: ticket.description,
        status: ticket.status,
        groupId: ticket.groupId || '',
        assigneeId: ticket.assigneeId || '',
        category: ticket.category,
        subcategory: ticket.subcategory || '',
        impact: ticket.impact,
        urgency: ticket.urgency,
        majorIncident: Boolean(ticket.majorIncident),
        assetIds: Array.isArray(ticket.assetIds) ? [...ticket.assetIds] : [],
        resolutionCode: ticket.resolutionCode || '',
        resolutionNotes: ticket.resolutionNotes || '',
        customerOrganisationId: ticket.customerOrganisationId || '',
        customerContactId: ticket.customerContactId || '',
        siteId: ticket.siteId || '',
        contractId: ticket.contractId || '',
      };
      try {
        const updated = await openFormModal({
          title: `Edit ${ticket.number}`,
          formName: 'ticket_update',
          values,
          context: {
            isCreate: false,
            statusOptions: Array.isArray(ticket.statusOptions) && ticket.statusOptions.length ? ticket.statusOptions : [ticket.status, ...(ticket.allowedTransitions || [])],
          },
          busyLabel: 'Saving changes…',
          onSubmit: async (payload) => {
            payload.version = ticket.version;
            return dataSource.updateTicket(ticket.id, payload);
          },
        });
        if (updated) {
          toast(`${updated.number} was updated. Requester status emails are queued for the mail agent according to their preference.`, { type: 'success', title: 'Incident saved' });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || 'Unable to update the incident.', { type: 'danger', title: 'Update failed' });
      }
      return;
    }

    if (action === 'comment') {
      const ticket = current;
      let submittedVisibility = 'public';
      try {
        const updated = await openFormModal({
          title: `Add update to ${ticket.number}`,
          formName: 'comment',
          values: { visibility: 'public', viaEmail: false },
          busyLabel: 'Adding update…',
          submitLabel: ticket.permissions && ticket.permissions.canCommentInternal ? 'Add update' : 'Send reply',
          onSubmit: async (payload) => {
            submittedVisibility = payload.visibility;
            return dataSource.addComment(ticket.id, payload);
          },
        });
        if (updated) {
          const reopened = ['resolved', 'closed'].includes(ticket.status) && updated.status === 'in_progress';
          if (submittedVisibility === 'internal') {
            toast('Internal note added. It was not emailed and is hidden from the requester.', { type: 'success', title: 'Internal note saved' });
          } else if (reopened) {
            toast('Your reply was added and the incident was reopened automatically.', { type: 'success', title: 'Incident reopened' });
          } else if (ticket.permissions && ticket.permissions.canCommentInternal) {
            toast('Public reply added. It is now visible to the requester; a customer email is queued only when marked as via email.', { type: 'success', title: 'Reply posted' });
          } else {
            toast('Your reply was added to the incident timeline.', { type: 'success', title: 'Reply posted' });
          }
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || 'Unable to add the update.', { type: 'danger', title: 'Update failed' });
      }
      return;
    }

    if (action === 'declare-major') {
      const ticket = current;
      try {
        const updated = await openFormModal({
          title: `Declare major incident — ${ticket.number}`,
          formName: 'major_incident_command',
          values: {
            incidentCommanderId: ticket.assigneeId || store.state.user.id,
            commsLeadId: '', scribeId: '', majorStatus: 'declared',
            stakeholderSummary: '', nextUpdateDueAt: '',
          },
          submitLabel: 'Declare major incident',
          busyLabel: 'Declaring major incident…',
          onSubmit: (values) => dataSource.declareMajorIncident(ticket.id, values),
        });
        if (updated) {
          toast('Major incident declared. Assign command roles and post the first stakeholder update.', { type: 'success', title: 'Major incident declared' });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || 'Unable to declare the major incident.', { type: 'danger', title: 'Declaration failed' });
      }
      return;
    }

    if (action === 'edit-major') {
      const ticket = current;
      const panel = currentMajorPanel || await dataSource.getMajorIncident(ticket.id).catch(() => null);
      if (!panel) return;
      try {
        const updated = await openFormModal({
          title: `Major incident command — ${ticket.number}`,
          formName: 'major_incident_command',
          values: {
            incidentCommanderId: panel.incidentCommanderId || '',
            commsLeadId: panel.commsLeadId || '',
            scribeId: panel.scribeId || '',
            majorStatus: panel.majorStatus || 'declared',
            stakeholderSummary: panel.stakeholderSummary || '',
            nextUpdateDueAt: panel.nextUpdateDueAt ? String(panel.nextUpdateDueAt).slice(0, 16) : '',
          },
          submitLabel: 'Save command details',
          onSubmit: (values) => dataSource.updateMajorIncident(ticket.id, values),
        });
        if (updated) {
          toast('Major incident command details updated.', { type: 'success', title: 'Command updated' });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || 'Unable to update the major incident.', { type: 'danger', title: 'Update failed' });
      }
      return;
    }

    if (action === 'undeclare-major') {
      const ticket = current;
      if (!(await confirmDialog({ title: 'Remove major incident declaration?', message: 'Command roles and the major incident status will be cleared. Existing updates stay in the audit history.', confirmLabel: 'Undeclare major incident', variant: 'danger' }))) return;
      try {
        await dataSource.undeclareMajorIncident(ticket.id);
        toast('Major incident declaration removed.', { type: 'success' });
        await refresh({ silent: true });
      } catch (error) {
        toast(error.message || 'Unable to update the major incident.', { type: 'danger' });
      }
      return;
    }

    if (action === 'post-major-update') {
      const ticket = current;
      try {
        const updated = await openFormModal({
          title: `Post major incident update — ${ticket.number}`,
          formName: 'major_incident_update',
          values: { title: '', body: '', visibility: 'public', channel: 'portal', nextUpdateDueAt: '' },
          submitLabel: 'Post update',
          busyLabel: 'Posting update…',
          onSubmit: (values) => dataSource.addMajorIncidentUpdate(ticket.id, values),
        });
        if (updated) {
          toast('Major incident update posted.', { type: 'success', title: 'Update posted' });
          await refresh({ silent: true });
        }
      } catch (error) {
        toast(error.message || 'Unable to post the major incident update.', { type: 'danger', title: 'Update failed' });
      }
      return;
    }

    if (action === 'link-major-child') {
      const ticket = current;
      const select = shell.contentEl.querySelector('#major-child-select');
      const childId = select?.value || '';
      if (!childId) { toast('Select a child or duplicate incident first.', { type: 'warning' }); return; }
      try {
        await dataSource.linkMajorIncidentChild(ticket.id, childId);
        toast('Child incident linked.', { type: 'success' });
        await refresh({ silent: true });
      } catch (error) {
        toast(error.message || 'Unable to link the incident.', { type: 'danger', title: 'Link failed' });
      }
      return;
    }

    if (action === 'unlink-major-child') {
      const ticket = current;
      const childId = button.dataset.childId || '';
      if (!childId) return;
      try {
        await dataSource.unlinkMajorIncidentChild(ticket.id, childId);
        toast('Child incident unlinked.', { type: 'success' });
        await refresh({ silent: true });
      } catch (error) {
        toast(error.message || 'Unable to unlink the incident.', { type: 'danger', title: 'Unlink failed' });
      }
      return;
    }

    if (action === 'assign-me') {
      const ticket = current;
      button.disabled = true;
      try {
        const updated = await dataSource.updateTicket(ticket.id, { assigneeId: store.state.user.id, version: ticket.version });
        toast(updated.status === 'assigned' && ticket.status === 'new' ? `${updated.number} is now assigned to you.` : `${updated.number} is now assigned to you.`, { type: 'success', title: 'Assigned' });
        await refresh({ silent: true });
      } catch (error) {
        button.disabled = false;
        toast(error.message || 'Unable to assign the incident.', { type: 'danger', title: 'Assignment failed' });
        if (error && error.code === 'version_conflict') await refresh({ silent: true });
      }
    }
  });
}
