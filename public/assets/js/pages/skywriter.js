/**
 * Skywriter - declarative infrastructure control-plane app shell.
 * Stage 1 foundation: overview, platform fleet sites, tenant operations and
 * observed projections, audit log and Microsoft-style sentence-case navigation.
 */
import { dataSource } from '../data/index.js';
import { canOperation, hasAnyCapability } from '../core/authorization.js';
import { renderShell } from '../ui/shell.js';
import { openFormModal } from '../ui/modal.js';
import { escapeHtml, badge, toast, confirmDialog } from '../core/dom.js';
import { renderAlert, renderCardHead, renderEmptyState, renderLinkStatCard, renderLoadingCard } from '../ui/components.js';
import { renderErrorPage, pageErrorHtml, renderPluginLoadError, errorStatus } from '../ui/page-error.js';
import { renderSkywriterSidebar } from '../ui/plugin-sidebar.js';
import { t } from '../i18n/messages.js';
import {
  skywriterDate, skywriterEscape, skywriterOperationTypeLabel, skywriterProviderHealthSummary,
  skywriterProviderModeLabel, skywriterSafeJson, skywriterSiteLabel, skywriterStatusBadge,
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
  if (path.startsWith('/skywriter/sites')) return 'sites';
  if (path.startsWith('/skywriter/hosts')) return 'hosts';
  if (path.startsWith('/skywriter/virtual-machines')) return 'virtual-machines';
  if (path.startsWith('/skywriter/storage')) return 'storage';
  if (path.startsWith('/skywriter/networks')) return 'networks';
  if (path.startsWith('/skywriter/templates')) return 'templates';
  if (path.startsWith('/skywriter/images')) return 'images';
  if (path.startsWith('/skywriter/operations')) return 'operations';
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
        <td>${operation.siteId ? `<a href="#/skywriter/sites/${encodeURIComponent(operation.siteId)}">${skywriterEscape(operation.siteId)}</a>` : '-'}</td>
        <td>${skywriterEscape(operation.resourceType || '-')}${operation.resourceId ? ` / ${skywriterEscape(operation.resourceId)}` : ''}</td>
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
    const features = Array.isArray(capabilities.features) ? capabilities.features : [];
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
      <section class="tt-card tt-table-card" data-skywriter-overview-operations>
        ${renderCardHead({ titleHtml: `<i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.overview.recentOperations'))}`, actionsHtml: `<a class="small" href="#/skywriter/operations">${escapeHtml(t('pages.skywriter.overview.viewAllOperations'))}</a>` })}
        <div class="tt-card-body">${operations.length ? operationsTableHtml(operations) : renderEmptyState({ icon: 'bi-arrow-repeat', contentHtml: escapeHtml(t('pages.skywriter.overview.noOperations')) })}</div>
      </section>
    </div>`;
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => load().catch(showPageLoadError));
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => load().catch(showPageLoadError));
    shell.actionsEl.querySelector('[data-skywriter-add-site]')?.addEventListener('click', () => openSiteModal(null, load));
    bindOperationActions(shell, load);
  };
  const showPageLoadError = (error) => {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.unavailable'));
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.unavailable'));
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
  }
}

async function renderSiteDetail(shell, siteId) {
  const load = async () => {
    const site = await dataSource.getSkywriterSite(siteId);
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
      <section class="tt-card tt-table-card" data-skywriter-site-operations>
        ${renderCardHead({ titleHtml: `<i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.site.operations'))} (${operations.length})` })}
        <div class="tt-card-body">${operations.length ? operationsTableHtml(operations) : renderEmptyState({ icon: 'bi-arrow-repeat', contentHtml: escapeHtml(t('pages.skywriter.site.noOperations')) })}</div>
      </section>
    </div>`;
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
    bindOperationActions(shell, load);
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.site.loadFailed'));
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
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => load().catch(showLoadFailed));
    bindOperationActions(shell, load);
  };
  const showLoadFailed = (error) => {
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.operations.loadFailed'));
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.operations.loadFailed'));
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
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colSite'))}</dt><dd class="col-7">${operation.siteId ? `<a href="#/skywriter/sites/${encodeURIComponent(operation.siteId)}">${skywriterEscape(operation.siteId)}</a>` : '-'}</dd>
                <dt class="col-5">${escapeHtml(t('pages.skywriter.colResource'))}</dt><dd class="col-7">${skywriterEscape(`${operation.resourceType || '-'} / ${operation.resourceId || '-'}`)}</dd>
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
    bindOperationActions(shell, load);
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.operation.loadFailed'));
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
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.auditLog.loadFailed'));
  }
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
    const operationMatch = /^\/skywriter\/operations\/([^/]+)$/.exec(path);
    if (siteMatch) await renderSiteDetail(shell, decodeURIComponent(siteMatch[1]));
    else if (operationMatch) await renderOperationDetail(shell, decodeURIComponent(operationMatch[1]));
    else if (path === '/skywriter/sites') await renderSites(shell, ctx);
    else if (path === '/skywriter/operations') await renderOperations(shell);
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
  }
}
