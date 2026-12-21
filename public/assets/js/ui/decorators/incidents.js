import { badgeDescriptor, catalogOrRowBadge } from './helpers.js';

export function incidentStatusBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'statuses',
    id: row?.status,
    prefix: 'status',
    fallbackLabel: 'Unknown',
    fallbackIcon: 'bi-circle',
  });
}

export function incidentPriorityBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'priorities',
    id: row?.priority,
    prefix: 'priority',
    fallbackLabel: 'Medium',
    fallbackIcon: 'bi-flag',
  });
}

export function majorIncidentBadge() {
  return badgeDescriptor({ label: 'Major incident', tone: 'danger', icon: 'bi-exclamation-octagon-fill' });
}
