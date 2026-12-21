import { badgeDescriptor, catalogOrRowBadge } from './helpers.js';

export function projectStatusBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'projectStatuses',
    id: row?.status,
    prefix: 'status',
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
    fallbackLabel: 'Backlog',
    fallbackIcon: 'bi-circle',
  });
}

export function workItemTypeBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'workItemTypes',
    id: row?.type,
    prefix: 'type',
    fallbackLabel: 'Item',
    fallbackIcon: 'bi-check2-square',
  });
}

export function workItemPriorityBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'projectPriorities',
    id: row?.priority,
    prefix: 'priority',
    fallbackLabel: 'Medium',
    fallbackIcon: 'bi-flag',
  });
}

export function workItemKindBadge(kind, label = '') {
  return badgeDescriptor({ label: label || String(kind || 'Item'), tone: kind === 'action_item' ? 'warning' : 'secondary', icon: 'bi-journal-text' });
}
