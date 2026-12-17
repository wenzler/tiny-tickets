import { HttpClient } from '../core/http.js';
import { store } from '../core/store.js';
import { HttpDataSource } from './data-source.js';

/**
 * Shared HTTP client and the single data source the UI talks to. App.js wires
 * the CSRF provider and 401 handler; pages import `dataSource` from here.
 *
 * The server emits the installation's URL prefix in a meta tag so subdirectory
 * installs (for example /tickets) call /tickets/api rather than /api.
 */
export function apiBaseUrl() {
  const meta = document.querySelector('meta[name="tiny-tickets-base-path"]');
  const raw = String(meta?.content || '').trim().replace(/^\/+|\/+$/g, '');
  return raw ? `/${raw}/api` : '/api';
}

export const http = new HttpClient(apiBaseUrl());
http.setCsrfProvider(() => store.state.csrfToken);

export const dataSource = new HttpDataSource(http);
