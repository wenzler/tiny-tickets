# Outbound webhooks and the scoped domain event stream

Tiny Tickets provides a tenant-scoped outbound event stream for external automation, bots, chat/status-page tools, reporting systems and provider integrations. It is implemented as core platform infrastructure (module `integrations`) so it works even when optional apps are disabled.

## Event envelope

Every persisted domain event uses the stable envelope schema `tiny-tickets.event.v1`:

```json
{
  "schema": "tiny-tickets.event.v1",
  "id": "evt_...",
  "tenantId": "ten_...",
  "appId": "tiny_tickets",
  "type": "ticket.created",
  "version": 1,
  "privacy": "internal",
  "occurredAt": "2026-12-24T10:00:00.000Z",
  "actor": { "id": "usr_...", "name": "Alex Morgan", "type": "user" },
  "entity": { "type": "ticket", "id": "tkt_...", "reference": "INC-000123" },
  "payload": { "ticketId": "tkt_...", "reference": "INC-000123", "status": "new", "priority": "medium", "groupId": "grp_..." },
  "correlationId": null,
  "idempotencyKey": "ticket.created:tkt_...",
  "createdAt": "2026-12-24T10:00:00.000Z"
}
```

- Event types are configured in `config/itsm/webhooks.json` (`webhooks.events`) and selected in subscriptions.
- Payloads are JSON-safe snapshots sanitized by the same secret-redaction pass as durable jobs. They never include passwords, API tokens, webhook secrets, attachment bytes, comment bodies or internal notes. Attachment events include metadata only; comment events include the comment id and visibility only; feedback events include score/resolved but not the free-text comment.
- System-originated events use `actor.type: "system"` with a null actor id. Public feedback submission uses `actor.type: "system"`, `actor.name: "Requester"`.
- `privacy` is `internal` by default. Event payloads are intended for tenant-authorised integration consumers, not anonymous publication.

## Durable delivery and worker

1. A domain service emits an event through `AppEventService` at a service boundary. Existing app events and webhook events share one emission path; the webhook observer records the canonical envelope and queues one durable job per active matching subscription.
2. HTTP requests never call remote webhook endpoints. If no worker is running, mutations still succeed and events/deliveries remain persisted for later delivery.
3. `bin/job-worker --once` (or the long-running worker) claims `webhook.deliver` jobs with atomic leases, performs one signed POST attempt, and applies the shared exponential backoff/dead-letter rules. Failed deliveries are retried by the job worker up to 5 attempts; a final failure marks both the job and delivery record `dead_letter`.
4. Delivery records store status (`queued`, `retrying`, `delivered`, `dead_letter`), attempts, last HTTP status, last sanitized error, timestamps and a generation counter for retries. Response bodies are not stored and response size is bounded (`webhooks.maxResponseBytes`, default 64 KiB).

Signing:

- `X-TinyTickets-Timestamp: <unix seconds>`
- `X-TinyTickets-Signature: t=<unix seconds>,v1=<hex HMAC-SHA256>`
- HMAC input is `timestamp + "." + rawBody` using the subscription signing secret.
- Receivers should reject timestamps outside the documented replay window (default 300 seconds from `webhooks.replayWindowSeconds`) and compute the signature over the exact raw request body.
- Additional headers: `X-TinyTickets-Event`, `X-TinyTickets-Event-Id`, `X-TinyTickets-Delivery`, `Content-Type: application/json`, `User-Agent: TinyTickets-Webhook/1.0`.

Test ping creates a `webhook.test` event + delivery for a single subscription and queues it on the same worker; it is never fanned out to other subscriptions.

## Subscription API and permissions

All subscription, delivery and event endpoints are tenant-scoped:

| Method/path | Purpose |
| --- | --- |
| `GET /api/webhooks` | Administration overview: subscriptions, event catalog, recent deliveries, protocol settings |
| `GET /api/webhooks/subscriptions` | List subscriptions (secrets masked; never returns plaintext or ciphertext) |
| `POST /api/webhooks/subscriptions` | Create subscription (`name`, `url`, `secret` 16+ chars, `eventTypes`, optional `active`, `description`, `headers`) |
| `GET /api/webhooks/subscriptions/{id}` | Inspect one subscription |
| `PATCH /api/webhooks/subscriptions/{id}` | Update; omit or blank `secret` to keep the current secret |
| `DELETE /api/webhooks/subscriptions/{id}` | Delete subscription; delivery/event history remains |
| `POST /api/webhooks/subscriptions/{id}/test` | Queue a test ping delivery |
| `GET /api/webhooks/deliveries` | Delivery log (`subscriptionId`, `eventId`, `status`, `limit`, `offset`) |
| `POST /api/webhooks/deliveries/{id}/retry` | Retry a failed/dead-letter delivery |
| `GET /api/webhooks/events` | Read persisted tenant events (`type`, `since`, `until`, `limit`, `offset`) |
| `POST /api/webhooks/events/{eventId}/replay` | Queue a new delivery for all matching active subscriptions or a chosen `subscriptionId` |

Permissions:

- `core:admin.integrations` (held by tenant administrators) manages subscriptions/deliveries; master administrators retain wildcard access.
- `core:events.read` is held by `core:integration_client`, an API-only integration principal intended for scoped event stream tokens. Create a service account with `core:integration_client` and issue a token with type `integration`; it can read `/api/webhooks/events` but cannot manage subscriptions or access administration.
- Browser mutations require the normal session CSRF token; API tokens use `Authorization: Bearer ...`. Plaintext webhook secrets are write-only. They are AES-256-GCM encrypted at rest via the installation app secret, never shown after create/update and never included in logs.

Administration -> **Integrations & webhooks** (`#/admin/integrations`) provides subscription creation/editing, event selection, test pings, delivery log inspection and retry buttons.

## SSRF and URL safety

Webhook URLs are validated on save and again before every delivery attempt:

- only absolute `http`/`https` URLs, no embedded userinfo;
- localhost, `.localhost`, `.local`, `.internal`, `.home.arpa`, cloud metadata hostnames/IPs, loopback, private, link-local, multicast, documentation/reserved ranges and IPv6 equivalents are blocked by default;
- DNS answers are resolved and checked when the hostname resolves; redirects are disabled by the transport (`StreamHttpTransport` follow_location=0) and response size is capped;
- `TINY_TICKETS_WEBHOOK_ALLOW_PRIVATE_HOSTS=1` (config `webhook_allow_private_hosts`) is an explicit installation override for isolated test networks only. Do not enable it in production.
- Optional custom headers are limited to at most 10 `X-*` headers with single-line values of at most 200 characters; never use them for the signing secret (use the subscription secret field).

## Data files, tenant lifecycle and configuration

Tenant files: `webhook_subscriptions.json`, `webhook_events.json`, `webhook_deliveries.json`. Delivery jobs are tenant-scoped durable jobs (`webhook.deliver`) and are purged with the tenant.

- **Export/clone/import:** tenant bundles include safe subscription configuration (`webhookSubscriptions`) without signing secrets, delivery logs or event payloads. Imported/cloned subscriptions start inactive with no secret and produce a warning; an administrator must enter a new signing secret to enable them. Operational event/delivery history is not exported.
- **Cascade deletion:** subscription, event and delivery files and tenant webhook jobs are removed with the tenant.
- **Config:** `config/itsm/webhooks.json` defines event catalog, timeout, response size, replay window, subscription/event/delivery caps. `bin/job-worker` help lists `webhook.deliver` among core handlers.
- **Outbound vs inbound:** outbound webhooks are independent of inbound monitoring ingestion ([monitoring-ingestion.md](monitoring-ingestion.md)). Monitoring tools push incidents through the existing API and never require webhooks to be configured.
