import { badgeDescriptor, humanize } from './helpers.js';

export function problemStatusBadge(row) {
  const status = String(row?.status || '');
  const tone = status === 'known_error' ? 'warning'
    : status === 'resolved' || status === 'closed' ? 'success'
      : status === 'cancelled' ? 'secondary'
        : 'info';
  return {
    ...badgeDescriptor({
      label: humanize(status) || 'Unknown',
      tone,
      icon: 'bi-life-preserver',
    }),
    labelKey: status ? `domain.problem.status.${status}` : null,
  };
}
