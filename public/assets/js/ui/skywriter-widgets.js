import { escapeHtml, formatDateTime } from '../core/dom.js';
import { t, tOptional } from '../i18n/messages.js';
import { renderDecoration } from './decoration.js';
import { skywriterStatusBadgeDescriptor, skywriterStatusTone } from './decorators/skywriter.js';

export { skywriterStatusTone };

export function skywriterStatusBadge(status, label = '') {
  return renderDecoration(skywriterStatusBadgeDescriptor(status, label));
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
