/**
 * Doc Drawer framework custom slot adapters. Mounts rich drawer screens inside
 * framework-projected slots and routes every service call through the
 * projected method client.
 */
import { registerFrameworkSlot } from '../../framework/slots.js';
import { setDrawerDataContext } from './data.js';
import { setDrawerSlotContext } from './shell.js';
import { escapeHtml, toast } from '../../core/dom.js';
import { renderAlert } from '../components.js';
import { t } from '../../i18n/messages.js';
import { renderDrawerHomePage } from './drawer.js';
import { renderDrawerSpacePage } from './drawer-space.js';
import { renderDrawerPagePage } from './drawer-page.js';
import { renderDrawerEditorPage } from './drawer-editor.js';
import { renderDrawerHistoryPage } from './drawer-history.js';
import { renderDrawerFilePage } from './drawer-file.js';

function currentRoutePath(api, fallback) {
  const route = api?.screen?.metadata?.route || api?.screen?.route;
  if (typeof route === 'string' && route.startsWith('/')) return route;
  const hash = String(window.location.hash || '').replace(/^#/, '').split('?')[0];
  return hash && hash.startsWith('/') ? hash : fallback;
}

function mountDrawerSlot(api, render, options = {}) {
  const root = document.createElement('div');
  root.className = 'tt-drawer-slot';
  root.innerHTML = `<div class="tt-card"><div class="tt-card-body py-5 text-center text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>${escapeHtml(t('pages.drawer.loadingDrawers'))}</div></div>`;
  setTimeout(() => {
    const path = options.path || currentRoutePath(api, '/drawer');
    const navCtx = {
      path,
      query: api?.routeQuery || {},
      params: api?.routeParams || {},
      isCurrent: () => true,
    };
    setDrawerDataContext(api);
    setDrawerSlotContext({ root });
    Promise.resolve()
      .then(() => render(navCtx))
      .catch((error) => {
        root.innerHTML = renderAlert({ tone: 'danger', icon: 'bi-exclamation-triangle', contentHtml: escapeHtml(error?.message || t('pages.drawer.unableLoad')) });
        toast(error?.message || t('pages.drawer.unableLoad'), { type: 'danger' });
      });
  }, 0);
  return root;
}

export async function drawerHomeSlot(api) { return mountDrawerSlot(api, renderDrawerHomePage, { path: '/drawer' }); }
export async function drawerSpaceSlot(api) { return mountDrawerSlot(api, renderDrawerSpacePage); }
export async function drawerPageSlot(api) { return mountDrawerSlot(api, renderDrawerPagePage); }
export async function drawerEditorSlot(api) { return mountDrawerSlot(api, renderDrawerEditorPage); }
export async function drawerHistorySlot(api) { return mountDrawerSlot(api, renderDrawerHistoryPage); }
export async function drawerFileSlot(api) { return mountDrawerSlot(api, renderDrawerFilePage); }

export function registerDrawerSlots() {
  registerFrameworkSlot('drawer-home', drawerHomeSlot);
  registerFrameworkSlot('drawer-space', drawerSpaceSlot);
  registerFrameworkSlot('drawer-page', drawerPageSlot);
  registerFrameworkSlot('drawer-editor', drawerEditorSlot);
  registerFrameworkSlot('drawer-history', drawerHistorySlot);
  registerFrameworkSlot('drawer-file', drawerFileSlot);
}
registerDrawerSlots();
