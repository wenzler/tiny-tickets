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

Rotating the installation app secret re-encrypts secrets protected by `Crypto` (tenant storage profiles, LDAP bind passwords, OIDC client secrets, MFA TOTP secrets, webhook signing secrets, Doc Drawer connector credentials and remote provider endpoint credentials), preserves app-credential secret-hash verification through an encrypted credential hash key, and rotates the signing key so all previously issued `ttapp_...` tokens and HMAC-signed links are immediately invalid.

1. Stop the web frontend and all workers (`job-worker`, `mail-agent`, report/SLA crons) and take a fresh filesystem backup of the whole data directory plus cold archive paths (`bin/tenant-backup` is useful for tenant data, but the rotation also touches control-plane encrypted storage profiles and MFA secrets, so keep a full backup).
2. Preview: `php bin/rotate-app-secret --new-secret=<64-hex-chars> --dry-run` (or `--generate --dry-run`). A dry run performs no writes and prints tenant/document/field counts.
3. Run for real with a writable installation: `php bin/rotate-app-secret --new-secret=<64-hex-chars>` or `--generate`. With `--generate`, the new secret is printed once; store it in your secret manager. Never pass secrets on shared shell history where avoidable.
4. Verify encrypted configurations still resolve (tenant storage, LDAP test, OIDC sign-in, webhook test, Doc Drawer connector test, remote provider endpoint) and that old `ttapp_` tokens now return `401`. Service-principal credentials created before rotation keep working only if their client secret is unchanged (hash key preserved); old user password-reset/feedback/privacy links must be reissued.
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
