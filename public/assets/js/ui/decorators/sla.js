import { badgeDescriptor } from './helpers.js';

const STATE = {
  pending: ['Running', 'info', 'bi-hourglass-split'],
  met: ['Met', 'success', 'bi-check-circle'],
  breached: ['Breached', 'danger', 'bi-exclamation-octagon'],
  cancelled: ['Cancelled', 'secondary', 'bi-slash-circle'],
  not_applicable: ['Not applicable', 'secondary', 'bi-dash-circle'],
};

export function slaStateBadge(state, { label = null, icon = null } = {}) {
  const key = String(state || 'pending');
  const [defaultLabel, tone, defaultIcon] = STATE[key] || [String(state || '—'), 'info', 'bi-hourglass-split'];
  return badgeDescriptor({ label: label === null ? defaultLabel : label, tone, icon: icon || defaultIcon });
}
