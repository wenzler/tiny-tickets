/**
 * Skywriter - declarative infrastructure control-plane app shell.
 * Stage 1 foundation: overview, platform fleet sites, tenant operations and
 * observed projections, audit log and Microsoft-style sentence-case navigation.
 */
import { dataSource } from '../data/index.js';
import { store } from '../core/store.js';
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
  skywriterProviderModeLabel, skywriterSafeJson, skywriterSiteLabel, skywriterStateLabel, skywriterStatusBadge,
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


function safeExternalUrl(value) {
  if (!value) return '';
  try {
    const url = new URL(String(value), window.location.origin);
    return url.protocol === 'http:' || url.protocol === 'https:' ? url.href : '';
  } catch (error) {
    return '';
  }
}

function ilaPointerHtml(ilaRef, { detailed = false } = {}) {
  if (!ilaRef || !ilaRef.id) {
    return detailed
      ? `<span class="text-body-secondary" data-skywriter-ila-empty>${escapeHtml(t('pages.skywriter.host.noIlaPointer'))}</span>`
      : '-';
  }
  const label = ilaRef.label || ilaRef.id;
  const url = safeExternalUrl(ilaRef.url);
  const link = url
    ? `<a class="fw-semibold" href="${skywriterEscape(url)}" target="_blank" rel="noopener noreferrer" data-skywriter-ila-link="${skywriterEscape(ilaRef.id)}">${skywriterEscape(label)} <i class="bi bi-box-arrow-up-right small" aria-hidden="true"></i></a>`
    : `<span class="fw-semibold" data-skywriter-ila-text="${skywriterEscape(ilaRef.id)}">${skywriterEscape(label)}</span>`;
  if (!detailed) return link;
  return `<div data-skywriter-ila-pointer="${skywriterEscape(ilaRef.id)}">${link}<div class="small text-body-secondary tt-mono">${skywriterEscape(ilaRef.id)}</div>${url ? `<div class="small text-break">${skywriterEscape(url)}</div>` : ''}${ilaRef.lastResolvedAt ? `<div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.host.lastResolved', { time: skywriterDate(ilaRef.lastResolvedAt) }))}</div>` : ''}</div>`;
}

function hostRowHtml(host, canManage) {
  const canEdit = canOperation('skywriter_kvm_host', 'update', host, { capabilityFallback: [] });
  const canDelete = canOperation('skywriter_kvm_host', 'delete', host, { capabilityFallback: [] });
  const redacted = Array.isArray(host.redactedFields) ? host.redactedFields : [];
  const ilaCell = redacted.includes('ilaRef')
    ? `<span class="text-body-secondary small">${escapeHtml(t('pages.skywriter.host.ilaHidden'))}</span>`
    : ilaPointerHtml(host.ilaRef);
  return `<tr data-skywriter-host-row="${skywriterEscape(host.id)}">
    <td><a class="fw-semibold" href="#/skywriter/hosts/${encodeURIComponent(host.id)}">${skywriterEscape(host.name)}</a><div class="small text-body-secondary">${skywriterEscape(host.hostname || host.description || '-')}</div></td>
    <td>${skywriterEscape(host.siteName || host.siteId || '-')}${host.clusterName ? `<div class="small text-body-secondary">${skywriterEscape(host.clusterName)}</div>` : ''}</td>
    <td>${skywriterStatusBadge(host.state, host.stateLabel || skywriterStateLabel(host.state))}${Number(host.desiredGeneration || 0) ? `<div class="small text-body-secondary">${escapeHtml(t('pages.skywriter.host.desiredGenerationShort', { value: String(host.desiredGeneration) }))}</div>` : ''}</td>
    <td>${skywriterStatusBadge(host.observedState, host.observedStateLabel || skywriterStateLabel(host.observedState))}${host.hasDrift ? ` ${badge(t('pages.skywriter.host.drift'), 'warning')}` : ''}</td>
    <td data-skywriter-host-ila-cell>${ilaCell}</td>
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
            ${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-cluster="${skywriterEscape(cluster.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button> <button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-delete-cluster="${skywriterEscape(cluster.id)}" data-skywriter-cluster-name="${skywriterEscape(cluster.name)}">${escapeHtml(t('pages.skywriter.delete'))}</button>` : ''}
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
    const ila = host && host.ilaRef ? host.ilaRef : {};
    const values = host ? {
      name: host.name || '', hostname: host.hostname || '', siteId: host.siteId || '', clusterId: host.clusterId || '',
      cpuCores: host.cpuCores ?? 0, memoryGiB: host.memoryGiB ?? 0,
      ilaRef: ila.id || '', ilaRefUrl: ila.url || '', ilaRefLabel: ila.label || '',
      description: host.description || '',
    } : {};
    const result = await openFormModal({
      title: host ? t('pages.skywriter.editHost') : t('pages.skywriter.addHost'),
      formName: 'skywriter_host',
      values,
      submitLabel: host ? t('pages.skywriter.saveHost') : t('pages.skywriter.addHost'),
      onSubmit: async (payload) => {
        const ilaPayload = {};
        const ilaId = String(payload.ilaRef || '').trim();
        const ilaUrl = String(payload.ilaRefUrl || '').trim();
        const ilaLabel = String(payload.ilaRefLabel || '').trim();
        if (ilaId) ilaPayload.id = ilaId;
        if (ilaUrl) ilaPayload.url = ilaUrl;
        if (ilaLabel) ilaPayload.label = ilaLabel;
        const body = {
          name: payload.name, hostname: payload.hostname, siteId: payload.siteId, clusterId: payload.clusterId || '',
          cpuCores: payload.cpuCores, memoryGiB: payload.memoryGiB, description: payload.description,
          ilaRef: Object.keys(ilaPayload).length ? ilaPayload : null,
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
              <label class="form-label small mb-1" for="skywriter-host-ila-filter">${escapeHtml(t('pages.skywriter.hosts.ilaFilter'))}</label>
              <select class="form-select form-select-sm" id="skywriter-host-ila-filter" name="ila">
                <option value="">${escapeHtml(t('pages.skywriter.hosts.ilaAny'))}</option>
                <option value="linked"${filters.ila === 'linked' ? ' selected' : ''}>${escapeHtml(t('pages.skywriter.hosts.ilaLinked'))}</option>
                <option value="unlinked"${filters.ila === 'unlinked' ? ' selected' : ''}>${escapeHtml(t('pages.skywriter.hosts.ilaUnlinked'))}</option>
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
              <th scope="col">${escapeHtml(t('pages.skywriter.host.ilaPointer'))}</th>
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
    shell.actionsEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => load().catch(showLoadFailed));
    shell.contentEl.querySelector('[data-skywriter-refresh]')?.addEventListener('click', () => load().catch(showLoadFailed));
    shell.contentEl.querySelector('[data-skywriter-host-filter-form]')?.addEventListener('submit', async (event) => {
      event.preventDefault();
      const form = event.currentTarget;
      filters.search = form.querySelector('[name="search"]')?.value || '';
      filters.ila = form.querySelector('[name="ila"]')?.value || '';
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
  }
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
    shell.setHeader({
      title: `${t('pages.skywriter.host.title')}: ${host.name || host.id}`,
      subtitle: t('pages.skywriter.host.subtitle'),
      actionsHtml: `<a class="btn btn-outline-secondary btn-sm" href="#/skywriter/hosts">${escapeHtml(t('pages.skywriter.backToHosts'))}</a>${canEnroll ? `<button type="button" class="btn btn-outline-success btn-sm" data-skywriter-enroll-host="${skywriterEscape(host.id)}">${escapeHtml(t('pages.skywriter.enrollHost'))}</button>` : ''}${canReimage ? `<button type="button" class="btn btn-outline-warning btn-sm" data-skywriter-reimage-host="${skywriterEscape(host.id)}">${escapeHtml(t('pages.skywriter.reimageHost'))}</button>` : ''}${canRetire ? `<button type="button" class="btn btn-outline-danger btn-sm" data-skywriter-retire-host="${skywriterEscape(host.id)}">${escapeHtml(t('pages.skywriter.retireHost'))}</button>` : ''}${canManage ? `<button type="button" class="btn btn-outline-primary btn-sm" data-skywriter-edit-host="${skywriterEscape(host.id)}">${escapeHtml(t('pages.skywriter.edit'))}</button>` : ''}`,
    });
    const ilaHtml = redacted.includes('ilaRef')
      ? `<div class="text-body-secondary small" data-skywriter-ila-redacted>${escapeHtml(t('pages.skywriter.host.ilaHidden'))}</div>`
      : ilaPointerHtml(host.ilaRef, { detailed: true });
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
          <section class="tt-card h-100" data-skywriter-host-ila>
            ${renderCardHead({ titleHtml: `<i class="bi bi-link-45deg me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.host.ilaPointer'))}` })}
            <div class="tt-card-body">${ilaHtml}</div>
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
      <section class="tt-card tt-table-card" data-skywriter-host-operations>
        ${renderCardHead({ titleHtml: `<i class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>${escapeHtml(t('pages.skywriter.host.operations'))} (${operations.length})` })}
        <div class="tt-card-body">${operations.length ? operationsTableHtml(operations) : renderEmptyState({ icon: 'bi-arrow-repeat', contentHtml: escapeHtml(t('pages.skywriter.host.noOperations')) })}</div>
      </section>
    </div>`;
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
    bindOperationActions(shell, load);
  };
  try {
    await load();
  } catch (error) {
    if (errorStatus(error) === 403) throw error;
    shell.contentEl.innerHTML = pageErrorHtml(error, t('pages.skywriter.host.loadFailed'));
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
    const hostMatch = /^\/skywriter\/hosts\/([^/]+)$/.exec(path);
    const operationMatch = /^\/skywriter\/operations\/([^/]+)$/.exec(path);
    if (siteMatch) await renderSiteDetail(shell, decodeURIComponent(siteMatch[1]));
    else if (hostMatch) await renderHostDetail(shell, decodeURIComponent(hostMatch[1]));
    else if (operationMatch) await renderOperationDetail(shell, decodeURIComponent(operationMatch[1]));
    else if (path === '/skywriter/sites') await renderSites(shell, ctx);
    else if (path === '/skywriter/hosts') await renderHosts(shell, ctx);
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
