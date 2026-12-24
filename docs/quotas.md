# Tenant quotas and API rate limits

Tiny Tickets protects JSON/SQLite/PostgreSQL tenant volumes from unbounded growth with per-tenant resource quotas and per-minute request rate limits. Global defaults live in `config/itsm/quotas.json`; tenant-specific overrides live in tenant `tenant_quotas.json` (version 1, `limits` object) and are managed from **Administration -> Overview -> Tenant quotas** or the API.

## Limits

| Key | Default | Enforced on |
| --- | --- | --- |
| `maxUsers` | 500 | tenant user creation (Users page, invite/SCIM provisioning) |
| `maxTickets` | 100000 | incident creation (active + archived ticket files) |
| `maxAttachments` | 5000 | attachment upload / inbound attachment storage (tenant-wide count) |
| `maxAttachmentBytes` | 5368709120 | attachment upload/storage (tenant total bytes + new file) |
| `maxStorageBytes` | 10737418240 | tenant volume directory size (plus attachment bytes) before storing new attachments |
| `apiRequestsPerMinute` | 1200 | authenticated `/api/...` HTTP requests (excluding read-only deployments where counters are skipped) |
| `scimRequestsPerMinute` | 300 | authenticated `/api/scim/...` requests |

`0` disables a limit. Overrides are stored only when they differ from the configured default (setting a value back to the default or leaving it blank clears the override). Negative/non-numeric values return `422 validation_failed` with field errors.

## Errors

- Quota breaches return **`422 quota_exceeded`** with `details.quota`, `details.limit` and `details.usage` (e.g. `maxUsers`, `maxAttachments`, `maxTickets`).
- Rate-limit breaches return **`429 rate_limited`** with `details.category`, `details.limit`, `details.retryAfterSeconds` and a `Retry-After` response header.
- Read-only deployments skip rate-limit counter writes and quota configuration mutations return `403 read_only`.

## API and UI

- `GET /api/tenants/{id}/quotas` (`core:admin.users`/`core:admin.tenant`/master) returns `{limits, defaults, overrides, usage, keys, access}` with current user/ticket/attachment/storage counts.
- `PUT /api/tenants/{id}/quotas` (`core:admin.tenant`/master) accepts `{limits:{maxUsers?,maxTickets?,...}}` and returns the updated config. Tenant administrators are restricted to their own tenant by the `core_quota` policy; non-admin users receive `403`.
- Administration -> Overview renders the effective limits/usage table and opens the data-driven `tenant_quotas` form. Rate-limit counters live in control-plane `tenant_rate_limits.json` (per tenant/category/minute, pruned to the current/previous minute window).
- Tenant export includes `tenantQuotas` overrides; clone/import restores safe overrides and cascade deletion removes `tenant_quotas.json`.
