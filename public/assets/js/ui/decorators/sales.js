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

export const SALE_SAIL_STAGE_IDS = Object.keys(STAGE_TONES);

const MAIL_STATUS_TONES = { draft: 'secondary', queued: 'warning', leased: 'info', sent: 'success', failed: 'danger', received: 'primary' };
const MAIL_STATUS_ICONS = { draft: 'bi-pencil', queued: 'bi-hourglass-split', leased: 'bi-send', sent: 'bi-check2-circle', failed: 'bi-exclamation-octagon', received: 'bi-inbox' };

export function saleSailMailStatusBadge(status, labelOverride = null) {
  const key = String(status || 'draft');
  return badgeDescriptor({
    label: labelOverride || humanize(key),
    tone: MAIL_STATUS_TONES[key] || 'secondary',
    icon: MAIL_STATUS_ICONS[key] || 'bi-envelope',
  });
}

export function saleSailOfferMailBadge(mailStatus) {
  const status = String(mailStatus || 'queued');
  const label = status === 'sent' ? 'Email sent' : (status === 'failed' ? 'Email failed' : 'Email queued');
  const tone = status === 'sent' ? 'success' : (status === 'failed' ? 'danger' : 'warning');
  return badgeDescriptor({ label, tone, icon: status === 'sent' ? 'bi-envelope-check' : (status === 'failed' ? 'bi-envelope-exclamation' : 'bi-envelope') });
}

export function saleSailCompanyStatusBadge(row) {
  const status = String(row?.status || 'active');
  return badgeDescriptor({
    label: row?.statusLabel || humanize(status),
    tone: status === 'active' ? 'success' : (status === 'prospect' ? 'info' : 'secondary'),
    icon: null,
  });
}

export function saleSailContractStatusBadge(row) {
  const status = String(row?.status || 'draft');
  return badgeDescriptor({
    label: row?.statusLabel || humanize(status),
    tone: status === 'active' ? 'success' : (status === 'draft' ? 'info' : 'secondary'),
    icon: null,
  });
}

export function saleSailFollowUpBadge(item, kindLabel) {
  const overdue = Boolean(item?.overdue);
  const kind = item?.kind;
  const tone = overdue ? 'warning' : (kind === 'callback' ? 'warning' : (kind === 'opportunity_close' ? 'info' : 'primary'));
  return badgeDescriptor({
    label: overdue ? `${kindLabel} overdue` : kindLabel,
    tone,
    icon: 'bi-clock',
  });
}
