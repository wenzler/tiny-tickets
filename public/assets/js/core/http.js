/**
 * Low-level JSON HTTP client. Adds the CSRF token to mutating session requests
 * (or a bearer token for standalone/provider API clients), parses the API error
 * envelope and normalises network failures.
 */
import { localizeApiError, localizeFieldErrors } from '../i18n/errors.js';
import { tOptional } from '../i18n/messages.js';

export class ApiError extends Error {
  constructor(status, code, message, details = null, fields = null) {
    super(message || 'Request failed');
    this.name = 'ApiError';
    this.status = status;
    this.code = code || 'http_error';
    this.details = details;
    this.fields = fields && typeof fields === 'object' ? fields : null;
  }
}

export class HttpClient {
  constructor(baseUrl = '/api', options = {}) {
    this.baseUrl = baseUrl.replace(/\/$/, '');
    this.csrfProvider = () => null;
    this.unauthorizedHandler = null;
    this.tokenProvider = typeof options.tokenProvider === 'function' ? options.tokenProvider : () => null;
    this.refreshHandler = typeof options.refreshHandler === 'function' ? options.refreshHandler : null;
    this.credentials = typeof options.credentials === 'string' ? options.credentials : 'same-origin';
    this.extraHeaders = options.headers && typeof options.headers === 'object' ? { ...options.headers } : {};
  }

  setCsrfProvider(provider) {
    this.csrfProvider = provider;
  }

  setUnauthorizedHandler(handler) {
    this.unauthorizedHandler = handler;
  }

  setTokenProvider(provider) {
    this.tokenProvider = typeof provider === 'function' ? provider : () => null;
  }

  setRefreshHandler(handler) {
    this.refreshHandler = typeof handler === 'function' ? handler : null;
  }

  setCredentials(mode) {
    if (typeof mode === 'string' && mode !== '') this.credentials = mode;
  }

  setExtraHeaders(headers) {
    this.extraHeaders = headers && typeof headers === 'object' ? { ...headers } : {};
  }

  buildUrl(path, query) {
    const base = typeof window !== 'undefined' && window.location ? window.location.origin : 'http://localhost';
    const url = new URL(this.baseUrl + path, base);
    if (query && typeof query === 'object') {
      Object.entries(query).forEach(([key, value]) => {
        if (value !== undefined && value !== null && value !== '') {
          url.searchParams.set(key, String(value));
        }
      });
    }
    return url.toString();
  }

  async authHeaders(headers, method) {
    const token = await this.tokenProvider();
    Object.entries(this.extraHeaders).forEach(([key, value]) => {
      if (value !== undefined && value !== null) headers[key] = String(value);
    });
    if (typeof token === 'string' && token !== '') {
      headers.Authorization = `Bearer ${token}`;
      return token;
    }
    if (!['GET', 'HEAD'].includes(String(method || '').toUpperCase())) {
      const csrf = this.csrfProvider();
      if (csrf) headers['X-CSRF-Token'] = csrf;
    }
    return null;
  }

  parseResponsePayload(text) {
    if (!text) return null;
    try {
      return JSON.parse(text);
    } catch (parseError) {
      return null;
    }
  }

  errorFromResponse(response, payload, fallbackPrefix, fallbackKey = '') {
    const error = payload && payload.error ? payload.error : {};
    const rawFields = error.details && error.details.fields ? error.details.fields : null;
    const fields = localizeFieldErrors(rawFields, error.details && error.details.fieldErrors);
    const code = error.code || 'http_error';
    const fallbackMessage = error.message || (fallbackKey ? (tOptional(fallbackKey, { status: response.status }) ?? `${fallbackPrefix} (HTTP ${response.status}).`) : `${fallbackPrefix} (HTTP ${response.status}).`);
    const apiError = new ApiError(
      response.status,
      code,
      localizeApiError({ code, details: error.details || null, message: fallbackMessage, status: response.status }),
      error.details || null,
      fields,
    );
    apiError.serverMessage = fallbackMessage;
    return apiError;
  }

  async maybeRefresh(apiError, token, attempted) {
    if (attempted || apiError.status !== 401 || !token || typeof this.refreshHandler !== 'function') return false;
    try {
      const refreshed = await this.refreshHandler(apiError);
      return refreshed !== false;
    } catch (refreshError) {
      if (refreshError instanceof ApiError) throw refreshError;
      return false;
    }
  }

  async request(method, path, { query, body } = {}) {
    const upper = method.toUpperCase();
    let attemptedRefresh = false;
    let lastError = null;
    while (true) {
      const headers = { Accept: 'application/json' };
      const init = { method: upper, headers, credentials: this.credentials, cache: 'no-store' };
      if (body !== undefined) {
        headers['Content-Type'] = 'application/json';
        init.body = JSON.stringify(body);
      }
      const token = await this.authHeaders(headers, upper);

      let response;
      try {
        response = await fetch(this.buildUrl(path, query), init);
      } catch (networkError) {
        throw new ApiError(0, 'network_error', localizeApiError({ code: 'network_error', message: tOptional('ui.http.networkError') ?? 'Unable to reach the server. Check your connection and try again.' }));
      }

      const payload = this.parseResponsePayload(await response.text());
      if (response.ok) return payload;
      lastError = this.errorFromResponse(response, payload, 'The request failed');
      if (await this.maybeRefresh(lastError, token, attemptedRefresh)) {
        attemptedRefresh = true;
        continue;
      }
      if (response.status === 401 && typeof this.unauthorizedHandler === 'function') {
        this.unauthorizedHandler(lastError);
      }
      throw lastError;
    }
  }

  get(path, query) {
    return this.request('GET', path, { query });
  }

  post(path, body) {
    return this.request('POST', path, { body: body ?? {} });
  }

  patch(path, body) {
    return this.request('PATCH', path, { body: body ?? {} });
  }

  put(path, body) {
    return this.request('PUT', path, { body: body ?? {} });
  }

  delete(path) {
    return this.request('DELETE', path);
  }

  async upload(path, formData, options = {}) {
    let attemptedRefresh = false;
    while (true) {
      const headers = { Accept: 'application/json', ...(options.headers || {}) };
      const token = await this.authHeaders(headers, 'POST');
      let response;
      try {
        response = await fetch(this.buildUrl(path, options.query), {
          method: 'POST',
          headers,
          credentials: this.credentials,
          cache: 'no-store',
          body: formData,
        });
      } catch (networkError) {
        throw new ApiError(0, 'network_error', localizeApiError({ code: 'network_error', message: tOptional('ui.http.networkError') ?? 'Unable to reach the server. Check your connection and try again.' }));
      }
      const payload = this.parseResponsePayload(await response.text());
      if (response.ok) return payload;
      const apiError = this.errorFromResponse(response, payload, 'The upload failed', 'ui.http.uploadFailed');
      if (await this.maybeRefresh(apiError, token, attemptedRefresh)) {
        attemptedRefresh = true;
        continue;
      }
      if (response.status === 401 && typeof this.unauthorizedHandler === 'function') this.unauthorizedHandler(apiError);
      throw apiError;
    }
  }

  async download(path, options = {}) {
    let attemptedRefresh = false;
    while (true) {
      const headers = { Accept: '*/*', ...(options.headers || {}) };
      const token = await this.authHeaders(headers, 'GET');
      let response;
      try {
        response = await fetch(this.buildUrl(path, options.query), {
          method: 'GET',
          headers,
          credentials: this.credentials,
          cache: 'no-store',
        });
      } catch (networkError) {
        throw new ApiError(0, 'network_error', localizeApiError({ code: 'network_error', message: tOptional('ui.http.networkError') ?? 'Unable to reach the server. Check your connection and try again.' }));
      }
      if (!response.ok) {
        const text = await response.text();
        const payload = this.parseResponsePayload(text);
        const apiError = this.errorFromResponse(response, payload, 'The download failed', 'ui.http.downloadFailed');
        if (await this.maybeRefresh(apiError, token, attemptedRefresh)) {
          attemptedRefresh = true;
          continue;
        }
        if (response.status === 401 && typeof this.unauthorizedHandler === 'function') this.unauthorizedHandler(apiError);
        throw apiError;
      }
      const disposition = response.headers.get('content-disposition') || '';
      let filename = 'attachment';
      const star = disposition.match(/filename\*=UTF-8''([^;]+)/i);
      if (star) {
        try { filename = decodeURIComponent(star[1]); } catch (error) { /* keep fallback */ }
      } else {
        const plain = disposition.match(/filename="([^"]+)"/i);
        if (plain) filename = plain[1];
      }
      return { blob: await response.blob(), filename };
    }
  }
}
