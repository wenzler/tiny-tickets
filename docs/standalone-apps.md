# Standalone and remote app deployments (#88)

Tiny Tickets keeps its bundled in-shell UI, and also defines a deployment/auth contract for an app such as Scope Crepe, Doc Drawer, Work Plaza or Sale Sail running on its own origin or backend. A standalone app serves only its own frontend/static assets, authenticates through the tenant's OIDC IdP with PKCE, obtains short-lived delegated provider tokens, and calls the versioned `/api/provider/v1` APIs. It does **not** register pages in a legacy frontend module registry (deleted in #151), use Tiny Tickets' PHP session cookie, or embed itself in the Tiny Tickets shell; bundled apps use AppModel-projected framework screens/custom slots.

## 1. Deployment modes and manifest contract

`config/plugins.json` remains the single contract; `PluginCatalog` normalizes each app's `frontend.standalone` block:

```json
"frontend": {
  "mode": "bundled",
  "mount": "/apps/scope-crepe",
  "standalone": {
    "enabled": true,
    "origin": "https://scope-crepe.example",
    "allowedOrigins": ["https://scope-crepe.example"],
    "redirectUris": ["https://scope-crepe.example/auth/callback"],
    "cacheBusting": "content-hash",
    "locales": ["en", "de", "ru"],
    "build": { "command": "", "outputDir": "dist" }
  }
}
```

- `frontend.mode`: `bundled` keeps the in-shell framework-projected frontend. `remote` means the app is not merged into the in-shell module registry/navigation/rail; its own deployment hosts the frontend. `frontend.mount` remains the reverse-proxy path convention (`/apps/<app-id>/`).
- `standalone.enabled`: exposes the standalone deployment/auth contract. Defaults to `true` when normalized; set `false` to refuse standalone login/bootstrap for that app.
- `origin`: optional absolute origin. Empty means the recommended **same-origin reverse proxy** deployment: the proxy serves the standalone assets under `frontend.mount` and forwards the app's API calls/or Tiny Tickets API calls to the Tiny Tickets installation. A non-empty origin enables a cross-origin deployment; only normalized HTTP(S) origins are accepted (HTTP only for local/test hosts; no wildcards, userinfo, paths, queries or fragments).
- `allowedOrigins`: exact cross-origin browser origins allowed to call standalone/provider endpoints. `origin` is added automatically. No wildcard or `Access-Control-Allow-Credentials` is supported for cross-origin mode.
- `redirectUris`: absolute OIDC redirect URIs registered for this app; exact match is required. When `origin` is set and the list is empty, `<origin>/auth/callback` is derived. Fragments are rejected.
- Derived contract fields (returned by bootstrap/overview): `entry` (`<origin>/` or `<mount>/`), `assetBase` (`<origin>/assets` or `<mount>/assets`), `apiBase` (`/api`), `cacheBusting` (`content-hash|query|none`), `locales`, `auth` (`oidc_pkce`, `S256`, sessionless) and `csp` (`connectSrc`, `scriptSrc`, `styleSrc`, `frameAncestors`, `baseUri`, `formAction`).
- `build.command`/`outputDir` document the app's own prebuilt static output. Core never runs a bundler at runtime and never introduces a shared global directory of remote apps. The existing bundled assets remain served by `public/index.php`; static asset URLs use the Tiny Tickets `?v=<mtime>` cache busting, while standalone assets use the app's own content-hash/query cache busting and cache key from bootstrap (`cacheKey`). Load app-owned locale catalogs by `locales` (and optional `?lang=`); the Tiny Tickets browser catalog is not required for standalone pages.
- `PluginCatalog` normalizes/validates these fields and `StandaloneDeploymentService` derives the public contract, health status and origin policy. `WorkspacePluginService`/`AppContextService` expose the same `frontend` block in app metadata; remote-mode apps are filtered out of the in-shell rail/navigation/route guards on the browser side.

## 2. Public bootstrap and health contract

Tenant resolution works before auth using the existing `/t/<slug>/`, host/domain/subdomain, or `tenant`/`tenantSlug` query/body rules.

- `GET /api/standalone/apps/{appId}/bootstrap?tenant=<slug>` (public, tenant-aware) returns:
  - `app` identity/version; normalized `frontend.standalone`; `entryUrl`, `assetBase`, `apiBase`, `cacheKey`, `cacheBusting`, `locales`, `csp`, `build`;
  - `providerApi` version/supported versions/media type/version header/base URL/path templates/legacy paths/error envelope;
  - `auth`: OIDC-ready flag, `startUrl`, `tokenUrl`, `refreshUrl`, `revokeUrl`, platform exchange/client-credentials URLs, registered `redirectUris`, token/refresh/code TTLs, tenant-resolution hints;
  - `providers`: provider targets derived from `AppGrantService` requested grants and `ProviderOperationRegistry` descriptors. Each target lists operations with method, source path, versioned path, scopes, actorless/mutating/idempotent/deprecation metadata. This replaces a second hand-written endpoint map in the standalone app.
  - `tenant` public branding/login context/OIDC enabled label (never secrets); `health`; `bootstrap` self/health URLs.
- `GET /api/standalone/apps/{appId}/health?tenant=<slug>` returns `ok`, `disabled`, or `action_required` (remote mode without origin), app/standalone flags, mode, origin, entry URL, provider API version, cache key and check timestamp.
- Unknown apps return `404 app_not_found`; missing/ambiguous tenant returns `422 validation_failed` with `details.fields.tenant`; disabled apps report `enabled:false`/`status:"disabled"`. Bootstrap contains no OIDC client secret, credential, access token or refresh token.

## 3. Sessionless OIDC authorization-code + PKCE flow

Tenant OIDC configuration is managed in **Administration -> Authentication** (`auth_config.json`, see [`auth-hardening.md`](auth-hardening.md)). Standalone apps use the same tenant IdP client but never rely on a Tiny Tickets PHP session:

1. **Start:** the standalone app generates a PKCE S256 verifier/challenge and random state, then calls `GET /api/auth/standalone/start?tenant=<slug>&appId=<app>&redirectUri=<registered>&providerApp=tiny_tickets&state=<appState>&codeChallenge=<...>&codeChallengeMethod=S256[&scopes=incidents:read,incidents:link]` (JSON `{authorizeUrl,state,...}`). Validation checks app, standalone enablement, app/provider enablement, registered redirect URI (`400 redirect_uri_not_allowed`), PKCE challenge and requested scopes against the app manifest grants. Missing OIDC configuration returns `409 oidc_not_configured`.
2. **IdP login:** Tiny Tickets stores a single-use 10-minute OIDC state (nonce, PKCE verifier for the IdP client, app redirect URI, app state, app PKCE challenge, requested scopes) and returns the tenant IdP authorize URL. The browser authenticates at the shared IdP; the IdP redirects to Tiny Tickets' existing `/api/auth/oidc/callback`.
3. **App redirect:** For `flow=standalone`, the callback validates the ID token/domain/claims as usual (JIT provisioning/role mappings unchanged) but does **not** establish a PHP session. It creates a hashed single-use app authorization code (`ttsac_...`, default 120 seconds) and redirects to the registered app redirect URI with `code` and the app's `state`. Access and refresh tokens never appear in a URL.
4. **Exchange:** the standalone backend/client calls `POST /api/auth/standalone/token` with `{code, codeVerifier, appId, redirectUri?}`. PKCE S256 is verified (`401 pkce_verification_failed` on mismatch), the code is atomically marked used, and the existing `AppTokenService::issue` issues a short-lived `ttapp_...` delegated token for the acting user/calling app/provider/scopes. Token exchange enforces current tenant grants, scope subset, plugin enablement and the actor's own permissions. Response includes `token`, `expiresIn`, `scopes`, `appId`, `providerApp`, `tenantId`, actor info, `refreshToken` (`ttsrt_...`), `refreshExpiresAt`/`refreshExpiresIn`, `refreshTokenId`, and `standalone` metadata. No `sub`-chained app token exchange is allowed.
5. **Refresh:** `POST /api/auth/standalone/refresh` with `{refreshToken}` rotates the refresh token: the presented token is atomically revoked (`revokedReason: rotated`), current user active state, app/provider enablement and grants/scopes are re-checked, and a new access + refresh token pair is returned. Replaying a rotated token fails (`401 refresh_token_invalid`); an expired token fails (`401 refresh_token_expired`); an explicitly revoked token fails (`401 refresh_token_revoked`). A failed issuance after rotation cannot replay the old token.
6. **Revoke:** `POST /api/auth/standalone/revoke` with `{refreshToken}` marks it revoked (`revokedReason: logout`) and is idempotent; short-lived access tokens expire naturally, while app disablement, account deactivation/role changes, grant revocation, credential/peer revocation and app-secret rotation remain enforced on every request/token check.

Raw authorization codes and refresh tokens are stored only as SHA-256 hashes in tenant documents `standalone_auth_codes.json` and `standalone_auth_refresh.json` (bounded; rotated/expired entries pruned). They are operational-only: excluded from exports/clones, purged on tenant deletion, and writes are rejected in read-only deployments (`403 read_only`). Auth events (`standalone_auth_start`, `standalone_code_issued`, `standalone_token_exchange`, `standalone_token_refresh`, `standalone_token_revoked`) contain metadata only; no live codes, refreshes, access tokens or secrets are logged.

For non-user/background operations use service-principal `POST /api/platform/app-tokens/client-credentials` credentials (see [`platform-shell.md`](platform-shell.md)); those never impersonate a user and do not replace user action tokens. For same-install or explicit-server flow, an authenticated user may still use `POST /api/platform/app-tokens/exchange`; standalone PKCE login is the browser-independent path.

## 4. Calling provider API v1

Use the access token exactly like any other delegated app token:

```http
GET /api/provider/v1/tiny_tickets/incidents.search?search=network
Authorization: Bearer ttapp_...
Accept: application/vnd.tiny-tickets.provider.v1+json
X-Tiny-Tickets-Provider-API: v1
Origin: https://scope-crepe.example
```

- Every call re-checks token audience (`appProvider`), peer trust if bound, tenant app/provider enablement, current grants, token scope subset and the acting user's object permissions/ownership. Missing scope/grant errors are `403 app_token_scope_missing`/`app_grant_missing`; wrong audience is `403 app_token_audience`; disabled apps are `403 plugin_disabled`; missing/delegated wrong token is `401`/`403 app_token_required`.
- Mutating operations accept `X-Idempotency-Key`; replay/conflict behavior, `If-Match`/`expectedVersion`, pagination (`items/total/limit/offset/apiVersion`), correlation headers and error envelopes follow [`api-contract.md`](api-contract.md) and [`platform-shell.md`](platform-shell.md). A standalone app stays tenant-isolated and only sees objects allowed by its manifest scopes and acting user's role/ownership.
- `public/assets/js/standalone/client.js` is a dependency-free lightweight ES module (alongside `core/http.js`) that reads the bootstrap contract and therefore does not maintain a duplicate endpoint map. It supports PKCE login/callback exchange, rotating refresh with automatic retry on 401, provider calls, `paginate()`, `upload()`/`download()`, stable `ApiError` handling and token clearing/revocation. A standalone app can vendor/copy this source file or import equivalent helpers in its own build output; no runtime bundler is required by core.
- Full route/policy documentation remains in [`docs/api/openapi.json`](api/openapi.json), which also carries `x-tiny-tickets-standalone` contract metadata (manifest deployment summary, paths, CORS/security notes and error codes) and `x-tiny-tickets-provider-operations`.

## 5. CORS, CSRF, CSP and origin policy

- **Same-origin reverse proxy (recommended first):** serve the standalone app and Tiny Tickets under the same scheme/host (for example `https://itsm.example/tickets` + `https://itsm.example/apps/scope-crepe/`) or use `/t/<slug>/` paths. Cookies stay `HttpOnly`/`SameSite=Lax`; standalone API calls use `Authorization: Bearer`, not the session cookie. No CORS headers are required for same-origin calls; CSP can keep `connect-src 'self'`.
- **Cross-origin:** configure the exact app origin in `frontend.standalone.allowedOrigins`/`origin`. Tiny Tickets rejects `Origin: null`, malformed origins and unregistered origins with `403 origin_not_allowed`; cross-origin browser access is limited to standalone bootstrap/health, standalone auth/callback, identity federation discovery/exchange, provider API, legacy app/portal aliases, app-token endpoints, public form metadata and `/api/health`. Cookie-session `/api/...` endpoints are deliberately not cross-origin enabled. Allowed responses return `Access-Control-Allow-Origin: <exact origin>`, `Vary: Origin`, exposed provider/correlation headers and no `Access-Control-Allow-Credentials`. Preflight `OPTIONS` returns `204` with explicit method/header allowlists and `Access-Control-Max-Age`.
- **CSRF:** standalone endpoints are stateless and use one-time codes/PKCE + bearer tokens; they are exempt from cookie-CSRF checks because no ambient session cookie is accepted, and origin checks/PKCE bind browser flows. In-shell cookie mutations still require `X-CSRF-Token`.
- **CSP:** standalone pages must ship their own CSP. A typical cross-origin policy is `default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self' https://tickets.example; frame-ancestors 'none'; base-uri 'self'; form-action 'self'` (include only Tiny Tickets/origin/IdP endpoints actually used). Bootstrap returns the derived `csp.connectSrc` hints; Tiny Tickets API responses keep the tightened same-origin CSP and do not embed remote app frames. Do not use arbitrary iframes, `unsafe-eval` or tokens in query strings/logs.
- **Reverse-proxy notes:** terminate HTTPS, forward trusted scheme/host (`X-Forwarded-Proto`/`Host`), route `/apps/<app-id>/` to the app's static/backend server and `/api/` + `/t/<slug>/api/` to Tiny Tickets. Never expose `data/`, static source fragments or secrets. For a separate origin, add CORS allowlist entries rather than wildcard `*`.

Example cross-origin nginx split:

```nginx
# Tiny Tickets origin: https://tickets.example
location /api/ { proxy_pass http://tiny-tickets-public; }
location /t/  { proxy_pass http://tiny-tickets-public; }

# Standalone app origin: https://scope-crepe.example
location / {
  root /srv/scope-crepe/dist;
  try_files $uri /index.html;
}
# app backend proxies API calls to https://tickets.example/api/... using bearer tokens
```

## 6. Tenant selection, branding and enablement

Resolve the tenant from the app URL (`/t/<slug>/`), configured domain/subdomain, or explicit `?tenant=<slug>` before rendering/starting login. Bootstrap returns tenant `name`, `slug`, `brandColor`, `logoUrl`, `loginMessage`, `domains` and public OIDC `enabled`/`displayName`, so the standalone app can render tenant-branded login without tenant business data. Tenant administrators toggle the app per tenant; disabled apps return `plugin_disabled` for login/token exchange and are reported by health/bootstrap. Remote-mode apps are not added to the Tiny Tickets shell rail/sidebar; an operator links to them from their own deployment or reverse proxy.

## 7. Lifecycle and boundaries

- **Read-only:** token start/exchange/refresh/revoke return `403 read_only` because they write one-time code/refresh state, audit events and OIDC state. Read-only bootstrap/health remain available.
- **App/tenant lifecycle:** app disablement, grant removal, user deactivation/role changes, account deactivation, token expiry, refresh revocation and app-secret rotation take effect on provider calls and token exchange/refresh. Tenant cascade deletion removes all tenant standalone code/refresh documents and auth data; exports/clones omit them (and omit OIDC client secrets; re-enter OIDC config after clone).
- **Secrets:** no OIDC client secret, app credential secret, access/refresh token or authorization code is included in bootstrap, API listings, URLs (except the standard one-time code in the app redirect), logs, audit or tenant exports.
- **Out of scope:** public plugin marketplace/untrusted package loader, global remote-app directory or arbitrary iframes, full cross-install user identity federation/SAML/WebAuthn (#89), and multi-node/stateless HA session topology (#90). See [`authorization-layering.md`](authorization-layering.md), [`security.md`](security.md) and [`platform-shell.md`](platform-shell.md).
