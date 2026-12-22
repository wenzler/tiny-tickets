/**
 * Reusable presentational fragments for incidents. They receive transformed
 * view models (plain data) and return escaped HTML strings.
 */
import { badge, escapeHtml, icon } from '../core/dom.js';
import { contactButton } from './contacts.js';
import { renderDecoration } from './decoration.js';
import { incidentPriorityBadge, incidentStatusBadge, majorIncidentBadge } from './decorators/incidents.js';
import { renderEmptyState } from './components.js';
import { t } from '../i18n/messages.js';

export function statusBadge(ticket) {
  return renderDecoration(incidentStatusBadge(ticket));
}

export function priorityBadge(ticket) {
  return renderDecoration(incidentPriorityBadge(ticket));
}

export function majorBadge() {
  return renderDecoration(majorIncidentBadge());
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
  if (!vm.sla) return '-';
  return `<div class="tt-sla-cell">${slaLine('response', t('ui.ticketWidgets.response'), vm.sla)}${slaLine('resolution', t('ui.ticketWidgets.resolution'), vm.sla)}</div>`;
}

export function timelineItemHtml(item) {
  if (item.isComment) {
    const markerClass = item.isInternalComment ? 'is-comment-internal' : 'is-comment-public';
    const markerIcon = item.isInternalComment ? 'bi-lock-fill' : 'bi-chat-left-text-fill';
    const roleChip = item.actorRoleLabel ? `<span class="tt-chip">${escapeHtml(item.actorRoleLabel)}</span>` : '';
    const flag = item.isInternalComment
      ? `<span class="tt-comment-flag"><i class="bi bi-lock-fill" aria-hidden="true"></i>${escapeHtml(t('ui.ticketWidgets.internalNoteFlag'))}</span>`
      : `<span class="tt-comment-flag text-info-emphasis" style="color: var(--bs-link-color);"><i class="bi bi-globe2" aria-hidden="true"></i>${escapeHtml(t('events.comment.public'))}</span>`;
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
          <strong>${contactButton(item.actorId, item.actorName || t('pages.problemDetail.system'))}</strong>
          <span>${escapeHtml(item.eventTitle)}</span>
          <span class="tt-timeline-at" title="${escapeHtml(item.atLabel)}">${escapeHtml(item.atRelative)}</span>
        </div>
        <div class="tt-event-line ${item.isInternalEvent ? 'is-muted' : ''} ${isSystem ? 'is-system' : ''}">${escapeHtml(item.message || '')}</div>
      </div>
    </div>`;
}

export function timelineHtml(items) {
  if (!Array.isArray(items) || items.length === 0) {
    return renderEmptyState({ icon: 'bi-chat-square-text', title: t('ui.ticketWidgets.noActivity') });
  }
  return `<div class="tt-timeline">${items.map(timelineItemHtml).join('')}</div>`;
}

export function emptyState(iconName, title, message = '') {
  return renderEmptyState({ icon: iconName, title, message });
}

export function requesterCellHtml(vm) {
  return `<span class="tt-cell-main">${escapeHtml(vm.requesterName)}</span><span class="tt-cell-sub">${escapeHtml(vm.requesterEmail)}</span>`;
}
