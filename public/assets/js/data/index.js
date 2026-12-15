import { HttpClient } from '../core/http.js';
import { store } from '../core/store.js';
import { HttpDataSource } from './data-source.js';

/**
 * Shared HTTP client and the single data source the UI talks to. App.js wires
 * the CSRF provider and 401 handler; pages import `dataSource` from here.
 */
export const http = new HttpClient('/api');
http.setCsrfProvider(() => store.state.csrfToken);

export const dataSource = new HttpDataSource(http);
