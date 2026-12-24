# Authorization hardening: field-level permissions, delegated administration and HTTP/session controls

Issue #81 completes the Milestone 4 enterprise security work with three additive layers on top of the existing object policy registry (`AuthorizationService` / `CorePolicies`), scoped role assignments and tenant model:

1. data-driven field permissions and response redaction;
2. bounded delegated tenant administration (`core:delegated_admin` + `admin_area` scopes);
3. defensive HTTP security headers, opt-in HSTS and configurable session cookie flags.

Existing roles, permissions and tenant-isolation boundaries are preserved. All new checks are additive; master administrators retain break-glass behavior and tenant administrators keep their existing capabilities.

## Field-level permissions

Field facets live in [`config/itsm/fields.json`](../config/itsm/fields.json) under `fieldAccess.facets`. Each facet defines a `label`, target `fields`, additive `readPermissions` / `writePermissions`, and an optional `selfReadAllowed` exception. `FieldAccessService` evaluates them using the actor's role permissions, token abilities and the active tenant context.

Built-in facets:

| Facet | Protected fields | Read permissions | Write permissions | Self read |
| --- | --- | --- | --- | --- |
| `requesterContact` | `requesterEmail`, `requesterPhone`, `requesterLocation`, `requesterJobTitle` | ticket `viewAll`, `update`, `createOnBehalf`, request `viewAll`, `manage`, `createOnBehalf`, admin users/tenant | ticket `update`, `createOnBehalf`, request `manage`, `createOnBehalf`, admin users/tenant | yes (ticket/request requester sees their own contact) |
| `internalNotes` | `comments.internal`, `events.internal`, `internalNotes` | `tickets.commentInternal`, `tickets.viewAll`, `tickets.update` | `tickets.commentInternal`, `tickets.update` | no |
| `contractTerms` | `serviceHours`, `availabilityTarget`, `incidentResponseMinutes`, `incidentResolutionMinutes`, `notes` | contracts `view`, customers `view`, admin tenant | contracts `manage`, data `manage`/`approve`, admin tenant | no |
| `commercial` | `estimatedCost`, `currency`, `pricing`, `billingModel`, `quantity` | service requests `viewAll`/`manage`, customers `view`, Sale Sail reports `view`, admin tenant | service requests `manage`, service catalogue `manage`, admin tenant | yes |
| `auditMetadata` | `apiTokens`, `lastLoginAt`, `directoryGroupsSyncedAt`, `directoryGroupsSyncError` | admin users/tenant, delegated audit area | admin users/tenant | yes (own account) |

Projection behavior:

- **Incident responses** (`TicketService::show`/`list`): requester contact fields are removed when the facet is denied; internal comments/timeline events are filtered to public rows without `internalNotes` read; every response includes an explicit `fieldAccess` object with `{facet: {read, write}}` booleans and a `redactedFields` list naming omitted fields.
- **Service-request responses** (`ServiceRequestService::transform`): requester contact and commercial fields are redacted independently, with the same `fieldAccess` / `redactedFields` contract and the owner/requester self exception.
- **Customer contracts** (`CustomerService`): contract API responses include `fieldAccess`; contract terms are redacted without read access and creating/updating contract terms requires `contractTerms` write access (provider transfer/import paths remain governed by their dedicated provider permission).
- **User administration** (`UserController`): every user row/detail gets `fieldAccess`; token metadata, last-login and directory sync diagnostics are redacted for actors without `auditMetadata` read unless viewing their own account.
- **Metadata** (`GET /api/auth/context`): `meta.fieldPermissions` exposes facet definitions, field lists, permission names, server-evaluated read/write booleans and `selfReadAllowed`; `meta.delegatedAdminAreas` exposes bounded administration area choices for forms.

The API uses omissions plus explicit `redactedFields` rather than masking values with placeholder strings, so clients cannot accidentally display or resubmit hidden data. Services use owner/scope policies to decide object visibility first, then apply field facets to the visible projection.

## Delegated administration

`core:delegated_admin` is an API/UI human role with four bounded capabilities:

- `core:delegated.users`
- `core:delegated.groups`
- `core:delegated.mail`
- `core:delegated.audit`

Areas are defined in [`config/itsm/delegated-admins.json`](../config/itsm/delegated-admins.json). A delegated administrator holds one or more role assignments with `scopeType: "admin_area"` and `scopeId` equal to an area id (`users`, `groups`, `mail`, `audit`). Validation rejects `core:delegated_admin` assignments without `admin_area` scope and rejects any other role using `admin_area`. The Users page role-assignment editor resolves scope options from `meta.delegatedAdminAreas`.

Area enforcement (`CorePolicies::hasDelegatedArea` plus existing service/policy checks):

| Area | Effective scope | Main APIs / UI |
| --- | --- | --- |
| `users` | `core_user`/`core_role_assignment` user management, invites and ordinary user API-token management; user listing/detail with audit metadata redaction | `UserService`, `AuthSecurityService::inviteUser`, `/api/users`, `/admin/users` |
| `groups` | `core_group` read/manage for support groups/teams | `GroupService`, `/api/groups`, `/data/groups` |
| `mail` | `core_mail_account` management, mail agents/queues, notification bindings read/manage | `MailQueueService`, `NotificationSettingsService`, `/api/mail-accounts`, `/api/mail-agents`, `/api/notifications/settings`, `/admin/mail`, `/admin/notification-settings` |
| `audit` | `core_security_audit` read: authentication audit events and attachment audit log | `AuthSecurityService::listEvents`, `AttachmentAuditService::list`, `/api/auth/events`, `/api/attachments/audit`, `/admin/auth` |

Safeguards:

- Delegated administrators can manage ordinary (non-privileged) users only when assigned `users`; they cannot create/edit/deactivate tenant administrators, master/platform administrators or other delegated administrators, and cannot create/list/revoke tokens for those administrative accounts unless they are also a master/tenant administrator.
- Only master or tenant administrators (`core:admin.users` tenant capability) can grant `core:delegated_admin`, change its `admin_area` scopes, or assign privileged roles. A delegated users administrator attempting to delegate another administrator receives `403 forbidden`.
- Self role changes remain forbidden by existing user safeguards.
- Area checks are layered on existing policy decisions: a tenant administrator retains full behavior, a master administrator retains break-glass behavior, and an actor with multiple delegated areas can use the union of those areas. A delegated role assigned only `groups` is denied user/mail/audit APIs and sees only permitted Administration entries in metadata/navigation.
- `PlatformService::sharedAdminFor()` filters delegated entries by actual area assignment; the setup shell and app module route guards accept only the matching delegated capabilities. `/admin/auth` is limited to admin roles plus delegated `audit`, and `/admin/apps` remains tenant/platform administrator-only.
- Successful mutating HTTP requests by a delegated administrator are recorded in the auth audit as `delegated_admin_action` with method, path, status, actor, tenant and IP. Secret/token fields are scrubbed by the existing audit scrubber.
- Delegated administration uses existing users, role-assignment export/import/clone and cascade deletion paths; no new runtime data file needs migration.

## HTTP and session hardening

Every API response finalized by `App::finalize()` now carries:

- `X-Content-Type-Options: nosniff`
- `X-Frame-Options: DENY`
- `Referrer-Policy: no-referrer`
- `Permissions-Policy: camera=(), microphone=(), geolocation=()`
- `Cross-Origin-Opener-Policy: same-origin`
- `Cache-Control: no-store`
- a CSP-compatible `Content-Security-Policy` (`default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'`) when a route has not set one.
- optional `Strict-Transport-Security: max-age=<seconds>; includeSubDomains` when enabled.

The HTML shell (`public/index.php`) sends the same baseline headers/CSP and the same opt-in HSTS header. The CSP remains compatible with bundled local assets and the existing `tt-*` inline style usage; no third-party origins are allowed.

Configuration (`config/config.php`, env overrides):

| Variable | Default | Purpose |
| --- | --- | --- |
| `TINY_TICKETS_SECURITY_HSTS` | `false` (or `TINY_TICKETS_HSTS`, both accepted) | Enable HSTS only after every route is HTTPS-terminated. |
| `TINY_TICKETS_HSTS_MAX_AGE` | `31536000` | HSTS max-age in seconds. |
| `TINY_TICKETS_SESSION_NAME` | `tiny_tickets_sid` | Session cookie name. |
| `TINY_TICKETS_SESSION_SAMESITE` | `Lax` | `Lax`, `Strict` or `None`; `None` forces `Secure`. Invalid values fall back to `Lax`. |
| `TINY_TICKETS_SESSION_SECURE` | auto | Empty uses detected HTTPS (`X-Forwarded-Proto` aware); `1`/`0` force Secure on/off for explicit proxy setups. |

The session cookie remains `HttpOnly` regardless of configuration. Session ID/CSRF regeneration, idle/absolute timeouts, revocation and auth audit from #78 continue unchanged. See the HSTS/HTTPS termination guidance in [`docs/install.md`](install.md) and the authentication details in [`docs/auth-hardening.md`](auth-hardening.md).

## Tests

- PHP (`tests/run.php`): field access maps and redaction for incidents, service requests, contracts and user audit metadata; metadata `fieldPermissions`/`delegatedAdminAreas`; invalid `admin_area` scope validation; isolated area enforcement for users/groups/mail/audit; administrative-target and role-grant guardrails; HTTP security headers, CSP directives, opt-in HSTS and session cookie options including `SameSite=None` forcing `Secure`; delegated action audit event.
- DOM (`tests/dom/authorization-hardening.test.mjs`): `FormRenderer` role-assignment `admin_area` options/selected values and submitted assignments; Administration navigation shows only granted delegated areas for users, audit and mail delegates.
