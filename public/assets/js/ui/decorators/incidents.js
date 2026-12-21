import { badgeDescriptor, catalogOrRowBadge } from './helpers.js';

export function incidentStatusBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'statuses',
    id: row?.status,
    prefix: 'status',
    labelKeyPrefix: 'domain.incident.status',
    fallbackLabel: 'Unknown',
    fallbackIcon: 'bi-circle',
  });
}

export function incidentPriorityBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'priorities',
    id: row?.priority,
    prefix: 'priority',
    labelKeyPrefix: 'domain.incident.priority',
    fallbackLabel: 'Medium',
    fallbackIcon: 'bi-flag',
  });
}

export function majorIncidentBadge() {
  return badgeDescriptor({ label: 'Major incident', labelKey: 'domain.majorIncident', tone: 'danger', icon: 'bi-exclamation-octagon-fill' });
}

const MAJOR_STATUS = {
  declared: ['Declared', 'danger', 'bi-exclamation-octagon-fill'],
  monitoring: ['Monitoring', 'warning', 'bi-exclamation-octagon-fill'],
  resolving: ['Resolving', 'info', 'bi-exclamation-octagon-fill'],
  resolved: ['Resolved', 'success', 'bi-exclamation-octagon-fill'],
};
const MAJOR_VISIBILITY = {
  public: ['Public', 'info', 'bi-broadcast'],
  stakeholder: ['Stakeholder', 'primary', 'bi-people'],
  internal: ['Internal only', 'secondary', 'bi-lock'],
};

export function majorStatusBadge(panel) {
  const status = String(panel?.majorStatus || 'declared');
  const [label, tone, icon] = MAJOR_STATUS[status] || [String(status || 'Declared'), 'danger', 'bi-exclamation-octagon-fill'];
  return badgeDescriptor({ label: panel?.majorStatusLabel || label, tone, icon });
}

export function majorUpdateVisibilityBadge(update) {
  const visibility = String(update?.visibility || 'public');
  const [label, tone, icon] = MAJOR_VISIBILITY[visibility] || [String(visibility || 'Public'), 'secondary', 'bi-broadcast'];
  return badgeDescriptor({ label: update?.visibilityLabel || label, tone, icon });
}
