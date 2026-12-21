import { badgeDescriptor } from './helpers.js';
import { tOptional } from '../../i18n/messages.js';

export const PRIVACY_REQUEST_STATUSES = ['submitted', 'identity_pending', 'verified', 'in_progress', 'awaiting_requester', 'completed', 'rejected', 'withdrawn'];
const STATUS_TONES = {
  submitted: 'secondary', identity_pending: 'warning', verified: 'info', in_progress: 'primary',
  awaiting_requester: 'warning', completed: 'success', rejected: 'danger', withdrawn: 'secondary',
};

export function privacyRequestStatusLabel(status) {
  const key = String(status || 'submitted');
  const fallback = key.replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase());
  return tOptional(`domain.privacy.status.${key}`) ?? fallback;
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
