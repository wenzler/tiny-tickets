import { badgeDescriptor, humanize } from './helpers.js';

const FALLBACK_TONES = { queued: 'warning', leased: 'info', sent: 'success', failed: 'danger', draft: 'secondary' };

export function outboxStatusBadge(row) {
  const status = String(row?.status || 'queued');
  const icon = status === 'sent' ? 'bi-check2-circle'
    : status === 'failed' ? 'bi-exclamation-octagon'
      : status === 'leased' ? 'bi-send'
        : status === 'draft' ? 'bi-pencil'
          : 'bi-hourglass-split';
  return badgeDescriptor({
    label: row?.statusLabel || humanize(status),
    tone: row?.statusColor || FALLBACK_TONES[status] || 'secondary',
    icon: row?.statusIcon || icon,
  });
}
