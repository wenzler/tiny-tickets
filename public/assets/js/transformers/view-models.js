/**
 * DTO -> view-model transformers. These functions turn API DTOs into
 * ready-to-render labels, tones and icons. They never return HTML, so pages
 * stay in control of escaping and markup.
 */
import { store } from '../core/store.js';
import { formatDateTime, formatDuration, relativeTime, initials } from '../core/dom.js';
import { t, tOptional } from '../i18n/messages.js';
import { metaLabel, metaSubcategoryLabel } from '../ui/meta.js';

const OPEN_FALLBACK = ['new', 'assigned', 'in_progress', 'on_hold'];

/** @param {import('../dto/definitions.js').SlaDTO} sla */
export function toSlaView(sla) {
  if (!sla) return null;
  const tz = store.timezone();
  const paused = Boolean(sla.paused);
  let responseLabel;
  if (sla.responseState === 'met') responseLabel = t('ui.viewModels.met');
  else if (sla.responseState === 'breached') responseLabel = t('ui.viewModels.breachedOver', { duration: formatDuration(sla.responseRemainingMs) });
  else responseLabel = t('ui.viewModels.left', { duration: formatDuration(sla.responseRemainingMs) });

  let resolutionLabel;
  if (sla.resolutionState === 'cancelled') resolutionLabel = t('ui.viewModels.cancelled');
  else if (sla.resolutionState === 'met') resolutionLabel = t('ui.viewModels.met');
  else if (sla.resolutionState === 'breached') resolutionLabel = t('ui.viewModels.breachedOver', { duration: formatDuration(sla.resolutionRemainingMs) });
  else if (paused) resolutionLabel = t('ui.viewModels.paused');
  else resolutionLabel = t('ui.viewModels.left', { duration: formatDuration(sla.resolutionRemainingMs) });

  let tone = 'info';
  if (sla.breached) tone = 'danger';
  else if (paused) tone = 'secondary';
  else if (sla.atRisk) tone = 'warning';
  else if (sla.resolutionState === 'met') tone = 'success';

  let badgeLabel = t('ui.viewModels.onTrack');
  let badgeIcon = 'bi-shield-check';
  if (sla.breached) {
    badgeLabel = t('ui.viewModels.slaBreached');
    badgeIcon = 'bi-exclamation-octagon-fill';
  } else if (paused) {
    badgeLabel = t('ui.viewModels.slaPaused');
    badgeIcon = 'bi-pause-circle-fill';
  } else if (sla.atRisk) {
    badgeLabel = t('ui.viewModels.slaAtRisk');
    badgeIcon = 'bi-exclamation-triangle-fill';
  } else if (sla.resolutionState === 'met') {
    badgeLabel = t('ui.viewModels.slaMet');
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
    resolvedLabel: ticket.resolvedAt ? formatDateTime(ticket.resolvedAt, tz) : '-',
    closedLabel: ticket.closedAt ? formatDateTime(ticket.closedAt, tz) : '-',
    groupLabel: ticket.groupName || t('ui.viewModels.unrouted'),
    assigneeLabel: ticket.assigneeName || t('ui.viewModels.unassigned'),
    categoryFullLabel: ticket.category ? (ticket.subcategory ? `${metaLabel('categories', ticket.category, ticket.category)} > ${metaSubcategoryLabel(ticket.category, ticket.subcategory, ticket.subcategory)}` : metaLabel('categories', ticket.category, ticket.category)) : '',
    isOpen: openStatuses.includes(ticket.status),
    isMajor: Boolean(ticket.majorIncident),
  };
}

const EVENT_META = {
  created: { icon: 'bi-plus-circle', label: 'Incident created', eventKey: 'events.created' },
  ci_links_changed: { icon: 'bi-hdd-stack', label: 'Configuration items updated', eventKey: 'events.ci_links_changed' },
  routed: { icon: 'bi-signpost-split', label: 'Routed', eventKey: 'events.routed' },
  routing_skipped: { icon: 'bi-shuffle', label: 'No routing rule matched', eventKey: 'events.routing_skipped' },
  assigned: { icon: 'bi-person-check', label: 'Assignment updated', eventKey: 'events.assigned' },
  group_changed: { icon: 'bi-people', label: 'Support group changed', eventKey: 'events.group_changed' },
  status_changed: { icon: 'bi-arrow-repeat', label: 'Status changed', eventKey: 'events.status_changed' },
  priority_changed: { icon: 'bi-flag', label: 'Priority recalculated', eventKey: 'events.priority_changed' },
  field_changed: { icon: 'bi-pencil', label: 'Details updated', eventKey: 'events.field_changed' },
  resolved: { icon: 'bi-check-circle', label: 'Resolved', eventKey: 'events.resolved' },
  reopened: { icon: 'bi-arrow-counterclockwise', label: 'Reopened', eventKey: 'events.reopened' },
  closed: { icon: 'bi-archive', label: 'Closed', eventKey: 'events.closed' },
  cancelled: { icon: 'bi-x-circle', label: 'Cancelled', eventKey: 'events.cancelled' },
  comment_added: { icon: 'bi-chat-dots', label: 'Comment added', eventKey: 'events.comment_added' },
  notification_queued: { icon: 'bi-envelope', label: 'Email queued', eventKey: 'events.notification_queued' },
  notification_sent: { icon: 'bi-envelope-check', label: 'Email sent', eventKey: 'events.notification_sent' },
  notification_failed: { icon: 'bi-envelope-exclamation', label: 'Email failed', eventKey: 'events.notification_failed' },
  notification_skipped: { icon: 'bi-envelope-slash', label: 'Email skipped', eventKey: 'events.notification_skipped' },
  email_unsubscribed: { icon: 'bi-envelope-slash', label: 'Email updates turned off', eventKey: 'events.email_unsubscribed' },
  change_created: { icon: 'bi-plus-circle', label: 'Change created', eventKey: 'events.change_created' },
  change_updated: { icon: 'bi-pencil', label: 'Change updated', eventKey: 'events.change_updated' },
  change_submitted: { icon: 'bi-send', label: 'Submitted for approval', eventKey: 'events.change_submitted' },
  change_approved: { icon: 'bi-check-circle', label: 'Change approved', eventKey: 'events.change_approved' },
  change_rejected: { icon: 'bi-x-circle', label: 'Change rejected', eventKey: 'events.change_rejected' },
  change_started: { icon: 'bi-lightning-charge', label: 'Implementation started', eventKey: 'events.change_started' },
  change_completed: { icon: 'bi-check2-all', label: 'Implementation completed', eventKey: 'events.change_completed' },
  change_failed: { icon: 'bi-exclamation-octagon', label: 'Implementation failed', eventKey: 'events.change_failed' },
  change_cancelled: { icon: 'bi-slash-circle', label: 'Change cancelled', eventKey: 'events.change_cancelled' },
  sla_paused: { icon: 'bi-pause-circle', label: 'SLA clock paused', eventKey: 'events.sla_paused' },
  sla_resumed: { icon: 'bi-play-circle', label: 'SLA clock resumed', eventKey: 'events.sla_resumed' },
  release_created: { icon: 'bi-plus-circle', label: 'Release planned', eventKey: 'events.release_created' },
  release_updated: { icon: 'bi-pencil', label: 'Release updated', eventKey: 'events.release_updated' },
  release_ready: { icon: 'bi-clipboard-check', label: 'Release ready for deployment', eventKey: 'events.release_ready' },
  release_started: { icon: 'bi-rocket-takeoff', label: 'Deployment started', eventKey: 'events.release_started' },
  release_outcome_recorded: { icon: 'bi-flag', label: 'Deployment outcome recorded', eventKey: 'events.release_outcome_recorded' },
  release_cancelled: { icon: 'bi-slash-circle', label: 'Release cancelled', eventKey: 'events.release_cancelled' },
  major_incident_declared: { icon: 'bi-exclamation-octagon-fill', label: 'Major incident declared', eventKey: 'events.major_incident_declared' },
  major_incident_undeclared: { icon: 'bi-exclamation-octagon', label: 'Major incident declaration removed', eventKey: 'events.major_incident_undeclared' },
  major_incident_command_updated: { icon: 'bi-people-fill', label: 'Major incident command updated', eventKey: 'events.major_incident_command_updated' },
  major_incident_update_posted: { icon: 'bi-megaphone', label: 'Major incident update posted', eventKey: 'events.major_incident_update_posted' },
  major_incident_child_linked: { icon: 'bi-link-45deg', label: 'Child incident linked', eventKey: 'events.major_incident_child_linked' },
  major_incident_child_unlinked: { icon: 'bi-link-45deg', label: 'Child incident unlinked', eventKey: 'events.major_incident_child_unlinked' },
  customer_links_changed: { icon: 'bi-building', label: 'Customer links updated', eventKey: 'events.customer_links_changed' },
  project_pointer_changed: { icon: 'bi-link-45deg', label: 'Project link updated', eventKey: 'events.project_pointer_changed' },
  change_preapproved: { icon: 'bi-shield-check', label: 'Standard change pre-approved', eventKey: 'events.change_preapproved' },
  change_preapproval_blocked: { icon: 'bi-shield-exclamation', label: 'Pre-approval blocked', eventKey: 'events.change_preapproval_blocked' },
  privacy_erasure: { icon: 'bi-person-x', label: 'Personal data erased', eventKey: 'events.privacy_erasure' },
  privacy_rectification: { icon: 'bi-pencil-square', label: 'Personal data corrected', eventKey: 'events.privacy_rectification' },
  privacy_restriction: { icon: 'bi-slash-circle', label: 'Processing restricted', eventKey: 'events.privacy_restriction' },
  privacy_restriction_lifted: { icon: 'bi-check-circle', label: 'Processing restriction lifted', eventKey: 'events.privacy_restriction_lifted' },
  feedback_received: { icon: 'bi-chat-heart', label: 'Feedback received', eventKey: 'events.feedback_received' },
  service_request_created: { icon: 'bi-cart-plus', label: 'Service request created', eventKey: 'events.service_request_created' },
  service_request_approval_requested: { icon: 'bi-hourglass-split', label: 'Service request submitted for approval', eventKey: 'events.service_request_approval_requested' },
  service_request_approved: { icon: 'bi-check-circle', label: 'Service request approved', eventKey: 'events.service_request_approved' },
  service_request_rejected: { icon: 'bi-x-circle', label: 'Service request rejected', eventKey: 'events.service_request_rejected' },
  service_request_started: { icon: 'bi-lightning-charge', label: 'Service request started', eventKey: 'events.service_request_started' },
  service_request_fulfilled: { icon: 'bi-check2-all', label: 'Service request fulfilled', eventKey: 'events.service_request_fulfilled' },
  service_request_cancelled: { icon: 'bi-slash-circle', label: 'Service request cancelled', eventKey: 'events.service_request_cancelled' },
  service_request_reopened: { icon: 'bi-arrow-counterclockwise', label: 'Service request reopened', eventKey: 'events.service_request_reopened' },
  service_request_message: { icon: 'bi-chat-left-text', label: 'Requester follow-up', eventKey: 'events.service_request_message' },
};

function timelineMetaLabel(list, id, fallback = '') {
  if (id === null || id === undefined || id === '') return fallback;
  return metaLabel(list, id, fallback);
}

/** Compose event prose from stable type + structured meta when possible. */
export function timelineEventMessage(item) {
  if (!item || typeof item !== 'object') return null;
  const meta = item.meta && typeof item.meta === 'object' ? item.meta : {};
  const type = String(item.type || '');
  const has = (key) => Object.prototype.hasOwnProperty.call(meta, key);
  const statusLabel = (id, list = 'statuses') => timelineMetaLabel(list, id, String(id ?? ''));
  const optional = (key, params) => tOptional(key, params);
  if (type === 'status_changed' && has('from') && has('to')) {
    const message = optional('timeline.status_changed', { from: statusLabel(meta.from), to: statusLabel(meta.to) });
    if (message !== null) return message;
  }
  if (type === 'priority_changed' && has('from') && has('to')) {
    const message = optional('timeline.priority_changed', { from: timelineMetaLabel('priorities', meta.from, String(meta.from)), to: timelineMetaLabel('priorities', meta.to, String(meta.to)) });
    if (message !== null) return message;
  }
  if (type === 'reopened' && has('from')) {
    const message = optional('timeline.reopened', { from: statusLabel(meta.from) });
    if (message !== null) return message;
  }
  if (type === 'cancelled' && has('from')) {
    const message = optional('timeline.cancelled', { from: statusLabel(meta.from) });
    if (message !== null) return message;
  }
  if (type === 'resolved' && meta.resolutionCode) {
    const message = optional('timeline.resolved', { code: timelineMetaLabel('resolutionCodes', meta.resolutionCode, String(meta.resolutionCode)) });
    if (message !== null) return message;
  }
  if (type === 'closed') {
    const message = optional('timeline.closed');
    if (message !== null) return message;
  }
  if (type === 'assigned' && has('toName')) {
    if (!meta.to) {
      const message = optional('timeline.unassigned');
      if (message !== null) return message;
    } else {
      const message = optional('timeline.assigned', { from: meta.fromName || meta.from || '', to: meta.toName || meta.to || '' });
      if (message !== null) return message;
    }
  }
  if (type === 'group_changed' && has('fromName') && has('toName')) {
    const message = optional('timeline.group_changed', { from: meta.fromName, to: meta.toName });
    if (message !== null) return message;
  }
  if (type === 'field_changed') {
    const field = String(meta.field || '');
    if (field === 'title' || field === 'description' || field === 'resolution') {
      const message = optional(`timeline.field.${field}`);
      if (message !== null) return message;
    }
    if (field === 'majorIncident' && typeof meta.to === 'boolean') {
      const message = optional(meta.to ? 'timeline.field.majorIncidentOn' : 'timeline.field.majorIncidentOff');
      if (message !== null) return message;
    }
    if (field === 'channel' && has('from') && has('to')) {
      const message = optional('timeline.field.channel', { from: timelineMetaLabel('channels', meta.from, String(meta.from)), to: timelineMetaLabel('channels', meta.to, String(meta.to)) });
      if (message !== null) return message;
    }
    if (field === 'category' && has('from') && has('to')) {
      const message = optional('timeline.field.category', { from: timelineMetaLabel('categories', meta.from, String(meta.from)), to: timelineMetaLabel('categories', meta.to, String(meta.to)) });
      if (message !== null) return message;
    }
    if (field === 'groupId' && has('fromName')) {
      const from = meta.fromName || meta.from || '';
      const message = meta.to ? optional('timeline.group_changed', { from, to: meta.toName || meta.to }) : optional('timeline.groupCleared', { from });
      if (message !== null) return message;
    }
  }
  if (type === 'service_request_created') {
    const message = meta.catalogueItemName
      ? optional('timeline.service_request_created_catalogue', { name: String(meta.catalogueItemName), version: meta.version ?? '' })
      : optional('timeline.service_request_created');
    if (message !== null) return message;
  }
  if (type === 'service_request_approval_requested') {
    const message = optional(meta.resubmitted ? 'timeline.service_request_approval_resubmitted' : 'timeline.service_request_approval_requested');
    if (message !== null) return message;
  }
  if (type === 'service_request_approved') {
    const message = optional(meta.selfApproved ? 'timeline.service_request_approved_self' : 'timeline.service_request_approved');
    if (message !== null) return message;
  }
  const simpleServiceRequestEvents = {
    service_request_rejected: 'timeline.service_request_rejected',
    service_request_started: 'timeline.service_request_started',
    service_request_fulfilled: 'timeline.service_request_fulfilled',
    service_request_cancelled: 'timeline.service_request_cancelled',
    service_request_reopened: 'timeline.service_request_reopened',
  };
  if (simpleServiceRequestEvents[type]) {
    const message = optional(simpleServiceRequestEvents[type]);
    if (message !== null) return message;
  }
  if (type === 'service_request_message' && has('body')) {
    const message = optional('timeline.service_request_message', { body: String(meta.body) });
    if (message !== null) return message;
  }
  if (type === 'sla_paused' && meta.domain === 'service_request') {
    const message = optional('timeline.service_request_sla_paused');
    if (message !== null) return message;
  }
  if (type === 'sla_resumed' && meta.domain === 'service_request') {
    const message = optional('timeline.service_request_sla_resumed');
    if (message !== null) return message;
  }
  if (type === 'customer_links_changed') {
    const message = optional('timeline.customer_links_changed');
    if (message !== null) return message;
  }
  if (type === 'project_pointer_changed') {
    const message = optional('timeline.project_pointer_changed');
    if (message !== null) return message;
  }
  if (type === 'change_preapproved' && has('templateName')) {
    const message = optional('timeline.change_preapproved', { name: String(meta.templateName), version: meta.templateVersion ?? '' });
    if (message !== null) return message;
  }
  if (type === 'change_preapproval_blocked' && has('freezeName')) {
    const message = optional('timeline.change_preapproval_blocked', { name: String(meta.freezeName || '') });
    if (message !== null) return message;
  }
  if ((type === 'privacy_erasure' || type === 'privacy_rectification' || type === 'privacy_restriction' || type === 'privacy_restriction_lifted') && has('reference')) {
    const message = optional(`timeline.${type}`, { reference: String(meta.reference) });
    if (message !== null) return message;
  }
  if (type === 'feedback_received' && has('score')) {
    const message = optional('timeline.feedback_received', { score: meta.score });
    if (message !== null) return message;
  }
  if (type === 'change_submitted' || type === 'change_started' || type === 'change_completed' || type === 'change_failed') {
    const key = `timeline.${type}`;
    const message = optional(key);
    if (message !== null) return message;
  }
  if (type === 'change_approved') {
    const message = optional('timeline.change_approved');
    if (message !== null) return message;
  }
  if ((type === 'change_rejected' || type === 'change_cancelled') && meta.reason) {
    const message = optional(`timeline.${type}`, { reason: String(meta.reason) });
    if (message !== null) return message;
  }
  if (type === 'sla_paused' && meta.status) {
    const message = optional('timeline.sla_paused', { status: statusLabel(meta.status, 'changeStatuses') });
    if (message !== null) return message;
  }
  if (type === 'sla_resumed') {
    const message = optional('timeline.sla_resumed');
    if (message !== null) return message;
  }
  return null;
}

export function toTimelineItem(item) {
  const tz = store.timezone();
  const now = store.nowMs();
  const isComment = item.kind === 'comment';
  const meta = EVENT_META[item.type] || { icon: 'bi-dot', label: t('ui.viewModels.update'), eventKey: 'events.update' };
  const fallbackTitle = isComment ? (item.visibility === 'internal' ? t('ui.viewModels.internalNote') : t('ui.viewModels.publicReply')) : meta.label;
  const titleKey = isComment ? (item.visibility === 'internal' ? 'events.comment.internal' : 'events.comment.public') : meta.eventKey;
  return {
    ...item,
    isComment,
    isInternalComment: isComment && item.visibility === 'internal',
    isInternalEvent: !isComment && item.visibility === 'internal',
    authorInitials: item.actorInitials || initials(item.actorName || 'System'),
    eventTitle: tOptional(titleKey) ?? fallbackTitle,
    message: isComment ? item.message : (timelineEventMessage(item) ?? item.message),
    actorRoleLabel: item.actorRole ? metaLabel('roles', item.actorRole, '') : '',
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
    requesterNotifyLabel: ticket.requester?.notifyRequester ? t('ui.viewModels.updateEmailsOn') : t('ui.viewModels.updateEmailsOff'),
  };
}

/** @param {import('../dto/definitions.js').UserDTO} user */
export function toUserRow(user) {
  const tz = store.timezone();
  return {
    ...user,
    createdLabel: formatDateTime(user.createdAt, tz, { dateOnly: true }),
    lastLoginLabel: user.lastLoginAt ? relativeTime(user.lastLoginAt, store.nowMs(), tz) : t('ui.viewModels.never'),
    groupNames: (user.groups || []).map((g) => g.name),
  };
}

/** @param {import('../dto/definitions.js').GroupDTO} group */
export function toGroupRow(group) {
  const tz = store.timezone();
  return {
    ...group,
    createdLabel: formatDateTime(group.createdAt, tz, { dateOnly: true }),
    memberSummary: t('ui.viewModels.groupMembers', { active: group.activeMemberCount, total: group.memberCount }),
    memberNames: (group.members || []).map((m) => m.name).join(', '),
  };
}

/** @param {import('../dto/definitions.js').RoutingRuleDTO} rule */
export function toRuleRow(rule) {
  const conditions = [];
  if (rule.category) conditions.push({ label: t('ui.viewModels.conditionCategory', { value: metaLabel('categories', rule.category, rule.category) }), icon: 'bi-tags' });
  if (rule.priority) conditions.push({ label: t('ui.viewModels.conditionPriority', { value: metaLabel('priorities', rule.priority, rule.priority) }), icon: 'bi-flag' });
  if (rule.channel) conditions.push({ label: t('ui.viewModels.conditionChannel', { value: metaLabel('channels', rule.channel, rule.channel) }), icon: 'bi-chat-square-text' });
  if (Array.isArray(rule.keywords) && rule.keywords.length) {
    conditions.push({ label: t('ui.viewModels.conditionKeywords', { value: rule.keywords.join(', ') }), icon: 'bi-search' });
  }
  return {
    ...rule,
    conditions,
    isCatchAll: conditions.length === 0,
    targetLabel: `${rule.groupName || t('ui.viewModels.missingGroup')}${rule.groupActive === false ? t('ui.viewModels.inactiveSuffix') : ''}`,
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
    ownerLabel: asset.ownerName || t('ui.viewModels.unassigned'),
    supportGroupLabel: asset.supportGroupName || t('ui.viewModels.noSupportGroup'),
    descriptionLabel: asset.description || t('ui.viewModels.noDescription'),
    goLiveLabel: asset.goLiveDate ? formatDateTime(`${asset.goLiveDate}T00:00:00Z`, tz, { dateOnly: true }) : '-',
    endOfSupportLabel: asset.endOfSupportDate ? formatDateTime(`${asset.endOfSupportDate}T00:00:00Z`, tz, { dateOnly: true }) : '-',
    reviewLabel: asset.reviewDate ? formatDateTime(`${asset.reviewDate}T00:00:00Z`, tz, { dateOnly: true }) : '-',
    licenseExpiryLabel: asset.licenseExpiry ? formatDateTime(`${asset.licenseExpiry}T00:00:00Z`, tz, { dateOnly: true }) : '-',
    decommissionedLabel: asset.decommissionedAt ? formatDateTime(asset.decommissionedAt, tz) : '-',
    decommissionedRelative: asset.decommissionedAt ? relativeTime(asset.decommissionedAt, now, tz) : '-',
    createdLabel: formatDateTime(asset.createdAt, tz, { dateOnly: true }),
    updatedLabel: relativeTime(asset.updatedAt, now, tz),
    updatedFull: formatDateTime(asset.updatedAt, tz),
    incidentSummary: asset.openIncidentCount > 0
      ? t('ui.viewModels.incidentSummaryOpen', { open: asset.openIncidentCount, total: asset.incidentCount })
      : t('ui.viewModels.incidentSummaryTotal', { total: asset.incidentCount }),
    typeClass: `tt-type-${asset.type}`,
    ciLabel: `${asset.ciNumber} - ${asset.name}`,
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
  const shortDateLabel = (iso) => (iso ? formatDateTime(iso, tz) : '-');
  // Planned change windows are entered and shown in UTC everywhere (forms,
  // overview, detail, collision checks and approvals).
  const utcLabel = (iso) => formatDateTime(iso, 'UTC');
  return {
    ...change,
    scope: change.scope || 'full',
    plannedStartLabel: utcLabel(change.plannedStart),
    plannedEndLabel: utcLabel(change.plannedEnd),
    windowLabel: `${utcLabel(change.plannedStart)} -> ${utcLabel(change.plannedEnd)}`,
    createdLabel: dateLabel(change.createdAt),
    updatedLabel: relativeTime(change.updatedAt, now, tz),
    submittedLabel: shortDateLabel(change.submittedAt),
    decidedLabel: shortDateLabel(change.decidedAt),
    startedLabel: shortDateLabel(change.startedAt),
    actualEndLabel: shortDateLabel(change.actualEndAt),
    cancelledLabel: shortDateLabel(change.cancelledAt),
    assetNames: (change.assets || []).map((asset) => `${asset.ciNumber} - ${asset.name}`),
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
  const utcLabel = (iso) => (iso ? formatDateTime(iso, 'UTC') : '-');
  const linkedChanges = Array.isArray(release.linkedChanges) ? release.linkedChanges : [];
  return {
    ...release,
    plannedStartLabel: utcLabel(release.plannedStart),
    plannedEndLabel: utcLabel(release.plannedEnd),
    windowLabel: `${utcLabel(release.plannedStart)} -> ${utcLabel(release.plannedEnd)}`,
    actualStartLabel: utcLabel(release.actualStart),
    actualEndLabel: utcLabel(release.actualEnd),
    createdLabel: formatDateTime(release.createdAt, tz),
    updatedLabel: relativeTime(release.updatedAt, now, tz),
    linkedChanges: linkedChanges.map((change) => ({
      ...change,
      windowLabel: `${utcLabel(change.plannedStart)} -> ${utcLabel(change.plannedEnd)}`,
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
    sentLabel: message.sentAt ? formatDateTime(message.sentAt, tz) : '-',
    canRetry: message.status !== 'sent',
  };
}
