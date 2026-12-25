# API-only bot and service actors

Tiny Tickets treats AI/automation bots as ordinary **API-only tenant users** (resolver bots, service desk dispatchers, coordinators) acting through the normal `/api` routes with bearer tokens, roles, scoped assignments, support groups and audit attribution. There is no sidecar AI service, model-provider configuration, suggestion feed, autonomous privileged bypass or hidden bot-only API.

This guide complements the versioned OpenAPI 3.1 contract at [`docs/api/openapi.json`](openapi.json) and the presentation rules in [`docs/api-contract.md`](../api-contract.md). It implements the API-contract part of [#9](https://github.com/wenzler/tiny-tickets/issues/9) and the core object authorization milestone (#43/#46/#54/#55).

## 1. Create the bot account and least-privilege scope

Bots are created by a master or tenant administrator through **Administration -> Users & roles** or the normal user API. A service account (`accountType: "service"`) is forced to API-only (`apiOnly: true`), has no interactive password and cannot use form login or HTTP Basic.

```bash
BASE=https://tickets.example.test
ADMIN_TOKEN=tt_admin_token_issued_to_an_authorized_human_or_service

# Resolver bot: incident coordination in one support queue only.
curl -sS -X POST "$BASE/api/users" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "name": "Incident Resolver Bot",
    "email": "bot.resolver@example.test",
    "accountType": "service",
    "roles": ["app:tiny_tickets:incident_coordinator"],
    "assignments": [
      {"role": "app:tiny_tickets:incident_coordinator", "scopeType": "queue", "scopeId": "grp_service_desk"}
    ],
    "groupIds": ["grp_service_desk"],
    "active": true
  }'
```

A service-desk dispatcher bot that routes unassigned incidents typically uses `app:tiny_tickets:incident_manager` (`tickets.viewAll`, `tickets.assign`, `tickets.update`, `tickets.commentInternal`) or a custom narrow role granted only the required capabilities. A queue-scoped `app:tiny_tickets:incident_coordinator` bot can work incidents already routed to its support queue. Keep bots out of `core:master_administrator`, `core:tenant_administrator` and unrelated app roles. Scoped assignments (`queue`, `ci`, `project`, `drawer`) narrow a tenant role; group membership (`groupIds`) also determines which support queues the bot belongs to.

## 2. Issue a bearer token (shown once)

```bash
curl -sS -X POST "$BASE/api/users/usr_bot_resolver/tokens" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"name": "incident-resolver-bot", "type": "full"}'
```

Response:

```json
{
  "data": {
    "token": "tt_...",
    "apiToken": {
      "id": "tok_...",
      "name": "incident-resolver-bot",
      "type": "full",
      "abilities": null,
      "createdAt": "2026-01-01T09:00:00.000Z",
      "lastUsedAt": null
    }
  }
}
```

Store the plaintext token securely; only its SHA-256 hash is stored. A `full` token is still limited to the bot account roles, scopes and tenant. Integration clients can use `core:integration_client` with token type `integration` (`core:events.read`) to read tenant domain events at `GET /api/webhooks/events`; see [`webhooks.md`](../webhooks.md). Revoke a token with `DELETE /api/users/{id}/tokens/{tokenId}`. Token list responses never return the plaintext or token hash. Bearer requests do not need a CSRF token; interactive cookie mutations do.

## 3. Search and inspect incidents

```bash
BOT_TOKEN=tt_resolver_bot_token

curl -sS -G "$BASE/api/tickets" \
  -H "Authorization: Bearer $BOT_TOKEN" \
  -H "Accept: application/json" \
  --data-urlencode "search=terminal" \
  --data-urlencode "status=new" \
  --data-urlencode "limit=25" \
  --data-urlencode "offset=0" \
  --data-urlencode "sort=createdAt" \
  --data-urlencode "order=asc"

curl -sS "$BASE/api/tickets/tkt_123" \
  -H "Authorization: Bearer $BOT_TOKEN" \
  -H "Accept: application/json"
```

List and detail responses include standard `access` maps; hidden tickets in other queues/tenants are never returned, and a detail request outside the actor's visibility returns `404 ticket_not_found`. Exact reference/id searches (`search=INC-...` or `search=tkt_...`) resolve active and archived incidents within scope; default term search covers the recent 90-day active window, while historical/archive term search requires both `from` and `to` dates (and `archived=include|only` for archive). Unbounded historical/archive searches return `422 validation_failed`.

## 4. Assign/route and update status

Service desk dispatcher assigns the ticket to a queue and an eligible active target user:

```bash
curl -sS -X PATCH "$BASE/api/tickets/tkt_123" \
  -H "Authorization: Bearer $DISPATCHER_BOT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"groupId": "grp_service_desk", "assigneeId": "usr_agent_1"}'
```

Resolver moves it into progress, comments and resolves it:

```bash
curl -sS -X PATCH "$BASE/api/tickets/tkt_123" \
  -H "Authorization: Bearer $BOT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"status": "in_progress"}'

curl -sS -X POST "$BASE/api/tickets/tkt_123/comments" \
  -H "Authorization: Bearer $BOT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"body": "Gateway connection restored; monitoring for 15 minutes.", "visibility": "internal"}'

curl -sS -X PATCH "$BASE/api/tickets/tkt_123" \
  -H "Authorization: Bearer $BOT_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"status": "resolved", "resolutionCode": "fixed", "resolutionNotes": "Reconnected payment gateway gateway and verified transactions."}'
```

Assignment targets must be active users who can work on incidents (role/queue eligibility). Assignment/routing changes require the `assign`/`update` capability and record an `assigned` timeline event with the acting bot's `actorId` and `actorName`. Status transitions remain subject to workflow rules, SLA/reopen rules and resolution codes; internal comments require `app:tiny_tickets:tickets.commentInternal` and are never returned to requesters.

## 5. Errors, denials and audit attribution

Errors use the standard envelope:

```json
{
  "error": {
    "code": "forbidden",
    "message": "You do not have permission to perform this action.",
    "details": []
  }
}
```

- `401 unauthorized` / `invalid_basic_credentials`: missing/invalid bearer token or interactive proof.
- `403 forbidden`: actor lacks the role capability, scope/ownership or policy constraint (for example a requester bot trying to update an incident).
- `403 app_grant_missing` / `app_token_scope_missing` / `app_token_audience` / `token_ability_denied` style denials: delegated app token or tenant grant does not cover the provider scope (delegated app tokens must stay within both tenant grants and the token's scope subset).
- `403 plugin_disabled`: the owning app is disabled for the tenant.
- `404 ticket_not_found` / other `*_not_found`: missing record or cross-tenant/out-of-scope record (tenant isolation).
- `409`: workflow conflict, immutable/archived record, freeze/collision or four-eyes restriction.
- `422 validation_failed`: `error.details.fields` and/or `error.details.fieldErrors` describe field validation errors.
- `429 rate_limited`: throttled login/intake attempt.

Every mutating bot action is attributed to the bot account in timeline events, comments, change/audit logs and notifications; tokens and secrets are never logged or returned in read responses. Validate on a non-production tenant, enable the minimum modules/queues, issue a dedicated token per bot, rotate/revoke on change and monitor `GET /api/notifications` / audit views as appropriate.

## 6. Monitoring ingestors and integration clients

A monitoring/alert-management tool can use the dedicated least-privilege `app:tiny_tickets:monitoring_ingestor` service role and the recipe in [`monitoring-ingestion.md`](../monitoring-ingestion.md). An event-stream consumer can use `core:integration_client` service accounts with a token type of `integration`. Both remain ordinary tenant-bound API-only users with normal audit attribution and tenant isolation.

## 6b. Actorless provider credentials and remote endpoints

For scheduled/provider operations that have no user requester/assignee, tenant administrators may create an **actorless** app credential (`POST /api/platform/apps/{id}/credentials` with `{"actorless":true,"providerApp":"...","name":"...","scopes":[...]}` or the checkbox in Administration -> Apps & plugins). No tenant user row is created. The credential exchanges at the same `POST /api/platform/app-tokens/client-credentials` endpoint for a short-lived `ttapp_...` token with `actorType=app`, no `sub`, `credId`/`credVersion`, tenant, caller/provider audience and scopes. Actorless calls are denied by default: the provider operation metadata must mark the operation actorless (the readable manifest `actorlessOperations` list remains supported as a compatibility fallback), the tenant grant and token scope must cover it, and the app/provider must stay enabled. User-owned operations (requests, incidents, approvals, feedback and writes) reject actorless tokens with `403 actorless_forbidden`; existing user-bound service-principal credentials keep working unchanged. Audit entries record `actorType=app`, `credentialId`, app and provider without a user row.

Remote provider base URLs, host allowlists, TLS/SSRF settings, timeout/response/retry bounds and write-only credentials are configured per tenant with `POST/PATCH/DELETE /api/platform/apps/{id}/provider-endpoints`; platform overview exposes sanitized endpoint summaries only. `ProviderHttpPolicy` blocks loopback/private/link-local/cloud-metadata destinations unless `allowPrivateHosts` is explicitly enabled, rejects redirects and non-allowlisted hosts, bounds response bytes/timeouts and retries only idempotent operations with correlation/idempotency headers.

## 7. Out of scope

Autonomous privileged bypass, sidecar assistant processes, model/provider calls, prompt/suggestion storage and accept-dismiss suggestion workflows are explicitly out of scope. Bots use the same documented routes, permissions, scopes, tenant boundaries and audit trail as human API clients.

## Generic provider operation API

Runtime providers declare provider operations once through `operations()` returning `AppProviderOperation` descriptors. They are exposed locally through `AppProviderRegistry`/`LocalAppApiClient` and over HTTP at `GET|POST|PUT|PATCH|DELETE /api/apps/{provider}/{operation}` (with operation metadata defining the required HTTP method) using delegated `ttapp_...` tokens. The dispatcher enforces token audience, calling/provider app enablement, tenant grants, token scope subset, actorless operation metadata and actor permissions, propagates `X-Correlation-Id`/`X-Idempotency-Key`, and returns the standard `{data}`/`error` envelopes with `provider_*` error codes. Existing `/api/tiny-tickets/v1/portal/...` routes are aliases to the same Tiny Tickets operations with identical payloads, statuses and error codes. Remote adapters share `RemoteProviderClient` for token-provider calls, hardened HTTP policy, envelope decoding and provider error mapping.
