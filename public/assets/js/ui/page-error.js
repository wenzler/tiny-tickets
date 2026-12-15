import { escapeHtml } from '../core/dom.js';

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
