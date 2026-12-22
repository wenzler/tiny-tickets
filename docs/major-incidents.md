# Major incident command, communications and PIR linkage

Major incidents keep the existing `majorIncident` boolean contract (forced P1 `critical` priority and P1 SLA targets) and add a lightweight command layer on the incident record plus a per-tenant structured update feed.

## Data model

- `TicketDTO` (`tickets.json` / SQLite `tickets`) adds optional fields: `majorIncidentDeclaredAt`, `majorIncidentDeclaredById`, `incidentCommanderId`, `commsLeadId`, `scribeId`, `stakeholderSummary`, `nextUpdateDueAt`, `majorStatus` (`declared`, `monitoring`, `resolving`, `resolved`) and `duplicateOfTicketId` (child/duplicate incident pointer). Existing records and clients remain compatible; declaring through the legacy `majorIncident` create/update path populates declaration metadata, resolving sets `majorStatus: resolved`, and clearing the flag resets command metadata.
- `MajorIncidentUpdateDTO` + `MajorIncidentUpdateRepositoryInterface` + `JsonMajorIncidentUpdateRepository` store structured updates in `major_incident_updates.json` (`version`, `items`). SQLite uses a dedicated `major_incident_updates` table via the shared collection spec.
- Update fields: `id`, `tenantId`, `ticketId`, `title`, `body`, `visibility` (`public`, `stakeholder`, `internal`), `channel` (`portal`, `email`, `phone`, `status_page`, `other`), `nextUpdateDueAt`, `authorId`, `authorName`, `createdAt`.

## Permissions and access

- `app:tiny_tickets:major_incidents.manage` grants declaration, undeclaration, command role assignment, child linking and command-panel management. It is granted to tenant administrators, `incident_manager` and `incident_coordinator`.
- Assigned command roles (commander, communications lead, scribe) can view the incident and post updates when they have `tickets.update`; they cannot change command roles without `major_incidents.manage`.
- Panel data uses the normal incident visibility rules. Requesters (and non-staff viewers) only see customer-safe fields and public/stakeholder updates - never internal updates, command roles, child links or internal linked records.
- Internal updates require `tickets.commentInternal`; internal-only text is stored separately and never included in requester email/outbox messages.

## Workflow and APIs

| Method | Path | Description |
| --- | --- | --- |
| GET | `/api/tickets/{id}/major-incident` | Command panel data: declaration/status/roles/summary/next update, visible updates, linked problems/known errors/changes/change freeze context/CIs/children, available child incidents, PIR link and permissions. |
| POST | `/api/tickets/{id}/major-incident/declare` | Declare major (requires `major_incidents.manage`), optional commander/comms lead/scribe, `majorStatus`, `stakeholderSummary`, `nextUpdateDueAt`. |
| POST | `/api/tickets/{id}/major-incident/undeclare` | Remove declaration and clear command metadata; derived priority recalculates. |
| PATCH | `/api/tickets/{id}/major-incident` | Update command roles, major status, stakeholder summary and next update due. |
| POST | `/api/tickets/{id}/major-incident/updates` | Post a structured `public`, `stakeholder` or `internal` update with channel, optional title and next update due. Returns the updated panel (201). |
| POST | `/api/tickets/{id}/major-incident/children` | Link a same-tenant non-major, non-archived incident as child/duplicate via `{ticketId}`. |
| DELETE | `/api/tickets/{id}/major-incident/children/{childId}` | Unlink a child/duplicate incident. |

- Command roles must be active users from the same tenant. Child incidents must belong to the same tenant, cannot be the incident itself, cannot be another major incident and cannot already be linked to another major incident.
- Posting a `public` or `stakeholder` update queues a requester email through the outbox (`major_incident_update`) respecting the requester's email preference; internal updates never queue customer mail. Timeline events are internal audit records with no internal body leakage.
- Linked problems/known errors come from problem `incidentIds`; related changes and active freeze windows are derived from shared affected CIs using the change calendar; CIs come from the incident's `assetIds`; PIR linkage uses the existing PIR-by-ticket lookup (auto-draft on resolution remains unchanged).

## UI and forms

- Incident detail (`#/tickets/:id`) embeds the **Major incident command** panel: declare button for managers, command role summary, stakeholder summary, major status, next-update due with overdue indicator, update feed and composer, related problem/change/freeze/CI/child links and PIR link.
- Forms live in `config/forms/major_incident_command.json` (roles, status, summary, next update due) and `config/forms/major_incident_update.json` (headline, channel, visibility, next update due, body), rendered through FormRegistry/FormRenderer.
- Dashboard (`#/dashboard`) includes an **Open major incidents** list/card sourced from `GET /api/tickets/dashboard` (`majorIncidents`), showing status, command status, commander and next update due.

## Transfer, deletion and demo verification

- Full tenant exports include `majorIncidentUpdates`; import/clone remap ticket ids, author ids and command-role/declarer user ids, and remap child duplicate links after all tickets exist. Tenant deletion purges `major_incident_updates.json`; offline JSON layout migration includes the file.
- The demo seeder adds command roles, a stakeholder summary, next-update deadline and public, stakeholder and internal updates to an existing open seeded major incident so the command panel can be verified with demo credentials.
- Tests: PHP covers declaration/roles/validation/permissions, visibility, outbox privacy, linked problem/known error/change/freeze/CI/child/PIR data, cross-tenant isolation, dashboard list, declare/undeclare priority reset, transfer/clone remapping, deletion and demo fixtures. DOM (`tests/dom/major-incident.test.mjs`) covers declaring with roles, posting a stakeholder update, rendered linked records/PIR and the dashboard major incident list.
