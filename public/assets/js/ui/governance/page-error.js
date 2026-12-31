import { pageErrorHtml, errorStatus, renderErrorPage as renderBaseErrorPage } from '../page-error.js';
import { renderGovernanceSidebar } from './sidebar.js';
import { hasGovernanceSlotContext } from './shell.js';

export { pageErrorHtml, errorStatus };

export function renderErrorPage(options = {}) {
  if (hasGovernanceSlotContext()) throw new Error(options.message || options.error?.message || 'Governance page error.');
  const shell = renderBaseErrorPage({ ...options, pluginId: 'governance' });
  if (shell?.sidebarBodyEl && (Number(options.error?.status ?? options.error?.statusCode ?? 0) !== 403)) {
    const path = options.path || '';
    const active = path.startsWith('/governance/audit') ? 'audit' : (path.startsWith('/governance/compliance') ? 'compliance' : (path.startsWith('/governance/services') ? 'services' : (path.startsWith('/governance/privacy') ? 'privacy' : 'lifecycle')));
    renderGovernanceSidebar(shell, active);
  }
  return shell;
}

export function renderPluginLoadError(navCtx, error, options = {}) {
  if (navCtx?.isCurrent && !navCtx.isCurrent()) return null;
  if (hasGovernanceSlotContext()) throw error;
  return renderErrorPage({
    path: options.path || navCtx?.path || '',
    error,
    title: options.title,
    notFoundLabel: options.notFoundLabel,
    backHref: options.backHref,
    backLabel: options.backLabel,
  });
}
