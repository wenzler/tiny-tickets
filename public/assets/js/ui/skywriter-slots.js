/**
 * Skywriter fleet/compute/resource custom slot adapters (#143).
 * Mounts the existing Skywriter screens inside framework-projected slots,
 * routing service calls through the projected method client.
 */
import { registerFrameworkSlot } from '../framework/slots.js';
import { setSkywriterDataContext } from './skywriter-data.js';
import { escapeHtml, toast } from '../core/dom.js';
import { renderAlert } from './components.js';
import { t } from '../i18n/messages.js';
import {
  renderOverview, renderSites, renderSiteDetail, renderSiteCells, renderSiteCellDetail,
  renderHosts, renderHostDetail, renderStorage, renderNetworks, renderVirtualMachines,
  renderGuestImages,
} from '../pages/skywriter.js';

function updateHeader(meta = {}) {
  const titleEl = document.querySelector('[data-framework-title]');
  if (titleEl && meta.title) titleEl.textContent = String(meta.title);
  const subEl = document.querySelector('[data-framework-subtitle]');
  if (subEl && meta.subtitle !== undefined) subEl.textContent = String(meta.subtitle);
  const actionsEl = document.querySelector('[data-framework-page-actions]');
  if (actionsEl && meta.actionsHtml !== undefined) actionsEl.innerHTML = String(meta.actionsHtml);
}

function mountSkywriterSlot(api, render, options = {}) {
  const root = document.createElement('div');
  root.className = 'tt-skywriter-slot';
  root.innerHTML = `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.skywriter.loading'))}</div></div>`;
  setTimeout(() => {
    const host = document.querySelector('[data-framework-content]');
    if (host) host.replaceChildren(root);
    const actionsEl = document.querySelector('[data-framework-page-actions]');
    root.className = 'tt-skywriter-slot';
    const shell = {
      root,
      contentEl: root,
      actionsEl: actionsEl || { innerHTML: '', querySelectorAll: () => [], querySelector: () => null },
      setHeader(meta = {}) { updateHeader(meta); },
    };
    const params = api?.routeParams || {};
    const query = api?.routeQuery || {};
    const path = options.path || String(window.location.hash || '').replace(/^#/, '').split('?')[0] || '/skywriter';
    setSkywriterDataContext(api);
    Promise.resolve()
      .then(() => options.detail ? render(shell, options.paramKey ? params[options.paramKey] : Object.values(params)[0]) : render(shell, { path, query, params, isCurrent: () => true }))
      .catch((error) => {
        root.innerHTML = renderAlert({ tone: 'danger', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(error?.message || t('pages.skywriter.unavailable')) });
        toast(error?.message || t('pages.skywriter.unavailable'), { type: 'danger' });
      });
  }, 0);
  return root;
}

export async function skywriterOverviewSlot(api) { return mountSkywriterSlot(api, renderOverview, { path: '/skywriter' }); }
export async function skywriterSitesSlot(api) { return mountSkywriterSlot(api, renderSites, { path: '/skywriter/sites' }); }
export async function skywriterSiteDetailSlot(api) { return mountSkywriterSlot(api, renderSiteDetail, { path: '/skywriter/sites/:id', detail: true, paramKey: 'id' }); }
export async function skywriterSiteCellsSlot(api) { return mountSkywriterSlot(api, renderSiteCells, { path: '/skywriter/site-cells' }); }
export async function skywriterSiteCellDetailSlot(api) { return mountSkywriterSlot(api, renderSiteCellDetail, { path: '/skywriter/site-cells/:id', detail: true, paramKey: 'id' }); }
export async function skywriterHostsSlot(api) { return mountSkywriterSlot(api, renderHosts, { path: '/skywriter/hosts' }); }
export async function skywriterHostDetailSlot(api) { return mountSkywriterSlot(api, renderHostDetail, { path: '/skywriter/hosts/:id', detail: true, paramKey: 'id' }); }
export async function skywriterVirtualMachinesSlot(api) { return mountSkywriterSlot(api, renderVirtualMachines, { path: '/skywriter/virtual-machines' }); }
export async function skywriterStorageSlot(api) { return mountSkywriterSlot(api, renderStorage, { path: '/skywriter/storage' }); }
export async function skywriterNetworksSlot(api) { return mountSkywriterSlot(api, renderNetworks, { path: '/skywriter/networks' }); }
export async function skywriterGuestImagesSlot(api) { return mountSkywriterSlot(api, renderGuestImages, { path: '/skywriter/images' }); }

export function registerSkywriterSlots() {
  registerFrameworkSlot('skywriter-overview', skywriterOverviewSlot);
  registerFrameworkSlot('skywriter-sites', skywriterSitesSlot);
  registerFrameworkSlot('skywriter-site-detail', skywriterSiteDetailSlot);
  registerFrameworkSlot('skywriter-site-cells', skywriterSiteCellsSlot);
  registerFrameworkSlot('skywriter-site-cell-detail', skywriterSiteCellDetailSlot);
  registerFrameworkSlot('skywriter-hosts', skywriterHostsSlot);
  registerFrameworkSlot('skywriter-host-detail', skywriterHostDetailSlot);
  registerFrameworkSlot('skywriter-virtual-machines', skywriterVirtualMachinesSlot);
  registerFrameworkSlot('skywriter-storage', skywriterStorageSlot);
  registerFrameworkSlot('skywriter-networks', skywriterNetworksSlot);
  registerFrameworkSlot('skywriter-guest-images', skywriterGuestImagesSlot);
}

registerSkywriterSlots();
