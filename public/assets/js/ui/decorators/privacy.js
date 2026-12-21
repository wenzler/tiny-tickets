import { badgeDescriptor } from './helpers.js';

export const PRIVACY_REQUEST_STATUSES = ['submitted', 'identity_pending', 'verified', 'in_progress', 'awaiting_requester', 'completed', 'rejected', 'withdrawn'];
const STATUS_TONES = {
  submitted: 'secondary', identity_pending: 'warning', verified: 'info', in_progress: 'primary',
  awaiting_requester: 'warning', completed: 'success', rejected: 'danger', withdrawn: 'secondary',
};

export function privacyRequestStatusLabel(status) {
  return String(status || 'submitted').replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase());
}

export function privacyRequestStatusBadge(status) {
  const key = String(status || 'submitted');
  return badgeDescriptor({
    label: privacyRequestStatusLabel(key),
    labelKey: `domain.privacy.status.${key}`,
    tone: STATUS_TONES[key] || 'secondary',
    icon: 'bi-shield-check',
  });
}
