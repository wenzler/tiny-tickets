/**
 * Skywriter - declarative infrastructure control-plane app shell.
 * Stage 1 foundation: overview, platform fleet sites, tenant operations and
 * observed projections, audit log and Microsoft-style sentence-case navigation.
 */
import { dataSource } from '../data/index.js';
import { enhanceSkywriterTables } from '../ui/skywriter-tables.js';
import { store } from '../core/store.js';
import { canOperation, hasAnyCapability } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal, openModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { renderAlert, renderCardHead, renderEmptyState, renderLinkStatCard, renderLoadingCard } from '../ui/components.js';
import { renderErrorPage, pageErrorHtml, renderPluginLoadError, errorStatus } from '../ui/page-error.js';
import { renderSkywriterSidebar } from '../ui/plugin-sidebar.js';
import { t, tOptional } from '../i18n/messages.js';
import {
  skywriterDate, skywriterEscape, skywriterOperationTypeLabel, skywriterProviderHealthSummary,
  skywriterProviderModeLabel, skywriterSafeJson, skywriterSiteLabel, skywriterStateLabel, skywriterStatusBadge, skywriterStatusTone,
  skywriterControlPlaneSummary,
} from '../ui/skywriter-widgets.js';

const PLACEHOLDER_SECTIONS = {
  hosts: { titleKey: 'pages.skywriter.placeholder.hostsTitle', subtitleKey: 'pages.skywriter.placeholder.hostsSubtitle', icon: 'bi-hdd-rack' },
  'virtual-machines': { titleKey: 'pages.skywriter.placeholder.virtualMachinesTitle', subtitleKey: 'pages.skywriter.placeholder.virtualMachinesSubtitle', icon: 'bi-pc-display' },
  storage: { titleKey: 'pages.skywriter.placeholder.storageTitle', subtitleKey: 'pages.skywriter.placeholder.storageSubtitle', icon: 'bi-hdd-stack' },
  networks: { titleKey: 'pages.skywriter.placeholder.networksTitle', subtitleKey: 'pages.skywriter.placeholder.networksSubtitle', icon: 'bi-diagram-3' },
  templates: { titleKey: 'pages.skywriter.placeholder.templatesTitle', subtitleKey: 'pages.skywriter.placeholder.templatesSubtitle', icon: 'bi-file-earmark-richtext' },
  images: { titleKey: 'pages.skywriter.placeholder.imagesTitle', subtitleKey: 'pages.skywriter.placeholder.imagesSubtitle', icon: 'bi-disc' },
  approvals: { titleKey: 'pages.skywriter.placeholder.approvalsTitle', subtitleKey: 'pages.skywriter.placeholder.approvalsSubtitle', icon: 'bi-check2-square' },
};

function cleanPath(ctx) {
  let path = String(ctx?.path || '');
  if (!path) {
    const raw = String(window.location.hash || '').replace(/^#/, '');
    path = raw.split('?')[0] || '/skywriter';
  }
  return path.split('?')[0] || '/skywriter';
}

function activeKeyForPath(path) {
  if (path.startsWith('/skywriter/site-cells')) return 'site-cells';
  if (path.startsWith('/skywriter/sites')) return 'sites';
  if (path.startsWith('/skywriter/hosts')) return 'hosts';
  if (path.startsWith('/skywriter/virtual-machines')) return 'virtual-machines';
  if (path.startsWith('/skywriter/storage')) return 'storage';
  if (path.startsWith('/skywriter/networks')) return 'networks';
  if (path.startsWith('/skywriter/templates')) return 'templates';
  if (path.startsWith('/skywriter/images')) return 'images';
  if (path.startsWith('/skywriter/operations')) return 'operations';
  if (path.startsWith('/skywriter/plans')) return 'plans';
  if (path.startsWith('/skywriter/usage')) return 'usage';
  if (path.startsWith('/skywriter/billing')) return 'billing';
  if (path.startsWith('/skywriter/alerts')) return 'alerts';
  if (path.startsWith('/skywriter/backups')) return 'backups';
  if (path.startsWith('/skywriter/recovery')) return 'recovery';
  if (path.startsWith('/skywriter/upgrades')) return 'upgrades';
  if (path.startsWith('/skywriter/healing')) return 'healing';
  if (path.startsWith('/skywriter/approvals')) return 'approvals';
  if (path.startsWith('/skywriter/audit-log')) return 'audit-log';
  return 'overview';
}

function siteRowHtml(site, canManage) {
  const canEdit = canOperation('skywriter_site', 'update', site, { capabilityFallback: [] });
  const canDelete = canOperation('skywriter_site', 'delete', site, { capabilityFallback: [] });
  const observed = Number(site.observedGeneration || 0);
  const desired = Number(site.desiredGeneration || 0);
  const drift = observed < desired;
  return `<tr data-skywriter-site-row="${skywriterEscape(site.id)}">
    <td><a class="fw-semibold" href="#/skywriter/sites/${encodeURIComponent(site.id)}">${skywriterEscape(site.name)}</a>${site.description ? `<div class="small text-body-secondary">${skywriterEscape(site.description)}</div>` : ''}</td>
    <td>${skywriterEscape(site.location || '-')}</td>
    <td>${skywriterStatusBadge(site.status, site.statusLabel || site.status)}</td>
    <td class="text-end">${skywriterEscape(String(desired))}</td>
    <td class="text-end">${drift ? badge(String(observed), 'warning') : skywriterEscape(String(observed))}</td>
    <td class="small text-body-secondary">${skywriterEscape(skywriterDate(site.lastObservedAt))}</td>
    <td class="text-end text-nowrap">
      <a class="btn btn-outline-secondary btn-sm" href="#/skywriter/sites/${encodeURIComponent(site.id)}">${escapeHtml(t('pages.skywriter.viewDetails'))}</a>
      ${canManage && canEdit ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-site="${skywriterEscape(site.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button>` : ''}
      ${canManage && canDelete ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-site="${skywriterEscape(site.id)}" data-skywriter-site-name="${skywriterEscape(site.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
    </td>
  </tr>`;
}

function operationsTableHtml(operations) {
  const rows = Array.isArray(operations) ? operations : [];
  if (!rows.length) {
    return renderEmptyState({ icon: 'bi-arrow-repeat', contentHtml: escapeHtml(t('pages.skywriter.operations.empty')) });
  }
  return `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-operations-table>
    <thead><tr>
      <th scope="col">${escapeHtml(t('pages.skywriter.colType'))}</th>
      <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
      <th scope="col">${escapeHtml(t('pages.skywriter.colSite'))}</th>
      <th scope="col">${escapeHtml(t('pages.skywriter.colResource'))}</th>
      <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colDesired'))}</th>
      <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colObserved'))}</th>
      <th scope="col">${escapeHtml(t('pages.skywriter.colCreated'))}</th>
      <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
    </tr></thead>
    <tbody>${rows.map((operation) => {
      const canRetry = inArrayStatus(operation, ['failed', 'cancelled']) && canOperation('skywriter_operation', 'retry', operation, { capabilityFallback: [] });
      const canCancel = inArrayStatus(operation, ['queued', 'running']) && canOperation('skywriter_operation', 'cancel', operation, { capabilityFallback: [] });
      return `<tr data-skywriter-operation-row="${skywriterEscape(operation.id)}">
        <td><a class="fw-semibold" href="#/skywriter/operations/${encodeURIComponent(operation.id)}">${skywriterEscape(skywriterOperationTypeLabel(operation))}</a><div class="small text-body-secondary tt-mono">${skywriterEscape(operation.id)}</div></td>
        <td>${skywriterStatusBadge(operation.status, operation.statusLabel || operation.status)}${operation.error ? `<div class="small text-danger">${skywriterEscape(operation.error)}</div>` : ''}</td>
        <td>${skywriterSiteHtml(operation.siteId, operation.siteName)}</td>
        <td>${skywriterResourceHtml(operation)}</td>
        <td class="text-end">${skywriterEscape(String(operation.desiredGeneration ?? 0))}</td>
        <td class="text-end">${skywriterEscape(String(operation.observedGeneration ?? 0))}</td>
        <td class="small text-body-secondary">${skywriterEscape(skywriterDate(operation.createdAt))}</td>
        <td class="text-end text-nowrap">
          <a class="btn btn-outline-secondary btn-sm" href="#/skywriter/operations/${encodeURIComponent(operation.id)}">${escapeHtml(t('pages.skywriter.viewDetails'))}</a>
          ${canRetry ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-retry-operation="${skywriterEscape(operation.id)}">${escapeHtml(t('pages.skywriter.retryOperation'))}</button>` : ''}
          ${canCancel ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-cancel-operation="${skywriterEscape(operation.id)}">${escapeHtml(t('pages.skywriter.cancelOperation'))}</button>` : ''}
        </td>
      </tr>`;
    }).join('')}</tbody>
  </table></div>`;
}

function inArrayStatus(operation, statuses) {
  return statuses.includes(String(operation?.status || ''));
}

function skywriterResourceHref(resourceType, resourceId) {
  const type = String(resourceType || '');
  const id = String(resourceId || '');
  if (!id) return '';
  if (type === 'site') return `#/skywriter/sites/${encodeURIComponent(id)}`;
  if (type === 'host') return `#/skywriter/hosts/${encodeURIComponent(id)}`;
  if (type === 'site_cell') return `#/skywriter/site-cells/${encodeURIComponent(id)}`;
  if (['storage_cluster', 'storage_pool', 'volume', 'snapshot'].includes(type)) return '#/skywriter/storage';
  if (['network', 'subnet', 'ip_allocation', 'network_acl', 'fabric_profile'].includes(type)) return '#/skywriter/networks';
  if (['virtual_machine', 'template', 'iso', 'vm_spec', 'vm_pool'].includes(type)) return '#/skywriter/virtual-machines';
  if (type === 'cluster') return '#/skywriter/hosts';
  return '';
}

function skywriterSiteHtml(siteId, siteName) {
  const id = String(siteId || '');
  const name = String(siteName || '');
  if (!id) return name ? skywriterEscape(name) : '-';
  return `<a href="#/skywriter/sites/${encodeURIComponent(id)}">${skywriterEscape(name || id)}</a>`;
}

function skywriterResourceHtml(resource) {
  const type = String(resource?.resourceType || '');
  const id = String(resource?.resourceId || '');
  const rawName = String(resource?.resourceName || '');
  const name = rawName || id;
  const typeLabel = String(resource?.resourceTypeLabel || type).trim();
  if (!type && !id && !name) return '-';
  if (!name) return skywriterEscape(typeLabel || '-');
  const href = skywriterResourceHref(type, id);
  const labelHtml = href
    ? `<a class="fw-semibold" href="${href}">${skywriterEscape(name)}</a>`
    : `<span class="fw-semibold">${skywriterEscape(name)}</span>`;
  const meta = [];
  if (typeLabel) meta.push(typeLabel);
  if (id && rawName && rawName !== id) meta.push(id);
  const secondaryClass = id && rawName && rawName !== id ? 'small text-body-secondary tt-mono' : 'small text-body-secondary';
  return `${labelHtml}${meta.length ? `<div class="${secondaryClass}">${skywriterEscape(meta.join(' / '))}</div>` : ''}`;
}

function skywriterOperationLabel(operation) {
  if (operation && typeof operation === 'object' && operation.operationTypeLabel) return String(operation.operationTypeLabel);
  const type = operation && typeof operation === 'object' ? (operation.operationType || '') : String(operation || '');
  return skywriterOperationTypeLabel({ type });
}

function skywriterApprovalHtml(operation) {
  const id = String(operation?.approvalId || '');
  const title = String(operation?.approvalTitle || '');
  const status = String(operation?.approvalStatus || '');
  if (!id && !title) return '-';
  const titleHtml = title ? `<span class="fw-semibold">${skywriterEscape(title)}</span>` : `<span class="tt-mono small">${skywriterEscape(id)}</span>`;
  const statusHtml = status ? ` ${skywriterStatusBadge(status, skywriterStateLabel(status))}` : '';
  const idHtml = title && id ? `<div class="small text-body-secondary tt-mono">${skywriterEscape(id)}</div>` : '';
  return `${titleHtml}${statusHtml}${idHtml}`;
}

function skywriterLeaseResourceHtml(lease) {
  const resource = lease?.resourceId || lease?.resourceName ? skywriterResourceHtml(lease) : '';
  const opLabel = skywriterOperationLabel(lease) || String(lease?.operationId || '');
  const opLink = lease?.operationId ? `<a href="#/skywriter/operations/${encodeURIComponent(lease.operationId)}">${skywriterEscape(opLabel)}</a>` : '';
  const site = lease?.siteId ? skywriterSiteHtml(lease.siteId, lease.siteName) : '';
  const meta = [opLink, site].filter(Boolean).join(' · ');
  if (resource) return `${resource}${meta ? `<div class="small text-body-secondary">${meta}</div>` : ''}`;
  return meta || '-';
}

function bindSiteActions(shell, sites, reload) {
  shell.contentEl.querySelectorAll('[data-skywriter-edit-site]').forEach((button) => {
    const site = sites.find((row) => String(row.id) === button.dataset.skywriterEditSite);
    if (!site) return;
    button.addEventListener('click', () => openSiteModal(site, reload));
  });
  shell.contentEl.querySelectorAll('[data-skywriter-delete-site]').forEach((button) => {
    button.addEventListener('click', async () => {
      const id = button.dataset.skywriterDeleteSite;
      const name = button.dataset.skywriterSiteName || id;
      const ok = await confirmDialog({
        title: t('pages.skywriter.deleteSiteTitle'),
        message: t('pages.skywriter.deleteSiteMessage', { name }),
        confirmLabel: t('pages.skywriter.delete'),
        variant: 'danger',
      });
      if (!ok) return;
      button.disabled = true;
      try {
        await dataSource.deleteSkywriterSite(id);
        toast(t('pages.skywriter.siteDeleted'), { type: 'success', title: t('pages.skywriter.title') });
        await reload();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriter.siteActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    });
  });
}

function bindOperationActions(shell, reload) {
  shell.contentEl.querySelectorAll('[data-skywriter-retry-operation]').forEach((button) => {
    button.addEventListener('click', async () => {
      button.disabled = true;
      try {
        await dataSource.retrySkywriterOperation(button.dataset.skywriterRetryOperation, {});
        toast(t('pages.skywriter.operationRetried'), { type: 'success', title: t('pages.skywriter.title') });
        await reload();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriter.operationFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    });
  });
  shell.contentEl.querySelectorAll('[data-skywriter-cancel-operation]').forEach((button) => {
    button.addEventListener('click', async () => {
      button.disabled = true;
      try {
        await dataSource.cancelSkywriterOperation(button.dataset.skywriterCancelOperation);
        toast(t('pages.skywriter.operationCancelled'), { type: 'success', title: t('pages.skywriter.title') });
        await reload();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriter.operationFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    });
  });
}

async function openSiteModal(site = null, done = null) {
  try {
    const values = site
      ? { name: site.name || '', location: site.location || '', description: site.description || '' }
      : {};
    const result = await openFormModal({
      title: site ? t('pages.skywriter.editSite') : t('pages.skywriter.addSite'),
      formName: 'skywriter_site',
      values,
      submitLabel: site ? t('pages.skywriter.saveSite') : t('pages.skywriter.addSite'),
      onSubmit: async (payload) => {
        if (site) return dataSource.updateSkywriterSite(site.id, payload);
        return dataSource.createSkywriterSite(payload);
      },
    });
    if (!result) return;
    toast(t(site ? 'pages.skywriter.siteUpdated' : 'pages.skywriter.siteCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.siteActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

async function renderOverview(shell, navCtx) {
  const load = async () => {
    const overview = await dataSource.getSkywriterOverview();
    const permissions = overview.permissions || {};
    const provider = overview.provider || {};
    const health = skywriterProviderHealthSummary(provider);
    const sites = Array.isArray(overview.sites) ? overview.sites : [];
    const operations = Array.isArray(overview.recentOperations) ? overview.recentOperations : [];
    const counts = overview.counts || {};
    const capabilities = provider.capabilities || {};
    const supportedFeatures = Array.isArray(capabilities.supportedFeatures) ? capabilities.supportedFeatures : [];
    const features = supportedFeatures.length ? supportedFeatures : (Array.isArray(capabilities.features) ? capabilities.features : []);
    const controlPlane = skywriterControlPlaneSummary(overview.controlPlane);
    const observability = overview.observability && typeof overview.observability === 'object' ? overview.observability : null;
    shell.setHeader({
      title: t('pages.skywriter.overview.title'),
      subtitle: t('pages.skywriter.overview.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${permissions.canManageSites ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-add-site><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.addSite'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-overview>
      <div class="row g-3 mb-3">
        ${renderLinkStatCard({ label: t('pages.skywriter.stats.sites'), value: counts.sites ?? 0, icon: 'bi-geo-alt', href: '#/skywriter/sites', tone: 'primary', dataAttrs: { 'data-skywriter-stat': 'sites' } })}
        ${renderLinkStatCard({ label: t('pages.skywriter.stats.readySites'), value: counts.readySites ?? 0, icon: 'bi-check-circle', href: '#/skywriter/sites', tone: 'success', dataAttrs: { 'data-skywriter-stat': 'ready-sites' } })}
        ${renderLinkStatCard({ label: t('pages.skywriter.stats.operations'), value: counts.operations ?? 0, icon: 'bi-arrow-repeat', href: '#/skywriter/operations', tone: 'info', dataAttrs: { 'data-skywriter-stat': 'operations' } })}
        ${renderLinkStatCard({ label: t('pages.skywriter.stats.observations'), value: counts.observations ?? 0, icon: 'bi-eye', href: '#/skywriter/operations', tone: 'warning', dataAttrs: { 'data-skywriter-stat': 'observations' } })}
      </div>
      <div class="row g-3 mb-3">
        <div class="col-lg-7">
          <section class="tt-card h-100" data-skywriter-provider-card>
            ${renderCardHead({ titleHtml: `<i class="bi bi-hdd-rack me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.overview.providerTitle'))}`, subtitleHtml: escapeHtml(t('pages.skywriter.overview.billingDisabled')) })}
            <div class="tt-card-body">
              <div class="d-flex flex-wrap gap-3 align-items-center mb-2">
                <span>${escapeHtml(t('pages.skywriter.overview.providerMode'))}: ${badge(skywriterProviderModeLabel(provider.mode || 'local'), 'primary', 'bi-plug')}</span>
                <span>${escapeHtml(t('pages.skywriter.overview.providerHealth'))}: ${badge(health.label, health.tone, health.status === 'ok' ? 'bi-check-circle' : 'bi-exclamation-triangle')}</span>
                <span>${escapeHtml(t('pages.skywriter.overview.billingMode'))}: ${badge(String(provider.billingMode || 'disabled'), 'secondary')}</span>
              </div>
              ${health.message ? `<div class="small text-body-secondary">${escapeHtml(health.message)}${health.version ? ` (${escapeHtml(health.version)})` : ''}</div>` : ''}
              <div class="small text-body-secondary mt-2">${escapeHtml(t('pages.skywriter.overview.providerCapabilities'))}: ${features.length ? features.map((item) => badge(String(item), 'info')).join(' ') : escapeHtml(t('pages.skywriter.overview.noCapabilities'))}</div>
              ${counts.failedOperations ? renderAlert({ tone: 'warning', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(String(counts.failedOperations)) + ' ' + escapeHtml(t('pages.skywriter.stats.operations')) }) : ''}
            </div>
          </section>
        </div>
        <div class="col-lg-5">
          <section class="tt-card h-100" data-skywriter-overview-sites>
            ${renderCardHead({ titleHtml: `<i class="bi bi-geo-alt me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.overview.sitesCard'))}`, actionsHtml: `<a class="small" href="#/skywriter/sites">${escapeHtml(t('pages.skywriter.overview.viewAllSites'))}</a>` })}
            <div class="tt-card-body">
              ${sites.length ? `<div class="list-group list-group-flush">${sites.map((site) => `<a class="list-group-item list-group-item-action px-0 py-2" href="#/skywriter/sites/${encodeURIComponent(site.id)}"><div class="d-flex justify-content-between gap-2 align-items-center"><div><strong>${skywriterEscape(site.name)}</strong><div class="small text-body-secondary">${skywriterEscape(site.location || '-')}</div></div>${skywriterStatusBadge(site.status, site.statusLabel || site.status)}</div></a>`).join('')}</div>` : renderEmptyState({ icon: 'bi-geo-alt', contentHtml: escapeHtml(t('pages.skywriter.overview.noSites')) })}
            </div>
          </section>
        </div>
      </div>
      ${controlPlane ? `<section class="tt-card mb-3" data-skywriter-control-plane-card>
        ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.overview.controlPlaneTitle'))}`, subtitleHtml: escapeHtml(t('pages.skywriter.overview.controlPlaneSubtitle')) })}
        <div class="tt-card-body">
          <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
            ${badge(controlPlane.readinessLabel, controlPlane.tone, controlPlane.readiness === 'ready' ? 'bi-check-circle' : 'bi-exclamation-triangle')}
            ${badge(controlPlane.haModeLabel, 'info')}
            ${badge(controlPlane.fencingStateLabel, controlPlane.fenced ? 'danger' : 'secondary', controlPlane.fenced ? 'bi-shield-lock' : 'bi-shield-check')}
            ${controlPlane.replicaStale ? badge(t('pages.skywriter.overview.readReplicaStale'), 'warning') : badge(t('pages.skywriter.overview.readReplicaFresh'), 'secondary')}
          </div>
          <dl class="row small mb-0">
            <dt class="col-sm-3 col-lg-2">${escapeHtml(t('pages.skywriter.overview.controlPlaneLeader'))}</dt><dd class="col-sm-9 col-lg-4">${skywriterEscape(controlPlane.leaderNodeId || '-')}</dd>
            <dt class="col-sm-3 col-lg-2">${escapeHtml(t('pages.skywriter.overview.controlPlaneEpoch'))}</dt><dd class="col-sm-9 col-lg-4">${skywriterEscape(String(controlPlane.leaderEpoch))}</dd>
            <dt class="col-sm-3 col-lg-2">${escapeHtml(t('pages.skywriter.overview.controlPlaneQuorum'))}</dt><dd class="col-sm-9 col-lg-4">${skywriterEscape(String(controlPlane.healthyNodes))} / ${skywriterEscape(String(controlPlane.quorumSize))}</dd>
            <dt class="col-sm-3 col-lg-2">${escapeHtml(t('pages.skywriter.overview.controlPlaneFailover'))}</dt><dd class="col-sm-9 col-lg-4">${skywriterEscape(skywriterDate(controlPlane.lastFailoverAt))}</dd>
            <dt class="col-sm-3 col-lg-2">${escapeHtml(t('pages.skywriter.overview.controlPlaneFencing'))}</dt><dd class="col-sm-9 col-lg-4">${skywriterEscape(controlPlane.fencingStateLabel || '-')}${controlPlane.fencingReasonLabel ? ` (${skywriterEscape(controlPlane.fencingReasonLabel)})` : ''}</dd>
          </dl>
          ${controlPlane.writeBlocked ? renderAlert({ tone: 'danger', icon: 'bi-shield-exclamation', contentHtml: escapeHtml(t('pages.skywriter.overview.controlPlaneBlocked')) }) : ''}
        </div>
      </section>` : ''}
      ${observability ? `<section class="tt-card mb-3" data-skywriter-overview-observability>
        ${renderCardHead({ titleHtml: `<i class="bi bi-bell me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.overview.observabilityTitle'))}`, actionsHtml: `<a class="small" href="#/skywriter/alerts">${escapeHtml(t('pages.skywriter.overview.viewAlerts'))}</a>` })}
        <div class="tt-card-body">
          <div class="d-flex flex-wrap gap-2 align-items-center mb-2">
            ${badge(tOptional(`pages.skywriter.alerts.healthStatus.${observability.status}`) ?? observability.status, observability.status === 'critical' ? 'danger' : (observability.status === 'warning' ? 'warning' : 'success'))}
            ${badge(escapeHtml(t('pages.skywriter.alerts.healthOpen', { count: String(observability.alerts?.open ?? 0) })), 'danger')}
            ${badge(escapeHtml(t('pages.skywriter.alerts.healthAcknowledged', { count: String(observability.alerts?.acknowledged ?? 0) })), 'warning')}
            ${badge(escapeHtml(t('pages.skywriter.alerts.healthSuppressed', { count: String(observability.alerts?.suppressed ?? 0) })), 'secondary')}
          </div>
          ${Array.isArray(observability.warnings) && observability.warnings.length ? `<ul class="small mb-0 ps-3">${observability.warnings.slice(0, 5).map((row) => `<li>${skywriterEscape(row)}</li>`).join('')}</ul>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.alerts.noWarnings'))}</div>`}
        </div>
      </section>` : ''}
      <section class="tt-card tt-table-card" data-skywriter-overview-operations>
        ${renderCardHead({ titleHtml: `<i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.overview.recentOperations'))}`, actionsHtml: `<a class="small" href="#/skywriter/operations">${escapeHtml(t('pages.skywriter.overview.viewAllOperations'))}</a>` })}
        <div class="tt-card-body">${operations.length ? operationsTableHtml(operations) : renderEmptyState({ icon: 'bi-arrow-repeat', contentHtml: escapeHtml(t('pages.skywriter.overview.noOperations')) })}</div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => load().catch(showPageLoadError));
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => load().catch(showPageLoadError));
    shell.actionsEl.querySelector('[data-skywriter-add-site]')?.addEventListener('click', () => openSiteModal(null, load));
    bindOperationActions(shell, load);
  };
  const showPageLoadError = (error) => {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.unavailable'));
    enhanceSkywriterTables(shell.contentEl);
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.unavailable'));
    enhanceSkywriterTables(shell.contentEl);
  }
}

async function renderSites(shell, navCtx) {
  const load = async () => {
    const data = await dataSource.listSkywriterSites({});
    const items = Array.isArray(data.items) ? data.items : [];
    const canManage = Boolean(data.permissions?.canManageSites);
    shell.setHeader({
      title: t('pages.skywriter.sites.title'),
      subtitle: t('pages.skywriter.sites.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${canManage ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-add-site><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.addSite'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<section class="tt-card tt-table-card" data-skywriter-sites>
      ${renderCardHead({ titleHtml: `<i class="bi bi-geo-alt me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.sites.title'))} (${items.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.sites.subtitle')) })}
      <div class="tt-card-body">
        ${items.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-sites-table>
          <thead><tr>
            <th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.colLocation'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
            <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colDesired'))}</th>
            <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colObserved'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.colLastObserved'))}</th>
            <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
          </tr></thead>
          <tbody>${items.map((site) => siteRowHtml(site, canManage)).join('')}</tbody>
        </table></div>` : renderEmptyState({ icon: 'bi-geo-alt', contentHtml: escapeHtml(t('pages.skywriter.sites.empty')), actionsHtml: canManage ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-add-site><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.addSite'))}</button>` : '' })}
      </div>
    </section>`;
    enhanceSkywriterTables(shell.contentEl);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => load().catch(showLoadFailed));
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => load().catch(showLoadFailed));
    const addButtons = [shell.actionsEl.querySelector('[data-skywriter-add-site]'), shell.contentEl.querySelector('[data-skywriter-add-site]')].filter(Boolean);
    addButtons.forEach((button) => button.addEventListener('click', () => openSiteModal(null, async (created) => {
      if (created?.id) window.location.hash = `#/skywriter/sites/${encodeURIComponent(created.id)}`;
      else await load();
    })));
    bindSiteActions(shell, items, load);
  };
  const showLoadFailed = (error) => {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.sites.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  };
  try {
    await load();
    if (String(navCtx?.query?.new || '') === '1' && shell.actionsEl.querySelector('[data-skywriter-add-site]')) {
      await openSiteModal(null, async (created) => {
        if (created?.id) window.location.hash = `#/skywriter/sites/${encodeURIComponent(created.id)}`;
        else await load();
      });
    }
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.sites.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  }
}

async function renderSiteDetail(shell, siteId) {
  const load = async () => {
    const [siteResult, cellsResult, snapshotsResult] = await Promise.allSettled([
      dataSource.getSkywriterSite(siteId),
      dataSource.listSkywriterSiteCells({ siteId }),
      dataSource.listSkywriterSiteSnapshots(siteId),
    ]);
    if (siteResult.status === 'rejected') throw siteResult.reason;
    const site = siteResult.value;
    const siteCells = cellsResult.status === 'fulfilled' && Array.isArray(cellsResult.value?.items) ? cellsResult.value.items : [];
    const siteSnapshots = snapshotsResult.status === 'fulfilled' && Array.isArray(snapshotsResult.value?.items) ? snapshotsResult.value.items : [];
    const canManage = canOperation('skywriter_site', 'manage', site, { capabilityFallback: [] });
    const canOperate = canOperation('skywriter_operation', 'create', null, { capabilityFallback: ['app:skywriter:operation.manage'] });
    const operations = Array.isArray(site.operations) ? site.operations : [];
    const latest = site.latestObservation;
    shell.setHeader({
      title: `${t('pages.skywriter.site.title')}: ${site.name || site.id}`,
      subtitle: t('pages.skywriter.site.subtitle'),
      actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/skywriter/sites">${escapeHtml(t('pages.skywriter.backToSites'))}</a>${canOperate ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-sync-site><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.syncSite'))}</button>` : ''}${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-site="${skywriterEscape(site.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button><button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-site="${skywriterEscape(site.id)}" data-skywriter-site-name="${skywriterEscape(site.name || '')}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}`,
    });
    const redacted = Array.isArray(site.redactedFields) ? site.redactedFields : [];
    shell.contentEl.innerHTML = `<div data-skywriter-site-detail="${skywriterEscape(site.id)}">
      <div class="row g-3 mb-3">
        <div class="col-lg-6">
          <section class="tt-card h-100" data-skywriter-site-desired>
            ${renderCardHead({ titleHtml: `<i class="bi bi-geo-alt me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.site.desiredState'))}` })}
            <div class="tt-card-body">
              <dl class="row small mb-0">
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colName'))}</dt><dd class="col-7">${skywriterEscape(site.name)}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.location'))}</dt><dd class="col-7">${skywriterEscape(site.location || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.description'))}</dt><dd class="col-7">${skywriterEscape(site.description || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.status'))}</dt><dd class="col-7">${skywriterStatusBadge(site.status, site.statusLabel || site.status)}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.desiredGeneration'))}</dt><dd class="col-7">${skywriterEscape(String(site.desiredGeneration || 0))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.providerStatus'))}</dt><dd class="col-7">${skywriterEscape(site.providerStatus || '-')}</dd>
              </dl>
              ${redacted.length ? `<div class="small text-body-secondary mt-2">${escapeHtml(t('pages.skywriter.site.redacted', { fields: redacted.join(', ') }))}</div>` : ''}
            </div>
          </section>
        </div>
        <div class="col-lg-6">
          <section class="tt-card h-100" data-skywriter-site-observed>
            ${renderCardHead({ titleHtml: `<i class="bi bi-eye me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.site.observedState'))}` })}
            <div class="tt-card-body">
              ${latest ? `<dl class="row small mb-0">
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.observedGeneration'))}</dt><dd class="col-7">${skywriterEscape(String(latest.observedGeneration ?? 0))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colStatus'))}</dt><dd class="col-7">${skywriterStatusBadge(latest.state, latest.state)}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.providerStatus'))}</dt><dd class="col-7">${skywriterEscape(latest.providerStatus || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.lastObserved'))}</dt><dd class="col-7">${skywriterEscape(skywriterDate(latest.observedAt))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.lastError'))}</dt><dd class="col-7">${skywriterEscape(latest.lastError || '-')}</dd>
              </dl>${latest.observed && Object.keys(latest.observed).length ? `<pre class="small bg-body-tertiary rounded p-2 mt-2 mb-0" data-skywriter-observed-json>${skywriterEscape(skywriterSafeJson(latest.observed))}</pre>` : ''}` : renderEmptyState({ icon: 'bi-eye', contentHtml: escapeHtml(t('pages.skywriter.site.noObservation')) })}
            </div>
          </section>
        </div>
      </div>
      <div class="row g-3 mb-3">
        <div class="col-lg-6">
          <section class="tt-card h-100" data-skywriter-site-cells-card>
            ${renderCardHead({
              titleHtml: `<i class="bi bi-broadcast me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.siteCells.title'))} (${siteCells.length})`,
              subtitleHtml: escapeHtml(t('pages.skywriter.siteCells.subtitle')),
              actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-add-site-cell data-skywriter-site-id="${skywriterEscape(site.id)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.siteCells.add'))}</button>` : '',
            })}
            <div class="tt-card-body">
              ${siteCells.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.siteCells.autonomy'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${siteCells.map((cell) => `<tr data-skywriter-site-cell-row="${skywriterEscape(cell.id)}"><td><span class="fw-semibold">${skywriterEscape(cell.name)}</span><div class="small text-body-secondary tt-mono">${skywriterEscape(cell.id)}</div></td><td>${skywriterStatusBadge(cell.status, cell.statusLabel || skywriterStateLabel(cell.status))}</td><td>${cell.autonomy?.autonomyActive ? badge(t('pages.skywriter.siteCells.autonomyActive'), 'warning') : badge(cell.autonomy?.autonomyBlockedReason || t('pages.skywriter.siteCells.autonomyInactive'), 'secondary')}</td><td class="text-end"><a class="btn btn-outline-secondary btn-sm" href="#/skywriter/site-cells/${encodeURIComponent(cell.id)}">${escapeHtml(t('pages.skywriter.viewDetails'))}</a></td></tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-broadcast', contentHtml: escapeHtml(t('pages.skywriter.siteCells.empty')) })}
            </div>
          </section>
        </div>
        <div class="col-lg-6">
          <section class="tt-card h-100" data-skywriter-site-snapshots-card>
            ${renderCardHead({
              titleHtml: `<i class="bi bi-file-earmark-lock me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.siteSnapshots.title'))} (${siteSnapshots.length})`,
              subtitleHtml: escapeHtml(t('pages.skywriter.siteSnapshots.subtitle')),
              actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-generate-site-snapshot="${skywriterEscape(site.id)}"><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.siteSnapshots.generate'))}</button>` : '',
            })}
            <div class="tt-card-body">
              ${siteSnapshots.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.siteSnapshots.colGeneration'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.siteSnapshots.colDigest'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.siteSnapshots.colExpires'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${siteSnapshots.map((snapshot) => `<tr data-skywriter-site-snapshot-row="${skywriterEscape(snapshot.id)}"><td class="fw-semibold">${skywriterEscape(String(snapshot.generation ?? ''))}</td><td class="tt-mono small" title="${skywriterEscape(snapshot.digest || '')}">${skywriterEscape((snapshot.digest || '').slice(0, 12))}...</td><td>${snapshot.expired ? badge(t('pages.skywriter.siteSnapshots.expired'), 'danger') : badge(snapshot.statusLabel || skywriterStateLabel(snapshot.status || 'active'), snapshot.status === 'active' ? 'success' : 'secondary')}</td><td class="small">${skywriterEscape(skywriterDate(snapshot.validUntil))}</td><td class="text-end"><button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-verify-site-snapshot="${skywriterEscape(snapshot.id)}" data-skywriter-snapshot-site="${skywriterEscape(site.id)}">${escapeHtml(t('pages.skywriter.siteSnapshots.verify'))}</button></td></tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-file-earmark-lock', contentHtml: escapeHtml(t('pages.skywriter.siteSnapshots.empty')) })}
            </div>
          </section>
        </div>
      </div>
      <section class="tt-card tt-table-card" data-skywriter-site-operations>
        ${renderCardHead({ titleHtml: `<i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.site.operations'))} (${operations.length})` })}
        <div class="tt-card-body">${operations.length ? operationsTableHtml(operations) : renderEmptyState({ icon: 'bi-arrow-repeat', contentHtml: escapeHtml(t('pages.skywriter.site.noOperations')) })}</div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    shell.actionsEl.querySelector('[data-skywriter-edit-site]')?.addEventListener('click', () => openSiteModal(site, load));
    shell.actionsEl.querySelector('[data-skywriter-delete-site]')?.addEventListener('click', async () => {
      const ok = await confirmDialog({
        title: t('pages.skywriter.deleteSiteTitle'),
        message: t('pages.skywriter.deleteSiteMessage', { name: site.name || site.id }),
        confirmLabel: t('pages.skywriter.delete'),
        variant: 'danger',
      });
      if (!ok) return;
      try {
        await dataSource.deleteSkywriterSite(site.id);
        toast(t('pages.skywriter.siteDeleted'), { type: 'success', title: t('pages.skywriter.title') });
        window.location.hash = '#/skywriter/sites';
      } catch (error) {
        toast(error?.message || t('pages.skywriter.siteActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    });
    shell.actionsEl.querySelector('[data-skywriter-sync-site]')?.addEventListener('click', async (event) => {
      const button = event.currentTarget;
      button.disabled = true;
      try {
        await dataSource.createSkywriterOperation({ type: 'site.sync', siteId: site.id, resourceType: 'site', resourceId: site.id, input: {} });
        toast(t('pages.skywriter.siteSynced'), { type: 'success', title: t('pages.skywriter.title') });
        await load();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriter.operationFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    });
    shell.contentEl.querySelector('[data-skywriter-add-site-cell]')?.addEventListener('click', (event) => openSiteCellModal(null, event.currentTarget.dataset.skywriterSiteId || site.id, load));
    shell.contentEl.querySelector('[data-skywriter-generate-site-snapshot]')?.addEventListener('click', () => openSiteSnapshotModal(site.id, load));
    shell.contentEl.querySelectorAll('[data-skywriter-verify-site-snapshot]').forEach((button) => {
      button.addEventListener('click', async () => {
        button.disabled = true;
        try {
          await dataSource.verifySkywriterSiteSnapshot(button.dataset.skywriterSnapshotSite, button.dataset.skywriterVerifySiteSnapshot, {});
          toast(t('pages.skywriter.siteSnapshots.verified'), { type: 'success', title: t('pages.skywriter.title') });
        } catch (error) {
          toast(error?.message || t('pages.skywriter.siteSnapshots.verifyFailed'), { type: 'danger', title: t('pages.skywriter.title') });
        } finally {
          button.disabled = false;
        }
      });
    });
    bindOperationActions(shell, load);
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.site.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  }
}


function safeExternalUrl(value) {
  if (!value) return '';
  try {
    const url = new URL(String(value), window.location.origin);
    return url.protocol === 'http:' || url.protocol === 'https:' ? url.href : '';
  } catch (error) {
    return '';
  }
}

function iloLinkHtml(iloUrl, { detailed = false } = {}) {
  const url = safeExternalUrl(iloUrl);
  if (!url) {
    return detailed
      ? `<span class="text-body-secondary" data-skywriter-ilo-empty>${escapeHtml(t('pages.skywriter.host.noIloUrl'))}</span>`
      : '-';
  }
  const label = t('pages.skywriter.host.openIlo');
  const hint = t('pages.skywriter.host.openIloHint');
  const link = `<a class="fw-semibold" href="${skywriterEscape(url)}" target="_blank" rel="noopener noreferrer" title="${skywriterEscape(hint)}" aria-label="${skywriterEscape(hint)}" data-skywriter-ilo-link="${skywriterEscape(url)}">${escapeHtml(label)} <i class="bi bi-box-arrow-up-right small" aria-hidden="true"></i></a>`;
  if (!detailed) return link;
  return `<div data-skywriter-ilo-url="${skywriterEscape(url)}">${link}<div class="small text-body-secondary text-break">${skywriterEscape(url)}</div><div class="small text-body-secondary mt-1">${escapeHtml(t('pages.skywriter.host.iloHint'))}</div></div>`;
}

function hostRowHtml(host, canManage) {
  const canEdit = canOperation('skywriter_kvm_host', 'update', host, { capabilityFallback: [] });
  const canDelete = canOperation('skywriter_kvm_host', 'delete', host, { capabilityFallback: [] });
  const redacted = Array.isArray(host.redactedFields) ? host.redactedFields : [];
  const iloCell = redacted.includes('iloUrl')
    ? `<span class="text-body-secondary small">${escapeHtml(t('pages.skywriter.host.iloHidden'))}</span>`
    : iloLinkHtml(host.iloUrl);
  return `<tr data-skywriter-host-row="${skywriterEscape(host.id)}">
    <td><a class="fw-semibold" href="#/skywriter/hosts/${encodeURIComponent(host.id)}">${skywriterEscape(host.name)}</a><div class="small text-body-secondary">${skywriterEscape(host.hostname || host.description || '-')}</div></td>
    <td>${skywriterEscape(host.siteName || host.siteId || '-')}${host.clusterName ? `<div class="small text-body-secondary">${skywriterEscape(host.clusterName)}</div>` : ''}</td>
    <td>${skywriterStatusBadge(host.state, host.stateLabel || skywriterStateLabel(host.state))}${Number(host.desiredGeneration || 0) ? `<div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.host.desiredGenerationShort', { value: String(host.desiredGeneration) }))}</div>` : ''}</td>
    <td>${skywriterStatusBadge(host.observedState, host.observedStateLabel || skywriterStateLabel(host.observedState))}${host.hasDrift ? ` ${badge(t('pages.skywriter.host.drift'), 'warning')}` : ''}</td>
    <td data-skywriter-host-ilo-cell>${iloCell}</td>
    <td class="small text-body-secondary">${skywriterEscape(skywriterDate(host.lastObservedAt))}</td>
    <td class="text-end text-nowrap">
      <a class="btn btn-outline-secondary btn-sm" href="#/skywriter/hosts/${encodeURIComponent(host.id)}">${escapeHtml(t('pages.skywriter.viewDetails'))}</a>
      ${canManage && canEdit ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-host="${skywriterEscape(host.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button>` : ''}
      ${canManage && canDelete ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-host="${skywriterEscape(host.id)}" data-skywriter-host-name="${skywriterEscape(host.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
    </td>
  </tr>`;
}

function clustersCardHtml(clusters, canManage) {
  const rows = Array.isArray(clusters) ? clusters : [];
  return `<section class="tt-card tt-table-card mb-3" data-skywriter-clusters>
    ${renderCardHead({
      titleHtml: `<i class="bi bi-diagram-2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.clusters.title'))} (${rows.length})`,
      subtitleHtml: escapeHtml(t('pages.skywriter.clusters.subtitle')),
      actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-add-cluster><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.addCluster'))}</button>` : '',
    })}
    <div class="tt-card-body">
      ${rows.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-clusters-table>
        <thead><tr>
          <th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.colSite'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
          <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.hosts.title'))}</th>
          <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
        </tr></thead>
        <tbody>${rows.map((cluster) => `<tr data-skywriter-cluster-row="${skywriterEscape(cluster.id)}">
          <td><span class="fw-semibold">${skywriterEscape(cluster.name)}</span>${cluster.description ? `<div class="small text-body-secondary">${skywriterEscape(cluster.description)}</div>` : ''}</td>
          <td>${skywriterEscape(cluster.siteName || cluster.siteId || '-')}</td>
          <td>${skywriterStatusBadge(cluster.status, cluster.statusLabel || skywriterStateLabel(cluster.status))}</td>
          <td class="text-end">${skywriterEscape(String(cluster.hostCount ?? 0))}</td>
          <td class="text-end text-nowrap">
            ${canManage ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-rebalance-cluster="${skywriterEscape(cluster.id)}">${escapeHtml(t('pages.skywriter.rebalanceCluster'))}</button> <button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-cluster="${skywriterEscape(cluster.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-cluster="${skywriterEscape(cluster.id)}" data-skywriter-cluster-name="${skywriterEscape(cluster.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
          </td>
        </tr>`).join('')}</tbody>
      </table></div>` : renderEmptyState({ icon: 'bi-diagram-2', contentHtml: escapeHtml(t('pages.skywriter.clusters.empty')) })}
    </div>
  </section>`;
}

function hostImagesCardHtml(images, canManage) {
  const rows = Array.isArray(images) ? images : [];
  return `<section class="tt-card tt-table-card mb-3" data-skywriter-host-images>
    ${renderCardHead({
      titleHtml: `<i class="bi bi-disc me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.hostImages.title'))} (${rows.length})`,
      subtitleHtml: escapeHtml(t('pages.skywriter.hostImages.subtitle')),
      actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-add-host-image><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.addHostImage'))}</button>` : '',
    })}
    <div class="tt-card-body">
      ${rows.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-host-images-table>
        <thead><tr>
          <th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.hostImages.colVersion'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.hostImages.colFormat'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
          <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
        </tr></thead>
        <tbody>${rows.map((image) => `<tr data-skywriter-host-image-row="${skywriterEscape(image.id)}">
          <td><span class="fw-semibold">${skywriterEscape(image.name)}</span>${image.description ? `<div class="small text-body-secondary">${skywriterEscape(image.description)}</div>` : ''}</td>
          <td>${skywriterEscape(image.version || '-')}</td>
          <td>${skywriterEscape(image.formatLabel || image.format || '-')}</td>
          <td>${badge(image.active ? t('pages.skywriter.hostImages.active') : t('pages.skywriter.hostImages.inactive'), image.active ? 'success' : 'secondary')}</td>
          <td class="text-end text-nowrap">
            ${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-host-image="${skywriterEscape(image.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-host-image="${skywriterEscape(image.id)}" data-skywriter-image-name="${skywriterEscape(image.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
          </td>
        </tr>`).join('')}</tbody>
      </table></div>` : renderEmptyState({ icon: 'bi-disc', contentHtml: escapeHtml(t('pages.skywriter.hostImages.empty')) })}
    </div>
  </section>`;
}

function hostConfigsCardHtml(configs, canManage) {
  const rows = Array.isArray(configs) ? configs : [];
  return `<section class="tt-card tt-table-card mb-3" data-skywriter-host-configs>
    ${renderCardHead({
      titleHtml: `<i class="bi bi-sliders me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.hostConfigs.title'))} (${rows.length})`,
      subtitleHtml: escapeHtml(t('pages.skywriter.hostConfigs.subtitle')),
      actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-add-host-config><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.addHostConfig'))}</button>` : '',
    })}
    <div class="tt-card-body">
      ${rows.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-host-configs-table>
        <thead><tr>
          <th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.colSite'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.hosts.title'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.hostImages.title'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.hostConfigs.colBootMode'))}</th>
          <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
        </tr></thead>
        <tbody>${rows.map((config) => `<tr data-skywriter-host-config-row="${skywriterEscape(config.id)}">
          <td><span class="fw-semibold">${skywriterEscape(config.name)}</span></td>
          <td>${skywriterEscape(config.siteName || config.siteId || '-')}</td>
          <td>${skywriterEscape([config.clusterName, config.hostName].filter(Boolean).join(' / ') || '-')}</td>
          <td>${skywriterEscape(config.imageName || '-')}</td>
          <td>${skywriterEscape(config.bootModeLabel || config.bootMode || '-')}</td>
          <td class="text-end text-nowrap">
            ${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-host-config="${skywriterEscape(config.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-host-config="${skywriterEscape(config.id)}" data-skywriter-config-name="${skywriterEscape(config.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
          </td>
        </tr>`).join('')}</tbody>
      </table></div>` : renderEmptyState({ icon: 'bi-sliders', contentHtml: escapeHtml(t('pages.skywriter.hostConfigs.empty')) })}
    </div>
  </section>`;
}

async function openHostModal(host = null, done = null) {
  try {
    const values = host ? {
      name: host.name || '', hostname: host.hostname || '', siteId: host.siteId || '', clusterId: host.clusterId || '',
      cpuCores: host.cpuCores ?? 0, memoryGiB: host.memoryGiB ?? 0,
      iloUrl: host.iloUrl || '',
      description: host.description || '',
    } : {};
    const result = await openFormModal({
      title: host ? t('pages.skywriter.editHost') : t('pages.skywriter.addHost'),
      formName: 'skywriter_host',
      values,
      submitLabel: host ? t('pages.skywriter.saveHost') : t('pages.skywriter.addHost'),
      onSubmit: async (payload) => {
        const body = {
          name: payload.name, hostname: payload.hostname, siteId: payload.siteId, clusterId: payload.clusterId || '',
          cpuCores: payload.cpuCores, memoryGiB: payload.memoryGiB, description: payload.description,
          iloUrl: String(payload.iloUrl || '').trim() || null,
        };
        if (host) return dataSource.updateSkywriterHost(host.id, body);
        return dataSource.createSkywriterHost(body);
      },
    });
    if (!result) return;
    toast(t(host ? 'pages.skywriter.hostUpdated' : 'pages.skywriter.hostCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.hostActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

function maintenanceWindowFromPayload(payload) {
  const window = { mode: String(payload.windowMode || 'immediate') };
  if (payload.startAt) window.startAt = String(payload.startAt).trim();
  if (payload.endAt) window.endAt = String(payload.endAt).trim();
  if (payload.durationSeconds !== undefined && payload.durationSeconds !== null && String(payload.durationSeconds).trim() !== '') window.durationSeconds = Number(payload.durationSeconds);
  if (payload.timezone) window.timezone = String(payload.timezone).trim();
  return window;
}

function maintenanceWindowSummary(window) {
  if (!window || typeof window !== 'object' || !window.mode) return '-';
  const parts = [];
  const mode = String(window.mode);
  parts.push(t(`domain.skywriter.maintenanceWindowMode.${mode}`) || mode);
  if (window.startAt) parts.push(skywriterDate(window.startAt));
  if (window.endAt) parts.push(skywriterDate(window.endAt));
  if (window.timezone) parts.push(String(window.timezone));
  return parts.join(' · ');
}

async function openHostMaintenanceModal(host, action, done = null) {
  try {
    const evacuate = action === 'evacuate';
    const result = await openFormModal({
      title: t(evacuate ? 'pages.skywriter.evacuateHostTitle' : 'pages.skywriter.drainHostTitle', { name: host.name || host.id }),
      formName: 'skywriter_host_maintenance',
      values: { drainPolicy: evacuate ? 'migrate_cold' : 'migrate_live', reason: 'maintenance', drainTimeoutSeconds: 300, windowMode: 'immediate', timezone: 'UTC' },
      submitLabel: t(evacuate ? 'pages.skywriter.evacuateHost' : 'pages.skywriter.drainHost'),
      onSubmit: async (payload) => {
        const body = {
          drainPolicy: payload.drainPolicy,
          reason: payload.reason,
          drainTimeoutSeconds: Number(payload.drainTimeoutSeconds || 300),
          maintenanceWindow: maintenanceWindowFromPayload({ ...payload, windowMode: payload.windowMode || 'immediate' }),
        };
        if (String(payload.targetHostId || '').trim() !== '') body.targetHostId = String(payload.targetHostId).trim();
        return evacuate ? dataSource.evacuateSkywriterHost(host.id, body) : dataSource.drainSkywriterHost(host.id, body);
      },
    });
    if (!result) return;
    toast(t(evacuate ? 'pages.skywriter.hostEvacuationStarted' : 'pages.skywriter.hostMaintenanceStarted'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.hostActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

async function openHostReplaceModal(host, done = null) {
  try {
    const result = await openFormModal({
      title: t('pages.skywriter.replaceHostTitle', { name: host.name || host.id }),
      formName: 'skywriter_host_replace',
      values: { replacementHostId: '', mode: 'live', reason: 'replacement', windowMode: 'immediate', timezone: 'UTC' },
      submitLabel: t('pages.skywriter.replaceHost'),
      onSubmit: async (payload) => dataSource.replaceSkywriterHost(host.id, {
        replacementHostId: payload.replacementHostId,
        mode: payload.mode || 'live',
        reason: payload.reason || 'replacement',
        maintenanceWindow: maintenanceWindowFromPayload({ ...payload, windowMode: payload.windowMode || 'immediate' }),
      }),
    });
    if (!result) return;
    toast(t('pages.skywriter.hostReplacementStarted'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.hostActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

async function openVmMigrateModal(vm, evacuate = false, done = null) {
  try {
    const result = await openFormModal({
      title: t(evacuate ? 'pages.skywriter.evacuateVmTitle' : 'pages.skywriter.migrateVmTitle', { name: vm.name || vm.id }),
      formName: 'skywriter_vm_migrate',
      values: { targetHostId: '', mode: 'live', reason: 'maintenance', windowMode: 'immediate', timezone: 'UTC' },
      submitLabel: t(evacuate ? 'pages.skywriter.evacuateVm' : 'pages.skywriter.migrateVm'),
      onSubmit: async (payload) => {
        const body = {
          mode: payload.mode || 'live',
          reason: payload.reason || 'maintenance',
          maintenanceWindow: maintenanceWindowFromPayload({ ...payload, windowMode: payload.windowMode || 'immediate' }),
        };
        if (String(payload.targetHostId || '').trim() !== '') body.targetHostId = String(payload.targetHostId).trim();
        return evacuate ? dataSource.evacuateSkywriterVm(vm.id, body) : dataSource.migrateSkywriterVm(vm.id, body);
      },
    });
    if (!result) return;
    toast(t(evacuate ? 'pages.skywriter.vmEvacuationStarted' : 'pages.skywriter.vmMigrationStarted'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

async function openClusterRebalanceModal(cluster, done = null) {
  try {
    const result = await openFormModal({
      title: t('pages.skywriter.rebalanceClusterTitle', { name: cluster.name || cluster.id }),
      formName: 'skywriter_cluster_rebalance',
      values: { mode: 'live', reason: 'rebalance', windowMode: 'immediate', timezone: 'UTC' },
      submitLabel: t('pages.skywriter.rebalanceCluster'),
      onSubmit: async (payload) => dataSource.rebalanceSkywriterCluster(cluster.id, {
        mode: payload.mode || 'live',
        reason: payload.reason || 'rebalance',
        maintenanceWindow: maintenanceWindowFromPayload({ ...payload, windowMode: payload.windowMode || 'immediate' }),
      }),
    });
    if (!result) return;
    toast(t('pages.skywriter.clusterRebalanceStarted'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.clusterActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

async function openClusterModal(cluster = null, done = null) {
  try {
    const values = cluster ? { name: cluster.name || '', siteId: cluster.siteId || '', status: cluster.status || 'active', description: cluster.description || '' } : {};
    const result = await openFormModal({
      title: cluster ? t('pages.skywriter.editCluster') : t('pages.skywriter.addCluster'),
      formName: 'skywriter_cluster',
      values,
      submitLabel: cluster ? t('pages.skywriter.saveCluster') : t('pages.skywriter.addCluster'),
      onSubmit: async (payload) => (cluster ? dataSource.updateSkywriterCluster(cluster.id, payload) : dataSource.createSkywriterCluster(payload)),
    });
    if (!result) return;
    toast(t(cluster ? 'pages.skywriter.clusterUpdated' : 'pages.skywriter.clusterCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.clusterActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

async function openHostImageModal(image = null, done = null) {
  try {
    const values = image ? {
      name: image.name || '', version: image.version || '', format: image.format || 'iso', sourceUrl: image.sourceUrl || '',
      checksum: image.checksum || '', sizeGiB: image.sizeGiB ?? 0, active: image.active !== false, description: image.description || '',
    } : {};
    const result = await openFormModal({
      title: image ? t('pages.skywriter.editHostImage') : t('pages.skywriter.addHostImage'),
      formName: 'skywriter_host_image',
      values,
      submitLabel: image ? t('pages.skywriter.saveHostImage') : t('pages.skywriter.addHostImage'),
      onSubmit: async (payload) => (image ? dataSource.updateSkywriterHostImage(image.id, payload) : dataSource.createSkywriterHostImage(payload)),
    });
    if (!result) return;
    toast(t(image ? 'pages.skywriter.hostImageUpdated' : 'pages.skywriter.hostImageCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.hostImageActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

async function openHostConfigModal(config = null, done = null) {
  try {
    const values = config ? {
      name: config.name || '', siteId: config.siteId || '', clusterId: config.clusterId || '', hostId: config.hostId || '',
      imageId: config.imageId || '', bootMode: config.bootMode || 'pxe', cpuCores: config.cpuCores ?? 0, memoryGiB: config.memoryGiB ?? 0,
      numaEnabled: Boolean(config.numaEnabled), networkProfile: config.networkProfile || '', storageProfile: config.storageProfile || '',
      description: config.description || '',
    } : {};
    const result = await openFormModal({
      title: config ? t('pages.skywriter.editHostConfig') : t('pages.skywriter.addHostConfig'),
      formName: 'skywriter_host_config',
      values,
      submitLabel: config ? t('pages.skywriter.saveHostConfig') : t('pages.skywriter.addHostConfig'),
      onSubmit: async (payload) => (config ? dataSource.updateSkywriterHostConfig(config.id, payload) : dataSource.createSkywriterHostConfig(payload)),
    });
    if (!result) return;
    toast(t(config ? 'pages.skywriter.hostConfigUpdated' : 'pages.skywriter.hostConfigCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.hostConfigActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

function bindFleetCards(shell, data, reload) {
  const clusters = Array.isArray(data.clusters) ? data.clusters : [];
  const images = Array.isArray(data.images) ? data.images : [];
  const configs = Array.isArray(data.configs) ? data.configs : [];
  const bindDelete = (selector, attr, messageKey, titleKey, action, toastKey, failKey) => {
    shell.contentEl.querySelectorAll(selector).forEach((button) => {
      button.addEventListener('click', async () => {
        const id = button.dataset[attr];
        const name = button.dataset.skywriterClusterName || button.dataset.skywriterImageName || button.dataset.skywriterConfigName || button.dataset.skywriterHostName || id;
        const ok = await confirmDialog({
          title: t(titleKey), message: t(messageKey, { name }), confirmLabel: t('pages.skywriter.delete'), variant: 'danger',
        });
        if (!ok) return;
        button.disabled = true;
        try {
          await action(id);
          toast(t(toastKey), { type: 'success', title: t('pages.skywriter.title') });
          await reload();
        } catch (error) {
          button.disabled = false;
          toast(error?.message || t(failKey), { type: 'danger', title: t('pages.skywriter.title') });
        }
      });
    });
  };
  shell.contentEl.querySelectorAll('[data-skywriter-add-cluster]').forEach((button) => button.addEventListener('click', () => openClusterModal(null, reload)));
  shell.contentEl.querySelectorAll('[data-skywriter-edit-cluster]').forEach((button) => {
    button.addEventListener('click', () => {
      const cluster = clusters.find((row) => row.id === button.dataset.skywriterEditCluster);
      if (cluster) openClusterModal(cluster, reload);
    });
  });
  shell.contentEl.querySelectorAll('[data-skywriter-rebalance-cluster]').forEach((button) => {
    button.addEventListener('click', () => {
      const cluster = clusters.find((row) => row.id === button.dataset.skywriterRebalanceCluster);
      if (cluster) openClusterRebalanceModal(cluster, reload);
    });
  });
  bindDelete('[data-skywriter-delete-cluster]', 'skywriterDeleteCluster', 'pages.skywriter.deleteClusterMessage', 'pages.skywriter.deleteClusterTitle', (id) => dataSource.deleteSkywriterCluster(id), 'pages.skywriter.clusterDeleted', 'pages.skywriter.clusterActionFailed');
  shell.contentEl.querySelectorAll('[data-skywriter-add-host-image]').forEach((button) => button.addEventListener('click', () => openHostImageModal(null, reload)));
  shell.contentEl.querySelectorAll('[data-skywriter-edit-host-image]').forEach((button) => {
    button.addEventListener('click', () => {
      const image = images.find((row) => row.id === button.dataset.skywriterEditHostImage);
      if (image) openHostImageModal(image, reload);
    });
  });
  bindDelete('[data-skywriter-delete-host-image]', 'skywriterDeleteHostImage', 'pages.skywriter.deleteHostImageMessage', 'pages.skywriter.deleteHostImageTitle', (id) => dataSource.deleteSkywriterHostImage(id), 'pages.skywriter.hostImageDeleted', 'pages.skywriter.hostImageActionFailed');
  shell.contentEl.querySelectorAll('[data-skywriter-add-host-config]').forEach((button) => button.addEventListener('click', () => openHostConfigModal(null, reload)));
  shell.contentEl.querySelectorAll('[data-skywriter-edit-host-config]').forEach((button) => {
    button.addEventListener('click', () => {
      const config = configs.find((row) => row.id === button.dataset.skywriterEditHostConfig);
      if (config) openHostConfigModal(config, reload);
    });
  });
  bindDelete('[data-skywriter-delete-host-config]', 'skywriterDeleteHostConfig', 'pages.skywriter.deleteHostConfigMessage', 'pages.skywriter.deleteHostConfigTitle', (id) => dataSource.deleteSkywriterHostConfig(id), 'pages.skywriter.hostConfigDeleted', 'pages.skywriter.hostConfigActionFailed');
}

async function renderHosts(shell, navCtx) {
  const filters = { search: '', ila: '' };
  const load = async () => {
    const [hostResult, clusterResult, imageResult, configResult] = await Promise.allSettled([
      dataSource.listSkywriterHosts(filters),
      dataSource.listSkywriterClusters({}),
      dataSource.listSkywriterHostImages({}),
      dataSource.listSkywriterHostConfigs({}),
    ]);
    if (hostResult.status === 'rejected') throw hostResult.reason;
    const data = hostResult.value || {};
    const items = Array.isArray(data.items) ? data.items : [];
    const canManage = Boolean(data.permissions?.canManageHosts);
    const clusters = clusterResult.status === 'fulfilled' ? (clusterResult.value?.items || []) : [];
    const images = imageResult.status === 'fulfilled' ? (imageResult.value?.items || []) : [];
    const configs = configResult.status === 'fulfilled' ? (configResult.value?.items || []) : [];
    const sites = Array.isArray(store.state.meta?.skywriterSites) ? store.state.meta.skywriterSites : [];
    shell.setHeader({
      title: t('pages.skywriter.hosts.title'),
      subtitle: t('pages.skywriter.hosts.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${canManage ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-add-host><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.addHost'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-hosts-page>
      <section class="tt-card mb-3" data-skywriter-host-filters>
        ${renderCardHead({ titleHtml: `<i class="bi bi-funnel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.hosts.filter'))}` })}
        <div class="tt-card-body">
          <form class="row g-2 align-items-end" data-skywriter-host-filter-form>
            <div class="col-md-5">
              <label class="form-label small mb-1" for="skywriter-host-search">${escapeHtml(t('pages.skywriter.hosts.searchLabel'))}</label>
              <input class="form-control form-control-sm" id="skywriter-host-search" name="search" maxlength="160" value="${skywriterEscape(filters.search)}" placeholder="${skywriterEscape(t('pages.skywriter.hosts.searchPlaceholder'))}">
            </div>
            ${sites.length ? `<div class="col-md-3">
              <label class="form-label small mb-1" for="skywriter-host-site-filter">${escapeHtml(t('pages.skywriter.colSite'))}</label>
              <select class="form-select form-select-sm" id="skywriter-host-site-filter" name="siteId">
                <option value="">${escapeHtml(t('pages.skywriter.hosts.allSites'))}</option>
                ${sites.map((site) => `<option value="${skywriterEscape(site.id)}"${filters.siteId === site.id ? ' selected' : ''}>${skywriterEscape(site.name || site.label || site.id)}</option>`).join('')}
              </select>
            </div>` : ''}
            <div class="col-md-3">
              <label class="form-label small mb-1" for="skywriter-host-ilo-filter">${escapeHtml(t('pages.skywriter.hosts.iloFilter'))}</label>
              <select class="form-select form-select-sm" id="skywriter-host-ilo-filter" name="ilo">
                <option value="">${escapeHtml(t('pages.skywriter.hosts.iloAny'))}</option>
                <option value="linked"${filters.ilo === 'linked' ? ' selected' : ''}>${escapeHtml(t('pages.skywriter.hosts.iloLinked'))}</option>
                <option value="unlinked"${filters.ilo === 'unlinked' ? ' selected' : ''}>${escapeHtml(t('pages.skywriter.hosts.iloUnlinked'))}</option>
              </select>
            </div>
            <div class="col-md-2"><button type="submit" class="btn btn-primary btn-sm w-100">${escapeHtml(t('pages.skywriter.hosts.filter'))}</button></div>
          </form>
        </div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-hosts>
        ${renderCardHead({ titleHtml: `<i class="bi bi-hdd-rack me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.hosts.title'))} (${items.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.hosts.subtitle')) })}
        <div class="tt-card-body">
          ${items.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-hosts-table>
            <thead><tr>
              <th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.colSite'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.hosts.desiredState'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.hosts.observedState'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.host.iloLink'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.colLastObserved'))}</th>
              <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
            </tr></thead>
            <tbody>${items.map((host) => hostRowHtml(host, canManage)).join('')}</tbody>
          </table></div>` : renderEmptyState({ icon: 'bi-hdd-rack', contentHtml: escapeHtml(t('pages.skywriter.hosts.empty')), actionsHtml: canManage ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-add-host><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.addHost'))}</button>` : '' })}
        </div>
      </section>
      ${clustersCardHtml(clusters, canManage)}
      ${hostImagesCardHtml(images, canManage)}
      ${hostConfigsCardHtml(configs, canManage)}
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => load().catch(showLoadFailed));
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => load().catch(showLoadFailed));
    shell.contentEl.querySelector('[data-skywriter-host-filter-form]')?.addEventListener('submit', async (event) => {
      event.preventDefault();
      const form = event.currentTarget;
      filters.search = form.querySelector('[name="search"]')?.value || '';
      filters.ilo = form.querySelector('[name="ilo"]')?.value || '';
      const siteField = form.querySelector('[name="siteId"]');
      filters.siteId = siteField ? siteField.value : '';
      try { await load(); } catch (error) { showLoadFailed(error); }
    });
    const addHost = () => openHostModal(null, reloadAfterCreate);
    const reloadAfterCreate = async (created) => {
      if (created?.id) window.location.hash = `#/skywriter/hosts/${encodeURIComponent(created.id)}`;
      else await load();
    };
    [shell.actionsEl.querySelector('[data-skywriter-add-host]'), shell.contentEl.querySelector('[data-skywriter-add-host]')].filter(Boolean).forEach((button) => button.addEventListener('click', addHost));
    shell.contentEl.querySelectorAll('[data-skywriter-edit-host]').forEach((button) => {
      const host = items.find((row) => row.id === button.dataset.skywriterEditHost);
      if (host) button.addEventListener('click', () => openHostModal(host, load));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-delete-host]').forEach((button) => {
      button.addEventListener('click', async () => {
        const id = button.dataset.skywriterDeleteHost;
        const name = button.dataset.skywriterHostName || id;
        const ok = await confirmDialog({
          title: t('pages.skywriter.deleteHostTitle'),
          message: t('pages.skywriter.deleteHostMessage', { name }),
          confirmLabel: t('pages.skywriter.delete'),
          variant: 'danger',
        });
        if (!ok) return;
        button.disabled = true;
        try {
          await dataSource.deleteSkywriterHost(id);
          toast(t('pages.skywriter.hostDeleted'), { type: 'success', title: t('pages.skywriter.title') });
          await load();
        } catch (error) {
          button.disabled = false;
          toast(error?.message || t('pages.skywriter.hostActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
        }
      });
    });
    bindFleetCards(shell, { clusters, images, configs }, load);
  };
  const showLoadFailed = (error) => {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.hosts.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  };
  try {
    await load();
    if (String(navCtx?.query?.new || '') === '1' && shell.actionsEl.querySelector('[data-skywriter-add-host]')) {
      await openHostModal(null, async (created) => {
        if (created?.id) window.location.hash = `#/skywriter/hosts/${encodeURIComponent(created.id)}`;
      });
    }
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.hosts.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  }
}

function cmdbLinkSummaryHtml(link) {
  if (!link || typeof link !== 'object') {
    return `<span class="text-body-secondary small" data-skywriter-cmdb-empty>${escapeHtml(t('pages.skywriter.cmdb.notLinked'))}</span>`;
  }
  const href = link.ciDeepLink || (link.ciId ? `#/configuration?view=${encodeURIComponent(link.ciId)}` : '');
  const ciLabel = [link.ciNumber || link.ciId || '-', link.ciName ? ` · ${link.ciName}` : ''].join('');
  const ciHtml = href
    ? `<a class="fw-semibold" href="${skywriterEscape(href)}" data-skywriter-cmdb-ci-link>${escapeHtml(ciLabel)}</a>`
    : `<span class="fw-semibold">${escapeHtml(ciLabel)}</span>`;
  const mode = link.syncModeLabel || link.syncMode || '-';
  const lifecycle = link.ciLifecycleStatus || '-';
  const synced = link.lastSyncedAt ? skywriterDate(link.lastSyncedAt) : '-';
  return `<div class="d-flex flex-column gap-1" data-skywriter-cmdb-summary="${skywriterEscape(link.id || '')}" data-skywriter-cmdb-status="${skywriterEscape(link.status || 'linked')}">
    <div class="d-flex flex-wrap align-items-center gap-2">
      ${skywriterStatusBadge(link.status || 'linked', link.statusLabel || skywriterStateLabel(link.status || 'linked'))}
      ${ciHtml}
    </div>
    <div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.cmdb.meta', { mode, lifecycle, synced }))}</div>
    ${link.errorCode ? `<div class="small text-danger" data-skywriter-cmdb-conflict>${escapeHtml(t('pages.skywriter.cmdb.conflictReason', { code: link.errorCode }))}</div>` : ''}
  </div>`;
}

async function openCmdbLinkForm(resourceType, resource, link, done) {
  const isHost = resourceType === 'host';
  const resourceName = resource.name || resource.id;
  try {
    const result = await openFormModal({
      title: t(isHost ? 'pages.skywriter.cmdb.linkHostTitle' : 'pages.skywriter.cmdb.linkVmTitle', { name: resourceName }),
      formName: 'skywriter_cmdb_link',
      values: { ciId: (link && link.ciId) || '' },
      submitLabel: t('pages.skywriter.cmdb.link'),
      intro: `<p class="text-body-secondary small mb-3">${escapeHtml(t(isHost ? 'pages.skywriter.cmdb.hostLinkHint' : 'pages.skywriter.cmdb.vmLinkHint'))}</p>`,
      onSubmit: async (payload) => {
        const ciId = String(payload.ciId || '').trim();
        return isHost
          ? dataSource.linkSkywriterHostCmdb(resource.id, { ciId })
          : dataSource.linkSkywriterVmCmdb(resource.id, { ciId });
      },
    });
    if (!result) return;
    toast(t('pages.skywriter.cmdb.linkedToast'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done();
  } catch (error) {
    toast(error?.message || t('pages.skywriter.cmdb.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

async function reconcileCmdbResource(resourceType, id) {
  return resourceType === 'host'
    ? dataSource.reconcileSkywriterHostCmdb(id, {})
    : dataSource.reconcileSkywriterVmCmdb(id, {});
}

async function unlinkCmdbResource(resourceType, id) {
  return resourceType === 'host'
    ? dataSource.unlinkSkywriterHostCmdb(id)
    : dataSource.unlinkSkywriterVmCmdb(id);
}

async function openVmCmdbModal(vm, done) {
  const link = vm.cmdbLink && typeof vm.cmdbLink === 'object' ? vm.cmdbLink : null;
  const canManageCmdb = vm.permissions?.canManageCmdb !== undefined ? Boolean(vm.permissions.canManageCmdb) : true;
  const api = openModal({
    title: t('pages.skywriter.cmdb.vmTitle', { name: vm.name || vm.id }),
    size: 'modal-lg',
    scrollable: true,
  });
  api.body.innerHTML = `<div data-skywriter-vm-cmdb-modal="${skywriterEscape(vm.id)}">
    <div class="mb-3" data-skywriter-vm-cmdb-link-info>${cmdbLinkSummaryHtml(link)}</div>
    <p class="small text-body-secondary">${escapeHtml(t('pages.skywriter.cmdb.vmScopeHint'))}</p>
    ${canManageCmdb ? `<div class="d-flex flex-wrap gap-2">
      <button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-vm-cmdb-link="${skywriterEscape(vm.id)}">${escapeHtml(t(link ? 'pages.skywriter.cmdb.relink' : 'pages.skywriter.cmdb.link'))}</button>
      ${link ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-vm-cmdb-reconcile="${skywriterEscape(vm.id)}">${escapeHtml(t('pages.skywriter.cmdb.reconcile'))}</button>` : ''}
      ${link ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-vm-cmdb-unlink="${skywriterEscape(vm.id)}">${escapeHtml(t('pages.skywriter.cmdb.unlink'))}</button>` : ''}
    </div>` : `<div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.cmdb.readOnly'))}</div>`}
  </div>`;
  api.body.querySelector('[data-skywriter-vm-cmdb-link]')?.addEventListener('click', () => {
    api.hide();
    openCmdbLinkForm('virtual_machine', vm, link, done);
  });
  api.body.querySelector('[data-skywriter-vm-cmdb-reconcile]')?.addEventListener('click', async (event) => {
    const button = event.currentTarget;
    button.disabled = true;
    try {
      await reconcileCmdbResource('virtual_machine', vm.id);
      toast(t('pages.skywriter.cmdb.reconciledToast'), { type: 'success', title: t('pages.skywriter.title') });
      api.hide();
      if (typeof done === 'function') await done();
    } catch (error) {
      button.disabled = false;
      toast(error?.message || t('pages.skywriter.cmdb.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
    }
  });
  api.body.querySelector('[data-skywriter-vm-cmdb-unlink]')?.addEventListener('click', async () => {
    api.hide();
    const ok = await confirmDialog({
      title: t('pages.skywriter.cmdb.unlinkTitle'),
      message: t('pages.skywriter.cmdb.unlinkMessage', { name: vm.name || vm.id }),
      confirmLabel: t('pages.skywriter.cmdb.unlink'),
      variant: 'danger',
    });
    if (!ok) return;
    try {
      await unlinkCmdbResource('virtual_machine', vm.id);
      toast(t('pages.skywriter.cmdb.unlinkedToast'), { type: 'success', title: t('pages.skywriter.title') });
      if (typeof done === 'function') await done();
    } catch (error) {
      toast(error?.message || t('pages.skywriter.cmdb.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
    }
  });
  api.show();
}

async function renderHostDetail(shell, hostId) {
  const load = async () => {
    const host = await dataSource.getSkywriterHost(hostId);
    const canManage = canOperation('skywriter_kvm_host', 'manage', host, { capabilityFallback: ['app:skywriter:host.manage'] });
    const transitions = Array.isArray(host.availableTransitions) ? host.availableTransitions : [];
    const operations = Array.isArray(host.operations) ? host.operations : [];
    const latest = host.latestObservation;
    const redacted = Array.isArray(host.redactedFields) ? host.redactedFields : [];
    const canEnroll = canManage && host.state === 'quarantined';
    const canReimage = canManage && ['available', 'ready', 'maintenance'].includes(String(host.state || ''));
    const canRetire = canManage && transitions.includes('retired');
    const hostPermissions = host.permissions || {};
    const hostFenced = host.fenced === true;
    const maintenanceWindow = host.maintenanceWindow && typeof host.maintenanceWindow === 'object' ? host.maintenanceWindow : null;
    const canDrain = canManage && !hostFenced && host.state !== 'retired' && host.state !== 'maintenance' && hostPermissions.canDrain !== false;
    const canEvacuate = canManage && !hostFenced && host.state !== 'retired' && host.drainState !== 'evacuated' && hostPermissions.canEvacuate !== false;
    const canResume = canManage && !hostFenced && hostPermissions.canResume !== false && (host.state === 'maintenance' || (host.drainState && host.drainState !== 'none'));
    const canReplace = canManage && !hostFenced && host.state !== 'retired' && !host.replacedByHostId && hostPermissions.canReplace !== false;
    const cmdbLink = host.cmdbLink && typeof host.cmdbLink === 'object' ? host.cmdbLink : null;
    const canManageCmdb = hostPermissions.canManageCmdb !== undefined ? Boolean(hostPermissions.canManageCmdb) : canManage;
    shell.setHeader({
      title: `${t('pages.skywriter.host.title')}: ${host.name || host.id}`,
      subtitle: t('pages.skywriter.host.subtitle'),
      actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/skywriter/hosts">${escapeHtml(t('pages.skywriter.backToHosts'))}</a>${canEnroll ? `<button type="button" class="btn btn-outline-success btn-sm" data-skywriter-enroll-host="${skywriterEscape(host.id)}">${escapeHtml(t('pages.skywriter.enrollHost'))}</button>` : ''}${canReimage ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-reimage-host="${skywriterEscape(host.id)}">${escapeHtml(t('pages.skywriter.reimageHost'))}</button>` : ''}${canRetire ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-retire-host="${skywriterEscape(host.id)}">${escapeHtml(t('pages.skywriter.retireHost'))}</button>` : ''}${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-host="${skywriterEscape(host.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button>` : ''}`,
    });
    const iloHtml = redacted.includes('iloUrl')
      ? `<div class="text-body-secondary small" data-skywriter-ilo-redacted>${escapeHtml(t('pages.skywriter.host.iloHidden'))}</div>`
      : iloLinkHtml(host.iloUrl, { detailed: true });
    shell.contentEl.innerHTML = `<div data-skywriter-host-detail="${skywriterEscape(host.id)}">
      <div class="row g-3 mb-3">
        <div class="col-lg-6">
          <section class="tt-card h-100" data-skywriter-host-desired>
            ${renderCardHead({ titleHtml: `<i class="bi bi-hdd-rack me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.site.desiredState'))}` })}
            <div class="tt-card-body">
              <dl class="row small mb-0">
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colName'))}</dt><dd class="col-7">${skywriterEscape(host.name)}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.host.hostname'))}</dt><dd class="col-7">${skywriterEscape(host.hostname || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colSite'))}</dt><dd class="col-7">${skywriterEscape(host.siteName || host.siteId || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.host.cluster'))}</dt><dd class="col-7">${skywriterEscape(host.clusterName || host.clusterId || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.host.cpuCores'))}</dt><dd class="col-7">${skywriterEscape(String(host.cpuCores ?? 0))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.host.memoryGiB'))}</dt><dd class="col-7">${skywriterEscape(String(host.memoryGiB ?? 0))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.hosts.desiredState'))}</dt><dd class="col-7">${skywriterStatusBadge(host.state, host.stateLabel || skywriterStateLabel(host.state))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.desiredGeneration'))}</dt><dd class="col-7">${skywriterEscape(String(host.desiredGeneration ?? 0))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.providerStatus'))}</dt><dd class="col-7">${skywriterEscape(host.providerStatus || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.description'))}</dt><dd class="col-7">${skywriterEscape(host.description || '-')}</dd>
              </dl>
              ${redacted.length ? `<div class="small text-body-secondary mt-2">${escapeHtml(t('pages.skywriter.site.redacted', { fields: redacted.join(', ') }))}</div>` : ''}
            </div>
          </section>
        </div>
        <div class="col-lg-6">
          <section class="tt-card h-100" data-skywriter-host-observed>
            ${renderCardHead({ titleHtml: `<i class="bi bi-eye me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.site.observedState'))}` })}
            <div class="tt-card-body">
              <dl class="row small mb-0">
                <dt class="col-5">${escapeHtml(t('pages.skywriter.hosts.observedState'))}</dt><dd class="col-7">${skywriterStatusBadge(host.observedState, host.observedStateLabel || skywriterStateLabel(host.observedState))}${host.hasDrift ? ` ${badge(t('pages.skywriter.host.drift'), 'warning')}` : ''}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.observedGeneration'))}</dt><dd class="col-7">${skywriterEscape(String(host.observedGeneration ?? 0))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.lastObserved'))}</dt><dd class="col-7">${skywriterEscape(skywriterDate(host.lastObservedAt))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.lastError'))}</dt><dd class="col-7">${skywriterEscape(host.lastError || '-')}</dd>
              </dl>
              ${latest ? `<div class="border-top mt-2 pt-2"><div class="small fw-semibold mb-1">${escapeHtml(t('pages.skywriter.host.latestObservation'))}</div><dl class="row small mb-0">
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colStatus'))}</dt><dd class="col-7">${skywriterStatusBadge(latest.state, skywriterStateLabel(latest.state))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.providerStatus'))}</dt><dd class="col-7">${skywriterEscape(latest.providerStatus || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.lastObserved'))}</dt><dd class="col-7">${skywriterEscape(skywriterDate(latest.observedAt))}</dd>
              </dl>${latest.observed && Object.keys(latest.observed).length ? `<pre class="small bg-body-tertiary rounded p-2 mt-2 mb-0" data-skywriter-observed-json>${skywriterEscape(skywriterSafeJson(latest.observed))}</pre>` : ''}</div>` : ''}
            </div>
          </section>
        </div>
      </div>
      <div class="row g-3 mb-3">
        <div class="col-lg-5">
          <section class="tt-card h-100" data-skywriter-host-ilo>
            ${renderCardHead({ titleHtml: `<i class="bi bi-hdd-network me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.host.iloLink'))}` })}
            <div class="tt-card-body">${iloHtml}</div>
          </section>
        </div>
        <div class="col-lg-7">
          ${canManage && transitions.length ? `<section class="tt-card h-100" data-skywriter-host-transitions>
            ${renderCardHead({ titleHtml: `<i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.host.transitions'))}` })}
            <div class="tt-card-body d-flex flex-wrap gap-2">
              ${transitions.map((target) => `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-transition-host="${skywriterEscape(host.id)}" data-skywriter-transition-state="${skywriterEscape(target)}">${escapeHtml(t('pages.skywriter.host.setToState', { state: skywriterStateLabel(target) }))}</button>`).join('')}
            </div>
          </section>` : `<section class="tt-card h-100" data-skywriter-host-transitions>
            ${renderCardHead({ titleHtml: `<i class="bi bi-arrow-left-right me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.host.transitions'))}` })}
            <div class="tt-card-body text-body-secondary small">${escapeHtml(canManage ? t('pages.skywriter.host.noTransitions') : t('pages.skywriter.host.transitionsReadOnly'))}</div>
          </section>`}
        </div>
      </div>
      <section class="tt-card mb-3" data-skywriter-host-maintenance>
        ${renderCardHead({ titleHtml: `<i class="bi bi-tools me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.host.maintenanceTitle'))}`, subtitleHtml: escapeHtml(t('pages.skywriter.host.maintenanceSubtitle')) })}
        <div class="tt-card-body">
          <dl class="row small mb-3">
            <dt class="col-sm-3 col-lg-2">${escapeHtml(t('pages.skywriter.host.drainState'))}</dt><dd class="col-sm-9 col-lg-4">${skywriterStatusBadge(host.drainState || 'none', host.drainStateLabel || skywriterStateLabel(host.drainState || 'none'))}</dd>
            <dt class="col-sm-3 col-lg-2">${escapeHtml(t('pages.skywriter.host.maintenanceReason'))}</dt><dd class="col-sm-9 col-lg-4">${skywriterEscape(host.maintenanceReasonLabel || host.maintenanceReason || '-')}</dd>
            <dt class="col-sm-3 col-lg-2">${escapeHtml(t('pages.skywriter.host.maintenanceWindow'))}</dt><dd class="col-sm-9 col-lg-4">${skywriterEscape(maintenanceWindowSummary(maintenanceWindow))}</dd>
            <dt class="col-sm-3 col-lg-2">${escapeHtml(t('pages.skywriter.host.hostEpoch'))}</dt><dd class="col-sm-9 col-lg-4">${skywriterEscape(String(host.hostEpoch ?? 0))}</dd>
            <dt class="col-sm-3 col-lg-2">${escapeHtml(t('pages.skywriter.host.ciLink'))}</dt><dd class="col-sm-9 col-lg-4">${redacted.includes('ciId') ? escapeHtml(t('pages.skywriter.host.ciHidden')) : skywriterEscape(host.ciId || '-')}</dd>
            <dt class="col-sm-3 col-lg-2">${escapeHtml(t('pages.skywriter.host.replaces'))}</dt><dd class="col-sm-9 col-lg-4">${skywriterEscape(host.replacesHostName || host.replacesHostId || '-')}</dd>
            <dt class="col-sm-3 col-lg-2">${escapeHtml(t('pages.skywriter.host.replacedBy'))}</dt><dd class="col-sm-9 col-lg-4">${skywriterEscape(host.replacedByHostName || host.replacedByHostId || '-')}</dd>
          </dl>
          <div class="d-flex flex-wrap gap-2" data-skywriter-host-maintenance-actions>
            ${canDrain ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-drain-host="${skywriterEscape(host.id)}"><i class="bi bi-box-arrow-down me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.drainHost'))}</button>` : ''}
            ${canEvacuate ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-evacuate-host="${skywriterEscape(host.id)}"><i class="bi bi-box-arrow-right me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.evacuateHost'))}</button>` : ''}
            ${canResume ? `<button type="button" class="btn btn-outline-success btn-sm" data-skywriter-resume-host="${skywriterEscape(host.id)}"><i class="bi bi-play-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.resumeHost'))}</button>` : ''}
            ${canReplace ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-replace-host="${skywriterEscape(host.id)}"><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.replaceHost'))}</button>` : ''}
            ${!canDrain && !canEvacuate && !canResume && !canReplace ? `<span class="text-body-secondary small">${escapeHtml(canManage ? t('pages.skywriter.host.noMaintenanceActions') : t('pages.skywriter.host.maintenanceReadOnly'))}</span>` : ''}
          </div>
        </div>
      </section>
      <section class="tt-card mb-3" data-skywriter-host-cmdb>
        ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.cmdb.title'))}`, subtitleHtml: escapeHtml(t('pages.skywriter.cmdb.subtitle')) })}
        <div class="tt-card-body">
          <div data-skywriter-host-cmdb-summary>${cmdbLinkSummaryHtml(cmdbLink)}</div>
          <div class="small text-body-secondary mt-2">${escapeHtml(t('pages.skywriter.cmdb.hostScopeHint'))}</div>
          ${canManageCmdb ? `<div class="d-flex flex-wrap gap-2 mt-3" data-skywriter-host-cmdb-actions>
            <button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-host-cmdb-link="${skywriterEscape(host.id)}">${escapeHtml(t(cmdbLink ? 'pages.skywriter.cmdb.relink' : 'pages.skywriter.cmdb.link'))}</button>
            ${cmdbLink ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-host-cmdb-reconcile="${skywriterEscape(host.id)}">${escapeHtml(t('pages.skywriter.cmdb.reconcile'))}</button>` : ''}
            ${cmdbLink ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-host-cmdb-unlink="${skywriterEscape(host.id)}">${escapeHtml(t('pages.skywriter.cmdb.unlink'))}</button>` : ''}
          </div>` : `<div class="small text-body-secondary mt-2" data-skywriter-host-cmdb-readonly>${escapeHtml(t('pages.skywriter.cmdb.readOnly'))}</div>`}
        </div>
      </section>
      <section class="tt-card tt-table-card" data-skywriter-host-operations>
        ${renderCardHead({ titleHtml: `<i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.host.operations'))} (${operations.length})` })}
        <div class="tt-card-body">${operations.length ? operationsTableHtml(operations) : renderEmptyState({ icon: 'bi-arrow-repeat', contentHtml: escapeHtml(t('pages.skywriter.host.noOperations')) })}</div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const runAction = async (button, action, successKey) => {
      button.disabled = true;
      try {
        await action();
        toast(t(successKey), { type: 'success', title: t('pages.skywriter.title') });
        await load();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriter.hostActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    };
    shell.actionsEl.querySelector('[data-skywriter-edit-host]')?.addEventListener('click', () => openHostModal(host, load));
    shell.actionsEl.querySelector('[data-skywriter-enroll-host]')?.addEventListener('click', (event) => runAction(event.currentTarget, () => dataSource.enrollSkywriterHost(host.id, {}), 'pages.skywriter.hostEnrolled'));
    shell.actionsEl.querySelector('[data-skywriter-reimage-host]')?.addEventListener('click', (event) => runAction(event.currentTarget, () => dataSource.reimageSkywriterHost(host.id, {}), 'pages.skywriter.hostReimaged'));
    shell.actionsEl.querySelector('[data-skywriter-retire-host]')?.addEventListener('click', (event) => runAction(event.currentTarget, () => dataSource.retireSkywriterHost(host.id, {}), 'pages.skywriter.hostRetired'));
    shell.contentEl.querySelectorAll('[data-skywriter-transition-host]').forEach((button) => button.addEventListener('click', () => runAction(button, () => dataSource.transitionSkywriterHost(host.id, { state: button.dataset.skywriterTransitionState }), 'pages.skywriter.hostTransitioned')));
    shell.contentEl.querySelector('[data-skywriter-drain-host]')?.addEventListener('click', () => openHostMaintenanceModal(host, 'drain', load));
    shell.contentEl.querySelector('[data-skywriter-evacuate-host]')?.addEventListener('click', () => openHostMaintenanceModal(host, 'evacuate', load));
    shell.contentEl.querySelector('[data-skywriter-resume-host]')?.addEventListener('click', (event) => runAction(event.currentTarget, () => dataSource.resumeSkywriterHost(host.id, { state: 'available', reason: 'maintenance' }), 'pages.skywriter.hostResumed'));
    shell.contentEl.querySelector('[data-skywriter-replace-host]')?.addEventListener('click', () => openHostReplaceModal(host, load));
    shell.contentEl.querySelector('[data-skywriter-host-cmdb-link]')?.addEventListener('click', async () => {
      await openCmdbLinkForm('host', { id: host.id, name: host.name }, cmdbLink, load);
    });
    shell.contentEl.querySelector('[data-skywriter-host-cmdb-reconcile]')?.addEventListener('click', (event) => runAction(event.currentTarget, () => reconcileCmdbResource('host', host.id), 'pages.skywriter.cmdb.reconciledToast'));
    shell.contentEl.querySelector('[data-skywriter-host-cmdb-unlink]')?.addEventListener('click', async (event) => {
      const button = event.currentTarget;
      const ok = await confirmDialog({
        title: t('pages.skywriter.cmdb.unlinkTitle'),
        message: t('pages.skywriter.cmdb.unlinkMessage', { name: host.name || host.id }),
        confirmLabel: t('pages.skywriter.cmdb.unlink'),
        variant: 'danger',
      });
      if (!ok) return;
      await runAction(button, () => unlinkCmdbResource('host', host.id), 'pages.skywriter.cmdb.unlinkedToast');
    });
    bindOperationActions(shell, load);
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.host.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  }
}

async function renderOperations(shell) {
  const load = async () => {
    const data = await dataSource.listSkywriterOperations({});
    const items = Array.isArray(data.items) ? data.items : [];
    shell.setHeader({
      title: t('pages.skywriter.operations.title'),
      subtitle: t('pages.skywriter.operations.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>`,
    });
    shell.contentEl.innerHTML = `<section class="tt-card tt-table-card" data-skywriter-operations>
      ${renderCardHead({ titleHtml: `<i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.operations.title'))} (${items.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.operations.subtitle')) })}
      <div class="tt-card-body">${operationsTableHtml(items)}</div>
    </section>`;
    enhanceSkywriterTables(shell.contentEl);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => load().catch(showLoadFailed));
    bindOperationActions(shell, load);
  };
  const showLoadFailed = (error) => {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.operations.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.operations.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  }
}

async function renderOperationDetail(shell, operationId) {
  const load = async () => {
    const operation = await dataSource.getSkywriterOperation(operationId);
    const observation = operation.observation || null;
    const canRetry = inArrayStatus(operation, ['failed', 'cancelled']) && canOperation('skywriter_operation', 'retry', operation, { capabilityFallback: [] });
    const canCancel = inArrayStatus(operation, ['queued', 'running']) && canOperation('skywriter_operation', 'cancel', operation, { capabilityFallback: [] });
    shell.setHeader({
      title: `${t('pages.skywriter.operation.title')}: ${skywriterOperationTypeLabel(operation)}`,
      subtitle: t('pages.skywriter.operation.subtitle'),
      actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/skywriter/operations">${escapeHtml(t('pages.skywriter.backToOperations'))}</a>${canRetry ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-retry-operation="${skywriterEscape(operation.id)}">${escapeHtml(t('pages.skywriter.retryOperation'))}</button>` : ''}${canCancel ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-cancel-operation="${skywriterEscape(operation.id)}">${escapeHtml(t('pages.skywriter.cancelOperation'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-operation-detail="${skywriterEscape(operation.id)}">
      <div class="row g-3 mb-3">
        <div class="col-lg-7">
          <section class="tt-card h-100" data-skywriter-operation-desired>
            ${renderCardHead({ titleHtml: `<i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.operation.title'))}` })}
            <div class="tt-card-body">
              <dl class="row small mb-0">
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colType'))}</dt><dd class="col-7">${skywriterEscape(skywriterOperationTypeLabel(operation))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colStatus'))}</dt><dd class="col-7">${skywriterStatusBadge(operation.status, operation.statusLabel || operation.status)}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colSite'))}</dt><dd class="col-7">${skywriterSiteHtml(operation.siteId, operation.siteName)}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colResource'))}</dt><dd class="col-7">${skywriterResourceHtml(operation)}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colDesired'))}</dt><dd class="col-7">${skywriterEscape(String(operation.desiredGeneration ?? 0))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colObserved'))}</dt><dd class="col-7">${skywriterEscape(String(operation.observedGeneration ?? 0))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.providerStatus'))}</dt><dd class="col-7">${skywriterEscape(operation.providerStatus || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.lastError'))}</dt><dd class="col-7">${skywriterEscape(operation.error || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colCreated'))}</dt><dd class="col-7">${skywriterEscape(skywriterDate(operation.createdAt))}</dd>
              </dl>
            </div>
          </section>
        </div>
        <div class="col-lg-5">
          <section class="tt-card h-100" data-skywriter-operation-observed>
            ${renderCardHead({ titleHtml: `<i class="bi bi-eye me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.operation.observation'))}` })}
            <div class="tt-card-body">
              ${observation ? `<dl class="row small mb-0">
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colStatus'))}</dt><dd class="col-7">${skywriterStatusBadge(observation.state, observation.state)}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.observedGeneration'))}</dt><dd class="col-7">${skywriterEscape(String(observation.observedGeneration ?? 0))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.lastObserved'))}</dt><dd class="col-7">${skywriterEscape(skywriterDate(observation.observedAt))}</dd>
              </dl>${observation.observed && Object.keys(observation.observed).length ? `<pre class="small bg-body-tertiary rounded p-2 mt-2 mb-0">${skywriterEscape(skywriterSafeJson(observation.observed))}</pre>` : ''}` : renderEmptyState({ icon: 'bi-eye', contentHtml: escapeHtml(t('pages.skywriter.operation.noObservation')) })}
            </div>
          </section>
        </div>
      </div>
      <div class="row g-3">
        <div class="col-lg-6"><section class="tt-card h-100" data-skywriter-operation-input>${renderCardHead({ titleHtml: escapeHtml(t('pages.skywriter.operation.input')) })}<div class="tt-card-body"><pre class="small bg-body-tertiary rounded p-2 mb-0">${skywriterEscape(skywriterSafeJson(operation.input || {}))}</pre></div></section></div>
        <div class="col-lg-6"><section class="tt-card h-100" data-skywriter-operation-result>${renderCardHead({ titleHtml: escapeHtml(t('pages.skywriter.operation.result')) })}<div class="tt-card-body"><pre class="small bg-body-tertiary rounded p-2 mb-0">${skywriterEscape(skywriterSafeJson(operation.result || {}))}</pre></div></section></div>
      </div>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    bindOperationActions(shell, load);
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.operation.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  }
}

function formatUsageQuantity(value) {
  const number = Number(value ?? 0);
  if (!Number.isFinite(number)) return '0';
  return Number.isInteger(number) ? String(number) : number.toFixed(2).replace(/\.?0+$/, '');
}

function usageCsvCell(value) {
  const text = String(value ?? '');
  return /[",\r\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
}

function usageCsv(rows) {
  const headers = ['metric', 'metricLabel', 'resourceType', 'resourceId', 'projectId', 'siteId', 'periodStart', 'periodEnd', 'quantity', 'unit', 'billableCandidate', 'recordCount', 'sources'];
  const lines = [headers.join(',')];
  for (const row of Array.isArray(rows) ? rows : []) {
    const values = [
      row.metric, row.metricLabel, row.resourceType, row.resourceId, row.projectId || '', row.siteId || '',
      row.periodStart, row.periodEnd, row.quantity, row.unit, Boolean(row.billableCandidate), row.recordCount,
      Array.isArray(row.sources) ? row.sources.join(';') : '',
    ];
    lines.push(values.map(usageCsvCell).join(','));
  }
  return lines.join('\n') + '\n';
}

function downloadUsageFile(filename, content) {
  const blob = new Blob([content], { type: 'text/csv;charset=utf-8' });
  const url = window.URL.createObjectURL(blob);
  const link = document.createElement('a');
  link.href = url;
  link.download = filename;
  link.rel = 'noopener';
  document.body.appendChild(link);
  link.click();
  link.remove();
  try { window.URL.revokeObjectURL(url); } catch { /* jsdom/browser cleanup */ }
}

function healingWindowFromPayload(payload) {
  const mode = String(payload.windowMode || 'immediate');
  if (mode === 'immediate' && !payload.startAt && !payload.endAt && !payload.durationSeconds) return [];
  const window = { mode, timezone: String(payload.timezone || 'UTC') };
  if (payload.startAt) window.startAt = String(payload.startAt).trim();
  if (payload.endAt) window.endAt = String(payload.endAt).trim();
  if (payload.durationSeconds !== undefined && payload.durationSeconds !== null && String(payload.durationSeconds).trim() !== '') window.durationSeconds = Number(payload.durationSeconds);
  return window;
}

function healingPolicyValues(policy) {
  if (!policy) {
    return {
      enabled: true, scope: 'tenant', mode: 'observe', targetResourceTypes: ['virtual_machine'],
      rules: [{ trigger: 'vm_crashed', action: 'auto_restart' }], maxAttempts: 3, cooldownSeconds: 300,
      maxActionsPerWindow: 5, windowSeconds: 3600, maxResourcesPerAction: 5, windowMode: 'immediate', timezone: 'UTC',
    };
  }
  const window = policy.maintenanceWindow && typeof policy.maintenanceWindow === 'object' ? policy.maintenanceWindow : {};
  return {
    name: policy.name || '', description: policy.description || '', enabled: policy.enabled !== false, scope: policy.scope || 'tenant', scopeId: policy.scopeId || '',
    mode: policy.mode || 'observe', targetResourceTypes: Array.isArray(policy.targetResourceTypes) ? policy.targetResourceTypes : [],
    rules: Array.isArray(policy.rules) ? policy.rules.map((rule) => ({ trigger: rule.trigger || '', action: rule.action || '' })) : [],
    shadowMode: policy.shadowMode === true, dryRun: policy.dryRun === true,
    maxAttempts: policy.maxAttempts ?? 3, cooldownSeconds: policy.cooldownSeconds ?? 300,
    maxActionsPerWindow: policy.maxActionsPerWindow ?? 5, windowSeconds: policy.windowSeconds ?? 3600,
    maxResourcesPerAction: policy.maxResourcesPerAction ?? 5,
    windowMode: window.mode || 'immediate', startAt: window.startAt || '', endAt: window.endAt || '', timezone: window.timezone || 'UTC',
    escalationTargetType: policy.escalationTargetType || '', escalationTargetId: policy.escalationTargetId || '', createIncident: policy.createIncident === true,
  };
}

async function openHealingPolicyModal(policy = null, done = null) {
  try {
    const result = await openFormModal({
      title: policy ? t('pages.skywriter.healing.editTitle') : t('pages.skywriter.healing.createTitle'),
      formName: 'skywriter_healing_policy',
      values: healingPolicyValues(policy),
      submitLabel: policy ? t('pages.skywriter.healing.savePolicy') : t('pages.skywriter.healing.createPolicy'),
      onSubmit: async (payload) => {
        const body = {
          name: payload.name, description: payload.description || '', enabled: Boolean(payload.enabled), scope: payload.scope, scopeId: payload.scopeId || '',
          mode: payload.mode, targetResourceTypes: Array.isArray(payload.targetResourceTypes) ? payload.targetResourceTypes : [],
          rules: Array.isArray(payload.rules) ? payload.rules.map((rule) => ({ trigger: rule.trigger, action: rule.action })) : [],
          shadowMode: Boolean(payload.shadowMode), dryRun: Boolean(payload.dryRun),
          maxAttempts: Number(payload.maxAttempts ?? 3), cooldownSeconds: Number(payload.cooldownSeconds ?? 300),
          maxActionsPerWindow: Number(payload.maxActionsPerWindow ?? 5), windowSeconds: Number(payload.windowSeconds ?? 3600),
          maxResourcesPerAction: Number(payload.maxResourcesPerAction ?? 5), maintenanceWindow: healingWindowFromPayload(payload),
          escalationTargetType: payload.escalationTargetType || '', escalationTargetId: payload.escalationTargetId || '',
          createIncident: Boolean(payload.createIncident),
        };
        return policy ? dataSource.updateSkywriterHealingPolicy(policy.id, body) : dataSource.createSkywriterHealingPolicy(body);
      },
    });
    if (!result) return;
    toast(t(policy ? 'pages.skywriter.healing.policyUpdated' : 'pages.skywriter.healing.policyCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.healing.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

function healingActionLinksHtml(action) {
  const links = [];
  if (action.planId) links.push(`<a href="#/skywriter/plans/${encodeURIComponent(action.planId)}">${escapeHtml(t('pages.skywriter.healing.planLink'))}</a>`);
  if (action.operationId) links.push(`<a href="#/skywriter/operations/${encodeURIComponent(action.operationId)}">${escapeHtml(t('pages.skywriter.healing.operationLink'))}</a>`);
  if (action.approvalId) links.push(`<span class="small">${escapeHtml(t('pages.skywriter.healing.approvalShort', { id: action.approvalId }))}</span>`);
  if (action.incidentId) links.push(`<span class="small">${escapeHtml(t('pages.skywriter.healing.incidentShort', { id: action.incidentId }))}</span>`);
  return links.join(' · ') || '-';
}

async function renderHealing(shell) {
  const actionFilters = { status: '' };
  const load = async () => {
    const [policyResult, actionResult] = await Promise.allSettled([
      dataSource.listSkywriterHealingPolicies({}),
      dataSource.listSkywriterHealingActions({ limit: 100, ...(actionFilters.status ? { status: actionFilters.status } : {}) }),
    ]);
    if (policyResult.status === 'rejected') throw policyResult.reason;
    const policyData = policyResult.value || {};
    const policies = Array.isArray(policyData.items) ? policyData.items : [];
    const actionData = actionResult.status === 'fulfilled' ? (actionResult.value || {}) : {};
    const actions = Array.isArray(actionData.items) ? actionData.items : [];
    const permissions = policyData.permissions || {};
    const killSwitch = policyData.killSwitch || actionData.killSwitch || {};
    const canManage = Boolean(permissions.canManage);
    const canEvaluate = Boolean(permissions.canEvaluate);
    const canKill = Boolean(permissions.canSetKillSwitch);
    const options = policyData.options || {};
    const statusOptions = Array.isArray(store.state.meta?.skywriterHealingActionStatuses) ? store.state.meta.skywriterHealingActionStatuses : [];
    shell.setHeader({
      title: t('pages.skywriter.healing.title'),
      subtitle: t('pages.skywriter.healing.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${canEvaluate ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-evaluate-healing><i class="bi bi-play-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.healing.evaluateNow'))}</button>` : ''}${canManage ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-create-healing-policy><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.healing.createPolicy'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-healing-page>
      <section class="tt-card mb-3" data-skywriter-healing-kill-switch>
        ${renderCardHead({ titleHtml: `<i class="bi bi-shield-exclamation me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.healing.killSwitchTitle'))}`, subtitleHtml: escapeHtml(t('pages.skywriter.healing.killSwitchSubtitle')) })}
        <div class="tt-card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
          <div>
            ${killSwitch.enabled ? badge(t('pages.skywriter.healing.killSwitchEnabled'), 'danger', 'bi-shield-lock') : badge(t('pages.skywriter.healing.killSwitchDisabled'), 'secondary', 'bi-shield-check')}
            ${killSwitch.reason ? `<span class="small text-body-secondary ms-2">${skywriterEscape(killSwitch.reason)}</span>` : ''}
            ${killSwitch.updatedAt ? `<div class="small text-body-secondary mt-1">${escapeHtml(t('pages.skywriter.healing.killSwitchUpdated', { time: skywriterDate(killSwitch.updatedAt) }))}</div>` : ''}
          </div>
          ${canKill ? `<button type="button" class="btn btn-sm ${killSwitch.enabled ? 'btn-outline-secondary' : 'btn-outline-danger'}" data-skywriter-healing-kill-switch-toggle="${killSwitch.enabled ? 'off' : 'on'}">${escapeHtml(killSwitch.enabled ? t('pages.skywriter.healing.disableKillSwitch') : t('pages.skywriter.healing.enableKillSwitch'))}</button>` : ''}
        </div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-healing-policies>
        ${renderCardHead({ titleHtml: `<i class="bi bi-heart-pulse me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.healing.policiesTitle'))} (${policies.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.healing.policiesSubtitle')), actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-healing-policy-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.healing.createPolicy'))}</button>` : '' })}
        <div class="tt-card-body">
          ${policies.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-healing-policies-table>
            <thead><tr>
              <th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.healing.colScope'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.healing.colMode'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.healing.colTargets'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.healing.colRules'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
              <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
            </tr></thead>
            <tbody>${policies.map((policy) => `<tr data-skywriter-healing-policy-row="${skywriterEscape(policy.id)}">
              <td><span class="fw-semibold">${skywriterEscape(policy.name || policy.id)}</span>${policy.description ? `<div class="small text-body-secondary">${skywriterEscape(policy.description)}</div>` : ''}</td>
              <td>${skywriterEscape(policy.scopeLabel || policy.scope || '-')}${policy.scopeId ? `<div class="small text-body-secondary tt-mono">${skywriterEscape(policy.scopeId)}</div>` : ''}</td>
              <td>${skywriterEscape(policy.modeLabel || policy.mode || '-')}</td>
              <td class="small">${skywriterEscape((policy.targetResourceTypes || []).join(', ') || '-')}</td>
              <td class="small">${(Array.isArray(policy.rules) ? policy.rules : []).map((rule) => `${skywriterEscape(rule.triggerLabel || rule.trigger)} → ${skywriterEscape(rule.actionLabel || rule.action)}`).join('<br>') || '-'}</td>
              <td>${policy.platformScoped ? badge(t('pages.skywriter.healing.platformScoped'), 'info') : ''} ${policy.enabled ? badge(t('pages.skywriter.enabled'), 'success') : badge(t('pages.skywriter.disabled'), 'secondary')} ${policy.paused ? badge(t('pages.skywriter.healing.paused'), 'warning') : ''} ${policy.shadowMode || policy.mode === 'shadow' ? badge(t('pages.skywriter.healing.shadowed'), 'secondary') : ''}</td>
              <td class="text-end text-nowrap">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-healing-evaluate-policy="${skywriterEscape(policy.id)}">${escapeHtml(t('pages.skywriter.healing.evaluate'))}</button>
                ${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-healing-policy="${skywriterEscape(policy.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button>` : ''}
                ${canManage ? (policy.paused ? `<button type="button" class="btn btn-outline-success btn-sm" data-skywriter-resume-healing-policy="${skywriterEscape(policy.id)}">${escapeHtml(t('pages.skywriter.healing.resume'))}</button>` : `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-pause-healing-policy="${skywriterEscape(policy.id)}">${escapeHtml(t('pages.skywriter.healing.pause'))}</button>`) : ''}
                ${canManage ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-healing-policy="${skywriterEscape(policy.id)}" data-skywriter-healing-policy-name="${skywriterEscape(policy.name || policy.id)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
              </td>
            </tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-heart-pulse', contentHtml: escapeHtml(t('pages.skywriter.healing.noPolicies')), actionsHtml: canManage ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-create-healing-policy-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.healing.createPolicy'))}</button>` : '' })}
        </div>
      </section>
      <section class="tt-card tt-table-card" data-skywriter-healing-actions>
        ${renderCardHead({ titleHtml: `<i class="bi bi-clock-history me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.healing.actionsTitle'))} (${actions.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.healing.actionsSubtitle')), actionsHtml: `<select class="form-select form-select-sm" data-skywriter-healing-action-status-filter aria-label="${skywriterEscape(t('pages.skywriter.healing.filterStatus'))}"><option value="">${escapeHtml(t('pages.skywriter.healing.allStatuses'))}</option>${statusOptions.map((row) => `<option value="${skywriterEscape(row.id)}"${actionFilters.status === row.id ? ' selected' : ''}>${skywriterEscape(row.label || row.id)}</option>`).join('')}</select>` })}
        <div class="tt-card-body">
          ${actions.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-healing-actions-table>
            <thead><tr>
              <th scope="col">${escapeHtml(t('pages.skywriter.colCreated'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.healing.colResource'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.healing.colPolicy'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.healing.colTrigger'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.healing.colAction'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.healing.colLinks'))}</th>
            </tr></thead>
            <tbody>${actions.map((action) => `<tr data-skywriter-healing-action-row="${skywriterEscape(action.id)}">
              <td class="small text-body-secondary">${skywriterEscape(skywriterDate(action.createdAt))}</td>
              <td>${skywriterResourceHtml(action)}</td>
              <td class="small">${skywriterEscape(action.policyName || action.policyId)}</td>
              <td class="small">${skywriterEscape(action.triggerLabel || action.trigger)}</td>
              <td class="small">${skywriterEscape(action.actionLabel || action.action)}</td>
              <td>${skywriterStatusBadge(action.status, action.statusLabel || action.status)}${action.reason ? `<div class="small text-body-secondary">${skywriterEscape(action.reason)}</div>` : ''}</td>
              <td class="small">${healingActionLinksHtml(action)}</td>
            </tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-clock-history', contentHtml: escapeHtml(t('pages.skywriter.healing.noActions')) })}
        </div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    const evaluate = async (button) => {
      if (button) button.disabled = true;
      try {
        const result = await dataSource.evaluateSkywriterHealing({});
        const summary = result?.summary || {};
        toast(t('pages.skywriter.healing.evaluated', { executed: String(summary.executed ?? 0), suppressed: String(summary.suppressed ?? 0), escalated: String(summary.escalated ?? 0) }), { type: 'success', title: t('pages.skywriter.title') });
        await load();
      } catch (error) {
        if (button) button.disabled = false;
        toast(error?.message || t('pages.skywriter.healing.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    };
    shell.actionsEl.querySelector('[data-skywriter-evaluate-healing]')?.addEventListener('click', (event) => evaluate(event.currentTarget));
    shell.contentEl.querySelector('[data-skywriter-evaluate-healing]')?.addEventListener('click', (event) => evaluate(event.currentTarget));
    shell.actionsEl.querySelector('[data-skywriter-create-healing-policy]')?.addEventListener('click', () => openHealingPolicyModal(null, reload));
    shell.contentEl.querySelectorAll('[data-skywriter-create-healing-policy-card]').forEach((button) => button.addEventListener('click', () => openHealingPolicyModal(null, reload)));
    shell.contentEl.querySelectorAll('[data-skywriter-healing-evaluate-policy]').forEach((button) => button.addEventListener('click', () => evaluate(button)));
    shell.contentEl.querySelectorAll('[data-skywriter-edit-healing-policy]').forEach((button) => {
      const policy = policies.find((row) => row.id === button.dataset.skywriterEditHealingPolicy);
      if (policy) button.addEventListener('click', () => openHealingPolicyModal(policy, reload));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-pause-healing-policy]').forEach((button) => button.addEventListener('click', async () => {
      button.disabled = true;
      try { await dataSource.pauseSkywriterHealingPolicy(button.dataset.skywriterPauseHealingPolicy, { reason: 'Paused from Healing page' }); toast(t('pages.skywriter.healing.policyPaused'), { type: 'success', title: t('pages.skywriter.title') }); await load(); } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.healing.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
    }));
    shell.contentEl.querySelectorAll('[data-skywriter-resume-healing-policy]').forEach((button) => button.addEventListener('click', async () => {
      button.disabled = true;
      try { await dataSource.resumeSkywriterHealingPolicy(button.dataset.skywriterResumeHealingPolicy, {}); toast(t('pages.skywriter.healing.policyResumed'), { type: 'success', title: t('pages.skywriter.title') }); await load(); } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.healing.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
    }));
    shell.contentEl.querySelectorAll('[data-skywriter-delete-healing-policy]').forEach((button) => button.addEventListener('click', async () => {
      const ok = await confirmDialog({ title: t('pages.skywriter.healing.deleteTitle'), message: t('pages.skywriter.healing.deleteMessage', { name: button.dataset.skywriterHealingPolicyName || button.dataset.skywriterDeleteHealingPolicy }), confirmLabel: t('pages.skywriter.delete'), variant: 'danger' });
      if (!ok) return;
      button.disabled = true;
      try { await dataSource.deleteSkywriterHealingPolicy(button.dataset.skywriterDeleteHealingPolicy); toast(t('pages.skywriter.healing.policyDeleted'), { type: 'success', title: t('pages.skywriter.title') }); await load(); } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.healing.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
    }));
    shell.contentEl.querySelector('[data-skywriter-healing-kill-switch-toggle]')?.addEventListener('click', async (event) => {
      const button = event.currentTarget;
      const enabling = button.dataset.skywriterHealingKillSwitchToggle === 'on';
      const ok = await confirmDialog({
        title: t(enabling ? 'pages.skywriter.healing.enableKillSwitchTitle' : 'pages.skywriter.healing.disableKillSwitchTitle'),
        message: t(enabling ? 'pages.skywriter.healing.enableKillSwitchMessage' : 'pages.skywriter.healing.disableKillSwitchMessage'),
        confirmLabel: t(enabling ? 'pages.skywriter.healing.enableKillSwitch' : 'pages.skywriter.healing.disableKillSwitch'), variant: enabling ? 'danger' : 'primary',
      });
      if (!ok) return;
      button.disabled = true;
      try {
        await dataSource.setSkywriterHealingKillSwitch({ enabled: enabling, reason: enabling ? 'Enabled from Healing page' : '' });
        toast(t(enabling ? 'pages.skywriter.healing.killSwitchTurnedOn' : 'pages.skywriter.healing.killSwitchTurnedOff'), { type: 'success', title: t('pages.skywriter.title') });
        await load();
      } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.healing.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
    });
    shell.contentEl.querySelector('[data-skywriter-healing-action-status-filter]')?.addEventListener('change', async (event) => {
      actionFilters.status = event.currentTarget.value || '';
      await reload();
    });
  };
  const showLoadFailed = (error) => { shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.healing.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); };
  try { await load(); } catch (error) { if (errorStatus(error) === 403) throw error; shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.healing.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); }
}

async function renderUsage(shell) {
  let filters = {};
  let currentItems = [];
  const optionHtml = (options, selected, emptyLabel, labelKey = 'label', idKey = 'id') => {
    const rows = Array.isArray(options) ? options : [];
    const empty = `<option value="">${escapeHtml(emptyLabel)}</option>`;
    return empty + rows.map((row) => {
      const id = String(row?.[idKey] ?? '');
      const label = String(row?.[labelKey] ?? row?.name ?? id);
      return `<option value="${escapeHtml(id)}"${id === String(selected || '') ? ' selected' : ''}>${escapeHtml(label)}</option>`;
    }).join('');
  };
  const load = async () => {
    const [usageResult, quotaResult] = await Promise.allSettled([
      dataSource.listSkywriterUsage(filters),
      dataSource.listSkywriterQuotas({}),
    ]);
    if (usageResult.status === 'rejected') throw usageResult.reason;
    const data = usageResult.value || {};
    const items = Array.isArray(data.items) ? data.items : [];
    const totals = Array.isArray(data.totals) ? data.totals : [];
    const quotas = quotaResult.status === 'fulfilled' ? (quotaResult.value?.items || []) : [];
    currentItems = items;
    const meta = store.state.meta || {};
    const metrics = Array.isArray(meta.skywriterMetrics) && meta.skywriterMetrics.length
      ? meta.skywriterMetrics
      : (Array.isArray(data.billing?.metrics) ? data.billing.metrics : []);
    const resourceTypes = Array.isArray(meta.skywriterUsageResourceTypes) && meta.skywriterUsageResourceTypes.length
      ? meta.skywriterUsageResourceTypes
      : (Array.isArray(data.usageResourceTypes) ? data.usageResourceTypes : []);
    const sites = Array.isArray(meta.skywriterSites) ? meta.skywriterSites : [];
    shell.setHeader({
      title: t('pages.skywriter.usage.title'),
      subtitle: t('pages.skywriter.usage.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button><button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-export-usage><i class="bi bi-download me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.usage.export'))}</button>`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-usage>
      ${renderAlert({ tone: 'info', icon: 'bi-receipt', contentHtml: escapeHtml(t('pages.skywriter.usage.billingDisabled')) })}
      ${totals.length ? `<div class="row g-3 mb-3" data-skywriter-usage-totals>
        ${totals.map((total) => `<div class="col-md-6 col-xl-3">
          <section class="tt-card h-100" data-skywriter-usage-total="${skywriterEscape(total.metric || '')}">
            <div class="tt-card-body">
              <div class="small text-body-secondary">${escapeHtml(total.metricLabel || total.metric || '')}</div>
              <div class="fs-4 fw-semibold">${escapeHtml(formatUsageQuantity(total.quantity))} <span class="fs-6 text-body-secondary">${escapeHtml(total.unit || '')}</span></div>
              <div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.usage.recordsCount', { count: String(total.recordCount ?? 0) }))}${total.billableCandidate ? ` ${badge(t('pages.skywriter.usage.billableCandidate'), 'info')}` : ''}</div>
            </div>
          </section>
        </div>`).join('')}
      </div>` : ''}
      <section class="tt-card mb-3" data-skywriter-usage-filters-card>
        ${renderCardHead({ titleHtml: `<i class="bi bi-funnel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.usage.filtersTitle'))}` })}
        <div class="tt-card-body">
          <form class="row g-2 align-items-end" data-skywriter-usage-filters novalidate>
            <div class="col-6 col-md-2">
              <label class="form-label small mb-1" for="skywriter-usage-metric">${escapeHtml(t('pages.skywriter.usage.metric'))}</label>
              <select class="form-select form-select-sm" id="skywriter-usage-metric" name="metric">${optionHtml(metrics, filters.metric, t('pages.skywriter.usage.allMetrics'))}</select>
            </div>
            <div class="col-6 col-md-2">
              <label class="form-label small mb-1" for="skywriter-usage-resource-type">${escapeHtml(t('pages.skywriter.usage.resourceType'))}</label>
              <select class="form-select form-select-sm" id="skywriter-usage-resource-type" name="resourceType">${optionHtml(resourceTypes, filters.resourceType, t('pages.skywriter.usage.allResourceTypes'))}</select>
            </div>
            <div class="col-6 col-md-2">
              <label class="form-label small mb-1" for="skywriter-usage-site">${escapeHtml(t('pages.skywriter.usage.site'))}</label>
              <select class="form-select form-select-sm" id="skywriter-usage-site" name="siteId">${optionHtml(sites, filters.siteId, t('pages.skywriter.usage.allSites'))}</select>
            </div>
            <div class="col-6 col-md-2">
              <label class="form-label small mb-1" for="skywriter-usage-project">${escapeHtml(t('pages.skywriter.usage.project'))}</label>
              <input class="form-control form-control-sm" id="skywriter-usage-project" name="projectId" maxlength="80" value="${skywriterEscape(filters.projectId || '')}" placeholder="${skywriterEscape(t('pages.skywriter.usage.projectPlaceholder'))}">
            </div>
            <div class="col-6 col-md-2">
              <label class="form-label small mb-1" for="skywriter-usage-period-start">${escapeHtml(t('pages.skywriter.usage.periodStart'))}</label>
              <input type="date" class="form-control form-control-sm" id="skywriter-usage-period-start" name="periodStart" value="${skywriterEscape(filters.periodStart || '')}">
            </div>
            <div class="col-6 col-md-2">
              <label class="form-label small mb-1" for="skywriter-usage-period-end">${escapeHtml(t('pages.skywriter.usage.periodEnd'))}</label>
              <input type="date" class="form-control form-control-sm" id="skywriter-usage-period-end" name="periodEnd" value="${skywriterEscape(filters.periodEnd || '')}">
            </div>
            <div class="col-12 col-md-2">
              <button type="submit" class="btn btn-primary btn-sm w-100" data-skywriter-filter-usage><i class="bi bi-funnel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.usage.filter'))}</button>
            </div>
          </form>
        </div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-usage-table>
        ${renderCardHead({ titleHtml: `<i class="bi bi-bar-chart-line me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.usage.rollupsTitle'))} (${Number(data.total ?? items.length)})`, subtitleHtml: escapeHtml(t('pages.skywriter.usage.rollupsSubtitle')) })}
        <div class="tt-card-body">
          ${items.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0">
            <thead><tr>
              <th scope="col">${escapeHtml(t('pages.skywriter.usage.colMetric'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.usage.colResource'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.usage.colProject'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.usage.colSite'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.usage.colPeriod'))}</th>
              <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.usage.colQuantity'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.usage.colUnit'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.usage.colBillable'))}</th>
              <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.usage.colRecords'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.usage.colSources'))}</th>
            </tr></thead>
            <tbody>${items.map((row) => `<tr data-skywriter-usage-row="${skywriterEscape(row.id || '')}">
              <td><span class="fw-semibold">${escapeHtml(row.metricLabel || row.metric || '-')}</span><div class="small text-body-secondary tt-mono">${escapeHtml(row.metric || '')}</div></td>
              <td>${skywriterResourceHtml(row)}</td>
              <td class="small tt-mono">${escapeHtml(row.projectId || '-')}</td>
              <td>${escapeHtml(row.siteName || row.siteId || '-')}</td>
              <td class="small text-body-secondary">${escapeHtml(skywriterDate(row.periodStart))}<br>${escapeHtml(skywriterDate(row.periodEnd))}</td>
              <td class="text-end fw-semibold">${escapeHtml(formatUsageQuantity(row.quantity))}</td>
              <td>${escapeHtml(row.unit || '')}</td>
              <td>${row.billableCandidate ? badge(t('pages.skywriter.usage.billableCandidate'), 'info') : badge(t('pages.skywriter.usage.notBillable'), 'secondary')}</td>
              <td class="text-end">${escapeHtml(String(row.recordCount ?? 0))}</td>
              <td class="small text-body-secondary">${escapeHtml(Array.isArray(row.sources) && row.sources.length ? row.sources.join(', ') : '-')}</td>
            </tr>`).join('')}</tbody>
          </table></div>` : renderEmptyState({ icon: 'bi-bar-chart-line', contentHtml: escapeHtml(t('pages.skywriter.usage.empty')) })}
        </div>
      </section>
      <section class="tt-card tt-table-card" data-skywriter-usage-quotas>
        ${renderCardHead({ titleHtml: `<i class="bi bi-speedometer2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.quotas.title'))} (${quotas.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.usage.quotasSubtitle')) })}
        <div class="tt-card-body">
          ${quotas.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0">
            <thead><tr>
              <th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.quotas.colResourceType'))}</th>
              <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.quotas.colLimit'))}</th>
              <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.quotas.colUsage'))}</th>
              <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.quotas.colRemaining'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
            </tr></thead>
            <tbody>${quotas.map((quota) => {
              const percent = Math.max(0, Math.min(100, Number(quota.usagePercent ?? 0)));
              return `<tr data-skywriter-usage-quota="${skywriterEscape(quota.id || '')}">
                <td><span class="fw-semibold">${skywriterEscape(quota.name || '')}</span>${quota.siteName ? `<div class="small text-body-secondary">${skywriterEscape(quota.siteName)}</div>` : ''}</td>
                <td>${skywriterEscape(quota.resourceTypeLabel || quota.resourceType || '-')}</td>
                <td class="text-end">${skywriterEscape(String(quota.limitValue ?? 0))}${quota.unit ? `<div class="small text-body-secondary">${skywriterEscape(quota.unit)}</div>` : ''}</td>
                <td class="text-end">${skywriterEscape(String(quota.currentUsage ?? 0))}<div class="small text-body-secondary">${skywriterEscape(formatUsageQuantity(percent))}%</div><div class="progress mt-1" role="progressbar" aria-label="${skywriterEscape(t('pages.skywriter.usage.colQuantity'))}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="${skywriterEscape(String(percent))}"><div class="progress-bar${quota.exceeded ? ' bg-danger' : (quota.nearLimit ? ' bg-warning' : '')}" style="width: ${percent}%"></div></div></td>
                <td class="text-end">${quota.exceeded ? badge(t('pages.skywriter.usage.exceeded'), 'danger') : skywriterEscape(String(quota.remaining ?? 0))}</td>
                <td>${skywriterStatusBadge(quota.status, quota.statusLabel || skywriterStateLabel(quota.status))}${quota.nearLimit && !quota.exceeded ? ` ${badge(t('pages.skywriter.usage.nearLimit'), 'warning')}` : ''}</td>
              </tr>`;
            }).join('')}</tbody>
          </table></div>` : renderEmptyState({ icon: 'bi-speedometer2', contentHtml: escapeHtml(t('pages.skywriter.quotas.empty')) })}
        </div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => reload());
    shell.actionsEl.querySelector('[data-skywriter-export-usage]')?.addEventListener('click', () => {
      if (!currentItems.length) {
        toast(t('pages.skywriter.usage.exportEmpty'), { type: 'info', title: t('pages.skywriter.usage.title') });
        return;
      }
      downloadUsageFile('skywriter-usage.csv', usageCsv(currentItems));
      toast(t('pages.skywriter.usage.exported'), { type: 'success', title: t('pages.skywriter.usage.title') });
    });
    shell.contentEl.querySelector('[data-skywriter-usage-filters]')?.addEventListener('submit', async (event) => {
      event.preventDefault();
      const form = event.currentTarget;
      filters = {
        metric: form.querySelector('[name="metric"]')?.value || '',
        resourceType: form.querySelector('[name="resourceType"]')?.value || '',
        siteId: form.querySelector('[name="siteId"]')?.value || '',
        projectId: (form.querySelector('[name="projectId"]')?.value || '').trim(),
        periodStart: form.querySelector('[name="periodStart"]')?.value || '',
        periodEnd: form.querySelector('[name="periodEnd"]')?.value || '',
      };
      try { await load(); } catch (error) { showLoadFailed(error); }
    });
  };
  const showLoadFailed = (error) => {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.usage.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.usage.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  }
}

async function renderAuditLog(shell) {
  let filters = {};
  const load = async () => {
    const data = await dataSource.getSkywriterAuditLog(filters);
    const items = Array.isArray(data.items) ? data.items : [];
    const actions = [...new Set(items.map((item) => String(item.action || '')).filter(Boolean))].sort();
    shell.setHeader({
      title: t('pages.skywriter.auditLog.title'),
      subtitle: t('pages.skywriter.auditLog.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-audit-log>
      <section class="tt-card mb-3">
        ${renderCardHead({ titleHtml: `<i class="bi bi-funnel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.auditLog.filter'))}` })}
        <div class="tt-card-body">
          <form class="row g-2 align-items-end" data-skywriter-audit-filters>
            <div class="col-md-6">
              <label class="form-label small mb-1" for="skywriter-audit-search">${escapeHtml(t('pages.skywriter.auditLog.searchLabel'))}</label>
              <input class="form-control form-control-sm" id="skywriter-audit-search" name="search" maxlength="200" value="${skywriterEscape(filters.search || '')}" placeholder="${skywriterEscape(t('pages.skywriter.auditLog.searchPlaceholder'))}">
            </div>
            <div class="col-md-4">
              <label class="form-label small mb-1" for="skywriter-audit-action">${escapeHtml(t('pages.skywriter.colAction'))}</label>
              <select class="form-select form-select-sm" id="skywriter-audit-action" name="action">
                <option value="">${escapeHtml(t('pages.skywriter.auditLog.allActions'))}</option>
                ${actions.map((action) => `<option value="${skywriterEscape(action)}"${filters.action === action ? ' selected' : ''}>${skywriterEscape(action)}</option>`).join('')}
              </select>
            </div>
            <div class="col-md-2"><button type="submit" class="btn btn-primary btn-sm w-100">${escapeHtml(t('pages.skywriter.auditLog.filter'))}</button></div>
          </form>
        </div>
      </section>
      <section class="tt-card tt-table-card" data-skywriter-audit-table>
        ${renderCardHead({ titleHtml: `<i class="bi bi-journal-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.auditLog.title'))} (${items.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.auditLog.subtitle')) })}
        <div class="tt-card-body">
          ${items.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0">
            <thead><tr>
              <th scope="col">${escapeHtml(t('pages.skywriter.colTime'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.colAction'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.colActor'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.colTarget'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.colSummary'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.colOutcome'))}</th>
            </tr></thead>
            <tbody>${items.map((row) => `<tr data-skywriter-audit-row="${skywriterEscape(row.id || '')}">
              <td class="small text-body-secondary text-nowrap">${skywriterEscape(skywriterDate(row.at))}</td>
              <td class="tt-mono small">${skywriterEscape(row.action || '')}</td>
              <td>${skywriterEscape(row.actorName || row.actorId || '-')}</td>
              <td class="small">${skywriterEscape(`${row.targetType || ''}${row.targetId ? ` / ${row.targetId}` : ''}`)}</td>
              <td class="small">${skywriterEscape(row.summary || '')}</td>
              <td>${skywriterStatusBadge(row.outcome || 'info', row.outcome || 'info')}</td>
            </tr>`).join('')}</tbody>
          </table></div>` : renderEmptyState({ icon: 'bi-journal-check', contentHtml: escapeHtml(t('pages.skywriter.auditLog.empty')) })}
        </div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => load().catch(showLoadFailed));
    shell.contentEl.querySelector('[data-skywriter-audit-filters]')?.addEventListener('submit', async (event) => {
      event.preventDefault();
      const form = event.currentTarget;
      filters = { search: form.querySelector('[name="search"]')?.value || '', action: form.querySelector('[name="action"]')?.value || '' };
      try { await load(); } catch (error) { showLoadFailed(error); }
    });
  };
  const showLoadFailed = (error) => {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.auditLog.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.auditLog.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  }
}


function storageClusterRowHtml(cluster, canManage) {
  return `<tr data-skywriter-storage-cluster-row="${skywriterEscape(cluster.id)}">
    <td><span class="fw-semibold">${skywriterEscape(cluster.name)}</span>${cluster.description ? `<div class="small text-body-secondary">${skywriterEscape(cluster.description)}</div>` : ''}</td>
    <td>${skywriterEscape(cluster.siteName || cluster.siteId || '-')}</td>
    <td>${skywriterEscape(cluster.backendLabel || cluster.backend || '-')}</td>
    <td>${skywriterStatusBadge(cluster.status, cluster.statusLabel || skywriterStateLabel(cluster.status))}</td>
    <td class="text-end">${skywriterEscape(String(cluster.poolCount ?? 0))}</td>
    <td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-storage-cluster="${skywriterEscape(cluster.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-storage-cluster="${skywriterEscape(cluster.id)}" data-skywriter-cluster-name="${skywriterEscape(cluster.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}</td>
  </tr>`;
}

function storagePoolRowHtml(pool, canManage) {
  return `<tr data-skywriter-storage-pool-row="${skywriterEscape(pool.id)}">
    <td><span class="fw-semibold">${skywriterEscape(pool.name)}</span>${pool.description ? `<div class="small text-body-secondary">${skywriterEscape(pool.description)}</div>` : ''}</td>
    <td>${skywriterEscape(pool.storageClusterName || pool.storageClusterId || '-')}${pool.siteName ? `<div class="small text-body-secondary">${skywriterEscape(pool.siteName)}</div>` : ''}</td>
    <td>${skywriterEscape(pool.deviceClassLabel || pool.deviceClass || '-')}</td>
    <td class="text-end">${skywriterEscape(String(pool.replication ?? '-'))}</td>
    <td class="text-end">${skywriterEscape(String(pool.capacityGiB ?? 0))}</td>
    <td>${skywriterStatusBadge(pool.status, pool.statusLabel || skywriterStateLabel(pool.status))}${Number(pool.observedGeneration || 0) < Number(pool.desiredGeneration || 0) ? ` ${badge(t('pages.skywriter.host.drift'), 'warning')}` : ''}</td>
    <td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-storage-pool="${skywriterEscape(pool.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-storage-pool="${skywriterEscape(pool.id)}" data-skywriter-pool-name="${skywriterEscape(pool.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}</td>
  </tr>`;
}

function volumeRowHtml(volume, canManage) {
  return `<tr data-skywriter-volume-row="${skywriterEscape(volume.id)}">
    <td><span class="fw-semibold">${skywriterEscape(volume.name)}</span>${volume.description ? `<div class="small text-body-secondary">${skywriterEscape(volume.description)}</div>` : ''}</td>
    <td>${skywriterEscape(volume.storagePoolName || volume.storagePoolId || '-')}${volume.siteName ? `<div class="small text-body-secondary">${skywriterEscape(volume.siteName)}</div>` : ''}</td>
    <td class="text-end">${skywriterEscape(String(volume.sizeGiB ?? 0))}</td>
    <td class="text-end">${skywriterEscape(String(volume.iops ?? 0))}</td>
    <td>${volume.encrypted ? badge(t('pages.skywriter.encrypted'), 'info') : '-'}</td>
    <td>${skywriterStatusBadge(volume.status, volume.statusLabel || skywriterStateLabel(volume.status))}${Number(volume.observedGeneration || 0) < Number(volume.desiredGeneration || 0) ? ` ${badge(t('pages.skywriter.host.drift'), 'warning')}` : ''}</td>
    <td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-snapshot-volume="${skywriterEscape(volume.id)}">${escapeHtml(t('pages.skywriter.createSnapshot'))}</button> <button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-clone-volume="${skywriterEscape(volume.id)}">${escapeHtml(t('pages.skywriter.clone'))}</button> <button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-volume="${skywriterEscape(volume.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-volume="${skywriterEscape(volume.id)}" data-skywriter-volume-name="${skywriterEscape(volume.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}</td>
  </tr>`;
}

function snapshotRowHtml(snapshot, canManage) {
  return `<tr data-skywriter-snapshot-row="${skywriterEscape(snapshot.id)}">
    <td><span class="fw-semibold">${skywriterEscape(snapshot.name)}</span></td>
    <td>${skywriterEscape(snapshot.volumeName || snapshot.volumeId || '-')}</td>
    <td class="text-end">${skywriterEscape(String(snapshot.sizeGiB ?? 0))}</td>
    <td>${skywriterStatusBadge(snapshot.status, snapshot.statusLabel || skywriterStateLabel(snapshot.status))}</td>
    <td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-clone-snapshot="${skywriterEscape(snapshot.id)}">${escapeHtml(t('pages.skywriter.snapshots.cloneToVolume'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-snapshot="${skywriterEscape(snapshot.id)}" data-skywriter-snapshot-name="${skywriterEscape(snapshot.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}</td>
  </tr>`;
}

function quotaRowHtml(quota, canManage) {
  return `<tr data-skywriter-quota-row="${skywriterEscape(quota.id)}">
    <td><span class="fw-semibold">${skywriterEscape(quota.name)}</span>${quota.siteName ? `<div class="small text-body-secondary">${skywriterEscape(quota.siteName)}</div>` : ''}</td>
    <td>${skywriterEscape(quota.resourceTypeLabel || quota.resourceType || '-')}</td>
    <td class="text-end">${skywriterEscape(String(quota.limitValue ?? 0))}${quota.unit ? `<div class="small text-body-secondary">${skywriterEscape(quota.unit)}</div>` : ''}</td>
    <td class="text-end">${skywriterEscape(String(quota.currentUsage ?? 0))}</td>
    <td class="text-end">${quota.exceeded ? badge(t('pages.skywriter.quotas.exceeded'), 'danger') : skywriterEscape(String(quota.remaining ?? 0))}</td>
    <td>${skywriterStatusBadge(quota.status, quota.statusLabel || skywriterStateLabel(quota.status))}</td>
    <td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-evaluate-quota="${skywriterEscape(quota.id)}">${escapeHtml(t('pages.skywriter.evaluate'))}</button> <button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-quota="${skywriterEscape(quota.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-quota="${skywriterEscape(quota.id)}" data-skywriter-quota-name="${skywriterEscape(quota.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}</td>
  </tr>`;
}

async function openStorageClusterModal(cluster = null, done = null) {
  try {
    const values = cluster ? { name: cluster.name || '', siteId: cluster.siteId || '', backend: cluster.backend || 'ceph', status: cluster.status || 'active', description: cluster.description || '' } : {};
    const result = await openFormModal({
      title: cluster ? t('pages.skywriter.editStorageCluster') : t('pages.skywriter.addStorageCluster'),
      formName: 'skywriter_storage_cluster', values,
      submitLabel: cluster ? t('pages.skywriter.saveStorageCluster') : t('pages.skywriter.addStorageCluster'),
      onSubmit: async (payload) => (cluster ? dataSource.updateSkywriterStorageCluster(cluster.id, payload) : dataSource.createSkywriterStorageCluster(payload)),
    });
    if (!result) return;
    toast(t(cluster ? 'pages.skywriter.storageClusterUpdated' : 'pages.skywriter.storageClusterCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.storageActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openStoragePoolModal(pool = null, done = null) {
  try {
    const values = pool ? { name: pool.name || '', storageClusterId: pool.storageClusterId || '', deviceClass: pool.deviceClass || 'ssd', replication: pool.replication ?? 3, capacityGiB: pool.capacityGiB ?? 0, status: pool.status || 'active', placementPolicy: pool.placementPolicy || '', description: pool.description || '' } : {};
    const result = await openFormModal({
      title: pool ? t('pages.skywriter.editStoragePool') : t('pages.skywriter.createPool'),
      formName: 'skywriter_storage_pool', values,
      submitLabel: pool ? t('pages.skywriter.saveStoragePool') : t('pages.skywriter.createPool'),
      onSubmit: async (payload) => (pool ? dataSource.updateSkywriterStoragePool(pool.id, payload) : dataSource.createSkywriterStoragePool(payload)),
    });
    if (!result) return;
    toast(t(pool ? 'pages.skywriter.storagePoolUpdated' : 'pages.skywriter.storagePoolCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.storageActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openVolumeModal(volume = null, done = null, extra = {}) {
  try {
    const values = volume ? {
      name: volume.name || '', storagePoolId: volume.storagePoolId || '', siteId: volume.siteId || '',
      sizeGiB: volume.sizeGiB ?? 1, iops: volume.iops ?? 0, encrypted: Boolean(volume.encrypted), description: volume.description || '',
    } : (extra.sourceSnapshotId ? {
      name: `${extra.name || 'Volume'} clone`,
      storagePoolId: extra.storagePoolId || '', siteId: extra.siteId || '',
      sizeGiB: extra.sizeGiB ?? 1, iops: 0, encrypted: Boolean(extra.encrypted), description: '',
    } : {});
    const result = await openFormModal({
      title: volume ? t('pages.skywriter.editVolume') : t('pages.skywriter.createVolume'),
      formName: 'skywriter_volume', values,
      submitLabel: volume ? t('pages.skywriter.saveVolume') : t('pages.skywriter.createVolume'),
      onSubmit: async (payload) => {
        const body = { ...payload, encrypted: Boolean(payload.encrypted) };
        if (extra.sourceSnapshotId && !volume) body.sourceSnapshotId = extra.sourceSnapshotId;
        if (volume) return dataSource.updateSkywriterVolume(volume.id, body);
        return dataSource.createSkywriterVolume(body);
      },
    });
    if (!result) return;
    toast(t(volume ? 'pages.skywriter.volumeUpdated' : 'pages.skywriter.volumeCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.storageActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openCloneVolumeModal(volume, done = null) {
  try {
    const result = await openFormModal({
      title: t('pages.skywriter.cloneVolume'),
      formName: 'skywriter_volume_clone',
      values: { name: `${volume.name || 'volume'} clone` },
      submitLabel: t('pages.skywriter.cloneVolume'),
      onSubmit: async (payload) => dataSource.cloneSkywriterVolume(volume.id, payload),
    });
    if (!result) return;
    toast(t('pages.skywriter.volumeCloned'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.storageActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openSnapshotModal(volumeId = '', done = null) {
  try {
    const result = await openFormModal({
      title: t('pages.skywriter.createSnapshot'),
      formName: 'skywriter_snapshot',
      values: volumeId ? { volumeId } : {},
      submitLabel: t('pages.skywriter.createSnapshot'),
      onSubmit: async (payload) => dataSource.createSkywriterSnapshot(payload),
    });
    if (!result) return;
    toast(t('pages.skywriter.snapshotCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.storageActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openQuotaModal(quota = null, done = null) {
  try {
    const values = quota ? { name: quota.name || '', resourceType: quota.resourceType || '', limitValue: quota.limitValue ?? 0, siteId: quota.siteId || '', status: quota.status || 'active', description: quota.description || '' } : {};
    const result = await openFormModal({
      title: quota ? t('pages.skywriter.editQuota') : t('pages.skywriter.createQuota'),
      formName: 'skywriter_quota', values,
      submitLabel: quota ? t('pages.skywriter.saveQuota') : t('pages.skywriter.createQuota'),
      onSubmit: async (payload) => (quota ? dataSource.updateSkywriterQuota(quota.id, payload) : dataSource.createSkywriterQuota(payload)),
    });
    if (!result) return;
    toast(t(quota ? 'pages.skywriter.quotaUpdated' : 'pages.skywriter.quotaCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.storageActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openQuotaEvaluateModal(quota, done = null) {
  try {
    let outcome = null;
    const result = await openFormModal({
      title: t('pages.skywriter.evaluateQuota'),
      formName: 'skywriter_quota_evaluate',
      values: { amount: 0 },
      submitLabel: t('pages.skywriter.evaluate'),
      onSubmit: async (payload) => { outcome = await dataSource.evaluateSkywriterQuota(quota.id, payload); return outcome; },
    });
    if (!result) return;
    const admitted = Boolean(outcome?.admitted);
    toast(t(admitted ? 'pages.skywriter.quotaAdmitted' : 'pages.skywriter.quotaDenied', {
      current: String(outcome?.currentUsage ?? 0), requested: String(outcome?.requested ?? 0), projected: String(outcome?.projected ?? 0), limit: String(outcome?.limit ?? quota.limitValue ?? 0),
    }), { type: admitted ? 'success' : 'warning', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.storageActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function renderStorage(shell) {
  const load = async () => {
    const [clusterRes, poolRes, volumeRes, snapshotRes, quotaRes] = await Promise.allSettled([
      dataSource.listSkywriterStorageClusters({}),
      dataSource.listSkywriterStoragePools({}),
      dataSource.listSkywriterVolumes({}),
      dataSource.listSkywriterSnapshots({}),
      dataSource.listSkywriterQuotas({}),
    ]);
    if (clusterRes.status === 'rejected') throw clusterRes.reason;
    const clusterData = clusterRes.value || {};
    const clusters = Array.isArray(clusterData.items) ? clusterData.items : [];
    const pools = poolRes.status === 'fulfilled' ? (poolRes.value?.items || []) : [];
    const volumes = volumeRes.status === 'fulfilled' ? (volumeRes.value?.items || []) : [];
    const snapshots = snapshotRes.status === 'fulfilled' ? (snapshotRes.value?.items || []) : [];
    const quotas = quotaRes.status === 'fulfilled' ? (quotaRes.value?.items || []) : [];
    const canManage = Boolean(clusterData.permissions?.canManageStorage || poolRes.value?.permissions?.canManageStorage || volumeRes.value?.permissions?.canManageStorage || quotaRes.value?.permissions?.canManageStorage);
    shell.setHeader({
      title: t('pages.skywriter.storage.title'),
      subtitle: t('pages.skywriter.storage.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-pool><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.createPool'))}</button><button type="button" class="btn btn-primary btn-sm" data-skywriter-create-volume><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.createVolume'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-storage-page>
      <section class="tt-card tt-table-card mb-3" data-skywriter-storage-clusters>
        ${renderCardHead({ titleHtml: `<i class="bi bi-hdd-stack me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.storageClusters.title'))} (${clusters.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.storageClusters.subtitle')), actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-add-storage-cluster><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.addStorageCluster'))}</button>` : '' })}
        <div class="tt-card-body">${clusters.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colSite'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.storageClusters.colBackend'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.storagePools.title'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${clusters.map((row) => storageClusterRowHtml(row, canManage)).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-hdd-stack', contentHtml: escapeHtml(t('pages.skywriter.storageClusters.empty')) })}</div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-storage-pools>
        ${renderCardHead({ titleHtml: `<i class="bi bi-hdd me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.storagePools.title'))} (${pools.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.storagePools.subtitle')), actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-pool-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.createPool'))}</button>` : '' })}
        <div class="tt-card-body">${pools.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.storagePools.colCluster'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.storagePools.colDeviceClass'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.storagePools.colReplication'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.storagePools.colCapacity'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${pools.map((row) => storagePoolRowHtml(row, canManage)).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-hdd', contentHtml: escapeHtml(t('pages.skywriter.storagePools.empty')) })}</div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-volumes>
        ${renderCardHead({ titleHtml: `<i class="bi bi-database me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.volumes.title'))} (${volumes.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.volumes.subtitle')), actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-volume-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.createVolume'))}</button>` : '' })}
        <div class="tt-card-body">${volumes.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.volumes.colPool'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.volumes.colSize'))}</th><th scope="col" class="text-end">IOPS</th><th scope="col">${escapeHtml(t('pages.skywriter.encrypted'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${volumes.map((row) => volumeRowHtml(row, canManage)).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-database', contentHtml: escapeHtml(t('pages.skywriter.volumes.empty')) })}</div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-snapshots>
        ${renderCardHead({ titleHtml: `<i class="bi bi-camera me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.snapshots.title'))} (${snapshots.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.snapshots.subtitle')), actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-snapshot><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.createSnapshot'))}</button>` : '' })}
        <div class="tt-card-body">${snapshots.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.snapshots.colVolume'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.volumes.colSize'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${snapshots.map((row) => snapshotRowHtml(row, canManage)).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-camera', contentHtml: escapeHtml(t('pages.skywriter.snapshots.empty')) })}</div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-quotas>
        ${renderCardHead({ titleHtml: `<i class="bi bi-speedometer2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.quotas.title'))} (${quotas.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.quotas.subtitle')), actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-add-quota><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.createQuota'))}</button>` : '' })}
        <div class="tt-card-body">${quotas.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.quotas.colResourceType'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.quotas.colLimit'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.quotas.colUsage'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.quotas.colRemaining'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${quotas.map((row) => quotaRowHtml(row, canManage)).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-speedometer2', contentHtml: escapeHtml(t('pages.skywriter.quotas.empty')) })}</div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.actionsEl.querySelector('[data-skywriter-create-pool]')?.addEventListener('click', () => openStoragePoolModal(null, reload));
    shell.contentEl.querySelector('[data-skywriter-create-pool-card]')?.addEventListener('click', () => openStoragePoolModal(null, reload));
    shell.actionsEl.querySelector('[data-skywriter-create-volume]')?.addEventListener('click', () => openVolumeModal(null, reload));
    shell.contentEl.querySelector('[data-skywriter-create-volume-card]')?.addEventListener('click', () => openVolumeModal(null, reload));
    shell.contentEl.querySelector('[data-skywriter-add-storage-cluster]')?.addEventListener('click', () => openStorageClusterModal(null, reload));
    shell.contentEl.querySelector('[data-skywriter-create-snapshot]')?.addEventListener('click', () => openSnapshotModal('', reload));
    shell.contentEl.querySelector('[data-skywriter-add-quota]')?.addEventListener('click', () => openQuotaModal(null, reload));
    shell.contentEl.querySelectorAll('[data-skywriter-edit-storage-cluster]').forEach((button) => {
      const row = clusters.find((item) => item.id === button.dataset.skywriterEditStorageCluster);
      if (row) button.addEventListener('click', () => openStorageClusterModal(row, reload));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-edit-storage-pool]').forEach((button) => {
      const row = pools.find((item) => item.id === button.dataset.skywriterEditStoragePool);
      if (row) button.addEventListener('click', () => openStoragePoolModal(row, reload));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-edit-volume]').forEach((button) => {
      const row = volumes.find((item) => item.id === button.dataset.skywriterEditVolume);
      if (row) button.addEventListener('click', () => openVolumeModal(row, reload));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-clone-volume]').forEach((button) => {
      const row = volumes.find((item) => item.id === button.dataset.skywriterCloneVolume);
      if (row) button.addEventListener('click', () => openCloneVolumeModal(row, reload));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-snapshot-volume]').forEach((button) => button.addEventListener('click', () => openSnapshotModal(button.dataset.skywriterSnapshotVolume, reload)));
    shell.contentEl.querySelectorAll('[data-skywriter-clone-snapshot]').forEach((button) => {
      const row = snapshots.find((item) => item.id === button.dataset.skywriterCloneSnapshot);
      if (row) button.addEventListener('click', () => openVolumeModal(null, reload, {
        sourceSnapshotId: row.id, name: row.name, storagePoolId: row.storagePoolId, siteId: row.siteId, sizeGiB: row.sizeGiB,
      }));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-edit-quota]').forEach((button) => {
      const row = quotas.find((item) => item.id === button.dataset.skywriterEditQuota);
      if (row) button.addEventListener('click', () => openQuotaModal(row, reload));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-evaluate-quota]').forEach((button) => {
      const row = quotas.find((item) => item.id === button.dataset.skywriterEvaluateQuota);
      if (row) button.addEventListener('click', () => openQuotaEvaluateModal(row, reload));
    });
    const bindDelete = (selector, attr, nameAttr, messageKey, titleKey, action, toastKey) => {
      shell.contentEl.querySelectorAll(selector).forEach((button) => {
        button.addEventListener('click', async () => {
          const id = button.dataset[attr];
          const name = button.dataset[nameAttr] || id;
          const ok = await confirmDialog({ title: t(titleKey), message: t(messageKey, { name }), confirmLabel: t('pages.skywriter.delete'), variant: 'danger' });
          if (!ok) return;
          button.disabled = true;
          try {
            await action(id);
            toast(t(toastKey), { type: 'success', title: t('pages.skywriter.title') });
            await reload();
          } catch (error) {
            button.disabled = false;
            toast(error?.message || t('pages.skywriter.storageActionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
          }
        });
      });
    };
    bindDelete('[data-skywriter-delete-storage-cluster]', 'skywriterDeleteStorageCluster', 'skywriterClusterName', 'pages.skywriter.deleteStorageClusterMessage', 'pages.skywriter.deleteStorageClusterTitle', (id) => dataSource.deleteSkywriterStorageCluster(id), 'pages.skywriter.storageClusterDeleted');
    bindDelete('[data-skywriter-delete-storage-pool]', 'skywriterDeleteStoragePool', 'skywriterPoolName', 'pages.skywriter.deleteStoragePoolMessage', 'pages.skywriter.deleteStoragePoolTitle', (id) => dataSource.deleteSkywriterStoragePool(id, {}), 'pages.skywriter.storagePoolDeleted');
    bindDelete('[data-skywriter-delete-volume]', 'skywriterDeleteVolume', 'skywriterVolumeName', 'pages.skywriter.deleteVolumeMessage', 'pages.skywriter.deleteVolumeTitle', (id) => dataSource.deleteSkywriterVolume(id, {}), 'pages.skywriter.volumeDeleted');
    bindDelete('[data-skywriter-delete-snapshot]', 'skywriterDeleteSnapshot', 'skywriterSnapshotName', 'pages.skywriter.deleteSnapshotMessage', 'pages.skywriter.deleteSnapshotTitle', (id) => dataSource.deleteSkywriterSnapshot(id, {}), 'pages.skywriter.snapshotDeleted');
    bindDelete('[data-skywriter-delete-quota]', 'skywriterDeleteQuota', 'skywriterQuotaName', 'pages.skywriter.deleteQuotaMessage', 'pages.skywriter.deleteQuotaTitle', (id) => dataSource.deleteSkywriterQuota(id), 'pages.skywriter.quotaDeleted');
  };
  const showLoadFailed = (error) => {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.storage.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.storage.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  }
}

function fabricProfileRowHtml(profile, canManage) {
  return `<tr data-skywriter-fabric-profile-row="${skywriterEscape(profile.id)}">
    <td><span class="fw-semibold">${skywriterEscape(profile.name)}</span>${profile.description ? `<div class="small text-body-secondary">${skywriterEscape(profile.description)}</div>` : ''}</td>
    <td>${skywriterEscape(profile.providerLabel || profile.provider || '-')}</td>
    <td>${skywriterStatusBadge(profile.status, profile.statusLabel || skywriterStateLabel(profile.status))}</td>
    <td class="text-end">${skywriterEscape(String(profile.networkCount ?? 0))}</td>
    <td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-fabric-profile="${skywriterEscape(profile.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-fabric-profile="${skywriterEscape(profile.id)}" data-skywriter-profile-name="${skywriterEscape(profile.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}</td>
  </tr>`;
}

function networkRowHtml(network, canManage) {
  return `<tr data-skywriter-network-row="${skywriterEscape(network.id)}">
    <td><span class="fw-semibold">${skywriterEscape(network.name)}</span>${network.description ? `<div class="small text-body-secondary">${skywriterEscape(network.description)}</div>` : ''}</td>
    <td>${skywriterEscape(network.siteName || network.siteId || '-')}</td>
    <td>${skywriterEscape(network.fabricProfileName || network.fabricProfileId || '-')}</td>
    <td class="text-end">${network.vlan === null || network.vlan === undefined ? '-' : skywriterEscape(String(network.vlan))}</td>
    <td class="text-end">${skywriterEscape(String(network.mtu ?? 1500))}</td>
    <td>${skywriterStatusBadge(network.status, network.statusLabel || skywriterStateLabel(network.status))}${Number(network.observedGeneration || 0) < Number(network.desiredGeneration || 0) ? ` ${badge(t('pages.skywriter.host.drift'), 'warning')}` : ''}<div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.networks.subnetCount', { count: String(network.subnetCount ?? 0) }))}</div></td>
    <td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-network="${skywriterEscape(network.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-network="${skywriterEscape(network.id)}" data-skywriter-network-name="${skywriterEscape(network.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}</td>
  </tr>`;
}

function subnetRowHtml(subnet, canManage) {
  const dns = Array.isArray(subnet.dnsServers) ? subnet.dnsServers.join(', ') : '';
  return `<tr data-skywriter-subnet-row="${skywriterEscape(subnet.id)}">
    <td><span class="fw-semibold">${skywriterEscape(subnet.name)}</span></td>
    <td>${skywriterEscape(subnet.networkName || subnet.networkId || '-')}${subnet.siteName ? `<div class="small text-body-secondary">${skywriterEscape(subnet.siteName)}</div>` : ''}</td>
    <td class="tt-mono">${skywriterEscape(subnet.cidr || '-')}</td>
    <td class="tt-mono">${skywriterEscape(subnet.gateway || '-')}</td>
    <td class="small">${skywriterEscape(dns || '-')}</td>
    <td>${subnet.dhcpEnabled ? badge(t('pages.skywriter.enabled'), 'success') : badge(t('pages.skywriter.disabled'), 'secondary')}</td>
    <td>${skywriterStatusBadge(subnet.status, subnet.statusLabel || skywriterStateLabel(subnet.status))}<div class="small text-body-secondary">${skywriterEscape(String(subnet.allocationCount ?? 0))} ${escapeHtml(t('pages.skywriter.networks.allocationsShort'))}</div></td>
    <td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-subnet="${skywriterEscape(subnet.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-subnet="${skywriterEscape(subnet.id)}" data-skywriter-subnet-name="${skywriterEscape(subnet.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}</td>
  </tr>`;
}

function ipAllocationRowHtml(allocation, canManage) {
  return `<tr data-skywriter-ip-allocation-row="${skywriterEscape(allocation.id)}">
    <td class="tt-mono fw-semibold">${skywriterEscape(allocation.address || '-')}</td>
    <td>${skywriterEscape(allocation.subnetName || allocation.subnetId || '-')}<div class="small text-body-secondary">${skywriterEscape(allocation.networkName || allocation.networkId || '')}</div></td>
    <td>${allocation.resourceType || allocation.resourceId ? skywriterResourceHtml(allocation) : '-'}</td>
    <td>${skywriterEscape(allocation.label || '-')}</td>
    <td>${skywriterStatusBadge(allocation.status, allocation.statusLabel || skywriterStateLabel(allocation.status))}</td>
    <td class="text-end text-nowrap">${canManage ? `${allocation.status !== 'released' ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-release-ip="${skywriterEscape(allocation.id)}">${escapeHtml(t('pages.skywriter.release'))}</button>` : `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-ip="${skywriterEscape(allocation.id)}" data-skywriter-ip-address="${skywriterEscape(allocation.address || allocation.id)}">${escapeHtml(t('pages.skywriter.delete'))}</button>`}` : ''}</td>
  </tr>`;
}

function networkAclRowHtml(acl, canManage) {
  const ports = acl.portMin !== null && acl.portMin !== undefined ? `${acl.portMin}${acl.portMax !== null && acl.portMax !== undefined ? '-' + acl.portMax : ''}` : '-';
  return `<tr data-skywriter-network-acl-row="${skywriterEscape(acl.id)}">
    <td><span class="fw-semibold">${skywriterEscape(acl.name)}</span>${acl.description ? `<div class="small text-body-secondary">${skywriterEscape(acl.description)}</div>` : ''}</td>
    <td>${skywriterEscape(acl.networkName || acl.networkId || '-')}</td>
    <td>${skywriterEscape(acl.directionLabel || acl.direction || '-')}</td>
    <td>${escapeHtml(String(acl.actionLabel || acl.action || '-'))}</td>
    <td>${skywriterEscape(acl.protocolLabel || acl.protocol || '-')}</td>
    <td class="tt-mono small">${skywriterEscape(acl.cidr || '-')} / ${skywriterEscape(ports)}</td>
    <td class="text-end">${skywriterEscape(String(acl.priority ?? 0))}</td>
    <td>${acl.enabled ? badge(t('pages.skywriter.enabled'), 'success') : badge(t('pages.skywriter.disabled'), 'secondary')}</td>
    <td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-network-acl="${skywriterEscape(acl.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-network-acl="${skywriterEscape(acl.id)}" data-skywriter-acl-name="${skywriterEscape(acl.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}</td>
  </tr>`;
}

async function openFabricProfileModal(profile = null, done = null) {
  try {
    const values = profile ? { name: profile.name || '', provider: profile.provider || 'ovn', status: profile.status || 'active', description: profile.description || '' } : {};
    const result = await openFormModal({
      title: profile ? t('pages.skywriter.editFabricProfile') : t('pages.skywriter.addFabricProfile'),
      formName: 'skywriter_fabric_profile', values,
      submitLabel: profile ? t('pages.skywriter.saveFabricProfile') : t('pages.skywriter.addFabricProfile'),
      onSubmit: async (payload) => (profile ? dataSource.updateSkywriterFabricProfile(profile.id, payload) : dataSource.createSkywriterFabricProfile(payload)),
    });
    if (!result) return;
    toast(t(profile ? 'pages.skywriter.fabricProfileUpdated' : 'pages.skywriter.fabricProfileCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.networkActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openNetworkModal(network = null, done = null) {
  try {
    const values = network ? { name: network.name || '', siteId: network.siteId || '', fabricProfileId: network.fabricProfileId || '', vlan: network.vlan ?? '', mtu: network.mtu ?? 1500, status: network.status || 'active', description: network.description || '' } : {};
    const result = await openFormModal({
      title: network ? t('pages.skywriter.editNetwork') : t('pages.skywriter.createNetwork'),
      formName: 'skywriter_network', values,
      submitLabel: network ? t('pages.skywriter.saveNetwork') : t('pages.skywriter.createNetwork'),
      onSubmit: async (payload) => (network ? dataSource.updateSkywriterNetwork(network.id, payload) : dataSource.createSkywriterNetwork(payload)),
    });
    if (!result) return;
    toast(t(network ? 'pages.skywriter.networkUpdated' : 'pages.skywriter.networkCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.networkActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openSubnetModal(subnet = null, done = null) {
  try {
    const values = subnet ? {
      name: subnet.name || '', networkId: subnet.networkId || '', cidr: subnet.cidr || '', gateway: subnet.gateway || '',
      dnsServers: Array.isArray(subnet.dnsServers) ? subnet.dnsServers.join('\n') : '',
      allocationStart: subnet.allocationStart || '', allocationEnd: subnet.allocationEnd || '',
      dhcpEnabled: subnet.dhcpEnabled !== false, status: subnet.status || 'active', description: subnet.description || '',
    } : {};
    const result = await openFormModal({
      title: subnet ? t('pages.skywriter.editSubnet') : t('pages.skywriter.createSubnet'),
      formName: 'skywriter_subnet', values,
      submitLabel: subnet ? t('pages.skywriter.saveSubnet') : t('pages.skywriter.createSubnet'),
      onSubmit: async (payload) => {
        const body = {
          ...payload,
          dnsServers: String(payload.dnsServers || '').split(/\r?\n/).map((line) => line.trim()).filter(Boolean),
          dhcpEnabled: Boolean(payload.dhcpEnabled),
        };
        return subnet ? dataSource.updateSkywriterSubnet(subnet.id, body) : dataSource.createSkywriterSubnet(body);
      },
    });
    if (!result) return;
    toast(t(subnet ? 'pages.skywriter.subnetUpdated' : 'pages.skywriter.subnetCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.networkActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openIpAllocationModal(done = null) {
  try {
    const result = await openFormModal({
      title: t('pages.skywriter.allocateIp'),
      formName: 'skywriter_ip_allocation', values: {},
      submitLabel: t('pages.skywriter.allocateIp'),
      onSubmit: async (payload) => dataSource.allocateSkywriterIp(payload),
    });
    if (!result) return;
    toast(t('pages.skywriter.ipAllocated', { address: String(result.address || '') }), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.networkActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openNetworkAclModal(acl = null, done = null) {
  try {
    const values = acl ? {
      name: acl.name || '', networkId: acl.networkId || '', direction: acl.direction || 'ingress', action: acl.action || 'allow',
      protocol: acl.protocol || 'any', cidr: acl.cidr || '', portMin: acl.portMin ?? '', portMax: acl.portMax ?? '',
      priority: acl.priority ?? 1000, securityGroup: acl.securityGroup || '', enabled: acl.enabled !== false, description: acl.description || '',
    } : {};
    const result = await openFormModal({
      title: acl ? t('pages.skywriter.editNetworkAcl') : t('pages.skywriter.createNetworkAcl'),
      formName: 'skywriter_network_acl', values,
      submitLabel: acl ? t('pages.skywriter.saveNetworkAcl') : t('pages.skywriter.createNetworkAcl'),
      onSubmit: async (payload) => (acl ? dataSource.updateSkywriterNetworkAcl(acl.id, { ...payload, enabled: Boolean(payload.enabled) }) : dataSource.createSkywriterNetworkAcl({ ...payload, enabled: Boolean(payload.enabled) })),
    });
    if (!result) return;
    toast(t(acl ? 'pages.skywriter.networkAclUpdated' : 'pages.skywriter.networkAclCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.networkActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function renderNetworks(shell) {
  const load = async () => {
    const [fabricRes, networkRes, subnetRes, allocationRes, aclRes] = await Promise.allSettled([
      dataSource.listSkywriterFabricProfiles({}),
      dataSource.listSkywriterNetworks({}),
      dataSource.listSkywriterSubnets({}),
      dataSource.listSkywriterIpAllocations({}),
      dataSource.listSkywriterNetworkAcls({}),
    ]);
    if (networkRes.status === 'rejected') throw networkRes.reason;
    const networkData = networkRes.value || {};
    const fabrics = fabricRes.status === 'fulfilled' ? (fabricRes.value?.items || []) : [];
    const networks = Array.isArray(networkData.items) ? networkData.items : [];
    const subnets = subnetRes.status === 'fulfilled' ? (subnetRes.value?.items || []) : [];
    const allocations = allocationRes.status === 'fulfilled' ? (allocationRes.value?.items || []) : [];
    const acls = aclRes.status === 'fulfilled' ? (aclRes.value?.items || []) : [];
    const canManage = Boolean(networkData.permissions?.canManageNetworks || subnetRes.value?.permissions?.canManageNetworks || fabricRes.value?.permissions?.canManageNetworks || allocationRes.value?.permissions?.canManageNetworks || aclRes.value?.permissions?.canManageNetworks);
    shell.setHeader({
      title: t('pages.skywriter.networks.title'),
      subtitle: t('pages.skywriter.networks.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-subnet><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.createSubnet'))}</button><button type="button" class="btn btn-primary btn-sm" data-skywriter-create-network><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.createNetwork'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-networks-page>
      <section class="tt-card tt-table-card mb-3" data-skywriter-fabric-profiles>
        ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-2 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.fabricProfiles.title'))} (${fabrics.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.fabricProfiles.subtitle')), actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-add-fabric-profile><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.addFabricProfile'))}</button>` : '' })}
        <div class="tt-card-body">${fabrics.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.fabricProfiles.colProvider'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.networks.title'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${fabrics.map((row) => fabricProfileRowHtml(row, canManage)).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-diagram-2', contentHtml: escapeHtml(t('pages.skywriter.fabricProfiles.empty')) })}</div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-networks>
        ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.networks.title'))} (${networks.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.networks.subtitle')), actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-network-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.createNetwork'))}</button>` : '' })}
        <div class="tt-card-body">${networks.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colSite'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.networks.colFabric'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.networks.colVlan'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.networks.colMtu'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${networks.map((row) => networkRowHtml(row, canManage)).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-diagram-3', contentHtml: escapeHtml(t('pages.skywriter.networks.empty')) })}</div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-subnets>
        ${renderCardHead({ titleHtml: `<i class="bi bi-hdd-network me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.subnets.title'))} (${subnets.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.subnets.subtitle')), actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-subnet-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.createSubnet'))}</button>` : '' })}
        <div class="tt-card-body">${subnets.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.subnets.colNetwork'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.subnets.colCidr'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.subnets.colGateway'))}</th><th scope="col">DNS</th><th scope="col">DHCP</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${subnets.map((row) => subnetRowHtml(row, canManage)).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-hdd-network', contentHtml: escapeHtml(t('pages.skywriter.subnets.empty')) })}</div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-ip-allocations>
        ${renderCardHead({ titleHtml: `<i class="bi bi-ethernet me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.ipAllocations.title'))} (${allocations.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.ipAllocations.subtitle')), actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-allocate-ip><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.allocateIp'))}</button>` : '' })}
        <div class="tt-card-body">${allocations.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">IP</th><th scope="col">${escapeHtml(t('pages.skywriter.subnets.title'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colResource'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.ipAllocations.colLabel'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${allocations.map((row) => ipAllocationRowHtml(row, canManage)).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-ethernet', contentHtml: escapeHtml(t('pages.skywriter.ipAllocations.empty')) })}</div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-network-acls>
        ${renderCardHead({ titleHtml: `<i class="bi bi-shield-lock me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.networkAcls.title'))} (${acls.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.networkAcls.subtitle')), actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-network-acl><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.createNetworkAcl'))}</button>` : '' })}
        <div class="tt-card-body">${acls.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.networkAcls.colNetwork'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.networkAcls.colDirection'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.networkAcls.colAction'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.networkAcls.colProtocol'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.networkAcls.colCidrPorts'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.networkAcls.colPriority'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${acls.map((row) => networkAclRowHtml(row, canManage)).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-shield-lock', contentHtml: escapeHtml(t('pages.skywriter.networkAcls.empty')) })}</div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.actionsEl.querySelector('[data-skywriter-create-network]')?.addEventListener('click', () => openNetworkModal(null, reload));
    shell.contentEl.querySelector('[data-skywriter-create-network-card]')?.addEventListener('click', () => openNetworkModal(null, reload));
    shell.actionsEl.querySelector('[data-skywriter-create-subnet]')?.addEventListener('click', () => openSubnetModal(null, reload));
    shell.contentEl.querySelector('[data-skywriter-create-subnet-card]')?.addEventListener('click', () => openSubnetModal(null, reload));
    shell.contentEl.querySelector('[data-skywriter-add-fabric-profile]')?.addEventListener('click', () => openFabricProfileModal(null, reload));
    shell.contentEl.querySelector('[data-skywriter-allocate-ip]')?.addEventListener('click', () => openIpAllocationModal(reload));
    shell.contentEl.querySelector('[data-skywriter-create-network-acl]')?.addEventListener('click', () => openNetworkAclModal(null, reload));
    shell.contentEl.querySelectorAll('[data-skywriter-edit-fabric-profile]').forEach((button) => {
      const row = fabrics.find((item) => item.id === button.dataset.skywriterEditFabricProfile);
      if (row) button.addEventListener('click', () => openFabricProfileModal(row, reload));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-edit-network]').forEach((button) => {
      const row = networks.find((item) => item.id === button.dataset.skywriterEditNetwork);
      if (row) button.addEventListener('click', () => openNetworkModal(row, reload));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-edit-subnet]').forEach((button) => {
      const row = subnets.find((item) => item.id === button.dataset.skywriterEditSubnet);
      if (row) button.addEventListener('click', () => openSubnetModal(row, reload));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-edit-network-acl]').forEach((button) => {
      const row = acls.find((item) => item.id === button.dataset.skywriterEditNetworkAcl);
      if (row) button.addEventListener('click', () => openNetworkAclModal(row, reload));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-release-ip]').forEach((button) => {
      button.addEventListener('click', async () => {
        button.disabled = true;
        try {
          await dataSource.releaseSkywriterIp(button.dataset.skywriterReleaseIp, {});
          toast(t('pages.skywriter.ipReleased'), { type: 'success', title: t('pages.skywriter.title') });
          await reload();
        } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.networkActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
      });
    });
    const bindDelete = (selector, attr, nameAttr, messageKey, titleKey, action, toastKey) => {
      shell.contentEl.querySelectorAll(selector).forEach((button) => {
        button.addEventListener('click', async () => {
          const id = button.dataset[attr];
          const name = button.dataset[nameAttr] || id;
          const ok = await confirmDialog({ title: t(titleKey), message: t(messageKey, { name }), confirmLabel: t('pages.skywriter.delete'), variant: 'danger' });
          if (!ok) return;
          button.disabled = true;
          try {
            await action(id);
            toast(t(toastKey), { type: 'success', title: t('pages.skywriter.title') });
            await reload();
          } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.networkActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
        });
      });
    };
    bindDelete('[data-skywriter-delete-fabric-profile]', 'skywriterDeleteFabricProfile', 'skywriterProfileName', 'pages.skywriter.deleteFabricProfileMessage', 'pages.skywriter.deleteFabricProfileTitle', (id) => dataSource.deleteSkywriterFabricProfile(id), 'pages.skywriter.fabricProfileDeleted');
    bindDelete('[data-skywriter-delete-network]', 'skywriterDeleteNetwork', 'skywriterNetworkName', 'pages.skywriter.deleteNetworkMessage', 'pages.skywriter.deleteNetworkTitle', (id) => dataSource.deleteSkywriterNetwork(id, {}), 'pages.skywriter.networkDeleted');
    bindDelete('[data-skywriter-delete-subnet]', 'skywriterDeleteSubnet', 'skywriterSubnetName', 'pages.skywriter.deleteSubnetMessage', 'pages.skywriter.deleteSubnetTitle', (id) => dataSource.deleteSkywriterSubnet(id, {}), 'pages.skywriter.subnetDeleted');
    bindDelete('[data-skywriter-delete-network-acl]', 'skywriterDeleteNetworkAcl', 'skywriterAclName', 'pages.skywriter.deleteNetworkAclMessage', 'pages.skywriter.deleteNetworkAclTitle', (id) => dataSource.deleteSkywriterNetworkAcl(id), 'pages.skywriter.networkAclDeleted');
    bindDelete('[data-skywriter-delete-ip]', 'skywriterDeleteIp', 'skywriterIpAddress', 'pages.skywriter.deleteIpMessage', 'pages.skywriter.deleteIpTitle', (id) => dataSource.deleteSkywriterIpAllocation(id, {}), 'pages.skywriter.ipDeleted');
  };
  const showLoadFailed = (error) => {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.networks.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.networks.loadFailed'));
    enhanceSkywriterTables(shell.contentEl);
  }
}


function vmRowHtml(vm, canManage, canUseConsole) {
  const state = String(vm.state || '');
  const canStart = canManage && ['defined', 'stopped'].includes(state);
  const canStop = canManage && state === 'running';
  const canRestart = canManage && ['running', 'stopped'].includes(state);
  const canDelete = canManage && !['deleting', 'deleted'].includes(state);
  const canSnapshot = canManage && ['defined', 'running', 'stopped'].includes(state);
  const canClone = canManage && !['deleting', 'deleted'].includes(state);
  const canEdit = canManage && !['running', 'deleting', 'deleted'].includes(state);
  const canConsole = (canUseConsole || vm.canOpenConsole) && vm.observedState === 'running';
  const canMigrate = canManage && !['deleting', 'deleted'].includes(state) && vm.migrationState !== 'migrating';
  const canManageCmdb = vm.permissions?.canManageCmdb !== undefined ? Boolean(vm.permissions.canManageCmdb) : canManage;
  const cmdbLink = vm.cmdbLink && typeof vm.cmdbLink === 'object' ? vm.cmdbLink : null;
  const cmdbSummary = cmdbLink
    ? `<div class="d-flex flex-column gap-1">${skywriterStatusBadge(cmdbLink.status || 'linked', cmdbLink.statusLabel || skywriterStateLabel(cmdbLink.status || 'linked'))}<div class="small">${skywriterEscape(cmdbLink.ciNumber || cmdbLink.ciId || '-')}</div>${cmdbLink.ciName ? `<div class="small text-body-secondary">${skywriterEscape(cmdbLink.ciName)}</div>` : ''}</div>`
    : `<span class="small text-body-secondary">${escapeHtml(t('pages.skywriter.cmdb.notLinked'))}</span>`;
  const cmdbAction = canManageCmdb ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-vm-cmdb="${skywriterEscape(vm.id)}">${escapeHtml(t('pages.skywriter.cmdb.manage'))}</button>` : '';
  return `<tr data-skywriter-vm-row="${skywriterEscape(vm.id)}">
    <td><span class="fw-semibold">${skywriterEscape(vm.name)}</span><div class="small text-body-secondary">${skywriterEscape(vm.vmPoolName || vm.templateName || vm.description || '-')}</div>${vm.guestImageName || vm.guestImageId || (vm.cloudInit && vm.cloudInit.instanceId) ? `<div class="small text-body-secondary" data-skywriter-vm-guest-image>${skywriterEscape(t('pages.skywriter.vms.guestImage', { image: vm.guestImageName || vm.guestImageId || '-', instance: (vm.cloudInit && vm.cloudInit.instanceId) || '-' }))}</div>` : ''}${vm.hostName || vm.observedHostName || (vm.migrationState && vm.migrationState !== 'idle') ? `<div class="small text-body-secondary" data-skywriter-vm-placement>${escapeHtml(t('pages.skywriter.vms.placement', { host: vm.hostName || vm.observedHostName || '-' }))}${vm.migrationState && vm.migrationState !== 'idle' ? ` · ${skywriterStatusBadge(vm.migrationState, vm.migrationStateLabel || skywriterStateLabel(vm.migrationState))}` : ''}</div>` : ''}</td>
    <td>${skywriterEscape(vm.siteName || vm.siteId || '-')}</td>
    <td class="small">${skywriterEscape(String(vm.cpuCores ?? 0))} vCPU / ${skywriterEscape(String(vm.memoryGiB ?? 0))} GiB<div class="text-body-secondary">${escapeHtml(t('pages.skywriter.vms.diskSummary', { count: String((vm.disks || []).length), gib: String((vm.disks || []).reduce((sum, d) => sum + Number(d.sizeGiB || 0), 0)) }))}</div></td>
    <td>${skywriterStatusBadge(vm.state, vm.stateLabel || skywriterStateLabel(vm.state))}${Number(vm.desiredGeneration || 0) ? `<div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.host.desiredGenerationShort', { value: String(vm.desiredGeneration) }))}</div>` : ''}</td>
    <td>${skywriterStatusBadge(vm.observedState, vm.observedStateLabel || skywriterStateLabel(vm.observedState))}${vm.hasDrift ? ` ${badge(t('pages.skywriter.host.drift'), 'warning')}` : ''}</td>
    <td data-skywriter-vm-cmdb-cell>${cmdbSummary}${cmdbAction ? `<div class="mt-1">${cmdbAction}</div>` : ''}</td>
    <td class="text-end text-nowrap">
      ${canStart ? `<button type="button" class="btn btn-outline-success btn-sm" data-skywriter-vm-start="${skywriterEscape(vm.id)}">${escapeHtml(t('pages.skywriter.start'))}</button>` : ''}
      ${canStop ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-vm-stop="${skywriterEscape(vm.id)}">${escapeHtml(t('pages.skywriter.stop'))}</button>` : ''}
      ${canRestart ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-vm-restart="${skywriterEscape(vm.id)}">${escapeHtml(t('pages.skywriter.restart'))}</button>` : ''}
      ${canMigrate ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-vm-migrate="${skywriterEscape(vm.id)}">${escapeHtml(t('pages.skywriter.migrateVm'))}</button>` : ''}
      ${canMigrate ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-vm-evacuate="${skywriterEscape(vm.id)}">${escapeHtml(t('pages.skywriter.evacuateVm'))}</button>` : ''}
      ${canConsole ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-vm-console="${skywriterEscape(vm.id)}"><i class="bi bi-display me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.openConsole'))}</button>` : ''}
      ${canSnapshot ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-vm-snapshot="${skywriterEscape(vm.id)}">${escapeHtml(t('pages.skywriter.createSnapshot'))}</button>` : ''}
      ${canClone ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-vm-clone="${skywriterEscape(vm.id)}">${escapeHtml(t('pages.skywriter.clone'))}</button>` : ''}
      ${canClone ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-vm-template="${skywriterEscape(vm.id)}">${escapeHtml(t('pages.skywriter.createTemplate'))}</button>` : ''}
      ${canEdit ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-vm="${skywriterEscape(vm.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button>` : ''}
      ${canDelete ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-vm="${skywriterEscape(vm.id)}" data-skywriter-vm-name="${skywriterEscape(vm.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
    </td>
  </tr>`;
}

function normalizeVmPayload(payload) {
  const body = { ...payload };
  if (Array.isArray(body.bootOrder)) body.bootOrder = body.bootOrder.map((row) => (row && typeof row === 'object' ? row.device : row)).filter(Boolean);
  if (Array.isArray(body.disks)) body.disks = body.disks.filter((row) => row && typeof row === 'object');
  if (Array.isArray(body.nics)) body.nics = body.nics.filter((row) => row && typeof row === 'object');
  body.numaEnabled = Boolean(body.numaEnabled);
  body.tpmEnabled = Boolean(body.tpmEnabled);
  const rawKeys = body.sshAuthorizedKeys;
  body.sshAuthorizedKeys = Array.isArray(rawKeys) ? rawKeys : String(rawKeys || '').split(/\r?\n/).map((line) => line.trim()).filter(Boolean);
  if (body.networkConfig !== undefined) body.networkConfig = String(body.networkConfig || '').trim();
  if (body.consolePassword !== undefined) {
    const value = String(body.consolePassword || '');
    if (value === '') delete body.consolePassword; else body.consolePassword = value;
  }
  if (body.hostname !== undefined) body.hostname = String(body.hostname || '').trim();
  if (body.guestImageId !== undefined) body.guestImageId = String(body.guestImageId || '').trim();
  if (body.provisioningMode !== undefined) body.provisioningMode = String(body.provisioningMode || '').trim() || 'cloud_init';
  if (body.enableSerialConsole !== undefined) body.enableSerialConsole = Boolean(body.enableSerialConsole);
  return body;
}

function vmFormValues(vm) {
  const ci = vm.cloudInit && typeof vm.cloudInit === 'object' ? vm.cloudInit : {};
  const network = ci.networkConfig;
  const networkText = typeof network === 'string' ? network : (network && typeof network === 'object' ? JSON.stringify(network, null, 2) : '');
  return {
    name: vm.name || '', description: vm.description || '', siteId: vm.siteId || '', clusterId: vm.clusterId || '',
    hostId: vm.hostId || '', vmPoolId: vm.vmPoolId || '', cpuCores: vm.cpuCores ?? 2, memoryGiB: vm.memoryGiB ?? 4,
    firmware: vm.firmware || 'uefi', numaEnabled: Boolean(vm.numaEnabled), tpmEnabled: Boolean(vm.tpmEnabled),
    bootOrder: (Array.isArray(vm.bootOrder) ? vm.bootOrder : []).map((device) => ({ device })),
    disks: Array.isArray(vm.disks) ? vm.disks.map((disk) => ({ sizeGiB: disk.sizeGiB ?? '', storagePoolId: disk.storagePoolId || '', bus: disk.bus || 'virtio' })) : [],
    nics: Array.isArray(vm.nics) ? vm.nics.map((nic) => ({ networkId: nic.networkId || '', subnetId: nic.subnetId || '', model: nic.model || 'virtio' })) : [],
    guestImageId: vm.guestImageId || '', provisioningMode: ci.provisioningMode || 'cloud_init',
    hostname: ci.hostname || '', sshAuthorizedKeys: Array.isArray(ci.sshAuthorizedKeys) ? ci.sshAuthorizedKeys.join('\n') : '',
    consolePassword: '', networkConfig: networkText, enableSerialConsole: ci.enableSerialConsole !== false,
  };
}

async function ensureGuestImageOptions() {
  try {
    const result = await dataSource.listSkywriterGuestImages({ status: 'active' });
    const items = Array.isArray(result?.items) ? result.items : [];
    store.state.meta.skywriterGuestImages = items.map((row) => ({
      id: row.id,
      name: `${row.name || row.id} · ${row.distro || ''} ${row.version || ''} · ${row.format || ''}`.trim(),
    }));
  } catch (error) {
    if (!Array.isArray(store.state.meta.skywriterGuestImages)) store.state.meta.skywriterGuestImages = [];
  }
}

async function openVmModal(vm = null, done = null) {
  try {
    await ensureGuestImageOptions();
    const result = await openFormModal({
      title: vm ? t('pages.skywriter.editVm') : t('pages.skywriter.createVm'),
      formName: 'skywriter_vm', values: vm ? vmFormValues(vm) : {},
      submitLabel: vm ? t('pages.skywriter.saveVm') : t('pages.skywriter.createVm'),
      onSubmit: async (payload) => {
        const body = normalizeVmPayload(payload);
        return vm ? dataSource.updateSkywriterVm(vm.id, body) : dataSource.createSkywriterVm(body);
      },
    });
    if (!result) return;
    toast(t(vm ? 'pages.skywriter.vmUpdated' : 'pages.skywriter.vmCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openVmSnapshotModal(vm, done = null) {
  try {
    const result = await openFormModal({
      title: t('pages.skywriter.createSnapshot'), formName: 'skywriter_vm_snapshot', values: { name: `${vm.name} snapshot` },
      submitLabel: t('pages.skywriter.createSnapshot'), onSubmit: async (payload) => dataSource.snapshotSkywriterVm(vm.id, payload),
    });
    if (!result) return;
    toast(t('pages.skywriter.vmSnapshotRequested'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openVmCloneModal(vm, done = null) {
  try {
    const result = await openFormModal({
      title: t('pages.skywriter.cloneVm'), formName: 'skywriter_vm_clone', values: { name: `${vm.name} clone`, vmPoolId: vm.vmPoolId || '', description: vm.description || '' },
      submitLabel: t('pages.skywriter.cloneVm'), onSubmit: async (payload) => dataSource.cloneSkywriterVm(vm.id, payload),
    });
    if (!result) return;
    toast(t('pages.skywriter.vmCloned'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openVmTemplateModal(vm, done = null) {
  try {
    const result = await openFormModal({
      title: t('pages.skywriter.createTemplate'), formName: 'skywriter_template_from_vm', values: { name: `${vm.name} template`, description: vm.description || '' },
      submitLabel: t('pages.skywriter.createTemplate'), onSubmit: async (payload) => dataSource.convertSkywriterVmToTemplate(vm.id, payload),
    });
    if (!result) return;
    toast(t('pages.skywriter.templateCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openConsoleModal(vm) {
  try {
    const result = await dataSource.requestSkywriterConsole(vm.id, { protocol: 'vnc' });
    const session = result?.session || {};
    const gateway = result?.gateway || {};
    const token = String(result?.token || '');
    openModal({
      title: t('pages.skywriter.console.title', { name: vm.name || vm.id }),
      size: 'modal-lg',
      bodyHtml: `<div data-skywriter-console-modal="${skywriterEscape(session.id || '')}">
        <p class="small text-body-secondary">${escapeHtml(t('pages.skywriter.console.tokenNotice'))}</p>
        <dl class="row small mb-0">
          <dt class="col-4">${escapeHtml(t('pages.skywriter.console.session'))}</dt><dd class="col-8 tt-mono">${skywriterEscape(session.id || '-')}</dd>
          <dt class="col-4">${escapeHtml(t('pages.skywriter.console.protocol'))}</dt><dd class="col-8">${skywriterEscape(session.protocol || 'vnc')}</dd>
          <dt class="col-4">${escapeHtml(t('pages.skywriter.console.gateway'))}</dt><dd class="col-8 text-break">${skywriterEscape(gateway.url || session.gatewayUrl || '-')}</dd>
          <dt class="col-4">${escapeHtml(t('pages.skywriter.console.expires'))}</dt><dd class="col-8">${skywriterEscape(skywriterDate(session.expiresAt || gateway.expiresAt))}</dd>
          <dt class="col-4">${escapeHtml(t('pages.skywriter.console.token'))}</dt><dd class="col-8"><code class="text-break" data-skywriter-console-token>${skywriterEscape(token)}</code></dd>
        </dl>
      </div>`,
      footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('pages.skywriter.console.close'))}</button>`,
    }).show();
  } catch (error) { toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openVmPoolModal(pool = null, done = null) {
  try {
    const values = pool ? { name: pool.name || '', siteId: pool.siteId || '', maxVms: pool.maxVms ?? 0, vcpuLimit: pool.vcpuLimit ?? 0, memoryGiBLimit: pool.memoryGiBLimit ?? 0, status: pool.status || 'active', description: pool.description || '' } : {};
    const result = await openFormModal({ title: pool ? t('pages.skywriter.editVmPool') : t('pages.skywriter.addVmPool'), formName: 'skywriter_vm_pool', values, submitLabel: pool ? t('pages.skywriter.saveVmPool') : t('pages.skywriter.addVmPool'), onSubmit: async (payload) => (pool ? dataSource.updateSkywriterVmPool(pool.id, payload) : dataSource.createSkywriterVmPool(payload)) });
    if (!result) return;
    toast(t(pool ? 'pages.skywriter.vmPoolUpdated' : 'pages.skywriter.vmPoolCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openTemplateModal(template = null, done = null) {
  try {
    await ensureGuestImageOptions();
    const values = template ? { ...vmFormValues({ ...(template.config || {}), name: template.name, description: template.description, siteId: template.siteId, guestImageId: template.guestImageId || (template.config || {}).guestImageId || '', cloudInit: (template.config || {}).cloudInit || template.cloudInit || {} }) } : {};
    const result = await openFormModal({ title: template ? t('pages.skywriter.editTemplate') : t('pages.skywriter.addTemplate'), formName: 'skywriter_template', values, submitLabel: template ? t('pages.skywriter.saveTemplate') : t('pages.skywriter.addTemplate'), onSubmit: async (payload) => { const body = normalizeVmPayload(payload); return template ? dataSource.updateSkywriterTemplate(template.id, body) : dataSource.createSkywriterTemplate(body); } });
    if (!result) return;
    toast(t(template ? 'pages.skywriter.templateUpdated' : 'pages.skywriter.templateCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openTemplateCloneModal(template, done = null) {
  try {
    const result = await openFormModal({ title: t('pages.skywriter.cloneTemplate'), formName: 'skywriter_template_clone', values: { name: `${template.name} vm` }, submitLabel: t('pages.skywriter.cloneTemplate'), onSubmit: async (payload) => dataSource.cloneSkywriterVmFromTemplate(template.id, payload) });
    if (!result) return;
    toast(t('pages.skywriter.vmCloned'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openIsoModal(iso = null, done = null) {
  try {
    const values = iso ? { name: iso.name || '', version: iso.version || '', sourceUrl: iso.sourceUrl || '', checksum: iso.checksum || '', sizeGiB: iso.sizeGiB ?? 0, active: iso.active !== false, description: iso.description || '' } : {};
    const result = await openFormModal({ title: iso ? t('pages.skywriter.editIso') : t('pages.skywriter.addIso'), formName: 'skywriter_iso', values, submitLabel: iso ? t('pages.skywriter.saveIso') : t('pages.skywriter.addIso'), onSubmit: async (payload) => (iso ? dataSource.updateSkywriterIso(iso.id, payload) : dataSource.createSkywriterIso(payload)) });
    if (!result) return;
    toast(t(iso ? 'pages.skywriter.isoUpdated' : 'pages.skywriter.isoCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function openVmSpecModal(spec = null, done = null) {
  try {
    const values = spec ? vmFormValues({ ...(spec.config || {}), name: spec.name, description: spec.description, siteId: spec.siteId, clusterId: spec.clusterId, hostId: spec.hostId, cpuCores: spec.cpuCores, memoryGiB: spec.memoryGiB, numaEnabled: spec.numaEnabled, firmware: spec.firmware, tpmEnabled: spec.tpmEnabled, bootOrder: spec.bootOrder, disks: spec.disks, nics: spec.nics }) : {};
    const result = await openFormModal({ title: spec ? t('pages.skywriter.editVmSpec') : t('pages.skywriter.addVmSpec'), formName: 'skywriter_vm_spec', values, submitLabel: spec ? t('pages.skywriter.saveVmSpec') : t('pages.skywriter.addVmSpec'), onSubmit: async (payload) => { const body = normalizeVmPayload(payload); return spec ? dataSource.updateSkywriterVmSpec(spec.id, body) : dataSource.createSkywriterVmSpec(body); } });
    if (!result) return;
    toast(t(spec ? 'pages.skywriter.vmSpecUpdated' : 'pages.skywriter.vmSpecCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) { toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
}

async function renderVirtualMachines(shell) {
  const load = async () => {
    const [vmRes, poolRes, templateRes, isoRes, specRes, consoleRes] = await Promise.allSettled([
      dataSource.listSkywriterVms({}), dataSource.listSkywriterVmPools({}), dataSource.listSkywriterTemplates({}),
      dataSource.listSkywriterIsos({}), dataSource.listSkywriterVmSpecs({}), dataSource.listSkywriterConsoleSessions({}),
    ]);
    if (vmRes.status === 'rejected') throw vmRes.reason;
    const vmData = vmRes.value || {};
    const vms = Array.isArray(vmData.items) ? vmData.items : [];
    const pools = poolRes.status === 'fulfilled' ? (poolRes.value?.items || []) : [];
    const templates = templateRes.status === 'fulfilled' ? (templateRes.value?.items || []) : [];
    const isos = isoRes.status === 'fulfilled' ? (isoRes.value?.items || []) : [];
    const specs = specRes.status === 'fulfilled' ? (specRes.value?.items || []) : [];
    const sessions = consoleRes.status === 'fulfilled' ? (consoleRes.value?.items || []) : [];
    const canManage = Boolean(vmData.permissions?.canManageVms);
    const canUseConsole = Boolean(vmData.permissions?.canUseConsole);
    shell.setHeader({
      title: t('pages.skywriter.virtualMachines.title'), subtitle: t('pages.skywriter.virtualMachines.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${canManage ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-create-vm><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.createVm'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-vms-page>
      <section class="tt-card tt-table-card mb-3" data-skywriter-vms>
        ${renderCardHead({ titleHtml: `<i class="bi bi-pc-display me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.virtualMachines.title'))} (${vms.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.virtualMachines.subtitle')), actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-vm-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.createVm'))}</button>` : '' })}
        <div class="tt-card-body">${vms.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colSite'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.vms.colSpec'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.hosts.desiredState'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.hosts.observedState'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.cmdb.column'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${vms.map((vm) => vmRowHtml(vm, canManage, canUseConsole)).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-pc-display', contentHtml: escapeHtml(t('pages.skywriter.virtualMachines.empty')) })}</div>
      </section>
      <div class="row g-3 mb-3">
        <div class="col-lg-6"><section class="tt-card tt-table-card h-100" data-skywriter-vm-pools>${renderCardHead({ titleHtml: `<i class="bi bi-boxes me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.vmPools.title'))} (${pools.length})`, actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-add-vm-pool>${escapeHtml(t('pages.skywriter.addVmPool'))}</button>` : '' })}<div class="tt-card-body">${pools.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${pools.map((pool) => `<tr data-skywriter-vm-pool-row="${skywriterEscape(pool.id)}"><td><span class="fw-semibold">${skywriterEscape(pool.name)}</span><div class="small text-body-secondary">${skywriterEscape(pool.siteName || t('pages.skywriter.hosts.allSites'))} · ${escapeHtml(t('pages.skywriter.vmPools.vmCount', { count: String(pool.vmCount ?? 0) }))}</div></td><td>${skywriterStatusBadge(pool.status, pool.statusLabel || skywriterStateLabel(pool.status))}</td><td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-vm-pool="${skywriterEscape(pool.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-vm-pool="${skywriterEscape(pool.id)}" data-skywriter-pool-name="${skywriterEscape(pool.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}</td></tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-boxes', contentHtml: escapeHtml(t('pages.skywriter.vmPools.empty')) })}</div></section></div>
        <div class="col-lg-6"><section class="tt-card tt-table-card h-100" data-skywriter-vm-specs>${renderCardHead({ titleHtml: `<i class="bi bi-file-earmark-slides me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.vmSpecs.title'))} (${specs.length})`, actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-add-vm-spec>${escapeHtml(t('pages.skywriter.addVmSpec'))}</button>` : '' })}<div class="tt-card-body">${specs.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${specs.map((spec) => `<tr data-skywriter-vm-spec-row="${skywriterEscape(spec.id)}"><td><span class="fw-semibold">${skywriterEscape(spec.name)}</span><div class="small text-body-secondary">${skywriterEscape(String(spec.cpuCores ?? 0))} vCPU / ${skywriterEscape(String(spec.memoryGiB ?? 0))} GiB</div></td><td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-vm-spec="${skywriterEscape(spec.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-vm-spec="${skywriterEscape(spec.id)}" data-skywriter-spec-name="${skywriterEscape(spec.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}</td></tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-file-earmark-slides', contentHtml: escapeHtml(t('pages.skywriter.vmSpecs.empty')) })}</div></section></div>
      </div>
      <div class="row g-3 mb-3">
        <div class="col-lg-6"><section class="tt-card tt-table-card h-100" data-skywriter-templates>${renderCardHead({ titleHtml: `<i class="bi bi-collection me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.templates.title'))} (${templates.length})`, actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-add-template>${escapeHtml(t('pages.skywriter.addTemplate'))}</button>` : '' })}<div class="tt-card-body">${templates.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${templates.map((template) => `<tr data-skywriter-template-row="${skywriterEscape(template.id)}"><td><span class="fw-semibold">${skywriterEscape(template.name)}</span></td><td>${skywriterStatusBadge(template.status, template.statusLabel || skywriterStateLabel(template.status))}</td><td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-clone-template="${skywriterEscape(template.id)}">${escapeHtml(t('pages.skywriter.cloneTemplate'))}</button> <button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-template="${skywriterEscape(template.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-template="${skywriterEscape(template.id)}" data-skywriter-template-name="${skywriterEscape(template.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}</td></tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-collection', contentHtml: escapeHtml(t('pages.skywriter.templates.empty')) })}</div></section></div>
        <div class="col-lg-6"><section class="tt-card tt-table-card h-100" data-skywriter-isos>${renderCardHead({ titleHtml: `<i class="bi bi-disc me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.isos.title'))} (${isos.length})`, actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-add-iso>${escapeHtml(t('pages.skywriter.addIso'))}</button>` : '' })}<div class="tt-card-body">${isos.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${isos.map((iso) => `<tr data-skywriter-iso-row="${skywriterEscape(iso.id)}"><td><span class="fw-semibold">${skywriterEscape(iso.name)}</span><div class="small text-body-secondary">${skywriterEscape(iso.version || '-')}</div></td><td>${iso.active ? badge(t('pages.skywriter.enabled'), 'success') : badge(t('pages.skywriter.disabled'), 'secondary')}</td><td class="text-end text-nowrap">${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-iso="${skywriterEscape(iso.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-iso="${skywriterEscape(iso.id)}" data-skywriter-iso-name="${skywriterEscape(iso.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}</td></tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-disc', contentHtml: escapeHtml(t('pages.skywriter.isos.empty')) })}</div></section></div>
      </div>
      <section class="tt-card tt-table-card mb-3" data-skywriter-console-sessions>
        ${renderCardHead({ titleHtml: `<i class="bi bi-display me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.console.title'))} (${sessions.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.console.subtitle')) })}
        <div class="tt-card-body">${sessions.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.console.session'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.virtualMachines.title'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.console.protocol'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.console.expires'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${sessions.map((session) => `<tr data-skywriter-console-session-row="${skywriterEscape(session.id)}"><td class="tt-mono">${skywriterEscape(session.id)}</td><td>${skywriterEscape(session.vmName || session.vmId || '-')}</td><td>${skywriterEscape(session.protocol)}</td><td>${skywriterStatusBadge(session.status, session.statusLabel || skywriterStateLabel(session.status))}</td><td class="small">${skywriterEscape(skywriterDate(session.expiresAt))}</td><td class="text-end">${canUseConsole && session.status !== 'ended' ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-end-console="${skywriterEscape(session.id)}">${escapeHtml(t('pages.skywriter.console.end'))}</button>` : ''}</td></tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-display', contentHtml: escapeHtml(t('pages.skywriter.console.empty')) })}</div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.actionsEl.querySelector('[data-skywriter-create-vm]')?.addEventListener('click', () => openVmModal(null, reload));
    shell.contentEl.querySelector('[data-skywriter-create-vm-card]')?.addEventListener('click', () => openVmModal(null, reload));
    shell.contentEl.querySelectorAll('[data-skywriter-edit-vm]').forEach((button) => { const vm = vms.find((row) => row.id === button.dataset.skywriterEditVm); if (vm) button.addEventListener('click', () => openVmModal(vm, reload)); });
    shell.contentEl.querySelectorAll('[data-skywriter-vm-start]').forEach((button) => button.addEventListener('click', async () => { button.disabled = true; try { await dataSource.startSkywriterVm(button.dataset.skywriterVmStart, {}); toast(t('pages.skywriter.vmStarted'), { type: 'success', title: t('pages.skywriter.title') }); await reload(); } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); } }));
    shell.contentEl.querySelectorAll('[data-skywriter-vm-stop]').forEach((button) => button.addEventListener('click', async () => { button.disabled = true; try { await dataSource.stopSkywriterVm(button.dataset.skywriterVmStop, {}); toast(t('pages.skywriter.vmStopped'), { type: 'success', title: t('pages.skywriter.title') }); await reload(); } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); } }));
    shell.contentEl.querySelectorAll('[data-skywriter-vm-restart]').forEach((button) => button.addEventListener('click', async () => { button.disabled = true; try { await dataSource.restartSkywriterVm(button.dataset.skywriterVmRestart, {}); toast(t('pages.skywriter.vmRestarted'), { type: 'success', title: t('pages.skywriter.title') }); await reload(); } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); } }));
    shell.contentEl.querySelectorAll('[data-skywriter-vm-migrate]').forEach((button) => { const vm = vms.find((row) => row.id === button.dataset.skywriterVmMigrate); if (vm) button.addEventListener('click', () => openVmMigrateModal(vm, false, reload)); });
    shell.contentEl.querySelectorAll('[data-skywriter-vm-evacuate]').forEach((button) => { const vm = vms.find((row) => row.id === button.dataset.skywriterVmEvacuate); if (vm) button.addEventListener('click', () => openVmMigrateModal(vm, true, reload)); });
    shell.contentEl.querySelectorAll('[data-skywriter-vm-console]').forEach((button) => { const vm = vms.find((row) => row.id === button.dataset.skywriterVmConsole); if (vm) button.addEventListener('click', () => openConsoleModal(vm)); });
    shell.contentEl.querySelectorAll('[data-skywriter-vm-snapshot]').forEach((button) => { const vm = vms.find((row) => row.id === button.dataset.skywriterVmSnapshot); if (vm) button.addEventListener('click', () => openVmSnapshotModal(vm, reload)); });
    shell.contentEl.querySelectorAll('[data-skywriter-vm-clone]').forEach((button) => { const vm = vms.find((row) => row.id === button.dataset.skywriterVmClone); if (vm) button.addEventListener('click', () => openVmCloneModal(vm, reload)); });
    shell.contentEl.querySelectorAll('[data-skywriter-vm-template]').forEach((button) => { const vm = vms.find((row) => row.id === button.dataset.skywriterVmTemplate); if (vm) button.addEventListener('click', () => openVmTemplateModal(vm, reload)); });
    shell.contentEl.querySelectorAll('[data-skywriter-delete-vm]').forEach((button) => button.addEventListener('click', async () => { const id = button.dataset.skywriterDeleteVm; const name = button.dataset.skywriterVmName || id; const ok = await confirmDialog({ title: t('pages.skywriter.deleteVmTitle'), message: t('pages.skywriter.deleteVmMessage', { name }), confirmLabel: t('pages.skywriter.delete'), variant: 'danger' }); if (!ok) return; button.disabled = true; try { await dataSource.deleteSkywriterVm(id, {}); toast(t('pages.skywriter.vmDeleted'), { type: 'success', title: t('pages.skywriter.title') }); await reload(); } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); } }));
    shell.contentEl.querySelectorAll('[data-skywriter-vm-cmdb]').forEach((button) => { const vm = vms.find((row) => row.id === button.dataset.skywriterVmCmdb); if (vm) button.addEventListener('click', () => openVmCmdbModal(vm, reload)); });
    shell.contentEl.querySelector('[data-skywriter-add-vm-pool]')?.addEventListener('click', () => openVmPoolModal(null, reload));
    shell.contentEl.querySelectorAll('[data-skywriter-edit-vm-pool]').forEach((button) => { const pool = pools.find((row) => row.id === button.dataset.skywriterEditVmPool); if (pool) button.addEventListener('click', () => openVmPoolModal(pool, reload)); });
    shell.contentEl.querySelector('[data-skywriter-add-vm-spec]')?.addEventListener('click', () => openVmSpecModal(null, reload));
    shell.contentEl.querySelectorAll('[data-skywriter-edit-vm-spec]').forEach((button) => { const spec = specs.find((row) => row.id === button.dataset.skywriterEditVmSpec); if (spec) button.addEventListener('click', () => openVmSpecModal(spec, reload)); });
    shell.contentEl.querySelector('[data-skywriter-add-template]')?.addEventListener('click', () => openTemplateModal(null, reload));
    shell.contentEl.querySelectorAll('[data-skywriter-edit-template]').forEach((button) => { const template = templates.find((row) => row.id === button.dataset.skywriterEditTemplate); if (template) button.addEventListener('click', () => openTemplateModal(template, reload)); });
    shell.contentEl.querySelectorAll('[data-skywriter-clone-template]').forEach((button) => { const template = templates.find((row) => row.id === button.dataset.skywriterCloneTemplate); if (template) button.addEventListener('click', () => openTemplateCloneModal(template, reload)); });
    shell.contentEl.querySelector('[data-skywriter-add-iso]')?.addEventListener('click', () => openIsoModal(null, reload));
    shell.contentEl.querySelectorAll('[data-skywriter-edit-iso]').forEach((button) => { const iso = isos.find((row) => row.id === button.dataset.skywriterEditIso); if (iso) button.addEventListener('click', () => openIsoModal(iso, reload)); });
    shell.contentEl.querySelectorAll('[data-skywriter-end-console]').forEach((button) => button.addEventListener('click', async () => { button.disabled = true; try { await dataSource.endSkywriterConsoleSession(button.dataset.skywriterEndConsole); toast(t('pages.skywriter.console.ended'), { type: 'success', title: t('pages.skywriter.title') }); await reload(); } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.vmActionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); } }));
    const bindDelete = (selector, attr, nameAttr, messageKey, titleKey, action, toastKey, failKey) => shell.contentEl.querySelectorAll(selector).forEach((button) => button.addEventListener('click', async () => { const id = button.dataset[attr]; const name = button.dataset[nameAttr] || id; const ok = await confirmDialog({ title: t(titleKey), message: t(messageKey, { name }), confirmLabel: t('pages.skywriter.delete'), variant: 'danger' }); if (!ok) return; button.disabled = true; try { await action(id); toast(t(toastKey), { type: 'success', title: t('pages.skywriter.title') }); await reload(); } catch (error) { button.disabled = false; toast(error?.message || t(failKey), { type: 'danger', title: t('pages.skywriter.title') }); } }));
    bindDelete('[data-skywriter-delete-vm-pool]', 'skywriterDeleteVmPool', 'skywriterPoolName', 'pages.skywriter.deleteVmPoolMessage', 'pages.skywriter.deleteVmPoolTitle', (id) => dataSource.deleteSkywriterVmPool(id), 'pages.skywriter.vmPoolDeleted', 'pages.skywriter.vmActionFailed');
    bindDelete('[data-skywriter-delete-vm-spec]', 'skywriterDeleteVmSpec', 'skywriterSpecName', 'pages.skywriter.deleteVmSpecMessage', 'pages.skywriter.deleteVmSpecTitle', (id) => dataSource.deleteSkywriterVmSpec(id), 'pages.skywriter.vmSpecDeleted', 'pages.skywriter.vmActionFailed');
    bindDelete('[data-skywriter-delete-template]', 'skywriterDeleteTemplate', 'skywriterTemplateName', 'pages.skywriter.deleteTemplateMessage', 'pages.skywriter.deleteTemplateTitle', (id) => dataSource.deleteSkywriterTemplate(id, {}), 'pages.skywriter.templateDeleted', 'pages.skywriter.vmActionFailed');
    bindDelete('[data-skywriter-delete-iso]', 'skywriterDeleteIso', 'skywriterIsoName', 'pages.skywriter.deleteIsoMessage', 'pages.skywriter.deleteIsoTitle', (id) => dataSource.deleteSkywriterIso(id), 'pages.skywriter.isoDeleted', 'pages.skywriter.vmActionFailed');
  };
  const showLoadFailed = (error) => { shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.virtualMachines.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); };
  try { await load(); } catch (error) { if (errorStatus(error) === 403) throw error; shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.virtualMachines.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); }
}


async function renderApprovals(shell) {
  const load = async () => {
    const [opResult, leaseResult] = await Promise.allSettled([
      dataSource.listSkywriterOperations({}),
      dataSource.listSkywriterLeases({}),
    ]);
    if (opResult.status === 'rejected') throw opResult.reason;
    const operations = Array.isArray(opResult.value?.items) ? opResult.value.items : [];
    const leases = leaseResult.status === 'fulfilled' && Array.isArray(leaseResult.value?.items) ? leaseResult.value.items : [];
    const gated = operations.filter((op) => String(op.approvalId || '') !== '');
    shell.setHeader({
      title: t('pages.skywriter.approvals.title'),
      subtitle: t('pages.skywriter.approvals.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-approvals-page>
      <section class="tt-card tt-table-card mb-3" data-skywriter-approval-operations>
        ${renderCardHead({ titleHtml: `<i class="bi bi-check2-square me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.approvals.title'))} (${gated.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.approvals.subtitle')) })}
        <div class="tt-card-body">${gated.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colType'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.approvals.colApproval'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colResource'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${gated.map((op) => `<tr data-skywriter-approval-row="${skywriterEscape(op.id)}"><td><a class="fw-semibold" href="#/skywriter/operations/${encodeURIComponent(op.id)}">${skywriterEscape(skywriterOperationTypeLabel(op))}</a><div class="small text-body-secondary tt-mono">${skywriterEscape(op.id)}</div></td><td>${skywriterStatusBadge(op.status, op.statusLabel || skywriterStateLabel(op.status))}</td><td class="small">${skywriterApprovalHtml(op)}</td><td>${skywriterResourceHtml(op)}</td><td class="text-end text-nowrap">${op.status === 'requested' ? `<button type="button" class="btn btn-outline-success btn-sm" data-skywriter-approval-decide="${skywriterEscape(op.id)}" data-skywriter-approval-action="approve">${escapeHtml(t('pages.skywriter.approvals.approve'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-approval-decide="${skywriterEscape(op.id)}" data-skywriter-approval-action="reject">${escapeHtml(t('pages.skywriter.approvals.reject'))}</button>` : `<a class="btn btn-outline-secondary btn-sm" href="#/skywriter/operations/${encodeURIComponent(op.id)}">${escapeHtml(t('pages.skywriter.viewDetails'))}</a>`}</td></tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-check2-square', contentHtml: escapeHtml(t('pages.skywriter.approvals.empty')) })}</div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-leases>
        ${renderCardHead({ titleHtml: `<i class="bi bi-shield-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.leases.title'))} (${leases.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.leases.subtitle')) })}
        <div class="tt-card-body">${leases.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.leases.colLease'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colResource'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.leases.colEpoch'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.leases.colHolder'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.console.expires'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${leases.map((lease) => `<tr data-skywriter-lease-row="${skywriterEscape(lease.id)}"><td class="tt-mono small">${skywriterEscape(lease.id)}</td><td>${skywriterLeaseResourceHtml(lease)}</td><td class="text-end">${skywriterEscape(String(lease.epoch ?? 0))}</td><td>${skywriterEscape(lease.holder || '-')}</td><td>${skywriterStatusBadge(lease.status, skywriterStateLabel(lease.status))}</td><td class="small">${skywriterEscape(skywriterDate(lease.expiresAt))}</td><td class="text-end">${lease.status === 'active' ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-release-lease="${skywriterEscape(lease.id)}">${escapeHtml(t('pages.skywriter.leases.release'))}</button>` : ''}</td></tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-shield-check', contentHtml: escapeHtml(t('pages.skywriter.leases.empty')) })}</div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelectorAll('[data-skywriter-approval-decide]').forEach((button) => {
      button.addEventListener('click', async () => {
        const id = button.dataset.skywriterApprovalDecide;
        const preset = button.dataset.skywriterApprovalAction || 'approve';
        try {
          const result = await openFormModal({
            title: t('pages.skywriter.approvals.decideTitle'),
            formName: 'skywriter_approval_decision',
            values: { action: preset, note: '' },
            submitLabel: t('pages.skywriter.approvals.submitDecision'),
            onSubmit: async (payload) => dataSource.decideSkywriterOperationApproval(id, payload),
          });
          if (!result) return;
          toast(t('pages.skywriter.approvals.decided'), { type: 'success', title: t('pages.skywriter.title') });
          await reload();
        } catch (error) { toast(error?.message || t('pages.skywriter.approvals.failed'), { type: 'danger', title: t('pages.skywriter.title') }); }
      });
    });
    shell.contentEl.querySelectorAll('[data-skywriter-release-lease]').forEach((button) => button.addEventListener('click', async () => {
      button.disabled = true;
      try {
        await dataSource.releaseSkywriterLease(button.dataset.skywriterReleaseLease, {});
        toast(t('pages.skywriter.leases.released'), { type: 'success', title: t('pages.skywriter.title') });
        await reload();
      } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.approvals.failed'), { type: 'danger', title: t('pages.skywriter.title') }); }
    }));
  };
  const showLoadFailed = (error) => { shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.approvals.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); };
  try { await load(); } catch (error) { if (errorStatus(error) === 403) throw error; shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.approvals.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); }
}

function skywriterPlanTypeLabel(plan) {
  if (plan?.typeLabel) return String(plan.typeLabel);
  const types = Array.isArray(store.state.meta?.skywriterPlanTypes) ? store.state.meta.skywriterPlanTypes : [];
  const found = types.find((item) => String(item.id) === String(plan?.type || ''));
  return found?.label || String(plan?.type || '-');
}

function skywriterPlanStepTypeLabel(step) {
  if (step?.typeLabel) return String(step.typeLabel);
  const kinds = Array.isArray(store.state.meta?.skywriterPlanStepKinds) ? store.state.meta.skywriterPlanStepKinds : [];
  const found = kinds.find((item) => String(item.id) === String(step?.type || ''));
  return found?.label || String(step?.type || '-');
}

function planStatusBadge(plan) {
  return skywriterStatusBadge(plan?.status || 'draft', plan?.statusLabel || skywriterStateLabel(plan?.status || 'draft'));
}

function normalizePlanPayload(payload) {
  const steps = (Array.isArray(payload?.steps) ? payload.steps : []).map((row, index) => {
    const key = String(row?.key || '').trim() || `step-${index + 1}`;
    const step = { key, type: String(row?.type || 'operation') };
    const dependsOn = String(row?.dependsOn || '').split(',').map((value) => value.trim()).filter(Boolean);
    if (dependsOn.length) step.dependsOn = dependsOn;
    for (const [field, value] of [['operationType', row?.operationType], ['resourceType', row?.resourceType], ['resourceId', row?.resourceId], ['compensationForKey', row?.compensationForKey]]) {
      if (String(value || '').trim() !== '') step[field] = String(value).trim();
    }
    if (row?.timeoutSeconds !== '' && row?.timeoutSeconds !== null && row?.timeoutSeconds !== undefined) step.timeoutSeconds = Number(row.timeoutSeconds);
    if (row?.maxAttempts !== '' && row?.maxAttempts !== null && row?.maxAttempts !== undefined) step.maxAttempts = Number(row.maxAttempts);
    if (String(row?.retryable || '') === 'true') step.retryable = true;
    if (String(row?.input || '').trim() !== '') {
      try {
        const parsed = JSON.parse(String(row.input));
        if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) step.input = parsed;
      } catch {
        throw new Error(t('pages.skywriter.plans.invalidJson', { key }));
      }
    }
    return step;
  });
  const body = {
    type: String(payload?.type || ''),
    siteId: String(payload?.siteId || ''),
    resourceType: String(payload?.resourceType || 'site'),
    resourceId: String(payload?.resourceId || ''),
    steps,
  };
  if (payload?.desiredGeneration !== '' && payload?.desiredGeneration !== null && payload?.desiredGeneration !== undefined) {
    body.desiredGeneration = Number(payload.desiredGeneration);
  }
  if (payload?.rollbackOnFailure) body.rollbackOnFailure = true;
  if (payload?.dryRun) body.dryRun = true;
  return body;
}

function planPreviewHtml(preview) {
  const steps = Array.isArray(preview?.steps) ? preview.steps : [];
  const risks = Array.isArray(preview?.risks) ? preview.risks : [];
  const sideEffects = Array.isArray(preview?.sideEffects) ? preview.sideEffects : [];
  return `<div data-skywriter-plan-preview>
    ${preview?.requiresApproval ? renderAlert({ tone: 'warning', icon: 'bi-check2-square', contentHtml: escapeHtml(t('pages.skywriter.plans.approvalRequired')) }) : ''}
    <div class="small text-body-secondary mb-2">${escapeHtml(t('pages.skywriter.plans.noSideEffects'))}</div>
    <h3 class="h6 fw-semibold">${escapeHtml(t('pages.skywriter.plans.orderedSteps'))}</h3>
    ${steps.length ? `<ol class="small mb-3">${steps.map((step) => `<li data-skywriter-preview-step="${skywriterEscape(step.key || '')}"><strong>${skywriterEscape(step.key || '')}</strong> - ${skywriterEscape(skywriterPlanStepTypeLabel(step))}${step.compensationForStepId ? ` (${escapeHtml(t('pages.skywriter.plans.compensationForKey'))}: ${skywriterEscape(step.compensationForKey || step.compensationForStepId)})` : ''}${Array.isArray(step.dependsOn) && step.dependsOn.length ? ` <span class="text-body-secondary">[${escapeHtml(step.dependsOn.join(', '))}]</span>` : ''}</li>`).join('')}</ol>` : renderEmptyState({ icon: 'bi-diagram-3', contentHtml: escapeHtml(t('pages.skywriter.plans.noSteps')) })}
    <h3 class="h6 fw-semibold">${escapeHtml(t('pages.skywriter.plans.risks'))}</h3>
    ${risks.length ? `<ul class="small mb-3" data-skywriter-preview-risks>${risks.map((risk) => `<li data-skywriter-preview-risk="${skywriterEscape(risk.code || '')}">${badge(String(risk.severity || 'info'), risk.severity === 'critical' ? 'danger' : (risk.severity === 'warning' ? 'warning' : 'info'))} ${escapeHtml(String(risk.message || ''))}</li>`).join('')}</ul>` : renderEmptyState({ icon: 'bi-shield-check', contentHtml: escapeHtml(t('pages.skywriter.plans.noRisks')) })}
    <h3 class="h6 fw-semibold">${escapeHtml(t('pages.skywriter.plans.sideEffects'))}</h3>
    ${sideEffects.length ? `<div class="table-responsive"><table class="table table-sm tt-table small align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.plans.stepKey'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colType'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colResource'))}</th></tr></thead><tbody>${sideEffects.map((effect) => `<tr><td>${skywriterEscape(effect.stepKey || '')}</td><td>${skywriterEscape(effect.operationTypeLabel || effect.operationType || effect.stepType || '')}</td><td>${skywriterResourceHtml(effect)}</td></tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-info-circle', contentHtml: escapeHtml(t('pages.skywriter.plans.noSideEffects')) })}
  </div>`;
}

async function openPlanModal(done = null) {
  try {
    const result = await openFormModal({
      title: t('pages.skywriter.plans.createTitle'),
      formName: 'skywriter_plan',
      values: { type: 'drain_migrate', resourceType: 'site', desiredGeneration: '', dryRun: false, rollbackOnFailure: false, steps: [{ key: 'step-1', type: 'operation', retryable: 'false' }] },
      submitLabel: t('pages.skywriter.plans.create'),
      onSubmit: async (payload) => {
        const body = normalizePlanPayload(payload);
        if (body.dryRun) {
          const preview = await dataSource.previewSkywriterPlan(body);
          const previewModal = openModal({
            title: t('pages.skywriter.plans.previewTitle'),
            size: 'modal-lg',
            scrollable: true,
            bodyHtml: planPreviewHtml(preview),
            footerHtml: `<button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">${escapeHtml(t('ui.modal.close'))}</button>`,
          });
          enhanceSkywriterTables(previewModal.body);
          toast(t('pages.skywriter.plans.previewReady'), { type: 'info', title: t('pages.skywriter.title') });
          return preview;
        }
        const created = await dataSource.createSkywriterPlan(body);
        toast(t('pages.skywriter.plans.created'), { type: 'success', title: t('pages.skywriter.title') });
        if (typeof done === 'function') await done(created);
        return created;
      },
    });
    return result;
  } catch (error) {
    toast(error?.message || t('pages.skywriter.plans.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
    return null;
  }
}

function planStepsTimelineHtml(plan) {
  const steps = Array.isArray(plan?.steps) ? plan.steps : [];
  if (!steps.length) return renderEmptyState({ icon: 'bi-diagram-3', contentHtml: escapeHtml(t('pages.skywriter.plans.noSteps')) });
  return `<div class="list-group list-group-flush" data-skywriter-plan-timeline>${steps.map((step) => `<div class="list-group-item px-0 py-3" data-skywriter-plan-step="${skywriterEscape(step.key || step.id || '')}" data-skywriter-plan-step-status="${skywriterEscape(step.status || '')}">
    <div class="d-flex flex-wrap justify-content-between gap-2 align-items-start">
      <div>
        <div class="fw-semibold">${skywriterEscape(step.key || step.id || '')} <span class="small text-body-secondary">#${skywriterEscape(String(step.sequence ?? 0))}</span></div>
        <div class="small text-body-secondary">${skywriterEscape(skywriterPlanStepTypeLabel(step))}${step.operationType || step.operationTypeLabel ? ` · ${skywriterEscape(step.operationTypeLabel || skywriterOperationLabel(step) || step.operationType)}` : ''}</div>
        <div class="small text-body-secondary">${skywriterResourceHtml(step)}</div>
        ${Array.isArray(step.dependsOn) && step.dependsOn.length ? `<div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.plans.dependsOn'))}: ${skywriterEscape(step.dependsOn.join(', '))}</div>` : ''}
        ${step.compensationForStepId ? `<div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.plans.compensationForKey'))}: ${skywriterEscape(step.compensationForKey || step.compensationForStepId)}</div>` : ''}
        ${step.operationId ? `<div class="small"><a href="#/skywriter/operations/${encodeURIComponent(step.operationId)}">${skywriterEscape(step.operationTypeLabel || skywriterOperationLabel(step) || step.operationId)}</a>${(step.operationTypeLabel || step.operationType) ? ` <span class="text-body-secondary tt-mono">${skywriterEscape(step.operationId)}</span>` : ''}${step.operationStatus ? ` ${skywriterStatusBadge(step.operationStatus, skywriterStateLabel(step.operationStatus))}` : ''}</div>` : ''}
        ${step.error ? `<div class="small text-danger mt-1">${skywriterEscape(step.error)}</div>` : ''}
      </div>
      <div class="text-end small">
        ${skywriterStatusBadge(step.status || 'pending', step.statusLabel || skywriterStateLabel(step.status || 'pending'))}
        <div class="text-body-secondary mt-1">${escapeHtml(t('pages.skywriter.plans.attempts', { attempts: String(step.attempts ?? 0), max: String(step.maxAttempts ?? 1) }))}</div>
        ${step.startedAt ? `<div class="text-body-secondary">${skywriterEscape(skywriterDate(step.startedAt))}</div>` : ''}
      </div>
    </div>
  </div>`).join('')}</div>`;
}

async function renderPlans(shell) {
  const load = async () => {
    const data = await dataSource.listSkywriterPlans({});
    const items = Array.isArray(data.items) ? data.items : [];
    const canCreate = Boolean(data.permissions?.canCreate);
    shell.setHeader({
      title: t('pages.skywriter.plans.title'),
      subtitle: t('pages.skywriter.plans.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${canCreate ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-create-plan><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.plans.create'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<section class="tt-card tt-table-card" data-skywriter-plans>
      ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3-fill me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.plans.title'))} (${items.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.plans.subtitle')) })}
      <div class="tt-card-body">${items.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-plans-table>
        <thead><tr>
          <th scope="col">${escapeHtml(t('pages.skywriter.colType'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.colSite'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.colResource'))}</th>
          <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.plans.progress'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.colCreated'))}</th>
          <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
        </tr></thead>
        <tbody>${items.map((plan) => `<tr data-skywriter-plan-row="${skywriterEscape(plan.id || '')}">
          <td><a class="fw-semibold" href="#/skywriter/plans/${encodeURIComponent(plan.id || '')}">${skywriterEscape(skywriterPlanTypeLabel(plan))}</a><div class="small text-body-secondary tt-mono">${skywriterEscape(plan.id || '')}</div></td>
          <td>${planStatusBadge(plan)}</td>
          <td>${skywriterSiteHtml(plan.siteId, plan.siteName)}</td>
          <td>${skywriterResourceHtml(plan)}</td>
          <td class="text-end">${skywriterEscape(String(plan.progress?.percent ?? 0))}% <span class="small text-body-secondary">(${skywriterEscape(String(plan.progress?.completedSteps ?? 0))}/${skywriterEscape(String(plan.progress?.totalSteps ?? 0))})</span></td>
          <td class="small text-body-secondary">${skywriterEscape(skywriterDate(plan.createdAt))}</td>
          <td class="text-end text-nowrap"><a class="btn btn-outline-secondary btn-sm" href="#/skywriter/plans/${encodeURIComponent(plan.id || '')}">${escapeHtml(t('pages.skywriter.viewDetails'))}</a></td>
        </tr>`).join('')}</tbody>
      </table></div>` : renderEmptyState({ icon: 'bi-diagram-3', contentHtml: escapeHtml(t('pages.skywriter.plans.empty')), actionsHtml: canCreate ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-create-plan><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.plans.create'))}</button>` : '' })}</div>
    </section>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    [shell.actionsEl.querySelector('[data-skywriter-create-plan]'), shell.contentEl.querySelector('[data-skywriter-create-plan]')].filter(Boolean).forEach((button) => {
      button.addEventListener('click', () => openPlanModal(async (created) => {
        if (created?.id && created.status !== undefined && created.dryRun !== true) {
          window.location.hash = `#/skywriter/plans/${encodeURIComponent(created.id)}`;
        } else {
          await load();
        }
      }));
    });
  };
  const showLoadFailed = (error) => { shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.plans.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); };
  try { await load(); } catch (error) { if (errorStatus(error) === 403) throw error; shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.plans.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); }
}

async function openPlanApprovalModal(plan, reload) {
  try {
    const result = await openFormModal({
      title: t('pages.skywriter.approvals.decideTitle'),
      formName: 'skywriter_approval_decision',
      values: { action: plan.approvalPreset || 'approve', note: '' },
      submitLabel: t('pages.skywriter.approvals.submitDecision'),
      onSubmit: async (payload) => dataSource.decideSkywriterPlanApproval(plan.id, payload),
    });
    if (!result) return;
    toast(t('pages.skywriter.plans.approvalDecided'), { type: 'success', title: t('pages.skywriter.title') });
    await reload();
  } catch (error) {
    toast(error?.message || t('pages.skywriter.plans.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

async function renderPlanDetail(shell, planId) {
  const load = async () => {
    const plan = await dataSource.getSkywriterPlan(planId);
    const canManage = Boolean(plan.permissions?.canManage || plan.access?.manage);
    const canApprove = Boolean(plan.permissions?.canApprove || plan.access?.approve);
    const status = String(plan.status || '');
    const canPause = canManage && ['planned', 'awaiting_approval', 'leased', 'running'].includes(status);
    const canResume = canManage && status === 'paused';
    const canCancel = canManage && ['draft', 'planned', 'awaiting_approval', 'leased', 'running', 'paused'].includes(status);
    const canRetry = canManage && status === 'failed';
    const canRollback = canManage && ['failed', 'running', 'paused', 'cancelled', 'succeeded'].includes(status);
    const canDecide = plan.approvalId && status === 'awaiting_approval' && (canManage || canApprove);
    const steps = Array.isArray(plan.steps) ? plan.steps : [];
    const ordinary = steps.filter((step) => !step.compensationForStepId);
    const compensation = steps.filter((step) => step.compensationForStepId);
    const progress = plan.progress || {};
    shell.setHeader({
      title: `${t('pages.skywriter.plans.planTitle')}: ${skywriterPlanTypeLabel(plan)}`,
      subtitle: t('pages.skywriter.plans.subtitle'),
      actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/skywriter/plans">${escapeHtml(t('pages.skywriter.plans.backToPlans'))}</a>
        ${canDecide ? `<button type="button" class="btn btn-outline-success btn-sm" data-skywriter-plan-approve="${skywriterEscape(plan.id)}">${escapeHtml(t('pages.skywriter.approvals.approve'))}</button><button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-plan-reject="${skywriterEscape(plan.id)}">${escapeHtml(t('pages.skywriter.approvals.reject'))}</button>` : ''}
        ${canPause ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-plan-pause="${skywriterEscape(plan.id)}">${escapeHtml(t('pages.skywriter.plans.pause'))}</button>` : ''}
        ${canResume ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-plan-resume="${skywriterEscape(plan.id)}">${escapeHtml(t('pages.skywriter.plans.resume'))}</button>` : ''}
        ${canRetry ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-plan-retry="${skywriterEscape(plan.id)}">${escapeHtml(t('pages.skywriter.plans.retry'))}</button>` : ''}
        ${canRollback ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-plan-rollback="${skywriterEscape(plan.id)}">${escapeHtml(t('pages.skywriter.plans.rollback'))}</button>` : ''}
        ${canCancel ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-plan-cancel="${skywriterEscape(plan.id)}">${escapeHtml(t('pages.skywriter.plans.cancel'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-plan-detail="${skywriterEscape(plan.id || '')}">
      <div class="row g-3 mb-3">
        <div class="col-lg-7">
          <section class="tt-card h-100" data-skywriter-plan-summary>
            ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3-fill me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.plans.summary'))}` })}
            <div class="tt-card-body">
              <dl class="row small mb-0">
                <dt class="col-4">${escapeHtml(t('pages.skywriter.colStatus'))}</dt><dd class="col-8">${planStatusBadge(plan)}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.colType'))}</dt><dd class="col-8">${skywriterEscape(skywriterPlanTypeLabel(plan))}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.colSite'))}</dt><dd class="col-8">${skywriterSiteHtml(plan.siteId, plan.siteName)}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.colResource'))}</dt><dd class="col-8">${skywriterResourceHtml(plan)}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.colDesired'))}</dt><dd class="col-8">${skywriterEscape(String(plan.desiredGeneration ?? 0))}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.plans.lease'))}</dt><dd class="col-8 tt-mono small">${skywriterEscape(plan.leaseId || '-')}${plan.epoch ? ` <span class="text-body-secondary">(epoch ${skywriterEscape(String(plan.epoch))})</span>` : ''}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.approvals.colApproval'))}</dt><dd class="col-8 small">${skywriterApprovalHtml(plan)}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.site.lastError'))}</dt><dd class="col-8 text-danger">${skywriterEscape(plan.error || '-')}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.colCreated'))}</dt><dd class="col-8">${skywriterEscape(skywriterDate(plan.createdAt))}</dd>
              </dl>
            </div>
          </section>
        </div>
        <div class="col-lg-5">
          <section class="tt-card h-100" data-skywriter-plan-progress>
            ${renderCardHead({ titleHtml: `<i class="bi bi-graph-up me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.plans.progress'))}` })}
            <div class="tt-card-body">
              <div class="d-flex justify-content-between small mb-1"><span>${escapeHtml(t('pages.skywriter.plans.completed', { done: String(progress.completedSteps ?? 0), total: String(progress.totalSteps ?? steps.length) }))}</span><span>${skywriterEscape(String(progress.percent ?? 0))}%</span></div>
              <div class="progress mb-3" role="progressbar" aria-label="${escapeHtml(t('pages.skywriter.plans.progress'))}" aria-valuenow="${skywriterEscape(String(progress.percent ?? 0))}" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width:${Number(progress.percent || 0)}%"></div></div>
              <dl class="row small mb-0">
                <dt class="col-6">${escapeHtml(t('pages.skywriter.plans.runningSteps'))}</dt><dd class="col-6">${skywriterEscape(String(progress.runningSteps ?? 0))}</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.plans.failedSteps'))}</dt><dd class="col-6">${skywriterEscape(String(progress.failedSteps ?? 0))}</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.plans.rollbackOnFailure'))}</dt><dd class="col-6">${plan.rollbackOnFailure ? escapeHtml(t('pages.skywriter.plans.yes')) : escapeHtml(t('pages.skywriter.plans.no'))}</dd>
              </dl>
              ${plan.result && Object.keys(plan.result).length ? `<pre class="small bg-body-tertiary rounded p-2 mt-3 mb-0" data-skywriter-plan-result>${skywriterEscape(skywriterSafeJson(plan.result))}</pre>` : ''}
            </div>
          </section>
        </div>
      </div>
      <div class="row g-3">
        <div class="col-lg-8">
          <section class="tt-card" data-skywriter-plan-steps>
            ${renderCardHead({ titleHtml: `<i class="bi bi-list-ol me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.plans.steps'))} (${ordinary.length})` })}
            <div class="tt-card-body">${planStepsTimelineHtml({ ...plan, steps: ordinary })}</div>
          </section>
        </div>
        <div class="col-lg-4">
          <section class="tt-card h-100" data-skywriter-plan-compensation>
            ${renderCardHead({ titleHtml: `<i class="bi bi-arrow-counterclockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.plans.compensationSteps'))} (${compensation.length})` })}
            <div class="tt-card-body">${compensation.length ? planStepsTimelineHtml({ ...plan, steps: compensation }) : renderEmptyState({ icon: 'bi-arrow-counterclockwise', contentHtml: escapeHtml(t('pages.skywriter.plans.noCompensation')) })}</div>
          </section>
        </div>
      </div>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    bindPlanActions(shell, plan, reload);
  };
  const showLoadFailed = (error) => { shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.plans.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); };
  try { await load(); } catch (error) { if (errorStatus(error) === 403) throw error; shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.plans.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); }
}

function bindPlanActions(shell, plan, reload) {
  const run = (button, action, successKey) => {
    if (!button) return;
    button.addEventListener('click', async () => {
      button.disabled = true;
      try {
        await action();
        toast(t(successKey), { type: 'success', title: t('pages.skywriter.title') });
        await reload();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriter.plans.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    });
  };
  const id = plan.id || '';
  run(shell.actionsEl.querySelector('[data-skywriter-plan-pause]'), () => dataSource.pauseSkywriterPlan(id), 'pages.skywriter.plans.paused');
  run(shell.actionsEl.querySelector('[data-skywriter-plan-resume]'), () => dataSource.resumeSkywriterPlan(id), 'pages.skywriter.plans.resumed');
  run(shell.actionsEl.querySelector('[data-skywriter-plan-cancel]'), () => dataSource.cancelSkywriterPlan(id), 'pages.skywriter.plans.cancelled');
  run(shell.actionsEl.querySelector('[data-skywriter-plan-retry]'), () => dataSource.retrySkywriterPlan(id, {}), 'pages.skywriter.plans.retried');
  shell.actionsEl.querySelector('[data-skywriter-plan-rollback]')?.addEventListener('click', async () => {
    const ok = await confirmDialog({ title: t('pages.skywriter.plans.rollbackTitle'), message: t('pages.skywriter.plans.rollbackMessage'), confirmLabel: t('pages.skywriter.plans.rollback'), variant: 'warning' });
    if (!ok) return;
    const button = shell.actionsEl.querySelector('[data-skywriter-plan-rollback]');
    if (button) button.disabled = true;
    try {
      await dataSource.rollbackSkywriterPlan(id, { reason: 'Rollback requested from Skywriter UI' });
      toast(t('pages.skywriter.plans.rolledBack'), { type: 'success', title: t('pages.skywriter.title') });
      await reload();
    } catch (error) {
      if (button) button.disabled = false;
      toast(error?.message || t('pages.skywriter.plans.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
    }
  });
  shell.actionsEl.querySelector('[data-skywriter-plan-approve]')?.addEventListener('click', () => openPlanApprovalModal({ ...plan, approvalPreset: 'approve' }, reload));
  shell.actionsEl.querySelector('[data-skywriter-plan-reject]')?.addEventListener('click', () => openPlanApprovalModal({ ...plan, approvalPreset: 'reject' }, reload));
}

function normalizeSiteCellPayload(payload) {
  const body = {
    name: String(payload?.name || '').trim(),
    siteId: String(payload?.siteId || '').trim(),
    role: String(payload?.role || 'primary'),
    protocol: String(payload?.protocol || 'https_mtls'),
    autonomyMode: String(payload?.autonomyMode || 'full'),
    maxOfflineSeconds: Number(payload?.maxOfflineSeconds ?? 900),
    agentVersion: String(payload?.agentVersion || '').trim(),
    upstreamCellId: String(payload?.upstreamCellId || '').trim(),
    snapshotTargets: Array.isArray(payload?.snapshotTargets) ? payload.snapshotTargets.map(String) : [],
    allowedSharedScopes: Array.isArray(payload?.allowedSharedScopes) ? payload.allowedSharedScopes.map(String) : [],
    capabilities: Array.isArray(payload?.capabilities) ? payload.capabilities.map(String) : [],
    secretRefIds: Array.isArray(payload?.secretRefIds) ? payload.secretRefIds.map(String) : [],
  };
  return body;
}

async function openSiteCellModal(cell = null, presetSiteId = '', done = null) {
  try {
    const values = cell ? {
      name: cell.name || '', siteId: cell.siteId || '', role: cell.role || 'primary', protocol: cell.protocol || 'https_mtls',
      autonomyMode: cell.autonomyMode || 'full', maxOfflineSeconds: cell.maxOfflineSeconds ?? 900,
      agentVersion: cell.agentVersion || '', upstreamCellId: cell.upstreamCellId || '',
      snapshotTargets: Array.isArray(cell.snapshotTargets) ? cell.snapshotTargets : [],
      allowedSharedScopes: Array.isArray(cell.allowedSharedScopes) ? cell.allowedSharedScopes : [],
      capabilities: Array.isArray(cell.capabilities) ? cell.capabilities : [],
      secretRefIds: Array.isArray(cell.secretRefIds) ? cell.secretRefIds : [],
    } : { siteId: presetSiteId, role: 'primary', protocol: 'https_mtls', autonomyMode: 'full', maxOfflineSeconds: 900, snapshotTargets: [], allowedSharedScopes: [], capabilities: [], secretRefIds: [] };
    const result = await openFormModal({
      title: cell ? t('pages.skywriter.siteCells.editTitle') : t('pages.skywriter.siteCells.createTitle'),
      formName: 'skywriter_site_cell',
      values,
      submitLabel: cell ? t('pages.skywriter.siteCells.save') : t('pages.skywriter.siteCells.create'),
      onSubmit: async (payload) => {
        const body = normalizeSiteCellPayload(payload);
        return cell ? dataSource.updateSkywriterSiteCell(cell.id, body) : dataSource.createSkywriterSiteCell(body);
      },
    });
    if (!result) return;
    toast(t(cell ? 'pages.skywriter.siteCells.updated' : 'pages.skywriter.siteCells.created'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.siteCells.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

async function openSiteSnapshotModal(siteId, done = null) {
  try {
    const result = await openFormModal({
      title: t('pages.skywriter.siteSnapshots.generateTitle'),
      formName: 'skywriter_site_snapshot',
      values: { generation: '', validForSeconds: 86400, signingAlgorithm: 'mock-sha256', signingKeyId: 'local-mock-site-snapshot-v1' },
      submitLabel: t('pages.skywriter.siteSnapshots.generate'),
      onSubmit: async (payload) => {
        const body = {
          validForSeconds: Number(payload.validForSeconds ?? 86400),
          signingAlgorithm: String(payload.signingAlgorithm || 'mock-sha256'),
          signingKeyId: String(payload.signingKeyId || '').trim(),
        };
        if (payload.generation !== '' && payload.generation !== null && payload.generation !== undefined) {
          body.generation = Number(payload.generation);
        }
        return dataSource.createSkywriterSiteSnapshot(siteId, body);
      },
    });
    if (!result) return;
    toast(t('pages.skywriter.siteSnapshots.generated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.siteSnapshots.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

function cellAutonomySummary(cell) {
  const autonomy = cell?.autonomy || {};
  if (autonomy.autonomyActive) return badge(t('pages.skywriter.siteCells.autonomyActive'), 'warning');
  return badge(t(`pages.skywriter.siteCells.reason.${autonomy.autonomyBlockedReason || 'online_no_autonomy'}`), 'secondary');
}

async function renderSiteCells(shell) {
  const load = async () => {
    const data = await dataSource.listSkywriterSiteCells({});
    const items = Array.isArray(data.items) ? data.items : [];
    const canManage = Boolean(data.permissions?.canManageSiteCells);
    shell.setHeader({
      title: t('pages.skywriter.siteCells.title'),
      subtitle: t('pages.skywriter.siteCells.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${canManage ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-add-site-cell><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.siteCells.add'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<section class="tt-card tt-table-card" data-skywriter-site-cells>
      ${renderCardHead({ titleHtml: `<i class="bi bi-broadcast me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.siteCells.title'))} (${items.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.siteCells.subtitle')) })}
      <div class="tt-card-body">${items.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-site-cells-table>
        <thead><tr>
          <th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.colSite'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.siteCells.colRole'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.siteCells.autonomy'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.siteCells.colSnapshot'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.siteCells.colHeartbeat'))}</th>
          <th scope="col">${escapeHtml(t('pages.skywriter.siteCells.colRelay'))}</th>
          <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
        </tr></thead>
        <tbody>${items.map((cell) => `<tr data-skywriter-site-cell-row="${skywriterEscape(cell.id || '')}">
          <td><a class="fw-semibold" href="#/skywriter/site-cells/${encodeURIComponent(cell.id || '')}">${skywriterEscape(cell.name || cell.id)}</a><div class="small text-body-secondary tt-mono">${skywriterEscape(cell.id || '')}</div></td>
          <td>${cell.siteId ? `<a href="#/skywriter/sites/${encodeURIComponent(cell.siteId)}">${skywriterEscape(cell.siteName || cell.siteId)}</a>` : '-'}</td>
          <td>${skywriterEscape(cell.roleLabel || skywriterStateLabel(cell.role || ''))}</td>
          <td>${skywriterStatusBadge(cell.status || 'pending', cell.statusLabel || skywriterStateLabel(cell.status || 'pending'))}</td>
          <td>${cellAutonomySummary(cell)}</td>
          <td>${cell.lastSnapshotGeneration ? `<span class="fw-semibold">#${skywriterEscape(String(cell.lastSnapshotGeneration))}</span><div class="small text-body-secondary tt-mono" title="${skywriterEscape(cell.lastSnapshotDigest || '')}">${skywriterEscape((cell.lastSnapshotDigest || '').slice(0, 10))}</div>` : '-'}</td>
          <td class="small text-body-secondary">${skywriterEscape(skywriterDate(cell.lastHeartbeatAt))}${cell.lastHeartbeatAt ? `<div>${escapeHtml(t('pages.skywriter.siteCells.offlineSeconds', { seconds: String(cell.autonomy?.offlineSeconds ?? 0) }))}</div>` : ''}</td>
          <td class="small text-body-secondary">${cell.relayHops ? escapeHtml(t('pages.skywriter.siteCells.relayHops', { hops: String(cell.relayHops) })) : escapeHtml(t('pages.skywriter.siteCells.direct'))}${cell.lastRelayStatus ? `<div>${skywriterEscape(cell.lastRelayStatus)}</div>` : ''}</td>
          <td class="text-end"><a class="btn btn-outline-secondary btn-sm" href="#/skywriter/site-cells/${encodeURIComponent(cell.id || '')}">${escapeHtml(t('pages.skywriter.viewDetails'))}</a></td>
        </tr>`).join('')}</tbody>
      </table></div>` : renderEmptyState({ icon: 'bi-broadcast', contentHtml: escapeHtml(t('pages.skywriter.siteCells.empty')), actionsHtml: canManage ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-add-site-cell><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.siteCells.add'))}</button>` : '' })}</div>
    </section>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    [shell.actionsEl.querySelector('[data-skywriter-add-site-cell]'), shell.contentEl.querySelector('[data-skywriter-add-site-cell]')].filter(Boolean).forEach((button) => {
      button.addEventListener('click', () => openSiteCellModal(null, '', async (created) => {
        if (created?.id) window.location.hash = `#/skywriter/site-cells/${encodeURIComponent(created.id)}`;
        else await reload();
      }));
    });
  };
  const showLoadFailed = (error) => { shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.siteCells.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); };
  try { await load(); } catch (error) { if (errorStatus(error) === 403) throw error; shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.siteCells.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); }
}

async function renderSiteCellDetail(shell, cellId) {
  const load = async () => {
    const cell = await dataSource.getSkywriterSiteCell(cellId);
    const snapshotsResult = await Promise.allSettled([dataSource.listSkywriterSiteSnapshots(cell.siteId)]);
    const snapshots = snapshotsResult[0].status === 'fulfilled' && Array.isArray(snapshotsResult[0].value?.items) ? snapshotsResult[0].value.items : [];
    const canManage = Boolean(cell.permissions?.canManage || cell.access?.manage);
    const status = String(cell.status || 'pending');
    const autonomy = cell.autonomy || {};
    const actionButton = (key, action, labelKey, tone = 'outline-primary') => `<button type="button" class="btn ${tone} btn-sm" data-skywriter-site-cell-action="${key}" data-skywriter-site-cell-id="${skywriterEscape(cell.id)}">${escapeHtml(t(labelKey))}</button>`;
    const actions = [
      canManage && status === 'pending' ? actionButton('enroll', 'enroll', 'pages.skywriter.siteCells.enroll', 'outline-success') : '',
      canManage && status !== 'revoked' ? actionButton('rotate', 'rotate', 'pages.skywriter.siteCells.rotate') : '',
      canManage && !['pending', 'revoked'].includes(status) ? actionButton('refresh', 'refresh', 'pages.skywriter.siteCells.refreshStatus') : '',
      canManage && !['pending', 'revoked'].includes(status) ? actionButton('sync', 'sync', 'pages.skywriter.siteCells.syncSnapshot') : '',
      canManage && !['pending', 'revoked'].includes(status) ? actionButton('heartbeat-offline', 'heartbeat-offline', 'pages.skywriter.siteCells.simulateOffline', 'outline-warning') : '',
      canManage && !['pending', 'revoked'].includes(status) ? actionButton('heartbeat-online', 'heartbeat-online', 'pages.skywriter.siteCells.simulateRecovery', 'outline-success') : '',
      canManage && status !== 'revoked' ? actionButton('edit', 'edit', 'pages.skywriter.edit') : '',
      canManage && status !== 'revoked' ? actionButton('revoke', 'revoke', 'pages.skywriter.siteCells.revoke', 'outline-danger') : '',
    ].filter(Boolean).join('');
    shell.setHeader({
      title: `${t('pages.skywriter.siteCells.cellTitle')}: ${cell.name || cell.id}`,
      subtitle: t('pages.skywriter.siteCells.subtitle'),
      actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/skywriter/site-cells">${escapeHtml(t('pages.skywriter.siteCells.back'))}</a>${actions}`,
    });
    const snapshot = cell.lastSnapshot || null;
    shell.contentEl.innerHTML = `<div data-skywriter-site-cell-detail="${skywriterEscape(cell.id)}">
      <div class="row g-3 mb-3">
        <div class="col-lg-6">
          <section class="tt-card h-100" data-skywriter-site-cell-summary>
            ${renderCardHead({ titleHtml: `<i class="bi bi-broadcast me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.siteCells.summary'))}` })}
            <div class="tt-card-body">
              <dl class="row small mb-0">
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colName'))}</dt><dd class="col-7 fw-semibold">${skywriterEscape(cell.name || cell.id)}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colStatus'))}</dt><dd class="col-7">${skywriterStatusBadge(status, cell.statusLabel || skywriterStateLabel(status))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.colRole'))}</dt><dd class="col-7">${skywriterEscape(cell.roleLabel || cell.role || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colSite'))}</dt><dd class="col-7">${cell.siteId ? `<a href="#/skywriter/sites/${encodeURIComponent(cell.siteId)}">${skywriterEscape(cell.siteName || cell.siteId)}</a>` : '-'}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.colProtocol'))}</dt><dd class="col-7">${skywriterEscape(cell.protocolLabel || cell.protocol || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.colAgent'))}</dt><dd class="col-7">${skywriterEscape(cell.agentVersion || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.colRotation'))}</dt><dd class="col-7">${skywriterEscape(String(cell.rotationSerial ?? 0))}${cell.rotatedAt ? ` <span class="small text-body-secondary">(${skywriterEscape(skywriterDate(cell.rotatedAt))})</span>` : ''}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.colCapabilities'))}</dt><dd class="col-7">${Array.isArray(cell.capabilities) && cell.capabilities.length ? cell.capabilities.map((cap) => badge(String(cap), 'info')).join(' ') : '-'}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.colSharedScopes'))}</dt><dd class="col-7">${Array.isArray(cell.scopeLabels) && cell.scopeLabels.length ? skywriterEscape(cell.scopeLabels.join(', ')) : '-'}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.colSecrets'))}</dt><dd class="col-7 tt-mono small">${Array.isArray(cell.secretRefIds) && cell.secretRefIds.length ? skywriterEscape(cell.secretRefIds.join(', ')) : '-'}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.site.lastError'))}</dt><dd class="col-7 text-danger">${skywriterEscape(cell.lastError || '-')}</dd>
              </dl>
            </div>
          </section>
        </div>
        <div class="col-lg-6">
          <section class="tt-card h-100" data-skywriter-site-cell-autonomy>
            ${renderCardHead({ titleHtml: `<i class="bi bi-shield-exclamation me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.siteCells.autonomyTitle'))}` })}
            <div class="tt-card-body">
              <div class="d-flex flex-wrap gap-2 align-items-center mb-2">${autonomy.autonomyActive ? badge(t('pages.skywriter.siteCells.autonomyActive'), 'warning') : badge(t('pages.skywriter.siteCells.autonomyInactive'), 'secondary')} ${badge(cell.autonomyModeLabel || cell.autonomyMode || '-', 'info')}</div>
              <dl class="row small mb-0">
                <dt class="col-6">${escapeHtml(t('pages.skywriter.siteCells.maxOffline'))}</dt><dd class="col-6">${skywriterEscape(String(cell.maxOfflineSeconds ?? 0))}s</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.siteCells.offlineDuration'))}</dt><dd class="col-6">${autonomy.offlineSeconds === null || autonomy.offlineSeconds === undefined ? '-' : `${skywriterEscape(String(autonomy.offlineSeconds))}s`}</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.siteCells.heartbeatStale'))}</dt><dd class="col-6">${autonomy.heartbeatStale ? escapeHtml(t('pages.skywriter.siteCells.yes')) : escapeHtml(t('pages.skywriter.siteCells.no'))}</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.siteCells.autonomyReason'))}</dt><dd class="col-6">${skywriterEscape(autonomy.autonomyBlockedReason || '-')}</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.siteCells.colHeartbeat'))}</dt><dd class="col-6">${skywriterEscape(skywriterDate(cell.lastHeartbeatAt))}</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.siteCells.lastReconcile'))}</dt><dd class="col-6">${skywriterEscape(skywriterDate(cell.lastLocalReconcileAt))}</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.siteCells.bufferedEvents'))}</dt><dd class="col-6">${skywriterEscape(String(cell.bufferedEvents ?? 0))}</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.siteCells.relayStatus'))}</dt><dd class="col-6">${skywriterEscape(cell.lastRelayStatus || '-')}</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.siteCells.relayLag'))}</dt><dd class="col-6">${cell.relayLagSeconds === null || cell.relayLagSeconds === undefined ? '-' : `${skywriterEscape(String(cell.relayLagSeconds))}s`}</dd>
              </dl>
            </div>
          </section>
        </div>
      </div>
      <div class="row g-3 mb-3">
        <div class="col-lg-6">
          <section class="tt-card h-100" data-skywriter-site-cell-snapshot>
            ${renderCardHead({ titleHtml: `<i class="bi bi-file-earmark-lock me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.siteCells.snapshotTitle'))}` })}
            <div class="tt-card-body">
              ${snapshot ? `<dl class="row small mb-0">
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteSnapshots.colGeneration'))}</dt><dd class="col-7 fw-semibold">${skywriterEscape(String(snapshot.generation ?? cell.lastSnapshotGeneration ?? ''))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteSnapshots.colDigest'))}</dt><dd class="col-7 tt-mono text-break small">${skywriterEscape(snapshot.digest || cell.lastSnapshotDigest || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colStatus'))}</dt><dd class="col-7">${snapshot.expired ? badge(t('pages.skywriter.siteSnapshots.expired'), 'danger') : badge(snapshot.statusLabel || skywriterStateLabel(snapshot.status || 'active'), snapshot.status === 'active' ? 'success' : 'secondary')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteSnapshots.colIssued'))}</dt><dd class="col-7">${skywriterEscape(skywriterDate(snapshot.issuedAt || cell.lastSnapshotIssuedAt))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteSnapshots.colExpires'))}</dt><dd class="col-7">${skywriterEscape(skywriterDate(snapshot.validUntil || cell.lastSnapshotValidUntil))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteSnapshots.colKey'))}</dt><dd class="col-7">${skywriterEscape([snapshot.signingKeyId, snapshot.signingAlgorithm].filter(Boolean).join(' / ') || '-')}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.relayLag'))}</dt><dd class="col-7">${cell.relayLagSeconds === null || cell.relayLagSeconds === undefined ? '-' : `${skywriterEscape(String(cell.relayLagSeconds))}s`}</dd>
              </dl>` : renderEmptyState({ icon: 'bi-file-earmark-lock', contentHtml: escapeHtml(t('pages.skywriter.siteCells.noSnapshot')) })}
            </div>
          </section>
        </div>
        <div class="col-lg-6">
          <section class="tt-card h-100" data-skywriter-site-cell-relay>
            ${renderCardHead({ titleHtml: `<i class="bi bi-diagram-3 me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.siteCells.relayTitle'))}` })}
            <div class="tt-card-body">
              <dl class="row small mb-0">
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.upstream'))}</dt><dd class="col-7">${cell.upstreamCellId ? `<a href="#/skywriter/site-cells/${encodeURIComponent(cell.upstreamCellId)}">${skywriterEscape(cell.upstreamCellId)}</a>` : '-'}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.relayPath'))}</dt><dd class="col-7">${Array.isArray(cell.relayPath) && cell.relayPath.length ? skywriterEscape(cell.relayPath.join(' -> ')) : '-'}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.relayHopsLabel'))}</dt><dd class="col-7">${skywriterEscape(String(cell.relayHops ?? 0))}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.snapshotTargets'))}</dt><dd class="col-7">${Array.isArray(cell.snapshotTargets) && cell.snapshotTargets.length ? skywriterEscape(cell.snapshotTargets.join(', ')) : '-'}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.downstream'))}</dt><dd class="col-7">${Array.isArray(cell.downstreamCellIds) && cell.downstreamCellIds.length ? skywriterEscape(cell.downstreamCellIds.join(', ')) : '-'}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.lastRelaySnapshot'))}</dt><dd class="col-7 tt-mono small">${skywriterEscape(cell.lastRelaySnapshotId || '-')}${cell.lastRelayGeneration ? ` (#${skywriterEscape(String(cell.lastRelayGeneration))})` : ''}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.siteCells.lastRelayAck'))}</dt><dd class="col-7">${skywriterEscape(skywriterDate(cell.lastRelayAcknowledgedAt))}</dd>
              </dl>
            </div>
          </section>
        </div>
      </div>
      <section class="tt-card tt-table-card" data-skywriter-site-cell-snapshots>
        ${renderCardHead({ titleHtml: `<i class="bi bi-list-ul me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.siteSnapshots.title'))} (${snapshots.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.siteSnapshots.subtitle')) })}
        <div class="tt-card-body">${snapshots.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0"><thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.siteSnapshots.colGeneration'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.siteSnapshots.colDigest'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.siteSnapshots.colExpires'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead><tbody>${snapshots.map((row) => `<tr data-skywriter-site-snapshot-row="${skywriterEscape(row.id)}"><td class="fw-semibold">${skywriterEscape(String(row.generation ?? ''))}</td><td class="tt-mono small" title="${skywriterEscape(row.digest || '')}">${skywriterEscape((row.digest || '').slice(0, 12))}...</td><td>${row.expired ? badge(t('pages.skywriter.siteSnapshots.expired'), 'danger') : badge(row.statusLabel || skywriterStateLabel(row.status || 'active'), row.status === 'active' ? 'success' : 'secondary')}</td><td class="small">${skywriterEscape(skywriterDate(row.validUntil))}</td><td class="text-end"><button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-verify-site-snapshot="${skywriterEscape(row.id)}" data-skywriter-snapshot-site="${skywriterEscape(cell.siteId)}">${escapeHtml(t('pages.skywriter.siteSnapshots.verify'))}</button></td></tr>`).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-file-earmark-lock', contentHtml: escapeHtml(t('pages.skywriter.siteSnapshots.empty')) })}</div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    const runAction = (button, action, successKey) => {
      button.addEventListener('click', async () => {
        button.disabled = true;
        try {
          await action();
          toast(t(successKey), { type: 'success', title: t('pages.skywriter.title') });
          await reload();
        } catch (error) {
          button.disabled = false;
          toast(error?.message || t('pages.skywriter.siteCells.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
        }
      });
    };
    shell.actionsEl.querySelectorAll('[data-skywriter-site-cell-action]').forEach((button) => {
      const action = button.dataset.skywriterSiteCellAction;
      if (action === 'edit') {
        button.addEventListener('click', () => openSiteCellModal(cell, '', reload));
      } else if (action === 'revoke') {
        button.addEventListener('click', async () => {
          const ok = await confirmDialog({ title: t('pages.skywriter.siteCells.revokeTitle'), message: t('pages.skywriter.siteCells.revokeMessage', { name: cell.name || cell.id }), confirmLabel: t('pages.skywriter.siteCells.revoke'), variant: 'danger' });
          if (!ok) return;
          button.disabled = true;
          try {
            await dataSource.revokeSkywriterSiteCell(cell.id, { reason: 'Revoked from Skywriter UI' });
            toast(t('pages.skywriter.siteCells.revoked'), { type: 'success', title: t('pages.skywriter.title') });
            await reload();
          } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.siteCells.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
        });
      } else if (action === 'enroll') {
        runAction(button, () => dataSource.enrollSkywriterSiteCell(cell.id, {}), 'pages.skywriter.siteCells.enrolled');
      } else if (action === 'rotate') {
        runAction(button, () => dataSource.rotateSkywriterSiteCell(cell.id, {}), 'pages.skywriter.siteCells.rotated');
      } else if (action === 'refresh') {
        runAction(button, () => dataSource.refreshSkywriterSiteCell(cell.id, {}), 'pages.skywriter.siteCells.refreshed');
      } else if (action === 'sync') {
        runAction(button, () => dataSource.syncSkywriterSiteCell(cell.id, {}), 'pages.skywriter.siteCells.synced');
      } else if (action === 'heartbeat-offline') {
        const now = new Date().toISOString();
        runAction(button, () => dataSource.heartbeatSkywriterSiteCell(cell.id, { status: 'offline', observedAt: now, lastLocalReconcileAt: now, bufferedEvents: 5, lastRelayStatus: 'buffered', relayLagSeconds: 30 }), 'pages.skywriter.siteCells.heartbeatSent');
      } else if (action === 'heartbeat-online') {
        const now = new Date().toISOString();
        runAction(button, () => dataSource.heartbeatSkywriterSiteCell(cell.id, { status: 'online', observedAt: now, lastLocalReconcileAt: now, bufferedEvents: 0, lastRelayStatus: 'clear', relayLagSeconds: 0 }), 'pages.skywriter.siteCells.heartbeatSent');
      }
    });
    shell.contentEl.querySelectorAll('[data-skywriter-verify-site-snapshot]').forEach((button) => {
      button.addEventListener('click', async () => {
        button.disabled = true;
        try {
          await dataSource.verifySkywriterSiteSnapshot(button.dataset.skywriterSnapshotSite, button.dataset.skywriterVerifySiteSnapshot, {});
          toast(t('pages.skywriter.siteSnapshots.verified'), { type: 'success', title: t('pages.skywriter.title') });
        } catch (error) {
          toast(error?.message || t('pages.skywriter.siteSnapshots.verifyFailed'), { type: 'danger', title: t('pages.skywriter.title') });
        } finally {
          button.disabled = false;
        }
      });
    });
  };
  const showLoadFailed = (error) => { shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.siteCells.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); };
  try { await load(); } catch (error) { if (errorStatus(error) === 403) throw error; shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.siteCells.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); }
}

function rolloutStatusLabel(status, fallback = '') {
  const translated = tOptional(`domain.skywriter.rolloutStatus.${String(status || '')}`);
  return translated ?? (fallback || skywriterStateLabel(status));
}

function rolloutStatusBadge(status, fallback = '') {
  return skywriterStatusBadge(status, rolloutStatusLabel(status, fallback));
}

function rolloutAccessFor(permissions, rollout) {
  const access = rollout?.access || {};
  const canManage = Boolean(permissions?.canManage);
  return {
    manage: access.create === true || access.update === true || canManage,
    pause: access.pause === true || (canManage && access.pause !== false),
    resume: access.resume === true || (canManage && access.resume !== false),
    abort: access.abort === true || (canManage && access.abort !== false),
    rollback: access.rollback === true || (canManage && access.rollback !== false),
    approve: access.approve === true || (permissions?.canApprove === true && access.approve !== false),
    delete: access.delete === true || (canManage && access.delete !== false),
  };
}

function rolloutWindowFromForm(payload) {
  const window = { mode: payload.windowMode || 'immediate', timezone: payload.timezone || 'UTC' };
  if (payload.startAt) window.startAt = payload.startAt;
  if (payload.endAt) window.endAt = payload.endAt;
  if (payload.durationSeconds !== null && payload.durationSeconds !== undefined && payload.durationSeconds !== '') {
    window.durationSeconds = Number(payload.durationSeconds);
  }
  return window;
}

function rolloutBodyFromForm(payload, kind) {
  const sourceId = String(kind === 'image' ? (payload.imageId || '') : (payload.hostConfigId || '')).trim();
  const body = {
    name: String(payload.name || '').trim(),
    description: String(payload.description || '').trim(),
    strategy: payload.strategy || 'rolling',
    scope: payload.scope || 'site',
    siteId: payload.siteId || '',
    clusterId: payload.clusterId || '',
    hostIds: Array.isArray(payload.hostIds) ? payload.hostIds : [],
    ordering: payload.ordering || 'name',
    batchSize: Number(payload.batchSize ?? 1),
    canaryCount: Number(payload.canaryCount ?? 1),
    maxConcurrent: Number(payload.maxConcurrent ?? 1),
    maxUnavailable: Number(payload.maxUnavailable ?? 1),
    failureThresholdCount: Number(payload.failureThresholdCount ?? 0),
    failureThresholdPercent: Number(payload.failureThresholdPercent ?? 0),
    healthCheckGraceSeconds: Number(payload.healthCheckGraceSeconds ?? 30),
    drain: Boolean(payload.drain),
    drainPolicy: payload.drainPolicy || 'migrate_live',
    drainMode: payload.drainMode || 'live',
    maxDowntimeSeconds: Number(payload.maxDowntimeSeconds ?? 0),
    maintenanceWindow: rolloutWindowFromForm(payload),
    minProviderApiVersion: String(payload.minProviderApiVersion || '').trim(),
    minHostAgentVersion: String(payload.minHostAgentVersion || '').trim(),
    requiredImageFormat: payload.requiredImageFormat || '',
    batchApproval: Boolean(payload.batchApproval),
    requireApproval: Boolean(payload.requireApproval),
    rollbackOnFailure: Boolean(payload.rollbackOnFailure),
  };
  if (kind === 'config') body.targetImageId = payload.targetImageId || '';
  return { sourceId, body };
}

function rolloutPreviewHtml(preview) {
  const checks = Array.isArray(preview?.preflight) ? preview.preflight : [];
  const targets = Array.isArray(preview?.hostIds) ? preview.hostIds.length : 0;
  const batches = Array.isArray(preview?.batches) ? preview.batches.length : 0;
  const checksHtml = checks.length
    ? `<ul class="mb-0 ps-3">${checks.map((check) => `<li>${badge(check.status === 'ok' ? t('pages.skywriter.upgrades.preflightOk') : t('pages.skywriter.upgrades.preflightFailed'), check.status === 'ok' ? 'success' : 'danger')} ${skywriterEscape(check.message || check.check || '')}</li>`).join('')}</ul>`
    : `<p class="mb-0">${escapeHtml(t('pages.skywriter.upgrades.noPreflight'))}</p>`;
  return `<div class="alert alert-info small mb-3" data-skywriter-rollout-preview>
    <div class="fw-semibold mb-1">${escapeHtml(t('pages.skywriter.upgrades.previewTitle'))}</div>
    <div class="mb-2">${escapeHtml(t('pages.skywriter.upgrades.previewSummary', { targets: String(targets), batches: String(batches) }))}</div>
    ${preview?.requiresApproval ? `<div class="mb-2">${badge(t('pages.skywriter.upgrades.approvalRequired'), 'warning')}</div>` : ''}
    ${checksHtml}
  </div>`;
}

function rolloutPreviewErrorHtml(error) {
  const preflight = Array.isArray(error?.details?.preflight) ? error.details.preflight : [];
  const failures = Array.isArray(error?.details?.failures) ? error.details.failures : [];
  const list = preflight.length
    ? `<ul class="mb-0 ps-3">${preflight.map((check) => `<li>${badge(check.status === 'ok' ? t('pages.skywriter.upgrades.preflightOk') : t('pages.skywriter.upgrades.preflightFailed'), check.status === 'ok' ? 'success' : 'danger')} ${skywriterEscape(check.message || check.check || '')}</li>`).join('')}</ul>`
    : (failures.length ? `<div>${escapeHtml(failures.join(', '))}</div>` : '');
  return `<div class="alert alert-danger small mb-3" data-skywriter-rollout-preview>${escapeHtml(error?.message || t('pages.skywriter.upgrades.actionFailed'))}${list}</div>`;
}

function rolloutDefaultValues() {
  return {
    name: '', description: '', strategy: 'rolling', scope: 'site', siteId: '', clusterId: '', ordering: 'name', hostIds: [],
    batchSize: 1, canaryCount: 1, maxConcurrent: 1, maxUnavailable: 1,
    failureThresholdCount: 0, failureThresholdPercent: 0, healthCheckGraceSeconds: 30,
    drain: false, drainPolicy: 'migrate_live', drainMode: 'live', maxDowntimeSeconds: 0,
    windowMode: 'immediate', startAt: '', endAt: '', durationSeconds: null, timezone: 'UTC',
    minProviderApiVersion: '', minHostAgentVersion: '', requiredImageFormat: '',
    batchApproval: false, requireApproval: false, rollbackOnFailure: false,
  };
}

async function openRolloutModal(kind, done = null) {
  try {
    const isImage = kind === 'image';
    const result = await openFormModal({
      title: t(isImage ? 'pages.skywriter.upgrades.createImageTitle' : 'pages.skywriter.upgrades.createConfigTitle'),
      formName: isImage ? 'skywriter_image_rollout' : 'skywriter_config_rollout',
      values: rolloutDefaultValues(),
      submitLabel: t('pages.skywriter.upgrades.createRollout'),
      onRenderer: (renderer, controller) => {
        const footer = controller.el.querySelector('[data-modal-footer]');
        const submit = controller.el.querySelector('[data-modal-submit]');
        if (!footer || !submit) return;
        const previewButton = document.createElement('button');
        previewButton.type = 'button';
        previewButton.className = 'btn btn-outline-primary me-auto';
        previewButton.dataset.skywriterPreviewRollout = '1';
        previewButton.textContent = t('pages.skywriter.upgrades.previewRollout');
        footer.insertBefore(previewButton, footer.firstChild);
        const resultHost = document.createElement('div');
        resultHost.dataset.skywriterRolloutPreviewHost = '1';
        const formHost = controller.el.querySelector('[data-form-host]');
        if (formHost) formHost.parentNode.insertBefore(resultHost, formHost);
        previewButton.addEventListener('click', async () => {
          if (!renderer.validate()) return;
          const { sourceId, body } = rolloutBodyFromForm(renderer.getValues(), kind);
          previewButton.disabled = true;
          try {
            const preview = isImage
              ? await dataSource.previewSkywriterImageRollout(sourceId, body)
              : await dataSource.previewSkywriterConfigRollout(sourceId, body);
            resultHost.innerHTML = rolloutPreviewHtml(preview);
            toast(t('pages.skywriter.upgrades.previewReady'), { type: 'info', title: t('pages.skywriter.title') });
          } catch (error) {
            resultHost.innerHTML = rolloutPreviewErrorHtml(error);
            toast(error?.message || t('pages.skywriter.upgrades.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
          } finally {
            previewButton.disabled = false;
          }
        });
      },
      onSubmit: async (payload) => {
        const { sourceId, body } = rolloutBodyFromForm(payload, kind);
        return isImage
          ? dataSource.createSkywriterImageRollout(sourceId, body)
          : dataSource.createSkywriterConfigRollout(sourceId, body);
      },
    });
    if (!result) return;
    toast(t('pages.skywriter.upgrades.rolloutCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.upgrades.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

function rolloutInlineActionsHtml(rollout, permissions) {
  const access = rolloutAccessFor(permissions, rollout);
  const status = String(rollout.status || '');
  const buttons = [];
  if (access.approve && (status === 'awaiting_approval' || (status === 'paused' && rollout.pausedReason === 'batch_approval'))) {
    buttons.push(`<button type="button" class="btn btn-outline-success btn-sm" data-skywriter-rollout-approve="${skywriterEscape(rollout.id)}">${escapeHtml(t('pages.skywriter.upgrades.approve'))}</button>`);
  }
  if (access.pause && ['planned', 'running'].includes(status)) {
    buttons.push(`<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-rollout-pause="${skywriterEscape(rollout.id)}">${escapeHtml(t('pages.skywriter.upgrades.pause'))}</button>`);
  }
  if (access.resume && status === 'paused' && rollout.pausedReason !== 'batch_approval') {
    buttons.push(`<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-rollout-resume="${skywriterEscape(rollout.id)}">${escapeHtml(t('pages.skywriter.upgrades.resume'))}</button>`);
  }
  if (access.abort && ['planned', 'running', 'paused', 'awaiting_approval'].includes(status)) {
    buttons.push(`<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-rollout-abort="${skywriterEscape(rollout.id)}" data-skywriter-rollout-name="${skywriterEscape(rollout.name || rollout.id)}">${escapeHtml(t('pages.skywriter.upgrades.abort'))}</button>`);
  }
  if (access.rollback && ['succeeded', 'failed', 'paused'].includes(status)) {
    buttons.push(`<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-rollout-rollback="${skywriterEscape(rollout.id)}" data-skywriter-rollout-name="${skywriterEscape(rollout.name || rollout.id)}">${escapeHtml(t('pages.skywriter.upgrades.rollback'))}</button>`);
  }
  if (access.delete && !['running', 'paused', 'awaiting_approval', 'rolling_back'].includes(status)) {
    buttons.push(`<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-rollout-delete="${skywriterEscape(rollout.id)}" data-skywriter-rollout-name="${skywriterEscape(rollout.name || rollout.id)}">${escapeHtml(t('pages.skywriter.delete'))}</button>`);
  }
  return buttons.join(' ');
}

function bindRolloutActions(root, reload, afterDelete = null) {
  const runAction = (selector, action, successKey) => {
    root.querySelectorAll(selector).forEach((button) => {
      button.addEventListener('click', async () => {
        button.disabled = true;
        try {
          await action(button);
          toast(t(successKey), { type: 'success', title: t('pages.skywriter.title') });
          await reload();
        } catch (error) {
          button.disabled = false;
          toast(error?.message || t('pages.skywriter.upgrades.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
        }
      });
    });
  };
  runAction('[data-skywriter-rollout-approve]', (button) => dataSource.approveSkywriterRollout(button.dataset.skywriterRolloutApprove, { action: 'approve' }), 'pages.skywriter.upgrades.approved');
  runAction('[data-skywriter-rollout-pause]', (button) => dataSource.pauseSkywriterRollout(button.dataset.skywriterRolloutPause, { reason: 'Paused from Upgrades page' }), 'pages.skywriter.upgrades.paused');
  runAction('[data-skywriter-rollout-resume]', (button) => dataSource.resumeSkywriterRollout(button.dataset.skywriterRolloutResume, {}), 'pages.skywriter.upgrades.resumed');
  root.querySelectorAll('[data-skywriter-rollout-abort]').forEach((button) => {
    button.addEventListener('click', async () => {
      const ok = await confirmDialog({
        title: t('pages.skywriter.upgrades.abortTitle'),
        message: t('pages.skywriter.upgrades.abortMessage', { name: button.dataset.skywriterRolloutName || button.dataset.skywriterRolloutAbort }),
        confirmLabel: t('pages.skywriter.upgrades.abort'), variant: 'danger',
      });
      if (!ok) return;
      button.disabled = true;
      try {
        await dataSource.abortSkywriterRollout(button.dataset.skywriterRolloutAbort, { reason: 'Aborted from Upgrades page' });
        toast(t('pages.skywriter.upgrades.aborted'), { type: 'success', title: t('pages.skywriter.title') });
        await reload();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriter.upgrades.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    });
  });
  root.querySelectorAll('[data-skywriter-rollout-rollback]').forEach((button) => {
    button.addEventListener('click', async () => {
      const ok = await confirmDialog({
        title: t('pages.skywriter.upgrades.rollbackTitle'),
        message: t('pages.skywriter.upgrades.rollbackMessage', { name: button.dataset.skywriterRolloutName || button.dataset.skywriterRolloutRollback }),
        confirmLabel: t('pages.skywriter.upgrades.rollback'), variant: 'warning',
      });
      if (!ok) return;
      button.disabled = true;
      try {
        await dataSource.rollbackSkywriterRollout(button.dataset.skywriterRolloutRollback, { reason: 'Rollback requested from Skywriter UI' });
        toast(t('pages.skywriter.upgrades.rolledBack'), { type: 'success', title: t('pages.skywriter.title') });
        await reload();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriter.upgrades.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    });
  });
  root.querySelectorAll('[data-skywriter-rollout-delete]').forEach((button) => {
    button.addEventListener('click', async () => {
      const ok = await confirmDialog({
        title: t('pages.skywriter.upgrades.deleteTitle'),
        message: t('pages.skywriter.upgrades.deleteMessage', { name: button.dataset.skywriterRolloutName || button.dataset.skywriterRolloutDelete }),
        confirmLabel: t('pages.skywriter.delete'), variant: 'danger',
      });
      if (!ok) return;
      button.disabled = true;
      try {
        await dataSource.deleteSkywriterRollout(button.dataset.skywriterRolloutDelete);
        toast(t('pages.skywriter.upgrades.deleted'), { type: 'success', title: t('pages.skywriter.title') });
        if (typeof afterDelete === 'function') afterDelete();
        else await reload();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriter.upgrades.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    });
  });
}

async function renderUpgrades(shell) {
  const filters = { status: '', strategy: '', search: '' };
  const load = async () => {
    const data = await dataSource.listSkywriterRollouts(filters);
    const items = Array.isArray(data.items) ? data.items : [];
    const permissions = data.permissions || {};
    const canManage = Boolean(permissions.canManage);
    const statusOptions = Array.isArray(store.state.meta?.skywriterRolloutStatuses) ? store.state.meta.skywriterRolloutStatuses : [];
    const strategyOptions = Array.isArray(data.options?.strategies) ? data.options.strategies : (Array.isArray(store.state.meta?.skywriterUpgradeStrategies) ? store.state.meta.skywriterUpgradeStrategies : []);
    shell.setHeader({
      title: t('pages.skywriter.upgrades.title'),
      subtitle: t('pages.skywriter.upgrades.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-image-rollout><i class="bi bi-disc me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.upgrades.newImageRollout'))}</button><button type="button" class="btn btn-primary btn-sm" data-skywriter-create-config-rollout><i class="bi bi-sliders me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.upgrades.newConfigRollout'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-upgrades-page>
      <section class="tt-card mb-3" data-skywriter-rollout-filters>
        ${renderCardHead({ titleHtml: `<i class="bi bi-funnel me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.upgrades.filter'))}` })}
        <div class="tt-card-body">
          <form class="row g-2 align-items-end" data-skywriter-rollout-filter-form>
            <div class="col-md-5">
              <label class="form-label small mb-1" for="skywriter-rollout-search">${escapeHtml(t('pages.skywriter.upgrades.searchLabel'))}</label>
              <input class="form-control form-control-sm" id="skywriter-rollout-search" name="search" maxlength="160" value="${skywriterEscape(filters.search)}" placeholder="${escapeHtml(t('pages.skywriter.upgrades.searchPlaceholder'))}">
            </div>
            <div class="col-md-3">
              <label class="form-label small mb-1" for="skywriter-rollout-status-filter">${escapeHtml(t('pages.skywriter.colStatus'))}</label>
              <select class="form-select form-select-sm" id="skywriter-rollout-status-filter" name="status">
                <option value="">${escapeHtml(t('pages.skywriter.upgrades.allStatuses'))}</option>
                ${statusOptions.map((row) => `<option value="${skywriterEscape(row.id)}"${filters.status === row.id ? ' selected' : ''}>${skywriterEscape(rolloutStatusLabel(row.id, row.label))}</option>`).join('')}
              </select>
            </div>
            <div class="col-md-2">
              <label class="form-label small mb-1" for="skywriter-rollout-strategy-filter">${escapeHtml(t('pages.skywriter.upgrades.colStrategy'))}</label>
              <select class="form-select form-select-sm" id="skywriter-rollout-strategy-filter" name="strategy">
                <option value="">${escapeHtml(t('pages.skywriter.upgrades.allStrategies'))}</option>
                ${strategyOptions.map((row) => `<option value="${skywriterEscape(row.id)}"${filters.strategy === row.id ? ' selected' : ''}>${skywriterEscape(tOptional(`domain.skywriter.upgradeStrategy.${row.id}`) ?? row.label ?? row.id)}</option>`).join('')}
              </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
              <button type="submit" class="btn btn-outline-primary btn-sm">${escapeHtml(t('pages.skywriter.upgrades.applyFilters'))}</button>
              <button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-clear-rollout-filters>${escapeHtml(t('pages.skywriter.upgrades.clearFilters'))}</button>
            </div>
          </form>
        </div>
      </section>
      <section class="tt-card tt-table-card" data-skywriter-rollouts>
        ${renderCardHead({
          titleHtml: `<i class="bi bi-arrow-up-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.upgrades.title'))} (${items.length})`,
          subtitleHtml: escapeHtml(t('pages.skywriter.upgrades.listSubtitle')),
          actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-image-rollout-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.upgrades.newImageRollout'))}</button>` : '',
        })}
        <div class="tt-card-body">
          ${items.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-rollouts-table>
            <thead><tr>
              <th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.upgrades.colSource'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.upgrades.colStrategy'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
              <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.upgrades.colProgress'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.colCreated'))}</th>
              <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
            </tr></thead>
            <tbody>${items.map((rollout) => `<tr data-skywriter-rollout-row="${skywriterEscape(rollout.id || '')}">
              <td><a class="fw-semibold" href="#/skywriter/upgrades/${encodeURIComponent(rollout.id || '')}">${skywriterEscape(rollout.name || rollout.id || '')}</a><div class="small text-body-secondary tt-mono">${skywriterEscape(rollout.id || '')}</div></td>
              <td>${skywriterEscape(rollout.sourceName || rollout.sourceId || '-')}<div class="small text-body-secondary">${skywriterEscape(rollout.sourceType === 'host_image' ? t('pages.skywriter.upgrades.hostImage') : t('pages.skywriter.upgrades.hostConfig'))}</div></td>
              <td>${skywriterEscape(tOptional(`domain.skywriter.upgradeStrategy.${rollout.strategy}`) ?? rollout.strategyLabel ?? rollout.strategy ?? '-')}</td>
              <td>${rolloutStatusBadge(rollout.status, rollout.statusLabel)}${rollout.pausedReason ? `<div class="small text-body-secondary">${skywriterEscape(tOptional(`pages.skywriter.upgrades.reason.${rollout.pausedReason}`) ?? rollout.pausedReason)}</div>` : ''}${rollout.error ? `<div class="small text-danger">${skywriterEscape(rollout.error)}</div>` : ''}</td>
              <td class="text-end">${skywriterEscape(String(rollout.currentBatch ?? 0))}/${skywriterEscape(String(rollout.totalBatches ?? 0))}<div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.upgrades.countsShort', { success: String(rollout.successCount ?? 0), failed: String(rollout.failedCount ?? 0), rolledBack: String(rollout.rolledBackCount ?? 0) }))}</div></td>
              <td class="small text-body-secondary">${skywriterEscape(skywriterDate(rollout.createdAt))}</td>
              <td class="text-end text-nowrap"><a class="btn btn-outline-secondary btn-sm" href="#/skywriter/upgrades/${encodeURIComponent(rollout.id || '')}">${escapeHtml(t('pages.skywriter.viewDetails'))}</a> ${rolloutInlineActionsHtml(rollout, permissions)}</td>
            </tr>`).join('')}</tbody>
          </table></div>` : renderEmptyState({ icon: 'bi-arrow-up-circle', contentHtml: escapeHtml(t('pages.skywriter.upgrades.empty')), actionsHtml: canManage ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-create-image-rollout-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.upgrades.newImageRollout'))}</button>` : '' })}
        </div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.actionsEl.querySelector('[data-skywriter-create-image-rollout]')?.addEventListener('click', () => openRolloutModal('image', async (created) => {
      if (created?.id) window.location.hash = `#/skywriter/upgrades/${encodeURIComponent(created.id)}`; else await reload();
    }));
    shell.actionsEl.querySelector('[data-skywriter-create-config-rollout]')?.addEventListener('click', () => openRolloutModal('config', async (created) => {
      if (created?.id) window.location.hash = `#/skywriter/upgrades/${encodeURIComponent(created.id)}`; else await reload();
    }));
    shell.contentEl.querySelectorAll('[data-skywriter-create-image-rollout-card]').forEach((button) => button.addEventListener('click', () => openRolloutModal('image', async (created) => {
      if (created?.id) window.location.hash = `#/skywriter/upgrades/${encodeURIComponent(created.id)}`; else await reload();
    })));
    shell.contentEl.querySelector('[data-skywriter-rollout-filter-form]')?.addEventListener('submit', (event) => {
      event.preventDefault();
      const form = event.currentTarget;
      filters.search = String(form.elements.search?.value || '').trim();
      filters.status = String(form.elements.status?.value || '');
      filters.strategy = String(form.elements.strategy?.value || '');
      reload();
    });
    shell.contentEl.querySelector('[data-skywriter-clear-rollout-filters]')?.addEventListener('click', () => {
      filters.search = ''; filters.status = ''; filters.strategy = '';
      reload();
    });
    bindRolloutActions(shell.contentEl, reload);
  };
  const showLoadFailed = (error) => { shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.upgrades.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); };
  try { await load(); } catch (error) { if (errorStatus(error) === 403) throw error; shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.upgrades.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); }
}

function rolloutPreflightHtml(preflight) {
  const checks = Array.isArray(preflight) ? preflight : [];
  if (!checks.length) return renderEmptyState({ icon: 'bi-shield-check', contentHtml: escapeHtml(t('pages.skywriter.upgrades.noPreflight')) });
  return `<div class="list-group list-group-flush" data-skywriter-rollout-preflight>${checks.map((check) => `<div class="list-group-item px-0 py-2 d-flex justify-content-between gap-3 align-items-start" data-skywriter-rollout-preflight-check="${skywriterEscape(check.check || '')}">
    <div class="small">${skywriterEscape(check.message || check.check || '')}</div>
    ${badge(check.status === 'ok' ? t('pages.skywriter.upgrades.preflightOk') : t('pages.skywriter.upgrades.preflightFailed'), check.status === 'ok' ? 'success' : 'danger')}
  </div>`).join('')}</div>`;
}

function rolloutHostsTableHtml(hosts) {
  const rows = Array.isArray(hosts) ? hosts : [];
  if (!rows.length) return renderEmptyState({ icon: 'bi-hdd-rack', contentHtml: escapeHtml(t('pages.skywriter.upgrades.noHosts')) });
  return `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-rollout-hosts-table>
    <thead><tr>
      <th scope="col">${escapeHtml(t('pages.skywriter.upgrades.colHost'))}</th>
      <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.upgrades.colBatch'))}</th>
      <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
      <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.upgrades.colAttempts'))}</th>
      <th scope="col">${escapeHtml(t('pages.skywriter.upgrades.colOperation'))}</th>
      <th scope="col">${escapeHtml(t('pages.skywriter.site.lastError'))}</th>
    </tr></thead>
    <tbody>${rows.map((row) => `<tr data-skywriter-rollout-host-row="${skywriterEscape(row.hostId || '')}">
      <td><a class="fw-semibold" href="#/skywriter/hosts/${encodeURIComponent(row.hostId || '')}">${skywriterEscape(row.hostName || row.hostId || '-')}</a><div class="small text-body-secondary tt-mono">${skywriterEscape(row.hostId || '')}</div></td>
      <td class="text-end">${skywriterEscape(String(Number(row.batch ?? 0) + 1))}</td>
      <td>${skywriterStatusBadge(row.status || 'pending', tOptional(`pages.skywriter.upgrades.hostStatus.${row.status || 'pending'}`) ?? undefined)}</td>
      <td class="text-end">${skywriterEscape(String(row.attempts ?? 0))}</td>
      <td>${row.operationId ? `<a class="small" href="#/skywriter/operations/${encodeURIComponent(row.operationId)}">${skywriterEscape(row.operationTypeLabel || skywriterOperationLabel(row) || row.operationId)}</a>${row.operationTypeLabel || row.operationType ? ` <span class="text-body-secondary tt-mono">${skywriterEscape(row.operationId)}</span>` : ''}` : '-'}</td>
      <td class="small text-danger">${skywriterEscape(row.error || '-')}</td>
    </tr>`).join('')}</tbody>
  </table></div>`;
}

function rolloutBatchesTableHtml(batches) {
  const rows = Array.isArray(batches) ? batches : [];
  if (!rows.length) return renderEmptyState({ icon: 'bi-layers', contentHtml: escapeHtml(t('pages.skywriter.upgrades.noBatches')) });
  return `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-rollout-batches-table>
    <thead><tr>
      <th scope="col">${escapeHtml(t('pages.skywriter.upgrades.colBatch'))}</th>
      <th scope="col">${escapeHtml(t('pages.skywriter.upgrades.colTargets'))}</th>
      <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
      <th scope="col">${escapeHtml(t('pages.skywriter.upgrades.colPlan'))}</th>
    </tr></thead>
    <tbody>${rows.map((batch) => `<tr data-skywriter-rollout-batch-row="${skywriterEscape(String(batch.index ?? ''))}">
      <td>${skywriterEscape(String(Number(batch.index ?? 0) + 1))}</td>
      <td class="small">${skywriterEscape((Array.isArray(batch.hostNames) && batch.hostNames.length ? batch.hostNames : (Array.isArray(batch.hostIds) ? batch.hostIds : [])).join(', ') || '-')}</td>
      <td>${skywriterStatusBadge(batch.status || 'pending', tOptional(`pages.skywriter.upgrades.batchStatus.${batch.status || 'pending'}`) ?? undefined)}</td>
      <td>${batch.planId ? `<a class="small" href="#/skywriter/plans/${encodeURIComponent(batch.planId)}">${skywriterEscape(batch.planTypeLabel || batch.planId)}</a>${batch.planTypeLabel ? `<div class="small text-body-secondary tt-mono">${skywriterEscape(batch.planId)}</div>` : ''}` : '-'}</td>
    </tr>`).join('')}</tbody>
  </table></div>`;
}

async function renderRolloutDetail(shell, rolloutId) {
  const load = async () => {
    const rollout = await dataSource.getSkywriterRollout(rolloutId);
    const access = rolloutAccessFor({}, rollout);
    const status = String(rollout.status || '');
    const pausedReason = String(rollout.pausedReason || '');
    const canApprove = access.approve && (status === 'awaiting_approval' || (status === 'paused' && pausedReason === 'batch_approval'));
    const canPause = access.pause && ['planned', 'running'].includes(status);
    const canResume = access.resume && status === 'paused' && pausedReason !== 'batch_approval';
    const canAbort = access.abort && ['planned', 'running', 'paused', 'awaiting_approval'].includes(status);
    const canRollback = access.rollback && ['succeeded', 'failed', 'paused'].includes(status);
    const canDelete = access.delete && !['running', 'paused', 'awaiting_approval', 'rolling_back'].includes(status);
    const strategyLabel = tOptional(`domain.skywriter.upgradeStrategy.${rollout.strategy}`) ?? rollout.strategyLabel ?? rollout.strategy ?? '-';
    shell.setHeader({
      title: `${t('pages.skywriter.upgrades.detailTitle')}: ${rollout.name || rollout.id || ''}`,
      subtitle: t('pages.skywriter.upgrades.subtitle'),
      actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/skywriter/upgrades">${escapeHtml(t('pages.skywriter.upgrades.backToUpgrades'))}</a>
        <button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>
        ${canApprove ? `<button type="button" class="btn btn-outline-success btn-sm" data-skywriter-rollout-approve="${skywriterEscape(rollout.id)}">${escapeHtml(t('pages.skywriter.upgrades.approve'))}</button>` : ''}
        ${canPause ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-rollout-pause="${skywriterEscape(rollout.id)}">${escapeHtml(t('pages.skywriter.upgrades.pause'))}</button>` : ''}
        ${canResume ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-rollout-resume="${skywriterEscape(rollout.id)}">${escapeHtml(t('pages.skywriter.upgrades.resume'))}</button>` : ''}
        ${canRollback ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-rollout-rollback="${skywriterEscape(rollout.id)}" data-skywriter-rollout-name="${skywriterEscape(rollout.name || rollout.id || '')}">${escapeHtml(t('pages.skywriter.upgrades.rollback'))}</button>` : ''}
        ${canAbort ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-rollout-abort="${skywriterEscape(rollout.id)}" data-skywriter-rollout-name="${skywriterEscape(rollout.name || rollout.id || '')}">${escapeHtml(t('pages.skywriter.upgrades.abort'))}</button>` : ''}
        ${canDelete ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-rollout-delete="${skywriterEscape(rollout.id)}" data-skywriter-rollout-name="${skywriterEscape(rollout.name || rollout.id || '')}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-rollout-detail="${skywriterEscape(rollout.id || '')}">
      <div class="row g-3 mb-3">
        <div class="col-lg-7">
          <section class="tt-card h-100" data-skywriter-rollout-summary>
            ${renderCardHead({ titleHtml: `<i class="bi bi-arrow-up-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.upgrades.summary'))}` })}
            <div class="tt-card-body">
              <dl class="row small mb-0">
                <dt class="col-4">${escapeHtml(t('pages.skywriter.colStatus'))}</dt><dd class="col-8">${rolloutStatusBadge(rollout.status, rollout.statusLabel)}${pausedReason ? ` <span class="small text-body-secondary">${skywriterEscape(tOptional(`pages.skywriter.upgrades.reason.${pausedReason}`) ?? pausedReason)}</span>` : ''}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.upgrades.colSource'))}</dt><dd class="col-8">${skywriterEscape(rollout.sourceName || rollout.sourceId || '-')} <span class="small text-body-secondary">(${skywriterEscape(rollout.sourceType === 'host_image' ? t('pages.skywriter.upgrades.hostImage') : t('pages.skywriter.upgrades.hostConfig'))})</span></dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.upgrades.colTargetImage'))}</dt><dd class="col-8">${skywriterEscape(rollout.targetImageName || rollout.targetImageId || '-')}</dd>
                ${rollout.targetHostConfigName ? `<dt class="col-4">${escapeHtml(t('pages.skywriter.upgrades.colTargetConfig'))}</dt><dd class="col-8">${skywriterEscape(rollout.targetHostConfigName)}</dd>` : ''}
                <dt class="col-4">${escapeHtml(t('pages.skywriter.upgrades.colStrategy'))}</dt><dd class="col-8">${skywriterEscape(strategyLabel)} · ${skywriterEscape(tOptional(`domain.skywriter.rolloutScope.${rollout.scope}`) ?? (rollout.scope || '-'))} · ${skywriterEscape(tOptional(`domain.skywriter.rolloutOrdering.${rollout.ordering}`) ?? (rollout.orderingLabel ?? rollout.ordering ?? '-'))}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.colSite'))}</dt><dd class="col-8">${skywriterSiteHtml(rollout.siteId, rollout.siteName)}${rollout.clusterId || rollout.clusterName ? ` / ${skywriterEscape(rollout.clusterName || rollout.clusterId)}` : ''}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.upgrades.limits'))}</dt><dd class="col-8">${escapeHtml(t('pages.skywriter.upgrades.limitsValue', { batch: String(rollout.batchSize ?? 1), canary: String(rollout.canaryCount ?? 1), concurrent: String(rollout.maxConcurrent ?? 1), unavailable: String(rollout.maxUnavailable ?? 1) }))}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.upgrades.thresholds'))}</dt><dd class="col-8">${escapeHtml(t('pages.skywriter.upgrades.thresholdsValue', { count: String(rollout.failureThresholdCount ?? 0), percent: String(rollout.failureThresholdPercent ?? 0), grace: String(rollout.healthCheckGraceSeconds ?? 30) }))}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.upgrades.drain'))}</dt><dd class="col-8">${rollout.drain ? `${escapeHtml(tOptional(`domain.skywriter.drainPolicy.${rollout.drainPolicy}`) ?? rollout.drainPolicyLabel ?? rollout.drainPolicy ?? '')} / ${skywriterEscape(tOptional(`domain.skywriter.migrationMode.${rollout.drainMode}`) ?? (rollout.drainMode || ''))}` : escapeHtml(t('pages.skywriter.upgrades.no'))}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.upgrades.gates'))}</dt><dd class="col-8">${rollout.requireApproval ? badge(t('pages.skywriter.upgrades.approvalRequired'), 'warning') : ''}${rollout.batchApproval ? badge(t('pages.skywriter.upgrades.batchApproval'), 'warning') : ''}${rollout.rollbackOnFailure ? badge(t('pages.skywriter.upgrades.rollbackOnFailure'), 'info') : ''}${!rollout.requireApproval && !rollout.batchApproval && !rollout.rollbackOnFailure ? escapeHtml(t('pages.skywriter.upgrades.no')) : ''}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.upgrades.colPlan'))}</dt><dd class="col-8">${rollout.planId ? `<a class="small" href="#/skywriter/plans/${encodeURIComponent(rollout.planId)}">${skywriterEscape(rollout.currentPlanTypeLabel || rollout.planId)}</a>${rollout.currentPlanTypeLabel ? `<div class="small text-body-secondary tt-mono">${skywriterEscape(rollout.planId)}</div>` : ''}${rollout.currentPlanStatus ? ` ${badge(rollout.currentPlanStatus, skywriterStatusTone(rollout.currentPlanStatus))}` : ''}` : '-'}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.site.lastError'))}</dt><dd class="col-8 text-danger">${skywriterEscape(rollout.error || '-')}</dd>
                <dt class="col-4">${escapeHtml(t('pages.skywriter.colCreated'))}</dt><dd class="col-8">${skywriterEscape(skywriterDate(rollout.createdAt))}${rollout.requestedByName ? ` · ${skywriterEscape(rollout.requestedByName)}` : ''}</dd>
              </dl>
            </div>
          </section>
        </div>
        <div class="col-lg-5">
          <section class="tt-card h-100" data-skywriter-rollout-progress>
            ${renderCardHead({ titleHtml: `<i class="bi bi-graph-up me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.upgrades.progressTitle'))}` })}
            <div class="tt-card-body">
              <div class="d-flex justify-content-between small mb-1"><span>${escapeHtml(t('pages.skywriter.upgrades.batchProgress', { current: String(rollout.currentBatch ?? 0), total: String(rollout.totalBatches ?? 0) }))}</span><span>${skywriterEscape(String((rollout.hostIds || []).length))} ${escapeHtml(t('pages.skywriter.upgrades.colTargets'))}</span></div>
              <div class="progress mb-3" role="progressbar" aria-label="${escapeHtml(t('pages.skywriter.upgrades.progressTitle'))}" aria-valuenow="${skywriterEscape(String(rollout.totalBatches ? Math.round((Number(rollout.currentBatch || 0) / Number(rollout.totalBatches)) * 100) : 0))}" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width:${rollout.totalBatches ? Math.min(100, Math.round((Number(rollout.currentBatch || 0) / Number(rollout.totalBatches)) * 100)) : 0}%"></div></div>
              <dl class="row small mb-0">
                <dt class="col-6">${escapeHtml(t('pages.skywriter.upgrades.successful'))}</dt><dd class="col-6">${skywriterEscape(String(rollout.successCount ?? 0))}</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.upgrades.failed'))}</dt><dd class="col-6">${skywriterEscape(String(rollout.failedCount ?? 0))}</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.upgrades.rolledBackCount'))}</dt><dd class="col-6">${skywriterEscape(String(rollout.rolledBackCount ?? 0))}</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.upgrades.startedAt'))}</dt><dd class="col-6">${skywriterEscape(skywriterDate(rollout.startedAt))}</dd>
                <dt class="col-6">${escapeHtml(t('pages.skywriter.upgrades.completedAt'))}</dt><dd class="col-6">${skywriterEscape(skywriterDate(rollout.completedAt))}</dd>
              </dl>
            </div>
          </section>
        </div>
      </div>
      <section class="tt-card mb-3" data-skywriter-rollout-preflight-card>
        ${renderCardHead({ titleHtml: `<i class="bi bi-shield-check me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.upgrades.preflightTitle'))}` })}
        <div class="tt-card-body">${rolloutPreflightHtml(rollout.preflight)}</div>
      </section>
      <div class="row g-3 mb-3">
        <div class="col-lg-5">
          <section class="tt-card h-100" data-skywriter-rollout-batches>
            ${renderCardHead({ titleHtml: `<i class="bi bi-layers me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.upgrades.batchesTitle'))} (${Array.isArray(rollout.batches) ? rollout.batches.length : 0})` })}
            <div class="tt-card-body">${rolloutBatchesTableHtml(rollout.batches)}</div>
          </section>
        </div>
        <div class="col-lg-7">
          <section class="tt-card h-100" data-skywriter-rollout-hosts>
            ${renderCardHead({ titleHtml: `<i class="bi bi-hdd-rack me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.upgrades.hostsTitle'))} (${Array.isArray(rollout.hosts) ? rollout.hosts.length : 0})` })}
            <div class="tt-card-body">${rolloutHostsTableHtml(rollout.hosts)}</div>
          </section>
        </div>
      </div>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    bindRolloutActions(shell.actionsEl, reload, () => { window.location.hash = '#/skywriter/upgrades'; });
  };
  const showLoadFailed = (error) => { shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.upgrades.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); };
  try { await load(); } catch (error) { if (errorStatus(error) === 403) throw error; shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.upgrades.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); }
}

function recoveryDomainLabel(prefix, value, fallback = '') {
  const translated = value ? tOptional(`domain.skywriter.${prefix}.${value}`) : null;
  return translated ?? (fallback || skywriterStateLabel(value));
}

function recoveryLines(value) {
  if (Array.isArray(value)) return value.map((item) => String(item).trim()).filter(Boolean);
  return String(value || '').split(/\r?\n|,/).map((item) => item.trim()).filter(Boolean);
}

function backupPolicyModalValues(policy = null) {
  if (!policy) {
    return {
      name: '', description: '', scope: 'tenant', scopeId: '', siteId: '',
      resourceTypes: ['virtual_machines', 'volumes'], schedule: 'daily', retentionDays: 14,
      destinationProvider: 'local_mock', destinationRef: '', secretRefId: '', encryptionKeyRef: '',
      immutable: true, offsite: false, active: true,
    };
  }
  return {
    name: policy.name || '', description: policy.description || '', scope: policy.scope || 'tenant',
    scopeId: policy.scopeId || '', siteId: policy.siteId || '',
    resourceTypes: Array.isArray(policy.resourceTypes) ? policy.resourceTypes : [],
    schedule: policy.schedule || 'daily', retentionDays: policy.retentionDays ?? 14,
    destinationProvider: policy.destinationProvider || 'local_mock', destinationRef: policy.destinationRef || '',
    secretRefId: policy.secretRefId || '', encryptionKeyRef: policy.encryptionKeyRef || '',
    immutable: policy.immutable !== false, offsite: policy.offsite === true, active: policy.active !== false,
  };
}

async function openBackupPolicyModal(policy = null, done = null) {
  try {
    const result = await openFormModal({
      title: t(policy ? 'pages.skywriter.backups.editBackupPolicy' : 'pages.skywriter.backups.createBackupPolicy'),
      formName: 'skywriter_backup_policy',
      values: backupPolicyModalValues(policy),
      submitLabel: t('pages.skywriter.backups.saveBackupPolicy'),
      onSubmit: async (payload) => {
        const body = {
          name: String(payload.name || '').trim(), description: String(payload.description || '').trim(),
          scope: payload.scope || 'tenant', scopeId: String(payload.scopeId || '').trim(), siteId: payload.siteId || '',
          resourceTypes: Array.isArray(payload.resourceTypes) ? payload.resourceTypes : [],
          schedule: payload.schedule || 'daily', retentionDays: Number(payload.retentionDays ?? 14),
          destinationProvider: payload.destinationProvider || 'local_mock', destinationRef: String(payload.destinationRef || '').trim(),
          secretRefId: payload.secretRefId || '', encryptionKeyRef: String(payload.encryptionKeyRef || '').trim(),
          immutable: Boolean(payload.immutable), offsite: Boolean(payload.offsite), active: Boolean(payload.active),
        };
        return policy ? dataSource.updateSkywriterBackupPolicy(policy.id, body) : dataSource.createSkywriterBackupPolicy(body);
      },
    });
    if (!result) return;
    toast(t(policy ? 'pages.skywriter.backups.backupPolicyUpdated' : 'pages.skywriter.backups.backupPolicyCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.backups.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

function replicationPolicyModalValues(policy = null) {
  if (!policy) {
    return {
      name: '', description: '', scope: 'tenant', scopeId: '', sourceSiteId: '', targetSiteIds: [],
      resourceTypes: ['virtual_machines', 'volumes'], mode: 'async', direction: 'one_way',
      rpoSeconds: 900, batchSize: 10, maxConcurrent: 2, active: true,
    };
  }
  return {
    name: policy.name || '', description: policy.description || '', scope: policy.scope || 'tenant',
    scopeId: policy.scopeId || '', sourceSiteId: policy.sourceSiteId || '',
    targetSiteIds: Array.isArray(policy.targetSiteIds) ? policy.targetSiteIds : [],
    resourceTypes: Array.isArray(policy.resourceTypes) ? policy.resourceTypes : [],
    mode: policy.mode || 'async', direction: policy.direction || 'one_way', rpoSeconds: policy.rpoSeconds ?? 900,
    batchSize: policy.batchSize ?? 10, maxConcurrent: policy.maxConcurrent ?? 2, active: policy.active !== false,
  };
}

async function openReplicationPolicyModal(policy = null, done = null) {
  try {
    const result = await openFormModal({
      title: t(policy ? 'pages.skywriter.backups.editReplicationPolicy' : 'pages.skywriter.backups.createReplicationPolicy'),
      formName: 'skywriter_replication_policy',
      values: replicationPolicyModalValues(policy),
      submitLabel: t('pages.skywriter.backups.saveReplicationPolicy'),
      onSubmit: async (payload) => {
        const body = {
          name: String(payload.name || '').trim(), description: String(payload.description || '').trim(),
          scope: payload.scope || 'tenant', scopeId: String(payload.scopeId || '').trim(),
          sourceSiteId: payload.sourceSiteId || '', targetSiteIds: Array.isArray(payload.targetSiteIds) ? payload.targetSiteIds : [],
          resourceTypes: Array.isArray(payload.resourceTypes) ? payload.resourceTypes : [],
          mode: payload.mode || 'async', direction: payload.direction || 'one_way',
          rpoSeconds: Number(payload.rpoSeconds ?? 900), batchSize: Number(payload.batchSize ?? 10),
          maxConcurrent: Number(payload.maxConcurrent ?? 2), active: Boolean(payload.active),
        };
        return policy ? dataSource.updateSkywriterReplicationPolicy(policy.id, body) : dataSource.createSkywriterReplicationPolicy(body);
      },
    });
    if (!result) return;
    toast(t(policy ? 'pages.skywriter.backups.replicationPolicyUpdated' : 'pages.skywriter.backups.replicationPolicyCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.backups.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

function recoveryActionToast(result, successKey, failureKey) {
  const run = result?.run || {};
  const failed = ['failed', 'partial', 'blocked'].includes(String(run.status || ''));
  if (failed) {
    toast(run.error || t(failureKey), { type: 'danger', title: t('pages.skywriter.title') });
    return false;
  }
  if (String(run.status || '') === 'awaiting_approval') {
    toast(t('pages.skywriter.recovery.awaitingApproval'), { type: 'info', title: t('pages.skywriter.title') });
    return true;
  }
  toast(t(successKey), { type: 'success', title: t('pages.skywriter.title') });
  return true;
}

async function renderBackups(shell) {
  const load = async () => {
    const [backupResult, replicationResult, pointResult] = await Promise.allSettled([
      dataSource.listSkywriterBackupPolicies({}),
      dataSource.listSkywriterReplicationPolicies({}),
      dataSource.listSkywriterRestorePoints({}),
    ]);
    if (backupResult.status === 'rejected') throw backupResult.reason;
    const backupData = backupResult.value || {};
    const policies = Array.isArray(backupData.items) ? backupData.items : [];
    const replicationData = replicationResult.status === 'fulfilled' ? (replicationResult.value || {}) : {};
    const replicationPolicies = Array.isArray(replicationData.items) ? replicationData.items : [];
    const pointData = pointResult.status === 'fulfilled' ? (pointResult.value || {}) : {};
    const restorePoints = Array.isArray(pointData.items) ? pointData.items : [];
    const backupPerms = backupData.permissions || {};
    const replicationPerms = replicationData.permissions || {};
    const pointPerms = pointData.permissions || {};
    const canManageBackup = Boolean(backupPerms.canManage);
    const canBackup = Boolean(backupPerms.canBackup || backupPerms.canManage);
    const canManageReplication = Boolean(replicationPerms.canManage);
    const canSync = Boolean(replicationPerms.canSync || replicationPerms.canManage);
    const canVerify = Boolean(pointPerms.canVerify);
    shell.setHeader({
      title: t('pages.skywriter.backups.title'),
      subtitle: t('pages.skywriter.backups.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${canManageBackup ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-backup-policy><i class="bi bi-cloud-arrow-up me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.backups.createBackupPolicy'))}</button>` : ''}${canManageReplication ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-create-replication-policy><i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.backups.createReplicationPolicy'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-backups-page>
      <section class="tt-card tt-table-card mb-3" data-skywriter-backup-policies>
        ${renderCardHead({
          titleHtml: `<i class="bi bi-cloud-arrow-up me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.backups.backupPoliciesTitle'))} (${policies.length})`,
          subtitleHtml: escapeHtml(t('pages.skywriter.backups.backupPoliciesSubtitle')),
          actionsHtml: canManageBackup ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-backup-policy-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.backups.createBackupPolicy'))}</button>` : '',
        })}
        <div class="tt-card-body">${policies.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-backup-policies-table>
          <thead><tr>
            <th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.backups.colScope'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.backups.colSchedule'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.backups.colDestination'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
            <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
          </tr></thead>
          <tbody>${policies.map((policy) => {
            const access = policy.access || {};
            const canEdit = access.update === true || canManageBackup;
            const canDelete = access.delete === true || canManageBackup;
            const canRun = access.backup === true || canBackup;
            return `<tr data-skywriter-backup-policy-row="${skywriterEscape(policy.id)}">
              <td><span class="fw-semibold">${skywriterEscape(policy.name)}</span><div class="small text-body-secondary tt-mono">${skywriterEscape(policy.id)}</div>${policy.description ? `<div class="small text-body-secondary">${skywriterEscape(policy.description)}</div>` : ''}</td>
              <td>${skywriterEscape(tOptional(`domain.skywriter.backupPolicyScope.${policy.scope}`) ?? policy.scopeLabel ?? policy.scope)}${policy.siteName ? `<div class="small text-body-secondary">${skywriterEscape(policy.siteName)}</div>` : ''}</td>
              <td>${skywriterEscape(tOptional(`domain.skywriter.backupSchedule.${policy.schedule}`) ?? policy.scheduleLabel ?? policy.schedule)}<div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.backups.retentionValue', { days: String(policy.retentionDays ?? 0) }))}</div></td>
              <td>${skywriterEscape(tOptional(`domain.skywriter.backupDestination.${policy.destinationProvider}`) ?? policy.destinationProviderLabel ?? policy.destinationProvider)}${policy.destinationRef ? `<div class="small text-body-secondary tt-mono">${skywriterEscape(policy.destinationRef)}</div>` : ''}<div>${policy.immutable ? badge(t('pages.skywriter.backups.immutable'), 'info') : ''} ${policy.offsite ? badge(t('pages.skywriter.backups.offsite'), 'secondary') : ''}</div></td>
              <td>${policy.active ? badge(t('pages.skywriter.enabled'), 'success') : badge(t('pages.skywriter.backups.paused'), 'secondary')}${policy.lastRunStatus ? `<div class="small">${badge(policy.lastRunStatus, skywriterStatusTone(policy.lastRunStatus))}</div>` : ''}<div class="small text-body-secondary">${skywriterEscape(skywriterDate(policy.lastRunAt))}</div></td>
              <td class="text-end text-nowrap">
                ${canRun ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-run-backup-policy="${skywriterEscape(policy.id)}">${escapeHtml(t('pages.skywriter.backups.runBackup'))}</button>` : ''}
                ${canEdit ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-edit-backup-policy="${skywriterEscape(policy.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button>` : ''}
                ${canDelete ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-backup-policy="${skywriterEscape(policy.id)}" data-skywriter-policy-name="${skywriterEscape(policy.name || policy.id)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
              </td>
            </tr>`;
          }).join('')}</tbody>
        </table></div>` : renderEmptyState({ icon: 'bi-cloud-arrow-up', contentHtml: escapeHtml(t('pages.skywriter.backups.noBackupPolicies')) })}</div>
      </section>
      <section class="tt-card tt-table-card mb-3" data-skywriter-replication-policies>
        ${renderCardHead({
          titleHtml: `<i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.backups.replicationPoliciesTitle'))} (${replicationPolicies.length})`,
          subtitleHtml: escapeHtml(t('pages.skywriter.backups.replicationPoliciesSubtitle')),
          actionsHtml: canManageReplication ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-replication-policy-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.backups.createReplicationPolicy'))}</button>` : '',
        })}
        <div class="tt-card-body">${replicationPolicies.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-replication-policies-table>
          <thead><tr>
            <th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.backups.colSites'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.backups.colMode'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.backups.colRpoLAG'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
            <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
          </tr></thead>
          <tbody>${replicationPolicies.map((policy) => {
            const access = policy.access || {};
            const canEdit = access.update === true || canManageReplication;
            const canDelete = access.delete === true || canManageReplication;
            const canRun = access.sync === true || canSync;
            return `<tr data-skywriter-replication-policy-row="${skywriterEscape(policy.id)}">
              <td><span class="fw-semibold">${skywriterEscape(policy.name)}</span><div class="small text-body-secondary tt-mono">${skywriterEscape(policy.id)}</div></td>
              <td>${skywriterEscape(policy.sourceSiteName || policy.sourceSiteId)} <i class="bi bi-arrow-right mx-1" aria-hidden="true"></i> ${skywriterEscape((policy.targetSiteNames || policy.targetSiteIds || []).join(', '))}</td>
              <td>${skywriterEscape(tOptional(`domain.skywriter.replicationMode.${policy.mode}`) ?? policy.modeLabel ?? policy.mode)}<div class="small text-body-secondary">${skywriterEscape(tOptional(`domain.skywriter.replicationDirection.${policy.direction}`) ?? policy.directionLabel ?? policy.direction)}</div></td>
              <td>${escapeHtml(t('pages.skywriter.backups.rpoSeconds', { seconds: String(policy.rpoSeconds ?? 0) }))}<div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.backups.lagSeconds', { seconds: String(policy.lastLagSeconds ?? 0) }))}</div></td>
              <td>${skywriterStatusBadge(policy.status || 'pending', tOptional(`domain.skywriter.replicationState.${policy.status}`) ?? policy.statusLabel)}${policy.active ? '' : ` ${badge(t('pages.skywriter.backups.paused'), 'secondary')}`}<div class="small text-body-secondary">${skywriterEscape(skywriterDate(policy.lastSyncAt))}</div></td>
              <td class="text-end text-nowrap">
                ${canRun ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-sync-replication-policy="${skywriterEscape(policy.id)}">${escapeHtml(t('pages.skywriter.backups.syncReplication'))}</button>` : ''}
                ${canEdit ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-edit-replication-policy="${skywriterEscape(policy.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button>` : ''}
                ${canDelete ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-replication-policy="${skywriterEscape(policy.id)}" data-skywriter-policy-name="${skywriterEscape(policy.name || policy.id)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
              </td>
            </tr>`;
          }).join('')}</tbody>
        </table></div>` : renderEmptyState({ icon: 'bi-arrow-repeat', contentHtml: escapeHtml(t('pages.skywriter.backups.noReplicationPolicies')) })}</div>
      </section>
      <section class="tt-card tt-table-card" data-skywriter-restore-points>
        ${renderCardHead({ titleHtml: `<i class="bi bi-record-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.backups.restorePointsTitle'))} (${restorePoints.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.backups.restorePointsSubtitle')) })}
        <div class="tt-card-body">${restorePoints.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-restore-points-table>
          <thead><tr>
            <th scope="col">${escapeHtml(t('pages.skywriter.backups.colRestorePoint'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.backups.colPolicy'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.backups.colChecksum'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.backups.colExpires'))}</th>
            <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
          </tr></thead>
          <tbody>${restorePoints.map((point) => {
            const access = point.access || {};
            const canVerifyPoint = access.verify === true || canVerify;
            const canDeletePoint = access.delete === true || canManageBackup;
            return `<tr data-skywriter-restore-point-row="${skywriterEscape(point.id)}">
              <td><span class="fw-semibold">${skywriterEscape(point.displayName || point.id)}</span><div class="small text-body-secondary">${skywriterEscape(point.siteName || point.siteId || '-')}</div>${point.displayName ? `<div class="small text-body-secondary tt-mono">${skywriterEscape(point.id)}</div>` : ''}</td>
              <td>${skywriterEscape(point.backupPolicyName || point.backupPolicyId || '-')}</td>
              <td class="small tt-mono" title="${skywriterEscape(point.manifestChecksum || '')}">${skywriterEscape((point.manifestChecksum || '-').slice(0, 16))}${point.manifestChecksum ? '…' : ''}<div class="text-body-secondary">${skywriterEscape(String(point.sizeBytes ?? 0))} B</div></td>
              <td>${skywriterStatusBadge(point.verificationStatus || 'unverified', tOptional(`domain.skywriter.restorePointVerificationState.${point.verificationStatus}`) ?? point.verificationStatusLabel)}${point.error ? `<div class="small text-danger">${skywriterEscape(point.error)}</div>` : ''}</td>
              <td class="small">${point.expired ? badge(t('pages.skywriter.backups.expired'), 'danger') : skywriterEscape(skywriterDate(point.expiresAt))}${point.verifiedAt ? `<div class="text-body-secondary">${escapeHtml(t('pages.skywriter.backups.verifiedAt', { time: skywriterDate(point.verifiedAt) }))}</div>` : ''}</td>
              <td class="text-end text-nowrap">
                ${canVerifyPoint ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-verify-restore-point="${skywriterEscape(point.id)}">${escapeHtml(t('pages.skywriter.backups.verifyRestorePoint'))}</button>` : ''}
                ${canDeletePoint ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-restore-point="${skywriterEscape(point.id)}" data-skywriter-policy-name="${skywriterEscape(point.id)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
              </td>
            </tr>`;
          }).join('')}</tbody>
        </table></div>` : renderEmptyState({ icon: 'bi-record-circle', contentHtml: escapeHtml(t('pages.skywriter.backups.noRestorePoints')) })}</div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    [shell.actionsEl.querySelector('[data-skywriter-create-backup-policy]'), shell.contentEl.querySelector('[data-skywriter-create-backup-policy-card]')].filter(Boolean).forEach((button) => button.addEventListener('click', () => openBackupPolicyModal(null, reload)));
    [shell.actionsEl.querySelector('[data-skywriter-create-replication-policy]'), shell.contentEl.querySelector('[data-skywriter-create-replication-policy-card]')].filter(Boolean).forEach((button) => button.addEventListener('click', () => openReplicationPolicyModal(null, reload)));
    shell.contentEl.querySelectorAll('[data-skywriter-edit-backup-policy]').forEach((button) => {
      const policy = policies.find((row) => row.id === button.dataset.skywriterEditBackupPolicy);
      if (policy) button.addEventListener('click', () => openBackupPolicyModal(policy, reload));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-edit-replication-policy]').forEach((button) => {
      const policy = replicationPolicies.find((row) => row.id === button.dataset.skywriterEditReplicationPolicy);
      if (policy) button.addEventListener('click', () => openReplicationPolicyModal(policy, reload));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-run-backup-policy]').forEach((button) => button.addEventListener('click', async () => {
      button.disabled = true;
      try {
        const result = await dataSource.runSkywriterBackupPolicy(button.dataset.skywriterRunBackupPolicy, {});
        recoveryActionToast(result, 'pages.skywriter.backups.backupCompleted', 'pages.skywriter.backups.backupFailed');
        await reload();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriter.backups.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    }));
    shell.contentEl.querySelectorAll('[data-skywriter-sync-replication-policy]').forEach((button) => button.addEventListener('click', async () => {
      button.disabled = true;
      try {
        const result = await dataSource.syncSkywriterReplicationPolicy(button.dataset.skywriterSyncReplicationPolicy, {});
        recoveryActionToast(result, 'pages.skywriter.backups.replicationSynced', 'pages.skywriter.backups.replicationSyncFailed');
        await reload();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriter.backups.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    }));
    shell.contentEl.querySelectorAll('[data-skywriter-verify-restore-point]').forEach((button) => button.addEventListener('click', async () => {
      button.disabled = true;
      try {
        const result = await dataSource.verifySkywriterRestorePoint(button.dataset.skywriterVerifyRestorePoint, {});
        recoveryActionToast(result, 'pages.skywriter.backups.restorePointVerified', 'pages.skywriter.backups.restorePointVerifyFailed');
        await reload();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriter.backups.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
        await reload();
      }
    }));
    const deleteWithConfirm = (selector, dataKey, titleKey, messageKey, action, toastKey) => {
      shell.contentEl.querySelectorAll(selector).forEach((button) => button.addEventListener('click', async () => {
        const ok = await confirmDialog({
          title: t(titleKey), message: t(messageKey, { name: button.dataset.skywriterPolicyName || button.dataset[dataKey] }),
          confirmLabel: t('pages.skywriter.delete'), variant: 'danger',
        });
        if (!ok) return;
        button.disabled = true;
        try {
          await action(button.dataset[dataKey]);
          toast(t(toastKey), { type: 'success', title: t('pages.skywriter.title') });
          await reload();
        } catch (error) {
          button.disabled = false;
          toast(error?.message || t('pages.skywriter.backups.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
        }
      }));
    };
    deleteWithConfirm('[data-skywriter-delete-backup-policy]', 'skywriterDeleteBackupPolicy', 'pages.skywriter.backups.deleteBackupPolicyTitle', 'pages.skywriter.backups.deleteBackupPolicyMessage', (id) => dataSource.deleteSkywriterBackupPolicy(id), 'pages.skywriter.backups.backupPolicyDeleted');
    deleteWithConfirm('[data-skywriter-delete-replication-policy]', 'skywriterDeleteReplicationPolicy', 'pages.skywriter.backups.deleteReplicationPolicyTitle', 'pages.skywriter.backups.deleteReplicationPolicyMessage', (id) => dataSource.deleteSkywriterReplicationPolicy(id), 'pages.skywriter.backups.replicationPolicyDeleted');
    deleteWithConfirm('[data-skywriter-delete-restore-point]', 'skywriterDeleteRestorePoint', 'pages.skywriter.backups.deleteRestorePointTitle', 'pages.skywriter.backups.deleteRestorePointMessage', (id) => dataSource.deleteSkywriterRestorePoint(id), 'pages.skywriter.backups.restorePointDeleted');
  };
  const showLoadFailed = (error) => { shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.backups.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); };
  try { await load(); } catch (error) { if (errorStatus(error) === 403) throw error; shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.backups.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); }
}

function recoveryPlanModalValues(plan = null) {
  if (!plan) {
    return {
      name: '', description: '', scope: 'tenant', scopeId: '', planType: 'system_restore',
      sourceSiteId: '', targetSiteId: '', restorePointId: '', backupPolicyId: '', replicationPolicyId: '',
      objectiveRpoSeconds: 900, objectiveRtoSeconds: 3600, preconditions: '', checks: '',
    };
  }
  return {
    name: plan.name || '', description: plan.description || '', scope: plan.scope || 'tenant', scopeId: plan.scopeId || '',
    planType: plan.planType || 'system_restore', sourceSiteId: plan.sourceSiteId || '', targetSiteId: plan.targetSiteId || '',
    restorePointId: plan.restorePointId || '', backupPolicyId: plan.backupPolicyId || '', replicationPolicyId: plan.replicationPolicyId || '',
    objectiveRpoSeconds: plan.objectiveRpoSeconds ?? 900, objectiveRtoSeconds: plan.objectiveRtoSeconds ?? 3600,
    preconditions: (plan.preconditions || []).join('\n'), checks: (plan.checks || []).join('\n'),
  };
}

async function openRecoveryPlanModal(plan = null, done = null) {
  try {
    const result = await openFormModal({
      title: t(plan ? 'pages.skywriter.recovery.editPlan' : 'pages.skywriter.recovery.createPlan'),
      formName: 'skywriter_recovery_plan',
      values: recoveryPlanModalValues(plan),
      submitLabel: t('pages.skywriter.recovery.savePlan'),
      onSubmit: async (payload) => {
        const body = {
          name: String(payload.name || '').trim(), description: String(payload.description || '').trim(),
          scope: payload.scope || 'tenant', scopeId: String(payload.scopeId || '').trim(), planType: payload.planType || 'system_restore',
          sourceSiteId: payload.sourceSiteId || '', targetSiteId: payload.targetSiteId || '',
          restorePointId: String(payload.restorePointId || '').trim(), backupPolicyId: String(payload.backupPolicyId || '').trim(),
          replicationPolicyId: String(payload.replicationPolicyId || '').trim(),
          objectiveRpoSeconds: Number(payload.objectiveRpoSeconds ?? 900), objectiveRtoSeconds: Number(payload.objectiveRtoSeconds ?? 3600),
          preconditions: recoveryLines(payload.preconditions), checks: recoveryLines(payload.checks),
        };
        return plan ? dataSource.updateSkywriterRecoveryPlan(plan.id, body) : dataSource.createSkywriterRecoveryPlan(body);
      },
    });
    if (!result) return;
    toast(t(plan ? 'pages.skywriter.recovery.planUpdated' : 'pages.skywriter.recovery.planCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.recovery.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

async function renderRecovery(shell) {
  const load = async () => {
    const [planResult, runResult] = await Promise.allSettled([
      dataSource.listSkywriterRecoveryPlans({}),
      dataSource.listSkywriterRecoveryRuns({}),
    ]);
    if (planResult.status === 'rejected') throw planResult.reason;
    const planData = planResult.value || {};
    const plans = Array.isArray(planData.items) ? planData.items : [];
    const runData = runResult.status === 'fulfilled' ? (runResult.value || {}) : {};
    const runs = Array.isArray(runData.items) ? runData.items.slice(0, 100) : [];
    const permissions = planData.permissions || {};
    const canManage = Boolean(permissions.canManage);
    const canDrill = Boolean(permissions.canDrill || canManage);
    const canFailover = Boolean(permissions.canFailover || canManage);
    const canFailback = Boolean(permissions.canFailback || canManage);
    const canExecute = Boolean(permissions.canExecute || canManage);
    const canApprove = Boolean(permissions.canApprove);
    shell.setHeader({
      title: t('pages.skywriter.recovery.title'),
      subtitle: t('pages.skywriter.recovery.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${canManage ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-create-recovery-plan><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.recovery.createPlan'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-recovery-page>
      <section class="tt-card tt-table-card mb-3" data-skywriter-recovery-plans>
        ${renderCardHead({
          titleHtml: `<i class="bi bi-life-preserver me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.recovery.plansTitle'))} (${plans.length})`,
          subtitleHtml: escapeHtml(t('pages.skywriter.recovery.plansSubtitle')),
          actionsHtml: canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-recovery-plan-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.recovery.createPlan'))}</button>` : '',
        })}
        <div class="tt-card-body">${plans.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-recovery-plans-table>
          <thead><tr>
            <th scope="col">${escapeHtml(t('pages.skywriter.recovery.colPlan'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.recovery.colTypeSites'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.recovery.colRestorePoint'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.recovery.colObjectives'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
            <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
          </tr></thead>
          <tbody>${plans.map((plan) => {
            const access = plan.access || {};
            const status = String(plan.status || 'planned');
            const activeRun = ['pending', 'awaiting_approval', 'running'].includes(String(plan.lastRunStatus || ''));
            const canDrillPlan = (access.drill === true || canDrill) && !activeRun;
            const canFailoverPlan = (access.failover === true || canFailover) && plan.planType === 'site_failover' && !['failed_over', 'failing_over'].includes(status) && !activeRun;
            const canFailbackPlan = (access.failback === true || canFailback) && ['site_failover', 'site_failback'].includes(plan.planType) && status === 'failed_over' && !activeRun;
            const canExecutePlan = (access.execute === true || canExecute) && plan.planType === 'system_restore' && !activeRun;
            const canApprovePlan = (access.approve === true || canApprove) && String(plan.lastRunStatus || '') === 'awaiting_approval';
            const canDeletePlan = (access.delete === true || canManage) && !activeRun;
            return `<tr data-skywriter-recovery-plan-row="${skywriterEscape(plan.id)}">
              <td><span class="fw-semibold">${skywriterEscape(plan.name)}</span><div class="small text-body-secondary tt-mono">${skywriterEscape(plan.id)}</div><div class="small text-body-secondary">${skywriterEscape(tOptional(`domain.skywriter.backupPolicyScope.${plan.scope}`) ?? plan.scopeLabel ?? plan.scope)}</div></td>
              <td>${skywriterEscape(tOptional(`domain.skywriter.recoveryPlanType.${plan.planType}`) ?? plan.planTypeLabel ?? plan.planType)}<div class="small text-body-secondary">${plan.sourceSiteId ? `${skywriterEscape(plan.sourceSiteName || plan.sourceSiteId)}${plan.targetSiteId ? ` → ${skywriterEscape(plan.targetSiteName || plan.targetSiteId)}` : ''}` : '-'}</div></td>
              <td class="small"><span class="fw-semibold">${skywriterEscape(plan.restorePoint?.backupPolicyName || plan.restorePointId || '-')}</span>${plan.restorePoint?.backupPolicyName && plan.restorePointId ? `<div class="text-body-secondary tt-mono">${skywriterEscape(plan.restorePointId)}</div>` : ''}${plan.restorePoint ? `<div>${skywriterStatusBadge(plan.restorePoint.verificationStatus || 'unverified', tOptional(`domain.skywriter.restorePointVerificationState.${plan.restorePoint.verificationStatus}`))}</div>` : ''}</td>
              <td class="small">${escapeHtml(t('pages.skywriter.recovery.objectivesValue', { rpo: String(plan.objectiveRpoSeconds ?? 0), rto: String(plan.objectiveRtoSeconds ?? 0) }))}</td>
              <td>${skywriterStatusBadge(plan.status, tOptional(`domain.skywriter.recoveryState.${plan.status}`) ?? plan.statusLabel)}${plan.lastDrillStatus ? `<div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.recovery.lastDrill', { status: String(plan.lastDrillStatus) }))}</div>` : ''}${plan.lastRunStatus ? `<div class="small">${badge(tOptional(`domain.skywriter.recoveryRunState.${plan.lastRunStatus}`) ?? plan.lastRunStatus, skywriterStatusTone(plan.lastRunStatus))}</div>` : ''}</td>
              <td class="text-end text-nowrap">
                ${canApprovePlan ? `<button type="button" class="btn btn-outline-success btn-sm" data-skywriter-approve-recovery-plan="${skywriterEscape(plan.id)}">${escapeHtml(t('pages.skywriter.recovery.approve'))}</button>` : ''}
                ${canDrillPlan ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-drill-recovery-plan="${skywriterEscape(plan.id)}">${escapeHtml(t('pages.skywriter.recovery.runDrill'))}</button>` : ''}
                ${canFailoverPlan ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-failover-recovery-plan="${skywriterEscape(plan.id)}" data-skywriter-plan-name="${skywriterEscape(plan.name || plan.id)}">${escapeHtml(t('pages.skywriter.recovery.startFailover'))}</button>` : ''}
                ${canFailbackPlan ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-failback-recovery-plan="${skywriterEscape(plan.id)}" data-skywriter-plan-name="${skywriterEscape(plan.name || plan.id)}">${escapeHtml(t('pages.skywriter.recovery.startFailback'))}</button>` : ''}
                ${canExecutePlan ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-execute-recovery-plan="${skywriterEscape(plan.id)}" data-skywriter-plan-name="${skywriterEscape(plan.name || plan.id)}">${escapeHtml(t('pages.skywriter.recovery.executeRestore'))}</button>` : ''}
                ${canManage ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-edit-recovery-plan="${skywriterEscape(plan.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button>` : ''}
                ${canDeletePlan ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-recovery-plan="${skywriterEscape(plan.id)}" data-skywriter-plan-name="${skywriterEscape(plan.name || plan.id)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
              </td>
            </tr>`;
          }).join('')}</tbody>
        </table></div>` : renderEmptyState({ icon: 'bi-life-preserver', contentHtml: escapeHtml(t('pages.skywriter.recovery.noPlans')) })}</div>
      </section>
      <section class="tt-card tt-table-card" data-skywriter-recovery-runs>
        ${renderCardHead({ titleHtml: `<i class="bi bi-clock-history me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.recovery.runsTitle'))} (${runs.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.recovery.runsSubtitle')) })}
        <div class="tt-card-body">${runs.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-recovery-runs-table>
          <thead><tr>
            <th scope="col">${escapeHtml(t('pages.skywriter.recovery.colRun'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.recovery.colPlan'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.recovery.colKind'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.recovery.colObserved'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.recovery.colSummary'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.colCreated'))}</th>
          </tr></thead>
          <tbody>${runs.map((run) => `<tr data-skywriter-recovery-run-row="${skywriterEscape(run.id)}">
            <td class="small tt-mono">${skywriterEscape(run.id)}${run.planId ? `<div><a class="small text-decoration-none" href="#/skywriter/plans/${encodeURIComponent(run.planId)}">${escapeHtml(t('pages.skywriter.recovery.viewPlan'))}</a></div>` : ''}</td>
            <td>${skywriterEscape(run.recoveryPlanName || run.recoveryPlanId || '-')}${run.restorePointId ? `<div class="small text-body-secondary">${skywriterEscape(run.restorePointName || run.restorePointId)}</div>${run.restorePointName && run.restorePointName !== run.restorePointId ? `<div class="small text-body-secondary tt-mono">${skywriterEscape(run.restorePointId)}</div>` : ''}` : ''}</td>
            <td>${skywriterEscape(tOptional(`domain.skywriter.recoveryRunKind.${run.kind}`) ?? run.kindLabel ?? run.kind)}</td>
            <td>${skywriterStatusBadge(run.status, tOptional(`domain.skywriter.recoveryRunState.${run.status}`) ?? run.statusLabel)}${run.error ? `<div class="small text-danger">${skywriterEscape(run.error)}</div>` : ''}</td>
            <td class="small">${Number(run.observedRpoSeconds) >= 0 ? `RPO ${skywriterEscape(String(run.observedRpoSeconds))}s` : '-'}${Number(run.observedRtoSeconds) >= 0 ? ` / RTO ${skywriterEscape(String(run.observedRtoSeconds))}s` : ''}</td>
            <td class="small">${skywriterEscape(run.summary || '-')}${Array.isArray(run.checks) && run.checks.length ? `<div class="text-body-secondary">${skywriterEscape(run.checks.join(', '))}</div>` : ''}</td>
            <td class="small text-body-secondary">${skywriterEscape(skywriterDate(run.createdAt))}</td>
          </tr>`).join('')}</tbody>
        </table></div>` : renderEmptyState({ icon: 'bi-clock-history', contentHtml: escapeHtml(t('pages.skywriter.recovery.noRuns')) })}</div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    [shell.actionsEl.querySelector('[data-skywriter-create-recovery-plan]'), shell.contentEl.querySelector('[data-skywriter-create-recovery-plan-card]')].filter(Boolean).forEach((button) => button.addEventListener('click', () => openRecoveryPlanModal(null, reload)));
    shell.contentEl.querySelectorAll('[data-skywriter-edit-recovery-plan]').forEach((button) => {
      const plan = plans.find((row) => row.id === button.dataset.skywriterEditRecoveryPlan);
      if (plan) button.addEventListener('click', () => openRecoveryPlanModal(plan, reload));
    });
    const runPlanAction = (selector, attr, action, successKey, failureKey) => {
      shell.contentEl.querySelectorAll(selector).forEach((button) => button.addEventListener('click', async () => {
        button.disabled = true;
        try {
          const result = await action(button.dataset[attr], {});
          recoveryActionToast(result, successKey, failureKey);
          await reload();
        } catch (error) {
          button.disabled = false;
          toast(error?.message || t('pages.skywriter.recovery.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
        }
      }));
    };
    runPlanAction('[data-skywriter-drill-recovery-plan]', 'skywriterDrillRecoveryPlan', (id, body) => dataSource.drillSkywriterRecoveryPlan(id, body), 'pages.skywriter.recovery.drillCompleted', 'pages.skywriter.recovery.drillFailed');
    runPlanAction('[data-skywriter-approve-recovery-plan]', 'skywriterApproveRecoveryPlan', (id, body) => dataSource.approveSkywriterRecoveryPlan(id, { ...body, action: 'approve', note: t('pages.skywriter.recovery.approvedNote') }), 'pages.skywriter.recovery.approved', 'pages.skywriter.recovery.actionFailed');
    const confirmPlanAction = (selector, attr, titleKey, messageKey, action, successKey, failureKey) => {
      shell.contentEl.querySelectorAll(selector).forEach((button) => button.addEventListener('click', async () => {
        const ok = await confirmDialog({
          title: t(titleKey), message: t(messageKey, { name: button.dataset.skywriterPlanName || button.dataset[attr] }),
          confirmLabel: t(titleKey), variant: 'warning',
        });
        if (!ok) return;
        button.disabled = true;
        try {
          const result = await action(button.dataset[attr], {});
          recoveryActionToast(result, successKey, failureKey);
          await reload();
        } catch (error) {
          button.disabled = false;
          toast(error?.message || t('pages.skywriter.recovery.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
        }
      }));
    };
    confirmPlanAction('[data-skywriter-failover-recovery-plan]', 'skywriterFailoverRecoveryPlan', 'pages.skywriter.recovery.failoverTitle', 'pages.skywriter.recovery.failoverMessage', (id, body) => dataSource.failoverSkywriterRecoveryPlan(id, body), 'pages.skywriter.recovery.failoverCompleted', 'pages.skywriter.recovery.failoverFailed');
    confirmPlanAction('[data-skywriter-failback-recovery-plan]', 'skywriterFailbackRecoveryPlan', 'pages.skywriter.recovery.failbackTitle', 'pages.skywriter.recovery.failbackMessage', (id, body) => dataSource.failbackSkywriterRecoveryPlan(id, body), 'pages.skywriter.recovery.failbackCompleted', 'pages.skywriter.recovery.failbackFailed');
    confirmPlanAction('[data-skywriter-execute-recovery-plan]', 'skywriterExecuteRecoveryPlan', 'pages.skywriter.recovery.executeTitle', 'pages.skywriter.recovery.executeMessage', (id, body) => dataSource.executeSkywriterRecoveryPlan(id, body), 'pages.skywriter.recovery.restoreCompleted', 'pages.skywriter.recovery.restoreFailed');
    shell.contentEl.querySelectorAll('[data-skywriter-delete-recovery-plan]').forEach((button) => button.addEventListener('click', async () => {
      const ok = await confirmDialog({
        title: t('pages.skywriter.recovery.deletePlanTitle'),
        message: t('pages.skywriter.recovery.deletePlanMessage', { name: button.dataset.skywriterPlanName || button.dataset.skywriterDeleteRecoveryPlan }),
        confirmLabel: t('pages.skywriter.delete'), variant: 'danger',
      });
      if (!ok) return;
      button.disabled = true;
      try {
        await dataSource.deleteSkywriterRecoveryPlan(button.dataset.skywriterDeleteRecoveryPlan);
        toast(t('pages.skywriter.recovery.planDeleted'), { type: 'success', title: t('pages.skywriter.title') });
        await reload();
      } catch (error) {
        button.disabled = false;
        toast(error?.message || t('pages.skywriter.recovery.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    }));
  };
  const showLoadFailed = (error) => { shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.recovery.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); };
  try { await load(); } catch (error) { if (errorStatus(error) === 403) throw error; shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.recovery.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); }
}

function alertsDomainLabel(prefix, value, fallback = '') {
  const translated = value ? tOptional(`domain.skywriter.${prefix}.${value}`) : null;
  return translated ?? (fallback || skywriterStateLabel(value));
}

function alertRuleModalValues(rule = null) {
  if (!rule) {
    return {
      name: '', description: '', scope: 'tenant', scopeId: '', siteId: '', metric: 'host_not_ready', severity: 'warning',
      comparator: 'gte', threshold: 1, durationSeconds: 0, notificationRoles: '',
      suppressDuringMaintenance: true, createIncident: false, createTask: false, enabled: true,
    };
  }
  return {
    name: rule.name || '', description: rule.description || '', scope: rule.scope || 'tenant', scopeId: rule.scopeId || '',
    siteId: rule.siteId || '', metric: rule.metric || 'host_not_ready', severity: rule.severity || 'warning',
    comparator: rule.comparator || 'gte', threshold: rule.threshold ?? 1, durationSeconds: rule.durationSeconds ?? 0,
    notificationRoles: (rule.notificationRoles || []).join(', '),
    suppressDuringMaintenance: rule.suppressDuringMaintenance !== false, createIncident: rule.createIncident === true,
    createTask: rule.createTask === true, enabled: rule.enabled !== false,
  };
}

async function openAlertRuleModal(rule = null, done = null) {
  try {
    const result = await openFormModal({
      title: t(rule ? 'pages.skywriter.alerts.editRule' : 'pages.skywriter.alerts.createRule'),
      formName: 'skywriter_alert_rule',
      values: alertRuleModalValues(rule),
      submitLabel: t('pages.skywriter.alerts.saveRule'),
      onSubmit: async (payload) => {
        const body = {
          name: String(payload.name || '').trim(), description: String(payload.description || '').trim(),
          scope: payload.scope || 'tenant', scopeId: String(payload.scopeId || '').trim(), siteId: payload.siteId || '',
          metric: payload.metric || 'host_not_ready', comparator: payload.comparator || 'gte',
          threshold: Number(payload.threshold ?? 1), durationSeconds: Number(payload.durationSeconds ?? 0),
          severity: payload.severity || 'warning', enabled: Boolean(payload.enabled),
          suppressDuringMaintenance: Boolean(payload.suppressDuringMaintenance),
          createIncident: Boolean(payload.createIncident), createTask: Boolean(payload.createTask),
          notificationRoles: String(payload.notificationRoles || '').split(/[,\n]/).map((item) => item.trim()).filter(Boolean),
        };
        return rule ? dataSource.updateSkywriterAlertRule(rule.id, body) : dataSource.createSkywriterAlertRule(body);
      },
    });
    if (!result) return;
    toast(t(rule ? 'pages.skywriter.alerts.ruleUpdated' : 'pages.skywriter.alerts.ruleCreated'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.alerts.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

function alertResourceHtml(alert) {
  const type = String(alert.resourceType || '');
  const id = String(alert.resourceId || '');
  const name = String(alert.resourceName || id || '-');
  let href = '';
  if (type === 'host') href = `#/skywriter/hosts/${encodeURIComponent(id)}`;
  else if (type === 'site') href = `#/skywriter/sites/${encodeURIComponent(id)}`;
  else if (type === 'site_cell') href = `#/skywriter/site-cells/${encodeURIComponent(id)}`;
  else if (type === 'storage_pool') href = '#/skywriter/storage';
  else if (type === 'virtual_machine') href = '#/skywriter/virtual-machines';
  else if (type === 'replication_policy' || type === 'restore_point') href = '#/skywriter/backups';
  const label = href ? `<a class="fw-semibold" href="${href}">${skywriterEscape(name)}</a>` : `<span class="fw-semibold">${skywriterEscape(name)}</span>`;
  const links = [];
  if (alert.planId) links.push(`<a class="small" href="#/skywriter/plans/${encodeURIComponent(alert.planId)}">${escapeHtml(t('pages.skywriter.alerts.viewPlan'))}</a>`);
  if (alert.incidentId) links.push(`<span class="small tt-mono">${escapeHtml(t('pages.skywriter.alerts.incidentShort', { id: alert.incidentId }))}</span>`);
  if (alert.taskId) links.push(`<span class="small tt-mono">${escapeHtml(t('pages.skywriter.alerts.taskShort', { id: alert.taskId }))}</span>`);
  if (alert.ciId) links.push(`<span class="small">${escapeHtml(t('pages.skywriter.alerts.ciShort', { id: alert.ciId }))}</span>`);
  if (alert.serviceId) links.push(`<span class="small">${escapeHtml(t('pages.skywriter.alerts.serviceShort', { id: alert.serviceId }))}</span>`);
  return `<div>${label}<div class="small text-body-secondary">${skywriterEscape(type || '-')} · <span class="tt-mono">${skywriterEscape(id)}</span></div>${links.length ? `<div class="mt-1 d-flex flex-wrap gap-2">${links.join(' ')}</div>` : ''}</div>`;
}

function capacityHealthHtml(health) {
  if (!health || typeof health !== 'object') return '';
  const summary = health.summary || {};
  const alerts = health.alerts || {};
  const warnings = Array.isArray(health.warnings) ? health.warnings : [];
  const quotas = Array.isArray(health.quotas) ? health.quotas : [];
  const pools = Array.isArray(health.storagePools) ? health.storagePools : [];
  const hosts = Array.isArray(health.hosts) ? health.hosts : [];
  const status = String(health.status || 'ok');
  const tone = status === 'critical' ? 'danger' : (status === 'warning' ? 'warning' : 'success');
  const icon = status === 'ok' ? 'bi-check-circle' : 'bi-exclamation-triangle';
  return `<section class="tt-card mb-3" data-skywriter-capacity-health>
    ${renderCardHead({ titleHtml: `<i class="bi bi-heart-pulse me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.alerts.healthTitle'))}`, subtitleHtml: escapeHtml(t('pages.skywriter.alerts.healthSubtitle')) })}
    <div class="tt-card-body">
      <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
        ${badge(tOptional(`pages.skywriter.alerts.healthStatus.${status}`) ?? status, tone, icon)}
        ${badge(escapeHtml(t('pages.skywriter.alerts.healthOpen', { count: String(alerts.open ?? 0) })), 'danger')}
        ${badge(escapeHtml(t('pages.skywriter.alerts.healthAcknowledged', { count: String(alerts.acknowledged ?? 0) })), 'warning')}
        ${badge(escapeHtml(t('pages.skywriter.alerts.healthSuppressed', { count: String(alerts.suppressed ?? 0) })), 'secondary')}
        ${Number(summary.openCriticalAlerts ?? 0) > 0 ? badge(escapeHtml(t('pages.skywriter.alerts.healthCritical', { count: String(summary.openCriticalAlerts) })), 'danger') : ''}
      </div>
      ${warnings.length ? `<ul class="small mb-3 ps-3" data-skywriter-health-warnings>${warnings.map((row) => `<li>${skywriterEscape(row)}</li>`).join('')}</ul>` : `<p class="small text-body-secondary mb-3">${escapeHtml(t('pages.skywriter.alerts.noWarnings'))}</p>`}
      <div class="row g-3">
        <div class="col-lg-4">
          <h3 class="h6">${escapeHtml(t('pages.skywriter.alerts.quotasTitle'))} (${quotas.length})</h3>
          ${quotas.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-health-quotas>
            <thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.alerts.colResource'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.alerts.colUsage'))}</th></tr></thead>
            <tbody>${quotas.map((row) => `<tr data-skywriter-health-quota-row="${skywriterEscape(row.id)}"><td>${skywriterEscape(row.name)}<div class="small text-body-secondary">${skywriterEscape(row.resourceType)}</div></td><td class="text-end">${skywriterEscape(String(row.currentUsage))} / ${skywriterEscape(String(row.limitValue))}<div>${row.exceeded ? badge(t('pages.skywriter.alerts.exceeded'), 'danger') : (row.nearLimit ? badge(t('pages.skywriter.alerts.nearLimit'), 'warning') : `<span class="small text-body-secondary">${skywriterEscape(String(row.usagePercent))}%</span>`)}</div></td></tr>`).join('')}</tbody>
          </table></div>` : `<p class="small text-body-secondary">${escapeHtml(t('pages.skywriter.alerts.noQuotas'))}</p>`}
        </div>
        <div class="col-lg-4">
          <h3 class="h6">${escapeHtml(t('pages.skywriter.alerts.poolsTitle'))} (${pools.length})</h3>
          ${pools.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-health-pools>
            <thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.alerts.colResource'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.alerts.colUsage'))}</th></tr></thead>
            <tbody>${pools.map((row) => `<tr data-skywriter-health-pool-row="${skywriterEscape(row.id)}"><td>${skywriterEscape(row.name)}<div class="small text-body-secondary">${skywriterEscape(String(row.allocatedGiB))} / ${skywriterEscape(String(row.capacityGiB))} GiB</div></td><td class="text-end">${row.exceeded ? badge(t('pages.skywriter.alerts.exceeded'), 'danger') : (row.nearLimit ? badge(t('pages.skywriter.alerts.nearLimit'), 'warning') : `<span class="small text-body-secondary">${skywriterEscape(String(row.usagePercent))}%</span>`)}</td></tr>`).join('')}</tbody>
          </table></div>` : `<p class="small text-body-secondary">${escapeHtml(t('pages.skywriter.alerts.noPools'))}</p>`}
        </div>
        <div class="col-lg-4">
          <h3 class="h6">${escapeHtml(t('pages.skywriter.alerts.hostsTitle'))} (${hosts.length})</h3>
          ${hosts.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-health-hosts>
            <thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.alerts.colResource'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.alerts.colAllocation'))}</th></tr></thead>
            <tbody>${hosts.slice(0, 12).map((row) => `<tr data-skywriter-health-host-row="${skywriterEscape(row.id)}"><td><a href="#/skywriter/hosts/${encodeURIComponent(row.id)}">${skywriterEscape(row.name)}</a><div class="small text-body-secondary">${skywriterEscape(row.state)}</div></td><td class="text-end small">CPU ${skywriterEscape(String(row.cpuPercent))}%<div class="text-body-secondary">Mem ${skywriterEscape(String(row.memoryPercent))}%</div></td></tr>`).join('')}</tbody>
          </table></div>` : `<p class="small text-body-secondary">${escapeHtml(t('pages.skywriter.alerts.noHosts'))}</p>`}
        </div>
      </div>
    </div>
  </section>`;
}

async function renderAlerts(shell) {
  const filters = { status: '', severity: '', search: '' };
  const load = async () => {
    const [ruleResult, alertResult, healthResult] = await Promise.allSettled([
      dataSource.listSkywriterAlertRules({}),
      dataSource.listSkywriterAlerts(filters),
      dataSource.getSkywriterHealth(),
    ]);
    if (ruleResult.status === 'rejected') throw ruleResult.reason;
    if (alertResult.status === 'rejected') throw alertResult.reason;
    const ruleData = ruleResult.value || {};
    const alertData = alertResult.value || {};
    const health = healthResult.status === 'fulfilled' ? (healthResult.value || {}) : {};
    const rules = Array.isArray(ruleData.items) ? ruleData.items : [];
    const alerts = Array.isArray(alertData.items) ? alertData.items : [];
    const rulePerms = ruleData.permissions || {};
    const alertPerms = alertData.permissions || {};
    const canManageRules = Boolean(rulePerms.canManage);
    const canEvaluate = Boolean(rulePerms.canEvaluate);
    const canScan = Boolean(rulePerms.canScan);
    const canAcknowledge = Boolean(alertPerms.canAcknowledge || canManageRules);
    const canResolve = Boolean(alertPerms.canResolve || canManageRules);
    const canSuppress = Boolean(alertPerms.canSuppress || canManageRules);
    const statusOptions = Array.isArray(store.state.meta?.skywriterAlertStatuses) ? store.state.meta.skywriterAlertStatuses : (ruleData.options?.statuses || []);
    const severityOptions = Array.isArray(store.state.meta?.skywriterAlertSeverities) ? store.state.meta.skywriterAlertSeverities : (ruleData.options?.severities || []);
    shell.setHeader({
      title: t('pages.skywriter.alerts.title'),
      subtitle: t('pages.skywriter.alerts.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${canScan ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-scan-health><i class="bi bi-cpu me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.alerts.runScan'))}</button>` : ''}${canEvaluate ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-evaluate-health><i class="bi bi-play-circle me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.alerts.evaluateNow'))}</button>` : ''}${rulePerms.canCreate ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-create-alert-rule><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.alerts.createRule'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-alerts-page>
      ${capacityHealthHtml(health)}
      <section class="tt-card tt-table-card mb-3" data-skywriter-alerts>
        ${renderCardHead({ titleHtml: `<i class="bi bi-bell me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.alerts.alertsTitle'))} (${alerts.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.alerts.alertsSubtitle')) })}
        <div class="tt-card-body">
          <form class="row g-2 align-items-end mb-3" data-skywriter-alert-filter-form>
            <div class="col-md-5"><label class="form-label small mb-1" for="skywriter-alert-search">${escapeHtml(t('pages.skywriter.alerts.searchLabel'))}</label><input class="form-control form-control-sm" id="skywriter-alert-search" name="search" maxlength="160" value="${skywriterEscape(filters.search)}" placeholder="${escapeHtml(t('pages.skywriter.alerts.searchPlaceholder'))}"></div>
            <div class="col-md-3"><label class="form-label small mb-1" for="skywriter-alert-status-filter">${escapeHtml(t('pages.skywriter.colStatus'))}</label><select class="form-select form-select-sm" id="skywriter-alert-status-filter" name="status"><option value="">${escapeHtml(t('pages.skywriter.alerts.allStatuses'))}</option>${statusOptions.map((row) => `<option value="${skywriterEscape(row.id)}"${filters.status === row.id ? ' selected' : ''}>${skywriterEscape(alertsDomainLabel('alertStatus', row.id, row.label))}</option>`).join('')}</select></div>
            <div class="col-md-2"><label class="form-label small mb-1" for="skywriter-alert-severity-filter">${escapeHtml(t('pages.skywriter.alerts.colSeverity'))}</label><select class="form-select form-select-sm" id="skywriter-alert-severity-filter" name="severity"><option value="">${escapeHtml(t('pages.skywriter.alerts.allSeverities'))}</option>${severityOptions.map((row) => `<option value="${skywriterEscape(row.id)}"${filters.severity === row.id ? ' selected' : ''}>${skywriterEscape(alertsDomainLabel('alertSeverity', row.id, row.label))}</option>`).join('')}</select></div>
            <div class="col-md-2 d-flex gap-2"><button type="submit" class="btn btn-outline-primary btn-sm">${escapeHtml(t('pages.skywriter.upgrades.applyFilters'))}</button><button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-clear-alert-filters>${escapeHtml(t('pages.skywriter.upgrades.clearFilters'))}</button></div>
          </form>
          ${alerts.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-alerts-table>
            <thead><tr>
              <th scope="col">${escapeHtml(t('pages.skywriter.alerts.colSeverity'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.alerts.colAlert'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.alerts.colResource'))}</th>
              <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.alerts.colValue'))}</th>
              <th scope="col">${escapeHtml(t('pages.skywriter.alerts.colSeen'))}</th>
              <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
            </tr></thead>
            <tbody>${alerts.map((alert) => {
              const access = alert.access || {};
              const status = String(alert.status || 'open');
              const ack = (access.acknowledge === true || canAcknowledge) && ['pending', 'open'].includes(status);
              const resolve = (access.resolve === true || canResolve) && status !== 'resolved';
              const suppress = (access.suppress === true || canSuppress) && status !== 'resolved';
              return `<tr data-skywriter-alert-row="${skywriterEscape(alert.id)}" data-skywriter-alert-status="${skywriterEscape(status)}">
                <td>${skywriterStatusBadge(alert.severity || 'warning', alertsDomainLabel('alertSeverity', alert.severity, alert.severityLabel))}</td>
                <td>${skywriterStatusBadge(status, alertsDomainLabel('alertStatus', status, alert.statusLabel))}${alert.resolutionReason ? `<div class="small text-body-secondary">${skywriterEscape(alert.resolutionReason)}</div>` : ''}${alert.suppressionReason ? `<div class="small text-body-secondary">${skywriterEscape(alert.suppressionReason)}</div>` : ''}${alert.suppressedUntil ? `<div class="small text-body-secondary">${skywriterEscape(skywriterDate(alert.suppressedUntil))}</div>` : ''}</td>
                <td><span class="fw-semibold">${skywriterEscape(alert.ruleName || alert.ruleId || '')}</span><div class="small">${skywriterEscape(alert.summary || '')}</div><div class="small text-body-secondary">${skywriterEscape(alertsDomainLabel('alertMetric', alert.metric, alert.metricLabel))}</div></td>
                <td>${alertResourceHtml(alert)}</td>
                <td class="text-end small">${skywriterEscape(String(alert.value))} <span class="text-body-secondary">${skywriterEscape(alert.comparatorLabel || alert.comparator || '')} ${skywriterEscape(String(alert.threshold))}</span></td>
                <td class="small text-body-secondary">${skywriterEscape(skywriterDate(alert.firstSeen))}<div>${skywriterEscape(skywriterDate(alert.lastSeen))}</div></td>
                <td class="text-end text-nowrap">
                  ${ack ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-ack-alert="${skywriterEscape(alert.id)}">${escapeHtml(t('pages.skywriter.alerts.acknowledge'))}</button>` : ''}
                  ${suppress ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-suppress-alert="${skywriterEscape(alert.id)}">${escapeHtml(t('pages.skywriter.alerts.snooze'))}</button>` : ''}
                  ${resolve ? `<button type="button" class="btn btn-outline-success btn-sm" data-skywriter-resolve-alert="${skywriterEscape(alert.id)}">${escapeHtml(t('pages.skywriter.alerts.resolve'))}</button>` : ''}
                </td>
              </tr>`;
            }).join('')}</tbody>
          </table></div>` : renderEmptyState({ icon: 'bi-bell', contentHtml: escapeHtml(t('pages.skywriter.alerts.noAlerts')) })}</div>
      </section>
      <section class="tt-card tt-table-card" data-skywriter-alert-rules>
        ${renderCardHead({
          titleHtml: `<i class="bi bi-sliders me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.alerts.rulesTitle'))} (${rules.length})`,
          subtitleHtml: escapeHtml(t('pages.skywriter.alerts.rulesSubtitle')),
          actionsHtml: rulePerms.canCreate ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-create-alert-rule-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.alerts.createRule'))}</button>` : '',
        })}
        <div class="tt-card-body">${rules.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-alert-rules-table>
          <thead><tr>
            <th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.alerts.colScope'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.alerts.colCondition'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.alerts.colSeverity'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.alerts.colProjection'))}</th>
            <th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th>
            <th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th>
          </tr></thead>
          <tbody>${rules.map((rule) => {
            const access = rule.access || {};
            const canEdit = access.update === true || Boolean(rulePerms.canManage);
            const canDelete = access.delete === true || Boolean(rulePerms.canManage);
            return `<tr data-skywriter-alert-rule-row="${skywriterEscape(rule.id)}">
              <td><span class="fw-semibold">${skywriterEscape(rule.name)}</span><div class="small text-body-secondary tt-mono">${skywriterEscape(rule.id)}</div></td>
              <td>${skywriterEscape(alertsDomainLabel('alertScope', rule.scope, rule.scopeLabel))}${rule.siteName ? `<div class="small text-body-secondary">${skywriterEscape(rule.siteName)}</div>` : ''}</td>
              <td>${skywriterEscape(alertsDomainLabel('alertMetric', rule.metric, rule.metricLabel))}<div class="small text-body-secondary">${skywriterEscape(rule.comparatorLabel || rule.comparator)} ${skywriterEscape(String(rule.threshold))}${Number(rule.durationSeconds) > 0 ? ` · ${escapeHtml(t('pages.skywriter.alerts.durationShort', { seconds: String(rule.durationSeconds) }))}` : ''}</div></td>
              <td>${skywriterStatusBadge(rule.severity, alertsDomainLabel('alertSeverity', rule.severity, rule.severityLabel))}</td>
              <td class="small">${rule.createIncident ? badge(t('pages.skywriter.alerts.incidentBadge'), 'info') : ''} ${rule.createTask ? badge(t('pages.skywriter.alerts.taskBadge'), 'info') : ''} ${rule.suppressDuringMaintenance ? badge(t('pages.skywriter.alerts.maintenanceSuppression'), 'secondary') : ''}${(rule.notificationRoles || []).length ? `<div class="text-body-secondary mt-1">${skywriterEscape(rule.notificationRoles.join(', '))}</div>` : ''}</td>
              <td>${rule.enabled ? badge(t('pages.skywriter.enabled'), 'success') : badge(t('pages.skywriter.disabled'), 'secondary')}</td>
              <td class="text-end text-nowrap">
                ${canEdit ? `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-edit-alert-rule="${skywriterEscape(rule.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button>` : ''}
                ${canDelete ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-alert-rule="${skywriterEscape(rule.id)}" data-skywriter-rule-name="${skywriterEscape(rule.name || rule.id)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
              </td>
            </tr>`;
          }).join('')}</tbody>
        </table></div>` : renderEmptyState({ icon: 'bi-sliders', contentHtml: escapeHtml(t('pages.skywriter.alerts.noRules')) })}</div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    [shell.actionsEl.querySelector('[data-skywriter-create-alert-rule]'), shell.contentEl.querySelector('[data-skywriter-create-alert-rule-card]')].filter(Boolean).forEach((button) => button.addEventListener('click', () => openAlertRuleModal(null, reload)));
    shell.contentEl.querySelectorAll('[data-skywriter-edit-alert-rule]').forEach((button) => {
      const rule = rules.find((row) => row.id === button.dataset.skywriterEditAlertRule);
      if (rule) button.addEventListener('click', () => openAlertRuleModal(rule, reload));
    });
    const evaluateButton = [shell.actionsEl.querySelector('[data-skywriter-evaluate-health]'), shell.contentEl.querySelector('[data-skywriter-evaluate-health]')].find(Boolean);
    evaluateButton?.addEventListener('click', async () => {
      evaluateButton.disabled = true;
      try {
        const result = await dataSource.evaluateSkywriterHealth({});
        toast(t('pages.skywriter.alerts.evaluated', { opened: String(result.opened ?? 0), updated: String(result.updated ?? 0), resolved: String(result.resolved ?? 0) }), { type: 'success', title: t('pages.skywriter.title') });
        await reload();
      } catch (error) {
        evaluateButton.disabled = false;
        toast(error?.message || t('pages.skywriter.alerts.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    });
    const scanButton = [shell.actionsEl.querySelector('[data-skywriter-scan-health]'), shell.contentEl.querySelector('[data-skywriter-scan-health]')].find(Boolean);
    scanButton?.addEventListener('click', async () => {
      scanButton.disabled = true;
      try {
        await dataSource.scanSkywriterHealth({});
        toast(t('pages.skywriter.alerts.scanQueued'), { type: 'info', title: t('pages.skywriter.title') });
        await reload();
      } catch (error) {
        scanButton.disabled = false;
        toast(error?.message || t('pages.skywriter.alerts.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
      }
    });
    shell.contentEl.querySelectorAll('[data-skywriter-ack-alert]').forEach((button) => button.addEventListener('click', async () => {
      button.disabled = true;
      try { await dataSource.acknowledgeSkywriterAlert(button.dataset.skywriterAckAlert, {}); toast(t('pages.skywriter.alerts.acknowledged'), { type: 'success', title: t('pages.skywriter.title') }); await reload(); } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.alerts.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
    }));
    shell.contentEl.querySelectorAll('[data-skywriter-suppress-alert]').forEach((button) => button.addEventListener('click', async () => {
      button.disabled = true;
      try { await dataSource.suppressSkywriterAlert(button.dataset.skywriterSuppressAlert, { durationSeconds: 3600, reason: 'Snoozed for 1 hour from Alerts page' }); toast(t('pages.skywriter.alerts.snoozed'), { type: 'success', title: t('pages.skywriter.title') }); await reload(); } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.alerts.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
    }));
    shell.contentEl.querySelectorAll('[data-skywriter-resolve-alert]').forEach((button) => button.addEventListener('click', async () => {
      button.disabled = true;
      try { await dataSource.resolveSkywriterAlert(button.dataset.skywriterResolveAlert, { reason: 'Resolved from Alerts page' }); toast(t('pages.skywriter.alerts.resolved'), { type: 'success', title: t('pages.skywriter.title') }); await reload(); } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.alerts.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
    }));
    shell.contentEl.querySelectorAll('[data-skywriter-delete-alert-rule]').forEach((button) => button.addEventListener('click', async () => {
      const ok = await confirmDialog({ title: t('pages.skywriter.alerts.deleteRuleTitle'), message: t('pages.skywriter.alerts.deleteRuleMessage', { name: button.dataset.skywriterRuleName || button.dataset.skywriterDeleteAlertRule }), confirmLabel: t('pages.skywriter.delete'), variant: 'danger' });
      if (!ok) return;
      button.disabled = true;
      try { await dataSource.deleteSkywriterAlertRule(button.dataset.skywriterDeleteAlertRule); toast(t('pages.skywriter.alerts.ruleDeleted'), { type: 'success', title: t('pages.skywriter.title') }); await reload(); } catch (error) { button.disabled = false; toast(error?.message || t('pages.skywriter.alerts.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') }); }
    }));
    shell.contentEl.querySelector('[data-skywriter-alert-filter-form]')?.addEventListener('submit', (event) => {
      event.preventDefault();
      const form = event.currentTarget;
      filters.search = String(form.elements.search?.value || '').trim();
      filters.status = String(form.elements.status?.value || '');
      filters.severity = String(form.elements.severity?.value || '');
      reload();
    });
    shell.contentEl.querySelector('[data-skywriter-clear-alert-filters]')?.addEventListener('click', () => {
      filters.search = ''; filters.status = ''; filters.severity = ''; reload();
    });
  };
  const showLoadFailed = (error) => { shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.alerts.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); };
  try { await load(); } catch (error) { if (errorStatus(error) === 403) throw error; shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.alerts.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); }
}

async function openGuestImageModal(image = null, done = null) {
  try {
    const values = image ? {
      name: image.name || '', description: image.description || '', scope: image.scope || 'tenant', status: image.status || 'active',
      distro: image.distro || 'ubuntu', version: image.version || '', release: image.release || '',
      architecture: image.architecture || 'x86_64', format: image.format || 'qcow2',
      sourceType: image.sourceType || 'path', sourceLocator: image.sourceLocator || '', registryDigest: image.registryDigest || '',
      checksum: image.checksum || '', sizeGiB: image.sizeGiB ?? 10, defaultUser: image.defaultUser || '',
      firmwares: Array.isArray(image.firmwares) ? image.firmwares : ['bios', 'uefi'],
      provisioningModes: Array.isArray(image.provisioningModes) ? image.provisioningModes : ['cloud_init'],
      virtioDrivers: image.virtioDrivers !== false, cloudInit: image.cloudInit !== false, guestTools: image.guestTools !== false,
    } : { scope: 'tenant', status: 'active', distro: 'ubuntu', architecture: 'x86_64', format: 'qcow2', sourceType: 'path', firmwares: ['bios', 'uefi'], provisioningModes: ['cloud_init'], virtioDrivers: true, cloudInit: true, guestTools: true };
    const result = await openFormModal({
      title: image ? t('pages.skywriter.guestImages.editTitle') : t('pages.skywriter.guestImages.addTitle'),
      formName: 'skywriter_guest_image',
      values,
      submitLabel: image ? t('pages.skywriter.guestImages.save') : t('pages.skywriter.guestImages.add'),
      onSubmit: async (payload) => (image ? dataSource.updateSkywriterGuestImage(image.id, payload) : dataSource.createSkywriterGuestImage(payload)),
    });
    if (!result) return;
    toast(t(image ? 'pages.skywriter.guestImages.updatedToast' : 'pages.skywriter.guestImages.createdToast'), { type: 'success', title: t('pages.skywriter.title') });
    if (typeof done === 'function') await done(result);
  } catch (error) {
    toast(error?.message || t('pages.skywriter.guestImages.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
  }
}

async function renderGuestImages(shell) {
  const filters = { search: '', scope: '', status: '' };
  const load = async () => {
    const data = await dataSource.listSkywriterGuestImages(filters);
    const images = Array.isArray(data.items) ? data.items : [];
    const permissions = data.permissions || {};
    const canCreate = Boolean(permissions.canManageVms || permissions.canManagePlatform);
    const scopes = Array.isArray(store.state.meta?.skywriterGuestImageScopes) ? store.state.meta.skywriterGuestImageScopes : [{ id: 'tenant' }, { id: 'platform' }];
    const statuses = Array.isArray(store.state.meta?.skywriterGuestImageStatuses) ? store.state.meta.skywriterGuestImageStatuses : [];
    shell.setHeader({
      title: t('pages.skywriter.guestImages.title'),
      subtitle: t('pages.skywriter.guestImages.subtitle'),
      actionsHtml: `<button type="button" class="btn btn-outline-secondary btn-sm" data-skywriter-refresh><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.refresh'))}</button>${canCreate ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-add-guest-image><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.guestImages.add'))}</button>` : ''}`,
    });
    shell.contentEl.innerHTML = `<div data-skywriter-guest-images-page>
      <section class="tt-card mb-3" data-skywriter-guest-image-filters>
        <div class="tt-card-body">
          <form class="row g-2 align-items-end" data-skywriter-guest-image-filter-form>
            <div class="col-md-5"><label class="form-label small mb-1" for="skywriter-guest-image-search">${escapeHtml(t('pages.skywriter.guestImages.searchLabel'))}</label><input class="form-control form-control-sm" id="skywriter-guest-image-search" name="search" maxlength="160" value="${skywriterEscape(filters.search)}" placeholder="${escapeHtml(t('pages.skywriter.guestImages.searchPlaceholder'))}"></div>
            <div class="col-md-3"><label class="form-label small mb-1" for="skywriter-guest-image-scope">${escapeHtml(t('pages.skywriter.guestImages.colScope'))}</label><select class="form-select form-select-sm" id="skywriter-guest-image-scope" name="scope"><option value="">${escapeHtml(t('pages.skywriter.guestImages.allScopes'))}</option>${scopes.map((row) => `<option value="${skywriterEscape(row.id)}"${filters.scope === row.id ? ' selected' : ''}>${escapeHtml(t(`domain.skywriter.guestImageScope.${row.id}`) || row.label || row.id)}</option>`).join('')}</select></div>
            <div class="col-md-3"><label class="form-label small mb-1" for="skywriter-guest-image-status">${escapeHtml(t('pages.skywriter.colStatus'))}</label><select class="form-select form-select-sm" id="skywriter-guest-image-status" name="status"><option value="">${escapeHtml(t('pages.skywriter.guestImages.allStatuses'))}</option>${statuses.map((row) => `<option value="${skywriterEscape(row.id)}"${filters.status === row.id ? ' selected' : ''}>${escapeHtml(row.label || row.id)}</option>`).join('')}</select></div>
            <div class="col-md-1 d-grid"><button type="submit" class="btn btn-outline-primary btn-sm">${escapeHtml(t('pages.skywriter.guestImages.apply'))}</button></div>
          </form>
        </div>
      </section>
      <section class="tt-card tt-table-card" data-skywriter-guest-images>
        ${renderCardHead({ titleHtml: `<i class="bi bi-cloud-arrow-down me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.guestImages.title'))} (${images.length})`, subtitleHtml: escapeHtml(t('pages.skywriter.guestImages.subtitle')) })}
        <div class="tt-card-body">${images.length ? `<div class="table-responsive"><table class="table table-sm tt-table align-middle mb-0" data-skywriter-guest-images-table>
          <thead><tr><th scope="col">${escapeHtml(t('pages.skywriter.colName'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.guestImages.colScope'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.guestImages.colImage'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.guestImages.colCapabilities'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.guestImages.colChecksum'))}</th><th scope="col">${escapeHtml(t('pages.skywriter.colStatus'))}</th><th scope="col" class="text-end">${escapeHtml(t('pages.skywriter.colActions'))}</th></tr></thead>
          <tbody>${images.map((image) => {
            const access = image.access || {};
            const canEdit = access.update === true;
            const canDelete = access.delete === true;
            const firmwareText = (image.firmwares || []).map((fw) => String(fw).toLowerCase() === 'uefi' ? 'UEFI' : (String(fw).toLowerCase() === 'bios' ? 'BIOS' : String(fw))).join(', ');
            const modeText = (image.provisioningModes || []).join(', ');
            return `<tr data-skywriter-guest-image-row="${skywriterEscape(image.id)}">
              <td><span class="fw-semibold">${skywriterEscape(image.name)}</span><div class="small text-body-secondary tt-mono">${skywriterEscape(image.id)}</div>${image.description ? `<div class="small text-body-secondary">${skywriterEscape(image.description)}</div>` : ''}</td>
              <td>${badge(image.scopeLabel || image.scope || 'tenant', image.scope === 'platform' ? 'info' : 'secondary')}</td>
              <td class="small">${skywriterEscape(`${image.distroLabel || image.distro || ''} ${image.version || ''} ${image.release || ''}`.trim())}<div class="text-body-secondary">${skywriterEscape(`${image.architecture || ''} · ${image.formatLabel || image.format || ''} · ${image.sizeGiB ?? 0} GiB`)}</div></td>
              <td class="small">${image.cloudInit ? badge(t('pages.skywriter.guestImages.cloudInit'), 'success') : ''} ${image.guestTools ? badge(t('pages.skywriter.guestImages.guestTools'), 'secondary') : ''}${firmwareText ? `<div class="text-body-secondary">${escapeHtml(t('pages.skywriter.guestImages.firmware', { firmware: firmwareText }))}</div>` : ''}${modeText ? `<div class="text-body-secondary">${skywriterEscape(modeText)}</div>` : ''}</td>
              <td class="small"><div class="tt-mono" title="${skywriterEscape(image.checksum || '')}">${skywriterEscape(String(image.checksum || '').slice(0, 23))}${String(image.checksum || '').length > 23 ? '…' : ''}</div><div class="text-body-secondary">${skywriterEscape(image.sourceType || '')}</div></td>
              <td>${skywriterStatusBadge(image.status, image.statusLabel || skywriterStateLabel(image.status || 'active'))}</td>
              <td class="text-end text-nowrap">
                ${canEdit ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-guest-image="${skywriterEscape(image.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button>` : ''}
                ${canDelete ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-guest-image="${skywriterEscape(image.id)}" data-skywriter-guest-image-name="${skywriterEscape(image.name || image.id)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
                ${!canEdit && !canDelete ? `<span class="small text-body-secondary">${escapeHtml(t('pages.skywriter.guestImages.readOnly'))}</span>` : ''}
              </td>
            </tr>`;
          }).join('')}</tbody></table></div>` : renderEmptyState({ icon: 'bi-cloud-arrow-down', contentHtml: escapeHtml(t('pages.skywriter.guestImages.empty')), actionsHtml: canCreate ? `<button type="button" class="btn btn-primary btn-sm" data-skywriter-add-guest-image-card><i class="bi bi-plus-lg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.guestImages.add'))}</button>` : '' })}</div>
      </section>
    </div>`;
    enhanceSkywriterTables(shell.contentEl);
    const reload = () => load().catch(showLoadFailed);
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', reload);
    shell.actionsEl.querySelector('[data-skywriter-add-guest-image]')?.addEventListener('click', () => openGuestImageModal(null, reload));
    shell.contentEl.querySelector('[data-skywriter-add-guest-image-card]')?.addEventListener('click', () => openGuestImageModal(null, reload));
    shell.contentEl.querySelector('[data-skywriter-guest-image-filter-form]')?.addEventListener('submit', (event) => {
      event.preventDefault();
      const form = new FormData(event.currentTarget);
      filters.search = String(form.get('search') || '').trim();
      filters.scope = String(form.get('scope') || '');
      filters.status = String(form.get('status') || '');
      reload();
    });
    shell.contentEl.querySelectorAll('[data-skywriter-edit-guest-image]').forEach((button) => {
      const image = images.find((row) => row.id === button.dataset.skywriterEditGuestImage);
      if (image) button.addEventListener('click', () => openGuestImageModal(image, reload));
    });
    shell.contentEl.querySelectorAll('[data-skywriter-delete-guest-image]').forEach((button) => {
      button.addEventListener('click', async () => {
        const id = button.dataset.skywriterDeleteGuestImage;
        const name = button.dataset.skywriterGuestImageName || id;
        const ok = await confirmDialog({ title: t('pages.skywriter.guestImages.deleteTitle'), message: t('pages.skywriter.guestImages.deleteMessage', { name }), confirmLabel: t('pages.skywriter.delete'), variant: 'danger' });
        if (!ok) return;
        button.disabled = true;
        try {
          await dataSource.deleteSkywriterGuestImage(id);
          toast(t('pages.skywriter.guestImages.deletedToast'), { type: 'success', title: t('pages.skywriter.title') });
          await reload();
        } catch (error) {
          button.disabled = false;
          toast(error?.message || t('pages.skywriter.guestImages.actionFailed'), { type: 'danger', title: t('pages.skywriter.title') });
        }
      });
    });
  };
  const showLoadFailed = (error) => { shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.guestImages.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); };
  try { await load(); } catch (error) { if (errorStatus(error) === 403) throw error; shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.guestImages.loadFailed'));
  enhanceSkywriterTables(shell.contentEl); }
}

function renderPlaceholder(shell, sectionKey) {
  const entry = PLACEHOLDER_SECTIONS[sectionKey] || PLACEHOLDER_SECTIONS.hosts;
  shell.setHeader({
    title: t(entry.titleKey),
    subtitle: t(entry.subtitleKey),
    actionsHtml: '',
  });
  shell.contentEl.innerHTML = `<div data-skywriter-placeholder="${skywriterEscape(sectionKey)}">
    <section class="tt-card">
      <div class="tt-card-body text-center py-5">
        <span class="tt-stat-icon tt-stat-icon--secondary mx-auto mb-3" style="width:56px;height:56px;font-size:1.5rem;"><i class="bi ${escapeHtml(entry.icon)}" aria-hidden="true"></i></span>
        <h2 class="h5 fw-bold mb-2">${escapeHtml(t(entry.titleKey))}</h2>
        <p class="text-body-secondary mb-2">${escapeHtml(t(entry.subtitleKey))}</p>
        <p class="text-body-secondary small mb-3">${escapeHtml(t('pages.skywriter.placeholder.stageMessage'))}</p>
        <div class="d-flex justify-content-center flex-wrap gap-2">
          <a class="btn btn-outline-primary btn-sm" href="#/skywriter/sites">${escapeHtml(t('pages.skywriter.placeholder.goSites'))}</a>
          <a class="btn btn-outline-secondary btn-sm" href="#/skywriter/operations">${escapeHtml(t('pages.skywriter.placeholder.goOperations'))}</a>
        </div>
      </div>
    </section>
  </div>`;
  enhanceSkywriterTables(shell.contentEl);
}

/** Single page entry used by every Skywriter route. */
export async function renderSkywriterPage(ctx = {}) {
  const path = cleanPath(ctx);
  if (!hasAnyCapability(['app:skywriter:view'])) {
    renderErrorPage({
      path,
      kind: 'forbidden',
      pluginId: 'skywriter',
      message: t('pages.skywriter.noViewPermission'),
    });
    return;
  }
  const shell = renderShell({
    path,
    title: t('pages.skywriter.title'),
    subtitle: t('pages.skywriter.subtitle'),
    contentHtml: renderLoadingCard({ title: t('pages.skywriter.loading'), lines: [70, 100] }),
  });
  renderSkywriterSidebar(shell, activeKeyForPath(path));
  try {
    const siteMatch = /^\/skywriter\/sites\/([^/]+)$/.exec(path);
    const hostMatch = /^\/skywriter\/hosts\/([^/]+)$/.exec(path);
    const operationMatch = /^\/skywriter\/operations\/([^/]+)$/.exec(path);
    const planMatch = /^\/skywriter\/plans\/([^/]+)$/.exec(path);
    const rolloutMatch = /^\/skywriter\/upgrades\/([^/]+)$/.exec(path);
    const siteCellMatch = /^\/skywriter\/site-cells\/([^/]+)$/.exec(path);
    if (siteCellMatch) await renderSiteCellDetail(shell, decodeURIComponent(siteCellMatch[1]));
    else if (siteMatch) await renderSiteDetail(shell, decodeURIComponent(siteMatch[1]));
    else if (hostMatch) await renderHostDetail(shell, decodeURIComponent(hostMatch[1]));
    else if (operationMatch) await renderOperationDetail(shell, decodeURIComponent(operationMatch[1]));
    else if (rolloutMatch) await renderRolloutDetail(shell, decodeURIComponent(rolloutMatch[1]));
    else if (planMatch) await renderPlanDetail(shell, decodeURIComponent(planMatch[1]));
    else if (path === '/skywriter/sites') await renderSites(shell, ctx);
    else if (path === '/skywriter/site-cells') await renderSiteCells(shell);
    else if (path === '/skywriter/hosts') await renderHosts(shell, ctx);
    else if (path === '/skywriter/storage') await renderStorage(shell);
    else if (path === '/skywriter/networks') await renderNetworks(shell);
    else if (path === '/skywriter/virtual-machines') await renderVirtualMachines(shell);
    else if (path === '/skywriter/images') await renderGuestImages(shell);
    else if (path === '/skywriter/usage') await renderUsage(shell);
    else if (path === '/skywriter/alerts') await renderAlerts(shell);
    else if (path === '/skywriter/backups') await renderBackups(shell);
    else if (path === '/skywriter/recovery') await renderRecovery(shell);
    else if (path === '/skywriter/upgrades') await renderUpgrades(shell);
    else if (path === '/skywriter/healing') await renderHealing(shell);
    else if (path === '/skywriter/approvals') await renderApprovals(shell);
    else if (path === '/skywriter/operations') await renderOperations(shell);
    else if (path === '/skywriter/plans') await renderPlans(shell);
    else if (path === '/skywriter/audit-log') await renderAuditLog(shell);
    else if (path === '/skywriter' || path === '/skywriter/') await renderOverview(shell, ctx);
    else renderPlaceholder(shell, path.replace(/^\/skywriter\//, '').split('/')[0] || 'hosts');
  } catch (error) {
    if (ctx?.isCurrent && !ctx.isCurrent()) return;
    if (errorStatus(error) === 403) {
      renderPluginLoadError(ctx, error, { path, pluginId: 'skywriter' });
      return;
    }
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.unavailable'));
    enhanceSkywriterTables(shell.contentEl);
  }
}
