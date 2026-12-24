# Monitoring ingestion recipe

External monitoring/alert-management tools (Alertmanager, Zabbix, Datadog, PagerDuty/Opsgenie, etc.) feed qualified alerts into Tiny Tickets through the existing incident API. There is intentionally **no** `/api/integrations/alerts` endpoint, alert entity/store, dedupe/grouping engine, mapping-rule store or monitoring admin UI.

The monitoring tool owns:

- signal filtering, grouping, deduplication and enrichment;
- maintenance suppression, on-call paging and escalation;
- the alert-fingerprint -> Tiny Tickets incident id mapping;
- choosing when enough recovery/closure happened to update or resolve an incident.

Tiny Tickets owns normal incident routing/SLA/CI linking/workflow, tenant isolation, audit attribution and permissions.

## Least-privilege role

Configured role: `app:tiny_tickets:monitoring_ingestor` (in `config/itsm/roles.json` / `permissions.json`):

| Permission | Allows |
| --- | --- |
| `app:tiny_tickets:tickets.create` | Create incidents through `POST /api/tickets` |
| `app:tiny_tickets:tickets.update` | Update/resolve incidents it reported (normal workflow rules apply) |
| `app:tiny_tickets:tickets.commentInternal` | Add internal occurrence notes through the comment API |

It has no tenant-wide incident view, no administration, no unrelated module, no user/group/CI management and no cross-tenant access. Created incidents record the service account as `reportedById`, which makes the account the owning reporter for read/update/comment scope. A queue-scoped assignment or support-group membership is optional if the deployment wants the bot to see incidents routed to its queue; it is not required for the alert-to-incident lifecycle above.

## Setup

1. As a tenant administrator (or master), create an API-only service account with the role. In **Administration -> Users & roles**, choose **Service account (API client)** and tenant-wide role **Monitoring Ingestor**. API equivalent:

```bash
BASE=https://tickets.example.test
ADMIN_TOKEN=tt_admin_token_with_core_admin_users

curl -sS -X POST "$BASE/api/users" \
  -H "Authorization: Bearer $ADMIN_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Alertmanager Bridge",
    "email": "alertmanager@example.test",
    "accountType": "service",
    "roles": ["app:tiny_tickets:monitoring_ingestor"],
    "groupIds": [],
    "active": true
  }'
```

2. Issue a token for that account (`POST /api/users/{id}/tokens` with `{"name":"monitoring","type":"full"}`). Store the plaintext once; only its hash is kept. A `full` token is limited by the account's role permissions, so the account can only create/update/comment its own incidents.

## Alert creation

Map a qualified alert to a normal incident with `notifyRequester: false` (avoid sending end-user email for machine alerts), optionally linking matched CMDB CIs through `assetIds`:

```bash
MONITOR_TOKEN=tt_monitoring_service_token

curl -sS -X POST "$BASE/api/tickets" \
  -H "Authorization: Bearer $MONITOR_TOKEN" \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{
    "title": "High CPU on web-01 (95% for 15m)",
    "description": "Alertmanager alert web_cpu_high fingerprint=abc123: CPU above 95% for 15 minutes on web-01.",
    "category": "network",
    "impact": "high",
    "urgency": "high",
    "channel": "portal",
    "requesterName": "Monitoring Bridge",
    "requesterEmail": "alertmanager@example.test",
    "notifyRequester": false,
    "assetIds": ["ci_web01"]
  }'
```

The response `data.id` is the incident id to store keyed by the monitoring tool's alert fingerprint. Normal routing rules, SLA clocks, priority derivation and CI links still run. The service account is recorded as the reporter and timeline actor.

## Repeated firing / recovery

Repeated firing for the same fingerprint updates the mapped incident and appends an internal note instead of creating duplicates:

```bash
INCIDENT_ID=tkt_123

curl -sS -X PATCH "$BASE/api/tickets/$INCIDENT_ID" \
  -H "Authorization: Bearer $MONITOR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"status": "in_progress"}'

curl -sS -X POST "$BASE/api/tickets/$INCIDENT_ID/comments" \
  -H "Authorization: Bearer $MONITOR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"body": "Alert still firing at 10:42 UTC (value 0.96).", "visibility": "internal"}'

curl -sS -X PATCH "$BASE/api/tickets/$INCIDENT_ID" \
  -H "Authorization: Bearer $MONITOR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "status": "resolved",
    "resolutionCode": "fixed",
    "resolutionNotes": "Alert recovered at 10:55 UTC; CPU below 40% for 10 minutes."
  }'
```

Resolution is an explicit `PATCH` chosen by the monitoring integration; Tiny Tickets does not auto-close or auto-resolve incidents. Internal comments require `tickets.commentInternal`; public notes can be added if the deployment wants requester-visible updates. Normal workflow transitions, resolution-code validation, archive immutability and conflict responses apply.

## CI matching and ID mapping

- Use `assetIds` from `GET /api/assets` or an existing CMDB lookup in the monitoring tool. The monitoring ingestor can create incidents with valid tenant CI ids without gaining general asset administration; if the integration also needs to read CI labels, scope a read/asset role appropriately rather than granting tenant admin.
- Sentry/Zabbix/Datadog/Alertmanager stay the source of truth for alert fingerprints and grouping. Tiny Tickets does not store alert fingerprints, alert entities, mapping rules or dedupe windows.
- If the integration loses the mapping, query incidents by the service account's own created incidences/reporter or add your own external id in the ticket description; do not grant tenant-wide read unless required.

## Errors, least privilege and audit

- `401 unauthorized`: missing/invalid bearer token.
- `403 forbidden`, `422 validation_failed` (`details.fields` and `details.fieldErrors`), `404 ticket_not_found` for hidden/unrelated/other-tenant records, `409` for workflow/state conflicts.
- The role intentionally cannot list/manage users, groups, routing rules, admin/settings or unrelated modules, and cannot see incidents it did not create or get assigned to through normal scope.
- Every create, update, comment and resolve is attributed to the service account in the incident timeline and audit history. Use one token per monitoring environment, rotate/revoke it, and test against a non-production tenant first.

For general API-only bot patterns (resolver/dispatcher flows, token lifecycle) see [`docs/api/bot-actors.md`](api/bot-actors.md). Outbound status/acknowledgement callbacks to chat/status-page/monitoring tools are an optional reverse-direction integration using [webhooks](webhooks.md), never a prerequisite for this recipe.
