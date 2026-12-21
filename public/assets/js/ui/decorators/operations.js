import { badgeDescriptor, humanize } from './helpers.js';

const SEVERITY_TONES = { high: 'danger', critical: 'danger', medium: 'warning', low: 'info' };
const CRITICALITY_TONES = { critical: 'danger', high: 'warning', medium: 'info', low: 'secondary' };
const WORKFLOW_TONES = {
  new: 'info', assigned: 'info', in_progress: 'primary', on_hold: 'warning', resolved: 'success', closed: 'secondary', cancelled: 'secondary',
  draft: 'secondary', submitted: 'info', approved: 'success', rejected: 'danger', completed: 'success', failed: 'danger',
  identified: 'info', known_error: 'warning', open: 'warning', fulfilled: 'success', archived: 'secondary', in_review: 'info',
  published: 'success', active: 'success', inactive: 'secondary', planned: 'secondary', ready: 'success', deploying: 'info', deployed: 'success',
  rolled_back: 'danger', verified: 'info', awaiting_requester: 'warning', rejected: 'danger', withdrawn: 'secondary',
};

const SEVERITY_KEYS = new Set(['critical', 'high', 'medium', 'low']);
const PRIORITY_KEYS = new Set(['critical', 'high', 'medium', 'low']);
const WORKFLOW_KEYS = new Set([...Object.keys(WORKFLOW_TONES), 'pending']);

export function severityBadge(severity, labelOverride = null) {
  const key = String(severity || 'unknown');
  return badgeDescriptor({
    label: labelOverride || humanize(key),
    labelKey: !labelOverride && SEVERITY_KEYS.has(key) ? `domain.severity.${key}` : null,
    tone: SEVERITY_TONES[key] || 'secondary',
    icon: 'bi-shield-exclamation',
  });
}

export function criticalityBadge(criticality, { label = null, icon = 'bi-exclamation-diamond' } = {}) {
  const key = String(criticality || 'medium');
  return badgeDescriptor({
    label: label || humanize(key),
    labelKey: !label && PRIORITY_KEYS.has(key) ? `domain.priority.${key}` : null,
    tone: CRITICALITY_TONES[key] || 'secondary',
    icon,
  });
}

export function workflowStatusBadge(status, { label = null, tone = null, icon = 'bi-circle' } = {}) {
  const key = String(status || '');
  return badgeDescriptor({
    label: label || humanize(key) || 'Unknown',
    labelKey: !label && WORKFLOW_KEYS.has(key) ? `domain.workflow.status.${key}` : null,
    tone: tone || WORKFLOW_TONES[key] || 'secondary',
    icon,
  });
}

const PRIORITY_TONES = { critical: 'danger', high: 'danger', urgent: 'danger', medium: 'warning', low: 'secondary', lowest: 'secondary' };

export function priorityBadge(priority, { label = null, icon = 'bi-flag' } = {}) {
  const key = String(priority || 'medium');
  return badgeDescriptor({
    label: label || humanize(key),
    labelKey: !label && PRIORITY_KEYS.has(key) ? `domain.priority.${key}` : null,
    tone: PRIORITY_TONES[key] || 'secondary',
    icon,
  });
}
