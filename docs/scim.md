# SCIM 2.0 provisioning and deprovisioning

Tiny Tickets exposes a tenant-scoped **SCIM 2.0** API for external identity providers (Azure AD / Entra ID, Okta, etc.). Core stores canonical tenant users and support groups; SCIM translates directory create/update/deactivate/delete calls into those records. No background sync daemon or network client runs inside core.

## Authentication and tenant scope

SCIM uses a dedicated API-only service account with role `core:scim_provisioner` and API token type `scim`. The token carries the single ability `core:scim.provision`, resolves to the service account's tenant and cannot access administration, mail, tickets or other tenants. Interactive sessions and ordinary `full` tokens without `core:scim.provision` are rejected (`403`). Create the account/token from **Users & roles** or via the API:

```sh
curl -X POST "$BASE/api/users" -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Content-Type: application/json' \
  -d '{"name":"SCIM Bridge","email":"scim@example.test","accountType":"service","roles":["core:scim_provisioner"],"groupIds":[],"active":true}'
curl -X POST "$BASE/api/users/$USER_ID/tokens" -H "Authorization: Bearer $ADMIN_TOKEN" -H 'Content-Type: application/json' \
  -d '{"name":"IdP SCIM","type":"scim"}'
```

The returned plaintext token is shown once and is never included in tenant exports. Configuration defaults live in `config/itsm/scim.json` (`enabled`, `defaultRole`, page sizes, `tokenType: "scim"`).

## Endpoints

| Method | Endpoint | Behavior |
| --- | --- | --- |
| GET | `/api/scim/v2/Users` | List tenant users (`filter`, `startIndex`, `count`); returns a SCIM ListResponse envelope. |
| POST | `/api/scim/v2/Users` | Create a user (`userName` email, `displayName`/`name`, `externalId`, `active`); HTTP 201. Repeating an existing `externalId` updates and returns the same user (HTTP 200) for idempotency. |
| GET/PUT/PATCH/DELETE | `/api/scim/v2/Users/{id}` | Read, replace, PATCH attributes or deprovision. PATCH supports `active`, `displayName`, `name.*`, `userName`/`emails`, `externalId`; `DELETE` deactivates the user (HTTP 204) and preserves historical references. |
| GET | `/api/scim/v2/Groups` | List active tenant support groups (`filter`, `startIndex`, `count`). |
| POST | `/api/scim/v2/Groups` | Create a group from `displayName`, optional `externalId` and `members` (`[{value: userId}]`). Repeated `externalId` is idempotent and reconciles membership. |
| GET/PUT/PATCH/DELETE | `/api/scim/v2/Groups/{id}` | Read/replace/PATCH group name/externalId/members (`add`/`remove`/`replace`); DELETE deactivates the group, clears memberships and returns 204. |

Responses use `Content-Type: application/scim+json; charset=utf-8`, SCIM 2.0 User/Group/ListResponse/Error envelopes and standard status codes. Supported simple filters are `attribute eq "value"` on user `id`, `userName`, `externalId`, `displayName` and group `id`, `displayName`, `externalId`; richer filter grammar is out of scope and returns `400 scim_invalid_filter`.

New SCIM users receive the configured non-privileged `defaultRole` (`app:tiny_tickets:service_requester` by default), a random unusable local password hash and no API tokens. Accounts are deactivated rather than deleted so incident/audit history remains intact; deactivation immediately revokes all active sessions. SCIM group membership updates the canonical `groupIds` on users, so routing, queue scope and metadata use the same memberships. Unknown/out-of-tenant resources return 404; uniqueness conflicts return 409.

Typical Azure AD/Entra ID or Okta setup: set the SCIM base URL to `https://<host>/api/scim/v2`, authentication to Bearer token with the provisioner token, enable user/group provisioning and map `userName` to email, `externalId` to the immutable IdP object id and group `members[].value` to Tiny Tickets user ids returned by the SCIM endpoint. Core enforces per-tenant SCIM request rate limits (`scimRequestsPerMinute` in [`quotas.md`](quotas.md)); HTTP 429 includes `Retry-After`. Every SCIM mutation is recorded in the auth audit trail (`scim_user_*`/`scim_group_*`).

Tenant deletion purges tenant users and associated sessions; SCIM tokens are excluded from tenant bundles like all other API tokens. See [`roles-and-directory.md`](roles-and-directory.md) for role/LDAP/OIDC behavior.
