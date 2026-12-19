# Sale Sail - built-in sales CRM app

Sale Sail is a built-in, tenant-toggleable **plugin/app** (`sale_sail`) in the platform manifest (`config/plugins.json`). It reimplements the core Salesforce-style CRM flow in a small package: isolated prospect companies, contacts, leads and opportunities; activities; a checklist-driven cold-call-to-sale assistant; reports; inbound email capture; and a deliberate transfer path for qualified leads into Tiny Tickets customers, contacts and draft contracts. It does not replace or duplicate Tiny Tickets customer ownership: prospects stay isolated in Sale Sail until someone transfers them.

## Packaging and ownership

- Manifest app id `sale_sail`, label/brand **Sale Sail**, rail icon `bi-briefcase-fill`, short label `SS`, entry route `/sale-sail`, primary action **New lead** (`/sale-sail?new=1`), sidebar note "CRM pipeline and cold-call assistant".
- Owns backend module `sale_sail` (`SaleSailModule`, routes under `/api/sale-sail`) and frontend module `sale-sail` (`#/sale-sail`), with API prefix `/api/sale-sail`.
- Manifest exposes scopes `leads:read`, `leads:write`, `opportunities:read`, `opportunities:write` and requests Tiny Tickets scopes `customers:read`, `customers:write`, `contracts:read`, `contracts:write`.
- Toggleable per tenant through **Administration -> Apps & plugins** (`workspace_plugins.json`); disabling Sale Sail hides its rail entry/routes/metadata and gates `/api/sale-sail` with `403 plugin_disabled`. When a tenant has no explicit plugin setting, Sale Sail is auto-enabled if any of its five tenant data files exists; the demo tenant enables it explicitly.
- Owns five tenant JSON documents through `JsonSaleSailRepository` (`SaleSailRepositoryInterface`): `sale_sail_companies.json`, `sale_sail_contacts.json`, `sale_sail_leads.json`, `sale_sail_opportunities.json` and `sale_sail_activities.json`.
- UI is assembled from data-driven form configs in `config/forms/sale_sail_*.json` and the 10-step assistant template in `config/itsm/sale_sail.json`. `SaleSailModule::contributeMeta()` publishes owner/company/contact/lead/opportunity/activity option lists (`saleSailOwners`, `saleSailCompanies`, `saleSailContacts`, `saleSailLeads`, `saleSailOpportunities`, `saleSailActivities`) for form `optionsSource` lookup.

## Permissions, grants and roles

- **Sale Sail permissions:** `app:sale_sail:view` (workspace lists/detail/customer view), `app:sale_sail:manage` (create/edit/delete leads, opportunities, prospect companies/contacts and activities; tick checklist steps), `app:sale_sail:transfer` (convert a fully checked lead into Tiny Tickets; also requires `manage`), `app:sale_sail:reports.view` (conversion/pipeline/checklist reports) and `app:sale_sail:inbound.receive` (post captured inbound email).
- **Sale Sail roles:**
  - `app:sale_sail:sales_rep` - `view`, `manage` plus the narrow Tiny Tickets provider read permission `app:tiny_tickets:customers.sale_sail.read`. Can work leads, checklists and activities but cannot transfer or view reports, and does not gain general Tiny Tickets Customers/Contracts UI access.
  - `app:sale_sail:sales_manager` - `view`, `manage`, `transfer`, `reports.view` plus narrow Tiny Tickets provider permissions `app:tiny_tickets:customers.sale_sail.read` and `app:tiny_tickets:customers.sale_sail.transfer` so qualified leads can create transferred organisations, contacts and draft contracts without broad customer/contract management rights.
  - `app:sale_sail:inbound_agent` - `inbound.receive` only (no view/manage access); intended for a service account with a dedicated `sale_sail_inbound` API token posting inbound CRM email.
- Tenant administrators and master administrators receive the Sale Sail permissions through their normal administrative roles.
- **Cross-app grants are not roles.** Sale Sail requests `customers:read`, `customers:write`, `contracts:read`, `contracts:write` from Tiny Tickets; Tiny Tickets exposes them and `AppGrantService` records/audits tenant consent (default = requested ∩ exposed until customised in **Administration -> Apps & plugins**). Revoking a scope makes the affected customer view or transfer fail with `403 app_grant_missing` and `details.missingScopes`.
- **Provider boundary:** `SaleSailService` depends on `SaleSailRepositoryInterface` plus `SaleSailCustomerApiClientInterface`; there are no direct Tiny Tickets repositories or services in the Sale Sail facade. `LocalSaleSailCustomerApiClient` forwards to `TinyTicketsCustomerApi` as the calling `sale_sail` app. Every provider call enforces the tenant grant first, then the acting user's own provider permissions (`app:tiny_tickets:customers.sale_sail.read` or normal Tiny Tickets view permissions for reads; `app:tiny_tickets:customers.sale_sail.transfer` or normal management permissions for transfers, with contract-write grant scope when a contract is requested). Missing actor permission returns `403 sale_sail_customer_forbidden`. Projections expose only safe customer/contact/contract fields and counts, and the narrow provider permissions do not open the normal Tiny Tickets Customers/Contracts pages.

## Checklist-driven cold-call-to-sale assistant

`config/itsm/sale_sail.json` defines ten ordered steps grouped into phases:

| Phase | Steps |
| --- | --- |
| Prepare | `research_company` (research company and likely needs), `find_decision_maker` (identify the decision maker and role) |
| Open | `confirm_person` (confirm you are speaking to the right person and ask permission), `state_reason` (state why you are calling in one sentence) |
| Discover | `ask_pain` (open question about current pain), `confirm_impact` (confirm impact and urgency) |
| Qualify | `qualify_bant` (confirm budget, authority and timeline), `agree_next_step` (agree a specific dated next step) |
| Advance | `send_recap` (send a recap email and log the call), `update_pipeline` (update the lead/opportunity and book follow-up) |

- Every lead and opportunity carries its own checklist state; the UI renders it as a phase-grouped progress card with hints, done/total/percent progress, "Next" marker on the first missing step, and an assistant prompt (e.g. "1 of 2 steps done. Next: ..."). Checking/unchecking steps calls `POST /api/sale-sail/leads/{id}/checklist/{itemId}` or `.../opportunities/{id}/checklist/{itemId}`. Unknown step ids fail validation.
- The lead **Convert & transfer** button stays disabled until every step is complete (and the user has `transfer`); the backend enforces the same rule again with `409 checklist_incomplete` and the missing step ids.
- Opportunities carry stage (`prospecting`, `qualification`, `proposal`, `negotiation`, `won`, `lost`), amount, currency, probability, expected close date, weighted amount and optional lost reason. Blank probability uses `stageProbabilities` defaults (10/25/50/75/100/0). Closed stages (`won`/`lost`) record `closedAt`. Currencies come from the configured currency list with a `sale_sail.json` default (`EUR`); overview and report pipeline totals are grouped by currency rather than summed across currencies.

## UI routes and API

Sidebar/page sections (`public/assets/js/pages/sale-sail.js`):

- `#/sale-sail` - pipeline **overview** with lead/open counts, open/weighted/won pipeline values, stage table, checklist completion, recent leads and recent activities; header **New lead** modal.
- `#/sale-sail/cold-calling` - focused **Cold calling** workbench: one due lead at a time (Previous/Next, no list), condensed contact/company/interest/notes/activity context, call outcome form (interest, notes, next step, rating; Log call, No answer, Not interested), callback scheduling with custom UTC datetime or quick +1h/+4h/+1 day buttons, plus CSV/JSON/vCard import. The queue is strictly owned by the signed-in user (`ownerId`); open leads with no contact yet or callbacks due are shown, future callbacks disappear until due, and when no due leads remain the page shows **Wait until** the earliest callback time (imminent callbacks within 15 minutes auto-refresh; longer waits use the header Refresh button) or an import empty state. Logging an outcome records a completed call activity and advances to the next due lead.
- `#/sale-sail/leads` and `#/sale-sail/leads/{id}` - filterable/searchable leads list and lead workspace. Lead detail shows contact/source/rating/value/next step, the assistant checklist, linked opportunities, activities with complete/delete/log actions, edit/delete, and the transfer modal.
- `#/sale-sail/pipeline` and `#/sale-sail/opportunities/{id}` - filterable/searchable opportunity pipeline and detail with shared checklist, activities, edit/delete.
- `#/sale-sail/companies` - isolated prospect companies and contacts CRUD (create/edit/delete with confirmation; converted records are immutable and show their Tiny Tickets link status).
- `#/sale-sail/activities` - all calls, emails, meetings, notes and tasks with complete/delete/log actions. Logging a call/email/meeting advances a `new` lead to `working` and records `lastContactAt`.
- `#/sale-sail/customers` - **read-only** Tiny Tickets organisations, contacts and contracts fetched through the cross-app grant, with a clear source note and grant error message when unavailable.
- `#/sale-sail/reports` - lead conversion by source, lead conversion rate, opportunity win rate, checklist completion and pipeline by stage (count/value/weighted). Requires `app:sale_sail:reports.view`; otherwise `403 sale_sail_reports_forbidden` and a clear panel error.

API prefix `/api/sale-sail`:

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/overview` | Counts, lead statuses, pipeline values/stages, checklist completion, recent leads/activities, template and UI capability flags. |
| GET | `/cold-calling` | Current user's due cold-calling queue (due callbacks + never-called open leads), scheduled/completed counts, `waitUntil` and server time. |
| POST | `/cold-calling/leads/{id}/outcome` | Save `{outcome: called\|no_answer\|callback\|not_interested, interest?, notes?, nextStep?, rating?, callbackAt?}` for an owned lead, log call activity and return updated lead + queue; callback requires a future `callbackAt`. |
| POST | `/cold-calling/import` | Multipart upload field `file` for CSV/JSON/vCard contacts (max 5 MB/5000 rows); creates/updates leads owned by the importing user and returns counts/row errors. |
| GET | `/checklist` | Configured checklist template. |
| GET/POST | `/leads` | List/filter/search leads (`status`, `search`) with status counts; create lead (auto-creates/finds isolated company and contact). |
| GET/PATCH/DELETE | `/leads/{id}` | Lead detail (checklist state, activities, opportunities, assistant prompt); update; delete (cascades lead activities; blocked once converted or while linked to opportunities). |
| POST | `/leads/{id}/checklist/{itemId}` | Set checklist step `{done: true|false}`. |
| POST | `/leads/{id}/transfer` | Convert a fully checked lead into Tiny Tickets; see below. |
| GET/POST | `/opportunities` | List/filter/search opportunities (`stage`, `search`) with stage counts; create. |
| GET/PATCH/DELETE | `/opportunities/{id}` | Opportunity detail/checklist state/activities; update; delete (cascades linked activities; blocked when it is a converted lead audit link). |
| POST | `/opportunities/{id}/checklist/{itemId}` | Set opportunity checklist step. |
| GET/POST | `/companies` | List/search isolated prospect companies with contact counts; create. |
| PATCH/DELETE | `/companies/{id}` | Update (blocked once converted: `409 sale_sail_company_converted`); delete only when no prospect contacts or leads are linked (`409 sale_sail_company_in_use`). |
| GET/POST | `/contacts` | List/search isolated prospect contacts with company names; create (duplicate emails rejected). |
| PATCH/DELETE | `/contacts/{id}` | Update; delete (blocked once transferred: `409 sale_sail_contact_converted`; delete blocked while leads reference it: `409 sale_sail_contact_in_use`). |
| GET/POST | `/activities` | List/filter (`leadId`, `opportunityId`, `type`) activities; create linked to a lead or opportunity. |
| POST | `/activities/{id}/complete` | Mark activity complete. |
| DELETE | `/activities/{id}` | Delete activity. |
| GET | `/customers` | Read-only Tiny Tickets organisations, contacts and contracts via the grant boundary. |
| GET | `/reports` | Conversion and pipeline reports. |
| POST | `/inbound` | Capture an inbound email as a lead activity or a new lead (see below). |

Common error codes (cold-calling ownership failures use `404 sale_sail_lead_not_found` and invalid callback times return `422 validation_failed`): `sale_sail_view_forbidden`, `sale_sail_manage_forbidden`, `sale_sail_transfer_forbidden`, `sale_sail_reports_forbidden`, `sale_sail_inbound_forbidden`, `sale_sail_customer_forbidden`, `app_grant_missing`, `checklist_incomplete`, `lead_already_converted`, `lead_disqualified`, `sale_sail_company_in_use`, `sale_sail_company_converted`, `sale_sail_contact_in_use`, `sale_sail_contact_converted`, `sale_sail_lead_in_use`, `sale_sail_company_not_found`, `sale_sail_contact_not_found`, `sale_sail_lead_not_found`, `sale_sail_opportunity_not_found`, `sale_sail_activity_not_found`.

## Isolated prospects and the transfer path

- Leads, companies, contacts, opportunities and activities live only in Sale Sail tenant files. Creating a lead finds or creates a Sale Sail prospect company/contact by name/email; nothing is written to Tiny Tickets. Owner ids must reference an active tenant user, dates use `YYYY-MM-DD`, sources/currencies are validated against configured options, and delete/update guards prevent dangling prospect references.
- Converted leads are kept as a link/audit trail: they can no longer be edited, deleted or have their checklist changed (`409 lead_already_converted`), and disqualified leads cannot be transferred (`409 lead_disqualified`). Companies/contacts referenced by a transfer are marked converted with their Tiny Tickets ids and become immutable; linked lead/opportunity records retain their converted audit links.
- **Transfer** requires `app:sale_sail:manage`, `app:sale_sail:transfer`, a complete checklist and the provider grant/actor permissions above. Opportunity name/stage/amount/probability/expected close/next step and optional contract fields are validated before any record is written; the provider pre-checks duplicate contacts/contract references and compensates partially created Tiny Tickets records if a later step fails. The modal collects those fields. On success:
  1. Tiny Tickets creates an active customer organisation, a customer contact (email/phone/job title/notes from the lead) and, when requested, a draft contract (default name `<company> agreement`, default reference `SS-` + final 8 characters of the organisation id).
  2. Sale Sail creates an opportunity linked to the lead (defaults: stage `qualification`, amount from the lead estimated value, probability from the stage map, currency from the lead, next step from the lead).
  3. The lead is marked `converted` with `convertedOrganisationId`, `convertedContactId`, optional `convertedContractId`, `convertedOpportunityId` and `convertedAt`; the company becomes `active` and the contact stores `convertedContactId`.
  4. The lead detail shows a "Transferred into Tiny Tickets" link panel; the Tiny Tickets customers view then lists the created records through the grant.

## Cold-calling import

The **Import contacts** button on the Cold calling workbench uploads a CSV, JSON or vCard file (multipart field `file`, maximum 5 MB / 5000 rows):

- **CSV:** first row headers (comma, semicolon or tab delimiter), quoting/newlines supported. Supported columns: `Company`, `Contact`, `Email`, `Phone`, `Title`, `Website`, `Industry`, `City`, `Country`, `Interest`, `Notes`, `Next step`, `Source`, `Rating`, `Status`, `Currency`, `Estimated value`, `Owner email`, `Callback at` (common aliases such as `company_name`, `contact_name`, `job_title`, `lead_source`, `next_action`, `owner`, `company_phone` are accepted).
- **JSON:** an array of contact objects, `{ "leads": [...] }`, `{ "contacts": [...] }`/`items`/`data`, or a single object; supports flat fields and nested `company`, `contact`, `lead` objects. `OwnerEmail`/`OwnerId` is optional and defaults to the importing user for new leads.
- **vCard:** `.vcf`/`.vcard` cards map `FN`/`N`, `ORG`, `TITLE`, `TEL`, `EMAIL`, `URL`, `ADR` (city/country), `NOTE` and `CATEGORIES`/`X-INTEREST`; folded lines and QUOTED-PRINTABLE/BASE64 values are supported; missing company falls back to the email domain and missing email is reported as a row error.
- Rows are validated by the same lead/company rules (valid email, configured source/currency, lengths, dates, active tenant owner). Valid rows create/update Sale Sail companies, contacts and leads; existing non-converted leads with the same email are updated instead of duplicated, while converted leads are reported as errors. Invalid rows are skipped with row-number field errors (first 100 returned) and counts of imported/updated/skipped/created companies/contacts.

## Inbound mail handling

The existing Tiny Tickets inbox handler is intentionally narrow: `POST /api/agent/mail/inbound` only appends a public reply to an existing Tiny Tickets incident when `In-Reply-To`/`References` matches a prior notification `Message-ID` and the sender equals the incident requester. It never creates tickets or CRM leads, so Sale Sail adds its own inbound capture endpoint and optional forwarding hook in the inbound agent.

- `POST /api/sale-sail/inbound` accepts either `app:sale_sail:inbound.receive` (assign `app:sale_sail:inbound_agent` and use a dedicated `sale_sail_inbound` API token) or `core:mail.agent` (for example a `core:message_gateway` service account with a `mail_gateway` token); otherwise `403 sale_sail_inbound_forbidden`. It accepts `{from, fromName?, subject?, body, messageId?}` (also `fromEmail`/`text` aliases; `From Name <email>` forms are parsed).
- Validation requires a valid sender email and non-empty body (capped at 20,000 characters). `messageId` (or `externalId`) is stored on the resulting activity and de-duplicates retries: a duplicate returns `{status: "duplicate", reason: "duplicate_message_id", leadId, activityId}` without creating a second activity.
- Existing Sale Sail leads are matched by sender email (converted leads excluded). A `new` lead advances to `working`; the message becomes a completed `email` inbound activity on the lead (linked to its open opportunity if one exists), and `lastContactAt` is updated.
- Unknown senders create an isolated prospect company (explicit `companyName`, or `<fromName> / <domain>`), contact (`fromName` or email local part) and lead (`status: new`, `source: inbound_email`, rating `warm`, currency from the configured default, estimated value `0`, notes/next step prompting a reply). Response: `{status: "accepted", createdLead, leadId, activityId, lead}`.
- **Agent forwarding:** `bin/mail-inbound-agent` (`InboundAgentRunner`) can forward the same whitelisted, filter-accepted message to Sale Sail after posting it to the core inbox endpoint by setting `"saleSailInbound": true` on an account or at the top level of the agent config. `MailAgent\ApiClient::saleSailInbound()` posts to `/sale-sail/inbound`; the run stats add `saleSailForwarded`, and outcomes/failures are logged without failing the core inbound path. Core inbox acceptance is independent of CRM forwarding.

## Tenant lifecycle, demo and tests

- **Transfer/clone/delete:** full-mode tenant export includes all five Sale Sail sections (blueprint exports omit these transactional CRM records); `applySections()` assigns fresh ids (`ssc`, `ssp`, `ssl`, `sso`, `ssa`) on import/clone and remaps `ownerId` through the tenant user map, `companyId`/`contactId`/`leadId`/`opportunityId` between CRM records, and converted Tiny Tickets ids (`convertedOrganisationId`, `convertedContactId`, `convertedContractId`, `convertedOpportunityId`) through customer maps. `TenantDeletionService` purges all five files on tenant deletion, and `includeTransactions=false` skips importing Sale Sail records while zeroing their counts. App grants and `workspace_plugins.json` enablement transfer with bundles.
- **Demo fixtures:** `DemoSeeder` enables Sale Sail and seeds two prospect companies (Harbour Logistics, Meadow Retail Group), two contacts, two leads (one in progress, one fully checked and qualified), one proposal-stage opportunity and two activities, plus demo accounts `demo-sales-rep@northwind.example` and `demo-sales-manager@northwind.example` (password `demo`). See [`demo.md`](demo.md).
- **Tests:** PHP (`tests/run.php`) covers manifest/module/API gating, narrow provider permission boundaries, checklist assistant and stage probability defaults, validation of sources/currencies/owners/dates/websites, isolated records, duplicate validation and delete/update guards, transfer pre-validation/success/errors and provider grants/actor permissions, inbound endpoint/validation/dedupe/permissions/dedicated `sale_sail_inbound` and gateway tokens, currency-grouped reports permission, owner-scoped cold-calling queue/callback due+wait ordering, CSV/JSON/vCard import/update/errors, full export/clone remapping/source isolation, tenant deletion and demo fixtures. DOM (`tests/dom/sale-sail.test.mjs`) covers manifest/module/sidebar, overview and new-lead modal, lead filters/search/detail checklist/activity/transfer modal and converted state, cold-calling Previous/Next, condensed context, outcomes, callback presets/wait state and import modal upload, pipeline list/detail/edit/delete, isolated companies/contacts CRUD/delete confirmation, activities list/complete/log, read-only Tiny Tickets customers with grant errors, reports and permission errors.
