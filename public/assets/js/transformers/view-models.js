/**
 * DTO -> view-model transformers. These functions turn API DTOs into
 * ready-to-render labels, tones and icons. They never return HTML, so pages
 * stay in control of escaping and markup.
 */
import { store } from '../core/store.js';
import { formatDateTime, formatDuration, relativeTime, initials } from '../core/dom.js';

const OPEN_FALLBACK = ['new', 'assigned', 'in_progress', 'on_hold'];

/** @param {import('../dto/definitions.js').SlaDTO} sla */
export function toSlaView(sla) {
  if (!sla) return null;
  const tz = store.timezone();
  const paused = Boolean(sla.paused);
  let responseLabel;
  if (sla.responseState === 'met') responseLabel = 'Met';
  else if (sla.responseState === 'breached') responseLabel = `Breached · ${formatDuration(sla.responseRemainingMs)} over`;
  else responseLabel = `${formatDuration(sla.responseRemainingMs)} left`;

  let resolutionLabel;
  if (sla.resolutionState === 'cancelled') resolutionLabel = 'Cancelled';
  else if (sla.resolutionState === 'met') resolutionLabel = 'Met';
  else if (sla.resolutionState === 'breached') resolutionLabel = `Breached · ${formatDuration(sla.resolutionRemainingMs)} over`;
  else if (paused) resolutionLabel = 'Paused';
  else resolutionLabel = `${formatDuration(sla.resolutionRemainingMs)} left`;

  let tone = 'info';
  if (sla.breached) tone = 'danger';
  else if (paused) tone = 'secondary';
  else if (sla.atRisk) tone = 'warning';
  else if (sla.resolutionState === 'met') tone = 'success';

  let badgeLabel = 'On track';
  let badgeIcon = 'bi-shield-check';
  if (sla.breached) {
    badgeLabel = 'SLA breached';
    badgeIcon = 'bi-exclamation-octagon-fill';
  } else if (paused) {
    badgeLabel = 'SLA paused';
    badgeIcon = 'bi-pause-circle-fill';
  } else if (sla.atRisk) {
    badgeLabel = 'SLA at risk';
    badgeIcon = 'bi-exclamation-triangle-fill';
  } else if (sla.resolutionState === 'met') {
    badgeLabel = 'SLA met';
    badgeIcon = 'bi-patch-check-fill';
  }

  return {
    ...sla,
    paused,
    tone,
    responseLabel,
    resolutionLabel,
    responseDueLabel: formatDateTime(sla.responseDueAt, tz),
    resolutionDueLabel: formatDateTime(sla.resolutionDueAt, tz),
    badgeLabel,
    badgeIcon,
  };
}

/** @param {import('../dto/definitions.js').TicketListItemDTO} ticket */
export function toTicketView(ticket) {
  const tz = store.timezone();
  const now = store.nowMs();
  const openStatuses = store.state.meta?.activeStatuses || OPEN_FALLBACK;
  return {
    ...ticket,
    sla: toSlaView(ticket.sla),
    createdLabel: formatDateTime(ticket.createdAt, tz),
    updatedLabel: relativeTime(ticket.updatedAt, now, tz),
    updatedFull: formatDateTime(ticket.updatedAt, tz),
    resolvedLabel: ticket.resolvedAt ? formatDateTime(ticket.resolvedAt, tz) : '—',
    closedLabel: ticket.closedAt ? formatDateTime(ticket.closedAt, tz) : '—',
    groupLabel: ticket.groupName || 'Unrouted',
    assigneeLabel: ticket.assigneeName || 'Unassigned',
    categoryFullLabel: ticket.subcategoryLabel ? `${ticket.categoryLabel} › ${ticket.subcategoryLabel}` : ticket.categoryLabel,
    isOpen: openStatuses.includes(ticket.status),
    isMajor: Boolean(ticket.majorIncident),
  };
}

const EVENT_META = {
  created: { icon: 'bi-plus-circle', label: 'Incident created' },
  ci_links_changed: { icon: 'bi-hdd-stack', label: 'Configuration items updated' },
  routed: { icon: 'bi-signpost-split', label: 'Routed' },
  routing_skipped: { icon: 'bi-shuffle', label: 'No routing rule matched' },
  assigned: { icon: 'bi-person-check', label: 'Assignment updated' },
  group_changed: { icon: 'bi-people', label: 'Support group changed' },
  status_changed: { icon: 'bi-arrow-repeat', label: 'Status changed' },
  priority_changed: { icon: 'bi-flag', label: 'Priority recalculated' },
  field_changed: { icon: 'bi-pencil', label: 'Details updated' },
  resolved: { icon: 'bi-check-circle', label: 'Resolved' },
  reopened: { icon: 'bi-arrow-counterclockwise', label: 'Reopened' },
  closed: { icon: 'bi-archive', label: 'Closed' },
  cancelled: { icon: 'bi-x-circle', label: 'Cancelled' },
  comment_added: { icon: 'bi-chat-dots', label: 'Comment added' },
  notification_queued: { icon: 'bi-envelope', label: 'Email queued' },
  notification_sent: { icon: 'bi-envelope-check', label: 'Email sent' },
  notification_failed: { icon: 'bi-envelope-exclamation', label: 'Email failed' },
  notification_skipped: { icon: 'bi-envelope-slash', label: 'Email skipped' },
  email_unsubscribed: { icon: 'bi-envelope-slash', label: 'Email updates turned off' },
  change_created: { icon: 'bi-plus-circle', label: 'Change created' },
  change_updated: { icon: 'bi-pencil', label: 'Change updated' },
  change_submitted: { icon: 'bi-send', label: 'Submitted for approval' },
  change_approved: { icon: 'bi-check-circle', label: 'Change approved' },
  change_rejected: { icon: 'bi-x-circle', label: 'Change rejected' },
  change_started: { icon: 'bi-lightning-charge', label: 'Implementation started' },
  change_completed: { icon: 'bi-check2-all', label: 'Implementation completed' },
  change_failed: { icon: 'bi-exclamation-octagon', label: 'Implementation failed' },
  change_cancelled: { icon: 'bi-slash-circle', label: 'Change cancelled' },
  sla_paused: { icon: 'bi-pause-circle', label: 'SLA clock paused' },
  sla_resumed: { icon: 'bi-play-circle', label: 'SLA clock resumed' },
  release_created: { icon: 'bi-plus-circle', label: 'Release planned' },
  release_updated: { icon: 'bi-pencil', label: 'Release updated' },
  release_ready: { icon: 'bi-clipboard-check', label: 'Release ready for deployment' },
  release_started: { icon: 'bi-rocket-takeoff', label: 'Deployment started' },
  release_outcome_recorded: { icon: 'bi-flag', label: 'Deployment outcome recorded' },
  release_cancelled: { icon: 'bi-slash-circle', label: 'Release cancelled' },
  major_incident_declared: { icon: 'bi-exclamation-octagon-fill', label: 'Major incident declared' },
  major_incident_undeclared: { icon: 'bi-exclamation-octagon', label: 'Major incident declaration removed' },
  major_incident_command_updated: { icon: 'bi-people-fill', label: 'Major incident command updated' },
  major_incident_update_posted: { icon: 'bi-megaphone', label: 'Major incident update posted' },
  major_incident_child_linked: { icon: 'bi-link-45deg', label: 'Child incident linked' },
  major_incident_child_unlinked: { icon: 'bi-link-45deg', label: 'Child incident unlinked' },
};

export function toTimelineItem(item) {
  const tz = store.timezone();
  const now = store.nowMs();
  const isComment = item.kind === 'comment';
  const meta = EVENT_META[item.type] || { icon: 'bi-dot', label: 'Update' };
  return {
    ...item,
    isComment,
    isInternalComment: isComment && item.visibility === 'internal',
    isInternalEvent: !isComment && item.visibility === 'internal',
    authorInitials: item.actorInitials || initials(item.actorName || 'System'),
    eventTitle: isComment ? (item.visibility === 'internal' ? 'Internal note' : 'Public reply') : meta.label,
    eventIcon: isComment ? (item.visibility === 'internal' ? 'bi-lock' : 'bi-chat-left-text') : meta.icon,
    atLabel: formatDateTime(item.at, tz),
    atRelative: relativeTime(item.at, now, tz),
  };
}

/** @param {import('../dto/definitions.js').TicketDetailDTO & import('../dto/definitions.js').TicketListItemDTO} ticket */
export function toTicketDetailView(ticket) {
  const base = toTicketView(ticket);
  return {
    ...base,
    timeline: Array.isArray(ticket.timeline) ? ticket.timeline.map(toTimelineItem) : [],
    requesterNotifyLabel: ticket.requester?.notifyRequester ? 'Update emails on' : 'Update emails off',
  };
}

/** @param {import('../dto/definitions.js').UserDTO} user */
export function toUserRow(user) {
  const tz = store.timezone();
  return {
    ...user,
    createdLabel: formatDateTime(user.createdAt, tz, { dateOnly: true }),
    lastLoginLabel: user.lastLoginAt ? relativeTime(user.lastLoginAt, store.nowMs(), tz) : 'Never',
    groupNames: (user.groups || []).map((g) => g.name),
  };
}

/** @param {import('../dto/definitions.js').GroupDTO} group */
export function toGroupRow(group) {
  const tz = store.timezone();
  return {
    ...group,
    createdLabel: formatDateTime(group.createdAt, tz, { dateOnly: true }),
    memberSummary: `${group.activeMemberCount} active / ${group.memberCount} total`,
    memberNames: (group.members || []).map((m) => m.name).join(', '),
  };
}

/** @param {import('../dto/definitions.js').RoutingRuleDTO} rule */
export function toRuleRow(rule) {
  const conditions = [];
  if (rule.category) conditions.push({ label: `Category: ${rule.categoryLabel || rule.category}`, icon: 'bi-tags' });
  if (rule.priority) conditions.push({ label: `Priority: ${rule.priorityLabel || rule.priority}`, icon: 'bi-flag' });
  if (rule.channel) conditions.push({ label: `Channel: ${rule.channelLabel || rule.channel}`, icon: 'bi-chat-square-text' });
  if (Array.isArray(rule.keywords) && rule.keywords.length) {
    conditions.push({ label: `Keywords: ${rule.keywords.join(', ')}`, icon: 'bi-search' });
  }
  return {
    ...rule,
    conditions,
    isCatchAll: conditions.length === 0,
    targetLabel: `${rule.groupName || 'Missing group'}${rule.groupActive === false ? ' (inactive)' : ''}`,
  };
}

/** @param {import('../dto/definitions.js').TenantDTO} tenant */
export function toTenantRow(tenant) {
  const tz = store.timezone();
  return {
    ...tenant,
    createdLabel: formatDateTime(tenant.createdAt, tz, { dateOnly: true }),
    timezoneLabel: tenant.timezone || 'UTC',
  };
}

/**
 * View model for a configuration item (AssetDTO) from /api/assets.
 * API labels and badges are preserved; dates are formatted for display.
 *
 * @param {import('../dto/definitions.js').AssetDTO} asset
 */
export function toAssetView(asset) {
  const tz = store.timezone();
  const now = store.nowMs();
  return {
    ...asset,
    ownerLabel: asset.ownerName || 'Unassigned',
    supportGroupLabel: asset.supportGroupName || 'No support group',
    descriptionLabel: asset.description || 'No description',
    goLiveLabel: asset.goLiveDate ? formatDateTime(`${asset.goLiveDate}T00:00:00Z`, tz, { dateOnly: true }) : '—',
    endOfSupportLabel: asset.endOfSupportDate ? formatDateTime(`${asset.endOfSupportDate}T00:00:00Z`, tz, { dateOnly: true }) : '—',
    reviewLabel: asset.reviewDate ? formatDateTime(`${asset.reviewDate}T00:00:00Z`, tz, { dateOnly: true }) : '—',
    licenseExpiryLabel: asset.licenseExpiry ? formatDateTime(`${asset.licenseExpiry}T00:00:00Z`, tz, { dateOnly: true }) : '—',
    decommissionedLabel: asset.decommissionedAt ? formatDateTime(asset.decommissionedAt, tz) : '—',
    decommissionedRelative: asset.decommissionedAt ? relativeTime(asset.decommissionedAt, now, tz) : '—',
    createdLabel: formatDateTime(asset.createdAt, tz, { dateOnly: true }),
    updatedLabel: relativeTime(asset.updatedAt, now, tz),
    updatedFull: formatDateTime(asset.updatedAt, tz),
    incidentSummary: asset.openIncidentCount > 0
      ? `${asset.openIncidentCount} open · ${asset.incidentCount} total`
      : `${asset.incidentCount} total`,
    typeClass: `tt-type-${asset.type}`,
    ciLabel: `${asset.ciNumber} · ${asset.name}`,
  };
}

/**
 * View model for a change summary/detail (full projection or CI-owner basic
 * projection). Missing optional fields (plans, approvals, events) simply stay
 * undefined for the basic projection.
 *
 * @param {import('../dto/definitions.js').ChangeDTO} change
 */
export function toChangeView(change) {
  const tz = store.timezone();
  const now = store.nowMs();
  const dateLabel = (iso) => formatDateTime(iso, tz);
  const shortDateLabel = (iso) => (iso ? formatDateTime(iso, tz) : '—');
  // Planned change windows are entered and shown in UTC everywhere (forms,
  // overview, detail, collision checks and approvals).
  const utcLabel = (iso) => formatDateTime(iso, 'UTC');
  return {
    ...change,
    scope: change.scope || 'full',
    plannedStartLabel: utcLabel(change.plannedStart),
    plannedEndLabel: utcLabel(change.plannedEnd),
    windowLabel: `${utcLabel(change.plannedStart)} → ${utcLabel(change.plannedEnd)}`,
    createdLabel: dateLabel(change.createdAt),
    updatedLabel: relativeTime(change.updatedAt, now, tz),
    submittedLabel: shortDateLabel(change.submittedAt),
    decidedLabel: shortDateLabel(change.decidedAt),
    startedLabel: shortDateLabel(change.startedAt),
    actualEndLabel: shortDateLabel(change.actualEndAt),
    cancelledLabel: shortDateLabel(change.cancelledAt),
    assetNames: (change.assets || []).map((asset) => `${asset.ciNumber} · ${asset.name}`),
    timeline: Array.isArray(change.events) ? change.events.map(toTimelineItem) : [],
    isCurrent: change.statusGroup === 'current',
    isUpcoming: change.statusGroup === 'upcoming',
    isPast: change.statusGroup === 'past',
  };
}

/** View model for a release/deployment record. */
export function toReleaseView(release) {
  const tz = store.timezone();
  const now = store.nowMs();
  const utcLabel = (iso) => (iso ? formatDateTime(iso, 'UTC') : '—');
  const linkedChanges = Array.isArray(release.linkedChanges) ? release.linkedChanges : [];
  return {
    ...release,
    plannedStartLabel: utcLabel(release.plannedStart),
    plannedEndLabel: utcLabel(release.plannedEnd),
    windowLabel: `${utcLabel(release.plannedStart)} → ${utcLabel(release.plannedEnd)}`,
    actualStartLabel: utcLabel(release.actualStart),
    actualEndLabel: utcLabel(release.actualEnd),
    createdLabel: formatDateTime(release.createdAt, tz),
    updatedLabel: relativeTime(release.updatedAt, now, tz),
    linkedChanges: linkedChanges.map((change) => ({
      ...change,
      windowLabel: `${utcLabel(change.plannedStart)} → ${utcLabel(change.plannedEnd)}`,
    })),
    timeline: Array.isArray(release.events) ? release.events.map(toTimelineItem) : [],
    hasDescription: Boolean(release.description),
  };
}

/** @param {import('../dto/definitions.js').OutboxMessageDTO} message */
export function toNotificationRow(message) {
  const tz = store.timezone();
  return {
    ...message,
    createdLabel: formatDateTime(message.createdAt, tz),
    sentLabel: message.sentAt ? formatDateTime(message.sentAt, tz) : '—',
    canRetry: message.status !== 'sent',
  };
}
