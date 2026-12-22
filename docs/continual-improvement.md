# Post-closure feedback, PIRs and continual improvement

Tiny Tickets closes the incident loop with three linked records: customer satisfaction feedback, post-incident reviews (PIR) and owned improvement actions. Staff access them from **Improvement** (`#/improvement`); the page requires `improvement.view` or `improvement.manage` (also visible to `tickets.viewAll` managers where noted).

## Roles and permissions

`improvement.view` and `improvement.manage` are granted to tenant administrators, incident/change/problem/service-request/knowledge managers and (for view) change/problem/service-request coordinators. Master administrators have wildcard access. The services also allow `tickets.viewAll` as a manager fallback and `problems.viewAll`/`problems.manage` for PIRs.

## Post-closure feedback (CSAT)

- When an incident transitions to **resolved** or **closed**, `FeedbackService::ensureForTicket()` creates one pending feedback invitation per incident (`feedback.json`), valid for 30 days.
- Closure/resolution status emails include a tokenised link `/#/feedback?token=...`, and the email template shows a **Rate our support** link. The token is `base64url(tenantId|ticketId|expiryUnix).HMAC-SHA256(appSecret)`; it contains no personal data.
- The public page (`#/feedback`) does not require sign-in. It asks for a 1-5 satisfaction score, whether the incident was resolved, an optional comment (2,000 characters) and optional consent to follow-up contact.
- `GET /api/feedback/{token}` returns only safe display fields (`ticketNumber`, `ticketTitle`, `status`, `alreadySubmitted`, submitted `score`/`comment`, `expiresAt`). `POST /api/feedback/{token}` is token-authorised (CSRF check is skipped only for this exact token route), rejects scores outside 1-5 with `422`, rejects a second submission with `409 feedback_already_submitted`, returns `410 feedback_expired` after expiry and `404 invalid_feedback_token` for tampered/unknown links. Read-only deployments reject the POST with `403 read_only`.
- Submitted feedback is stored on the feedback record and an internal `feedback_received` timeline event is appended to the incident. Staff incident detail includes a staff-only `feedback` summary; requester detail does not.
- Staff overview `GET /api/feedback` returns items plus summary metrics: total invitations, responses, pending, average score, satisfaction % (scores 4-5), first-contact resolution % (based on the `resolved` answer) and score distribution.
- **Scope of the Improvement CSAT summary:** the figures on `#/improvement` and `GET /api/feedback` are **tenant-wide** across every post-closure feedback invitation in the tenant (not scoped to a team, agent, customer or service). Individual feedback rows keep their ticket link so they can be attributed downstream.
- **Service satisfaction on the service report:** `GET /api/reports/service-owner` includes `satisfaction` at report level (feedback for incidents linked to any owned CI) and per owned service (`services[].satisfaction`, feedback for incidents linked to that service CI): total invitations, responses, pending, average score, satisfaction % (scores 4-5) and score distribution. The service report page (`#/reports`) renders both the owned-scope summary and each service's satisfaction line.
- Feedback invitation links are regenerated dynamically from the stored record, so imported feedback remains usable after ID remapping when the target tenant uses the same installation secret.

## Post-incident reviews (PIR)

- PIR records live in `pirs.json`: `id`, `ticketId?`, `ticketNumber`, `title`, `status` (`draft`, `in_review`, `published`, `closed`), `summary`, `timelineNotes`, `rootCause`, `whatWentWell`, `whatWentPoorly`, `lessonsLearned`, `facilitatorId`, `publishedAt`, `createdById`, timestamps.
- Any resolved or closed incident can be selected when creating a PIR. A PIR can only be linked to one incident (`409 pir_exists` for duplicates); open incidents are rejected with `422`.
- Resolving/closing a **major incident** automatically creates a draft PIR (`ensureDraftForTicket`) and links it in staff incident detail; the major incident command panel also surfaces the PIR outcome link and sets `majorStatus` to `resolved`. The draft title is `Post-incident review - <incident title>`.
- Major incident command roles, structured stakeholder/internal updates, next-update tracking and linked records are documented in [`major-incidents.md`](major-incidents.md).
- The PIR modal lists resolved and closed incidents (via the normal incident API), with a facilitator picker from tenant users. Publishing sets `publishedAt`.
- APIs: `GET /api/pirs`, `POST /api/pirs`, `GET /api/pirs/{id}`, `PATCH /api/pirs/{id}`.

## Continual improvement register

- Improvement actions live in `improvement_actions.json`: `title`, `description`, `sourceType` (`pir`, `problem`, `feedback`, `change_failure`, `audit`, `other`), `sourceId`, `sourceLabel`, `priority` (`low`/`medium`/`high`), `status` (`open`/`in_progress`/`done`/`cancelled`), `ownerId` (tenant user), `dueDate` (`YYYY-MM-DD`), `benefit`, `progressNotes`, `completedAt`, `createdById`, timestamps.
- `GET /api/improvement-actions` supports `sourceType` and `status` filters and returns summary counts: total, open, inProgress, done, overdue and counts by source. Overdue means not `done`/`cancelled` and due date earlier than today (UTC).
- Setting status to `done` stamps `completedAt`; moving away from `done` clears it. Actions are deleted with `DELETE /api/improvement-actions/{id}`; linked PIRs, problems and tickets are untouched.
- Validation rejects short titles, invalid source/priority/status, unknown owners and impossible due dates.

All three record types are tenant-scoped, included in full tenant export/import/clone bundles and purged by cascade when a tenant is deleted.
