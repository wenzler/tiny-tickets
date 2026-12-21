import { badgeDescriptor, catalogOrRowBadge } from './helpers.js';
import { tOptional } from '../../i18n/messages.js';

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
  const key = String(row?.risk || '');
  const descriptor = catalogOrRowBadge(row, {
    listName: 'changeRisks',
    id: row?.risk,
    prefix: 'risk',
    labelKeyPrefix: 'domain.change.risk',
    fallbackLabel: 'Medium',
    fallbackIcon: 'bi-shield-exclamation',
  });
  return {
    ...descriptor,
    label: `Risk: ${descriptor.label}`,
    labelKey: ['low', 'medium', 'high', 'critical'].includes(key) ? `domain.change.riskBadge.${key}` : descriptor.labelKey,
  };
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
  if (!key) return '';
  const fallback = OUTCOME_LABELS[key] || key.replace(/_/g, ' ');
  return tOptional(`domain.release.outcome.${key}`) ?? fallback;
}

export function releaseOutcomeBadge(row) {
  const outcome = String(row?.outcome || '');
  const label = releaseOutcomeLabel(outcome);
  if (!label) return null;
  const success = outcome === 'deployed';
  return badgeDescriptor({
    label,
    labelKey: Object.prototype.hasOwnProperty.call(OUTCOME_LABELS, outcome) ? `domain.release.outcome.${outcome}` : null,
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
  if (!key) return '';
  return tOptional(`domain.release.verification.${key}`) ?? (VERIFICATION_LABELS[key] || key);
}

export function releaseVerificationBadge(row) {
  const result = String(row?.verificationResult || '');
  const label = releaseVerificationLabel(result);
  if (!label) return null;
  const known = Object.prototype.hasOwnProperty.call(VERIFICATION_LABELS, result);
  return badgeDescriptor({
    label: `Verification: ${label}`,
    labelKey: known ? `domain.release.verificationBadge.${result}` : null,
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
