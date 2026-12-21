/**
 * Low-level JSON HTTP client. Adds the CSRF token to mutating requests,
 * parses the API error envelope and normalises network failures.
 */
import { localizeApiError, localizeFieldErrors, localizedValidationSummary } from '../i18n/errors.js';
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
  constructor(baseUrl = '/api') {
    this.baseUrl = baseUrl.replace(/\/$/, '');
    this.csrfProvider = () => null;
    this.unauthorizedHandler = null;
  }

  setCsrfProvider(provider) {
    this.csrfProvider = provider;
  }

  setUnauthorizedHandler(handler) {
    this.unauthorizedHandler = handler;
  }

  buildUrl(path, query) {
    const url = new URL(this.baseUrl + path, window.location.origin);
    if (query && typeof query === 'object') {
      Object.entries(query).forEach(([key, value]) => {
        if (value !== undefined && value !== null && value !== '') {
          url.searchParams.set(key, String(value));
        }
      });
    }
    return url.toString();
  }

  async request(method, path, { query, body } = {}) {
    const headers = { Accept: 'application/json' };
    const upper = method.toUpperCase();
    const init = { method: upper, headers, credentials: 'same-origin', cache: 'no-store' };
    if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify(body);
    }
    if (!['GET', 'HEAD'].includes(upper)) {
      const token = this.csrfProvider();
      if (token) headers['X-CSRF-Token'] = token;
    }

    let response;
    try {
      response = await fetch(this.buildUrl(path, query), init);
    } catch (networkError) {
      throw new ApiError(0, 'network_error', localizeApiError({ code: 'network_error', message: tOptional('ui.http.networkError') ?? 'Unable to reach the server. Check your connection and try again.' }));
    }

    const text = await response.text();
    let payload = null;
    if (text) {
      try {
        payload = JSON.parse(text);
      } catch (parseError) {
        payload = null;
      }
    }

    if (!response.ok) {
      const error = payload && payload.error ? payload.error : {};
      const rawFields = error.details && error.details.fields ? error.details.fields : null;
      const fields = localizeFieldErrors(rawFields, error.details && error.details.fieldErrors);
      const code = error.code || 'http_error';
      const fallbackMessage = error.message || `The request failed (HTTP ${response.status}).`;
      const apiError = new ApiError(
        response.status,
        code,
        localizeApiError({ code, details: error.details || null, message: fallbackMessage, status: response.status }),
        error.details || null,
        fields,
      );
      apiError.serverMessage = fallbackMessage;
      if (response.status === 401 && typeof this.unauthorizedHandler === 'function') {
        this.unauthorizedHandler(apiError);
      }
      throw apiError;
    }

    return payload;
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

  async upload(path, formData) {
    const headers = { Accept: 'application/json' };
    const token = this.csrfProvider();
    if (token) headers['X-CSRF-Token'] = token;
    let response;
    try {
      response = await fetch(this.buildUrl(path), {
        method: 'POST',
        headers,
        credentials: 'same-origin',
        cache: 'no-store',
        body: formData,
      });
    } catch (networkError) {
      throw new ApiError(0, 'network_error', localizeApiError({ code: 'network_error', message: tOptional('ui.http.networkError') ?? 'Unable to reach the server. Check your connection and try again.' }));
    }
    const text = await response.text();
    let payload = null;
    if (text) {
      try { payload = JSON.parse(text); } catch (parseError) { payload = null; }
    }
    if (!response.ok) {
      const error = payload && payload.error ? payload.error : {};
      const rawFields = error.details && error.details.fields ? error.details.fields : null;
      const fields = localizeFieldErrors(rawFields, error.details && error.details.fieldErrors);
      const code = error.code || 'http_error';
      const fallbackMessage = error.message || tOptional('ui.http.uploadFailed', { status: response.status }) || `The upload failed (HTTP ${response.status}).`;
      const apiError = new ApiError(response.status, code, localizeApiError({ code, details: error.details || null, message: fallbackMessage, status: response.status }), error.details || null, fields);
      apiError.serverMessage = fallbackMessage;
      if (response.status === 401 && typeof this.unauthorizedHandler === 'function') this.unauthorizedHandler(apiError);
      throw apiError;
    }
    return payload;
  }

  async download(path) {
    let response;
    try {
      response = await fetch(this.buildUrl(path), {
        method: 'GET',
        headers: { Accept: '*/*' },
        credentials: 'same-origin',
        cache: 'no-store',
      });
    } catch (networkError) {
      throw new ApiError(0, 'network_error', localizeApiError({ code: 'network_error', message: tOptional('ui.http.networkError') ?? 'Unable to reach the server. Check your connection and try again.' }));
    }
    if (!response.ok) {
      const text = await response.text();
      let payload = null;
      if (text) { try { payload = JSON.parse(text); } catch (parseError) { payload = null; } }
      const error = payload && payload.error ? payload.error : {};
      const code = error.code || 'http_error';
      const fallbackMessage = error.message || tOptional('ui.http.downloadFailed', { status: response.status }) || `The download failed (HTTP ${response.status}).`;
      const apiError = new ApiError(response.status, code, localizeApiError({ code, details: error.details || null, message: fallbackMessage, status: response.status }));
      apiError.serverMessage = fallbackMessage;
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
