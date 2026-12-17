/**
 * Reusable presentational fragments for incidents. They receive transformed
 * view models (plain data) and return escaped HTML strings.
 */
import { badge, escapeHtml, icon } from '../core/dom.js';
import { contactButton } from './contacts.js';

export function statusBadge(ticket) {
  return badge(ticket.statusLabel, ticket.statusColor, ticket.statusIcon);
}

export function priorityBadge(ticket) {
  return badge(ticket.priorityLabel, ticket.priorityColor, ticket.priorityIcon);
}

export function majorBadge() {
  return badge('Major incident', 'danger', 'bi-exclamation-octagon-fill');
}

function slaLine(kind, label, sla) {
  let iconName = 'bi-hourglass-split';
  let tone = 'info';
  let text = '';
  if (kind === 'response') {
    text = sla.responseLabel;
    if (sla.responseState === 'met') {
      iconName = 'bi-check-circle-fill';
      tone = 'success';
    } else if (sla.responseState === 'breached') {
      iconName = 'bi-exclamation-octagon-fill';
      tone = 'danger';
    }
  } else {
    text = sla.resolutionLabel;
    if (sla.resolutionState === 'cancelled') {
      iconName = 'bi-slash-circle';
      tone = 'secondary';
    } else if (sla.resolutionState === 'met') {
      iconName = 'bi-check-circle-fill';
      tone = 'success';
    } else if (sla.resolutionState === 'breached') {
      iconName = 'bi-exclamation-octagon-fill';
      tone = 'danger';
    } else if (sla.paused) {
      iconName = 'bi-pause-circle-fill';
      tone = 'secondary';
    } else if (sla.atRisk) {
      iconName = 'bi-exclamation-triangle-fill';
      tone = 'warning';
    }
  }
  return `<div class="tt-sla-line"><i class="bi ${iconName} tt-sla-${tone}" aria-hidden="true"></i><span>${escapeHtml(label)}</span><strong>${escapeHtml(text)}</strong></div>`;
}

export function slaCellHtml(vm) {
  if (!vm.sla) return '—';
  return `<div class="tt-sla-cell">${slaLine('response', 'Response', vm.sla)}${slaLine('resolution', 'Resolution', vm.sla)}</div>`;
}

export function timelineItemHtml(item) {
  if (item.isComment) {
    const markerClass = item.isInternalComment ? 'is-comment-internal' : 'is-comment-public';
    const markerIcon = item.isInternalComment ? 'bi-lock-fill' : 'bi-chat-left-text-fill';
    const roleChip = item.actorRoleLabel ? `<span class="tt-chip">${escapeHtml(item.actorRoleLabel)}</span>` : '';
    const flag = item.isInternalComment
      ? '<span class="tt-comment-flag"><i class="bi bi-lock-fill" aria-hidden="true"></i>Internal note · never emailed</span>'
      : '<span class="tt-comment-flag text-info-emphasis" style="color: var(--bs-link-color);"><i class="bi bi-globe2" aria-hidden="true"></i>Public reply</span>';
    return `
      <div class="tt-timeline-item">
        <span class="tt-timeline-marker ${markerClass}">${icon(markerIcon)}</span>
        <div class="tt-timeline-content">
          <div class="tt-timeline-meta">
            <strong>${contactButton(item.actorId, item.actorName)}</strong>
            ${roleChip}
            ${flag}
            <span class="tt-timeline-at" title="${escapeHtml(item.atLabel)}">${escapeHtml(item.atRelative)}</span>
          </div>
          <div class="tt-comment-box ${item.isInternalComment ? 'is-internal' : ''}">${escapeHtml(item.body || '')}</div>
        </div>
      </div>`;
  }

  const markerClass = item.visibility === 'public' ? 'is-public-event' : '';
  const isSystem = item.actorName === 'System';
  return `
    <div class="tt-timeline-item">
      <span class="tt-timeline-marker ${markerClass}">${icon(item.eventIcon)}</span>
      <div class="tt-timeline-content">
        <div class="tt-timeline-meta">
          <strong>${contactButton(item.actorId, item.actorName || 'System')}</strong>
          <span>${escapeHtml(item.eventTitle)}</span>
          <span class="tt-timeline-at" title="${escapeHtml(item.atLabel)}">${escapeHtml(item.atRelative)}</span>
        </div>
        <div class="tt-event-line ${item.isInternalEvent ? 'is-muted' : ''} ${isSystem ? 'is-system' : ''}">${escapeHtml(item.message || '')}</div>
      </div>
    </div>`;
}

export function timelineHtml(items) {
  if (!Array.isArray(items) || items.length === 0) {
    return '<div class="tt-empty text-center py-4"><i class="bi bi-chat-square-text fs-2 d-block mb-2" aria-hidden="true"></i>No activity yet.</div>';
  }
  return `<div class="tt-timeline">${items.map(timelineItemHtml).join('')}</div>`;
}

export function emptyState(iconName, title, message = '') {
  return `<div class="tt-empty text-center py-4">
    <i class="bi ${escapeHtml(iconName)} fs-2 d-block mb-2" aria-hidden="true"></i>
    <div class="fw-semibold text-body mb-1">${escapeHtml(title)}</div>
    ${message ? `<div class="small">${escapeHtml(message)}</div>` : ''}
  </div>`;
}

export function requesterCellHtml(vm) {
  return `<span class="tt-cell-main">${escapeHtml(vm.requesterName)}</span><span class="tt-cell-sub">${escapeHtml(vm.requesterEmail)}</span>`;
}
