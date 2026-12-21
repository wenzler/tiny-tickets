import { badgeDescriptor, catalogOrRowBadge, humanize } from './helpers.js';

export function projectStatusBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'projectStatuses',
    id: row?.status,
    prefix: 'status',
    labelKeyPrefix: 'domain.project.status',
    fallbackLabel: 'Active',
    fallbackTone: 'success',
    fallbackIcon: 'bi-play-circle',
  });
}

export function projectTypeBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'projectTypes',
    id: row?.type,
    prefix: 'type',
    labelKeyPrefix: 'domain.project.type',
    fallbackLabel: 'Project',
    fallbackTone: 'primary',
    fallbackIcon: 'bi-kanban',
  });
}

export function workItemStatusBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'workItemStatuses',
    id: row?.status,
    prefix: 'status',
    labelKeyPrefix: 'domain.workItem.status',
    fallbackLabel: 'Backlog',
    fallbackIcon: 'bi-circle',
  });
}

export function workItemTypeBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'workItemTypes',
    id: row?.type,
    prefix: 'type',
    labelKeyPrefix: 'domain.workItem.type',
    fallbackLabel: 'Item',
    fallbackIcon: 'bi-check2-square',
  });
}

export function workItemPriorityBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'priorities',
    id: row?.priority,
    prefix: 'priority',
    labelKeyPrefix: 'domain.priority',
    fallbackLabel: 'Medium',
    fallbackIcon: 'bi-flag',
  });
}

export function workItemKindBadge(kind, label = '') {
  return badgeDescriptor({ label: label || String(kind || 'Item'), tone: kind === 'action_item' ? 'warning' : 'secondary', icon: 'bi-journal-text' });
}

const CEREMONY_KIND = {
  discussion: ['Discussion', 'info', 'bi-chat-dots'],
  notes: ['Notes', 'secondary', 'bi-journal-text'],
  checklist: ['Checklist', 'primary', 'bi-list-check'],
  vote: ['Vote', 'warning', 'bi-hand-thumbs-up'],
  estimate: ['Refine & estimate', 'success', 'bi-diamond'],
  decision: ['Decision', 'primary', 'bi-signpost-split'],
};
const STANDUP_STATUS = {
  planned: ['Planned', 'secondary', 'bi-hourglass'],
  active: ['In progress', 'primary', 'bi-broadcast'],
  completed: ['Round complete', 'success', 'bi-check2-circle'],
  closed: ['Closed', 'secondary', 'bi-lock'],
};
const PRINCE2_TONES = {
  tolerance: { within: 'success', warning: 'warning', exceeded: 'danger' },
  product: { draft: 'secondary', in_review: 'info', approved: 'success', baselined: 'primary', closed: 'secondary' },
  register: { open: 'warning', in_progress: 'info', deferred: 'secondary', closed: 'secondary', realised: 'success' },
  decision: { pending: 'warning', approved: 'success', rejected: 'danger', deferred: 'secondary' },
};
const PRINCE2_DEFAULT_ICONS = {
  tolerance: { within: 'bi-check-circle', warning: 'bi-exclamation-triangle', exceeded: 'bi-exclamation-octagon' },
  product: null,
  register: null,
  decision: 'bi-signpost-split',
};

export function ceremonyKindBadge(kind) {
  const key = String(kind || 'step');
  const [label, tone, icon] = CEREMONY_KIND[key] || [humanize(key), 'secondary', 'bi-circle'];
  return badgeDescriptor({ label, labelKey: `catalog.projects.ceremonyKind.${key}`, tone, icon });
}

export function standupStatusBadge(status) {
  const key = String(status || 'planned');
  const [label, tone, icon] = STANDUP_STATUS[key] || STANDUP_STATUS.planned;
  return badgeDescriptor({ label, labelKey: `catalog.projects.standupStatus.${key}`, tone, icon });
}

const PRINCE2_STATUS_KEYS = ['within', 'warning', 'exceeded', 'draft', 'in_review', 'approved', 'baselined', 'closed', 'open', 'in_progress', 'deferred', 'realised', 'pending', 'rejected'];

export function prince2StatusBadge(kind, status, labelOverride = null) {
  const key = String(status || '');
  const tones = PRINCE2_TONES[kind] || {};
  const icons = PRINCE2_DEFAULT_ICONS[kind];
  const icon = typeof icons === 'string' ? icons : (icons && icons[key]) || null;
  return badgeDescriptor({
    label: labelOverride || humanize(key),
    labelKey: PRINCE2_STATUS_KEYS.includes(key) ? `domain.prince2.status.${key}` : null,
    tone: tones[key] || 'secondary',
    icon,
  });
}

export function sprintStatusBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'sprintStatuses',
    id: row?.status,
    prefix: 'status',
    labelKeyPrefix: 'domain.sprint.status',
    fallbackLabel: 'Planned',
    fallbackTone: 'secondary',
    fallbackIcon: 'bi-calendar',
  });
}
