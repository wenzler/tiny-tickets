import { store } from '../core/store.js';
import { renderShell, renderPublicLayout } from '../ui/shell.js';

export function renderNotFoundPage() {
  if (store.state.authenticated) {
    const shell = renderShell({
      path: '',
      title: 'Page not found',
      subtitle: 'The page you were looking for does not exist or is no longer available.',
      contentHtml: `
        <div class="tt-card">
          <div class="tt-card-body tt-error-page">
            <div class="display-4 text-body-secondary mb-2">404</div>
            <h2 class="h5 fw-bold mb-2">We could not find that page</h2>
            <p class="text-body-secondary mb-4">Check the address, or head back to somewhere useful.</p>
            <div class="d-flex justify-content-center flex-wrap gap-2">
              <a class="btn btn-primary" href="#/dashboard"><i class="bi bi-grid-1x2 me-1" aria-hidden="true"></i>Dashboard</a>
              <a class="btn btn-outline-secondary" href="#/tickets"><i class="bi bi-ticket-perforated me-1" aria-hidden="true"></i>Incidents</a>
            </div>
          </div>
        </div>`,
    });
    return shell;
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

export function renderForbiddenPage() {
  renderShell({
    path: '',
    title: 'Access denied',
    subtitle: 'Your role does not include permission to open this page.',
    contentHtml: `
      <div class="tt-card">
        <div class="tt-card-body tt-error-page">
          <div class="display-4 text-body-secondary mb-2">403</div>
          <h2 class="h5 fw-bold mb-2">You do not have access to this area</h2>
          <p class="text-body-secondary mb-4">If you believe you need this permission, ask a tenant administrator to review your role.</p>
          <div class="d-flex justify-content-center flex-wrap gap-2">
            <a class="btn btn-primary" href="#/dashboard"><i class="bi bi-grid-1x2 me-1" aria-hidden="true"></i>Dashboard</a>
            <a class="btn btn-outline-secondary" href="#/tickets"><i class="bi bi-ticket-perforated me-1" aria-hidden="true"></i>Incidents</a>
          </div>
        </div>
      </div>`,
  });
}
