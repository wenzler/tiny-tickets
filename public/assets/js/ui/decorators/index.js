import * as incidents from './incidents.js';
import * as changes from './changes.js';
import * as assets from './assets.js';
import * as projects from './projects.js';
import * as sales from './sales.js';
import * as drawer from './drawer.js';
import * as improvement from './improvement.js';
import * as knowledge from './knowledge.js';
import * as notifications from './notifications.js';
import * as operations from './operations.js';
import * as workPlaza from './work-plaza.js';
import * as privacy from './privacy.js';
import * as problems from './problems.js';
import * as customers from './customers.js';
import * as serviceRequests from './service-requests.js';
import * as skywriter from './skywriter.js';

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
  'drawer.workflowStatus': (_value, row) => drawer.drawerWorkflowStatusBadge(row?.status ?? row),
  'drawer.manifestStatus': (_value, row) => drawer.drawerManifestStatusBadge(row?.status ?? row),
  'knowledge.audience': (_value, row) => knowledge.knowledgeAudienceBadge(row),
  'outbox.status': (_value, row) => notifications.outboxStatusBadge(row),
  'outbox.kind': (_value, row) => notifications.outboxKindBadge(row),
  'operations.severity': (_value, row) => operations.severityBadge(row?.severity ?? row),
  'operations.criticality': (_value, row) => operations.criticalityBadge(row?.criticality ?? row),
  'operations.status': (_value, row) => operations.workflowStatusBadge(row?.status ?? row),
  'workPlaza.requestStatus': (_value, row) => workPlaza.workPlazaRequestStatusBadge(row),
  'privacy.status': (_value, row) => privacy.privacyRequestStatusBadge(row?.status ?? row),
  'problem.status': (_value, row) => problems.problemStatusBadge(row),
  'customer.status': (_value, row) => customers.customerOrganisationStatusBadge(row?.status ?? row),
  'improvement.pirStatus': (_value, row) => improvement.improvementPirStatusBadge(row?.status ?? row),
  'improvement.actionStatus': (_value, row) => improvement.improvementActionStatusBadge(row?.status ?? row),
  'improvement.priority': (_value, row) => improvement.improvementActionPriorityBadge(row?.priority ?? row),
  'knowledge.status': (_value, row) => knowledge.knowledgeStatusBadge(row?.status ?? row),
  'serviceRequest.status': (_value, row) => serviceRequests.serviceRequestStatusBadge(row?.status ?? row),
  'release.outcome': (_value, row) => changes.releaseOutcomeBadge(row),
  'release.verification': (_value, row) => changes.releaseVerificationBadge(row),
  'sprint.status': (_value, row) => projects.sprintStatusBadge(row),
  'saleSail.companyStatus': (_value, row) => sales.saleSailCompanyStatusBadge(row),
  'saleSail.contractStatus': (_value, row) => sales.saleSailContractStatusBadge(row),
  'skywriter.status': (_value, row) => skywriter.skywriterStatusBadgeDescriptor(row?.status ?? row, row?.statusLabel ?? ''),
};

export {
  incidents,
  changes,
  assets,
  projects,
  sales,
  drawer,
  improvement,
  knowledge,
  notifications,
  operations,
  workPlaza,
  privacy,
  problems,
  customers,
  serviceRequests,
  skywriter,
};
