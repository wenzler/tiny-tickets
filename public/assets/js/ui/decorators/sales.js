import { badgeDescriptor, humanize } from './helpers.js';

const LEAD_STATUS_TONES = { new: 'info', working: 'primary', qualified: 'success', converted: 'dark', disqualified: 'secondary' };
const LEAD_RATING_TONES = { hot: 'danger', warm: 'warning', cold: 'info' };
const STAGE_TONES = { prospecting: 'info', qualification: 'primary', proposal: 'warning', negotiation: 'primary', won: 'success', lost: 'secondary' };
const OFFER_STATUS_TONES = { draft: 'secondary', pending_approval: 'warning', changes_requested: 'danger', prepared: 'info', sent: 'primary', accepted: 'success', declined: 'danger', superseded: 'secondary' };

export function saleSailLeadStatusBadge(row) {
  const status = String(row?.status || 'new');
  return badgeDescriptor({
    label: row?.statusLabel || humanize(status),
    tone: row?.statusColor || LEAD_STATUS_TONES[status] || 'secondary',
    icon: row?.statusIcon || 'bi-person',
  });
}

export function saleSailLeadRatingBadge(row) {
  const rating = String(row?.rating || 'warm');
  return badgeDescriptor({
    label: row?.ratingLabel || humanize(rating),
    tone: row?.ratingColor || LEAD_RATING_TONES[rating] || 'secondary',
    icon: row?.ratingIcon || 'bi-fire',
  });
}

export function saleSailStageBadge(row) {
  const stage = String(row?.stage || 'prospecting');
  return badgeDescriptor({
    label: row?.stageLabel || humanize(stage),
    tone: row?.stageColor || STAGE_TONES[stage] || 'secondary',
    icon: null,
  });
}

export function saleSailOfferStatusBadge(row) {
  const status = String(row?.status || 'draft');
  return badgeDescriptor({
    label: row?.statusLabel || humanize(status),
    tone: row?.statusColor || OFFER_STATUS_TONES[status] || 'secondary',
    icon: 'bi-file-earmark-text',
  });
}
