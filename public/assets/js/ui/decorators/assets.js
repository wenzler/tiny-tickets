import { catalogOrRowBadge } from './helpers.js';

export function assetTypeBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'assetTypes',
    id: row?.type,
    prefix: 'type',
    fallbackLabel: 'Configuration item',
    fallbackIcon: 'bi-hdd-stack',
  });
}

export function assetLifecycleBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'assetLifecycleStatuses',
    id: row?.lifecycleStatus,
    prefix: 'lifecycle',
    fallbackLabel: 'Unknown',
    fallbackIcon: 'bi-circle',
  });
}

export function assetCriticalityBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'criticalities',
    id: row?.criticality,
    prefix: 'criticality',
    fallbackLabel: 'Medium',
    fallbackIcon: 'bi-activity',
  });
}
