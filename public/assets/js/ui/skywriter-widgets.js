/** Shared presentational helpers for the built-in Skywriter app shell. */
import { badge, escapeHtml, formatDateTime } from '../core/dom.js';
import { t, tOptional } from '../i18n/messages.js';

const STATUS_TONES = {
  requested: 'secondary',
  pending: 'secondary',
  issued: 'info',
  claimed: 'success',
  rotating: 'warning',
  revoked: 'danger',
  queued: 'secondary',
  provisioning: 'info',
  running: 'info',
  ready: 'success',
  succeeded: 'success',
  maintenance: 'warning',
  failed: 'danger',
  error: 'danger',
  retired: 'dark',
  cancelled: 'dark',
  stopped: 'dark',
  discovered: 'info',
  quarantined: 'warning',
  enrolled: 'info',
  available: 'success',
  assigned: 'primary',
  active: 'success',
  planned: 'secondary',
  linked: 'info',
  available: 'success',
  attached: 'info',
  reserved: 'info',
  allocated: 'success',
  released: 'dark',
  deleted: 'dark',
  enabled: 'success',
  disabled: 'dark',
  ready: 'success',
  degraded: 'warning',
  no_leader: 'danger',
  quorum_loss: 'danger',
  fenced: 'danger',
  unfenced: 'secondary',
  draining: 'warning',
  drained: 'success',
  evacuating: 'warning',
  evacuated: 'success',
  migrating: 'info',
  migrated: 'success',
  idle: 'secondary',
  healthy: 'success',
  down: 'danger',
  online: 'success',
  offline: 'warning',
  planned: 'secondary',
  preflight_failed: 'danger',
  awaiting_approval: 'warning',
  paused: 'warning',
  aborted: 'dark',
  rolling_back: 'warning',
  rolled_back: 'success',
  skipped: 'dark',
  rollback_failed: 'danger',
  in_sync: 'success',
  lagging: 'warning',
  verified: 'success',
  unverified: 'secondary',
  corrupt: 'danger',
  missing: 'danger',
  expired: 'dark',
  failed_over: 'warning',
  failing_over: 'warning',
  failing_back: 'warning',
  awaiting_approval: 'warning',
  partial: 'warning',
  blocked: 'danger',
  open: 'danger',
  acknowledged: 'warning',
  suppressed: 'secondary',
  critical: 'danger',
  warning: 'warning',
  info: 'info',
  ok: 'success',
};

export function skywriterStatusTone(status) {
  return STATUS_TONES[String(status || '').toLowerCase()] || 'secondary';
}

export function skywriterStatusBadge(status, label = '') {
  const key = String(status || '').toLowerCase();
  const icons = {
    ready: 'bi-check-circle', succeeded: 'bi-check-circle', failed: 'bi-exclamation-triangle',
    error: 'bi-exclamation-triangle', provisioning: 'bi-arrow-repeat', running: 'bi-arrow-repeat',
    queued: 'bi-hourglass', pending: 'bi-hourglass', issued: 'bi-envelope-check', claimed: 'bi-person-check', rotating: 'bi-arrow-repeat', revoked: 'bi-shield-x', retired: 'bi-archive', cancelled: 'bi-slash-circle',
    discovered: 'bi-search', quarantined: 'bi-shield-exclamation', enrolled: 'bi-person-check',
    available: 'bi-check2', assigned: 'bi-diagram-2', maintenance: 'bi-tools',
    attached: 'bi-link-45deg', reserved: 'bi-hourglass', allocated: 'bi-check-circle',
    released: 'bi-unlock', deleted: 'bi-trash', enabled: 'bi-check-circle', disabled: 'bi-slash-circle',
    ready: 'bi-check-circle', degraded: 'bi-exclamation-triangle', no_leader: 'bi-x-octagon',
    quorum_loss: 'bi-x-octagon', fenced: 'bi-shield-lock', unfenced: 'bi-shield-check',
    planned: 'bi-calendar', preflight_failed: 'bi-exclamation-triangle', awaiting_approval: 'bi-hourglass-split',
    paused: 'bi-pause-circle', aborted: 'bi-slash-circle', rolling_back: 'bi-arrow-counterclockwise',
    rolled_back: 'bi-arrow-counterclockwise', skipped: 'bi-skip-forward',
    in_sync: 'bi-arrow-repeat', lagging: 'bi-hourglass-split', verified: 'bi-patch-check',
    unverified: 'bi-question-circle', corrupt: 'bi-exclamation-octagon', missing: 'bi-question-diamond',
    expired: 'bi-calendar-x', failed_over: 'bi-life-preserver', failing_over: 'bi-arrow-left-right',
    failing_back: 'bi-arrow-right-left', awaiting_approval: 'bi-hourglass-split', partial: 'bi-exclamation-triangle',
    blocked: 'bi-slash-circle', open: 'bi-bell', acknowledged: 'bi-eye', suppressed: 'bi-bell-slash',
    resolved: 'bi-check2-circle', critical: 'bi-exclamation-octagon', warning: 'bi-exclamation-triangle', info: 'bi-info-circle',
  };
  return badge(label || key || '-', skywriterStatusTone(key), icons[key] || null);
}

export function skywriterProviderModeLabel(mode) {
  const key = `domain.skywriter.providerMode.${String(mode || 'local')}`;
  const translated = tOptional(key);
  return translated ?? (mode === 'http' ? 'Remote HTTP' : 'Local mock');
}

export function skywriterOperationTypeLabel(operation) {
  if (operation && typeof operation === 'object' && operation.typeLabel) return String(operation.typeLabel);
  const type = operation && typeof operation === 'object' ? operation.type : operation;
  const translated = type ? tOptional(`domain.skywriter.operationType.${String(type)}`) : null;
  return translated ?? String(type || '');
}

export function skywriterSiteLabel(site) {
  if (!site || typeof site !== 'object') return '';
  const name = String(site.name || site.id || '');
  return site.location ? `${name} - ${site.location}` : name;
}

export function skywriterSafeJson(value) {
  if (value === null || value === undefined) return '';
  try {
    return JSON.stringify(value, null, 2);
  } catch (error) {
    return String(value);
  }
}

export function skywriterDate(value) {
  if (!value) return '-';
  try {
    return formatDateTime(String(value));
  } catch (error) {
    return String(value);
  }
}

export function skywriterProviderHealthSummary(payload) {
  const health = payload && typeof payload === 'object' && payload.health ? payload.health : payload;
  const status = String(health?.status || 'unknown');
  const mode = String(payload?.mode || health?.provider || 'local');
  const message = health?.message || health?.error || '';
  return {
    status,
    tone: status === 'ok' ? 'success' : (status === 'error' ? 'danger' : 'warning'),
    label: status === 'ok' ? t('pages.skywriter.overview.healthy') : (status === 'error' ? t('pages.skywriter.overview.unhealthy') : status),
    modeLabel: skywriterProviderModeLabel(mode),
    message,
    version: String(health?.version || ''),
    checkedAt: health?.checkedAt || '',
  };
}

export function skywriterText(key, fallback = '') {
  const value = tOptional(key);
  return value ?? fallback;
}

export function skywriterEscape(value) {
  return escapeHtml(value);
}

export function skywriterStateLabel(state, label = '') {
  if (label) return String(label);
  return String(state || '-').replace(/_/g, ' ').replace(/^\w/, (c) => c.toUpperCase());
}

export function skywriterControlPlaneSummary(controlPlane) {
  if (!controlPlane || typeof controlPlane !== 'object') return null;
  const readiness = String(controlPlane.readiness || 'unknown');
  const fenced = Boolean(controlPlane.fenced || readiness === 'fenced');
  const readReplica = controlPlane.readReplica && typeof controlPlane.readReplica === 'object' ? controlPlane.readReplica : {};
  return {
    readiness,
    readinessLabel: String(controlPlane.readinessLabel || readiness.replace(/_/g, ' ')),
    tone: fenced || readiness === 'fenced' ? 'danger' : skywriterStatusTone(readiness),
    haModeLabel: String(controlPlane.haModeLabel || controlPlane.haMode || ''),
    leaderNodeId: String(controlPlane.leaderNodeId || ''),
    leaderEpoch: Number(controlPlane.leaderEpoch ?? 0),
    leaderStateLabel: String(controlPlane.leaderStateLabel || controlPlane.leaderState || ''),
    quorumStatus: String(controlPlane.quorumStatus || 'unknown'),
    quorumSize: Number(controlPlane.quorumSize ?? 0),
    healthyNodes: Number(controlPlane.healthyNodes ?? 0),
    fenced,
    fencingState: String(controlPlane.fencingState || (fenced ? 'fenced' : 'unfenced')),
    fencingStateLabel: String(controlPlane.fencingStateLabel || controlPlane.fencingState || ''),
    fencingReasonLabel: String(controlPlane.fencingReasonLabel || controlPlane.fencingReason || ''),
    lastFailoverAt: controlPlane.lastFailoverAt || '',
    lastLeaderChangeAt: controlPlane.lastLeaderChangeAt || '',
    replicationLagSeconds: Number(readReplica.replicationLagSeconds ?? controlPlane.replicationLagSeconds ?? 0),
    replicaStale: Boolean(readReplica.stale),
    maxLagSeconds: Number(readReplica.maxLagSeconds ?? 0),
    writeBlocked: Boolean(controlPlane.writeBlocked),
    writeBlockReason: String(controlPlane.writeBlockReason || ''),
    permissions: controlPlane.permissions && typeof controlPlane.permissions === 'object' ? controlPlane.permissions : {},
  };
}
