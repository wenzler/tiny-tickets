import * as incidents from './incidents.js';
import * as changes from './changes.js';
import * as assets from './assets.js';
import * as projects from './projects.js';
import * as sales from './sales.js';

/** Named cell renderers available to table column descriptors. */
export const DECORATORS = {
  'incident.status': (_value, row) => incidents.incidentStatusBadge(row),
  'incident.priority': (_value, row) => incidents.incidentPriorityBadge(row),
  'change.type': (_value, row) => changes.changeTypeBadge(row),
  'change.status': (_value, row) => changes.changeStatusBadge(row),
  'change.risk': (_value, row) => changes.changeRiskBadge(row),
  'release.status': (_value, row) => changes.releaseStatusBadge(row),
  'asset.type': (_value, row) => assets.assetTypeBadge(row),
  'asset.lifecycle': (_value, row) => assets.assetLifecycleBadge(row),
  'asset.criticality': (_value, row) => assets.assetCriticalityBadge(row),
  'project.status': (_value, row) => projects.projectStatusBadge(row),
  'project.type': (_value, row) => projects.projectTypeBadge(row),
  'workItem.status': (_value, row) => projects.workItemStatusBadge(row),
  'workItem.type': (_value, row) => projects.workItemTypeBadge(row),
  'workItem.priority': (_value, row) => projects.workItemPriorityBadge(row),
  'saleSail.leadStatus': (_value, row) => sales.saleSailLeadStatusBadge(row),
  'saleSail.leadRating': (_value, row) => sales.saleSailLeadRatingBadge(row),
  'saleSail.stage': (_value, row) => sales.saleSailStageBadge(row),
  'saleSail.offerStatus': (_value, row) => sales.saleSailOfferStatusBadge(row),
};

export {
  incidents,
  changes,
  assets,
  projects,
  sales,
};
