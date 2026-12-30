import { pageErrorHtml, errorStatus, renderErrorPage as renderBaseErrorPage } from '../page-error.js';
import { renderDrawerSidebar } from './sidebar.js';
import { hasDrawerSlotContext } from './shell.js';
import { store } from '../../core/store.js';

export { pageErrorHtml, errorStatus };

export function renderErrorPage(options = {}) {
  if (hasDrawerSlotContext()) throw new Error(options.message || options.error?.message || 'Doc Drawer page error.');
  const shell = renderBaseErrorPage({ ...options, pluginId: 'doc_drawer' });
  if (shell?.sidebarBodyEl) {
    const drawers = Array.isArray(store.state.meta?.drawers) ? store.state.meta.drawers : [];
    const path = options.path || '';
    const match = /^\/drawer\/drawers\/([^/]+)/.exec(path);
    renderDrawerSidebar(shell, { drawers, activeDrawerId: match ? decodeURIComponent(match[1]) : '', view: match ? 'space' : 'home' });
  }
  return shell;
}

export function renderPluginLoadError(navCtx, error, options = {}) {
  if (navCtx?.isCurrent && !navCtx.isCurrent()) return null;
  if (hasDrawerSlotContext()) throw error;
  return renderErrorPage({
    path: options.path || navCtx?.path || '',
    error,
    title: options.title,
    notFoundLabel: options.notFoundLabel,
    backHref: options.backHref,
    backLabel: options.backLabel,
  });
}
