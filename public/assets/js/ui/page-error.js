import { escapeHtml } from '../core/dom.js';
import { store } from '../core/store.js';
import { mainAppHash, mainAppLabel } from '../core/main-app.js';
import { renderShell } from './shell.js';
import { hydratePluginSidebar } from './plugin-sidebar.js';

/** Friendly inline error card used when a page cannot load its data. */
export function pageErrorHtml(error, title = 'Unable to load this page') {
  const message = error && error.message ? error.message : 'Something went wrong. Please try again.';
  return `
    <div class="card tt-card">
      <div class="card-body tt-card-body text-center py-5">
        <div class="tt-stat-icon mx-auto mb-3" style="--stat-color:#f0586b;width:52px;height:52px;font-size:1.4rem;">
          <i class="bi bi-cloud-slash" aria-hidden="true"></i>
        </div>
        <h2 class="h5 fw-bold mb-2">${escapeHtml(title)}</h2>
        <p class="text-body-secondary mb-3">${escapeHtml(message)}</p>
        <a class="btn btn-outline-secondary btn-sm" href="${escapeHtml(window.location.pathname + window.location.search + window.location.hash)}">
          <i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Try again
        </a>
      </div>
    </div>`;
}

/** HTTP status carried by a data-source error, or 0 when unavailable. */
export function errorStatus(error) {
  const status = Number(error?.status ?? error?.statusCode ?? 0);
  return Number.isFinite(status) ? status : 0;
}

function errorMessage(error, fallback = '') {
  const message = String(error?.message || fallback || '').trim();
  return message || 'Something went wrong. Please try again.';
}

function errorCardHtml({ code, heading, message, hint, mainHref, mainLabel, backHref, backLabel, canReload = false }) {
  return `
    <div class="tt-card" data-error-page${code ? ` data-error-code="${escapeHtml(code)}"` : ''}>
      <div class="tt-card-body tt-error-page">
        ${code ? `<div class="display-4 text-body-secondary mb-2">${escapeHtml(code)}</div>` : `<div class="tt-stat-icon mx-auto mb-3" style="--stat-color:#f0586b;width:52px;height:52px;font-size:1.4rem;"><i class="bi bi-cloud-slash" aria-hidden="true"></i></div>`}
        <h2 class="h5 fw-bold mb-2">${escapeHtml(heading)}</h2>
        <p class="text-body-secondary mb-2">${escapeHtml(message)}</p>
        ${hint ? `<p class="small text-body-secondary mb-4">${escapeHtml(hint)}</p>` : '<div class="mb-4"></div>'}
        <div class="d-flex justify-content-center flex-wrap gap-2">
          <a class="btn btn-primary" href="${escapeHtml(mainHref)}" data-error-main-app title="${escapeHtml(mainLabel)}"><i class="bi bi-house-door me-1" aria-hidden="true"></i>Go to main page</a>
          ${backHref ? `<a class="btn btn-outline-secondary" href="${escapeHtml(backHref)}" data-error-back><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(backLabel || 'Go back')}</a>` : ''}
          ${canReload ? `<a class="btn btn-outline-secondary" href="${escapeHtml(window.location.pathname + window.location.search + window.location.hash)}" data-error-reload><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>Try again</a>` : ''}
        </div>
      </div>
    </div>`;
}

/**
 * Render a full authenticated error page for 403/404/load failures. The shell
 * follows the current route's app context, hydrates the plugin sidebar with a
 * usable fallback tree, and points back to the user's configured main app.
 */
export function renderErrorPage({
  path = '',
  error = null,
  kind = '',
  title = 'Unable to load this page',
  subtitle = '',
  notFoundLabel = 'Page',
  backHref = '',
  backLabel = '',
  pluginId = '',
  message = '',
} = {}) {
  const status = kind === 'forbidden' ? 403 : kind === 'not-found' ? 404 : errorStatus(error);
  const meta = store.state.meta || {};
  const mainHref = mainAppHash(meta);
  const mainLabel = mainAppLabel(meta);

  let headerTitle;
  let headerSubtitle;
  let code;
  let heading;
  let bodyMessage;
  let hint = '';
  let canReload = false;

  if (status === 403) {
    headerTitle = 'Access denied';
    headerSubtitle = 'Your role does not include permission to open this page.';
    code = '403';
    heading = 'You do not have access to this area';
    bodyMessage = message || errorMessage(error, 'You do not have access to this area.');
    hint = 'If you believe you need this permission, ask a tenant administrator to review your role.';
  } else if (status === 404) {
    headerTitle = `${notFoundLabel} not found`;
    headerSubtitle = 'It may have been moved, deleted, or you may not have access to it.';
    code = '404';
    heading = 'We could not find that page';
    bodyMessage = message || errorMessage(error, 'The page you were looking for does not exist or is no longer available.');
    hint = 'Check the address, or go back to the main page.';
  } else {
    headerTitle = title;
    headerSubtitle = subtitle || 'The page could not be loaded.';
    heading = title;
    bodyMessage = message || errorMessage(error);
    hint = 'If this keeps happening, try again or return to the main page.';
    canReload = true;
  }

  const shell = renderShell({
    path,
    title: headerTitle,
    subtitle: headerSubtitle,
    pluginId,
    contentHtml: errorCardHtml({
      code,
      heading,
      message: bodyMessage,
      hint,
      mainHref,
      mainLabel,
      backHref,
      backLabel,
      canReload,
    }),
  });
  hydratePluginSidebar(shell, path, pluginId);
  return shell;
}

/**
 * Shared loader-error helper for plugin pages (projects, roadmap and Doc
 * Drawer). Produces a proper 404/403 page with hydrated app navigation instead
 * of leaving the plugin sidebar stuck on its loading placeholder.
 */
export function renderPluginLoadError(navCtx, error, {
  path = '',
  title = 'Unable to load this page',
  notFoundLabel = 'Page',
  backHref = '',
  backLabel = '',
  pluginId = '',
} = {}) {
  if (navCtx?.isCurrent && !navCtx.isCurrent()) return null;
  return renderErrorPage({
    path: path || navCtx?.path || '',
    error,
    title,
    notFoundLabel,
    backHref,
    backLabel,
    pluginId,
  });
}
