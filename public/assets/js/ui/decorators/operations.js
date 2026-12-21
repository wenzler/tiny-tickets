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

export function severityBadge(severity, labelOverride = null) {
  const key = String(severity || 'unknown');
  return badgeDescriptor({
    label: labelOverride || humanize(key),
    tone: SEVERITY_TONES[key] || 'secondary',
    icon: 'bi-shield-exclamation',
  });
}

export function criticalityBadge(criticality, { label = null, icon = 'bi-exclamation-diamond' } = {}) {
  const key = String(criticality || 'medium');
  return badgeDescriptor({
    label: label || humanize(key),
    tone: CRITICALITY_TONES[key] || 'secondary',
    icon,
  });
}

export function workflowStatusBadge(status, { label = null, tone = null, icon = 'bi-circle' } = {}) {
  const key = String(status || '');
  return badgeDescriptor({
    label: label || humanize(key) || 'Unknown',
    tone: tone || WORKFLOW_TONES[key] || 'secondary',
    icon,
  });
}

const PRIORITY_TONES = { critical: 'danger', high: 'danger', urgent: 'danger', medium: 'warning', low: 'secondary', lowest: 'secondary' };

export function priorityBadge(priority, { label = null, icon = 'bi-flag' } = {}) {
  const key = String(priority || 'medium');
  return badgeDescriptor({
    label: label || humanize(key),
    tone: PRIORITY_TONES[key] || 'secondary',
    icon,
  });
}
