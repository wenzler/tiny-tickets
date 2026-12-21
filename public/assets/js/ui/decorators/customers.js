import { badgeDescriptor, humanize } from './helpers.js';

export function customerOrganisationStatusBadge(status) {
  const key = String(status || 'active');
  const tone = key === 'active' ? 'success' : key === 'draft' ? 'info' : key === 'expired' ? 'warning' : 'secondary';
  return badgeDescriptor({
    label: humanize(key),
    tone,
    icon: key === 'active' ? 'bi-check-circle' : 'bi-dash-circle',
  });
}
