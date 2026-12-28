/**
 * Skywriter administration: provider mode local/http, hardened remote endpoint
 * bounds, provider health and read-only usage/billing status. Secret values are
 * never stored in Tiny Tickets settings.
 */
import { dataSource } from '../data/index.js';
import { enhanceSkywriterTables } from '../ui/skywriter-tables.js';
import { store } from '../core/store.js';
import { renderShell } from '../ui/shell.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { renderAlert, renderCardHead, renderLoadingCard, renderStatCard } from '../ui/components.js';
import { pageErrorHtml } from '../ui/page-error.js';
import { t, tOptional } from '../i18n/messages.js';
import { skywriterDate, skywriterProviderHealthSummary, skywriterControlPlaneSummary, skywriterStatusBadge } from '../ui/skywriter-widgets.js';

function providerModeLabel(mode, fallback = '') {
  const key = `domain.skywriter.providerMode.${String(mode || 'local')}`;
  return tOptional(key) ?? (fallback || mode || '');
}

function renderModeOptions(modes, selected) {
  const list = Array.isArray(modes) && modes.length ? modes : [{ id: 'local', label: 'Local mock' }, { id: 'http', label: 'Remote HTTP' }];
  return list.map((row) => `<option value="${escapeHtml(row.id)}"${String(row.id) === String(selected) ? ' selected' : ''}>${escapeHtml(providerModeLabel(row.id, row.label))}</option>`).join('');
}

function renderHaModeOptions(modes, selected) {
  const list = Array.isArray(modes) && modes.length ? modes : [{ id: 'single', label: 'Single control node' }, { id: 'leader_standby', label: 'Leader with standby' }];
  return list.map((row) => `<option value="${escapeHtml(row.id)}"${String(row.id) === String(selected) ? ' selected' : ''}>${escapeHtml(row.label || row.id)}</option>`).join('');
}

function secretRefStatusTone(status) {
  return status === 'resolved' ? 'success' : (status === 'expired' ? 'warning' : (status === 'disabled' ? 'dark' : 'secondary'));
}

function storeSiteIdDefault() {
  const sites = Array.isArray(store.state.meta?.skywriterSites) ? store.state.meta.skywriterSites : [];
  return sites.length ? String(sites[0].id || '') : '';
}

function deploymentModeLabel(mode, fallback = '') {
  const key = `domain.skywriter.deploymentMode.${String(mode || 'development')}`;
  return tOptional(key) ?? (fallback || mode || '');
}

function renderDeploymentModeOptions(modes, selected) {
  const list = Array.isArray(modes) && modes.length ? modes : [{ id: 'development', label: 'Development' }, { id: 'production', label: 'Production' }];
  return list.map((row) => `<option value="${escapeHtml(row.id)}"${String(row.id) === String(selected) ? ' selected' : ''}>${escapeHtml(deploymentModeLabel(row.id, row.label))}</option>`).join('');
}

function billingModeLabel(mode, fallback = '') {
  const key = `domain.skywriter.billingMode.${String(mode || 'disabled')}`;
  return tOptional(key) ?? (fallback || mode || '');
}

function renderBillingModeOptions(modes, selected) {
  const list = Array.isArray(modes) && modes.length ? modes : [{ id: 'disabled', label: 'Disabled' }, { id: 'showback', label: 'Showback only' }, { id: 'chargeback', label: 'Chargeback reporting' }];
  return list.map((row) => `<option value="${escapeHtml(row.id)}"${String(row.id) === String(selected) ? ' selected' : ''}>${escapeHtml(billingModeLabel(row.id, row.label))}</option>`).join('');
}

function readinessCheckLabel(check) {
  const id = String(check?.id || '');
  return String(check?.label || tOptional(`domain.skywriter.productionReadinessCheck.${id}`) || id);
}

function renderReadinessCard(readiness) {
  if (!readiness || typeof readiness !== 'object') return '';
  const checks = Array.isArray(readiness.checks) ? readiness.checks : [];
  const ready = readiness.ready === true;
  const mode = deploymentModeLabel(readiness.mode || 'development');
  return `<section class="tt-card mb-3" data-skywriter-production-readiness>
    ${renderCardHead({
      titleHtml: `<i class="bi bi-shield-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.readinessTitle'))}`,
      subtitleHtml: escapeHtml(t('pages.skywriterSettings.readinessSubtitle')),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh-readiness><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.readinessRefresh'))}</button>`,
    })}
    <div class="tt-card-body">
      <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
        ${badge(mode, 'info')}
        ${badge(ready ? t('pages.skywriterSettings.readinessReady') : t('pages.skywriterSettings.readinessFailed'), ready ? 'success' : 'danger', ready ? 'bi-check-circle' : 'bi-exclamation-triangle')}
      </div>
      <p class="small text-body-secondary">${escapeHtml(readiness.boundary || t('pages.skywriterSettings.readinessBoundary'))}</p>
      <div class="list-group list-group-flush" data-skywriter-readiness-checks>
        ${checks.map((check) => `<div class="list-group-item px-0 d-flex justify-content-between gap-2" data-skywriter-readiness-check="${escapeHtml(check.id || '')}" data-ready="${check.ok === true ? 'true' : 'false'}">
          <div><span class="fw-semibold">${escapeHtml(readinessCheckLabel(check))}</span><div class="small text-body-secondary">${escapeHtml(check.message || '')}</div></div>
          ${badge(check.ok === true ? t('pages.skywriterSettings.readinessCheckOk') : t('pages.skywriterSettings.readinessCheckFailed'), check.ok === true ? 'success' : 'danger')}
        </div>`).join('') || `<div class="small text-body-secondary">${escapeHtml(t('pages.skywriterSettings.readinessNoChecks'))}</div>`}
      </div>
    </div>
  </section>`;
}

function openEnrollmentTokenModal(result) {
  const token = String(result?.token || '');
  const enrollment = result?.enrollment || {};
  if (!token) return;
  openModal({
    title: t('pages.skywriterSettings.enrollmentTokenTitle'),
    size: 'modal-lg',
    bodyHtml: `<div data-skywriter-enrollment-token-modal="${escapeHtml(enrollment.id || '')}">
      <p class="small text-body-secondary">${escapeHtml(t('pages.skywriterSettings.enrollmentTokenNotice'))}</p>
      <dl class="row small mb-0">
        <dt class="col-4">${escapeHtml(t('pages.skywriterSettings.enrollmentColId'))}</dt><dd class="col-8 tt-mono">${escapeHtml(enrollment.id || '-')}</dd>
        <dt class="col-4">${escapeHtml(t('pages.skywriterSettings.enrollmentColTarget'))}</dt><dd class="col-8">${escapeHtml(enrollment.targetType || '-')} / ${escapeHtml(enrollment.targetId || '-')}</dd>
        <dt class="col-4">${escapeHtml(t('pages.skywriterSettings.enrollmentColExpires'))}</dt><dd class="col-8">${escapeHtml(skywriterDate(enrollment.expiresAt))}</dd>
        <dt class="col-4">${escapeHtml(t('pages.skywriterSettings.enrollmentToken'))}</dt><dd class="col-8"><code class="text-break" data-skywriter-enrollment-token>${escapeHtml(token)}</code></dd>
      </dl>
    </div>`,
    footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.skywriter.console.close'))}</button>`,
  }).show();
}

async function openSecretRefModal(ref = null, done = null) {
  try {
    const values = ref ? {
      name: ref.name || '', description: ref.description || '', provider: ref.provider || 'openbao',
      purpose: ref.purpose || 'site_join', scope: ref.scope || 'tenant', siteId: ref.siteId || '', hostId: ref.hostId || '',
      path: ref.path || '', key: ref.key || '', version: ref.version || '',
      rotationPolicyDays: ref.rotationPolicyDays ?? 0, expiresAt: ref.expiresAt || '', active: ref.active !== false,
    } : {};
    const result = await openFormModal({
      title: t(ref ? 'pages.skywriterSettings.secretRefEdit' : 'pages.skywriterSettings.secretRefAdd'),
      formName: 'skywriter_secret_ref', values,
      submitLabel: t('pages.skywriterSettings.secretRefSave'),
      onSubmit: async (payload) => {
        const body = { ...payload, active: Boolean(payload.active) };
        return ref ? dataSource.updateSkywriterSecretRef(ref.id, body) : dataSource.createSkywriterSecretRef(body);
      },
    });
    if (!result) return;
    toast(t(ref ? 'pages.skywriterSettings.secretRefUpdated' : 'pages.skywriterSettings.secretRefCreated'), { type: 'success', title: t('pages.skywriterSettings.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriterSettings.secretRefFailed'), { type: 'danger', title: t('pages.skywriterSettings.title') });
  }
}

export async function renderSkywriterSettingsPage() {
  const shell = renderShell({
    path: '/admin/skywriter/settings',
    title: t('pages.skywriterSettings.title'),
    subtitle: t('pages.skywriterSettings.subtitle'),
    contentHtml: renderLoadingCard({ title: t('pages.skywriterSettings.loading'), lines: [100, 65] }),
  });
  let data;
  const callDataSource = (name, ...args) => (typeof dataSource[name] === 'function' ? dataSource[name](...args) : Promise.reject(new Error('unavailable')));
  const [settingsResult, refsResult, enrollmentsResult, credentialsResult, consoleKeyResult, readinessResult] = await Promise.allSettled([
    callDataSource('getSkywriterSettings'),
    callDataSource('listSkywriterSecretRefs', {}),
    callDataSource('listSkywriterEnrollments', {}),
    callDataSource('listSkywriterIdentityCredentials', {}),
    callDataSource('getSkywriterConsoleSigningKey'),
    callDataSource('getSkywriterProductionReadiness'),
  ]);
  if (settingsResult.status === 'rejected') {
    shell.contentEl.innerHTML = pageErrorHtml(settingsResult.reason, t('pages.skywriterSettings.unavailable'));
    enhanceSkywriterTables(shell.contentEl);
    return;
  }
  data = settingsResult.value;
  const secretRefsData = refsResult.status === 'fulfilled' ? (refsResult.value || {}) : {};
  const secretRefs = Array.isArray(secretRefsData.items) ? secretRefsData.items : [];
  const enrollmentsData = enrollmentsResult.status === 'fulfilled' ? (enrollmentsResult.value || {}) : {};
  const enrollments = Array.isArray(enrollmentsData.items) ? enrollmentsData.items : [];
  const enrollmentPerms = enrollmentsData.permissions || {};
  const credentialsData = credentialsResult.status === 'fulfilled' ? (credentialsResult.value || {}) : {};
  const identityCredentials = Array.isArray(credentialsData.items) ? credentialsData.items : [];
  const credentialPerms = credentialsData.permissions || {};
  const consoleKeyData = consoleKeyResult.status === 'fulfilled' ? (consoleKeyResult.value || {}) : {};
  const consoleKey = consoleKeyData.credential || null;
  const consoleKeyPerms = consoleKeyData.permissions || {};
  const readinessData = readinessResult.status === 'fulfilled' ? readinessResult.value : (data.productionReadiness || null);
  const canManageSecrets = Boolean(secretRefsData.permissions?.canManageSecrets ?? data.permissions?.canManageSecrets);
  const settings = data.settings || {};
  const canManage = Boolean(data.access?.manage);
  const canManageEnrollment = Boolean(enrollmentPerms.canIssue ?? data.access?.manage);
  const canManageCredential = Boolean(credentialPerms.canRotate ?? data.access?.manage);
  const canManageConsoleKey = Boolean(consoleKeyPerms.canRotate ?? data.access?.manage);
  const healthSummary = skywriterProviderHealthSummary(data.provider || {});
  const billing = data.billing || {};
  const metrics = Array.isArray(billing.metrics) ? billing.metrics : [];
  const allowedHosts = Array.isArray(settings.allowedHosts) ? settings.allowedHosts : [];
  const failoverEndpoints = Array.isArray(settings.failoverEndpoints) ? settings.failoverEndpoints : [];
  const controlPlane = skywriterControlPlaneSummary(data.controlPlane);

  shell.setHeader({
    title: t('pages.skywriterSettings.title'),
    subtitle: t('pages.skywriterSettings.subtitle'),
    actionsHtml: badge(canManage ? t('pages.skywriterSettings.manageBadge') : t('pages.skywriterSettings.readOnlyBadge'), canManage ? 'primary' : 'secondary', canManage ? 'bi-shield-check' : 'bi-eye'),
  });

  shell.contentEl.innerHTML = `<div data-skywriter-settings>
    ${renderAlert({ tone: 'info', icon: 'bi-shield-lock', contentHtml: escapeHtml(t('pages.skywriterSettings.noSecretsNotice')) })}
    <div class="row g-3 mb-3">
      ${renderStatCard({ label: t('pages.skywriter.overview.providerMode'), value: providerModeLabel(settings.providerMode || 'local'), hint: t('pages.skywriterSettings.providerTitle'), tone: 'primary', icon: 'bi-plug', columnClass: 'col-6 col-lg-3' })}
      ${renderStatCard({ label: t('pages.skywriter.overview.providerHealth'), value: healthSummary.label, hint: healthSummary.message || healthSummary.version || '', tone: healthSummary.tone, icon: healthSummary.tone === 'success' ? 'bi-check-circle' : 'bi-exclamation-triangle', columnClass: 'col-6 col-lg-3' })}
      ${renderStatCard({ label: t('pages.skywriterSettings.deploymentModeLabel'), value: deploymentModeLabel(settings.deploymentMode || 'development'), hint: readinessData?.ready === true ? t('pages.skywriterSettings.readinessReady') : t('pages.skywriterSettings.readinessFailed'), tone: settings.deploymentMode === 'production' ? (readinessData?.ready ? 'success' : 'danger') : 'secondary', icon: 'bi-shield-check', columnClass: 'col-6 col-lg-3' })}
      ${renderStatCard({ label: t('pages.skywriter.overview.billingMode'), value: String(billing.mode || settings.billingMode || 'disabled'), hint: billing.enabled ? t('pages.skywriterSettings.billingEnabled') : t('pages.skywriterSettings.billingDisabled'), tone: billing.enabled ? 'info' : 'secondary', icon: 'bi-receipt', columnClass: 'col-6 col-lg-3' })}
    </div>
    <section class="tt-card mb-3" data-skywriter-settings-provider-card>
      ${renderCardHead({ titleHtml: `<i class="bi bi-sliders me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.providerTitle'))}`, subtitleHtml: escapeHtml(t('pages.skywriterSettings.providerSubtitle')) })}
      <div class="tt-card-body">
        <form data-skywriter-settings-form novalidate>
          <div class="row g-3">
            <div class="col-12"><div class="border-bottom pb-1 mb-1"><h3 class="h6 fw-semibold mb-1"><i class="bi bi-shield-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.deploymentTitle'))}</h3><p class="small text-body-secondary mb-0">${escapeHtml(t('pages.skywriterSettings.deploymentSubtitle'))}</p></div></div>
            <div class="col-12 col-lg-4">
              <label class="form-label" for="skywriter-settings-deployment-mode">${escapeHtml(t('pages.skywriterSettings.deploymentModeLabel'))}</label>
              <select class="form-select" id="skywriter-settings-deployment-mode" name="deploymentMode" data-skywriter-settings-deployment-mode ${canManage ? '' : 'disabled'}>
                ${renderDeploymentModeOptions(data.deploymentModes, settings.deploymentMode || 'development')}
              </select>
              <div class="form-text">${escapeHtml(t('pages.skywriterSettings.deploymentModeHelp'))}</div>
            </div>
            <div class="col-12 col-lg-4">
              <div class="form-check mt-4">
                <input class="form-check-input" type="checkbox" id="skywriter-settings-ack-auth" name="productionAckAuthHardening" data-skywriter-settings-ack-auth ${settings.productionAckAuthHardening === true ? 'checked' : ''} ${canManage ? '' : 'disabled'}>
                <label class="form-check-label" for="skywriter-settings-ack-auth">${escapeHtml(t('pages.skywriterSettings.ackAuthLabel'))}</label>
              </div>
            </div>
            <div class="col-12 col-lg-4">
              <div class="form-check mt-4">
                <input class="form-check-input" type="checkbox" id="skywriter-settings-ack-provider" name="productionAckProviderHardening" data-skywriter-settings-ack-provider ${settings.productionAckProviderHardening === true ? 'checked' : ''} ${canManage ? '' : 'disabled'}>
                <label class="form-check-label" for="skywriter-settings-ack-provider">${escapeHtml(t('pages.skywriterSettings.ackProviderLabel'))}</label>
              </div>
            </div>
            <div class="col-12 col-lg-4">
              <label class="form-label" for="skywriter-settings-billing-mode">${escapeHtml(t('pages.skywriterSettings.billingModeLabel'))}</label>
              <select class="form-select" id="skywriter-settings-billing-mode" name="billingMode" data-skywriter-settings-billing-mode ${canManage ? '' : 'disabled'}>
                ${renderBillingModeOptions(data.billingModes, settings.billingMode || 'disabled')}
              </select>
              <div class="form-text">${escapeHtml(t('pages.skywriterSettings.billingModeHelp'))}</div>
            </div>
            <div class="col-12 col-lg-8">
              <div class="form-check mt-4">
                <input class="form-check-input" type="checkbox" id="skywriter-settings-billing-ack" name="billingAckFinanceReview" data-skywriter-settings-billing-ack ${settings.billingAckFinanceReview === true ? 'checked' : ''} ${canManage ? '' : 'disabled'}>
                <label class="form-check-label" for="skywriter-settings-billing-ack">${escapeHtml(t('pages.skywriterSettings.billingAckLabel'))}</label>
              </div>
            </div>
            <div class="col-12 col-lg-6">
              <label class="form-label" for="skywriter-settings-mode">${escapeHtml(t('pages.skywriterSettings.providerModeLabel'))}</label>
              <select class="form-select" id="skywriter-settings-mode" name="providerMode" data-skywriter-settings-mode ${canManage ? '' : 'disabled'}>
                ${renderModeOptions(data.providerModes, settings.providerMode || 'local')}
              </select>
            </div>
            <div class="col-12 col-lg-6">
              <label class="form-label" for="skywriter-settings-base-url">${escapeHtml(t('pages.skywriterSettings.baseUrlLabel'))}</label>
              <input class="form-control font-monospace" id="skywriter-settings-base-url" name="baseUrl" type="url" maxlength="500" value="${escapeHtml(settings.baseUrl || '')}" placeholder="https://skywriter-control.example" data-skywriter-settings-base-url ${canManage ? '' : 'disabled'}>
              <div class="form-text">${escapeHtml(t('pages.skywriterSettings.baseUrlHelp'))}</div>
            </div>
            <div class="col-12">
              <label class="form-label" for="skywriter-settings-allowed-hosts">${escapeHtml(t('pages.skywriterSettings.allowedHostsLabel'))}</label>
              <textarea class="form-control font-monospace" id="skywriter-settings-allowed-hosts" name="allowedHosts" rows="2" data-skywriter-settings-allowed-hosts ${canManage ? '' : 'disabled'} placeholder="skywriter-control.example">${escapeHtml(allowedHosts.join('\n'))}</textarea>
              <div class="form-text">${escapeHtml(t('pages.skywriterSettings.allowedHostsHelp'))}</div>
            </div>
            <div class="col-12">
              <div class="form-check mt-2">
                <input class="form-check-input" type="checkbox" id="skywriter-settings-allow-private" name="allowPrivateHosts" data-skywriter-settings-allow-private ${settings.allowPrivateHosts === true ? 'checked' : ''} ${canManage ? '' : 'disabled'}>
                <label class="form-check-label" for="skywriter-settings-allow-private">${escapeHtml(t('pages.skywriterSettings.allowPrivateHostsLabel'))}</label>
              </div>
              <div class="form-text">${escapeHtml(t('pages.skywriterSettings.allowPrivateHostsHelp'))}</div>
            </div>
            <div class="col-12">
              <div class="border-top pt-3 mt-1">
                <h3 class="h6 fw-semibold mb-1"><i class="bi bi-shield-lock me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.mtlsTitle'))}</h3>
                <p class="small text-body-secondary mb-2">${escapeHtml(t('pages.skywriterSettings.mtlsSubtitle'))}</p>
              </div>
            </div>
            <div class="col-12 col-lg-4">
              <label class="form-label" for="skywriter-settings-mtls-cert">${escapeHtml(t('pages.skywriterSettings.mtlsCertLabel'))}</label>
              <input class="form-control font-monospace" id="skywriter-settings-mtls-cert" name="mtlsCertPath" type="text" maxlength="255" value="${escapeHtml(settings.mtlsCertPath || '')}" placeholder="/run/secrets/skywriter-client.crt" data-skywriter-settings-mtls-cert ${canManage ? '' : 'disabled'}>
            </div>
            <div class="col-12 col-lg-4">
              <label class="form-label" for="skywriter-settings-mtls-key">${escapeHtml(t('pages.skywriterSettings.mtlsKeyLabel'))}</label>
              <input class="form-control font-monospace" id="skywriter-settings-mtls-key" name="mtlsKeyPath" type="text" maxlength="255" value="${escapeHtml(settings.mtlsKeyPath || '')}" placeholder="/run/secrets/skywriter-client.key" data-skywriter-settings-mtls-key ${canManage ? '' : 'disabled'}>
            </div>
            <div class="col-12 col-lg-4">
              <label class="form-label" for="skywriter-settings-ca-cert">${escapeHtml(t('pages.skywriterSettings.caCertLabel'))}</label>
              <input class="form-control font-monospace" id="skywriter-settings-ca-cert" name="caCertPath" type="text" maxlength="255" value="${escapeHtml(settings.caCertPath || '')}" placeholder="/run/secrets/skywriter-ca.crt" data-skywriter-settings-ca-cert ${canManage ? '' : 'disabled'}>
            </div>
            <div class="col-12"><div class="form-text">${escapeHtml(t('pages.skywriterSettings.mtlsHelp'))}</div></div>
            <div class="col-12 col-lg-4">
              <div class="form-check mt-2">
                <input class="form-check-input" type="checkbox" id="skywriter-settings-verify-tls" name="verifyTls" data-skywriter-settings-verify-tls ${settings.verifyTls !== false ? 'checked' : ''} ${canManage ? '' : 'disabled'}>
                <label class="form-check-label" for="skywriter-settings-verify-tls">${escapeHtml(t('pages.skywriterSettings.verifyTlsLabel'))}</label>
              </div>
            </div>
            <div class="col-6 col-lg-2">
              <label class="form-label" for="skywriter-settings-timeout">${escapeHtml(t('pages.skywriterSettings.timeoutLabel'))}</label>
              <input class="form-control" id="skywriter-settings-timeout" name="timeoutSeconds" type="number" min="1" max="30" value="${escapeHtml(String(settings.timeoutSeconds ?? 10))}" data-skywriter-settings-timeout ${canManage ? '' : 'disabled'}>
            </div>
            <div class="col-6 col-lg-3">
              <label class="form-label" for="skywriter-settings-max-response">${escapeHtml(t('pages.skywriterSettings.maxResponseLabel'))}</label>
              <input class="form-control" id="skywriter-settings-max-response" name="maxResponseBytes" type="number" min="1024" max="1048576" value="${escapeHtml(String(settings.maxResponseBytes ?? 1048576))}" data-skywriter-settings-max-response ${canManage ? '' : 'disabled'}>
            </div>
            <div class="col-6 col-lg-3">
              <label class="form-label" for="skywriter-settings-retries">${escapeHtml(t('pages.skywriterSettings.retryLabel'))}</label>
              <input class="form-control" id="skywriter-settings-retries" name="retryCount" type="number" min="0" max="5" value="${escapeHtml(String(settings.retryCount ?? 2))}" data-skywriter-settings-retries ${canManage ? '' : 'disabled'}>
            </div>
            <div class="col-12"><div class="border-top pt-3 mt-1"><h3 class="h6 fw-semibold mb-1"><i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.haTitle'))}</h3><p class="small text-body-secondary mb-0">${escapeHtml(t('pages.skywriterSettings.haSubtitle'))}</p></div></div>
            <div class="col-12 col-lg-6">
              <label class="form-label" for="skywriter-settings-ha-mode">${escapeHtml(t('pages.skywriterSettings.haModeLabel'))}</label>
              <select class="form-select" id="skywriter-settings-ha-mode" name="haMode" data-skywriter-settings-ha-mode ${canManage ? '' : 'disabled'}>
                ${renderHaModeOptions(data.haModes, settings.haMode || 'single')}
              </select>
              <div class="form-text">${escapeHtml(t('pages.skywriterSettings.haModeHelp'))}</div>
            </div>
            <div class="col-6 col-lg-3">
              <label class="form-label" for="skywriter-settings-replica-lag">${escapeHtml(t('pages.skywriterSettings.replicaMaxLagLabel'))}</label>
              <input class="form-control" id="skywriter-settings-replica-lag" name="readReplicaMaxLagSeconds" type="number" min="1" max="86400" value="${escapeHtml(String(settings.readReplicaMaxLagSeconds ?? 60))}" data-skywriter-settings-replica-lag ${canManage ? '' : 'disabled'}>
            </div>
            <div class="col-12">
              <label class="form-label" for="skywriter-settings-failover-endpoints">${escapeHtml(t('pages.skywriterSettings.failoverEndpointsLabel'))}</label>
              <textarea class="form-control font-monospace" id="skywriter-settings-failover-endpoints" name="failoverEndpoints" rows="2" data-skywriter-settings-failover-endpoints ${canManage ? '' : 'disabled'} placeholder="https://skywriter-control-standby.example">${escapeHtml(failoverEndpoints.join('\n'))}</textarea>
              <div class="form-text">${escapeHtml(t('pages.skywriterSettings.failoverEndpointsHelp'))}</div>
            </div>
          </div>
          <div class="d-flex flex-wrap gap-2 align-items-center mt-3">
            ${canManage ? `<button type="submit" class="btn btn-primary" data-skywriter-settings-save><i class="bi bi-save me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.saveButton'))}</button>` : ''}
            <span class="small text-body-secondary">${escapeHtml(t('pages.skywriterSettings.updatedAt'))}: ${escapeHtml(skywriterDate(settings.updatedAt))}${settings.updatedByName ? ` - ${escapeHtml(settings.updatedByName)}` : ''}</span>
          </div>
        </form>
      </div>
    </section>
    ${controlPlane ? `<section class="tt-card mb-3" data-skywriter-settings-control-plane>
      ${renderCardHead({
        titleHtml: `<i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.controlPlaneTitle'))}`,
        subtitleHtml: escapeHtml(t('pages.skywriterSettings.controlPlaneSubtitle')),
        actionsHtml: `${controlPlane.permissions.canRefresh ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-control-plane-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.controlPlaneRefresh'))}</button>` : ''}${controlPlane.permissions.canFailover ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-control-plane-failover><i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.controlPlaneFailover'))}</button>` : ''}`,
      })}
      <div class="tt-card-body">
        <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
          ${badge(controlPlane.readinessLabel, controlPlane.tone, controlPlane.readiness === 'ready' ? 'bi-check-circle' : 'bi-exclamation-triangle')}
          ${badge(controlPlane.haModeLabel, 'info')}
          ${badge(controlPlane.fencingStateLabel, controlPlane.fenced ? 'danger' : 'secondary', controlPlane.fenced ? 'bi-shield-lock' : 'bi-shield-check')}
          ${controlPlane.replicaStale ? badge(t('pages.skywriter.overview.readReplicaStale'), 'warning') : badge(t('pages.skywriter.overview.readReplicaFresh'), 'secondary')}
        </div>
        <dl class="row small mb-0">
          <dt class="col-5 col-lg-3">${escapeHtml(t('pages.skywriter.overview.controlPlaneLeader'))}</dt><dd class="col-7 col-lg-3">${escapeHtml(controlPlane.leaderNodeId || '-')}</dd>
          <dt class="col-5 col-lg-3">${escapeHtml(t('pages.skywriter.overview.controlPlaneEpoch'))}</dt><dd class="col-7 col-lg-3">${escapeHtml(String(controlPlane.leaderEpoch))}</dd>
          <dt class="col-5 col-lg-3">${escapeHtml(t('pages.skywriter.overview.controlPlaneQuorum'))}</dt><dd class="col-7 col-lg-3">${escapeHtml(String(controlPlane.healthyNodes))} / ${escapeHtml(String(controlPlane.quorumSize))}</dd>
          <dt class="col-5 col-lg-3">${escapeHtml(t('pages.skywriter.overview.controlPlaneFailover'))}</dt><dd class="col-7 col-lg-3">${escapeHtml(skywriterDate(controlPlane.lastFailoverAt))}</dd>
          <dt class="col-5 col-lg-3">${escapeHtml(t('pages.skywriter.overview.controlPlaneFencing'))}</dt><dd class="col-7 col-lg-3">${escapeHtml(controlPlane.fencingStateLabel || '-')}${controlPlane.fencingReasonLabel ? ` (${escapeHtml(controlPlane.fencingReasonLabel)})` : ''}</dd>
          <dt class="col-5 col-lg-3">${escapeHtml(t('pages.skywriterSettings.replicaMaxLagLabel'))}</dt><dd class="col-7 col-lg-3">${escapeHtml(String(controlPlane.replicationLagSeconds))}s / ${escapeHtml(String(controlPlane.maxLagSeconds))}s</dd>
        </dl>
      </div>
    </section>` : ''}
    ${renderReadinessCard(readinessData)}
    <section class="tt-card tt-card-table mb-3" data-skywriter-secret-refs>
      ${renderCardHead({ titleHtml: `<i class="bi bi-key me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.secretRefsTitle'))} (${secretRefs.length})`, subtitleHtml: escapeHtml(t('pages.skywriterSettings.secretRefsSubtitle')), actionsHtml: canManageSecrets ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-add-secret-ref><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.secretRefAdd'))}</button>` : '' })}
      <div class="tt-card-body">
        ${renderAlert({ tone: 'secondary', icon: 'bi-shield-lock', contentHtml: escapeHtml(t('pages.skywriterSettings.secretRefNoValues')) })}
        ${secretRefs.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-secret-refs-table>
          <thead><tr>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.secretRefColName'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.secretRefColProvider'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.secretRefColPurpose'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.secretRefColScope'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.secretRefColLocator'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
            <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
          </tr></thead>
          <tbody>${secretRefs.map((ref) => {
            const redacted = Array.isArray(ref.redactedFields) && ref.redactedFields.includes('path');
            const locator = redacted ? t('pages.skywriterSettings.secretRefLocatorHidden') : `${ref.provider || ''}://${ref.path || ''}${ref.key ? '#' + ref.key : ''}`;
            return `<tr data-skywriter-secret-ref-row="${escapeHtml(ref.id || '')}">
              <td><span class="fw-semibold">${escapeHtml(ref.name || '')}</span>${ref.description ? `<div class="small text-body-secondary">${escapeHtml(ref.description)}</div>` : ''}</td>
              <td>${escapeHtml(ref.provider || '-')}</td>
              <td>${escapeHtml(ref.purpose || '-')}</td>
              <td>${escapeHtml(ref.scope || '-')}${ref.siteName ? ` / ${escapeHtml(ref.siteName)}` : ''}${ref.hostName ? ` / ${escapeHtml(ref.hostName)}` : ''}</td>
              <td class="small ${redacted ? 'text-body-secondary' : 'tt-mono'}">${escapeHtml(locator)}</td>
              <td>${badge(String(ref.resolutionStatus || (ref.active ? 'unresolved' : 'disabled')), secretRefStatusTone(ref.resolutionStatus))}${ref.hasValue ? '' : ` <span class="small text-body-secondary">${escapeHtml(t('pages.skywriterSettings.secretRefNoValueBadge'))}</span>`}</td>
              <td class="text-end text-nowrap">${canManageSecrets ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-secret-ref="${escapeHtml(ref.id || '')}">${escapeHtml(t('pages.skywriter.edit'))}</button>${ref.active !== false ? ` <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-deactivate-secret-ref="${escapeHtml(ref.id || '')}" data-skywriter-secret-name="${escapeHtml(ref.name || '')}">${escapeHtml(t('pages.skywriterSettings.secretRefDeactivate'))}</button>` : ''}` : ''}</td>
            </tr>`;
          }).join('')}</tbody>
        </table></div>` : `<div class="text-body-secondary small" data-skywriter-secret-refs-empty>${escapeHtml(t('pages.skywriterSettings.secretRefsEmpty'))}</div>`}
      </div>
    </section>
    <section class="tt-card tt-card-table mb-3" data-skywriter-enrollments>
      ${renderCardHead({ titleHtml: `<i class="bi bi-person-plus me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.enrollmentsTitle'))} (${enrollments.length})`, subtitleHtml: escapeHtml(t('pages.skywriterSettings.enrollmentsSubtitle')), actionsHtml: canManageEnrollment ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-add-enrollment><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.enrollmentAdd'))}</button>` : '' })}
      <div class="tt-card-body">
        ${renderAlert({ tone: 'secondary', icon: 'bi-key', contentHtml: escapeHtml(t('pages.skywriterSettings.enrollmentNoTokenNotice')) })}
        ${enrollments.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-enrollments-table>
          <thead><tr>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.enrollmentColId'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.enrollmentColTarget'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.enrollmentColStatus'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.enrollmentColExpires'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.enrollmentColUses'))}</th>
            <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
          </tr></thead>
          <tbody>${enrollments.map((row) => {
            const status = String(row.status || '');
            const active = ['pending', 'issued'].includes(status);
            const rowRotate = canManageEnrollment && status !== 'revoked';
            const rowClaim = canManageEnrollment && status === 'issued';
            const rowRevoke = canManageEnrollment && status !== 'revoked';
            const rowDelete = canManageEnrollment && !active;
            return `<tr data-skywriter-enrollment-row="${escapeHtml(row.id || '')}" data-skywriter-enrollment-status="${escapeHtml(status)}">
              <td><span class="fw-semibold tt-mono">${escapeHtml(row.id || '')}</span><div class="small text-body-secondary tt-mono">${escapeHtml(row.tokenPrefix || '')}</div></td>
              <td>${escapeHtml(row.targetType || '')} / ${escapeHtml(row.targetName || row.targetId || '')}<div class="small text-body-secondary">${escapeHtml(row.siteName || row.siteId || '')}</div></td>
              <td>${skywriterStatusBadge(status, row.statusLabel || status)}</td>
              <td class="small text-body-secondary">${escapeHtml(skywriterDate(row.expiresAt))}</td>
              <td class="small">${escapeHtml(String(row.uses ?? 0))} / ${escapeHtml(String(row.maxUses ?? 1))}</td>
              <td class="text-end text-nowrap">
                ${rowClaim ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-claim-enrollment="${escapeHtml(row.id || '')}">${escapeHtml(t('pages.skywriterSettings.enrollmentClaim'))}</button>` : ''}
                ${rowRotate ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-rotate-enrollment="${escapeHtml(row.id || '')}">${escapeHtml(t('pages.skywriterSettings.enrollmentRotate'))}</button>` : ''}
                ${rowRevoke ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-revoke-enrollment="${escapeHtml(row.id || '')}">${escapeHtml(t('pages.skywriterSettings.enrollmentRevoke'))}</button>` : ''}
                ${rowDelete ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-enrollment="${escapeHtml(row.id || '')}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
              </td>
            </tr>`;
          }).join('')}</tbody>
        </table></div>` : `<div class="text-body-secondary small" data-skywriter-enrollments-empty>${escapeHtml(t('pages.skywriterSettings.enrollmentsEmpty'))}</div>`}
      </div>
    </section>
    <section class="tt-card tt-card-table mb-3" data-skywriter-identity-credentials>
      ${renderCardHead({ titleHtml: `<i class="bi bi-patch-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.identityCredentialsTitle'))} (${identityCredentials.length})`, subtitleHtml: escapeHtml(t('pages.skywriterSettings.identityCredentialsSubtitle')) })}
      <div class="tt-card-body">
        ${identityCredentials.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-identity-credentials-table>
          <thead><tr>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.credentialColTarget'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.credentialColStatus'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.credentialColCertificate'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.credentialColRotation'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriterSettings.credentialColKey'))}</th>
            <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
          </tr></thead>
          <tbody>${identityCredentials.map((row) => {
            const targetType = String(row.targetType || '');
            const status = String(row.status || '');
            const canAct = canManageCredential && ['site_cell', 'host_agent'].includes(targetType);
            const canRotate = canAct && status !== 'revoked';
            const canRevoke = canAct && status !== 'revoked';
            return `<tr data-skywriter-identity-credential-row="${escapeHtml(row.id || '')}" data-skywriter-credential-target-type="${escapeHtml(targetType)}">
              <td><span class="fw-semibold">${escapeHtml(row.targetTypeLabel || targetType)}</span><div class="small text-body-secondary">${escapeHtml(row.targetName || row.targetId || '')}${row.siteName ? ` - ${escapeHtml(row.siteName)}` : ''}</div></td>
              <td>${skywriterStatusBadge(status, row.statusLabel || status)}</td>
              <td class="small tt-mono">${escapeHtml(row.certificateSerial || row.fingerprintSha256 ? String(row.certificateSerial || '').slice(0, 24) : '-')}${row.fingerprintSha256 ? `<div class="text-body-secondary">${escapeHtml(String(row.fingerprintSha256).slice(0, 16))}…</div>` : ''}</td>
              <td class="small">${escapeHtml(String(row.rotationSerial ?? 0))}<div class="text-body-secondary">${escapeHtml(skywriterDate(row.lastRotatedAt))}</div></td>
              <td class="small tt-mono">${escapeHtml(row.keyId || row.keyRef || '-')}${row.keyVersion ? ` v${escapeHtml(String(row.keyVersion))}` : ''}</td>
              <td class="text-end text-nowrap">
                ${canRotate ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-rotate-identity-credential="${escapeHtml(row.id || '')}">${escapeHtml(t('pages.skywriterSettings.rotateCredential'))}</button>` : ''}
                ${canRevoke ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-revoke-identity-credential="${escapeHtml(row.id || '')}">${escapeHtml(t('pages.skywriterSettings.revokeCredential'))}</button>` : ''}
              </td>
            </tr>`;
          }).join('')}</tbody>
        </table></div>` : `<div class="text-body-secondary small" data-skywriter-identity-credentials-empty>${escapeHtml(t('pages.skywriterSettings.identityCredentialsEmpty'))}</div>`}
      </div>
    </section>
    <section class="tt-card mb-3" data-skywriter-console-signing-key>
      ${renderCardHead({ titleHtml: `<i class="bi bi-key-fill me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.consoleSigningKeyTitle'))}`, subtitleHtml: escapeHtml(t('pages.skywriterSettings.consoleSigningKeySubtitle')), actionsHtml: canManageConsoleKey ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-rotate-console-signing-key><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.rotateCredential'))}</button>${consoleKey && consoleKey.status !== 'revoked' ? ` <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-revoke-console-signing-key>${escapeHtml(t('pages.skywriterSettings.revokeCredential'))}</button>` : ''}` : '' })}
      <div class="tt-card-body">
        ${consoleKey ? `<div class="d-flex flex-wrap gap-2 align-items-center mb-2">${skywriterStatusBadge(consoleKey.status || 'active', consoleKey.statusLabel || consoleKey.status || '')} ${badge(String(consoleKey.keyVersion ? 'v' + consoleKey.keyVersion : '-'), 'secondary')}</div>
        <dl class="row small mb-0">
          <dt class="col-5 col-lg-3">${escapeHtml(t('pages.skywriterSettings.credentialColKey'))}</dt><dd class="col-7 col-lg-3 tt-mono">${escapeHtml(consoleKey.keyId || '-')}</dd>
          <dt class="col-5 col-lg-3">${escapeHtml(t('pages.skywriterSettings.credentialColRotation'))}</dt><dd class="col-7 col-lg-3">${escapeHtml(String(consoleKey.rotationSerial ?? 0))} / ${escapeHtml(skywriterDate(consoleKey.lastRotatedAt))}</dd>
          <dt class="col-5 col-lg-3">${escapeHtml(t('pages.skywriterSettings.credentialColCertificate'))}</dt><dd class="col-7 col-lg-3 tt-mono">${escapeHtml(String(consoleKey.fingerprintSha256 || '-').slice(0, 24))}</dd>
          <dt class="col-5 col-lg-3">${escapeHtml(t('pages.skywriterSettings.consoleSigningKeySecretRef'))}</dt><dd class="col-7 col-lg-3 tt-mono">${escapeHtml(consoleKey.secretRefId || '-')}</dd>
        </dl>` : `<div class="text-body-secondary small" data-skywriter-console-signing-key-empty>${escapeHtml(t('pages.skywriterSettings.consoleSigningKeyEmpty'))}</div>`}
      </div>
    </section>
    <div class="row g-3">
      <div class="col-lg-5">
        <section class="tt-card h-100" data-skywriter-settings-health>
          ${renderCardHead({ titleHtml: `<i class="bi bi-activity me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.providerHealthTitle'))}`, subtitleHtml: escapeHtml(providerModeLabel(healthSummary.mode || settings.providerMode || 'local')) })}
          <div class="tt-card-body">
            <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
              ${badge(healthSummary.label, healthSummary.tone, healthSummary.status === 'ok' ? 'bi-check-circle' : 'bi-exclamation-triangle')}
              ${healthSummary.version ? badge(healthSummary.version, 'secondary') : ''}
            </div>
            <div class="small text-body-secondary">${escapeHtml(healthSummary.message || t('pages.skywriter.overview.noCapabilities'))}</div>
          </div>
        </section>
      </div>
      <div class="col-lg-7">
        <section class="tt-card h-100" data-skywriter-settings-billing>
          ${renderCardHead({ titleHtml: `<i class="bi bi-receipt me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriterSettings.billingTitle'))}`, subtitleHtml: escapeHtml(t('pages.skywriterSettings.metricsSubtitle')) })}
          <div class="tt-card-body">
            ${renderAlert({ tone: billing.enabled ? 'warning' : 'info', icon: billing.enabled ? 'bi-receipt' : 'bi-info-circle', contentHtml: escapeHtml(t(billing.enabled ? 'pages.skywriterSettings.billingEnabled' : 'pages.skywriterSettings.billingDisabled')) })}
            ${metrics.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-settings-metrics>
              <thead><tr>
                <th scope="col">${escapeHtml(t('pages.skywriterSettings.colMetric'))}</th>
                <th scope="col">${escapeHtml(t('pages.skywriterSettings.colUnit'))}</th>
                <th scope="col">${escapeHtml(t('pages.skywriterSettings.colBillable'))}</th>
              </tr></thead>
              <tbody>${metrics.map((metric) => `<tr>
                <td><div class="fw-semibold">${escapeHtml(metric.label || metric.id || '')}</div><div class="small text-body-secondary tt-mono">${escapeHtml(metric.id || '')}</div></td>
                <td class="tt-mono small">${escapeHtml(metric.unit || '')}</td>
                <td>${metric.billableCandidate ? badge(t('pages.skywriterSettings.billableYes'), 'info') : badge(t('pages.skywriterSettings.billableNo'), 'secondary')}</td>
              </tr>`).join('')}</tbody>
            </table></div>` : ''}
          </div>
        </section>
      </div>
    </div>
  </div>`;
  enhanceSkywriterTables(shell.contentEl);

  const form = shell.contentEl.querySelector('[data-skywriter-settings-form]');
  shell.contentEl.querySelector('[data-skywriter-control-plane-refresh]')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    button.disabled = true;
    try {
      await dataSource.refreshSkywriterControlPlane({});
      toast(t('pages.skywriterSettings.controlPlaneRefreshed'), { type: 'success', title: t('pages.skywriterSettings.title') });
      await renderSkywriterSettingsPage();
    } catch (error) {
      button.disabled = false;
      toast(error?.message || t('pages.skywriterSettings.controlPlaneActionFailed'), { type: 'danger', title: t('pages.skywriterSettings.title') });
    }
  });
  shell.contentEl.querySelector('[data-skywriter-control-plane-failover]')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    const ok = await confirmDialog({ title: t('pages.skywriterSettings.controlPlaneFailoverTitle'), message: t('pages.skywriterSettings.controlPlaneFailoverMessage'), confirmLabel: t('pages.skywriterSettings.controlPlaneFailover'), variant: 'warning' });
    if (!ok) return;
    button.disabled = true;
    try {
      await dataSource.failoverSkywriterControlPlane({});
      toast(t('pages.skywriterSettings.controlPlaneFailedOver'), { type: 'success', title: t('pages.skywriterSettings.title') });
      await renderSkywriterSettingsPage();
    } catch (error) {
      button.disabled = false;
      toast(error?.message || t('pages.skywriterSettings.controlPlaneActionFailed'), { type: 'danger', title: t('pages.skywriterSettings.title') });
    }
  });
  shell.contentEl.querySelector('[data-skywriter-add-secret-ref]')?.addEventListener('click', () => openSecretRefModal(null, () => renderSkywriterSettingsPage()));
  shell.contentEl.querySelectorAll('[data-skywriter-edit-secret-ref]').forEach((button) => {
    const ref = secretRefs.find((row) => row.id === button.dataset.skywriterEditSecretRef);
    if (ref) button.addEventListener('click', () => openSecretRefModal(ref, () => renderSkywriterSettingsPage()));
  });
  shell.contentEl.querySelectorAll('[data-skywriter-deactivate-secret-ref]').forEach((button) => {
    button.addEventListener('click', async () => {
      const id = button.dataset.skywriterDeactivateSecretRef;
      const name = button.dataset.skywriterSecretName || id;
      const ok = await confirmDialog({
        title: t('pages.skywriterSettings.secretRefDeactivateTitle'),
        message: t('pages.skywriterSettings.secretRefDeactivateMessage', { name }),
        confirmLabel: t('pages.skywriterSettings.secretRefDeactivate'),
        variant: 'danger',
      });
      if (!ok) return;
      button.disabled = true;
      try {
        await dataSource.deactivateSkywriterSecretRef(id);
        toast(t('pages.skywriterSettings.secretRefDeactivated'), { type: 'success', title: t('pages.skywriterSettings.title') });
        await renderSkywriterSettingsPage();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriterSettings.secretRefFailed'), { type: 'danger', title: t('pages.skywriterSettings.title') });
      }
    });
  });
  shell.contentEl.querySelector('[data-skywriter-refresh-readiness]')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    button.disabled = true;
    try {
      await renderSkywriterSettingsPage();
    } catch (error) {
      button.disabled = false;
      toast(error?.message || t('pages.skywriterSettings.saveFailedMessage'), { type: 'danger', title: t('pages.skywriterSettings.title') });
    }
  });
  shell.contentEl.querySelector('[data-skywriter-add-enrollment]')?.addEventListener('click', async () => {
    try {
      const values = { siteId: storeSiteIdDefault(), targetType: 'site_cell', targetId: '', ttlSeconds: 3600, description: '' };
      const result = await openFormModal({
        title: t('pages.skywriterSettings.enrollmentAdd'),
        formName: 'skywriter_enrollment', values,
        submitLabel: t('pages.skywriterSettings.enrollmentAdd'),
        onSubmit: async (payload) => dataSource.createSkywriterEnrollment(payload),
      });
      if (!result) return;
      toast(t('pages.skywriterSettings.enrollmentCreated'), { type: 'success', title: t('pages.skywriterSettings.title') });
      await renderSkywriterSettingsPage();
      openEnrollmentTokenModal(result);
    } catch (error) {
      toast(error?.message || t('pages.skywriterSettings.enrollmentActionFailed'), { type: 'danger', title: t('pages.skywriterSettings.title') });
    }
  });
  shell.contentEl.querySelectorAll('[data-skywriter-claim-enrollment]').forEach((button) => {
    button.addEventListener('click', async () => {
      const id = button.dataset.skywriterClaimEnrollment;
      try {
        const result = await openFormModal({
          title: t('pages.skywriterSettings.enrollmentClaim'),
          formName: 'skywriter_enrollment_claim', values: { token: '', siteId: '', targetType: '', targetId: '' },
          submitLabel: t('pages.skywriterSettings.enrollmentClaim'),
          onSubmit: async (payload) => {
            const body = { ...payload };
            if (!body.siteId) delete body.siteId;
            if (!body.targetType) delete body.targetType;
            if (!body.targetId) delete body.targetId;
            return dataSource.claimSkywriterEnrollment(body);
          },
        });
        if (!result) return;
        toast(t('pages.skywriterSettings.enrollmentClaimed'), { type: 'success', title: t('pages.skywriterSettings.title') });
        await renderSkywriterSettingsPage();
      } catch (error) {
        toast(error?.message || t('pages.skywriterSettings.enrollmentActionFailed'), { type: 'danger', title: t('pages.skywriterSettings.title') });
      }
    });
  });
  shell.contentEl.querySelectorAll('[data-skywriter-rotate-enrollment]').forEach((button) => {
    button.addEventListener('click', async () => {
      const id = button.dataset.skywriterRotateEnrollment;
      const ok = await confirmDialog({ title: t('pages.skywriterSettings.enrollmentRotateTitle'), message: t('pages.skywriterSettings.enrollmentRotateMessage'), confirmLabel: t('pages.skywriterSettings.enrollmentRotate'), variant: 'primary' });
      if (!ok) return;
      button.disabled = true;
      try {
        const result = await dataSource.rotateSkywriterEnrollment(id, {});
        toast(t('pages.skywriterSettings.enrollmentRotated'), { type: 'success', title: t('pages.skywriterSettings.title') });
        await renderSkywriterSettingsPage();
        openEnrollmentTokenModal(result);
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriterSettings.enrollmentActionFailed'), { type: 'danger', title: t('pages.skywriterSettings.title') });
      }
    });
  });
  shell.contentEl.querySelectorAll('[data-skywriter-revoke-enrollment]').forEach((button) => {
    button.addEventListener('click', async () => {
      const id = button.dataset.skywriterRevokeEnrollment;
      const ok = await confirmDialog({ title: t('pages.skywriterSettings.enrollmentRevokeTitle'), message: t('pages.skywriterSettings.enrollmentRevokeMessage'), confirmLabel: t('pages.skywriterSettings.enrollmentRevoke'), variant: 'danger' });
      if (!ok) return;
      button.disabled = true;
      try {
        await dataSource.revokeSkywriterEnrollment(id, { reason: 'operator_revoked' });
        toast(t('pages.skywriterSettings.enrollmentRevoked'), { type: 'success', title: t('pages.skywriterSettings.title') });
        await renderSkywriterSettingsPage();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriterSettings.enrollmentActionFailed'), { type: 'danger', title: t('pages.skywriterSettings.title') });
      }
    });
  });
  shell.contentEl.querySelectorAll('[data-skywriter-delete-enrollment]').forEach((button) => {
    button.addEventListener('click', async () => {
      const id = button.dataset.skywriterDeleteEnrollment;
      const ok = await confirmDialog({ title: t('pages.skywriterSettings.enrollmentDeleteTitle'), message: t('pages.skywriterSettings.enrollmentDeleteMessage'), confirmLabel: t('pages.skywriter.delete'), variant: 'danger' });
      if (!ok) return;
      button.disabled = true;
      try {
        await dataSource.deleteSkywriterEnrollment(id);
        toast(t('pages.skywriterSettings.enrollmentDeleted'), { type: 'success', title: t('pages.skywriterSettings.title') });
        await renderSkywriterSettingsPage();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriterSettings.enrollmentActionFailed'), { type: 'danger', title: t('pages.skywriterSettings.title') });
      }
    });
  });
  shell.contentEl.querySelectorAll('[data-skywriter-rotate-identity-credential]').forEach((button) => {
    button.addEventListener('click', async () => {
      const id = button.dataset.skywriterRotateIdentityCredential;
      const credential = identityCredentials.find((row) => row.id === id);
      if (!credential) return;
      try {
        const result = await openFormModal({
          title: t('pages.skywriterSettings.rotateCredentialTitle'),
          formName: 'skywriter_identity_rotate', values: { secretRefId: credential.secretRefId || '', keyRef: credential.keyRef || '' },
          submitLabel: t('pages.skywriterSettings.rotateCredential'),
          onSubmit: async (payload) => (credential.targetType === 'site_cell'
            ? dataSource.rotateSkywriterSiteCellCredential(credential.targetId, payload)
            : dataSource.rotateSkywriterHostCredential(credential.targetId, payload)),
        });
        if (!result) return;
        toast(t('pages.skywriterSettings.credentialRotated'), { type: 'success', title: t('pages.skywriterSettings.title') });
        await renderSkywriterSettingsPage();
      } catch (error) {
        toast(error?.message || t('pages.skywriterSettings.credentialActionFailed'), { type: 'danger', title: t('pages.skywriterSettings.title') });
      }
    });
  });
  shell.contentEl.querySelectorAll('[data-skywriter-revoke-identity-credential]').forEach((button) => {
    button.addEventListener('click', async () => {
      const id = button.dataset.skywriterRevokeIdentityCredential;
      const credential = identityCredentials.find((row) => row.id === id);
      if (!credential) return;
      const ok = await confirmDialog({ title: t('pages.skywriterSettings.revokeCredentialTitle'), message: t('pages.skywriterSettings.revokeCredentialMessage'), confirmLabel: t('pages.skywriterSettings.revokeCredential'), variant: 'danger' });
      if (!ok) return;
      button.disabled = true;
      try {
        const result = credential.targetType === 'site_cell'
          ? await dataSource.revokeSkywriterSiteCellCredential(credential.targetId, { reason: 'operator_revoked' })
          : await dataSource.revokeSkywriterHostCredential(credential.targetId, { reason: 'operator_revoked' });
        toast(t('pages.skywriterSettings.credentialRevoked'), { type: 'success', title: t('pages.skywriterSettings.title') });
        await renderSkywriterSettingsPage();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriterSettings.credentialActionFailed'), { type: 'danger', title: t('pages.skywriterSettings.title') });
      }
    });
  });
  shell.contentEl.querySelector('[data-skywriter-rotate-console-signing-key]')?.addEventListener('click', async () => {
    try {
      const result = await openFormModal({
        title: t('pages.skywriterSettings.rotateCredentialTitle'),
        formName: 'skywriter_console_signing_key', values: { secretRefId: consoleKey?.secretRefId || '', keyRef: consoleKey?.keyRef || '' },
        submitLabel: t('pages.skywriterSettings.rotateCredential'),
        onSubmit: async (payload) => dataSource.rotateSkywriterConsoleSigningKey(payload),
      });
      if (!result) return;
      toast(t('pages.skywriterSettings.consoleKeyRotated'), { type: 'success', title: t('pages.skywriterSettings.title') });
      await renderSkywriterSettingsPage();
    } catch (error) {
      toast(error?.message || t('pages.skywriterSettings.credentialActionFailed'), { type: 'danger', title: t('pages.skywriterSettings.title') });
    }
  });
  shell.contentEl.querySelector('[data-skywriter-revoke-console-signing-key]')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    const ok = await confirmDialog({ title: t('pages.skywriterSettings.revokeCredentialTitle'), message: t('pages.skywriterSettings.revokeConsoleKeyMessage'), confirmLabel: t('pages.skywriterSettings.revokeCredential'), variant: 'danger' });
    if (!ok) return;
    button.disabled = true;
    try {
      await dataSource.revokeSkywriterConsoleSigningKey({ reason: 'operator_revoked' });
      toast(t('pages.skywriterSettings.consoleKeyRevoked'), { type: 'success', title: t('pages.skywriterSettings.title') });
      await renderSkywriterSettingsPage();
    } catch (error) {
      button.disabled = false;
      toast(error?.message || t('pages.skywriterSettings.credentialActionFailed'), { type: 'danger', title: t('pages.skywriterSettings.title') });
    }
  });
  form?.addEventListener('submit', async (event) => {
    event.preventDefault();
    if (!canManage) return;
    const button = form.querySelector('[data-skywriter-settings-save]');
    if (button) button.disabled = true;
    const allowedRaw = form.querySelector('[data-skywriter-settings-allowed-hosts]')?.value || '';
    const allowedHostsList = allowedRaw.split(/[\r\n,]+/).map((entry) => entry.trim()).filter(Boolean);
    const failoverRaw = form.querySelector('[data-skywriter-settings-failover-endpoints]')?.value || '';
    const failoverList = failoverRaw.split(/[\r\n,]+/).map((entry) => entry.trim()).filter(Boolean);
    try {
      await dataSource.saveSkywriterSettings({
        providerMode: form.querySelector('[data-skywriter-settings-mode]')?.value || 'local',
        baseUrl: form.querySelector('[data-skywriter-settings-base-url]')?.value || '',
        allowedHosts: allowedHostsList,
        allowPrivateHosts: Boolean(form.querySelector('[data-skywriter-settings-allow-private]')?.checked),
        verifyTls: Boolean(form.querySelector('[data-skywriter-settings-verify-tls]')?.checked),
        mtlsCertPath: form.querySelector('[data-skywriter-settings-mtls-cert]')?.value || '',
        mtlsKeyPath: form.querySelector('[data-skywriter-settings-mtls-key]')?.value || '',
        caCertPath: form.querySelector('[data-skywriter-settings-ca-cert]')?.value || '',
        timeoutSeconds: Number(form.querySelector('[data-skywriter-settings-timeout]')?.value || 10),
        maxResponseBytes: Number(form.querySelector('[data-skywriter-settings-max-response]')?.value || 1048576),
        retryCount: Number(form.querySelector('[data-skywriter-settings-retries]')?.value || 2),
        haMode: form.querySelector('[data-skywriter-settings-ha-mode]')?.value || 'single',
        failoverEndpoints: failoverList,
        readReplicaMaxLagSeconds: Number(form.querySelector('[data-skywriter-settings-replica-lag]')?.value || 60),
        deploymentMode: form.querySelector('[data-skywriter-settings-deployment-mode]')?.value || 'development',
        productionAckAuthHardening: Boolean(form.querySelector('[data-skywriter-settings-ack-auth]')?.checked),
        productionAckProviderHardening: Boolean(form.querySelector('[data-skywriter-settings-ack-provider]')?.checked),
        billingMode: form.querySelector('[data-skywriter-settings-billing-mode]')?.value || 'disabled',
        billingAckFinanceReview: Boolean(form.querySelector('[data-skywriter-settings-billing-ack]')?.checked),
      });
      toast(t('pages.skywriterSettings.savedToast'), { type: 'success', title: t('pages.skywriterSettings.title') });
      await renderSkywriterSettingsPage();
    } catch (error) {
      if (button) button.disabled = false;
      const fields = error?.fields && typeof error.fields === 'object' ? Object.values(error.fields).filter(Boolean) : [];
      toast(fields[0] || error?.message || t('pages.skywriterSettings.saveFailedMessage'), { type: 'danger', title: t('pages.skywriterSettings.saveFailedTitle') });
    }
  });
}
