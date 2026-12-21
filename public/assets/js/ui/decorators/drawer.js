import { badgeDescriptor, humanize } from './helpers.js';

const WORKFLOW = {
  draft: ['Draft', 'secondary', 'bi-pencil'],
  in_review: ['In review', 'warning', 'bi-hourglass-split'],
  approved: ['Approved', 'info', 'bi-check2-circle'],
  published: ['Published', 'success', 'bi-globe2'],
  changes_requested: ['Changes requested', 'danger', 'bi-arrow-counterclockwise'],
  superseded: ['Superseded', 'secondary', 'bi-archive'],
};

const MANIFEST = {
  active: ['Active', 'success', 'bi-patch-check'],
  superseded: ['Superseded', 'secondary', 'bi-archive'],
  revoked: ['Revoked', 'danger', 'bi-slash-circle'],
};

export function drawerWorkflowStatusBadge(status, label = null) {
  const key = String(status || 'draft');
  const [defaultLabel, tone, icon] = WORKFLOW[key] || [humanize(key), 'secondary', 'bi-circle'];
  return badgeDescriptor({ label: label || defaultLabel, labelKey: WORKFLOW[key] ? `domain.drawer.workflow.${key}` : null, tone, icon });
}

export function drawerManifestStatusBadge(status) {
  const key = String(status || 'unknown');
  const [label, tone, icon] = MANIFEST[key] || [humanize(key), 'secondary', 'bi-circle'];
  return badgeDescriptor({ label, labelKey: MANIFEST[key] ? `domain.drawer.manifest.${key}` : null, tone, icon });
}

const CONNECTOR_TYPES = {
  jira: ['Jira', 'primary', 'bi-kanban'],
  http_json: ['HTTP JSON', 'info', 'bi-braces'],
  html: ['HTML', 'secondary', 'bi-code-slash'],
};

export function drawerConnectorTypeBadge(type) {
  const [label, tone, icon] = CONNECTOR_TYPES[type] || [String(type || 'connector'), 'secondary', 'bi-plug'];
  return badgeDescriptor({ label, labelKey: CONNECTOR_TYPES[type] ? `domain.drawer.connector.${type}` : null, tone, icon });
}
