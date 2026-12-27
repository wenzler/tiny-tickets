# Identity federation for cross-install users (#89)

Tiny Tickets proves a user's identity per installation and, with #89, can accept a user authenticated by a configured trusted OIDC IdP/client and issue a short-lived, audience/scope-bound delegated app token without sharing a PHP session or duplicating passwords. Federated identity proves **who** the subject is; authorization still comes from the target tenant's app grants, token scopes, the mapped user's roles/ownership and field/object policies.

## 1. LDAP/AD baseline and honest SSO boundary

- Tenant directory-backed accounts (`authBackend: ldap`) remain first-class: users authenticate with their LDAP/AD credentials on **each** installation, are provisioned/synchronized with tenant-scoped roles, and can be selected as service accounts/actors. Local accounts remain available for bootstrap/break-glass.
- LDAP/AD alone is **not** cross-install SSO: matching directory credentials do not produce a shared browser session or a delegated token at another installation. True cross-install SSO requires a shared OIDC/IdP (the path implemented here) or a trusted token exchange broker. SAML and WebAuthn/passkeys remain explicit future work and are not claimed as implemented.
- Service-principal client credentials (`app_credentials.json`) and actorless provider credentials remain non-user background principals. They cannot be mapped to a user through identity federation, cannot impersonate a user via assertion exchange, and remain subject to provider operation actorless allowlists and operation-level policy.

## 2. Trusted external identity provider registry

Tenant authentication configuration (`auth_config.json`, managed through `PUT /api/tenants/{id}/auth-config` and the Administration -> Authentication UI/summary) gains an `identityFederation` section:

```json
{
  "identityFederation": {
    "enabled": true,
    "providers": [
      {
        "id": "shared-idp-scope",
        "label": "Shared IdP for Scope Crepe",
        "enabled": true,
        "issuer": "https://idp.example.com/realms/northwind",
        "clientId": "tiny-tickets-central",
        "audience": ["tiny-tickets-central", "scope-crepe-remote"],
        "clientSecret": "<write-only; HS256 verification>",
        "jwksUri": "https://idp.example.com/realms/northwind/protocol/openid-connect/certs",
        "allowedDomains": ["northwind.example"],
        "autoProvision": true,
        "defaultRole": "app:tiny_tickets:service_requester",
        "groupClaim": "groups",
        "roleMappings": { "IT-Service-Desk": "app:tiny_tickets:support_agent" },
        "claimMapping": { "subject": "sub", "email": "email", "name": "name", "groups": "groups" },
        "peerInstallId": "",
        "allowedScopes": ["incidents:read", "incidents:link"],
        "maxAssertionAgeSeconds": 300
      }
    ]
  }
}
```

- Each provider is a configured issuer/audience/client entry with a write-only `clientSecret` (stored AES-256-GCM encrypted; `hasClientSecret` exposed instead) and/or `jwksUri` for RS256 verification. Issuer URLs require HTTPS (HTTP only for local/mock `.test`/`.example`/loopback hosts). Secrets never appear in sanitized config responses, listings, audit or tenant exports.
- Claim mapping is configurable (`subject`, `email`, `name`, `groups` claim names). Role mappings and the default role are restricted to non-administrative assignable roles; tenant/platform/master roles are rejected and re-checked defensively at exchange time. `allowedDomains` restricts accepted email domains. `allowedScopes` is an optional ceiling intersected with the target app grant. `maxAssertionAgeSeconds` bounds assertion freshness beyond the token's own `exp` (default 300 s, 30-3600 range).
- Set `peerInstallId` to bind this trusted client to an explicit connected-installation inbound peer (#87). The assertion must then carry no conflicting `installId` (or the matching `installId`/`peerInstallId`), the inbound peer must exist, be active and match `callingApp`/`providerApp`; token issuance is bound to that peer and its allowed-scope ceiling applies in addition to tenant grants. Disabling/revoking the peer blocks future exchange and provider calls with peer-bound tokens (`403 peer_disabled`/`peer_trust_revoked`/`peer_scope_missing`/`peer_identity_mismatch`).
- Public discovery: `GET /api/auth/identity/providers?tenant=<slug>` returns `enabled` plus sanitized provider metadata (`id`, `label`, `issuer`, `clientId`, `audience`, `allowedScopes`, optional `peerInstallId`) for tenant-branded login/app configuration; never secrets. A disabled provider or disabled tenant `identityFederation` returns not enabled/empty.
- Config lifecycle: `exportForTransfer` strips provider secrets, disables identity federation/providers on export and adds a re-entry warning; `importForTransfer` keeps sanitized provider metadata but disables federation and clears secrets. Cascade tenant deletion removes `identity_federation_replay.json` and config; app-secret rotation re-encrypts provider client secrets via the existing `auth_config.json` transform.

## 3. Provider-neutral assertion exchange flow

`POST /api/auth/identity/exchange` (public tenant-aware route; `tenant` query/body or path realm) accepts:

```json
{
  "assertion": "<OIDC ID token / signed JWT from the trusted provider>",
  "providerId": "shared-idp-scope",
  "appId": "scope_crepe",
  "providerApp": "tiny_tickets",
  "scopes": ["incidents:read"]
}
```

`providerId` is optional when the assertion `iss` uniquely identifies a configured provider; otherwise it selects the trusted client. The endpoint validates:

1. **Trusted client/assertion verification:** JWT structure, `HS256` with the configured client secret or `RS256` via configured JWKS, `iss` exact issuer, `aud` contains configured audience/client ID (and `azp` matches clientId when present), `exp`/`nbf`/`iat` validity, required `sub`, `email_verified !== false`, and configured freshness (`maxAssertionAgeSeconds`). Errors: `401 identity_provider_not_trusted`, `401 identity_assertion_invalid`, `401 identity_assertion_stale`.
2. **Replay protection:** the assertion hash (combined with `jti` when present) is inserted atomically into tenant `identity_federation_replay.json` with expiry; reuse returns `401 identity_assertion_replayed`. The document is bounded, pruned on expiry, operational-only, excluded from exports/clones and purged with tenant deletion.
3. **No token chaining:** the endpoint rejects any `Authorization` header (`403 identity_token_exchange_forbidden`) and only accepts the trusted IdP assertion. Existing user API tokens, `ttapp_...` delegated tokens, service credentials and actorless tokens cannot be exchanged/escalated here.
4. **Peer binding (optional):** see `peerInstallId` above; assertion/peer identity/app mismatches and disabled/revoked peers fail with the stable federation codes.
5. **User mapping/JIT:** the configured email claim must be a valid email; allowed-domain restrictions apply (`403 identity_domain_not_allowed`). Existing active tenant users are linked by tenant email; inactive users return `403 account_inactive`; API-only/service accounts return `403 identity_account_not_interactive`; missing users require `autoProvision` (`403 identity_provisioning_denied`) and are created as OIDC-sourced users with no local password, non-administrative mapped/default roles and directory groups/sync timestamp. Existing OIDC/directory-backed users reconcile mapped groups/roles while preserving manual assignments, matching the existing OIDC callback semantics.
6. **Grant/scope/actor authorization:** requested scopes must be allowed by the trusted provider ceiling (`403 identity_scope_missing` if outside), optional peer ceiling (`403 peer_scope_missing`), current tenant app grant/manifest (`403 app_grant_missing`) and token subset; the calling app/provider must be enabled (`403 plugin_disabled`) and have requested grants. `AppTokenService::issue` constructs the short-lived `ttapp_...` token for the mapped user (`iss`, `aud`, `sub`, `tenantId`, scopes, `iat`/`exp`/`jti`, optional `peerId`/`peerInstallId`, actorType user) and audits the exchange through `AppGrantService`. The response returns token metadata, scopes, actor info and sanitized `identityFederation` metadata (`providerId`, `issuer`, `subject`, `email`, `userId`, calling/provider app, optional peer IDs); no assertion or client secret is echoed.

The mapped user's provider calls still pass through `ProviderOperationDispatcher`/`AppGrantService`: the provider re-checks the token audience, current tenant grants, token scopes, peer trust/ceilings, plugin enablement and the acting user's role/capability/ownership/field policies on every call. A user with a valid assertion but no target permission/ownership gets the same `403`/`404` policy result as a local user; identity federation never grants tenant-wide authority.

## 4. Revocation, audit and lifecycle

- **Short-lived tokens:** access tokens expire per `TINY_TICKETS_APP_TOKEN_TTL`; exchange returns no refresh token, so freshness is obtained by re-authenticating with the IdP. Existing standalone PKCE refresh tokens (#88) remain a separate sessionless path for apps using Tiny Tickets-mediated OIDC login.
- **User/app deactivation:** provider dispatch rejects tokens whose user is inactive/deleted, whose app/provider is disabled, or whose tenant grants/scopes are revoked; assertion exchange re-checks active user/app/provider/grant/peer state. Peer revocation/disable invalidates peer-bound tokens/trust on subsequent calls. App-secret rotation invalidates all outstanding delegated tokens via signing-key rotation.
- **Service/actorless separation:** actorless/service credentials cannot impersonate a user; actorless operations remain deny-by-default and user-owned operations reject actorless principals. A trusted identity provider assertion must map to an active person account.
- **Audit:** `AuthSecurityService` records tenant-scoped `identity_assertion_exchange` success/failure events with providerId, issuer, subject, app/provider, scopes, actor/email and IP metadata (no assertion, token, secret or password). `AppGrantService` records the delegated token exchange and provider call audit (`actorType=user`, calling/provider app, actor id/name); no raw credentials/tokens are stored in audit.
- **Read-only/tenant lifecycle:** read-only deployments reject `POST /api/auth/identity/exchange` (`403 read_only`) and provider discovery remains readable. Tenant deletion purges replay state; exports/clones exclude replay state and strip provider secrets/disables federation; cloned tenants require re-entering provider secrets and re-enabling identity federation.
- **No external dependency:** tests use generated HS256/RS256 assertions and an injected `HttpTransportInterface` for JWKS, with no network/IdP dependency.

## 5. Provider-neutral token exchange alternatives and out of scope

- For apps deployed standalone, the #88 flow (`/api/auth/standalone/start` -> tenant IdP -> `/api/oidc/callback` -> one-time code -> `/api/auth/standalone/token`) remains the recommended browser login path when the tenant IdP can redirect to Tiny Tickets. Assertion exchange is the server-to-server/shared-IdP path where the app backend already holds a valid IdP ID token/assertion and needs a short-lived delegated token at Tiny Tickets without a browser session at Tiny Tickets.
- Out of scope: full SAML/WebAuthn implementation (tracked as future dependencies), general IGA/access-review/SoD platform, cross-install shared session cookies/SQL session sharing (#90 covers single-install HA sessions), and multi-master DB identity state. See [`standalone-apps.md`](standalone-apps.md), [`auth-hardening.md`](auth-hardening.md), [`platform-shell.md`](platform-shell.md) and [`authorization-layering.md`](authorization-layering.md).
