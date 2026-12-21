import { badgeDescriptor, humanize } from './helpers.js';

const FALLBACK_TONES = { queued: 'warning', leased: 'info', sent: 'success', failed: 'danger', draft: 'secondary' };

export function outboxStatusBadge(row) {
  const status = String(row?.status || 'queued');
  const icon = status === 'sent' ? 'bi-check2-circle'
    : status === 'failed' ? 'bi-exclamation-octagon'
      : status === 'leased' ? 'bi-send'
        : status === 'draft' ? 'bi-pencil'
          : 'bi-hourglass-split';
  return badgeDescriptor({
    label: humanize(status),
    labelKey: FALLBACK_TONES[status] ? `domain.outbox.status.${status}` : null,
    tone: FALLBACK_TONES[status] || 'secondary',
    icon,
  });
}

const KIND_LABELS = {
  created: ['Incident received (customer)', 'bi-plus-circle'],
  status_changed: ['Status update (customer)', 'bi-arrow-repeat'],
  comment: ['Reply via email (customer)', 'bi-chat-left-text'],
  agent_created: ['New incident (staff)', 'bi-plus-circle'],
  agent_update: ['Incident update (staff)', 'bi-arrow-repeat'],
};

export function outboxKindBadge(row) {
  const kind = String(row?.kind || 'created');
  const known = Object.prototype.hasOwnProperty.call(KIND_LABELS, kind);
  const [label, icon] = KIND_LABELS[kind] || [humanize(kind), 'bi-arrow-repeat'];
  return { kind: 'chip', label, labelKey: known ? `domain.outbox.kind.${kind}` : null, icon };
}
