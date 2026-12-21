import { catalogOrRowBadge } from './helpers.js';

export function assetTypeBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'assetTypes',
    id: row?.type,
    prefix: 'type',
    labelKeyPrefix: 'domain.asset.type',
    fallbackLabel: 'Configuration item',
    fallbackIcon: 'bi-hdd-stack',
  });
}

export function assetLifecycleBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'assetLifecycleStatuses',
    id: row?.lifecycleStatus,
    prefix: 'lifecycle',
    labelKeyPrefix: 'domain.asset.lifecycle',
    fallbackLabel: 'Unknown',
    fallbackIcon: 'bi-circle',
  });
}

export function assetCriticalityBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'criticalities',
    id: row?.criticality,
    prefix: 'criticality',
    labelKeyPrefix: 'domain.priority',
    fallbackLabel: 'Medium',
    fallbackIcon: 'bi-activity',
  });
}
