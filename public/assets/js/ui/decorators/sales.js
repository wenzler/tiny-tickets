import { badgeDescriptor, humanize } from './helpers.js';
import { tOptional } from '../../i18n/messages.js';

const LEAD_STATUS_TONES = { new: 'info', working: 'primary', qualified: 'success', converted: 'dark', disqualified: 'secondary' };
const LEAD_RATING_TONES = { hot: 'danger', warm: 'warning', cold: 'info' };
const STAGE_TONES = { prospecting: 'info', qualification: 'primary', proposal: 'warning', negotiation: 'primary', won: 'success', lost: 'secondary' };
const OFFER_STATUS_TONES = { draft: 'secondary', pending_approval: 'warning', changes_requested: 'danger', prepared: 'info', sent: 'primary', accepted: 'success', declined: 'danger', superseded: 'secondary' };

export function saleSailLeadStatusBadge(row) {
  const status = String(row?.status || 'new');
  return badgeDescriptor({
    label: humanize(status),
    labelKey: LEAD_STATUS_TONES[status] ? `domain.saleSail.leadStatus.${status}` : null,
    tone: LEAD_STATUS_TONES[status] || 'secondary',
    icon: 'bi-person',
  });
}

export function saleSailLeadRatingBadge(row) {
  const rating = String(row?.rating || 'warm');
  return badgeDescriptor({
    label: humanize(rating),
    labelKey: LEAD_RATING_TONES[rating] ? `domain.saleSail.leadRating.${rating}` : null,
    tone: LEAD_RATING_TONES[rating] || 'secondary',
    icon: 'bi-fire',
  });
}

export function saleSailStageBadge(row) {
  const stage = String(row?.stage || 'prospecting');
  return badgeDescriptor({
    label: humanize(stage),
    labelKey: STAGE_TONES[stage] ? `domain.saleSail.stage.${stage}` : null,
    tone: STAGE_TONES[stage] || 'secondary',
    icon: null,
  });
}

export function saleSailOfferStatusBadge(row) {
  const status = String(row?.status || 'draft');
  return badgeDescriptor({
    label: humanize(status),
    labelKey: OFFER_STATUS_TONES[status] ? `domain.saleSail.offerStatus.${status}` : null,
    tone: OFFER_STATUS_TONES[status] || 'secondary',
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
    labelKey: labelOverride ? null : (MAIL_STATUS_TONES[key] ? `domain.saleSail.mailStatus.${key}` : null),
    tone: MAIL_STATUS_TONES[key] || 'secondary',
    icon: MAIL_STATUS_ICONS[key] || 'bi-envelope',
  });
}

export function saleSailOfferMailBadge(mailStatus) {
  const status = String(mailStatus || 'queued');
  const key = status === 'sent' ? 'sent' : (status === 'failed' ? 'failed' : 'queued');
  const label = key === 'sent' ? 'Email sent' : (key === 'failed' ? 'Email failed' : 'Email queued');
  const tone = key === 'sent' ? 'success' : (key === 'failed' ? 'danger' : 'warning');
  return badgeDescriptor({ label, labelKey: `domain.saleSail.offerMail.${key}`, tone, icon: key === 'sent' ? 'bi-envelope-check' : (key === 'failed' ? 'bi-envelope-exclamation' : 'bi-envelope') });
}

export function saleSailCompanyStatusBadge(row) {
  const status = String(row?.status || 'active');
  return badgeDescriptor({
    label: humanize(status),
    labelKey: ['prospect', 'active', 'dormant'].includes(status) ? `domain.saleSail.companyStatus.${status}` : null,
    tone: status === 'active' ? 'success' : (status === 'prospect' ? 'info' : 'secondary'),
    icon: null,
  });
}

export function saleSailContractStatusBadge(row) {
  const status = String(row?.status || 'draft');
  return badgeDescriptor({
    label: humanize(status),
    labelKey: ['draft', 'active', 'expired', 'cancelled'].includes(status) ? `domain.saleSail.contractStatus.${status}` : null,
    tone: status === 'active' ? 'success' : (status === 'draft' ? 'info' : 'secondary'),
    icon: null,
  });
}

export function saleSailFollowUpBadge(item, kindLabel) {
  const overdue = Boolean(item?.overdue);
  const kind = item?.kind;
  const tone = overdue ? 'warning' : (kind === 'callback' ? 'warning' : (kind === 'opportunity_close' ? 'info' : 'primary'));
  const label = overdue
    ? (tOptional('domain.saleSail.followUpOverdue', { label: kindLabel }) ?? `${kindLabel} overdue`)
    : kindLabel;
  return badgeDescriptor({ label, tone, icon: 'bi-clock' });
}
