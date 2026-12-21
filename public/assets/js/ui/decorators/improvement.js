import { badgeDescriptor, humanize } from './helpers.js';

const PIR_STATUS = {
  draft: ['Draft', 'secondary', 'bi-pencil'],
  in_review: ['In review', 'info', 'bi-eye'],
  published: ['Published', 'success', 'bi-check-circle'],
  closed: ['Closed', 'secondary', 'bi-archive'],
};

const ACTION_STATUS = {
  open: ['warning', 'bi-circle'],
  in_progress: ['info', 'bi-arrow-repeat'],
  done: ['success', 'bi-check-circle-fill'],
  cancelled: ['secondary', 'bi-slash-circle'],
};

export function improvementScoreBadge(score) {
  if (!score) return badgeDescriptor({ label: 'No score', labelKey: 'domain.improvement.score.none', tone: 'secondary', icon: 'bi-dash' });
  const numeric = Number(score);
  const tone = numeric >= 4 ? 'success' : numeric === 3 ? 'warning' : 'danger';
  return badgeDescriptor({ label: `${score} / 5`, tone, icon: 'bi-star-fill' });
}

export function improvementPirStatusBadge(status) {
  const key = String(status || '');
  const [label, tone, icon] = PIR_STATUS[key] || [humanize(key), 'secondary', 'bi-question'];
  return badgeDescriptor({ label, labelKey: `domain.improvement.pir.${key}`, tone, icon });
}

export function improvementActionStatusBadge(status) {
  const key = String(status || '');
  const [tone, icon] = ACTION_STATUS[key] || ['secondary', 'bi-question'];
  return badgeDescriptor({ label: humanize(key), labelKey: `domain.improvement.action.${key}`, tone, icon });
}

export function improvementActionPriorityBadge(priority) {
  const key = String(priority || 'medium');
  const tone = key === 'high' ? 'danger' : key === 'low' ? 'secondary' : 'warning';
  return badgeDescriptor({ label: humanize(key), labelKey: `domain.priority.${key}`, tone, icon: 'bi-flag' });
}
