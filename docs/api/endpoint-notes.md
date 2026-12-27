# API endpoint reference notes

Base path: `/api`. Requests and responses are JSON. Browser authentication uses the PHP session cookie (`tiny_tickets_sid`; `HttpOnly`, `SameSite=Lax`, `Secure` over HTTPS); mutating requests (`POST`, `PATCH`, `PUT`, `DELETE`) require `X-CSRF-Token` matching the session token (returned by `/api/auth/session`, `/api/setup/status` and auth context responses). HTTP Basic/Apache Basic can establish the same session. Application/agent access uses `Authorization: Bearer tt_...`; bearer requests are tenant-bound, restricted by token type and do not require a CSRF token. Requests without valid credentials return `401`; failed CSRF returns `403 csrf_failed`.

Before setup is complete, every endpoint except `GET /api/health`, `GET /api/setup/status`, `POST /api/setup/complete`, `GET /api/auth/session` and `GET /api/meta/forms/setup` returns `428 setup_required`.

Response envelopes:

- Single resource: `{"data": ...}`
- List/table: `{"total": 0, "rows": []}` (bootstrap-table compatible)
- Error: `{"error": {"code": "...", "message": "...", "details": ...}}`

Validation errors use HTTP 422, code `validation_failed`, with `details.fields` mapping field names to messages.

### Endpoints

| Method | Path | Notes |
| --- | --- | --- |
| GET | `/api/health` | Public status, app name, version and server time. |
| GET | `/api/setup/status` | Whether initialised, CSRF token, app name, supported timezones. |
| POST | `/api/setup/complete` | One-time wizard: creates tenant, first group, master local admin, app secret, optional LDAP/AD directory (`authBackend=ldap` + `ldap*` fields) and default mail queue; signs the admin in. |
| GET | `/api/auth/session` | `{initialized, authenticated, csrfToken, loginContext}`; resolves tenant from `/t/<slug>/`, host/domain/subdomain or `tenant` query and returns pre-auth tenant branding/modules. |
| POST | `/api/auth/login` | Email, password and optional `tenant` slug; tenant-scoped login (duplicate emails allowed across tenants); session regenerated. Throttled. |
| POST | `/api/auth/logout` | Destroys the session. |
| GET | `/api/auth/context` | Current user (incl. scoped `assignments`), active tenant, permissions, accessible tenants (master only) and `meta` bundle. |
| POST | `/api/auth/switch-tenant` | Master administrator only; sets active tenant (not available to API tokens). |
| GET | `/api/auth/tenants` | Public tenant directory for shared-host login selector (slug/name/branding/domains only). |
| GET | `/api/meta/forms/{name}` | Form template JSON. Setup template is public only before setup; all others need a session. |
| GET | `/api/tickets` | Scoped, paginated list. Query: `offset`, `limit` (max 100), `sort`, `order`, `search`, `status`, `priority`, `category`, `groupId`, `assetId`, `assigneeId` (`me` allowed), `unassigned`, `majorIncident`. |
| POST | `/api/tickets` | Create incident (requires `app:tiny_tickets:tickets.create`). Derives priority, applies routing, starts SLA clocks, queues acknowledgement email. Staff may pass `assetIds` (CI ids) to relate services/software/servers; decommissioned CIs are rejected. |
| GET | `/api/tickets/dashboard` | Scoped statistics, recent incidents, SLA attention list and the caller's open incidents. |
| GET | `/api/tickets/{id}` | Full incident detail with visible comments, timeline, SLA state, allowed transitions and capability flags. |
| PATCH | `/api/tickets/{id}` | Partial update (requires `app:tiny_tickets:tickets.update`); optional `version` for optimistic concurrency; staff may change `assetIds` (existing links to decommissioned CIs may be kept, new ones are rejected). |
| POST | `/api/tickets/{id}/comments` | Add public reply or internal note (`app:tiny_tickets:tickets.commentInternal` required for internal). Staff public replies only email the customer when `viaEmail: true`; internal notes are never emailed. |
| GET | `/api/tickets/{id}/major-incident` | Major incident command panel: declaration, roles, status, stakeholder summary, visible updates, linked problems/changes/freezes/CIs/children, PIR link and permissions. |
| POST | `/api/tickets/{id}/major-incident/declare` | Declare major incident with optional command roles, major status, stakeholder summary and next update due (`app:tiny_tickets:major_incidents.manage`). |
| POST | `/api/tickets/{id}/major-incident/undeclare` | Remove major declaration and clear command metadata; derived priority recalculates. |
| PATCH | `/api/tickets/{id}/major-incident` | Update command roles, major status, stakeholder summary and next update due. |
| POST | `/api/tickets/{id}/major-incident/updates` | Post structured public/stakeholder/internal major incident update with title, body, channel and optional next update due. |
| POST | `/api/tickets/{id}/major-incident/children` | Link a same-tenant child/duplicate incident via `{ticketId}`. |
| DELETE | `/api/tickets/{id}/major-incident/children/{childId}` | Unlink a child/duplicate incident. |

### Work Plaza portal API (`/api/plaza`)

| Method | Path | Description |
| --- | --- | --- |
| GET | `/api/plaza/overview` | Portal name/tenant/user, permissions (including `canManageProducts`) and counts. |
| GET | `/api/plaza/categories` | Active data-managed catalogue categories (label, description, icon, colour, order) for the category-first landing page. |
| GET | `/api/plaza/catalogue` | Server-filtered and paginated eligible active visible offerings (`search`, `category`, `limit`, `offset`) with portal-safe fields/form schemas/pricing metadata `{items, total, limit, offset}`. |
| GET | `/api/plaza/catalogue/{id}` | Eligible offering detail. |
| GET | `/api/plaza/cis` | Minimal portal-safe CMDB CI labels for dynamic CI fields (`search`, `type`, `limit`, `offset`); requires `cmdb:reference`; active CIs only. |
| GET/POST | `/api/plaza/requests` | Own service requests; submit `{catalogueItemId, formData, productId?, productAction?}` with eligibility/form/CI validation, pricing/quantity snapshot and approval chain creation. |
| GET | `/api/plaza/requests/{id}` | Own request detail with safe timeline/form data and permissions. |
| POST | `/api/plaza/requests/{id}/action` | Own request `cancel`/`reopen`. |
| POST | `/api/plaza/requests/{id}/messages` | Own request follow-up message. |
| GET | `/api/plaza/incidents` | Own incidents with safe status/expected dates. |
| GET | `/api/plaza/incidents/{id}` | Own incident detail with public replies/events only and closure feedback link. |
| POST | `/api/plaza/incidents/{id}/replies` | Own incident public reply (automatically reopens Resolved/Closed incidents). |
| GET | `/api/plaza/approvals` | Manager approval inbox for pending `service_request` approvals assigned to the caller. |
| POST | `/api/plaza/approvals/{id}/decision` | Approve, reject (reason required) or delegate; synchronizes request status/event/outbox notification. |
| GET | `/api/plaza/products` | Own product/subscription inventory (or all tenant products with `scope=all` for `app:work_plaza:products.manage`), including pricing snapshots and removal-offering metadata. |
| POST | `/api/plaza/products/{id}/removal` | Submit a normal removal request against the offering's configured removal catalogue item for an own active product. |
| PATCH | `/api/plaza/products/{id}` | Product inventory manager correction (quantity/status/note) for ghost or stale entries. |
| GET | `/api/plaza/feedback` | Own closure feedback invitations/responses and tokenised public feedback links. |
| GET | `/api/plaza/help` | Published `end_user` self-help article summaries. |
| GET | `/api/plaza/help/{id}` | Published `end_user` self-help article body. |
| GET | `/api/changes` | Grouped change overview `{scope, ownedCiCount, current, upcoming, past, counts}`. Full for `app:tiny_tickets:changes.viewAll`; basic owner-limited projection otherwise. |
| POST | `/api/changes` | Create a draft change (`app:tiny_tickets:changes.manage`). Required: title, description, reason, type, risk, impact, category, plannedStart/End (UTC ISO), at least one affected `assetIds`, implementationPlan, rollbackPlan, testPlan. |
| GET | `/api/changes/calendar` | Calendar feed `{from, to, changes, windows, releases}` for UTC date range; includes active freeze/maintenance windows and release window markers with warnings. |
| GET/POST/PATCH/DELETE | `/api/change-templates`, `/api/change-templates/{id}` | List (`includeInactive=1`), create, update/version and deactivate change templates (`app:tiny_tickets:changes.manage`); `POST /api/changes` accepts `templateId` for prefill, snapshot and optional standard pre-approval. |
| GET/POST/PATCH/DELETE | `/api/change-calendar/windows`, `/api/change-calendar/windows/{id}` | List, create, update and delete freeze/maintenance windows (`app:tiny_tickets:changes.manage`). |
| GET/POST | `/api/releases` | Scoped release overview `{items, counts, summary}`; create a planned release (`app:tiny_tickets:changes.manage`). |
| GET/PATCH | `/api/releases/{id}` | Release detail (linked changes, window, go/no-go, collisions/freezes, readiness blockers, incidents, PIRs/actions, events, permissions); edit planned/ready releases. |
| POST | `/api/releases/{id}/ready` | Mark a planned release ready after linked changes are approved and all go/no-go checks are complete (`409 release_changes_not_approved`, `release_go_no_go_incomplete`). |
| POST | `/api/releases/{id}/start` | Re-check readiness plus release/change freeze conflicts and collisions (`409 release_freeze`, `release_collision`), start linked changes and move the release to `deploying`. |
| POST | `/api/releases/{id}/outcome` | Record `deployed`/`rolled_back`/`failed` with notes, rollback reason, verification result and linked incidents; synchronize linked changes. |
| POST | `/api/releases/{id}/cancel` | Cancel a planned/ready release with a reason. |
| GET | `/api/feedback` | Staff post-closure feedback list and CSAT summary (`app:tiny_tickets:improvement.view` or `app:tiny_tickets:tickets.viewAll`). |
| GET/POST | `/api/feedback/{token}` | Public tokenised feedback view/submission (one response, 30-day expiry; POST rejected in read-only mode). |
| GET/POST/PATCH | `/api/pirs`, `/api/pirs/{id}` | Post-incident reviews: list/view (`app:tiny_tickets:improvement.view`, `app:tiny_tickets:problems.viewAll` or `app:tiny_tickets:tickets.viewAll`), create/update (`app:tiny_tickets:improvement.manage`, `app:tiny_tickets:problems.manage` or `app:tiny_tickets:tickets.viewAll`). |
| GET/POST/PATCH/DELETE | `/api/improvement-actions`, `/api/improvement-actions/{id}` | Continual improvement register with summary counts, filters, owner/due date validation and delete. |
| GET/POST/PATCH | `/api/customers/organisations`, `/api/customers/organisations/{id}` | Customer organisations (`app:tiny_tickets:customers.view` read, `app:tiny_tickets:customers.manage` write). |
| GET/POST | `/api/views`, `/api/views/{id}`; `/api/views/{id}/results`; `/api/views/{id}/default` | Saved views CRUD, grouped cross-entity results and personal default selection; shared/private access enforced. |
| GET/POST | `/api/vulnerabilities`, `/api/vulnerabilities/import` | Imported vulnerability definitions/findings summary; import generic objects or `{provider:"nist_nvd",payload:...}` (`app:tiny_tickets:vulnerabilities.manage`: `app:tiny_tickets:security_manager`, tenant/incident/asset managers or master). |
| GET/POST/PATCH | `/api/customers/contacts`, `/api/customers/contacts/{id}` | Customer contacts with tenant contact lookup integration and LDAP/JIT linkage. |
| GET/POST/PATCH | `/api/customers/sites`, `/api/customers/sites/{id}` | Customer sites/locations. |
| GET/POST/PATCH | `/api/customers/contracts`, `/api/customers/contracts/{id}` | Contracts/entitlements with optional incident SLA overrides and covered CIs (`app:tiny_tickets:contracts.view`/`app:tiny_tickets:contracts.manage`). |
| GET | `/api/changes/{id}` | Full change detail incl. plans, approvals, collisions, events and permissions (`app:tiny_tickets:changes.viewAll`), or basic owner projection for approved/past changes affecting owned CIs; otherwise `404 change_not_found`. |
| PATCH | `/api/changes/{id}` | Edit a draft, submitted or rejected change (`app:tiny_tickets:changes.manage`); editing a rejected change returns it to draft. Past/approved/in-progress changes return `409 change_not_editable`. |
| POST | `/api/changes/{id}/submit` | Submit draft/rejected change for approval (`app:tiny_tickets:changes.manage`). |
| POST | `/api/changes/{id}/approve` | Approve a submitted change (`app:tiny_tickets:changes.approve`, not the creator, no collisions); optional `{note}` up to 500 chars. Returns `409 change_collision` with `details.collisions` when blocked. |
| POST | `/api/changes/{id}/reject` | Reject a submitted change (`app:tiny_tickets:changes.approve`, not the creator) with `{reason}` (3-500 chars). |
| POST | `/api/changes/{id}/start` | Move an approved change to `in_progress` (`app:tiny_tickets:changes.manage`); blocked with `409 change_collision` while collisions remain. |
| POST | `/api/changes/{id}/complete` | Record implementation outcome (`app:tiny_tickets:changes.manage`, status `in_progress`): `{outcome: "completed"|"failed", implementationNotes?}`. |
| POST | `/api/changes/{id}/cancel` | Cancel a draft/submitted/approved change (`app:tiny_tickets:changes.manage`) with `{reason}` (3-500 chars). |
| GET | `/api/assets` | List CIs with owner/group names, capability flags and linked incident counts (`app:tiny_tickets:assets.view` at tenant/queue/CI scope; owner/scoped CIs otherwise; `app:tiny_tickets:ci.updateAny` tokens see all). |
| POST | `/api/assets` | Register a service, software or server CI (`app:tiny_tickets:assets.manage` or `app:tiny_tickets:ci.register` token); allocates a per-tenant `CI-000001` number. |
| GET | `/api/assets/{id}` | CI detail plus `linkedIncidents` (resolved with the caller's incident scope) and `linkedTotal` (`app:tiny_tickets:assets.view`/`app:tiny_tickets:assets.manage` in scope, owner, or `app:tiny_tickets:ci.updateAny` token). |
| PATCH | `/api/assets/{id}` | Partial update of a non-decommissioned CI (`app:tiny_tickets:assets.manage` in scope or `app:tiny_tickets:ci.updateAny` token); changing type clears non-applicable fields. |
| POST | `/api/assets/{id}/decommission` | Retire a CI with `{reason}` (`app:tiny_tickets:assets.manage` in scope; discovery tokens cannot decommission); `409 asset_in_use` while open incidents are linked, `409 asset_decommissioned` for edits. |
| POST | `/api/assets/{id}/reactivate` | Return a decommissioned CI to `active` and clear the decommission record (`app:tiny_tickets:assets.manage` in scope). |
| GET | `/api/groups` | List tenant support groups (`app:tiny_tickets:tickets.update` or `core:admin.groups`). |
| POST | `/api/groups` | Create group (`core:admin.groups`). |
| PATCH | `/api/groups/{id}` | Update group (`core:admin.groups`). |
| DELETE | `/api/groups/{id}` | Deactivate group (`core:admin.groups`). |
| GET | `/api/users/lookup?search=...` | Active tenant contact lookup for requester autocomplete (staff/on-behalf permissions). |
| GET | `/api/users/{id}/contact` | Tenant contact card data for a user (job title, email, phone, location, groups, roles). |
| GET | `/api/users` | List tenant users (`core:admin.users`) with scoped assignments and token metadata (never hashes/passwords). |
| POST | `/api/users` | Create a tenant user (`core:admin.users`; assignments scoped tenant/queue/ci) or, when core:master_administrator or core:platform_administrator is assigned by a platform administrator, a control-plane account (`tenantId: null`, local interactive only). Supports `accountType: person|service`, `apiOnly`, `authSource: local|ldap`, `externalId`; all tenant accounts in an LDAP tenant must come from the directory. |
| PATCH | `/api/users/{id}` | Update user roles/assignments, groups, account type/api-only flag, profile/password (`core:admin.users`; privileged role changes platform-admin only; self role/assignment changes forbidden; service/api-only accounts cannot set a password). |
| DELETE | `/api/users/{id}` | Deactivate user (`core:admin.users`). |
| GET | `/api/users/{id}/tokens` | List API token metadata for self or a managed user (`core:admin.users`). |
| POST | `/api/users/{id}/tokens` | Create token `{name, type}`: `full`, `mail_gateway`, `sale_sail_inbound`, `sale_sail_mail_gateway`, `ci_register`, `ci_register_update`; returns plaintext token once. |
| DELETE | `/api/users/{id}/tokens/{tokenId}` | Revoke an API token. |
| GET | `/api/routing-rules` | List tenant rules (`admin.routing`). |
| POST | `/api/routing-rules` | Create rule (`admin.routing`). |
| POST | `/api/routing-rules/test` | Preview matching rule for hypothetical values; mutates nothing (`admin.routing`). |
| PATCH | `/api/routing-rules/{id}` | Update rule (`admin.routing`). |
| DELETE | `/api/routing-rules/{id}` | Delete rule (`admin.routing`). |
| GET | `/api/control/tenants` | Platform control-plane tenant registry (master only; rejected with `403 realm_mismatch` in a tenant realm). |
| POST | `/api/control/tenants` | Create tenant with domains/branding/initial tenant administrator handover (master only). |
| PATCH | `/api/control/tenants/{id}` | Update tenant control record (master only). |
| POST | `/api/control/tenants/{id}/delete` | Permanently delete a tenant and purge its volume/blobs/users (master only, `confirmSlug`). |
| POST | `/api/control/tenants/{id}/backup` | Portable whole-tenant backup package with SHA-256 checksum (master or own tenant admin). |
| POST | `/api/control/tenants/restore` | Restore a backup package into a fresh tenant volume (master only; optional storage profile/admin handover). |
| GET/PUT | `/api/control/tenants/{id}/storage` | Read public storage profile summary / configure per-tenant volume and blob storage (master only; credentials write-only). |
| POST | `/api/control/tenants/{id}/storage/test` | Probe candidate tenant storage profile without saving. |
| GET/PUT | `/api/tenants/{id}/storage` | Tenant administrator storage profile for own tenant (`core:admin.storage`); same write-only/confirm-reset rules. |
| POST | `/api/tenants/{id}/storage/test` | Test own tenant storage connection. |
| GET | `/api/tenants` | Master admin sees all tenants; a user with `core:admin.tenant` sees only their own. |
| POST | `/api/tenants` | Create tenant (platform administrator). |
| PATCH | `/api/tenants/{id}` | Update tenant (platform administrator, or `core:admin.tenant` for an assigned tenant). |
| POST | `/api/tenants/{id}/delete` | Permanently delete a tenant and cascade-purge all tenant data, blobs, cold archives, app bindings and jobs (`platform administrator`, requires `confirmSlug`). |
| POST | `/api/tenants/{id}/backup` | Portable whole-tenant backup package (master or own tenant admin). |
| POST | `/api/tenants/demo` | Create the sample demo tenant (compatibility `master administrator`; one generated demo tenant at a time). |
| GET | `/api/tenants/{id}/export` | Export tenant bundle (`mode=blueprint|full`, `attachments=0|1`); master or own tenant admin; secrets excluded. |
| POST | `/api/tenants/{id}/import` | Merge-import bundle into a tenant (master only; `dryRun`, `includeUsers`, `includeTransactions`). |
| POST | `/api/tenants/clone` | Clone bundle into a new tenant with rollback on failure (master only; `name`, `slug`, `dryRun`, options). |
| GET/PUT | `/api/tenants/{id}/directory` | Read sanitized / save LDAP-AD connection (`PUT` platform administrator with tenant grant, compatibility master or `core:admin.auth` for assigned tenant; bind password encrypted at rest). |
| PUT | `/api/tenants/{id}/directory/role-mappings` | Save AD/LDAP group -> tenant role mappings (`roleMappings`); platform principals with a tenant grant, compatibility masters, or assigned tenant administrators; privileged roles rejected. |
| POST | `/api/tenants/{id}/directory/test` | Test LDAP bind/search with supplied or saved config (platform principal with tenant grant, compatibility master, or `core:admin.auth` for assigned tenant). |
| POST | `/api/tenants/{id}/directory/sync-groups` | Refresh directory groups, profile fields and mapped roles for active LDAP/AD users; master or tenant administrators; records per-user sync timestamp/error. |
| GET | `/api/directory/users?search=...` | Search the tenant directory for provisioning (platform principal with tenant grant, compatibility master, or `core:admin.users` when an enabled directory exists). |
| GET/POST/PATCH | `/api/mail-queues` / `/api/mail-queues/{id}` | Manage tenant mail queues with 1:1 mailbox email (`core:admin.mail`; list/create/update). |
| GET | `/api/mail-agents` | Agent heartbeat records for the active tenant (`core:admin.mail`/`core:admin.notifications`). |
| GET | `/api/agent/mail/queues` | Message-gateway view of tenant mail queues (`core:mail.agent` bearer token). |
| POST | `/api/agent/mail/lease` | Atomically lease queued messages for `{accountEmails, limit?, leaseSeconds?}` (`core:mail.agent`). |
| POST | `/api/agent/mail/messages/{id}/ack` | Mark leased message sent `{leaseToken, transport?}` (`core:mail.agent`). |
| POST | `/api/agent/mail/messages/{id}/fail` | Mark leased message failed `{leaseToken, error, transport?}` (`core:mail.agent`). |
| POST | `/api/agent/mail/bounce` | Report DSN bounce by `{messageId, recipient?, diagnostic?}`; marks matching outbox message failed (`core:mail.agent`). |
| POST | `/api/agent/mail/heartbeat` | Record agent heartbeat `{agentName, version?, accounts?, lastError?}` (`core:mail.agent`). |
| POST | `/api/agent/mail/inbound` | Skeleton inbound reply submission; only appends requester public replies matching notification Message-ID refs (`core:mail.agent`). |
| GET | `/api/notifications` | Outbox list with masked recipients; query `offset`, `limit`, `sort`, `order`, `search` (`core:admin.notifications`). |
| POST | `/api/notifications/{id}/retry` | Requeue a non-sent outbox message (`queued`) for agent delivery (`core:admin.notifications`). |
| GET | `/api/me/notifications` | Current user's in-app inbox in the active tenant, newest first; query `limit` (default 10, max 50); returns `{items, total, unreadCount}` (authenticated user, no admin permission). |
| POST | `/api/me/notifications/{id}/read` | Mark one own notification read; cross-user/cross-tenant/missing ids return `404 user_notification_not_found`; read-only returns `403 read_only`. |
| POST | `/api/me/notifications/read-all` | Mark all own notifications read; returns `{updated, unreadCount}`; read-only returns `403 read_only`. |
| GET | `/api/webhooks` | Integrations overview: webhook subscriptions, event catalog, recent deliveries and signing protocol settings (`core:admin.integrations`). |
| GET/POST/PATCH/DELETE | `/api/webhooks/subscriptions` / `/api/webhooks/subscriptions/{id}` | Tenant webhook subscription CRUD/test ping; signing secrets are write-only/encrypted and never returned; URLs pass SSRF validation. |
| POST | `/api/webhooks/subscriptions/{id}/test` | Queue a signed test ping delivery for the worker (`webhook.test`). |
| GET | `/api/webhooks/deliveries` | Delivery log with filters (`subscriptionId`, `eventId`, `status`, pagination). |
| POST | `/api/webhooks/deliveries/{id}/retry` | Requeue a failed/dead-letter delivery with a new job generation. |
| GET | `/api/webhooks/events` | Read tenant domain events (`type`, `since`, `until`, pagination); also callable with scoped `integration` API token (`core:integration_client`, `core:events.read`). |
| POST | `/api/webhooks/events/{eventId}/replay` | Queue new delivery for an event to matching active subscriptions or a selected `subscriptionId`. |
| GET | `/api/data-admin/catalog` | Shared core data-administration catalogue: contributed resources, action/endpoint descriptors, option-list descriptors with allowed actions, and effective manage/submit/approve permissions (`core:data.manage`/`core:data.approve` or contributed resource/list permissions). |
| GET | `/api/data-changes` | List core maker-checker approval requests contributed by resource descriptors (own requests for submitters, all for approvers; `DataAdminRegistry::matchAction` decides which mutations stage). |
| POST | `/api/data-changes/{id}/approve`, `/api/data-changes/{id}/reject` | Approve/apply or reject (reason required) a staged data-management change (`core:data.approve`/legacy `app:tiny_tickets:data.approve`/Data Manager/master). |
| GET | `/api/data-management-log` | Append-only tenant traceability log for submitted, approved, rejected and directly applied mutations of contributed data-admin resources (`core:data.manage`/`core:data.approve`+legacy perms/master). |
| GET | `/api/governance/lifecycle` | Governance data lifecycle overview: provider-described policies/revision, active/archived counts, cross-app stage-1 entries and drawer packages, pending destruction, reviews, approvals, stage-2 entries/tombstones, storage provider, legal holds and recent ledger (`core:governance.view`/`manage`). |
| PATCH | `/api/governance/lifecycle/policies/{objectType}` | Update a tenant retention policy for any registered provider object type (`enabled`, `ageDays` 1-3650, `stage1RetainDays`, `stage1Next` incl. `review`/`anonymize`, `stage2RetainDays`, `stage2Next` incl. `review`/`anonymize`, `expireMode` incl. `anonymize`; increments policy revision) (`core:governance.manage`). |
| POST | `/api/governance/lifecycle/run` | Preview or apply archive sweeps including stage-1 moves, stage-2 cold storage, retention-snapshot expiry and legal-hold checks (`{dryRun, objectTypes?}`, `core:governance.manage`). |
| POST | `/api/governance/lifecycle/drawers/{id}/restore` | Verify and restore a stage-1 near-line Doc Drawer package to archived read-only state (`core:governance.manage`). |
| POST | `/api/governance/lifecycle/stage1/{objectType}/{id}/restore` | Verify and restore a cross-app stage-1 provider entry from near-line storage to production (`{dryRun?}`, `core:governance.manage`). |
| POST | `/api/governance/lifecycle/stage2/{id}/restore` | Verify a stage-2 cold package and restore it to stage 1 first; production restore remains a separate action (`{dryRun?}`, `core:governance.manage`). |
| GET/POST | `/api/governance/lifecycle/approvals` | List lifecycle approval requests / request four-eyes early expiry, early anonymisation, hold override or hold release with a mandatory reason (`core:governance.manage`). |
| POST | `/api/governance/lifecycle/approvals/{id}/decision` | Approve or reject a pending lifecycle request (`{decision: approve\|reject, note}`; rejection needs a note; requester cannot approve own request; `core:governance.approve`/`manage`). |
| POST | `/api/governance/lifecycle/holds` | Create a legal/retention hold on all/one object type or record id and/or subject email/name with reason/reference (`core:governance.manage`). |
| POST | `/api/governance/lifecycle/holds/{id}/release` | Release an active hold with mandatory reason (`core:governance.manage`). |
| GET | `/api/governance/compliance` | Governance compliance overview: frameworks, templates, settings, scoped assessments/inbox/review queue, findings, schedules, service dossiers (`core:governance.view`/assigned respondent). |
| PATCH | `/api/governance/compliance/settings` | Activate/deactivate optional tenant frameworks (`core:governance.manage`). |
| GET | `/api/governance/compliance/mappings` | Cross-framework mapping packs (`frameworkId`, `ref`) with active-pack flags, including 2013->2022 migration mappings and comprehensive NIS2/NIST/BSI/future-pack crosswalks. |
| GET/POST | `/api/governance/compliance/templates` | List frameworks/templates or create a custom template; `POST .../templates/{id}/versions` adds an immutable custom version (`core:governance.manage`). |
| GET/POST | `/api/governance/compliance/assessments` | List scoped assessment cycles or create a cycle with subject/owner snapshot (`core:governance.manage`). |
| GET | `/api/governance/compliance/assessments/{id}` | Assessment detail with template version, answers, risk score, events, findings, evidence links and capabilities (scoped). |
| PATCH | `/api/governance/compliance/assessments/{id}/answers` | Save/validate draft or changes-requested answers (`core:governance.respond`/assignee/service owner). |
| POST | `/api/governance/compliance/assessments/{id}/submit` | Validate required answers, seal immutable evidence snapshot in restricted GOV Doc Drawer, create screening branches; blocked if Doc Drawer disabled (`409 governance_evidence_unavailable`). |
| POST | `/api/governance/compliance/assessments/{id}/review` | Start review, request changes, reject or approve (publishes evidence manifest; high residual risk requires `core:governance.approve`; strict four-eyes blocks self-approval). |
| POST | `/api/governance/compliance/assessments/{id}/migrate-2022` | Create an ISO/IEC 27001:2022 draft from a 2013/27002 assessment using the migration mapping pack (2022 pack must be active; `core:governance.manage`). |
| POST | `/api/governance/compliance/assessments/{id}/withdraw`, `/extend`, `/assign`, `/evidence` | Withdraw with note, extend deadline with reason, reassign respondent (snapshots unchanged) or upload evidence file into GOV Drawer storage. |
| GET/POST | `/api/governance/compliance/obligations` | List merged tenant obligation register (scoped for evidence owners) / create custom obligation with regulator, recurrence, evidence owner, service applicability and notification clocks (`core:governance.manage` or `core:governance.risk.manage`). |
| PATCH/DELETE | `/api/governance/compliance/obligations/{id}` | Update/override baseline or custom obligation / delete custom or reset baseline override (`core:governance.manage` or `core:governance.risk.manage`). |
| POST | `/api/governance/compliance/obligations/{id}/acknowledge` | Evidence owner or risk/governance manager records obligation evidence status/notes with timestamp and audit. |
| GET | `/api/governance/compliance/obligations/{id}/clocks?detectedAt=` | Compute tenant-configured breach/notification clock due timestamps from a detection anchor. |
| GET/POST/PATCH | `/api/governance/compliance/findings` / `/{id}` | Scoped findings/risks list, create and update with owner/due/treatment/status; accepting high risks/exceptions requires `core:governance.approve`; `POST .../findings/{id}/improvement-action` promotes to an idempotent linked improvement action; `POST .../findings/{id}/task` creates a workflow checklist task under the `governance_finding` parent. |
| GET/POST/PATCH | `/api/governance/compliance/schedules` / `/{id}`, `POST .../schedules/run` | Manage assessment schedules and run due cycles idempotently; interval defaults from template `defaultIntervalMonths`, date-only due values use 09:00 tenant-local time; run queues deduped outbox due-soon reminders/overdue escalations (references only). |
| GET/POST | `/api/governance/compliance/schedules/presets` / `/{id}/apply` | List schedule presets / apply the yearly service-owner checklist bundle (pre-PIA, CIA, ITIL 4) idempotently for a service or application. |
| GET | `/api/governance/compliance/services` / `/{id}` | Service compliance dossier list/detail (governance viewers or current service owner). |
| GET | `/api/governance/compliance/services/{id}/management-review-pack` and `/pdf` | Formal management review pack JSON with SHA-256 integrity hash / printable PDF export (governance viewers or current service owner). |
| GET | `/api/governance/compliance/evidence/{id}` and `/bundle` | Verify an approved evidence manifest or download the verifiable JSON bundle; `/api/governance/compliance/audit` lists compliance-scoped audit events. |
| GET | `/api/governance/audit` | Unified Governance audit/evidence ledger: searchable/filterable events from lifecycle, compliance, privacy, data-management, app grant/credential and connector audit sources plus retention KPIs, compliance exceptions and cross-app evidence index (`core:governance.view`/`manage`/`risk.manage`/`review`/`approve`/`audit`). |
| GET | `/api/governance/audit/export` | Filtered JSON audit bundle with SHA-256 integrity hash (`format=json`) or CSV events/evidence export (`format=csv&entity=events|evidence`). |
| GET/POST/PATCH/DELETE | `/api/categories` / `/api/categories/{id}` | Tenant custom categories per object type; base catalogue immutable (`admin.categories`). |
| GET/POST/PATCH/DELETE | `/api/lists` / `/api/lists/{listKey}/{id}` | Shared core tenant option lists contributed by built-ins/plugins (Tiny Tickets contributes asset locations, service hours, availability targets, vendors, operating systems, environments, service catalogue and categories); base entries immutable; per-list actions/fields/permissions enforced from `DataAdminContributorInterface` descriptors. |
| GET/POST | `/api/provider/v1/{provider}/handshake`, `/api/provider/v1/{provider}/{operation}` | Versioned install-to-install provider API v1 (`ProviderOperationController`/`ProviderApiContract`): vendor media type (`application/vnd.tiny-tickets.provider.v1+json`), version header/Accept/path negotiation (`406 provider_api_version_unsupported`), standard envelopes/pagination/correlation, `X-Idempotency-Key` gateway replay/conflict (`409 idempotency_conflict`), optional `If-Match`/`expectedVersion` preconditions (`412 provider_version_conflict`), peer-bound delegated token/trust/scope/grant/actorless checks and handshake install/version/operations metadata. Legacy `/api/apps/{provider}/{operation}` and portal aliases remain v1-compatible. |
| GET/POST/PATCH/DELETE | `/api/federation/identity`, `/api/federation/peers`, `/api/federation/peers/{id}`, `/api/federation/peers/{id}/{handshake,rotate-credential,revoke-credential,call}` | Connected-installation peer registry/trust lifecycle (tenant admin `core:federation.manage`): sanitized peer metadata, encrypted outbound credentials, inbound actorless credential bootstrap/rotation (secret shown once), disable/revoke/delete, health handshake/version+identity+clock-skew checks and admin initiated peer calls. |
| GET/POST/DELETE | `/api/federation/external-references`, `/api/federation/external-references/{id}`, `/api/federation/external-references/{id}/refresh` | Generic tenant-scoped cross-install external references with opaque remote IDs, bounded secret-free cached projections, natural-key idempotent link/unlink, refresh via outbound peers (stale cache preserved on failure/`404 external_reference_remote_not_found`) and audit metadata. |
| GET/POST | `/api/auth/identity/providers`, `/api/auth/identity/exchange` | Public tenant-aware trusted external OIDC identity provider discovery (sanitized metadata only) and sessionless user-delegated assertion exchange: verifies HS256/RS256 signed assertions (issuer/audience/azp/expiry/freshness), replay protection, no bearer/app-token chaining, maps/JIT-provisions tenant users with non-admin roles and issues short-lived delegated `ttapp_...` tokens subject to current grants/scopes/actor policies and optional connected-peer ceilings; no PHP session/tokens in responses; provider secrets never exposed. |
| GET | `/api/health/live`, `/api/health/ready` | Public multi-node HA liveness (always 200 process view) and readiness (200 ready / 503 with control-plane, shared session, shared blob, app-secret, PostgreSQL tenant-storage and draining checks; non-health requests return `503 ha_not_ready` on not-ready HA nodes). |
| GET | `/api/standalone/apps/{appId}/bootstrap`, `/api/standalone/apps/{appId}/health` | Public tenant-aware standalone app deployment contract (manifest frontend.standalone/locales/CSP/build, tenant branding/OIDC public readiness, provider API v1 + registry-derived operation descriptors, auth endpoints/TTLs) and health/enablement status; no secrets/tokens. |
| GET/POST | `/api/auth/standalone/start`, `/api/auth/standalone/token`, `/api/auth/standalone/refresh`, `/api/auth/standalone/revoke` | Sessionless standalone app OIDC authorization-code + PKCE S256 flow: start tenant IdP login, exchange one-time hashed app code for delegated `ttapp_` token + rotating hashed refresh token, rotate/replay-protected refresh with live user/app/grant checks, and revoke refresh token; read-only rejects writes (`403 read_only`), audit events contain no raw tokens/codes/secrets. |
| GET/POST | `/api/attachments` | List attachments for an accessible `entityType`/`entityId`; multipart upload with `file`, `entityType`, `entityId`, optional `description`. |
| GET | `/api/attachments/{id}/download` | Authenticated, integrity-checked attachment download with safe attachment headers. |
| DELETE | `/api/attachments/{id}` | Delete an attachment (uploader or parent-record manager). |
| GET/PATCH | `/api/sla-levels` / `/api/sla-levels/{id}` | Tenant SLA matrix by criticality/environment; list read, edit `admin.sla`. |
| GET/POST/PATCH/DELETE | `/api/sla-calendars`, `/api/sla-calendars/{id}` | List, create, update and delete tenant SLA business calendars with working intervals, timezone, holidays and group/CI/contract assignments (`data.manage` / `data.approve` for writes). |
| GET/PATCH | `/api/sla-policy` | Read/update tenant SLA policy (pause statuses, service-request and change target maps, near-breach percent) (`data.manage` / `data.approve` for writes). |
| GET | `/api/sla-alerts` | Idempotent near-breach/breach escalation alert log and counts (`data.manage`, `data.approve` or `reports.view`). |
| GET/POST | `/api/problems` | Grouped problem overview (`open`, `knownErrors`, `past`, `counts`) / create problem. |
| GET/PATCH | `/api/problems/{id}` | Problem detail/edit (`app:tiny_tickets:problems.manage`). |
| POST | `/api/problems/{id}/transition` | Problem action: `investigate`, `known_error` (workaround required), `resolve` (rootCause + resolutionNotes), `close` (`app:tiny_tickets:problems.close`), `reopen`, `cancel`. |
| GET/POST | `/api/service-requests` | Scoped service request list/catalogue / create request. |
| GET | `/api/service-requests/{id}` | Service request detail and timeline. |
| POST | `/api/service-requests/{id}/action` | `approve`/`reject` (`app:tiny_tickets:service_requests.approve`), `start`, `fulfill`, `cancel`, `reopen`. |
| GET/POST | `/api/knowledge` | Knowledge overview with relevance search and filters (`search`, `status`, `category`, `audience`, `tag`, `assetId`, `mine`, `reviewStatus`), plus helpfulness/review counts / create draft article with owner and review cadence (`ownerId`, `reviewIntervalDays`, default internal audience). |
| GET/PATCH | `/api/knowledge/{id}` | Article detail (body, events, linked incident count, helpfulness summary/comments and public feedback token for published end-user articles) / update (manage permissions; snapshots version). |
| POST | `/api/knowledge/{id}/action` | `submit_review`, `publish` (`app:tiny_tickets:knowledge.publish`), `archive` (`app:tiny_tickets:knowledge.archive`), `reopen`/`mark_reviewed` (manage). |
| GET/POST | `/api/knowledge/{id}/feedback` | Helpfulness summary (staff comments for managers) / submit one helpful/not-helpful vote with optional comment (`409 knowledge_feedback_exists` on duplicate). |
| GET | `/api/knowledge/{id}/versions` | Immutable article version snapshots (staff view-history capabilities; `app:tiny_tickets:knowledge.viewAll`/manage/publish/archive). |
| POST | `/api/knowledge/{id}/versions/{version}/restore` | Restore version content as a new draft (manage permission; snapshots new `restored` version and audit event). |
| GET | `/api/knowledge/suggestions` | Ranked published knowledge suggestions for incident logging/resolution (`ticketId` or title/description/category/subcategory/assetIds/tags); visibility and tenant scoped. |
| GET/POST | `/api/public/knowledge-feedback/{token}` | Public tokenised feedback page API: view published end-user article/feedback status and submit one vote per signed expiring token (no login required). |
| GET | `/api/reports/service-owner` | Owner report: owned CIs/services, CMDB health, SLO current-vs-last-year trends, KCS gaps and backlog. |
| GET | `/api/changes/calendar?from=YYYY-MM-DD&to=YYYY-MM-DD` | Nearby changes for change calendar/day view (`app:tiny_tickets:changes.viewAll`). |
| POST | `/api/privacy/unsubscribe` | Public (session + CSRF still required); body `{token}`; withdraws email updates for the incident. |
| GET | `/api/privacy/request-options` | Public privacy request policy, contacts and request types for `tenant=<slug>`. |
| POST | `/api/privacy/requests` | Public privacy request intake (honeypot + rate limiting); generic acknowledgement and signed email link. |
| GET | `/api/privacy/requests/status` | Signed-token requester status (redacted, no personal data before verification). |
| POST | `/api/privacy/requests/verify` | Verify requester email with signed token. |
| GET | `/api/privacy/requests/export` | Signed short-lived requester export download. |
| GET/PATCH | `/api/governance/privacy/requests`, `/api/governance/privacy/requests/{id}` | Governance privacy handler queue/detail, provider coverage and lifecycle actions (`core:governance.privacy.manage`). |
| POST | `/api/governance/privacy/requests/{id}/verify` | Manual identity verification by a privacy handler. |
| POST/GET | `/api/governance/privacy/requests/{id}/export` | Prepare/review or download a cross-app subject export bundle for staff review. |
| POST | `/api/governance/privacy/requests/{id}/erasure/preview` | Preview cross-app erasure scope and linked legal holds. |
| POST | `/api/governance/privacy/requests/{id}/erasure/execute` | Confirmed cross-app erasure/anonymisation with mandatory override reason when legal holds apply. |
| GET | `/api/governance/privacy/requests/{id}/links` | Cross-app linked data preview by provider. |
| GET/POST/PATCH/DELETE | `/api/skywriter/overview`, `/api/skywriter/sites`, `/api/skywriter/sites/{id}`, `/api/skywriter/clusters`, `/api/skywriter/clusters/{id}`, `/api/skywriter/hosts`, `/api/skywriter/hosts/{id}`, `/api/skywriter/host-images`, `/api/skywriter/host-images/{id}`, `/api/skywriter/host-configs`, `/api/skywriter/host-configs/{id}`, `/api/skywriter/storage-clusters`, `/api/skywriter/storage-clusters/{id}`, `/api/skywriter/storage-pools`, `/api/skywriter/storage-pools/{id}`, `/api/skywriter/fabric-profiles`, `/api/skywriter/fabric-profiles/{id}`, `/api/skywriter/networks`, `/api/skywriter/networks/{id}`, `/api/skywriter/subnets`, `/api/skywriter/subnets/{id}`, `/api/skywriter/volumes`, `/api/skywriter/volumes/{id}`, `/api/skywriter/snapshots`, `/api/skywriter/snapshots/{id}`, `/api/skywriter/quotas`, `/api/skywriter/quotas/{id}`, `/api/skywriter/ip-allocations`, `/api/skywriter/ip-allocations/{id}`, `/api/skywriter/network-acls`, `/api/skywriter/network-acls/{id}`, `/api/skywriter/operations`, `/api/skywriter/operations/{id}`, `/api/skywriter/operations/{id}/cancel`, `/api/skywriter/operations/{id}/retry`, `/api/skywriter/observations`, `/api/skywriter/observations/{id}`, `/api/skywriter/audit-log`, `/api/skywriter/provider/health`, `/api/skywriter/provider/capabilities`, `/api/skywriter/settings` | Skywriter stage 1 authoring/control API: platform fleet sites, clusters, KVM hosts (nullable validated `ilaRef` ILA pointer, lifecycle transitions, observed separation), host images/configurations, storage clusters/pools, fabric profiles, networks and subnets (platform-scoped mutation; redacted tenant read projections), tenant volumes/snapshots/quotas/IP allocations/network ACLs, tenant operations/observed projections/audit log, provider health/capabilities and typed settings; provider capabilities report the single evolving contract `providerApiVersion` (`v1-2026.12`) and bounded `supportedFeatures` (mismatch `502 provider_version_incompatible`, unsupported required feature `502 provider_feature_unsupported`), and `skywriter` metadata exposes the M2 vocabularies; plugin enablement and object policies apply. |
| GET/POST/PATCH/DELETE | `/api/skywriter/vm-specs`, `/api/skywriter/vm-specs/{id}`, `/api/skywriter/vm-pools`, `/api/skywriter/vm-pools/{id}`, `/api/skywriter/isos`, `/api/skywriter/isos/{id}`, `/api/skywriter/templates`, `/api/skywriter/templates/{id}`, `/api/skywriter/virtual-machines`, `/api/skywriter/virtual-machines/{id}`, `/api/skywriter/console-sessions`, `/api/skywriter/console-sessions/{id}` | Tenant-scoped Skywriter VM shell intent: validated VM specs/templates/pools, ISO metadata, virtual machines (`pending → defined → running → stopped → error → deleting → deleted`, desired/observed separation, quotas, placement/config validation), and console session metadata; console sessions are operational-only (token hashes stored, never exported/returned). |
| POST/GET | `/api/skywriter/operations/{id}/approval`, `/api/skywriter/operations/{id}/lease`, `/api/skywriter/leases`, `/api/skywriter/leases/{id}`, `/api/skywriter/leases/{id}/renew`, `/api/skywriter/leases/{id}/release` | Shared-approval decisions for gated Skywriter operations (four-eyes enforced by `ApprovalService`; `approval_required`/`approval_not_approved`/`approval_mismatch` codes), plus epoch-fenced operation leases: acquire returns a one-time lease token (hash stored only), renew/release require authorization/token, and provider operation callbacks validate lease id/token/epoch/expiry (`lease_expired`/`stale_epoch`/`lease_token_invalid`/`lease_mismatch`). |
| GET | `/api/skywriter/usage`, `/api/skywriter/usage/{id}` | Read-only Skywriter usage summaries: bounded rollup items with `projectId`, `siteId`, `resourceType`, `resourceId`, `metric`, `source`, `periodStart`/`periodEnd`, `search`, `limit` (max 500)/`offset`/`page` filters; response includes `total`, `hasMore`, grouped `totals`, disabled billing status/options and permissions; single rollup detail by id; tenant-scoped read permission `app:skywriter:view` (`skywriter_usage` object policy). |
| GET/POST/PATCH/DELETE | `/api/skywriter/secret-refs`, `/api/skywriter/secret-refs/{id}` | Metadata-only Skywriter secret references: provider (`openbao`/`vault`/`docker_secret`/`kubernetes_secret`/`dev_file`), purpose, scope, non-secret `path`/`key`/optional `version`, optional site/host links, rotation/expiry/resolution metadata; secret-like inputs and PEM private keys are rejected (`422 validation_failed`, field `secretValue`), responses report `hasValue=false`/`valueStored=false`/`resolutionStatus`, platform/site/host scopes require platform secret-admin authority, non-managers get redacted locator projections (`redactedFields`) and viewer search cannot probe redacted locators; DELETE deactivates idempotently and writes audit/event metadata without locators or values. |
| POST/DELETE | `/api/skywriter/virtual-machines/{id}/{start,stop,restart,clone,snapshot,console,template}`, `/api/skywriter/virtual-machines/{id}/volumes`, `/api/skywriter/virtual-machines/{id}/volumes/{volumeId}`, `/api/skywriter/virtual-machines/{id}/networks`, `/api/skywriter/virtual-machines/{id}/networks/{networkId}`, `/api/skywriter/templates/{id}/clone`, `/api/skywriter/console-sessions/{id}/{start,end}` | VM lifecycle/configuration actions and console gateway hand-off contract: lifecycle/gate checks (`invalid_vm_transition`/`approval_required`), volume/network attach-detach, template conversion/clone, one-time console token minted by broker (returned once; only SHA-256 hash stored), gateway start validation of token/origin/expiry/replay (`console_token_invalid`/`console_origin_forbidden`/`console_token_expired`/`console_token_replayed`), and audit events for request/start/end. |
| POST | `/api/skywriter/volumes/{id}/clone`, `/api/skywriter/quotas/{id}/evaluate`, `/api/skywriter/ip-allocations/{id}/release` | Tenant-scoped storage/network actions: clone a volume (or snapshot via create-volume `sourceSnapshotId`), evaluate quota admission through the provider hook, and release an IP allocation; destructive in-use deletes require `force` plus `approvalRef` (`409 approval_required`/specific in-use conflict codes). |
| POST | `/api/skywriter/hosts/{id}/transition`, `/api/skywriter/hosts/{id}/enroll`, `/api/skywriter/hosts/{id}/reimage`, `/api/skywriter/hosts/{id}/retire` | Policy-gated host lifecycle actions (`invalid_host_transition` 409 on disallowed transitions; `approval_required` 409 when configured host gates require `approvalRef`); records desired generation/audit event and typed provider operation (`host.discover`/`host.enroll`/`host.provision`/`host.sync`/`host.reimage`/`host.retire`). |
| POST | `/api/skywriter/provider/observed`, `/api/skywriter/provider/operations`, `/api/skywriter/provider/plans`, `/api/skywriter/provider/usage`, `/api/skywriter/provider/heartbeat` | Actorless `ttapp_...` provider callback endpoints scoped to `provider.observed` / `provider.operations` / `provider.plans` / `provider.usage` / `provider.heartbeat`; require tenant self-grant, `X-Idempotency-Key` (replay/conflict handling), bounded/sanitized payloads and produce secret-free receipts/observations/plan-progress/audit events. Operation/plan progress callbacks validate plan/step/lease/epoch/desiredGeneration fencing and reject stale/duplicate/out-of-order state. |
| GET/POST | `/api/skywriter/plans`, `/api/skywriter/plans/preview`, `/api/skywriter/plans/{id}`, `/api/skywriter/plans/{id}/{approval,pause,resume,cancel,retry,rollback}` | Durable tenant-scoped multi-step Skywriter plans (`SkywriterPlanDTO`/`SkywriterPlanStepDTO`, operational-only `skywriter_plans.json`): data-driven types/step kinds, DAG dependency/cycle and target/maintenance-window validation, provider `plans` feature gate, side-effect-free `dryRun`/preview with ordered steps/risks/side effects, shared approval parent `skywriter_plan`, plan lease/epoch fencing, deterministic step operations/idempotency keys, durable `skywriter_plan_advance` job timeout/resume, pause/resume/cancel/retry/rollback with explicit compensation steps, and `plan.*`/`plan.step_*` audit/events. Plans are excluded from tenant exports and purged on deletion; read-only rejects mutations while allowing preview/read. |


Successful creates return `201`. Setup must be complete before authenticated endpoints; common error codes include `setup_required` (428), `validation_failed` (422), `invalid_credentials` / `unauthorized` / `invalid_basic_credentials` / `basic_credentials_missing` (401), `forbidden` / `cannot_approve_own_change` (403), `csrf_failed` (403), `login_throttled` (429), `version_conflict` (409), `already_sent` (409), `ticket_cancelled` (409), `asset_in_use` / `asset_decommissioned` / `already_decommissioned` / `asset_not_decommissioned` / `lease_mismatch` (409), `change_collision` / `change_not_editable` / `change_not_submittable` / `change_not_pending_approval` / `change_not_approved` / `change_not_in_progress` / `change_not_cancellable` (409), `ticket_not_found` / `asset_not_found` / `change_not_found` / `mail_queue_not_found` / `message_not_found` / `directory_not_configured` (404/409 as applicable) and `server_error` (500).

The generated OpenAPI contract at `openapi.json` is the canonical path list; this document preserves human-readable endpoint notes that were moved from README during #75.
