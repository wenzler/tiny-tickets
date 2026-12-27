# Demo tenant and sandbox deployment

`bin/seed-demo` populates a complete demo tenant - **Northwind Technology Group** - for a typical ~100-server managed IT services company. It is intended for throwaway demo/sandbox installations (for example a public GitHub deployment) and creates a short `demo@northwind.example / demo` login on purpose.

## Quick start

```sh
# 1. Optional: point the installation at a throwaway data directory
export TINY_TICKETS_DATA_DIR=/srv/tiny-tickets-demo-data

# 2. Seed the demo tenant into a fresh installation
php bin/seed-demo

# 3. Serve the app (or use Apache/Nginx with public/ as the document root)
php -S 127.0.0.1:8080 -t public public/router.php
```

Open `http://127.0.0.1:8080/` and sign in with:

- **Email:** `demo@northwind.example`
- **Password:** `demo`

For a fresh `php bin/seed-demo` sandbox the setup master is `root@northwind.example` / `NorthwindAdmin!2026`; it is a throwaway global account and must be changed on any non-disposable host. `bin/seed-demo --tenant` on an existing installation never creates a global master account.

`demo@northwind.example` is a tenant administrator with change-manager and incident-manager capabilities so the main menus, approvals and service-owner reports are usable. Other seeded staff and role accounts (for example `alex.morgan@northwind.example`, `priya.shah@northwind.example`, `tom.becker@northwind.example`, `demo-tenant-admin@northwind.example`, `demo-user@northwind.example`, `demo-agent@northwind.example`, `demo-service-owner@northwind.example`, `demo-project-owner@northwind.example`, `demo-drawer-owner@northwind.example`, `demo-data-admin@northwind.example`, `demo-data-manager@northwind.example`, `demo-sales-rep@northwind.example` (Sales Representative: North America Sales team member, own records, direct mail, offer drafts) and `demo-sales-manager@northwind.example` (Sales Manager: North America Sales team member, view-all, assignment, offer approvals, reports), `demo-governance-manager@northwind.example` (Governance Manager: lifecycle, compliance assessments and evidence), `demo-governance-risk-manager@northwind.example` (Governance Risk Manager: risk assessments, findings, obligation register and clocks), `demo-governance-board@northwind.example` (Governance Board: approvals/risk acceptance/oversight), `demo-governance-reviewer@northwind.example` (Governance Reviewer: review queue/evidence verification), `demo-governance-auditor@northwind.example` (Governance Auditor: read-only approved evidence), `demo-skywriter-operator@northwind.example` (Skywriter Tenant Operator: operations and usage summaries) and `demo-skywriter-approver@northwind.example` (Skywriter Approver: pending high-risk operation approvals)) also use the password `demo`; they are useful for checking role-specific menus, four-eyes change approval and Sale Sail permission boundaries. All seeded demo accounts use valid `.example` email addresses, so requesters can create incidents and service requests immediately.

## Add the demo tenant to an existing installation

The demo tenant can live alongside your real tenant as a normal isolated workspace:

- **Setup wizard:** leave *Create a sample demo tenant (Northwind Technology Group)* ticked (it is on by default; untick it for a production-only workspace). After setup, the tenant switcher shows both workspaces.
- **Tenants page (master admin):** click **Add demo tenant**. It creates `Northwind Technology Group (Demo)` (slug `northwind-demo`) with the full dataset and a `demo@northwind.example / demo` login. If that email is already taken by another user on the installation, the seeder picks the next available address (for example `demo+northwind-demo@northwind.example`) and reports it in the toast.
- **CLI on an existing installation:**

  ```sh
  TINY_TICKETS_DATA_DIR=/srv/tiny-tickets-data php bin/seed-demo --tenant
  ```

Seeding takes a few seconds. The demo user is a tenant-bound administrator inside the demo tenant only; it has no access to your real tenant. Only one generated demo tenant can exist at a time; delete it before creating a new one.

## Delete the demo tenant

Master administrators can delete any tenant that is **not currently active** from **Tenants -> trash icon** (or `POST /api/tenants/{id}/delete` with `{"confirmSlug":"northwind-demo"}`). Switch to another workspace first.

Deletion is permanent and cascade-purges:

- tenant row and all tenant users (including the `demo@northwind.example` login)
- groups, assets/CIs, tickets, changes, problems, service requests and knowledge articles
- attachment metadata and stored blob files
- routing rules, outbox messages, mail queues, mail-agent heartbeats and directory config
- tenant categories, value lists, SLA levels/calendars/policies/alerts, releases, customer organisations/contacts/sites/contracts, Sale Sail CRM records, Governance lifecycle policies/ledger/compliance templates/assessments/findings/schedules/settings/audit, near-line Doc Drawer archive packages, restricted GOV evidence/playbook drawer and per-tenant sequence counters
- Skywriter tenant app documents: operations, observations, callback receipts, volumes, snapshots, quotas, IP allocations/ACLs, VM specs/pools/templates/ISOs/VMs, console sessions, leases, metadata-only secret refs, bounded usage records/rollups and settings; platform fleet demo records (site, cluster, hosts, host image/config, storage cluster/pool, network/subnet, fabric profile) live in the platform control store and survive tenant deletion by design (platform admins can remove them in Skywriter or via API).

The last remaining tenant cannot be deleted, and a non-master user cannot delete tenants. Global master accounts are never inside a tenant and are untouched.

## Reset a demo deployment

```sh
php bin/seed-demo --reset
```

`--reset` deletes everything in the configured `data/` directory except `.gitkeep` and `.htaccess`. **Never run it against a real installation.** Without `--reset` or `--tenant`, `bin/seed-demo` refuses to touch an already-initialised data directory and exits with a message; use `--tenant` to add the switchable demo tenant instead.

## What gets seeded

| Area | Demo content |
| --- | --- |
| Tenant / identity | Northwind Technology Group (`northwind-tech`), local accounts with valid `.example` email addresses, 7 shared groups (6 support groups plus North America Sales shared team), `demo@northwind.example` tenant administrator + explicit demo role accounts and 12 staff users across service desk, infrastructure, network, applications, security and workplace roles. |
| CMDB / DCIM | 2 data-centre rooms, 14 racks (42U), 10 networks, 14 switches, **exactly 100 servers** (60 rack-mounted physical servers with rack position/height/power and network interfaces + 40 unracked virtual/cloud servers shown in the DCIM unracked-device pool), 8 databases, 10 applications, 18 software products and 15 business services. Empty DCIM rack slots support creating a new CI in place or placing any existing/unracked CI from another location (drag from the unracked pool or click a slot). |
| Customers / contracts | The tenant organisation is seeded as its own customer (**Northwind Technology Group**) alongside two external clients (**Contoso Manufacturing** and **Fabrikam Retail**). Includes 5 sites, 11 contacts (internal staff linked to tenant users plus external customer contacts), active contracts with incident response/resolution SLA overrides (30/240, 120/1440, 60/480 minutes), plus one draft and one expired contract. Demo incidents/service requests are linked to customers, contacts, sites and contracts; business services are linked to the internal customer/contract/site. |
| Routing rules | 9 ordered routing rules demonstrating priority (`critical` -> Service Desk queue), category + keywords + `any` matching (`VPN/Wi-Fi/connectivity` -> Network using group default `least_load`), keyword-only phishing rule -> Security queue, channel (`walk_in`) + hardware/keyword triage, email/collaboration keywords -> Workplace `round_robin`, software -> Applications `least_load`, wildcard catch-all, and every match mode (`all`/`any`) and strategy (`group_default`, `round_robin`, `least_load`, `queue`). |
| Data quality | CI owners, support groups, criticalities, environments, locations, service hours, availability targets, refresh/revalidation dates, EOL and vendor-support dates, compliance flags/expiry, dependencies and custom fields (cost centre, custodian, backup tier, patch group, etc.). Several CIs are overdue/due-soon or non-compliant so reports show meaningful CMDB health. |
| Incidents | 125 incidents spread over the current and previous year plus recent open/assigned/in-progress/on-hold items, with linked services/servers, SLA response/resolution outcomes (met and breached) and realistic resolution notes. |
| Problems | 14 problems across identified, investigating, known-error, resolved and closed states, with symptoms, workarounds, root causes, resolution notes, affected services and linked incidents. |
| Changes | 30 changes across past (completed), current (in progress), upcoming (approved / submitted / draft) and rejected/cancelled, with plans, approvals and audit events. Releases add planned, ready and rolled-back/failed deployment fixtures linked to changes, an incident, a PIR and an improvement action. |
| Service catalogue | 8 offerings plus a public **Cancel product subscription** removal request offering: **New starter onboarding** (tenant category Workplace & onboarding, GBP, manager approval), internal **Privileged access review** (CMDB CI picker field), and modern workplace offerings **Terminal server access** (EUR one-time), **Virtual machine** (EUR, 4 tokens/month subscription), **Storage allocation** (USD, 1 token/month subscription), **Office license** (GBP 18/seat/month subscription with seats quantity field and removal mapping), **Email account** (USD 6/month subscription with removal mapping) and **AD account** (GBP one-time). A tenant-managed **Workplace & onboarding** category fixture (`bi-person-plus`, primary, sortOrder 5) exercises data-managed Work Plaza category metadata. |
| Service requests | 24+ catalogue requests across new, approved, in-progress, fulfilled, rejected and cancelled, including a fulfilled email-account subscription fixture. |
| Work Plaza inventory | An active Work Plaza product line for `emma.clarke@northwind.example` (**Email account**, quantity 1, USD 6/month) created from the fulfilled subscription fixture, ready for My products/removal-request verification and product-manager ghost-entry testing. |
| Knowledge | 20 KCS articles (published, in review, draft, archived) linked to services, with explicit `internal` (agents-only) and `end_user` audiences. Published end-user articles include VPN reconnect guidance, password/MFA self-service and how to request new starter equipment so Work Plaza Help can be verified against internal staff-only articles. One demo-owned service (E-commerce) deliberately has no published article so the service-owner report shows a KCS coverage gap; other demo-owned services have coverage. |
| SLM / SLA | Tenant SLA matrix seeded by business criticality x environment; default **Northwind UK business hours** calendar (Europe/London Mon-Fri 08:00-18:00 with holiday exceptions and Service Desk assignment); persisted tenant SLA policy with default request/change target maps and 20% near-breach threshold; demo-owned services have varied criticality/environment/SLA targets and rich service-owner report trends. |
| Governance / archiving & compliance | Built-in always-enabled Governance app with 90-day default lifecycle policies for incidents, changes, problems, service requests, archived Doc Drawer spaces, customers/contracts, Scope Crepe projects, Sale Sail closed CRM records and Work Plaza product inventory, provider-registered stage-1/2 lifecycle with review/anonymise actions and four-eyes manual approvals, a demo legal/retention hold fixture (`DEMO-HOLD-001`), restricted `GOV` Doc Drawer with 48 grouped derivative ITIL 4/governance playbook pages (roles/delegation map, service-owner governance/audit evidence sketch, 245 readiness checklist items, 34 practice guides + glance, RACI/KPI matrix, annual/quarterly review templates, calendar/escalation and EU compliance), a completed ITIL 4 governance review assessment with verified manifest/PDF snapshot and detached ES256 cryptographic signature, an overdue pre-PIA screening cycle, an upcoming CIA classification cycle, a remediation finding with linked improvement action/tasks, a tenant obligation register fixture bound to the payments service with editable 1h/48h notification clocks and evidence-owner acknowledgement workflow, yearly service-owner checklist schedules (pre-PIA, CIA and ITIL 4), a tenant-added Governance `governance_clock_stages` option-list entry (`Board escalation`) demonstrating shared Data administration edits, a unified Governance audit/evidence ledger consuming the seeded lifecycle/compliance/privacy/data-management/grant/credential/connector fixtures, demo governance manager/risk-manager/board/reviewer/auditor accounts, and the verification drawer's **Archived verification page** fixture for the Doc Drawer archive/restore panel. |
| Attachments | Two sample text attachments (one incident triage note and one service review checklist), showing the protected attachment panel. |
| Continual improvement | 26 submitted post-closure CSAT responses across services (85% satisfaction, average 4.31, positive/mixed/negative comments) plus 4 pending invitations; 5 post-incident reviews (published/in-review/closed/draft, linked to incidents and facilitated by staff) and 8 improvement actions from PIRs/problems/feedback/change review/audit including 2 overdue and 2 completed items. |
| Vulnerabilities / views | 7 sample NIST NVD-shaped CVE definitions (Windows Server 2022, Ubuntu 22.04, Confluence, Splunk, PostgreSQL 16, Cisco Catalyst 9300, VMware ESXi 8) matched to demo CI properties and shown on the service report. No saved views are seeded; create them from **Views**. |
| Scope Crepe projects | **NSP - Northwind Service Portal** (Scrum project with epics, stories, active sprint, standup and incident/problem pointers; hourly rate 95 USD) and **VER - Feature verification project** (hourly rate 110 EUR) - a standing verification sandbox containing every work item type/status/priority, two earlier completed sprints plus planned/active sprints, persisted project and sprint delivery history snapshots (burn-up, velocity, target comparison, cost projection and burndown with a scope-change marker and blocked item), standup preparation/order/active session, completed sprint planning and retrospective ceremony records, an in-progress sprint review, comments/timeline, and its own incident/problem pointers. NSP and VER also carry cross-project dependency fixtures: the NSP portal epic depends on the completed VER baseline epic (resolved) while the active VER epic depends on the in-progress NSP epic (unresolved blocker) for portfolio roadmap and delivery report checks. VER also carries project-local Access ACL fixture entries (user project manager, coordinator, support group member and PRINCE2Board AD/LDAP directory-group product owner) and the PRINCE2 v7 governance overlay with tailored roles, tolerance baselines/escalation, baselined PID, business case, draft highlight report, risk/quality/issue/benefit registers, an approved stage-gate decision and a pending exception decision. |
| Skywriter (stage 1 local mock) | Built-in `skywriter` app enabled with local/mock provider (`providerMode=local`). Platform fleet fixtures: **Northwind Demo London** site, **Northwind Demo Cluster**, **Northwind Demo KVM 01** (ready, with safe `.example` ILA pointer `ila-demo-kvm-01`) and **Northwind Demo KVM 02** (quarantined, `ila-demo-kvm-02`), Rocky Linux 9 KVM host image/config, **Northwind Demo Ceph** cluster/pool, OVN fabric profile and VM network/subnet (`10.120.0.0/24`). Tenant fixtures: encrypted root volume + snapshot, VM spec/pool/template/ISO metadata, running `northwind-demo-web-01` VM (attached root volume, console session history) and stopped `northwind-demo-web-02` VM, a pending high-risk VM-delete approval (`skywriter_operation`) visible to `demo-skywriter-approver@northwind.example`, requested/completed operations/observed projections/audit events, metadata-only tenant/site/host secret references (no values; locator-only Settings card), four quota projections, and bounded usage rollups for vCPU, block storage, network egress and console minutes (billing disabled). |

For the stage 1.5 functional single-site KVM MVP (one Tiny Tickets web instance + reference Python `skywriter-control` and `skywriter-host-agent` on one KVM/libvirt host, or the deterministic fake backend), follow [`skywriter-getting-started.md`](skywriter-getting-started.md). The demo tenant below remains the local mock showcase; it does not require KVM or external services.
| Privacy requests | Verification fixtures cover all request types and key states: access (completed with released export and a cross-app Emma Clarke provider-coverage request), portability/export-ready in progress, verified awaiting handling, pending verification overdue restriction, active processing restriction, completed erasure with anonymised incident, applied rectification, objection in progress, withdrawn complaint, rejected access and completed consent withdrawal. |
| Sale Sail CRM | Built-in plugin app `sale_sail` enabled with six isolated prospect companies/contacts and six leads: Harbour Logistics (in-progress cold-call checklist lead with a qualification opportunity and a pending manager-approval formal offer with wording and attached PDF), Meadow Retail Group (fully checked, qualified lead with a proposal-stage opportunity and two seeded offers showing preliminary superseded -> formal prepared history), a draft outbound email reply, and a prefilled cold-call **test table** of four contacts (Brightwater Dental, Kestrel Freight, Orchard & Vale Legal, Cedar Retail Group) owned by the demo sales rep - three due leads plus one scheduled callback - with activities. A plain-text CRM mail fixture links a sent reply with a protected text attachment to the Harbour lead/thread and seeds Sale Sail mail policy defaults with `sharingMode: team_shared`; a converted inbound HTML-mail fixture exercises the text normalisation/thread view. Demo CRM records and the mail thread belong to the shared **North America Sales** team (`SALES-NA`), with `demo-sales-rep@northwind.example` (view/manage/mail.use, team membership, prefilled due cold-call test table) and `demo-sales-manager@northwind.example` (mail.manage, transfer and reports with narrow provider permissions, team membership and a qualified lead) exercising team ownership, sharing-mode and role boundaries. The cold-calling **Test calls** button loads the same five-contact sample table for any rep. Prospect data is isolated until transferred into Tiny Tickets customer organisations, contacts and draft contracts. |
| Doc Drawer drawers | **OPS - Service Operations Documentation** (tenant-wide drawer with published Core services handover and VPN maintenance pages) and **VER - Feature verification documentation** (restricted drawer with user/support-group/AD-directory-group ACL entries; pages covering draft, in review, approved awaiting publish, changes requested, pending draft after publication, superseded history, and restricted published content; a restrict-only allowlist folder fixture `Restricted allowlist folder` with inherited `Allowlist inherited page` and break-inheritance `Allowlist break-inheritance page`; audit events, a versioned text file node and an inline image attachment). |

### Standing verification fixtures

The demo tenant keeps a **verification project** (`VER` in Scope Crepe), a **verification drawer** (`VER` in Doc Drawer) and shared **workflow fixtures** (tasks/checklists and approval chains attached to demo change, problem, service-request and PIR records) as a standing regression/manual-test sandbox. The verification drawer includes a versioned text checklist, an OpenDocument `.odt` upload, an inline image attachment, a tenant custom Doc Drawer page template with a page drafted from its scaffold, and page review comments (thread reply, resolved thread, inline comment and orphaned anchor after text revision), plus the restrict-only node ACL folder/page fixtures and their audit events, a published signed snapshot manifest fixture with an attached PDF, approval audit signatures and a verified ES256 cryptographic signature, an uploaded `.drawio` verification diagram embedded in a published page rendered offline as SVG, a published **Scope Crepe connector embed verification** page with a frozen built-in `scope_crepe.project_items` snapshot of the `VER` project, and an inactive `Example Jira (inactive sample)` external connector fixture (no credentials) for the Connectors manager; the demo Governance privacy centre (`#/governance/privacy`) includes the privacy request fixtures (all types/states, released export, active restriction, anonymised erasure request and overdue pending verification) described above, with public intake/status at `#/privacy`; workflow fixtures cover every task status, checklist completion, and pending/approved approval chains using ordered/all/any modes. Work Plaza is enabled with a pending catalogue request for a new starter (including a requester follow-up message) so the Request timeline and manager approval inbox can be verified, plus a fulfilled email-account subscription fixture that seeds an active My products inventory entry with token/currency pricing metadata and a configured removal request offering; a Work Plaza service-principal credential bound to an API-only demo service account is also seeded (create/rotate/revoke and client-credentials exchange can be exercised without exposing the secret in listings); Work Plaza Help is backed by the published end-user knowledge fixtures while internal KCS articles stay hidden from the portal; published knowledge articles carry demo owners, mixed overdue/due-soon/future review dates and helpfulness votes for the review dashboard and feedback summaries; the Work Plaza category landing is backed by base data-managed categories plus the tenant custom Workplace & onboarding category. SLA verification fixtures include the default business calendar and tenant policy; run `php bin/sla-check` against the seeded demo to exercise idempotent near-breach/breach alerts. Skywriter verification fixtures use the local mock provider only (no Docker/external services/secrets): create/start/stop the seeded VMs, inspect the ILA pointers, open the pending approval as `demo-skywriter-approver@northwind.example`, sign in as `demo-skywriter-operator@northwind.example` for operations/usage, review the **Usage** page rollups/filters/quota projections/CSV export plus Skywriter settings metadata-only secret references, and inspect the seeded shadow-mode **Healing** policy/action history (evaluate manually from the Healing page). Release fixtures cover a planned release with an incomplete go/no-go checklist, a ready release with completed checks and a rolled-back/failed release with rollback reason, failed verification, linked incident, draft PIR and `release_failure` improvement action. The demo also enables **Sale Sail** and seeds an isolated CRM pipeline (a Managed Service Desk Q3 outbound campaign brief, six prospect companies/contacts, one in-progress and one fully checked qualified lead, a prefilled cold-call test table of four contacts with due leads and a scheduled callback, two opportunities (Harbour qualification and Meadow proposal), two offer types (preliminary superseded indication and formal prepared pilot offer) plus a pending formal Harbour offer with wording and attached PDF for the offer approvals queue (approve then Send offer emails it and queues delivery), a draft outbound CRM reply, activities and a plain-text CRM mail thread with converted inbound/sent fixture + protected text attachment, team ownership on the North America Sales shared team and demo mail sharing mode `team_shared`) plus the `demo-sales-rep@northwind.example`/`demo-sales-manager@northwind.example` accounts for role-boundary verification. **Whenever a new feature or state is added, update the demo seeder so the verification project/drawer contains a fixture exercising it** (for example a new Doc Drawer template, comment anchor state, node ACL mode or Scope Crepe dependency filter). This keeps the demo tenant useful for both showcasing the product and verifying every feature end to end. The demo tenant test asserts the verification fixtures remain populated.

## Service-owner report

Sign in as `demo@northwind.example` and open **Service report** (`#/reports`) to see:

- owned CIs and five owned business services;
- CMDB health items (refresh due, EOL, vendor support, compliance) for owned CIs;
- current-year vs last-year incident totals and response/resolution SLO compliance percentages;
- a KCS coverage gap for Ecommerce;
- customer satisfaction (owned-scope and per-service CSAT from linked incident feedback);
- backlog of open incidents, active changes, open problems and open service requests.

## Read-only public demo (blocking alterations)

Two independent layers can stop visitors from changing the demo tenant:

1. **Application read-only mode:** start the app with `TINY_TICKETS_READ_ONLY=1`.
   - Every mutating API call (`POST`, `PATCH`, `PUT`, `DELETE`) is rejected with `403` and error code `read_only`, except sign-in/sign-out/tenant-switch session endpoints.
   - Login and API-token use skip non-essential metadata writes (`lastLoginAt`, token `lastUsedAt`, password rehash, login-throttle buckets), so a read-only filesystem does not cause login to fail.
   - The JSON data store runs in read-only mode and refuses mutations directly as defence in depth.
   - Reads, reports, downloads and attachment listing stay available because attachments are served through the authenticated API.

2. **Filesystem permissions (defence in depth):** after seeding (`php bin/seed-demo --reset`), make the seeded data directory readable but not writable by the web/PHP user, for example (adjust owner/group for your PHP-FPM/Apache user):

   ```sh
   chown -R root:www-data /srv/tiny-tickets-demo-data
   chmod -R a-w /srv/tiny-tickets-demo-data
   chmod -R u+rwX,g+rX,o-rwx /srv/tiny-tickets-demo-data
   ```

   Use `TINY_TICKETS_READ_ONLY=1` **together** with read-only data permissions. If you make the data directory read-only without read-only mode (or before seeding), the app cannot open lock files or log in, because it expects to write runtime metadata. PHP session files are stored by PHP's configured session save path (normally outside `data/`), so they are unaffected. Keep the application code directory read-only and run the seed step before flipping the permissions.

Example service environment:

```sh
TINY_TICKETS_DATA_DIR=/srv/tiny-tickets-demo-data
TINY_TICKETS_READ_ONLY=1
```

`php bin/seed-demo --reset` must be run while the data directory is writable (for example before starting the read-only web service). To make a temporary test writable again: `chmod -R u+w /srv/tiny-tickets-demo-data`.

## Notes for a hosted public demo

- The demo data is generated, not committed under `data/`; `data/` remains ignored by git. Run `bin/seed-demo` during deployment/boot.
- Serve over HTTPS if exposed publicly; the `demo@northwind.example / demo` credentials are intentionally weak and public.
- Use `TINY_TICKETS_READ_ONLY=1` plus read-only data permissions so visitors cannot alter the seeded tenant.
- Use a disposable data directory/volume and reset on a schedule or before each deployment (`php bin/seed-demo --reset`).
- Do not reuse the demo installation for real tenant data. Change the master administrator password created by the seed (`root@northwind.example`) or seed into a disposable environment.
