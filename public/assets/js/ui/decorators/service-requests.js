import { badgeDescriptor, humanize } from './helpers.js';

const STATUS_TONES = { fulfilled: 'success', rejected: 'danger', cancelled: 'secondary', approved: 'info', in_progress: 'warning', new: 'primary' };

export function serviceRequestStatusBadge(status, labelOverride = null) {
  const key = String(status || 'new');
  return badgeDescriptor({
    label: labelOverride || humanize(key),
    labelKey: labelOverride ? null : `domain.serviceRequest.status.${key}`,
    tone: STATUS_TONES[key] || 'primary',
    icon: 'bi-cart-check',
  });
}
