import { badgeDescriptor } from './helpers.js';

const STATE = {
  pending: ['Running', 'info', 'bi-hourglass-split', 'ui.ticketDetailWidgets.slaStateRunning'],
  met: ['Met', 'success', 'bi-check-circle', 'ui.ticketDetailWidgets.slaStateMet'],
  breached: ['Breached', 'danger', 'bi-exclamation-octagon', 'ui.ticketDetailWidgets.slaStateBreached'],
  cancelled: ['Cancelled', 'secondary', 'bi-slash-circle', 'ui.ticketDetailWidgets.slaStateCancelled'],
  not_applicable: ['Not applicable', 'secondary', 'bi-dash-circle', 'ui.ticketDetailWidgets.slaStateNotApplicable'],
};

export function slaStateBadge(state, { label = null, icon = null } = {}) {
  const key = String(state || 'pending');
  const [defaultLabel, tone, defaultIcon, labelKey] = STATE[key] || [String(state || '-'), 'info', 'bi-hourglass-split', null];
  return badgeDescriptor({ label: label === null ? defaultLabel : label, labelKey: label === null ? labelKey : null, tone, icon: icon || defaultIcon });
}
