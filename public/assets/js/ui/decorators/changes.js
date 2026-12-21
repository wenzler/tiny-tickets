import { catalogOrRowBadge } from './helpers.js';

export function changeTypeBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'changeTypes',
    id: row?.type,
    prefix: 'type',
    fallbackLabel: 'Change',
    fallbackTone: 'primary',
    fallbackIcon: 'bi-arrow-left-right',
  });
}

export function changeStatusBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'changeStatuses',
    id: row?.status,
    prefix: 'status',
    fallbackLabel: 'Unknown',
    fallbackIcon: 'bi-circle',
  });
}

export function changeRiskBadge(row) {
  const descriptor = catalogOrRowBadge(row, {
    listName: 'changeRisks',
    id: row?.risk,
    prefix: 'risk',
    fallbackLabel: 'Medium',
    fallbackIcon: 'bi-shield-exclamation',
  });
  return { ...descriptor, label: `Risk: ${descriptor.label}` };
}

export function releaseStatusBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'releaseStatuses',
    id: row?.status,
    prefix: 'status',
    fallbackLabel: 'Planned',
    fallbackIcon: 'bi-calendar2-plus',
  });
}
