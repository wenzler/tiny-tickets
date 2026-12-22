import { escapeHtml } from '../core/dom.js';
import { t } from '../i18n/messages.js';
import { store } from '../core/store.js';
import { mainAppHash, mainAppLabel } from '../core/main-app.js';
import { renderShell } from './shell.js';
import { hydratePluginSidebar } from './plugin-sidebar.js';
import { activePluginForPath } from '../modules/index.js';

/** Friendly inline error card used when a page cannot load its data. */
export function pageErrorHtml(error, title = t('ui.pageError.defaultTitle')) {
  const message = error && error.message ? error.message : t('ui.pageError.defaultMessage');
  return `
    <div class="card tt-card">
      <div class="card-body tt-card-body text-center py-5">
        <div class="tt-stat-icon mx-auto mb-3" style="--stat-color:#f0586b;width:52px;height:52px;font-size:1.4rem;">
          <i class="bi bi-cloud-slash" aria-hidden="true"></i>
        </div>
        <h2 class="h5 fw-bold mb-2">${escapeHtml(title)}</h2>
        <p class="text-body-secondary mb-3">${escapeHtml(message)}</p>
        <a class="btn btn-outline-secondary btn-sm" href="${escapeHtml(window.location.pathname + window.location.search + window.location.hash)}">
          <i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('ui.pageError.tryAgain'))}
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
  return message || t('ui.pageError.defaultMessage');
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
          <a class="btn btn-primary" href="${escapeHtml(mainHref)}" data-error-main-app title="${escapeHtml(mainLabel)}"><i class="bi bi-house-door me-1" aria-hidden="true"></i>${escapeHtml(t('ui.pageError.goToMainPage'))}</a>
          ${backHref ? `<a class="btn btn-outline-secondary" href="${escapeHtml(backHref)}" data-error-back><i class="bi bi-arrow-left me-1" aria-hidden="true"></i>${escapeHtml(backLabel || t('ui.pageError.goBack'))}</a>` : ''}
          ${canReload ? `<a class="btn btn-outline-secondary" href="${escapeHtml(window.location.pathname + window.location.search + window.location.hash)}" data-error-reload><i class="bi bi-arrow-clockwise me-1" aria-hidden="true"></i>${escapeHtml(t('ui.pageError.tryAgain'))}</a>` : ''}
        </div>
      </div>
    </div>`;
}

/**
 * Render a full authenticated error page for 403/404/load failures. The shell
 * follows the current route's app context and points back to the user's
 * configured main app. 403 pages for plugin apps intentionally omit the
 * sidebar/tree entirely so denied users cannot see project, drawer or lead
 * names; other error pages hydrate the plugin sidebar with a safe fallback.
 */
export function renderErrorPage({
  path = '',
  error = null,
  kind = '',
  title = t('ui.pageError.defaultTitle'),
  subtitle = '',
  notFoundLabel = t('pages.notFound.entity'),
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
    headerTitle = t('ui.pageError.accessDeniedTitle');
    headerSubtitle = t('ui.pageError.accessDeniedSubtitle');
    code = '403';
    heading = t('ui.pageError.noAccessHeading');
    bodyMessage = message || errorMessage(error, t('ui.pageError.noAccessMessage'));
    hint = t('ui.pageError.accessHint');
  } else if (status === 404) {
    headerTitle = t('ui.pageError.notFoundTitle', { label: notFoundLabel });
    headerSubtitle = t('ui.pageError.notFoundSubtitle');
    code = '404';
    heading = t('ui.pageError.notFoundHeading');
    bodyMessage = message || errorMessage(error, t('ui.pageError.notFoundMessage'));
    hint = t('ui.pageError.notFoundHint');
  } else {
    headerTitle = title;
    headerSubtitle = subtitle || t('ui.pageError.pageCouldNotLoad');
    heading = title;
    bodyMessage = message || errorMessage(error);
    hint = t('ui.pageError.errorHint');
    canReload = true;
  }

  const routePluginId = pluginId || activePluginForPath(path, meta) || '';
  const hideSidebar = status === 403 && routePluginId !== '';
  const shell = renderShell({
    path,
    title: headerTitle,
    subtitle: headerSubtitle,
    pluginId,
    hideSidebar,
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
  if (!hideSidebar) hydratePluginSidebar(shell, path, routePluginId);
  return shell;
}

/**
 * Shared loader-error helper for plugin pages (projects, roadmap and Doc
 * Drawer). Produces a proper 404/403 page with hydrated app navigation instead
 * of leaving the plugin sidebar stuck on its loading placeholder.
 */
export function renderPluginLoadError(navCtx, error, {
  path = '',
  title = t('ui.pageError.defaultTitle'),
  notFoundLabel = t('pages.notFound.entity'),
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
