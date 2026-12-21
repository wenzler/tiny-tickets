import { badgeDescriptor, humanize } from './helpers.js';

export function problemStatusBadge(row) {
  const status = String(row?.status || '');
  const tone = status === 'known_error' ? 'warning'
    : status === 'resolved' || status === 'closed' ? 'success'
      : status === 'cancelled' ? 'secondary'
        : 'info';
  return {
    ...badgeDescriptor({
      label: row?.statusLabel || humanize(status) || 'Unknown',
      tone: row?.statusColor || tone,
      icon: row?.statusIcon || 'bi-life-preserver',
    }),
    labelKey: status ? `domain.problem.status.${status}` : null,
  };
}
