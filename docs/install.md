# Scriptable installation and restore

`bin/install` initializes a fresh Tiny Tickets installation non-interactively. It calls the same `SetupService` as the web setup wizard, so validation, password hashing, `secrets.json` permissions, LDAP connection creation, default mailbox setup and lock-out rules stay identical. It refuses to touch an already-initialized data directory.

For restores, `--tenant-dump=FILE` validates a Tiny Tickets tenant export bundle before any setup writes happen and then injects it into the newly created first tenant with `TenantTransferService::importInto()`. Running it against an empty data directory with a `full` tenant export restores tenant configuration plus transactional data and attachments.

## Quick examples

Standard non-interactive installation:

```sh
php bin/install \
  --tenant-name="Northwind Traders" \
  --tenant-slug=northwind \
  --support-email=servicedesk@northwind.example \
  --mail-queue-email=no-reply@northwind.example \
  --timezone=Europe/London \
  --admin-name="Alex Morgan" \
  --admin-email=alex.morgan@northwind.example \
  --admin-password-file=/run/secrets/tiny-tickets-master-password \
  --group-name="Service Desk" \
  --group-description="First-line support"
```

Install into a dedicated data directory (the first tenant starts on the default isolated JSON volume; configure a per-tenant SQLite/PostgreSQL volume later in **Administration -> Storage** or via `bin/tenant-restore --storage-driver=...`; see [`storage.md`](storage.md)):

```sh
php bin/install \
  --data-dir=/srv/tiny-tickets-data \
  --tenant-name="Contoso" --tenant-slug=contoso \
  --admin-name="Dana Admin" --admin-email=dana@contoso.example \
  --admin-password-file=/run/secrets/tiny-tickets-master-password \
  --group-name="Service Desk"
```

Restore a full tenant export (bundle JSON saved from `GET /api/tenants/{id}/export?mode=full` or the Tenants page):

```sh
TINY_TICKETS_ADMIN_PASSWORD='Str0ngPassword!123' php bin/install \
  --data-dir=/srv/tiny-tickets-restored \
  --admin-name="Alex Morgan" \
  --admin-email=alex.morgan@northwind.example \
  --tenant-dump=/backups/contoso-full.json
```

The restore example omits tenant, group and mailbox parameters: when `--tenant-dump` is supplied, omitted setup values default to the bundle's tenant settings, a matching bundle group (including its exact code so the setup group merges instead of duplicating) and the default bundle mailbox. Explicit flags always win.

Use `--tenant-dump=-` to read the bundle from stdin, for example in a pipeline. Run `php bin/install --help` for the generated option list.

## Offline data-format migrations

Take a backup (or full data-directory copy), stop web/worker/cron processes and run offline data-format migrations before serving upgraded traffic. The framework redesign migration rewrites role assignments/token abilities, directory/OIDC role mappings, team hierarchy metadata and declared app ownership fields:

```sh
php bin/migrate-framework-model --dry-run --json
php bin/migrate-framework-model --json
```

Use `--data-dir=DIR`/`--sqlite=FILE` to target another volume and `--tenant=ID` to restrict tenant-scoped rewrites. The command validates references and cross-tenant isolation before writing, supports JSON/SQLite/PostgreSQL-compatible tenant stores, is idempotent and rolls back already-applied documents on a write failure. See [`framework-redesign.md`](framework-redesign.md) and [`storage.md`](storage.md) for the persisted shapes and app declarations; other domain migrations (`bin/migrate-*`) are listed in [`storage.md`](storage.md).

## Core setup parameters

| CLI option | Setup field / behavior |
| --- | --- |
| `--tenant-name=NAME` | `tenantName`; organisation / first tenant name (required unless derived from a dump) |
| `--tenant-slug=SLUG` | `tenantSlug`; workspace slug, derived from tenant name when omitted |
| `--support-email=EMAIL` | `supportEmail`; service desk email |
| `--mail-queue-email=EMAIL` | `mailQueueEmail`; default notification mailbox, defaults to `no-reply@<slug>.example` |
| `--timezone=ZONE` | `timezone`; supported display timezone, default `UTC` |
| `--admin-name=NAME` | `adminName`; master administrator full name |
| `--admin-email=EMAIL` | `adminEmail`; master administrator work email |
| `--admin-password=PASSWORD` | `adminPassword`; master administrator password |
| `--admin-password-file=FILE` | Reads `adminPassword` from a file and strips a trailing newline |
| `--group-name=NAME` | `groupName`; first support group name |
| `--group-code=CODE` | Optional `groupCode`; short group code, derived from group name when omitted |
| `--group-description=TEXT` | `groupDescription`; first support group description |
| `--auth-backend=local\|ldap` | `authBackend`; local accounts or LDAP / Active Directory, default `local` |
| `--ldap-host=HOST` | `ldapHost` |
| `--ldap-port=PORT` | `ldapPort`; default 389, or 636 for LDAPS |
| `--ldap-encryption=starttls\|ldaps\|none` | `ldapEncryption`; default `starttls` |
| `--ldap-tls-verify=1\|0` | `ldapTlsVerify`; default enabled |
| `--ldap-base-dn=DN` | `ldapBaseDn` |
| `--ldap-bind-dn=DN` | `ldapBindDn` |
| `--ldap-bind-password=PASSWORD` | `ldapBindPassword` |
| `--ldap-bind-password-file=FILE` | Reads `ldapBindPassword` from a file and strips a trailing newline |
| `--ldap-user-filter=FILTER` | `ldapUserFilter`; must contain `{login}` |
| `--include-demo-tenant` | Creates the separate Northwind demo tenant after setup; disabled by default for scripted/production installs |

Prefer `--admin-password-file` or the `TINY_TICKETS_ADMIN_PASSWORD` environment variable over `--admin-password` so secrets do not appear in process lists or shell history. LDAP bind secrets can use `--ldap-bind-password-file` or `TINY_TICKETS_LDAP_BIND_PASSWORD`. Password resolution order is flag, file, then environment variable. Passwords and bind secrets are never printed.

## HTTPS, reverse proxies and security headers

Serve Tiny Tickets only over HTTPS at the web server/reverse proxy. API responses and the HTML shell emit baseline hardening headers (nosniff, frame denial, referrer policy, permissions policy, same-origin opener policy and a same-origin CSP with `frame-ancestors 'none'`), send `Cache-Control: no-store` on API responses, and keep session cookies `HttpOnly`.

- **HSTS:** `Strict-Transport-Security` is off by default. After HTTPS termination is verified for every tenant path and subdomain, set `TINY_TICKETS_HSTS=1` (alias `TINY_TICKETS_SECURITY_HSTS=1`); optionally tune `TINY_TICKETS_HSTS_MAX_AGE` (seconds, default 31536000).
- **Session cookie flags:** Secure is detected from HTTPS/`X-Forwarded-Proto`; if the proxy does not forward the original scheme, set `TINY_TICKETS_SESSION_SECURE=1`. `TINY_TICKETS_SESSION_SAMESITE` accepts `Lax` (default), `Strict` or `None` (`None` forces Secure); `TINY_TICKETS_SESSION_NAME` overrides the cookie name.
- **Reverse proxy hygiene:** forward only trusted scheme/host information, terminate TLS with modern protocols, and restrict direct access to the PHP/data directories. See [`authorization-hardening.md`](authorization-hardening.md).
- **HA / multi-node operations:** HA deployment uses one shared PostgreSQL primary/standby, shared control plane/session/rate-limit/job state, shared blob root and the same app secret across nodes; run `php bin/postgres-migrate` once per database and see [`ha-operations.md`](ha-operations.md) for env variables, readiness checks, failover/fencing, drain, rotation and backup runbooks.
- **Standalone/remote apps:** serve a standalone app on the same origin reverse-proxy path first (route `/apps/<app>/` to its own static/backend server), or configure exact `frontend.standalone.allowedOrigins`/`redirectUris` in `config/plugins.json` for cross-origin deployments. Cross-origin access is exact-allowlist CORS without credentials and limited to standalone/provider API routes; provide an app CSP with explicit `connect-src`. See [`standalone-apps.md`](standalone-apps.md).

### ModSecurity and OWASP CRS

Tiny Tickets can run behind Apache ModSecurity with the OWASP Core Rule Set (CRS 3.x). Keep the WAF enabled for the whole site, including `/api/`; do not bypass ModSecurity for API or JSON routes. Put app-specific rules in the server configuration (`VirtualHost`, `Directory` or `Location`/`LocationMatch`), not in `public/.htaccess`: that file is for rewrites and headers, and per-directory ModSecurity directives are commonly ignored or disallowed depending on `AllowOverride`.

Recommended baseline:

- Validate in `SecRuleEngine DetectionOnly` first, review alerts, then switch to `On`. Keep CRS includes and anomaly thresholds; do not globally remove the `942xxx`/`949xxx` rules or lower the threshold.
- `SecRequestBodyAccess On` is required for ModSecurity to inspect JSON login/API bodies. `SecResponseBodyAccess Off` is normally enough because responses are HTML, JSON, static assets and file downloads.
- Size limits must fit Tiny Tickets uploads. The default attachment/Doc Drawer limit is 10 MiB (`config/itsm/attachments.json`, `config/itsm/drawer.json`); keep `SecRequestBodyLimit`, `SecRequestBodyNoFilesLimit`, PHP `post_max_size` and `upload_max_filesize` aligned with headroom for multipart overhead. The values in the example below give headroom for the default 10 MiB limit once PHP is configured to match.
- CRS rule `942140` ("Common DB Names Detected") matches legitimate values such as `northwind`, `tempdb` or `information_schema`. The seeded Northwind demo login (`demo-tenant-admin@northwind.example` / tenant `northwind-tech`) hits this rule as a critical false positive on `/api/auth/login`. Exclude only the login `email` and `tenant` JSON fields from rule `942140` on that endpoint; keep all other fields and CRS rules active. If other fields trigger the same rule (for example free-text search, ticket descriptions or knowledge content containing database names), add separate narrow exclusions for those specific routes/parameters after checking DetectionOnly logs - never disable `942140` globally.

Recommended Apache `VirtualHost` (or server config) example:

```apache
<VirtualHost *:443>
    ServerName support.example.com
    DocumentRoot /var/www/tiny-tickets/public

    # Keep your existing CRS include and SecRuleEngine configuration. Tune these
    # limits to PHP post_max_size/upload_max_filesize and the app upload limits.
    SecRequestBodyAccess On
    SecRequestBodyLimit 33554432
    SecRequestBodyNoFilesLimit 16777216
    SecResponseBodyAccess Off

    # CRS 942140 flags legitimate "northwind" values in login JSON. Exclude
    # only email and tenant on the login route; this also matches
    # /t/<slug>/api/auth/login and subdirectory installs such as /tickets/api/auth/login.
    SecRule REQUEST_URI "@rx /api/auth/login(?:\?|$)" \
        "id:100150,phase:1,pass,nolog,ctl:ruleRemoveTargetById=942140;ARGS:email"
    SecRule REQUEST_URI "@rx /api/auth/login(?:\?|$)" \
        "id:100151,phase:1,pass,nolog,ctl:ruleRemoveTargetById=942140;ARGS:tenant"
</VirtualHost>
```

Equivalent `LocationMatch` form if you keep endpoint-specific rules in a separate server include (use this **or** the `VirtualHost` `SecRule` pair above, not both):

```apache
<LocationMatch "(?:^|/)api/auth/login$">
    SecRuleUpdateTargetById 942140 "!ARGS:email"
    SecRuleUpdateTargetById 942140 "!ARGS:tenant"
</LocationMatch>
```

Fallback only when the host exposes per-directory `.htaccess` configuration and explicitly permits ModSecurity there (`AllowOverride` plus the host's ModSecurity policy): put the same request-scoped rules in `public/.htaccess` wrapped in `<IfModule mod_security2.c>`. Prefer the server-level configuration above; `.htaccess` rules can be silently ignored or blocked by a host that does not allow them, and are harder to audit. `<Files>` is not a substitute for URL matching because Tiny Tickets routes `/api/...` requests through `public/index.php`.

```apache
# public/.htaccess - only if your host allows ModSecurity directives per directory.
<IfModule mod_security2.c>
    SecRule REQUEST_URI "@rx /api/auth/login(?:\?|$)" \
        "id:100150,phase:1,pass,nolog,ctl:ruleRemoveTargetById=942140;ARGS:email"
    SecRule REQUEST_URI "@rx /api/auth/login(?:\?|$)" \
        "id:100151,phase:1,pass,nolog,ctl:ruleRemoveTargetById=942140;ARGS:tenant"
</IfModule>
```

After changing the configuration, run `apachectl configtest` and reload Apache, then verify in the ModSecurity audit/debug log that a demo login no longer triggers `942140` on `email`/`tenant` while other SQLi/XSS rules remain active. Rule IDs `100150`/`100151` are examples; pick unused IDs in your local rule range.

## Runtime configuration overrides

| CLI option | Applies before config load |
| --- | --- |
| `--data-dir=DIR` | `TINY_TICKETS_DATA_DIR`; target data directory |
| `--app-url=URL` | `TINY_TICKETS_URL`; public base URL used in generated links |
| `--tenant-backup=FILE` | Portable tenant backup package (`tiny-tickets-tenant-backup` v1) injected into the first tenant |
| `--storage-driver=json\|sqlite\|pgsql` | First tenant default storage driver (default `json`) |
| `--storage-config=JSON` | First tenant storage profile JSON (path/DSN/credentials/blob/appBindings; credentials encrypted) |
| `--tenant-admin-name/email/password` | Optional initial local tenant administrator handover |

## Tenant backup/restore on a fresh installation

`bin/install` initializes the platform control plane and first tenant. It accepts `--tenant-backup=FILE` for a portable `tiny-tickets-tenant-backup` v1 package (checksum verified; `--tenant-dump` also auto-detects this format) and injects its bundle into the first tenant; `--tenant-dump=FILE` remains for raw tenant export bundles. Optional `--storage-driver=json|sqlite|pgsql` and `--storage-config=JSON` configure the first tenant's storage profile (including `appBindings`), and `--tenant-admin-name/email/password` create the initial local tenant administrator handover (password also via `TINY_TICKETS_TENANT_ADMIN_PASSWORD`). To restore an additional backup package into a fresh tenant volume on an initialized installation, run `php bin/tenant-restore --file=/backups/tenant-backup.json [--storage-driver=...] [--storage-config=JSON] [--admin-email=EMAIL --admin-name=NAME]`. Both verify checksums, apply tenant domains/branding/login message, import with remapped references and roll back on failure. Backend changes/upgrades are backup/restore-only; there is no storage migration script.

## App-secret rotation runbook

Rotating the installation app secret re-encrypts secrets protected by `Crypto` (tenant storage profiles, LDAP bind passwords, OIDC client secrets, MFA TOTP secrets, webhook signing secrets, Doc Drawer connector credentials, remote provider endpoint credentials and federation peer outbound credentials), preserves app-credential secret-hash verification through an encrypted credential hash key, and rotates the signing key so all previously issued `ttapp_...` tokens and HMAC-signed links are immediately invalid.

1. Stop the web frontend and all workers (`job-worker`, `mail-agent`, report/SLA crons) and take a fresh filesystem backup of the whole data directory plus cold archive paths (`bin/tenant-backup` is useful for tenant data, but the rotation also touches control-plane encrypted storage profiles and MFA secrets, so keep a full backup).
2. Preview: `php bin/rotate-app-secret --new-secret=<64-hex-chars> --dry-run` (or `--generate --dry-run`). A dry run performs no writes and prints tenant/document/field counts.
3. Run for real with a writable installation: `php bin/rotate-app-secret --new-secret=<64-hex-chars>` or `--generate`. With `--generate`, the new secret is printed once; store it in your secret manager. Never pass secrets on shared shell history where avoidable.
4. Verify encrypted configurations still resolve (tenant storage, LDAP test, OIDC sign-in, webhook test, Doc Drawer connector test, remote provider endpoint, federation peer outbound credential/handshake) and that old `ttapp_` tokens now return `401`. Service-principal credentials created before rotation keep working only if their client secret is unchanged (hash key preserved); old user password-reset/feedback/privacy links must be reissued.
5. If any step fails during re-encryption, the tool stops before rotating `secrets.json`, restores documents already rewritten in this run, and exits non-zero. If you must roll back after a completed rotation, restore the full backup taken in step 1 while the application is stopped; do not attempt to run the old and new app secret against the same partially rewritten data tree. Read-only deployments reject rotation (`read_only`).

## Tenant dump injection / restore semantics

- The dump is decoded and validated (format, schema version, mode and SHA-256 section integrity) before `SetupService::complete()` runs. Invalid or tampered dumps exit non-zero without creating `secrets.json`.
- The dump may be a `full` or `blueprint` tenant export. `full` restores transactions and verified attachment/drawer payloads as well; `blueprint` restores tenant configuration and master data only.
- `bin/install` creates the first tenant and master administrator, applies the bundle's `brandColor` and `strictFourEyes` tenant settings, then merges the bundle into that first tenant. It does not create a second tenant for the dump.
- Omitted tenant name, slug, support email, timezone, first-group details and default mailbox are taken from the bundle where present. The first group is selected from the bundle and its code is passed through so the initial setup group merges by code rather than leaving a duplicate placeholder group.
- The master administrator created from the CLI flags is the local break-glass login (temporary compatibility composition of platform administration plus an all-tenants tenant-administrator grant). Use `--tenant-admin-*` to create a separate local `core:tenant_administrator` handover for the first tenant. Exports deliberately never contain password hashes, API tokens or LDAP bind passwords, so imported tenant users receive unusable random password hashes and need an administrator password reset before sign-in. API tokens must be recreated.
- Archived cold records, outbox email bodies and operational-only ledgers are not part of tenant exports; see [`tenant-transfer.md`](tenant-transfer.md) for the complete transfer boundary.
- The installation must be uninitialized. Existing data is never overwritten, and `TINY_TICKETS_READ_ONLY=1` causes an immediate refusal.

## Exit codes and output

- `0` - installation (and optional dump injection / demo tenant seeding) completed.
- `1` - validation, setup, dump integrity, secret-file or runtime failure. Field validation errors are printed on stderr.
- `2` - CLI usage error (unknown option, missing value or unexpected positional argument).

Successful output prints the data directory, tenant ID/name/slug, master admin email, first group code, default mailbox, dump section/record/warning summary and optional demo tenant ID. It never prints passwords.

## Runtime configuration and authentication reference (moved from README)


> Reference material moved from the former README during the #75 documentation cleanup; kept here so no detail is lost.

## Runtime configuration (moved from README)

Runtime settings live in `config/config.php` and can be overridden with environment variables.

| Variable | Default | Purpose |
| --- | --- | --- |
| `TINY_TICKETS_DATA_DIR` | `<project>/data` | Directory for all JSON data, locks and logs. Relative paths resolve against the installation root so CLI and web share the same tree. |
| `TINY_TICKETS_URL` | auto-detected | Public base URL used to build links in emails, including any subdirectory prefix (for example `https://tickets.example.org/tickets`). |
| `TINY_TICKETS_APP_TOKEN_TTL` | `300` | Lifetime in seconds (1-3600) of short-lived delegated cross-app tokens issued by `POST /api/platform/app-tokens/exchange` and standalone token exchange/refresh. |
| `TINY_TICKETS_STANDALONE_CODE_TTL` | `120` | Lifetime in seconds (30-600) of one-time standalone app OIDC authorization codes. |
| `TINY_TICKETS_STANDALONE_REFRESH_TTL` | `28800` | Lifetime in seconds (60-2592000) of rotating standalone refresh tokens. |
| `TINY_TICKETS_BASE_PATH` | auto-detected | URL path prefix when installed in a subdirectory (for example `/tickets`). Detected from `SCRIPT_NAME`; set explicitly if routing is rewritten unusually. |
| `TINY_TICKETS_DEBUG` | `false` | When true, HTTP 500 responses include exception class, message, file and line in `error.details`. |
| `TINY_TICKETS_AUTH_BASIC` | `true` | Enable HTTP Basic / Apache Basic authentication verified against the user's configured backend (local password hash or LDAP bind). Set to `0` to disable it. |
| `TINY_TICKETS_AUTH_BASIC_REALM` | `Tiny Tickets` | Realm name used in the `WWW-Authenticate: Basic` challenge on invalid Basic credentials. |
| `TINY_TICKETS_WEBHOOK_ALLOW_PRIVATE_HOSTS` | `false` | Explicit isolation override allowing outbound webhook URLs to target private/localhost addresses; keep false in production (SSRF guard). |
| `TINY_TICKETS_HSTS` / `TINY_TICKETS_SECURITY_HSTS` | `false` | Enable `Strict-Transport-Security` on API and HTML shell responses; only enable after every route is verified HTTPS-terminated. |
| `TINY_TICKETS_HSTS_MAX_AGE` | `31536000` | HSTS max-age in seconds. |
| `TINY_TICKETS_SESSION_NAME` | `tiny_tickets_sid` | Session cookie name. |
| `TINY_TICKETS_SESSION_SAMESITE` | `Lax` | `Lax`, `Strict` or `None`; `None` forces `Secure`; invalid values fall back to `Lax`. |
| `TINY_TICKETS_SESSION_SECURE` | auto | Empty uses detected HTTPS (`X-Forwarded-Proto` aware); `1`/`0` force Secure for explicit proxy setups. HttpOnly is always on. |
| `TINY_TICKETS_HA_ENABLED` and HA variables | `false` | Opt-in stateless multi-node HA mode: `CONTROL_PLANE=postgres`, `SESSION_STORE=shared`, `BLOB_STORE=shared`, `SHARED_BLOB_ROOT`, node id/role/draining, control PostgreSQL DSN/retry/timeouts and `HA_AUTO_MIGRATE=0` (see [`ha-operations.md`](ha-operations.md) for the full table and runbooks). |


SMTP/IMAP credentials, SASL/TLS settings, retries and filter plugins live in the separate mail agent configuration ([`docs/mail-agent.md`](mail-agent.md)); core only stores tenant mail queues and the outbox.

If `TINY_TICKETS_URL` is empty, the base URL for email links is detected from the request (`Host` header, HTTPS / `X-Forwarded-Proto` and the detected subdirectory base path). Set `TINY_TICKETS_URL` explicitly in production so email links are always correct.

## Authentication provider reference (moved from README)

**Interactive login:** `POST /api/auth/login` resolves the tenant before authentication (path/domain/subdomain/query/body or shared selector), finds the tenant-bound user by email (duplicate emails across tenants are allowed) and verifies credentials with `CredentialVerifier`. Local accounts (`authSource: local`) use `password_verify` against the hash in `secrets.json`; LDAP/AD accounts (`authSource: ldap`) authenticate by simple bind against their tenant's configured directory connection (`DirectoryService` -> `LdapClient`, supporting LDAPS or StartTLS with TLS verification). A successful login establishes a session + CSRF token.

**HTTP Basic:** send `Authorization: Basic base64(email:password)` (for example `curl -u user@example.org:password`). `BasicAuthProvider` uses the same `CredentialVerifier`, so both local and LDAP users work and Basic attempts share the login throttle. Rejected credentials return `401 invalid_basic_credentials` as JSON **without** a second `WWW-Authenticate` challenge, avoiding browser prompt loops when Apache already challenges the request. Basic credentials are only used to establish a new session when no Tiny Tickets session exists; an established session (for example via the login form) is authoritative even if the outer Apache credentials differ. `/api/auth/session` returns `200 {authenticated:false}` for invalid Basic credentials and before setup, so the setup wizard/login page is never blocked by an Apache Basic fence.

**Apache Basic Auth:** when Apache authenticates and sets `REMOTE_USER`, Tiny Tickets accepts the request only when Apache also forwards the Basic credentials (`CGIPassAuth On` or equivalent), `REMOTE_USER` equals the Basic username (use the user's email address), and the forwarded password verifies against the user's backend. An Apache htpasswd/LDAP front gate with a different password is rejected. Apache LDAP can be used as an outer fence; Tiny Tickets still verifies the user backend unless Basic is disabled.

```apache
<Directory /var/www/tiny-tickets/public>
    AuthType Basic
    AuthName "Tiny Tickets"
    AuthBasicProvider file
    AuthUserFile /etc/apache2/tiny-tickets.htpasswd
    Require valid-user
    CGIPassAuth On
</Directory>
```

Add `Alias /tickets /var/www/tiny-tickets/public` above the `<Directory>` block to serve the same install under a subdirectory. The SPA completes the CSRF-protected flow with the browser's Basic credentials and its normal session cookie. Direct non-browser Basic API clients should use a cookie jar and the CSRF token from `/api/auth/session` or `/api/auth/context` for mutating requests, or use a Bearer API token instead.

**Per-tenant LDAP/AD and identity provider abstraction:** `UserDirectoryProviderInterface` (`type`, `supports`, `authenticate`, `lookup`, `resolveSource`) is implemented by `LocalUserDirectoryProvider` and `LdapUserDirectoryProvider`; `UserDirectoryManager` selects the provider by user/tenant and enforces the one-namespace rule. A tenant with a configured directory uses LDAP for every tenant user - people (including tenant administrators) and service accounts alike. Platform principals (`core:platform_administrator` and compatibility `core:master_administrator`) are global accounts above tenants and are always local installation-level accounts, outside every tenant namespace. In a local tenant all accounts are local. When provisioning an LDAP tenant account (including a service/API-only account), Tiny Tickets verifies that the selected DN actually exists in the directory (base-object LDAP lookup) and rejects missing entries. Platform principals with a tenant-administrator grant (or compatibility masters) and tenant administrators with `core:admin.auth` configure the directory connection per tenant (setup wizard step, Setup -> Authentication / Workspace & directory, or API), test it and switch the tenant backend; they look up directory entries and provision them as `authSource: ldap` users with an `externalId` DN; tenant administrators can provision non-admin directory users in their assigned tenants. Bind passwords are encrypted at rest with AES-256-GCM using the application secret; only a sanitized config (`hasBindPassword`) is returned by the API. Only platform administrators (or compatibility masters) grant `core:tenant_administrator`/`core:master_administrator`/`core:platform_administrator`; directory settings/backend switching require a platform principal with a tenant grant, compatibility master, or `core:admin.auth` for the tenant. The built-in LDAP client is a dependency-free BER implementation for simple bind + subtree search (no PHP ldap extension); directory configs are stored in `tenant_directories.json`.

**Service accounts / API-key-only accounts:** users have `accountType: person|service` and an `apiOnly` flag. Selecting `service` forces `apiOnly: true` and clears any password hash; API-key-only/service accounts are rejected by form login, HTTP/Apache Basic, LDAP bind and session establishment (`CredentialVerifier`/`AuthService`), and authenticate only with `Authorization: Bearer tt_...` API tokens. In an LDAP tenant service accounts are still provisioned from a directory entry (external DN) and only switch to token-only access after provisioning; in a local tenant they are local passwordless tenant records. Service accounts are ordinary tenant users derived solely by their flags/roles: if their roles and support-group membership qualify they can be assigned incidents, be routing candidates, own CIs and count as support-group members - only authentication is restricted to API tokens.

**API tokens (application/Bearer auth):** accounts can have hashed API tokens managed under **Users & roles -> API tokens** (plaintext `tt_...` shown once, SHA-256 hash stored). Requests with `Authorization: Bearer tt_...` authenticate without a session/CSRF token, are bound to the owning user's tenant, inherit the user's roles and are restricted by token type: `full` (inherit roles), `mail_gateway` (`core:mail.agent`, requires `core:message_gateway` role), `sale_sail_inbound` (`app:sale_sail:inbound.receive`), `sale_sail_mail_gateway` (`app:sale_sail:mail.agent`), `ci_register` (`app:tiny_tickets:ci.register` only) and `ci_register_update` (`app:tiny_tickets:ci.register` + `app:tiny_tickets:ci.updateAny`). Invalid bearer requests do not fall back to a session. Service accounts are created with `accountType: service` and are forced API-key-only.

**Pluggable provider architecture:** `src/Auth/AuthProviderInterface.php` defines `name()`, `credentialsFingerprint(Request)` and `authenticate(Request): ?UserDTO`; `AuthManager` holds ordered providers registered in `App::makeAuthManager()`. Additional SSO/OIDC providers can be added without touching controllers or the UI.

Basic authentication is disabled when `TINY_TICKETS_AUTH_BASIC=0`. Always serve Basic authentication over HTTPS.

## Containerized deployment reference

An optional core image is provided at `docker/core/Dockerfile` with multi-target `web`, `worker` and `cli` builds, pinned PHP 8.3/Apache base digest, `mod_rewrite`/`mod_headers` + `.htaccess`, PDO SQLite/PostgreSQL, `/var/lib/tiny-tickets` data volume, `TINY_TICKETS_DATA_DIR` and `/api/health` healthcheck; worker/cli targets run as non-root `www-data`. The default PHP/JSON/SQLite installation described above remains dependency-free and Docker-free.

Reference Compose profiles for Tiny Tickets core plus external Skywriter control/site-cell/host-agent/bootstrap/console/usage services live in [`deploy/compose/skywriter/`](../deploy/compose/skywriter/README.md) and are documented in [`skywriter.md`](skywriter.md#4-dockeroci-image-build-and-deployment-plan). The `core` profile runs local/mock mode without external infrastructure or secrets; external services come from the separate Skywriter registry/repository and communicate with core only over HTTP/mTLS/scoped actorless tokens. Validate the deployment contract with `php bin/skywriter-compose-check` (add `--require-docker` in a CI container job); secrets are external/mounted files and never committed to `.env.example`. Skywriter stage 1 (#91–#99) is implemented with local/mock demo fixtures (`php bin/seed-demo` enables the demo Skywriter showcase; external services remain separate and stage 2/M2 is tracked in milestone 14 #100–#119; provider-contract/M2-vocabulary foundation #100, durable plan orchestration #101, site cells/signed snapshots/autonomy/relay #102, control-plane HA/leader-epoch/fencing/failover readiness #103, host maintenance/migration/rebalance/replacement #104, self-healing #105, rolling upgrades #106, backup/replication/DR #107, observability/alerts #108, production security/enrollment/rotation/enablement gates #109, metered billing/showback/contracts #110, host packaging/backup-target adapter contracts and ILO host links #111, CMDB correlation #118, guest image catalog/cloud-init provisioning/image helper #119 and end-to-end mock/demo/docs closure #112 are implemented — stage 2/M2 complete in core/reference scope); core stores only metadata-only Skywriter secret-reference locators (`skywriter_secret_refs.json` / Settings UI); real secrets are injected externally (OpenBao/Vault, Docker/Kubernetes secrets or gitignored `.secrets/` dev files), with rotation/revocation/break-glass and hard production gates #13/#69 documented in [`skywriter.md`](skywriter.md#7-secrets-storage-contract-and-credential-hardening). Production mode requires platform-admin enablement plus passing Skywriter readiness checks (remote HTTP/HTTPS allowlist, mTLS or provider credential metadata, no dev_file refs, active site/host credentials and console signing key, and #13/#69 acknowledgements); local mock/dev_file configs are rejected and systemd/container hardening checks are validated by `php bin/skywriter-compose-check`; thin-package host-agent deployment trade-offs/install outline/threat model and a non-secret env example live in [`deploy/systemd/README.md`](../deploy/systemd/README.md) (#111). For a runnable single-site KVM MVP (one web instance + reference Python control/host-agent on one KVM host, or fake backend for local validation), follow [`skywriter-getting-started.md`](skywriter-getting-started.md); `bin/skywriter-mvp-certs` generates local TLS files, `bin/skywriter-mvp-setup` configures the tenant provider settings, and `bin/skywriter-kvm-demo` automates the preflight-checked same-host demo or remote-core API setup (including API token guidance and a tiny BusyBox lab VM).
