import { badgeDescriptor, catalogOrRowBadge } from './helpers.js';

export function changeTypeBadge(row) {
  return catalogOrRowBadge(row, {
    listName: 'changeTypes',
    id: row?.type,
    prefix: 'type',
    labelKeyPrefix: 'domain.change.type',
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
    labelKeyPrefix: 'domain.change.status',
    fallbackLabel: 'Unknown',
    fallbackIcon: 'bi-circle',
  });
}

export function changeRiskBadge(row) {
  const descriptor = catalogOrRowBadge(row, {
    listName: 'changeRisks',
    id: row?.risk,
    prefix: 'risk',
    labelKeyPrefix: 'domain.change.risk',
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
    labelKeyPrefix: 'domain.release.status',
    fallbackLabel: 'Planned',
    fallbackIcon: 'bi-calendar2-plus',
  });
}

const OUTCOME_LABELS = {
  deployed: 'Deployed',
  rolled_back: 'Rolled back',
  failed: 'Failed and rolled back',
};

export function releaseOutcomeLabel(outcome) {
  const key = String(outcome || '');
  return OUTCOME_LABELS[key] || (key ? key.replace(/_/g, ' ') : '');
}

export function releaseOutcomeBadge(row) {
  const outcome = String(row?.outcome || '');
  const label = releaseOutcomeLabel(outcome);
  if (!label) return null;
  const success = outcome === 'deployed';
  return badgeDescriptor({
    label,
    tone: success ? 'success' : 'danger',
    icon: success ? 'bi-check2-circle' : 'bi-arrow-counterclockwise',
  });
}

const VERIFICATION_LABELS = {
  verified: 'Verified',
  failed: 'Verification failed',
  not_verified: 'Not verified',
};

export function releaseVerificationLabel(result) {
  const key = String(result || '');
  return VERIFICATION_LABELS[key] || key;
}

export function releaseVerificationBadge(row) {
  const result = String(row?.verificationResult || '');
  const label = releaseVerificationLabel(result);
  if (!label) return null;
  return badgeDescriptor({
    label: `Verification: ${label}`,
    tone: result === 'verified' ? 'success' : 'danger',
    icon: 'bi-patch-check',
  });
}

export function changeWindowTypeBadge(windowType, labelOverride = null) {
  const freeze = String(windowType) === 'freeze';
  return badgeDescriptor({
    label: labelOverride || (freeze ? 'Freeze' : 'Maintenance'),
    labelKey: labelOverride ? null : (freeze ? 'domain.changeWindow.freeze' : 'domain.changeWindow.maintenance'),
    tone: freeze ? 'danger' : 'info',
    icon: freeze ? 'bi-snow' : 'bi-tools',
  });
}
