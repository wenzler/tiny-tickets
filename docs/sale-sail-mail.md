# Sale Sail mail examples and visibility matrix

This guide explains who can read, edit, send and audit Sale Sail CRM mail. It aligns with the shared-team ownership, policy predicates and typed mail settings implemented for issue #71; the main feature reference is [`sale-sail.md`](sale-sail.md).

## Sharing modes

Sale Sail mail is visible through an explicit tenant policy stored in the typed app settings definition `sale_sail_mail_settings` (`sale_sail_mail_settings.json`, API `GET/PATCH /api/sale-sail/mail/settings`). The existing document keys are preserved and `sharingMode` is validated/audited.

| Mode | Default? | Read policy | Work / edit / send policy |
| --- | --- | --- | --- |
| `owner_only` | Yes (privacy-safe default; preserves previous behaviour) | Owner; unassigned inbound threads until claimed; linked lead/opportunity owner; tenant `viewAll` managers; team-scoped manager for the thread team. Same-team colleagues cannot read owned mail. | Thread/message owner; tenant manager with `viewAll`; team-scoped manager of the thread team. `team_shared`/`tenant_view_all` never grant edit/send by themselves. |
| `team_shared` | Optional | Everything in `owner_only`, plus same-team members can read mail whose thread/lead/opportunity team matches their shared team (threads, messages, attachments and linked cards use the same predicate). | Unchanged: owner, tenant manager or team-scoped manager for the team; team colleagues remain read-only. |
| `tenant_view_all` | Optional | Any active tenant Sale Sail viewer (with Sale Sail view/mail capability) can read all tenant mail threads, messages and attachments. | Unchanged: owner, tenant manager or team-scoped manager; other viewers are read-only. |

Important boundaries:

- **No promise of secrecy from tenant administrators, auditors or compliance.** Tenant admins with `mail.manage`/admin authority can change the mode; oversight/audit and exports remain available. Mode changes are audited through typed app settings (`settings.updated` with `appId=sale_sail`, changed `sharingMode`).
- **Attachments enforce the same predicate.** Attachment list metadata, download, upload and delete resolve the message/thread policy; colleague edits, uploads and deletes are denied (`403 sale_sail_record_forbidden`) and unreadable attachment downloads return `404`.
- **Linked cards follow the same visibility.** Lead/opportunity/company/contact/offer views and reports use the shared-team read predicate; out-of-team or cross-tenant records are hidden (`404`) and lists do not leak counts.
- **Tenant/team scoping.** Team ids are shared kernel Teams & groups ids (active tenant groups); no separate team store exists. Team-scoped manager authority comes from role assignments at `team:<groupId>` and never becomes tenant-wide `viewAll` or tenant mail-settings management.
- **External mail agent tokens (`app:sale_sail:mail.agent` / `core:mail.agent`)** operate the delivery queue/lease/inbound endpoints, not interactive reading; lease payloads carry recipient/body/attachment bytes needed for delivery and are audited by the existing attachment/mail pipeline.

## Role and ownership visibility matrix

Rows assume the actor has the normal Sale Sail capabilities for their role. `R` = read; `W` = edit/send/upload/delete; `–` = hidden or forbidden. "Thread owner" means the linked lead/opportunity owner when present, otherwise the thread owner; claiming a lead/opportunity moves linked mail ownership and team to the claimer/team.

| Role / record state | Team scope | `owner_only` thread/message/attachment | `team_shared` thread/message/attachment | `tenant_view_all` thread/message/attachment | Edit / send / draft attachment | Oversight / admin / audit |
| --- | --- | --- | --- | --- | --- | --- |
| Sales rep — own owned thread | Own owner + thread team | R | R | R | W own threads/messages if draft (send directly) | Sees own activity/report contribution; no tenant admin |
| Sales rep — own unassigned inbound | Unassigned pool (thread team if derived) | R (before claim), then W after claiming | R (before claim), then W after claiming | R before/after claim | Claim first (`403 sale_sail_claim_required` until claimed); then W if owner | Claim/reassignment activity written; no tenant admin |
| Same-team colleague — owned by another rep | Shared team member | – (thread hidden; attachment download `404`) | R only; attachment download allowed | R only; attachment download allowed | – (`403 sale_sail_record_forbidden` for edit/send/upload/delete) | Sees team colleague owner/team badge and collision cue; no admin |
| Same-team colleague — unassigned inbound | Shared team | R before claim | R before claim | R before claim | – until claimed by someone | Claim visible/audited; no admin |
| Team-scoped manager (`sales_manager`/manager role assigned at `team:<id>`) | Managed team only | R for managed team threads; W for managed team drafts/messages | R + W for managed team; other teams hidden | R + W for managed team; other teams hidden | W within managed team only (`sale_sail_record_forbidden`/`404` outside) | Team mail settings cannot be changed (`403 sale_sail_mail_manage_forbidden`); tenant admin sections remain tenant-scoped |
| Sales manager / tenant `viewAll` (`app:sale_sail:viewAll` tenant assignment) | All tenant teams | R all tenant mail | R all tenant mail | R all tenant mail | W all tenant threads/messages | Can change mail settings if `mail.manage`/admin; can reassign team/owner; reports/forecasts include all teams |
| Tenant administrator / mail settings manager | Tenant-wide with `core:admin.tenant` or tenant-scoped `mail.manage` | R all tenant mail when also Sale Sail viewer | R all tenant mail | R all tenant mail | W per owner/manager rules; can manage settings | Can change mode/domains/accounts; settings and mail audit visible; no secrecy guarantee |
| Auditor / compliance reviewer | Governance/privacy access (not implicit Sale Sail UI access) | No Sale Sail UI access unless separately granted Sale Sail view/role; audit ledger and bundles include audit metadata | Same, plus any granted view follows `team_shared` | Same, plus any granted view follows `tenant_view_all` | – unless separately granted a work capability | Tenant admins/auditors retain governance audit/evidence/export access; no promise of hiding data from compliance |
| Other tenant | None | – (`404`; never leaks counts) | – (`404`) | – (`404`) | – | Isolated by tenant store and tenant checks |
| Other team rep | Another team | – (`404`) | – (`404`) | R only if `tenant_view_all` (tenant viewer), else `–`; W still – | – | Team filter/options do not expose other-team records before the mode permits read |

Company/contact records are shared prospect data where visible, but lists and detail expose primary owner (`primaryOwnerId`/`primaryOwnerName`/`ownerCount`), `ownerTeamId`/`teamName`, `ownership.state` (`yours`, `unassigned`, `colleague_owned`, `other_team`) and a `collision.message` warning so reps know whose record they are touching before editing or creating a lead from it.

## Example 1 — inbound unknown prospect to claimed team mail

1. Inbound mail arrives at `POST /api/sale-sail/inbound` from an unknown domain with `unknownSenderPolicy=create_lead` (or an explicit allowed domain):
   ```json
   {
     "from": "New Buyer <buyer@new-prospect.example>",
     "fromName": "New Buyer",
     "subject": "Service desk enquiry",
     "messageId": "<inbound-1@new-prospect.example>",
     "body": "Can you cover two offices?"
   }
   ```
   Response: `{"status":"accepted","match":"unknown_sender","createdLead":true,"leadId":"ssl_...","threadId":"sst_...","messageId":"sse_..."}` (a known prospect domain returns `known_prospect_domain` or `thread_reference` instead).
2. The created lead has `ownerId: null`; the thread/message inherit owner `null` and the lead's company/team if present. Under all three modes the unassigned thread is visible in the team/tenant unassigned pool, marked **Unassigned**.
3. Rep B (team North America) opens the unassigned lead and clicks **Claim**. `POST /api/sale-sail/leads/{leadId}/claim` sets the lead owner to Rep B, assigns Rep B's unambiguous single active team when the lead had none, moves linked threads/messages to Rep B and writes an `assignment` activity. The thread now shows Rep B as owner and the team badge; before claiming, Rep B could read but not edit (`403 sale_sail_claim_required`).
4. A same-team colleague Rep C sees the unassigned thread in `owner_only` until Rep B claims it, then loses access (`404` on `GET /api/sale-sail/mail/threads/{id}`). Under `team_shared`, Rep C keeps read access after the claim but still cannot edit/upload/send on Rep B's draft (`403 sale_sail_record_forbidden`). Under `tenant_view_all`, any tenant Sale Sail viewer can read it but still not work on Rep B's draft.

## Example 2 — outbound draft, reply, queued delivery and retry

1. Rep opens a lead/opportunity and uses **Compose email** or replies in the embedded thread. `POST /api/sale-sail/mail/messages` creates a plain-text draft linked to the lead/opportunity:
   ```json
   {
     "leadId": "ssl_...",
     "toEmails": ["buyer@new-prospect.example"],
     "subject": "Discovery follow-up",
     "bodyText": "Hello Buyer,\n\nHere is the plain-text overview.",
     "accountId": "mq_sales"
   }
   ```
   The new thread inherits the linked lead/opportunity owning team (`ownerTeamId`) and owner; plain-text only (`bodyText`, no HTML).
2. The owner uploads a protected attachment with `POST /api/attachments` (`entityType=sale_sail_mail_message`, draft message only; `409 mail_not_draft` after sending). Colleagues can see attachment metadata only when the read mode permits and can download it; they cannot upload/delete on someone else's draft.
3. Owner clicks **Send** (`POST /api/sale-sail/mail/messages/{id}/send`): status moves `draft -> queued`; message gets RFC `Message-ID`, reply headers, outbound email activity and lead `lastContactAt`/status update. The mailbox shows `Queued`, then the external `bin/mail-agent` leases it (`POST /api/sale-sail/agent/mail/lease`, `"mailProfile":"sale_sail"`), acknowledges (`.../ack` -> `sent`) or reports failure (`.../fail` -> `failed`). The owner/manager sees **Retry delivery** for failed outbound messages (`POST /api/sale-sail/mail/messages/{id}/retry`).
4. A colleague in the same team under `team_shared` sees the sent/received thread and attachment download button but no **Edit draft**, **Send** or **Retry** controls for Rep A's messages; the API returns `403 sale_sail_record_forbidden` instead of silently allowing work. A lead/opportunity card shows only the threads visible under the current mode, so hidden colleague mail is not leaked through linked cards or metadata options.

## Example 3 — manager review, team reassignment and colleague denial

1. A team-scoped manager (role assigned at `team:<teamAId>`) opens a North America lead/thread and can read/edit/send within that team; `GET /api/sale-sail/mail/settings` still cannot be saved (`PATCH` returns `403 sale_sail_mail_manage_forbidden`) and records in Europe are `404`.
2. A tenant sales manager with `viewAll` opens the same thread, audits the team/owner badges and collision cue, then reassigns:
   ```json
   PATCH /api/sale-sail/leads/{leadId}/assign
   {"ownerId":"usr_rep_c","ownerTeamId":"<teamBId>"}
   ```
   Validation rejects inactive or cross-tenant team ids (`422 validation_failed`, `fields.ownerTeamId`). The linked mail thread owning team moves to Team B; the new team sees the record, and the old team loses read access unless a broader mode permits it. Every reassignment writes an `assignment` activity.
3. A colleague trying to open Rep A's owned thread in `owner_only` receives `404 sale_sail_mail_thread_not_found`; if the same colleague can read it in `team_shared`/`tenant_view_all`, attempting to edit/send returns `403 sale_sail_record_forbidden`; attempting to open a thread in another tenant returns `404`.

## Example 4 — mail settings and external agent flow

1. A tenant admin or sales manager with tenant-wide `app:sale_sail:mail.manage` (not a team-scoped manager) opens **Administration -> Sale Sail mail** (`#/admin/sale-sail/mail`) and selects a sharing mode:
   ```json
   PATCH /api/sale-sail/mail/settings
   {
     "defaultAccountId": "mq_sales",
     "allowedDomains": ["partner.example"],
     "unknownSenderPolicy": "create_lead",
     "sharingMode": "team_shared"
   }
   ```
   Invalid values return `422 validation_failed` with `fields.sharingMode`; the change is stored in `sale_sail_mail_settings.json`, validated through `AppSettingsDefinition('sale_sail_mail_settings')` and written to domain audit as a `settings.updated` entry with the changed mode.
2. Configure/run the external mail agent with the dedicated Sale Sail mail gateway token (`sale_sail_mail_gateway`, role `app:sale_sail:mail_agent`) and `"mailProfile":"sale_sail"`:
   ```sh
   php bin/mail-agent --config=/path/to/mail-agent.json
   # config: {"apiBaseUrl":"https://tickets.example","token":"tt_...","mailProfile":"sale_sail", ...}
   ```
   The agent leases plain-text queued messages, delivers via SMTP with To/Cc recipients and attachments, and reports ack/fail/bounce/heartbeat. Inbound agent posts (`/api/sale-sail/inbound` or `/mail-inbound-agent`) use the same privacy/visibility rules when mail is later viewed in the UI.
3. The administrator's settings summary shows the **Mail sharing and visibility mode** badge on the mailbox and settings page. The UI never displays a promise of hiding mail from tenant admins/auditors; the mode is an explicit, audited visibility policy.

## UI walkthrough

- **Mailbox (`#/sale-sail/mail`)**: choose status, owner and team filters; each thread shows ownership state, team badge and sharing-mode badge; reply/forward buttons appear only when `canCompose` for that thread is true. Threads hidden by mode do not appear in the list.
- **Lead/opportunity detail**: **Email threads** card lists only visible threads for that record, with **Compose email** gated by ownership/manager authority; colleague-owned records show a warning alert and team/owner badges before edit/claim/convert/reassign actions.
- **Settings (`#/admin/sale-sail/mail`)**: select `owner_only`, `team_shared` or `tenant_view_all`, save with default account/allowed domains/unknown-sender policy, and review known prospect domains and agent heartbeats. Non-managers see read-only settings. Both mailbox and settings screens are framework-projected Sale Sail screens rendered through restricted custom slots; team ownership uses canonical `ownerTeamId`/`sharedWith`.
