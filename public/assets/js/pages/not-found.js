import { store } from '../core/store.js';
import { renderPublicLayout } from '../ui/shell.js';
import { renderErrorPage } from '../ui/page-error.js';

function currentHashPath() {
  const raw = window.location.hash ? window.location.hash.slice(1) : '/';
  return raw.split('?')[0] || '/';
}

export function renderNotFoundPage(ctx = {}) {
  if (store.state.authenticated) {
    const path = ctx?.path || currentHashPath();
    return renderErrorPage({
      path,
      kind: 'not-found',
      notFoundLabel: 'Page',
      pluginId: ctx?.pluginId || '',
    });
  }
  renderPublicLayout({
    contentHtml: `
      <div class="tt-public-card text-center">
        <div class="display-4 text-body-secondary mb-2">404</div>
        <h1>Page not found</h1>
        <p>The page you were looking for does not exist.</p>
        <a class="btn btn-primary mt-2" href="#/login">Go to sign in</a>
      </div>`,
  });
}

export function renderForbiddenPage(ctx = {}) {
  const path = typeof ctx === 'string' ? ctx : (ctx?.path || currentHashPath());
  const pluginId = typeof ctx === 'object' ? (ctx?.pluginId || '') : '';
  const message = typeof ctx === 'object' ? (ctx?.message || '') : '';
  return renderErrorPage({
    path,
    kind: 'forbidden',
    pluginId,
    message,
  });
}
