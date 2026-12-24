# Authentication hardening: OIDC SSO, MFA, sessions, reset/invite and audit

Tiny Tickets keeps local/LDAP/HTTP Basic authentication and adds tenant-configurable enterprise authentication controls without external runtime dependencies. Secrets are encrypted at rest with the installation application secret and are never returned by APIs or exported in tenant bundles.

## Tenant authentication configuration

`GET /api/tenants/{id}/auth-config` (`core:admin.users`, `core:admin.auth` or `core:admin.tenant` read) returns sanitized configuration; `PUT /api/tenants/{id}/auth-config` (`core:admin.auth` or master) saves it. The Administration -> Authentication page exposes the same settings through `config/forms/auth_security.json` and shows recent auth audit events.

Tenant file `auth_config.json` (version 1):

- `oidc`: `enabled`, `displayName`, `issuer`, `clientId`, write-only `clientSecret` (stored as encrypted `clientSecretEncrypted`), `scopes`, optional explicit `redirectUri`/`authorizationEndpoint`/`tokenEndpoint`/`jwksUri` (otherwise discovery at `<issuer>/.well-known/openid-configuration`), `allowedDomains`, `autoProvision`, non-administrative `defaultRole`, `groupClaim` and `roleMappings` (`group => role`).
- `session`: `idleTimeoutMinutes` (0 disables) and `absoluteTimeoutMinutes` (0 disables; default 720).
- `mfa`: `required` (all tenant users) and `requireForPrivileged` (master/platform/tenant administrators).

Validation rejects invalid URLs/domains/scopes, privileged role mappings, enabling OIDC without issuer/client ID/secret and out-of-range timeouts. HTTP URLs are accepted only for local/mock hosts (`.test`, `.example`, localhost/loopback); production issuers should use HTTPS. The client secret is write-only: blank input keeps the stored secret; `clearClientSecret` removes it.

## OIDC authorization-code + PKCE flow

- `GET /api/auth/oidc/start?tenant=<slug>&returnTo=#/...` creates a single-use server-side state record (hashed state key, nonce, PKCE verifier, redirect URI, safe return path, 10-minute expiry) and returns `{authorizeUrl, state}`. The login page shows the configured SSO button when OIDC is enabled.
- `GET /api/auth/oidc/callback?code=...&state=...` consumes the state once, exchanges the code at the token endpoint with the PKCE verifier and client secret, verifies the ID token signature (`RS256` via JWKS or `HS256` with the client secret), issuer, audience, expiry/issue-time skew, nonce and `email_verified`, enforces allowed email domains and maps group claims to non-administrative roles. Existing active tenant users are linked by email; when `autoProvision` is enabled a new `authSource: oidc` user is created with no local password and mapped/default roles. Mapped roles are reconciled on later OIDC logins while manual roles are preserved. The callback establishes the normal session/CSRF flow and redirects to the safe return path.
- OIDC users cannot use local password login, password reset/invite or Basic auth. Local/LDAP/Basic and master break-glass remain available; Basic auth is rejected for accounts with MFA enabled so it cannot bypass MFA.
- Tests use an injected `HttpTransportInterface` (`config['oidc_transport']`) as a local mock IdP with no network calls.

## Password reset and invitation flow

- `POST /api/auth/password/forgot` accepts `{email, tenant?}` and always returns a generic `202` response to prevent account enumeration. For an active local person account it queues a `auth_password_reset` outbox email through the tenant mail account (no direct SMTP) with a single-use link `#/reset-password?token=...&tenant=<slug>&kind=reset`.
- `POST /api/users/{id}/invite` (`core:admin.users`) queues an `auth_invite` email for a local tenant person account; the Users page exposes an invite action for eligible active local accounts.
- `POST /api/auth/password/reset` and `POST /api/auth/invite/accept` accept `{token, password, passwordConfirm?, tenant?}`. Tokens are random, stored only as SHA-256 hashes in tenant `auth_tokens.json`, expire after 60 minutes, are single-use and invalidate previous unused tokens of the same kind for the user. Passwords follow `Input::passwordProblem`; success sets the password hash, marks the token used, revokes all sessions for the user and records an audit event. Invalid/expired/used tokens return `422 validation_failed` without leaking account existence.
- Public pages `#/forgot-password` and `#/reset-password` are available before sign-in. Read-only deployments reject reset/invite mutations with `403 read_only`.

## MFA, sessions and auth audit

- **TOTP MFA:** `GET /api/auth/mfa/status`, `POST /api/auth/mfa/begin`, `POST /api/auth/mfa/confirm` and `POST /api/auth/mfa/disable` manage dependency-free RFC 6238 TOTP (SHA-1, 6 digits, 30s, ±1 step window) with 8 single-use recovery codes. Secrets and recovery-code hashes live in control-plane `auth_mfa.json` (secrets encrypted; codes hashed) and are never exported. Enrollment/disable is available on `#/account/security` (user menu -> Security & sessions).
- **Login challenge:** when MFA is enabled, password login verifies the password, creates a single-use 5-minute challenge (`auth_mfa_challenges.json`, hashed token, max 5 attempts) and returns `401 mfa_required` with `details.challengeId`. `POST /api/auth/mfa/verify` accepts `{challengeId, code}` (TOTP or recovery code) and completes the normal session. Recovery codes are consumed once.
- **Enforcement:** when `mfa.required` or `mfa.requireForPrivileged` applies and the user has not enrolled, login still establishes a session with `mfaEnrollmentRequired: true`; `requireContext()` blocks other APIs with `403 mfa_enrollment_required` until the user enrolls on `#/account/security` (auth context, logout, MFA and session endpoints remain reachable).
- **Sessions:** `auth_sessions.json` stores hashed session identifiers, user/tenant, provider, IP, user-agent, created/last-seen timestamps and revocation state. Idle/absolute timeouts are enforced on every authenticated session request; expired sessions are revoked. `GET /api/auth/sessions`, `DELETE /api/auth/sessions/{id}` and `POST /api/auth/sessions/revoke-others` list/revoke the signed-in user's sessions. Password reset revokes all sessions for the user; logout revokes the current session. Read-only deployments skip session/audit writes and keep login usable.
- **Audit:** `auth_events.json` (global control-plane, bounded 5000, tenant-scoped reads via `GET /api/auth/events` for admin roles) records login success/failure/throttle/MFA challenge, logout, OIDC start/callback/login, password reset request/sent/completed/failed, invite issued/sent/accepted, MFA setup/enable/disable/verify, session revocation and config updates. Details are scrubbed of token/secret/password/code keys; raw tokens and passwords are never stored. Tenant deletion purges tenant auth files and removes matching global sessions/events/MFA/challenges/OIDC states.

## Tenant lifecycle and limits

- Blueprint/full exports include sanitized `authConfig` without OIDC client secrets; OIDC is exported disabled and imported/cloned disabled with no secret plus a warning to re-enter it. Runtime auth state (`auth_tokens.json`, `auth_sessions.json`, `auth_events.json`, `auth_mfa.json`, `auth_mfa_challenges.json`, `auth_oidc_states.json`) is never exported.
- Cascade tenant deletion removes `auth_config.json`, `auth_tokens.json` and purges global auth runtime records for the tenant/users.
- SCIM provisioning/quotas (#79), attachment/retention hardening (#80) and field permissions/delegated administration/HTTP session hardening (#81) are documented in sibling docs; SAML, WebAuthn/passkeys, external IdP/AV certifications and remote frontend SSO rollout remain out of scope.
