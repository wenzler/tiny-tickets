import { badgeDescriptor, humanize } from './helpers.js';

const REQUEST_STATUS_TONES = { new: 'warning', approved: 'info', in_progress: 'warning', fulfilled: 'success', rejected: 'danger', cancelled: 'secondary' };

export function workPlazaRequestStatusBadge(row) {
  const status = String(row?.status || 'new');
  return badgeDescriptor({
    label: row?.statusLabel || humanize(status),
    tone: REQUEST_STATUS_TONES[status] || 'primary',
    icon: 'bi-cart-check',
  });
}
