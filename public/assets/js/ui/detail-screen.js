/**
 * Shared detail-page controller: renders the shell with a loading skeleton,
 * then lets the page set content/header or show an inline load error.
 */
import { renderShell } from './shell.js';
import { renderTableSkeleton } from './components.js';
import { pageErrorHtml } from './page-error.js';
import { t } from '../i18n/messages.js';

export function createDetailScreen({ path = '', title = '', subtitle = '', actionsHtml = '' } = {}) {
  const shell = renderShell({
    path,
    title,
    subtitle,
    actionsHtml,
    contentHtml: `<div class="tt-card tt-card-body">${renderTableSkeleton()}</div>`,
  });
  return {
    shell,
    setHeader(header = {}) {
      shell.setHeader(header);
    },
    setContent(html = '') {
      shell.contentEl.innerHTML = html;
    },
    setLoading() {
      shell.contentEl.innerHTML = `<div class="tt-card tt-card-body">${renderTableSkeleton()}</div>`;
    },
    showError(error, errorTitle = t('ui.pageError.defaultTitle')) {
      shell.contentEl.innerHTML = pageErrorHtml(error, errorTitle);
    },
  };
}

export async function loadDetailScreen(screen, navCtx, fetcher, errorTitle = t('ui.pageError.defaultTitle')) {
  try {
    return await fetcher();
  } catch (error) {
    if (!navCtx || typeof navCtx.isCurrent !== 'function' || navCtx.isCurrent()) {
      screen.showError(error, errorTitle);
    }
    return null;
  }
}
