# Problem management - architecture plan for the next release

> Status: **design only**. Problem management is not implemented in 1.2.0. This document describes how it will plug into the existing Tiny Tickets architecture with minimal disruption.

## 1. Goal and ITIL scope

Problem management finds and removes the **root causes** of incidents and prevents recurrence. The next release should add a lightweight ITIL problem record that:

- can be raised manually by a problem role, or promoted from one or more incidents;
- groups related incidents (`incidentIds`) and affected configuration items (`assetIds`, reusing My CIs and change ownership rules);
- records symptoms, root-cause investigation notes, a **workaround**, and the final root cause;
- can be linked to changes (`changeIds`) that implement the permanent fix;
- can be declared a **known error** with a published workaround while a permanent fix is pending (visible to service desk agents and, optionally, CI owners in basic form);
- follows an auditable lifecycle: `identified -> investigating -> known_error -> resolved -> closed` (plus `cancelled`);
- supports ownership (`ownerId`, `supportGroupId`), priority/criticality and review dates in the same style as assets and changes.

Out of scope for the first iteration: full ITIL problem analytics, business-hours calculations, external ITSM tool sync, and automatic root-cause suggestions.

## 2. Roles, permissions and capabilities

Add one or both roles in `config/itsm/*.json` (users can combine them with existing roles via multi-role support):

| Role | Suggested permissions | Purpose |
| --- | --- | --- |
| `problem_manager` | `problems.viewAll`, `problems.manage`, `problems.close` | Owns the problem process, can close problems and declare known errors. |
| `problem_agent` | `problems.viewAll`, `problems.manage` | Investigates problems, links incidents/changes, drafts workarounds. |

Reuse existing capabilities for the integration points:

- `tickets.viewAll` / agent scope continues to govern incident visibility; a problem's incident links are resolved with the viewer's incident scope (same pattern as asset `linkedIncidents`).
- `changes.viewAll` continues to govern full change detail; a problem can show **basic** linked-change summaries to users who only have `problems.viewAll`, and full change links only when `changes.viewAll` is present.
- CI owners without `problems.viewAll` get a **basic** projection of known errors affecting CIs they own (title, reference, status, workaround summary, affected owned CIs only), mirroring `ChangeTransformer::toBasic()`.

## 3. Domain model (DTO and storage)

`ProblemDTO` in `src/Dto/ProblemDTO.php`, one JSON document per problem in `data/problems.json`:

| Field group | Fields |
| --- | --- |
| Identity | `id` (`prb_...`), `tenantId`, `reference` (`PRB-000001`, new `nextProblemNumber()`), `title`, `description` |
| Classification | `category`, `criticality` (reuse asset criticalities), `impact` (reuse change impacts), `priority` (optional derived or manual) |
| Lifecycle | `status` (`identified`, `investigating`, `known_error`, `resolved`, `closed`, `cancelled`), `isKnownError` (derived from status or explicit flag) |
| Ownership | `ownerId`, `supportGroupId` |
| Investigation | `symptoms`, `workaround`, `rootCause`, `resolutionNotes` |
| Links | `incidentIds[]`, `changeIds[]`, `assetIds[]`, optional `parentProblemId` for duplicates |
| Dates | `identifiedAt`, `knownErrorAt`, `resolvedAt`, `closedAt`, `reviewDate`, `createdAt`, `updatedAt` |
| Audit | `events[]` (`TimelineEventDTO`), same `change_*` / `ticket` event style |

`ProblemInputTransformer` whitelists/normalises payloads; `ProblemTransformer` provides:

- `toSummary()` for the full list/overview;
- `toApi(AuthContextDTO $actor, refs, related)` for full detail with permissions and linked incidents/changes/CI summaries;
- `toBasic(AuthContextDTO $owner, assetsById)` for CI owners: only known-error/resolved problems affecting owned CIs, with workaround only (no investigation notes, root cause or audit timeline).

## 4. Repository and service layer

Follow the existing abstractions exactly:

- `Contracts/ProblemRepositoryInterface` (`forTenant`, `find`, `save`);
- `Data/Json/JsonProblemRepository` with `JsonFileStore` file `problems.json` (same envelope `{version, items}`);
- `SequenceRepositoryInterface::nextProblemNumber(string $tenantId): string` with `problemCounters` in `counters.json`;
- `Services/ProblemService` for lifecycle, validation, linking and visibility, using `ProblemInputTransformer` and `ProblemTransformer`.

### Lifecycle rules (proposed)

| From | Action | To | Guard |
| --- | --- | --- | --- |
| - | Create | `identified` | `problems.manage`; at least title, description, one affected CI or linked incident |
| `identified` | Start investigation | `investigating` | `problems.manage` |
| `investigating` | Publish known error | `known_error` | `problems.manage`; workaround required |
| `investigating` / `known_error` | Resolve | `resolved` | `problems.manage`; root cause + resolution notes required |
| `resolved` | Close | `closed` | `problems.close`; linked incidents must be resolved/closed (or explicitly waived) |
| `identified` / `investigating` / `known_error` | Cancel | `cancelled` | `problems.close`; reason required |
| `closed` / `cancelled` | Reopen | `investigating` | `problems.manage`; reason logged |

Every transition appends a typed event (`problem_created`, `problem_investigation_started`, `problem_known_error`, `problem_resolved`, `problem_closed`, `problem_cancelled`, `problem_reopened`, `problem_incident_linked`, `problem_change_linked`).

## 5. Integration hooks already present

- **Incidents -> problems:** tickets already hold `assetIds`, comments, events and internal-note visibility. Add an optional `problemId` to `TicketDTO` and a `problemId` filter to `TicketFilterDTO`/`JsonTicketRepository`. Ticket detail adds a "Problem" card; agents can link/unlink an existing problem (same permission style as CI linking). Promotion "Create problem from incident" pre-fills title/symptoms/assetIds and links the incident. Internal notes remain staff-only; email notifications are unchanged.
- **Changes -> problems:** changes already link affected CIs and have approval/implementation workflow. Add an optional `problemId` to `ChangeDTO` and a validation rule for linking an active problem; problem detail shows linked changes (full or basic depending on `changes.viewAll`). Resolving a problem can suggest/require a completed linked change before closing (configurable).
- **CI ownership:** My CIs already gives owners detailed CI information and basic change summaries. The same owner-scoped pattern (`asset.ownerId`, `ownedAssets` in metadata) will drive a basic "Known errors affecting my CIs" section, potentially on the same My CIs page or a new "Known errors" tab.
- **Events/timeline:** `TimelineEventDTO` and `ticket-widgets.js` timeline rendering are generic; adding `problem_*` entries only requires mapping icons/titles in `transformers/view-models.js`.
- **Metadata/forms:** problem create/edit forms can be added as `config/forms/problem.json` and are auto-discovered by `FormRegistry`; field types needed are already supported (`text`, `textarea`, `select`, `checkbox-group`, `date`, `datetime-local`, `computed`).
- **Notifications/GDPR:** problem emails are not required initially; if added, reuse the `NotificationService` outbox and opt-out rules. Do not expose internal investigation notes or root-cause details to CI owners.

## 6. API surface (proposed)

| Method | Path | Notes |
| --- | --- | --- |
| GET | `/api/problems` | Grouped overview (`open`, `known_errors`, `resolved_past`) with full or owner-basic projection. |
| POST | `/api/problems` | Create problem (`problems.manage`). |
| GET | `/api/problems/{id}` | Full detail (problem roles) or owner-basic known-error detail; otherwise 404. |
| PATCH | `/api/problems/{id}` | Edit open problems (`problems.manage`). |
| POST | `/api/problems/{id}/link-incident` | Link/unlink incident (`incidentId`, `action: link|unlink`); validates tenant + incident visibility. |
| POST | `/api/problems/{id}/link-change` | Link/unlink change; validates tenant and, for resolving, change status. |
| POST | `/api/problems/{id}/transition` | `{action: investigate|known_error|resolve|close|reopen|cancel, ...payload}`; role-guarded transitions. |

Error codes follow the existing convention: `problem_not_found`, `problem_not_editable`, `problem_workaround_required`, `problem_root_cause_required`, `problem_incident_links_open`, `problem_invalid_transition`.

## 7. UI plan

- **Sidebar:** new "Problems" entry (icon `bi-life-preserver` / `bi-bug`) visible with any `problems.*` permission; owner-only "Known errors" indicator on My CIs when relevant.
- **Overview `#/problems`:** tabs Open (identified/investigating/known_error), Known errors, Past (resolved/closed/cancelled); KPI cards for open problems, known errors, resolved this month, incidents linked to open problems.
- **Detail `#/problems/:id`:** summary and status badges, symptoms, workaround/root cause sections, linked incidents, linked changes, affected CIs, owner, and an audit timeline; action buttons driven by capability flags.
- **Owner view:** known errors affecting owned CIs with workaround and owned CI list only; no investigation notes, root cause or internal linked items.
- **Forms:** data-driven `problem.json`, transition reason form (`problem_reason.json`), reuse `change_reason.json` style templates; no page-specific field markup.

## 8. Testing plan for the next release

Add dependency-free tests in `tests/run.php` following existing patterns:

- problem CRUD, per-tenant numbering (`PRB-000001`), lifecycle validation and role guards;
- linking/unlinking incidents and changes with tenant/visibility checks;
- owner-basic projection excludes investigation notes, root cause and unowned CIs;
- promotion from an incident and "open linked incidents block closing";
- tenant isolation and multi-role permissions (`problem_manager` + `agent`, etc.);
- HTML/JS flow for overview tabs, detail transitions and unknown/forbidden routes.

## 9. Suggested delivery order

1. DTO, repository, sequence, input/output transformers, `ProblemService` + unit tests.
2. Incident/change `problemId` links and ticket-detail card.
3. Overview/detail/owner views, forms, navigation and CSS.
4. README/API documentation and owner notifications (if desired).
