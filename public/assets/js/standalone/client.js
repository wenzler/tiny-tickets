/**
 * Dependency-free standalone app client for Tiny Tickets' provider API v1 and
 * sessionless OIDC/PKCE auth contract.
 *
 * The client reads the app's deployment contract/bootstrap payload at runtime
 * (provider operations, version, media type, tenant branding) so standalone
 * deployments do not maintain a second hand-written endpoint map. It is pure
 * ES module code with no Tiny Tickets UI/shell dependency; a standalone app can
 * vendor this file and the core HTTP helpers or import them from a build copy.
 */
import { ApiError, HttpClient } from '../core/http.js';

export function base64UrlEncode(bytes) {
  const source = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
  let binary = '';
  for (let index = 0; index < source.length; index += 1) binary += String.fromCharCode(source[index]);
  return btoa(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
}

export function base64UrlDecode(value) {
  const padded = String(value || '').replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((String(value || '').length + 3) % 4);
  const binary = atob(padded);
  const bytes = new Uint8Array(binary.length);
  for (let index = 0; index < binary.length; index += 1) bytes[index] = binary.charCodeAt(index);
  return bytes;
}

function sha256Bytes(bytes) {
  const k = [
    0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1, 0x923f82a4, 0xab1c5ed5,
    0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3, 0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174,
    0xe49b69c1, 0xefbe4786, 0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
    0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147, 0x06ca6351, 0x14292967,
    0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13, 0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85,
    0xa2bfe8a1, 0xa81a664b, 0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
    0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a, 0x5b9cca4f, 0x682e6ff3,
    0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208, 0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
  ];
  const h = [0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19];
  const rotR = (x, n) => (x >>> n) | (x << (32 - n));
  const len = bytes.length;
  const bitLen = len * 8;
  const paddedLen = (((len + 9 + 63) >> 6) << 6);
  const padded = new Uint8Array(paddedLen);
  padded.set(bytes);
  padded[len] = 0x80;
  const view = new DataView(padded.buffer);
  view.setUint32(paddedLen - 8, Math.floor(bitLen / 0x100000000));
  view.setUint32(paddedLen - 4, bitLen >>> 0);
  const w = new Uint32Array(64);
  for (let offset = 0; offset < paddedLen; offset += 64) {
    for (let i = 0; i < 16; i += 1) w[i] = view.getUint32(offset + i * 4);
    for (let i = 16; i < 64; i += 1) {
      const s0 = rotR(w[i - 15], 7) ^ rotR(w[i - 15], 18) ^ (w[i - 15] >>> 3);
      const s1 = rotR(w[i - 2], 17) ^ rotR(w[i - 2], 19) ^ (w[i - 2] >>> 10);
      w[i] = (w[i - 16] + s0 + w[i - 7] + s1) >>> 0;
    }
    let [a, b, c, d, e, f, g, hh] = h;
    for (let i = 0; i < 64; i += 1) {
      const S1 = rotR(e, 6) ^ rotR(e, 11) ^ rotR(e, 25);
      const ch = (e & f) ^ (~e & g);
      const temp1 = (hh + S1 + ch + k[i] + w[i]) >>> 0;
      const S0 = rotR(a, 2) ^ rotR(a, 13) ^ rotR(a, 22);
      const maj = (a & b) ^ (a & c) ^ (b & c);
      const temp2 = (S0 + maj) >>> 0;
      hh = g; g = f; f = e; e = (d + temp1) >>> 0;
      d = c; c = b; b = a; a = (temp1 + temp2) >>> 0;
    }
    h[0] = (h[0] + a) >>> 0; h[1] = (h[1] + b) >>> 0; h[2] = (h[2] + c) >>> 0; h[3] = (h[3] + d) >>> 0;
    h[4] = (h[4] + e) >>> 0; h[5] = (h[5] + f) >>> 0; h[6] = (h[6] + g) >>> 0; h[7] = (h[7] + hh) >>> 0;
  }
  const out = new Uint8Array(32);
  const outView = new DataView(out.buffer);
  h.forEach((value, index) => outView.setUint32(index * 4, value));
  return out;
}

/** Generate a PKCE verifier/challenge pair (S256). A verifier may be supplied for tests. */
export async function createPkcePair(verifier = null) {
  let codeVerifier = verifier;
  if (!codeVerifier) {
    const random = new Uint8Array(48);
    if (!globalThis.crypto || typeof globalThis.crypto.getRandomValues !== 'function') {
      throw new Error('Secure random values are required to generate a PKCE verifier.');
    }
    globalThis.crypto.getRandomValues(random);
    codeVerifier = base64UrlEncode(random);
  }
  if (!/^[A-Za-z0-9_-]{43,128}$/.test(codeVerifier)) {
    throw new Error('PKCE code verifier must be 43-128 base64url characters.');
  }
  const input = new TextEncoder().encode(codeVerifier);
  const subtle = globalThis.crypto && globalThis.crypto.subtle;
  const digest = subtle
    ? new Uint8Array(await subtle.digest('SHA-256', input))
    : sha256Bytes(input);
  return { codeVerifier, codeChallenge: base64UrlEncode(digest), codeChallengeMethod: 'S256' };
}

export class StandaloneAppClient {
  constructor({
    apiBaseUrl,
    appId,
    tenant = '',
    providerApp = 'tiny_tickets',
    redirectUri = '',
    scopes = null,
    storage = null,
    fetchImpl = null,
  } = {}) {
    if (!apiBaseUrl) throw new Error('StandaloneAppClient requires apiBaseUrl.');
    if (!appId) throw new Error('StandaloneAppClient requires appId.');
    this.apiBaseUrl = String(apiBaseUrl).replace(/\/$/, '');
    this.appId = String(appId);
    this.tenant = String(tenant || '');
    this.providerApp = String(providerApp || 'tiny_tickets');
    this.redirectUri = String(redirectUri || '');
    this.requestedScopes = Array.isArray(scopes) ? [...scopes] : null;
    this.storage = storage;
    this.fetchImpl = typeof fetchImpl === 'function' ? fetchImpl : null;
    this.publicHttp = new HttpClient(this.apiBaseUrl, { credentials: 'omit' });
    this.providerHttp = null;
    this.contract = null;
    this.token = null;
    this.refreshToken = null;
    this.tokenExpiresAt = 0;
    this.refreshExpiresAt = 0;
  }

  async bootstrap() {
    const query = { tenant: this.tenant };
    const payload = await this.publicHttp.get(`/api/standalone/apps/${encodeURIComponent(this.appId)}/bootstrap`, query);
    this.contract = payload.data;
    this.configureProviderHttp();
    return this.contract;
  }

  configureProviderHttp() {
    const providerApi = this.contract?.providerApi || {};
    const versionHeader = providerApi.versionHeader || 'X-Tiny-Tickets-Provider-API';
    const mediaType = providerApi.mediaType || 'application/vnd.tiny-tickets.provider.v1+json';
    this.providerHttp = new HttpClient(this.apiBaseUrl, {
      credentials: 'omit',
      tokenProvider: () => this.accessToken(),
      refreshHandler: async () => {
        if (!this.refreshToken) return false;
        await this.refresh();
        return true;
      },
      headers: {
        Accept: mediaType,
        [versionHeader]: providerApi.version || 'v1',
      },
    });
  }

  async health() {
    return (await this.publicHttp.get(`/api/standalone/apps/${encodeURIComponent(this.appId)}/health`, { tenant: this.tenant })).data;
  }

  /**
   * Start OIDC/PKCE login. Returns the authorize URL and PKCE verifier; the
   * caller stores the verifier in sessionStorage (never in the URL) before
   * redirecting the browser to authorizeUrl.
   */
  async beginLogin({ redirectUri = this.redirectUri, providerApp = this.providerApp, scopes = this.requestedScopes, state = '', codeVerifier = null } = {}) {
    if (!this.contract) await this.bootstrap();
    const appOrigin = this.contract.frontend?.standalone?.origin || '';
    if (appOrigin && typeof window !== 'undefined' && window.location?.origin && window.location.origin !== appOrigin) {
      const error = new ApiError(403, 'origin_not_allowed', 'The browser origin does not match the standalone deployment contract.');
      throw error;
    }
    const pkce = await createPkcePair(codeVerifier);
    const appState = state || base64UrlEncode(globalThis.crypto.getRandomValues(new Uint8Array(18)));
    const query = {
      tenant: this.tenant,
      appId: this.appId,
      redirectUri,
      providerApp,
      state: appState,
      codeChallenge: pkce.codeChallenge,
      codeChallengeMethod: pkce.codeChallengeMethod,
    };
    if (Array.isArray(scopes) && scopes.length) query.scopes = scopes.join(',');
    const payload = await this.publicHttp.get('/api/auth/standalone/start', query);
    this.rememberPkce(appState, pkce.codeVerifier);
    return {
      authorizeUrl: payload.data.authorizeUrl,
      state: payload.data.state,
      appState,
      codeVerifier: pkce.codeVerifier,
      redirectUri: payload.data.redirectUri,
      scopes: payload.data.scopes || [],
    };
  }

  rememberPkce(appState, codeVerifier) {
    this._pkceVerifier = codeVerifier;
    this._pkceState = appState;
    if (this.storage && typeof this.storage.setItem === 'function') {
      try { this.storage.setItem(`tiny-tickets:standalone:${this.appId}:pkce`, JSON.stringify({ state: appState, verifier: codeVerifier })); } catch (error) { /* storage may be unavailable */ }
    }
  }

  takePkce(expectedState = '') {
    let record = null;
    if (this.storage && typeof this.storage.getItem === 'function') {
      try {
        record = JSON.parse(this.storage.getItem(`tiny-tickets:standalone:${this.appId}:pkce`) || 'null');
        if (record) this.storage.removeItem(`tiny-tickets:standalone:${this.appId}:pkce`);
      } catch (error) {
        record = null;
      }
    }
    if (!record && this._pkceVerifier) record = { state: this._pkceState, verifier: this._pkceVerifier };
    this._pkceVerifier = null;
    this._pkceState = '';
    if (!record || (expectedState && record.state && record.state !== expectedState)) return null;
    return record;
  }

  /** Handle the app callback query/hash parameters and exchange the one-time code. */
  async handleCallback(searchOrUrl) {
    const raw = String(searchOrUrl || (typeof window !== 'undefined' ? window.location.search || '' : ''));
    const query = raw.includes('?') ? new URL(raw, 'http://localhost').searchParams : new URLSearchParams(raw.replace(/^\?/, ''));
    const code = query.get('code') || '';
    const state = query.get('state') || '';
    if (!code) throw new ApiError(400, 'missing_code', 'The login callback did not include an authorization code.');
    const pkce = this.takePkce(state);
    if (!pkce) throw new ApiError(400, 'missing_pkce_verifier', 'The PKCE verifier for this login is missing.');
    return this.exchangeCode({ code, codeVerifier: pkce.verifier, redirectUri: this.redirectUri });
  }

  async exchangeCode({ code, codeVerifier, redirectUri = this.redirectUri }) {
    const payload = await this.publicHttp.post('/api/auth/standalone/token', {
      code,
      codeVerifier,
      redirectUri,
      appId: this.appId,
    });
    this.storeTokenPayload(payload.data);
    return payload.data;
  }

  storeTokenPayload(data) {
    this.token = data?.token || null;
    this.refreshToken = data?.refreshToken || null;
    const now = Date.now();
    this.tokenExpiresAt = data?.expiresIn ? now + Number(data.expiresIn) * 1000 : 0;
    this.refreshExpiresAt = data?.refreshExpiresIn ? now + Number(data.refreshExpiresIn) * 1000 : 0;
    return data;
  }

  clearTokens() {
    this.token = null;
    this.refreshToken = null;
    this.tokenExpiresAt = 0;
    this.refreshExpiresAt = 0;
  }

  async accessToken() {
    if (!this.token) {
      throw new ApiError(401, 'standalone_token_missing', 'Sign in to the standalone app before calling provider APIs.');
    }
    if (this.refreshToken && this.tokenExpiresAt > 0 && Date.now() > this.tokenExpiresAt - 5000) {
      await this.refresh();
    }
    return this.token;
  }

  async refresh() {
    if (!this.refreshToken) {
      throw new ApiError(401, 'refresh_token_invalid', 'No standalone refresh token is available.');
    }
    const payload = await this.publicHttp.post('/api/auth/standalone/refresh', { refreshToken: this.refreshToken });
    this.storeTokenPayload(payload.data);
    return payload.data;
  }

  async revoke() {
    if (!this.refreshToken) return { revoked: false };
    const payload = await this.publicHttp.post('/api/auth/standalone/revoke', { refreshToken: this.refreshToken });
    this.clearTokens();
    return payload.data;
  }

  providerTarget(provider = '') {
    if (!this.contract) throw new ApiError(409, 'standalone_contract_missing', 'Load the standalone bootstrap contract before calling provider APIs.');
    const providers = this.contract.providers || {};
    if (provider) {
      const target = providers[provider];
      if (!target) throw new ApiError(403, 'app_grant_missing', `This app has no provider contract for ${provider}.`);
      return target;
    }
    const preferred = providers[this.providerApp];
    if (preferred) return preferred;
    const first = Object.values(providers)[0];
    if (!first) throw new ApiError(403, 'app_grant_missing', 'This app has no requested provider operations.');
    return first;
  }

  operationDescriptor(operation, provider = '') {
    const target = this.providerTarget(provider);
    const descriptor = (target.operations || []).find((row) => row.name === operation);
    if (!descriptor) {
      throw new ApiError(404, 'provider_operation_not_found', `Operation ${operation} is not declared by the bootstrap contract.`);
    }
    return { target, descriptor };
  }

  /** Execute one provider operation declared by the bootstrap contract. */
  async call(operation, { params = {}, query = null, provider = '', idempotencyKey = '', ifMatch = '' } = {}) {
    if (!this.contract) await this.bootstrap();
    if (!this.providerHttp) this.configureProviderHttp();
    const { descriptor } = this.operationDescriptor(operation, provider);
    const method = String(descriptor.httpMethod || descriptor.method || 'GET').toUpperCase();
    const headers = {};
    if (idempotencyKey) headers['X-Idempotency-Key'] = idempotencyKey;
    if (ifMatch) headers['If-Match'] = ifMatch;
    if (Object.keys(headers).length) this.providerHttp.setExtraHeaders({
      Accept: this.contract.providerApi?.mediaType || 'application/vnd.tiny-tickets.provider.v1+json',
      [this.contract.providerApi?.versionHeader || 'X-Tiny-Tickets-Provider-API']: this.contract.providerApi?.version || 'v1',
      ...headers,
    });
    else this.configureProviderHttp();
    const path = descriptor.versionedPath;
    let payload;
    if (method === 'GET' || method === 'DELETE') {
      payload = await this.providerHttp.request(method, path, { query: query || (params || {}) });
    } else {
      payload = await this.providerHttp.request(method, path, {
        query,
        body: params && typeof params === 'object' ? params : {},
      });
    }
    return payload && Object.prototype.hasOwnProperty.call(payload, 'data') ? payload.data : payload;
  }

  /** Execute a list/search operation across pages using metadata pagination. */
  async paginate(operation, { params = {}, provider = '', pageSize = 50, maxPages = 50 } = {}) {
    const items = [];
    let offset = Number(params.offset || 0);
    const limit = Math.max(1, Math.min(100, Number(params.limit || pageSize) || pageSize));
    for (let page = 0; page < maxPages; page += 1) {
      const result = await this.call(operation, { provider, params: { ...params, limit, offset } });
      const pageItems = Array.isArray(result?.items) ? result.items : [];
      items.push(...pageItems);
      const total = Number(result?.total ?? items.length);
      if (pageItems.length === 0 || items.length >= total || pageItems.length < limit) break;
      offset += pageItems.length;
    }
    return items;
  }

  async upload(operation, formData, { provider = '', query = null } = {}) {
    if (!this.contract) await this.bootstrap();
    if (!this.providerHttp) this.configureProviderHttp();
    const { descriptor } = this.operationDescriptor(operation, provider);
    const payload = await this.providerHttp.upload(descriptor.versionedPath, formData, { query });
    return payload && Object.prototype.hasOwnProperty.call(payload, 'data') ? payload.data : payload;
  }

  async download(operation, { provider = '', params = {} } = {}) {
    if (!this.contract) await this.bootstrap();
    if (!this.providerHttp) this.configureProviderHttp();
    const { descriptor } = this.operationDescriptor(operation, provider);
    return this.providerHttp.download(descriptor.versionedPath, { query: params });
  }
}

export { ApiError };
