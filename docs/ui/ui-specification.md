# Tiny Tickets UI Specification

> **Baseline:** `f98aeae` — Add generic UI gatekeeping projection and role-based Skywriter navigation

Last pre-framework-redesign code commit. This specification describes the user-facing UI that existed before the framework/AppModel UI rewrite began with #133 and before the framework-owned runtime (#139) and app ports (#141-#151).

This file is generated from `docs/ui/ui-specification.json`. Edit the JSON, then run `node bin/ui-spec-check.mjs --write-markdown`. The checker validates routes, endpoints, shell/sidebar references and Markdown synchronisation against the current commit.

## Conventions

- **routes:** UI routes are hash routes shown without the leading # (for example /tickets/:id). :param marks a dynamic path segment.
- **endpoints:** Endpoints are HTTP method + /api path relative to the installation API base. {name} marks a path parameter; query strings are omitted. endpointSet:"surface" on a screen means the screen shares the surface-level endpoint inventory (used for single-page tabbed apps).
- **elements:** Each screen is a functionality tree: page-header -> summary/filters/table/section/chart/form/detail/timeline/action/modal. Every element states what it is and what the user does with it.
- **reviewRule:** Treat this specification as the baseline UI contract. A current re-implementation is equivalent only when each screen exists at the listed route, exposes the listed elements/use cases (or an explicitly documented replacement) and can reach equivalent functionality through the same or migrated endpoints. The checker validates spec structure, markdown sync, baseline route existence and endpoint availability; element-level parity remains a review checklist.

## Global shell

### Public / unauthenticated shell

Lighter full-page container for setup, sign-in, reset, unsubscribe, feedback, knowledge feedback and public privacy pages.

#### Elements

- **Public layout** (`public-layout`): Centered public header (brand mark/name/subtitle where applicable), locale selector, colour-mode button, content card area and footer with note + current locale.
- **Brand / organisation header** (`brand-header`): Shows product or tenant brand; sign-in and setup headings may include the organisation name and enabled module summaries.
- **Language and colour mode** (`locale-theme`): Public locale selector and dark/light toggle are available without a session.
- **Public content card** (`public-card`): Single-purpose centered card or form body; session expiry redirects signed-in users to login with intended-route memory.

**Boot/base endpoints:** `GET /api/auth/session`, `GET /api/auth/tenants`

### Authenticated application shell

Common chrome around every signed-in screen. The app rail swaps the sidebar; the topbar, user menu and footer persist across apps.

#### Elements

- **Application rail** (`navigation-rail`): Slim vertical rail: Tiny Tickets, enabled workspace apps (Scope Crepe, Doc Drawer, Work Plaza, Sale Sail, Skywriter, Governance) and the Administration sprocket when permitted. Each icon links to that app entry route and marks the active app.
- **Context sidebar** (`sidebar`): Swapped per active app: Tiny Tickets grouped navigation, Administration grouped navigation, or the active plugin app tree (Scope Crepe portfolio/project tree, Doc Drawer library/drawer tree, Sale Sail CRM tree, Skywriter sentence-case tree, Work Plaza portal tree, Governance tree).
- **Topbar context** (`topbar`): Shows current tenant name and active app/brand label; contains mobile sidebar toggle, tenant switcher, notification inbox and user menu.
- **Tenant switcher** (`tenant-switcher`): Master administrators (with more than one available tenant) select the active tenant workspace; switching reloads the shell against the chosen tenant.
- **Notification inbox** (`notifications`): Bell button with unread badge and dropdown; lists the latest personal notifications, marks one or all read, and links to related records.
- **User menu** (`user-menu`): Shows name, email and role; contains language selector (English/German/Russian), colour-mode toggle, personal main-app selector, Data management link (data admins), Security link, Privacy & data link and Sign out.
- **Language and colour mode** (`locale-theme`): Language selector loads the selected browser catalog; colour-mode button switches dark/light theme and persists the choice in browser storage.
- **Personal main-app selector** (`main-app-selector`): When multiple apps can be the user main app, chooses the landing app opened after sign-in or root redirect; refreshes platform metadata.
- **Mobile navigation toggle** (`mobile-sidebar`): Small-screen button opens the sidebar, toggles a backdrop and closes the sidebar after link activation.
- **Page layout** (`page-layout`): Template-provided page header (title, subtitle, action buttons) above the page body; pages may update the header after loading.
- **Footer** (`footer`): Displays product tagline and privacy note.
- **Sign out** (`sign-out`): Posts logout, clears local session/form caches and returns to login.

**Boot/base endpoints:** `GET /api/auth/session`, `GET /api/auth/context`, `GET /api/meta/forms/{name}`

## Sidebars

### Administration sidebar

Global setup shell used for /admin routes. Groups are permission-filtered; app-contributed admin sections blend into matching groups.

```text
├─ Overview
│  └─ Overview → /admin/overview
├─ Installation
│  ├─ Tenants → /admin/tenants (platform administrators)
│  └─ Translations → /admin/i18n (core:admin.i18n)
├─ Tenant administration
│  ├─ Authentication → /admin/auth
│  ├─ Apps & plugins → /admin/apps
│  ├─ Users & roles → /admin/users
│  ├─ Storage → /admin/storage
│  ├─ Integrations & webhooks → /admin/integrations
│  └─ Workspace settings → /admin/tenants (non-master tenant administrators)
├─ Messaging
│  ├─ Mail accounts & delivery agents → /admin/mail
│  ├─ Outbox & email log → /admin/notifications
│  ├─ Notification bindings → /admin/notification-settings (Tiny Tickets notification/mail/admin permission)
│  └─ Sale Sail mail → /admin/sale-sail/mail (sale_sail mail/admin permission)
└─ Infrastructure
   └─ Skywriter settings → /admin/skywriter/settings (Skywriter settings/admin permission)
```

### Tiny Tickets sidebar

Grouped Tiny Tickets navigation in old order plus New incident primary action.

```text
├─ Service desk
│  ├─ Dashboard → /dashboard
│  ├─ Views → /views
│  ├─ Incidents → /tickets
│  ├─ Changes → /changes
│  ├─ Releases → /releases
│  ├─ Problems → /problems
│  ├─ Service requests → /service-requests
│  └─ Knowledge → /knowledge
├─ Service management
│  ├─ Configuration items → /configuration
│  ├─ Services → /services
│  ├─ SLA & calendars → /sla
│  └─ DCIM → /dcim
├─ Data
│  ├─ Data management → /data (data admin/approve or service catalogue manage permission)
│  ├─ Routing rules → /data/routing
│  ├─ Support queues → /data/support-queues
│  ├─ Teams & groups → /data/groups (data admin/approve or delegated groups permission)
│  └─ Customers → /customers
└─ Reports
   └─ Reports → /reports
```

**Secondary actions / menu links:**

- New incident → `/tickets/new` — app:tiny_tickets:tickets.create
- Data management (user menu) → `/data` — data admin/approve permission
- Security (user menu) → `/account/security`
- Privacy & data (user menu) → `/privacy`

### Scope Crepe sidebar trees

Portfolio sidebar shows projects; project pages swap the sidebar to a project-scoped tree with project switcher, project links, sprint branch, ceremony links and records.

- **Portfolio tree** (`tree`): Links to Projects, Portfolio roadmap and Delivery report, followed by a list of accessible projects.
- **Project switcher** (`tree`): Current project key/name plus quick links to other accessible projects.
- **Project links** (`tree`): Overview, Roadmap, Backlog & epics, Sprints (Scrum), Board (non-Scrum), PRINCE2 governance (when tailored).
- **Sprint and ceremonies branch** (`tree`): Current sprint items/board plus ceremony links: Planning, Standup, Review, Retrospective (Scrum); Standup/Flow review/Retrospective (Kanban); Standup/Phase gate/Lessons learned (Waterfall), both with Ceremony records count link.
- **New project** (`action`): Sidebar primary action opens the project creation form when the user can create projects.

### Doc Drawer library / drawer tree sidebar

Sidebar is replaced by a drawer tree: library mode lists owned/member drawers; drawer scope shows a root switcher, Drawer main page, New document (when editable), nested folder/page/file tree and empty states.

- **Drawer library** (`tree`): Library and inactive Bookmarks entries; list of drawers where the user is owner or member.
- **Drawer switcher** (`tree`): Dropdown listing accessible drawers; current drawer key/name.
- **Drawer node tree** (`tree`): Nested folders, pages and files with active highlighting, draft markers and links to page/file views; folder/page/file archive actions from node access.
- **New drawer** (`action`): Primary action for drawer managers.
- **New document** (`action`): Adds a page inside the active drawer when editable.

### Sale Sail CRM sidebar tree

Grouped sidebar with Pipeline and Tiny Tickets insight groups plus a Current lead group on lead detail pages.

```text
├─ Pipeline
│  ├─ Overview → /sale-sail
│  ├─ Campaigns → /sale-sail/campaigns
│  ├─ Cold calling → /sale-sail/cold-calling
│  ├─ Follow-ups → /sale-sail/follow-ups
│  ├─ Leads → /sale-sail/leads
│  ├─ Opportunities → /sale-sail/pipeline
│  ├─ Companies & contacts → /sale-sail/companies
│  ├─ Mail → /sale-sail/mail
│  ├─ Approvals → /sale-sail/approvals (app:sale_sail:offers.approve)
│  └─ Activities → /sale-sail/activities
└─ Tiny Tickets insight
   ├─ Tiny Tickets customers → /sale-sail/customers
   └─ Reports → /sale-sail/reports
```

- **Current lead group** (`tree`): On lead detail routes shows the current lead label linking back to that lead.
- **New lead** (`action`): Primary action opens the lead creation form.

### Skywriter sentence-case sidebar tree

Role-projected navigation groups in Microsoft sentence case: Fleet, Resources and Operations, with fallback groups when projection metadata is unavailable.

```text
├─ Fleet
│  ├─ Overview → /skywriter
│  ├─ Sites → /skywriter/sites
│  ├─ Site cells → /skywriter/site-cells
│  ├─ Hosts → /skywriter/hosts
│  └─ Virtual machines → /skywriter/virtual-machines
├─ Resources
│  ├─ Storage → /skywriter/storage
│  ├─ Networks → /skywriter/networks
│  ├─ Templates → /skywriter/templates
│  └─ Images → /skywriter/images
└─ Operations
   ├─ Operations → /skywriter/operations
   ├─ Plans → /skywriter/plans
   ├─ Usage → /skywriter/usage
   ├─ Billing → /skywriter/billing
   ├─ Backups → /skywriter/backups
   ├─ Recovery → /skywriter/recovery
   ├─ Upgrades → /skywriter/upgrades
   ├─ Healing → /skywriter/healing
   ├─ Alerts → /skywriter/alerts
   ├─ Approvals → /skywriter/approvals
   └─ Audit log → /skywriter/audit-log
```

- **Add site** (`action`): Primary action opens the site creation form.

### Work Plaza portal sidebar tree

Single Self service group with the seven portal tabs.

```text
└─ Self service
   ├─ Offerings → /plaza
   ├─ My requests → /plaza/requests
   ├─ My products → /plaza/products
   ├─ My incidents → /plaza/incidents
   ├─ Approvals → /plaza/approvals
   ├─ Feedback → /plaza/feedback
   └─ Help → /plaza/help
```

### Governance sidebar tree

Permission-filtered Governance links; hidden on plugin 403 pages.

```text
└─ Governance
   ├─ Lifecycle → /governance (governance view/manage/audit)
   ├─ Compliance → /governance/compliance (governance or compliance permission)
   ├─ Services → /governance/services (governance or compliance permission)
   ├─ Audit & evidence → /governance/audit (governance/audit permission)
   └─ Privacy & data rights → /governance/privacy (core:governance.privacy.manage)
```

## Surface: Public and unauthenticated surfaces (`public`)

Setup, sign-in, password recovery, unsubscribe, closure feedback, knowledge feedback and public privacy/trust pages.

### Screens

#### First-run setup wizard — `/setup`

Installs the product before any tenant exists. Multi-step wizard collects tenant, administrator, authentication and workspace details from the setup form template.

**Elements**

- **Setup wizard** (`form`): Step-by-step setup form rendered from config/forms/setup.json; Back/Next navigation, validation errors, review summary and completion submit.
- **Step progress and review** (`progress`): Shows current step and collects values; silently slugifies tenant name before final submission.
- **First-run guard** (`permission-gate`): Redirects to login/home once the installation is initialised.

**Endpoints (3):** `GET /api/setup/status`, `GET /api/meta/forms/{name}`, `POST /api/setup/complete`

#### Sign in — `/login`

Neutral organisation sign-in page with optional tenant selector, local email/password form, MFA challenge form and optional OIDC SSO button.

**Elements**

- **Organisation sign-in header** (`brand-header`): Shows organisation name/ITSM heading, tenant login message, enabled module summaries and tenant selector when multiple tenants exist.
- **Credentials form** (`form`): Email and password fields; submit signs in and redirects to intended route/main app.
- **MFA challenge form** (`form`): Code input shown after a password that requires a second factor; verifies TOTP/recovery code.
- **Single sign-on** (`action`): OIDC button when the tenant advertises an SSO display name; starts OIDC redirect.
- **Forgot password** (`action`): Link to password reset request page.

**Endpoints (4):** `GET /api/setup/status`, `POST /api/auth/login`, `POST /api/auth/mfa/verify`, `GET /api/auth/oidc/start`

#### Forgot password — `/forgot-password`

Requester enters work email (and optional tenant) to request a reset link through the mail outbox.

**Elements**

- **Password reset request form** (`form`): Email input; submits and shows a generic sent message.

**Endpoints (1):** `POST /api/auth/password/forgot`

#### Reset password / accept invitation — `/reset-password`

Tokenised password reset and invitation acceptance page. Links are single-use and tenant-scoped.

**Elements**

- **Set password form** (`form`): New password and confirmation inputs with password policy hint; missing/invalid token shows an error card.
- **Submit reset / accept invite** (`action`): Consumes the token via reset-password or invite-accept endpoint and shows completion state.

**Endpoints (2):** `POST /api/auth/password/reset`, `POST /api/auth/invite/accept`

#### Email unsubscribe — `/unsubscribe`

Landing page from email unsubscribe links. Opening the link changes nothing; the visitor must confirm before the preference is withdrawn.

**Elements**

- **Unsubscribe confirmation** (`form`): Explains the preference and offers Confirm/Keep updates buttons; result states for updated, already unsubscribed and error.
- **Public links** (`navigation`): Links to Privacy & data and sign-in page.

**Endpoints (1):** `POST /api/privacy/unsubscribe`

#### Post-closure feedback — `/feedback`

Tokenised public feedback form emailed after an incident closes; no sign-in required.

**Elements**

- **Satisfaction survey** (`form`): 1–5 star score, resolved question, comment, contact-consent checkbox and submit; handles already-submitted/missing/error states.

**Endpoints (2):** `GET /api/feedback/{token}`, `POST /api/feedback/{token}`

#### Knowledge article feedback — `/knowledge-feedback`

Tokenised public helpfulness survey for a knowledge article.

**Elements**

- **Helpfulness form** (`form`): Helpful/not helpful choice and optional comment; submit is disabled until a choice is made.

**Endpoints (2):** `GET /api/public/knowledge-feedback/{token}`, `POST /api/public/knowledge-feedback/{token}`

#### Privacy & data rights — `/privacy`

Dedicated sidebar-free privacy page: public/requester intake, privacy information cards, signed request status/verification and (for handlers) link to the staff privacy queue.

**Elements**

- **Privacy information** (`section`): Cards explaining stored data, where it lives, email behaviour, data-subject rights and security/retention.
- **Privacy request intake** (`form`): Request type, requester details and submission; returns acknowledgement/reference.
- **Request status and verification** (`section`): Signed-link status page showing request timeline, email verification button and export download when ready.
- **Governance queue link** (`navigation`): Handlers with privacy-manage permission see a link to the Governance privacy queue.

**Endpoints (5):** `GET /api/privacy/request-options`, `POST /api/privacy/requests`, `GET /api/privacy/requests/status`, `POST /api/privacy/requests/verify`, `GET /api/privacy/requests/export`

## Surface: Core / Administration and shared data (`core`)

Installation and tenant administration, identity/authentication, mail/outbox, integrations, translations, storage, personal security, shared data administration and teams.

### Administration sidebar

Global setup shell used for /admin routes. Groups are permission-filtered; app-contributed admin sections blend into matching groups.

```text
├─ Overview
│  └─ Overview → /admin/overview
├─ Installation
│  ├─ Tenants → /admin/tenants (platform administrators)
│  └─ Translations → /admin/i18n (core:admin.i18n)
├─ Tenant administration
│  ├─ Authentication → /admin/auth
│  ├─ Apps & plugins → /admin/apps
│  ├─ Users & roles → /admin/users
│  ├─ Storage → /admin/storage
│  ├─ Integrations & webhooks → /admin/integrations
│  └─ Workspace settings → /admin/tenants (non-master tenant administrators)
├─ Messaging
│  ├─ Mail accounts & delivery agents → /admin/mail
│  ├─ Outbox & email log → /admin/notifications
│  ├─ Notification bindings → /admin/notification-settings (Tiny Tickets notification/mail/admin permission)
│  └─ Sale Sail mail → /admin/sale-sail/mail (sale_sail mail/admin permission)
└─ Infrastructure
   └─ Skywriter settings → /admin/skywriter/settings (Skywriter settings/admin permission)
```

### Screens

#### Administration console — `/admin`, `/admin/overview`, `/admin/auth`, `/admin/apps`

Combined installation/tenant administration overview, authentication handler/directory settings and app/plugin manifest configuration. The selected section follows the route (/admin/overview, /admin/auth, /admin/apps).

**Elements**

- **Administration header** (`page-header`): Title/subtitle and primary administration actions; audit/context links and overview panels for tenant identity, apps, limits, storage and shared admin shortcuts.
- **Overview dashboard** (`section`): Cards linking to users, mail, tenants, storage, integrations, auth and apps; tenant quotas and identity-federation/connected-installation controls.
- **Authentication handler and directory section** (`section`): Current auth backend (local/LDAP/OIDC), password/MFA/session security settings, directory connection test, group-to-role mappings, backend switch and sync status/errors.
- **Apps & plugins section** (`section`): Manifest cards for each app, enable/disable toggles, cross-app grant checkboxes and audit, service-principal client credential create/rotate/revoke, provider endpoint allowlist and provider status.
- **Quotas / auth security / federation / directory modals** (`modal`): Dialogs to edit quotas, authentication security, trusted federation peers/credentials, directory config/mappings, local admin conversion and service credentials.

**Endpoints (24):** `GET /api/auth/context`, `GET /api/auth/events`, `POST /api/federation/peers/{peerId}/handshake`, `POST /api/federation/peers/{peerId}/rotate-credential`, `DELETE /api/federation/peers/{peerId}`, `PATCH /api/federation/peers/{peerId}`, `POST /api/federation/peers`, `POST /api/platform/apps/{appId}/credentials/{credentialId}/revoke`, `POST /api/platform/apps/{appId}/credentials/{credentialId}/rotate`, `POST /api/platform/apps/{appId}/credentials`, `PATCH /api/platform/apps/{appId}/grants`, `GET /api/platform/overview`, `GET /api/tenants/{tenantId}/auth-config`, `PUT /api/tenants/{tenantId}/auth-config`, `POST /api/tenants/{tenantId}/directory/backend`, `PUT /api/tenants/{tenantId}/directory/role-mappings`, `POST /api/tenants/{tenantId}/directory/sync-groups`, `POST /api/tenants/{tenantId}/directory/test`, `GET /api/tenants/{tenantId}/directory`, `PUT /api/tenants/{tenantId}/directory`, `GET /api/tenants/{tenantId}/quotas`, `PUT /api/tenants/{tenantId}/quotas`, `GET /api/users`, `PATCH /api/workspace/plugins/{id}`

#### Tenants & workspace settings — `/admin/tenants`

Master administrators manage all tenants (create, edit branding/timezone/support email, clone/import/export/delete, demo tenant, switch workspace) and approval policy; tenant admins edit only their own workspace settings.

**Elements**

- **Tenant table** (`table`): Tenant name/slug/contact/timezone/branding and row actions: switch workspace, export layout/full, import bundle, edit, delete.
- **Add tenant / Add demo tenant** (`action`): Creates a tenant through form modal or demo seed confirmation.
- **Clone from bundle** (`action`): Creates a tenant from an exported layout bundle.
- **Workspace plugins and approval policy** (`section`): Per-tenant app enablement summary and strict four-eyes approval toggle where permitted.
- **Directory/role mapping and tenant modals** (`modal`): LDAP/AD directory settings and group-to-role mappings, demo confirm, delete confirm.

**Endpoints (15):** `GET /api/auth/context`, `POST /api/auth/switch-tenant`, `POST /api/tenants/{id}/delete`, `GET /api/tenants/{id}/export`, `POST /api/tenants/{id}/import`, `PATCH /api/tenants/{id}`, `PUT /api/tenants/{tenantId}/directory/role-mappings`, `GET /api/tenants/{tenantId}/directory`, `PUT /api/tenants/{tenantId}/directory`, `POST /api/tenants/clone`, `POST /api/tenants/demo`, `GET /api/tenants`, `POST /api/tenants`, `PATCH /api/workspace/plugins/{id}`, `GET /api/workspace/plugins`

#### Users & roles — `/admin/users`

Manage tenant users, role assignments, team membership, invitations, directory-backed accounts and API tokens.

**Elements**

- **People table** (`table`): Name/email/type/roles/groups/status/actions; row actions edit, invite, API tokens, deactivate/activate.
- **Add local user** (`action`): Creates a local account using config/forms/user.json.
- **Add from directory** (`action`): Searches LDAP/AD users and adds selected directory account.
- **API tokens modal** (`modal`): Lists user tokens; create new token (shown once) and revoke existing tokens.
- **Edit/deactivate confirmations** (`modal`): Edit user assignments or confirm deactivation.

**Endpoints (10):** `GET /api/auth/context`, `GET /api/directory/users`, `POST /api/users/{id}/invite`, `DELETE /api/users/{id}/tokens/{tokenId}`, `GET /api/users/{id}/tokens`, `POST /api/users/{id}/tokens`, `DELETE /api/users/{id}`, `PATCH /api/users/{id}`, `GET /api/users`, `POST /api/users`

#### Mail accounts & delivery agents — `/admin/mail`

Manage central sender mail accounts, delivery-agent heartbeats and outbox delivery configuration; import/export account templates.

**Elements**

- **Mail accounts** (`table`): Sender identity/address/provider/enabled/status with add/edit actions.
- **Delivery agents & heartbeats** (`section`): Mail agent setup configuration, agent status and API-token generation.
- **Mail account add/edit** (`modal`): Data-driven mail account form.
- **Mail agent config** (`modal`): Shows agent environment/config blueprint and creates agent token when needed.
- **Import / export accounts** (`action`): CSV/JSON account import and export.

**Endpoints (8):** `GET /api/mail-accounts/export`, `POST /api/mail-accounts/import`, `GET /api/mail-agent/setup`, `GET /api/mail-agents`, `PATCH /api/mail-queues/{id}`, `GET /api/mail-queues`, `POST /api/mail-queues`, `POST /api/users/{id}/tokens`

#### Outbox & email log — `/admin/notifications`

Review transactional email outbox messages and retry failed deliveries; recipients are masked and bodies are not returned in the list.

**Elements**

- **Outbox table** (`table`): Queued/sent/failed rows with type, masked recipient, linked incident, timestamps and retry action.
- **Retry delivery** (`action`): Retries an individual failed/queued outbox message.

**Endpoints (2):** `POST /api/notifications/{id}/retry`, `GET /api/notifications`

#### Notification bindings — `/admin/notification-settings`

Tiny Tickets app-level bindings to central mail accounts for default notifications and per-queue inbound/outbound mail.

**Elements**

- **Default notification account** (`form`): Selects the default central mail account for Tiny Tickets notifications.
- **Support queue bindings** (`form`): Per-queue mail account and inbound binding settings; save applies all bindings.

**Endpoints (2):** `GET /api/notifications/settings`, `PATCH /api/notifications/settings`

#### Integrations & webhooks — `/admin/integrations`

Manage tenant-scoped outbound webhook subscriptions, send test pings and inspect/retry delivery log. Signing secrets are write-only.

**Elements**

- **Webhook subscriptions** (`table`): Name/url/events/status; add, edit, send test ping and delete actions.
- **Delivery log** (`table`): Recent deliveries with status, event, response and retry action.
- **Registration/deletion dialogs** (`modal`): Subscription form (URL, event selection, write-only secret) and delete confirmation.

**Endpoints (6):** `POST /api/webhooks/deliveries/{id}/retry`, `POST /api/webhooks/subscriptions/{id}/test`, `DELETE /api/webhooks/subscriptions/{id}`, `PATCH /api/webhooks/subscriptions/{id}`, `POST /api/webhooks/subscriptions`, `GET /api/webhooks`

#### Tenant storage — `/admin/storage`

Configure and test the isolated tenant volume backend (JSON directory, SQLite file or PostgreSQL DB) and blob storage/region; credentials are write-only.

**Elements**

- **Storage profile form** (`form`): Driver selection, path/DSN and connection fields, blob path/region and save action.
- **Test connection** (`action`): Posts current storage config for connection testing and shows result.

**Endpoints (3):** `POST /api/tenants/{tenantId}/storage/test`, `GET /api/tenants/{tenantId}/storage`, `PUT /api/tenants/{tenantId}/storage`

#### Translations — `/admin/i18n`

Installation translation editor for browser message catalogs; shows missing/stub/placeholder-mismatch states and saves locale edits.

**Elements**

- **Message catalog table** (`table`): Searchable key list with status/locale values and gap flags.
- **Translation editor** (`form`): Edit selected key in each locale and save catalog changes.

**Endpoints (2):** `PATCH /api/admin/i18n/{locale}`, `GET /api/admin/i18n`

#### Security & sessions — `/account/security`

Personal account security: enable/disable TOTP MFA, view recovery codes and list/revoke active sessions.

**Elements**

- **Multi-factor authentication** (`section`): Status badge, recovery-codes remaining, Enable MFA / Disable MFA actions.
- **Active sessions** (`table`): Provider/IP/client/created/last-seen and current marker; revoke one session or all other sessions.
- **MFA enrollment and recovery codes** (`modal`): Secret key, otpauth URI, confirmation code and one-time recovery-code display; disable/revoke confirmations.

**Endpoints (7):** `POST /api/auth/mfa/begin`, `POST /api/auth/mfa/confirm`, `POST /api/auth/mfa/disable`, `GET /api/auth/mfa/status`, `DELETE /api/auth/sessions/{id}`, `POST /api/auth/sessions/revoke-others`, `GET /api/auth/sessions`

#### Data management — `/data`

Shared data administration: categories, option lists, SLA environments, service catalogue, contributed resources, maker-checker approvals and audit log; supports app-scoped views via query parameters.

**Elements**

- **Data management tabs** (`tabs`): Permission-filtered tabs: Categories, Lists, SLA, Catalogue, Resources, Approvals/My changes, Log (or app-scoped Lists/Resources).
- **Categories table** (`table`): Object type filter; key/label/description/source/status and edit/deactivate actions for custom entries.
- **Option lists table** (`table`): List-key selector; entries with appearance/icon/color/sort order/source/status and edit/deactivate actions.
- **SLA environments table** (`table`): Custom SLA environment entries with edit action.
- **Service catalogue table** (`table`): Catalogue entries, request fields summary and pricing; add/edit/deactivate actions.
- **Contributed data resources** (`section`): App-contributed resource links/cards with open actions.
- **Data change approvals and log** (`table`): Pending maker-checker changes with approve/reject actions; audit log timeline with event/search filters.
- **Category/list/SLA/catalogue/reject dialogs** (`modal`): Data-driven forms for create/edit, deactivation confirmations and reject-with-reason.

**Endpoints (18):** `DELETE /api/categories/{id}`, `PATCH /api/categories/{id}`, `GET /api/categories`, `POST /api/categories`, `POST /api/data-changes/{id}/approve`, `POST /api/data-changes/{id}/reject`, `GET /api/data-changes`, `GET /api/data-management-log`, `DELETE /api/lists/{listKey}/{id}`, `PATCH /api/lists/{listKey}/{id}`, `GET /api/lists`, `POST /api/lists`, `DELETE /api/service-catalog/{id}`, `PATCH /api/service-catalog/{id}`, `GET /api/service-catalog`, `POST /api/service-catalog`, `PATCH /api/sla-levels/{id}`, `GET /api/sla-levels`

#### Teams & groups — `/data/groups`

Shared team/group identity used for membership, scoped permissions and application ACLs; link to users and support-queue configuration.

**Elements**

- **Teams table** (`table`): Name/code/description, member summary/names, status and row actions edit, deactivate/activate.
- **Add team** (`action`): Opens team creation form.
- **Create/edit/deactivate team** (`modal`): Data-driven team form and deactivation confirmation; refreshes context after changes.

**Endpoints (5):** `GET /api/auth/context`, `DELETE /api/groups/{id}`, `PATCH /api/groups/{id}`, `GET /api/groups`, `POST /api/groups`

## Surface: Tiny Tickets (`tiny_tickets`)

ITSM service desk: incidents, views, requests, knowledge, problems, changes, releases, improvement, customers, CMDB/DCIM, service profiles, SLA, reports and Tiny Tickets data settings.

### Tiny Tickets sidebar

Grouped Tiny Tickets navigation in old order plus New incident primary action.

```text
├─ Service desk
│  ├─ Dashboard → /dashboard
│  ├─ Views → /views
│  ├─ Incidents → /tickets
│  ├─ Changes → /changes
│  ├─ Releases → /releases
│  ├─ Problems → /problems
│  ├─ Service requests → /service-requests
│  └─ Knowledge → /knowledge
├─ Service management
│  ├─ Configuration items → /configuration
│  ├─ Services → /services
│  ├─ SLA & calendars → /sla
│  └─ DCIM → /dcim
├─ Data
│  ├─ Data management → /data (data admin/approve or service catalogue manage permission)
│  ├─ Routing rules → /data/routing
│  ├─ Support queues → /data/support-queues
│  ├─ Teams & groups → /data/groups (data admin/approve or delegated groups permission)
│  └─ Customers → /customers
└─ Reports
   └─ Reports → /reports
```

### Screens

#### Dashboard — `/dashboard`

Incident desk overview: KPI cards, recent incidents table, major incident panel, SLA-attention list and staff assigned-to-you queue.

**Elements**

- **Welcome header and actions** (`page-header`): Personal welcome, tenant subtitle, All incidents and New incident actions.
- **Incident KPI cards** (`summary-cards`): Open incidents, unassigned, SLA breached and resolved today with contextual hints.
- **Recent incidents** (`table`): Recent incident rows linking to detail with status/priority badges.
- **Major incidents panel** (`section`): Active major incidents with status/priority, next update due and incident commander.
- **Needs attention** (`section`): SLA-breached/at-risk incidents with links to detail.
- **Assigned to you** (`section`): Staff-only queue of the user open incidents with Open queue link.

**Endpoints (1):** `GET /api/tickets/dashboard`

#### Incidents — `/tickets`

Incident queue for staff or requesters with server-side pagination/search/sort and rich filters; staff get ownership/SLA columns and create action.

**Elements**

- **Incident filters** (`filters`): Status, opened-by me (staff), priority, support group, assignee (me/unassigned/user), archived state, date range and Clear.
- **Incident queue table** (`table`): Number/title/requester/category, status, priority, ownership/SLA and updated columns; row opens detail; server-side search/sort/pagination.
- **New incident** (`action`): Opens incident creation page when permitted.

**Endpoints (1):** `GET /api/tickets`

#### Report an incident — `/tickets/new`

Incident creation page rendered from ticket_create form with priority/SLA guidance and knowledge suggestions.

**Elements**

- **Incident creation form** (`form`): Data-driven requester/title/description/category/priority/impact/urgency/CI fields with validation and submit.
- **Priority matrix and SLA side panel** (`section`): Explains how priority is calculated and next steps/email privacy.
- **Possible knowledge matches** (`section`): Suggests knowledge articles while typing.

**Endpoints (2):** `POST /api/tickets`, `GET /api/knowledge/suggestions`

#### Incident detail — `/tickets/:id`

Full incident workspace: summary, description/resolution, timeline, side panels for people/classification/SLA/audit and workflow actions.

**Elements**

- **Incident summary and side panels** (`detail`): Number/title/status/priority/requester/assignee/queue/CI links, SLA clocks, classification and audit metadata.
- **Timeline and comments** (`timeline`): Chronological events, public/internal updates and comment composer.
- **Edit / Add update** (`action`): Data-driven ticket edit and comment/update dialogs.
- **Major incident controls** (`action`): Declare/undeclare major incident, major incident command panel, post update, link/unlink child incidents.
- **Attachments / tasks / approvals / knowledge** (`section`): Embedded panels for evidence, workflow tasks, approvals and knowledge links where permitted.

**Endpoints (10):** `POST /api/tickets/{id}/comments`, `GET /api/tickets/{id}`, `PATCH /api/tickets/{id}`, `DELETE /api/tickets/{ticketId}/major-incident/children/{childTicketId}`, `POST /api/tickets/{ticketId}/major-incident/children`, `POST /api/tickets/{ticketId}/major-incident/declare`, `POST /api/tickets/{ticketId}/major-incident/undeclare`, `POST /api/tickets/{ticketId}/major-incident/updates`, `GET /api/tickets/{ticketId}/major-incident`, `PATCH /api/tickets/{ticketId}/major-incident`

#### Views — `/views`

Saved cross-entity search profiles combining incidents, changes, requests, problems, knowledge and CIs; private/shared views, shared tenant default and personal default.

**Elements**

- **Saved views list** (`section`): Grouped results for saved views with counts and result rows linking to records.
- **New view** (`action`): Opens saved-view creation form.
- **Edit / delete / set default** (`action`): Edit view definition, delete with confirmation, set personal or shared default.

**Endpoints (6):** `POST /api/views/{id}/default`, `GET /api/views/{id}/results`, `DELETE /api/views/{id}`, `PATCH /api/views/{id}`, `GET /api/views`, `POST /api/views`

#### Service requests — `/service-requests`

Catalogue requests list and workflow separate from incidents; requesters and staff see scoped requests and act on approvals/fulfilment.

**Elements**

- **Service requests table** (`table`): Request number/title/catalogue item/requester/status/updated and row open.
- **New request** (`action`): Opens catalogue-backed request form with dynamic request fields.
- **Open / action request** (`action`): Detail view and workflow actions (approve/reject/cancel/fulfil/reopen as permitted).

**Endpoints (6):** `GET /api/assets`, `GET /api/service-catalog`, `POST /api/service-requests/{id}/action`, `GET /api/service-requests/{id}`, `GET /api/service-requests`, `POST /api/service-requests`

#### Knowledge base — `/knowledge`

KCS knowledge articles, known-error workarounds and service coverage; supports article create/edit, workflow actions, versions and feedback.

**Elements**

- **Knowledge article list** (`table`): Search/filter, status/audience/review metadata and row open.
- **New article** (`action`): Opens article creation form.
- **Article view/edit and version history** (`modal`): Read article, submit feedback, perform workflow action, edit article and restore a previous version.

**Endpoints (8):** `POST /api/knowledge/{id}/action`, `POST /api/knowledge/{id}/feedback`, `POST /api/knowledge/{id}/versions/{version}/restore`, `GET /api/knowledge/{id}/versions`, `GET /api/knowledge/{id}`, `PATCH /api/knowledge/{id}`, `GET /api/knowledge`, `POST /api/knowledge`

#### Problems — `/problems`

Problem management list with Open / Known errors / Past tabs, search and create action.

**Elements**

- **Problem filters** (`filters`): Opened-by me filter and search.
- **Problem state tabs** (`tabs`): Open, Known errors and Past buckets with counts.
- **Problems table** (`table`): Reference/title/description/workaround/affected CIs, status/priority/owner, updated and row link.
- **New problem** (`action`): Opens problem creation form.

**Endpoints (2):** `GET /api/problems`, `POST /api/problems`

#### Problem detail — `/problems/:id`

Problem record with investigation workaround, root cause, affected CIs and workflow actions.

**Elements**

- **Problem summary** (`detail`): Reference/title/status/priority/owner/description/workaround/root cause and linked CIs.
- **Problem workflow actions** (`action`): Edit, Start investigation, Declare known error, Resolve, Close, Reopen, Cancel as allowed.
- **Problem timeline** (`timeline`): Chronological activity and audit events.

**Endpoints (3):** `POST /api/problems/{id}/transition`, `GET /api/problems/{id}`, `PATCH /api/problems/{id}`

#### Changes — `/changes`

Change overview for current/upcoming/past changes; change roles see full scoped list and New change, CI owners get basic read-only view for their CIs.

**Elements**

- **Change timeframe tabs** (`tabs`): Current, upcoming and past change buckets with counts/collisions.
- **Changes table** (`table`): Change reference/title/type/risk/status/schedule/updated and row link.
- **New change** (`action`): Change managers open the new change request page.

**Endpoints (1):** `GET /api/changes`

#### New change request — `/changes/new`

Creates a draft change from the change form with approval procedure, collision handling and nearby calendar context.

**Elements**

- **Change request form** (`form`): Data-driven change fields, affected CIs, plans/rollback and validation.
- **Approval and collision guidance** (`section`): Explains approval procedure, collision handling, visibility and nearby calendar windows.

**Endpoints (3):** `GET /api/change-templates`, `GET /api/changes/calendar`, `POST /api/changes`

#### Change templates — `/change-templates`

Manage reusable standard change models with prefilled content, recurring UTC windows and pre-approval; applying snapshots name/version.

**Elements**

- **Change templates table** (`table`): Template rows with active/standard state, recurring window summary and edit/deactivate actions.
- **New template / Edit / Deactivate** (`action`): Template form and deactivation confirmation.

**Endpoints (4):** `DELETE /api/change-templates/{id}`, `PATCH /api/change-templates/{id}`, `GET /api/change-templates`, `POST /api/change-templates`

#### Change calendar — `/change-calendar`

Month view of changes, change freezes and maintenance windows; manage windows and see release deployment windows.

**Elements**

- **Month calendar grid** (`section`): Changes plotted on month days with navigation and colour cues.
- **Freezes & maintenance windows** (`table`): Window rows with add/edit/delete actions.
- **Release windows** (`table`): Releases with UTC windows listed for the month.
- **Window add/edit and delete confirmation** (`modal`): Calendar window form and deletion prompt.

**Endpoints (4):** `DELETE /api/change-calendar/windows/{id}`, `PATCH /api/change-calendar/windows/{id}`, `POST /api/change-calendar/windows`, `GET /api/changes/calendar`

#### Change detail — `/changes/:id`

Full change record for change roles (plans, approvals, collisions, schedule, timeline, workflow) or limited read-only basic view for CI owners.

**Elements**

- **Change summary and schedule** (`detail`): Reference/title/status/risk/type/owner, planned/implementation schedule and affected CIs.
- **Implementation SLA, plans and approval** (`section`): SLA clock, implementation plan/rollback plan, approval and implementation status.
- **Collisions, change freezes and schedule** (`section`): Collision warnings/freezes for affected CIs plus schedule of owned CIs.
- **Audit timeline** (`timeline`): Chronological change events.
- **Change workflow actions** (`action`): Edit, Submit for approval, Approve, Reject, Start implementation, Record outcome, Cancel as permitted with confirmations/modals.

**Endpoints (8):** `POST /api/changes/{id}/approve`, `POST /api/changes/{id}/cancel`, `POST /api/changes/{id}/complete`, `POST /api/changes/{id}/reject`, `POST /api/changes/{id}/start`, `POST /api/changes/{id}/submit`, `GET /api/changes/{id}`, `PATCH /api/changes/{id}`

#### Releases — `/releases`

Releases and deployment management list scoped to change roles; create planned releases and open detail for go/no-go and outcome.

**Elements**

- **Releases table** (`table`): Release reference/name/status/UTC window/owner/updated and row open.
- **New release** (`action`): Opens release creation form.

**Endpoints (2):** `GET /api/releases/{id}`, `GET /api/releases`

#### Release detail — `/releases/:id`

Release workspace: linked changes, UTC deployment window, go/no-go checklist, start/outcome/rollback, linked incidents, PIRs and improvement actions.

**Elements**

- **Release summary and schedule** (`detail`): Reference/name/status, UTC deployment window and linked changes.
- **Go/no-go checklist and deployment checks** (`section`): Checklist items with saved state and execution readiness.
- **Release workflow actions** (`action`): Edit, Mark ready, Start deployment, Record outcome, Cancel with modals.
- **Follow-up: PIRs and improvement actions** (`section`): Create draft PIR or improvement action linked to the release.
- **Audit timeline and linked incidents** (`timeline`): Release timeline plus incidents linked to the release.

**Endpoints (8):** `POST /api/improvement-actions`, `POST /api/pirs`, `POST /api/releases/{id}/cancel`, `POST /api/releases/{id}/outcome`, `POST /api/releases/{id}/ready`, `POST /api/releases/{id}/start`, `GET /api/releases/{id}`, `PATCH /api/releases/{id}`

#### Improvement report — `/improvement`, `/reports/improvement`

Continual improvement workspace combining post-closure CSAT feedback, post-incident reviews and the owned improvement action register.

**Elements**

- **Post-closure feedback** (`table`): Feedback responses/ratings/comments linked to incidents.
- **Post-incident reviews** (`table`): PIR rows with edit, workflow and delete actions.
- **Improvement register** (`table`): Owned improvement actions with due dates, edit and delete actions.
- **New PIR / New action** (`action`): Creation dialogs.
- **Tasks & approvals workflow** (`modal`): Embedded tasks/approval panel for a PIR.

**Endpoints (9):** `GET /api/feedback`, `DELETE /api/improvement-actions/{id}`, `PATCH /api/improvement-actions/{id}`, `GET /api/improvement-actions`, `POST /api/improvement-actions`, `PATCH /api/pirs/{id}`, `GET /api/pirs`, `POST /api/pirs`, `GET /api/tickets`

#### Customers — `/customers`

Customer organisations, contacts, sites and contracts/entitlements; directory users become contacts on demand.

**Elements**

- **Customer sections** (`tabs`): Organisations, Contacts, Sites and Contracts tabs/views.
- **Customer records tables** (`table`): Organisation/contact/site/contract rows with search/sort and row actions.
- **New organisation / contact / site / contract** (`action`): Creation forms for each record type.
- **Edit records** (`action`): Edit forms for organisations, contacts, sites and contracts.

**Endpoints (13):** `GET /api/auth/context`, `PATCH /api/customers/contacts/{id}`, `GET /api/customers/contacts`, `POST /api/customers/contacts`, `PATCH /api/customers/contracts/{id}`, `GET /api/customers/contracts`, `POST /api/customers/contracts`, `PATCH /api/customers/organisations/{id}`, `GET /api/customers/organisations`, `POST /api/customers/organisations`, `PATCH /api/customers/sites/{id}`, `GET /api/customers/sites`, `POST /api/customers/sites`

#### Configuration items — `/configuration`, `/my-cis`

CMDB register of services, software, servers, network gear and rooms/racks; /my-cis is the same register filtered to CIs owned by the user.

**Elements**

- **Configuration items table** (`table`): CI number/name/type/lifecycle/criticality/ownership/support group and row actions view/edit/decommission/reactivate.
- **CI filters** (`filters`): Search/type/lifecycle filters and owned-CI scope on /my-cis.
- **Add CI** (`action`): Creates a CI via data-driven asset form; edit and decommission/reactivate modals.
- **CI detail card** (`detail`): Type-specific fields, ownership, rack placement, dependencies, network interfaces, custom fields, compliance, linked incidents and attachments.

**Endpoints (7):** `POST /api/assets/{id}/decommission`, `POST /api/assets/{id}/reactivate`, `GET /api/assets/{id}`, `PATCH /api/assets/{id}`, `GET /api/assets`, `POST /api/assets`, `GET /api/auth/context`

#### DCIM — `/dcim`

Data-centre rack view with cascading country/location/room filters, rack grid placement, drag/drop moves and unracked device list.

**Elements**

- **DCIM filters** (`filters`): Country → location → room cascading selects and equipment search.
- **Rack grid** (`section`): Rack elevation grid with servers/switches placed by rack unit; drag/drop or move requests prompt confirmation.
- **Unracked devices** (`section`): List of unracked servers/switches available to place.
- **New CI in rack** (`modal`): Creates a CI directly at a selected rack unit.

**Endpoints (3):** `PATCH /api/assets/{id}`, `GET /api/assets`, `POST /api/assets`

#### Services — `/services`, `/services/:id`

Service profile workspace combining ownership, commitments, operations, risk, customer contracts and improvement data for each service.

**Elements**

- **Service list** (`table`): Service profile rows with ownership/health/commitments and row open; New service action.
- **Service profile detail** (`detail`): Ownership, risks/attention, commitments/contract, dependencies, vulnerabilities, knowledge/PIRs, improvement actions, backlog and recent activity.
- **New service** (`action`): Creates a service CI through the asset form.

**Endpoints (3):** `POST /api/assets`, `GET /api/services/{id}/profile`, `GET /api/services`

#### SLA & calendars — `/sla`

Tenant business calendars, SLA policy, escalation alert log and CI criticality × environment support matrix.

**Elements**

- **Business calendars** (`table`): Calendars with timezone, working intervals, holidays and assignments; add/edit/delete actions.
- **Tenant SLA policy** (`section`): Pause statuses, service-request/change targets and near-breach threshold with Edit policy modal.
- **Escalation alert log** (`table`): Idempotent SLA alert rows with state and targets.
- **Criticality × environment matrix** (`section`): Support-level matrix for CI combinations.

**Endpoints (8):** `GET /api/sla-alerts`, `DELETE /api/sla-calendars/{id}`, `PATCH /api/sla-calendars/{id}`, `GET /api/sla-calendars`, `POST /api/sla-calendars`, `GET /api/sla-levels`, `GET /api/sla-policy`, `PATCH /api/sla-policy`

#### Reports — `/reports`

Service-owner reports for owned CIs/services: CMDB health, SLA trends, knowledge coverage, backlog, CSAT and vulnerabilities; links to operations, improvement and KPI reports.

**Elements**

- **Service owner report** (`section`): Owned CI/service counts, CMDB health, SLO trends, KCS coverage, backlog and satisfaction summary.
- **Vulnerability summary** (`section`): Finding counts and summary for owned CIs.
- **Report links** (`navigation`): Links to operations dashboard, improvement and KPI report where permitted.

**Endpoints (2):** `GET /api/reports/service-owner`, `GET /api/services`

#### Operations report — `/reports/operations`

Cross-service operations dashboard: top risks, reliability, workload, priority incidents, service health and active change pipeline.

**Elements**

- **Operations KPIs** (`summary-cards`): Incident trends, escalation/priority, SLA risk, workload and service health metrics.
- **Top risks and reliability summary** (`section`): Risk list plus satisfaction/reliability indicators.
- **Support workload and priority incidents** (`section`): Queue/assignee workload and priority/major incident rows.
- **Service health and active changes** (`section`): Per-service health cards and active change pipeline table.

**Endpoints (1):** `GET /api/operations/dashboard`

#### KPI report — `/reports/kpis`

Manager KPI report with bounded reporting read model, date/timezone/filter controls, customer & contract dashboard, CSV export and scheduled report subscriptions.

**Elements**

- **Report filters** (`filters`): Date range, timezone and metric filters; apply/reset.
- **KPI report results** (`section`): Metric rows with formats, definitions and generated timestamp; Export CSV action.
- **Customer & contract dashboard** (`section`): Organisation and contract detail rows.
- **Scheduled KPI reports** (`section`): Subscription list with Run now, Edit, Delete and New scheduled report actions; recent report runs.

**Endpoints (9):** `GET /api/reports/kpis/export`, `GET /api/reports/kpis`, `GET /api/reports/runs`, `POST /api/reports/subscriptions/{id}/run`, `DELETE /api/reports/subscriptions/{id}`, `PATCH /api/reports/subscriptions/{id}`, `GET /api/reports/subscriptions`, `POST /api/reports/subscriptions`, `GET /api/services`

#### Routing rules — `/data/routing`

Ordered first-match incident routing rules managed from routing_rule form with dry-run routing test dialog.

**Elements**

- **Routing rules table** (`table`): Order/name/conditions/actions/status and edit/delete actions.
- **Add rule** (`action`): Creates a routing rule.
- **Test routing** (`action`): Template-driven test dialog previews which rule matches sample incident input.

**Endpoints (6):** `GET /api/meta/forms/{name}`, `DELETE /api/routing-rules/{id}`, `PATCH /api/routing-rules/{id}`, `POST /api/routing-rules/test`, `GET /api/routing-rules`, `POST /api/routing-rules`

#### Support queues — `/data/support-queues`

Tiny Tickets queue settings layered over shared teams: routing strategy and mail account/inbound bindings.

**Elements**

- **Support queues table** (`table`): Queue name, members, default routing strategy and mail binding summary; Configure support queue action.
- **Support queue configuration** (`modal`): Queue routing strategy and mail account/inbound binding form.

**Endpoints (2):** `PATCH /api/support-queues/{id}`, `GET /api/support-queues`

## Surface: Scope Crepe (`scope_crepe`)

Project delivery workspace: portfolio, roadmap, projects, backlog/board/sprint planning/standup/ceremonies/PRINCE2 and work items.

### Scope Crepe sidebar trees

Portfolio sidebar shows projects; project pages swap the sidebar to a project-scoped tree with project switcher, project links, sprint branch, ceremony links and records.

- **Portfolio tree** (`tree`): Links to Projects, Portfolio roadmap and Delivery report, followed by a list of accessible projects.
- **Project switcher** (`tree`): Current project key/name plus quick links to other accessible projects.
- **Project links** (`tree`): Overview, Roadmap, Backlog & epics, Sprints (Scrum), Board (non-Scrum), PRINCE2 governance (when tailored).
- **Sprint and ceremonies branch** (`tree`): Current sprint items/board plus ceremony links: Planning, Standup, Review, Retrospective (Scrum); Standup/Flow review/Retrospective (Kanban); Standup/Phase gate/Lessons learned (Waterfall), both with Ceremony records count link.
- **New project** (`action`): Sidebar primary action opens the project creation form when the user can create projects.

### Screens

#### Projects portfolio — `/projects`

Project portfolio list with Scrum/Kanban/Waterfall filters, delivery progress and project creation.

**Elements**

- **Portfolio filters** (`filters`): Type/status/search filters and counts by methodology.
- **Project cards/table** (`section`): Each accessible project with key/name/type/status/progress/owner and link to overview.
- **New project** (`action`): Opens data-driven project creation form.

**Endpoints (2):** `GET /api/projects`, `POST /api/projects`

#### Roadmap / portfolio roadmap — `/roadmap`, `/portfolio/roadmap`

Project-local epic roadmap and portfolio roadmap with timeline bars, filters, dependency view and epic creation across accessible projects.

**Elements**

- **Roadmap filters** (`filters`): Project/status/type filters; project-local vs portfolio mode.
- **Timeline bars** (`section`): Epics placed on a timeline with dates display-only and dependency markers.
- **Dependency view** (`table`): Blocked-by/depends-on relationships with linked work items.
- **New epic** (`action`): Creates an epic in the selected project.

**Endpoints (2):** `POST /api/projects/{projectId}/work-items`, `GET /api/projects/roadmap`

#### Delivery report — `/portfolio/report`

Portfolio delivery report with progress, points/hours, forecast vs completed cost grouped by currency, ceremony/decision records, PRINCE2 summaries and linked risks/blockers; print/export.

**Elements**

- **Portfolio delivery summary** (`summary-cards`): Aggregated progress, effort/cost and ceremony/decision counts grouped by currency.
- **Projects, risks and blockers** (`section`): Per-project delivery rollups plus linked incident/problem risks and blockers.
- **Print / Export** (`action`): Print report and export JSON/CSV.

**Endpoints (1):** `GET /api/projects/report`

#### Project overview — `/projects/:id`

Project detail with delivery stats, active sprint, cost forecast, methodology/ceremonies, insight charts, delivery links, linked work rationale, ceremony records and details.

**Elements**

- **Project actions** (`page-header`): New work item, Access, Edit, Archive/Restore project actions.
- **Delivery stats** (`summary-cards`): Work item totals, progress percentage, forecast cost and active sprint summary.
- **Methodology, forecast and insights** (`section`): Configured ceremonies/techniques/definition of done, cost forecast table and interactive burn-up/velocity/cost charts with date range controls.
- **Delivery views and linked context** (`section`): Quick links to backlog, board, planning, ceremonies, standup, records, roadmap, PRINCE2; linked incidents/problems; recent ceremony records; project details; waterfall phases.
- **Edit/New work item/Access/Archive dialogs** (`modal`): Project edit, new work item, access-control and archive confirmation modals.

**Endpoints (6):** `POST /api/projects/{id}/archive`, `GET /api/projects/{id}/forecast-series`, `POST /api/projects/{id}/restore`, `GET /api/projects/{id}`, `PATCH /api/projects/{id}`, `POST /api/projects/{projectId}/work-items`

#### Project backlog — `/projects/:id/backlog`

Project backlog with epics, prioritised work items and sprint buckets, client-side filters and create/edit forms.

**Elements**

- **Backlog filters** (`filters`): Type/status/keyword filters and sprint/epic grouping.
- **Backlog and epic lists** (`section`): Epic cards/rows and work items with status/priority/points/assignee; edit action.
- **New work item** (`action`): Creates a story/task/bug/epic from the project form.

**Endpoints (3):** `GET /api/projects/{id}/backlog`, `POST /api/projects/{projectId}/work-items`, `PATCH /api/work-items/{id}`

#### Project board — `/projects/:id/board`

Delivery board with methodology status columns, Kanban WIP limits, quick status moves and drag/drop where available.

**Elements**

- **Board columns** (`section`): Status columns respecting methodology capabilities/WIP limits with work item cards.
- **Quick moves / drag-drop** (`action`): Move work items between statuses and edit items.
- **New work item** (`action`): Creates a work item in the project.

**Endpoints (4):** `GET /api/projects/{id}/board`, `POST /api/projects/{projectId}/work-items`, `POST /api/work-items/{id}/move`, `PATCH /api/work-items/{id}`

#### Sprint planning — `/projects/:id/planning`

Scrum sprint planning room with sprint goal/dates, backlog pull-in, planning techniques (Hands of Five, Planning Poker), definition of done and review link.

**Elements**

- **Sprint list and controls** (`section`): Sprints with New sprint, Start sprint, Edit and Delete actions; active sprint review link.
- **Sprint goal and backlog planning** (`section`): Goal/dates, backlog pull-in, capacity/commitment, estimates and planning techniques.
- **Definition of done and checklist** (`section`): Configured DoD and planning checklist.

**Endpoints (6):** `GET /api/projects/{id}/planning`, `POST /api/projects/{projectId}/sprints`, `POST /api/sprints/{id}/start`, `DELETE /api/sprints/{id}`, `PATCH /api/sprints/{id}`, `PATCH /api/work-items/{id}`

#### Daily standup — `/projects/:id/standup`

Live standup workspace with private notes, agreed speaking order, shared-screen facilitator panel, pace timer and recent prep history.

**Elements**

- **Shared-screen facilitator** (`section`): Current speaker, their notes, pace timer and next-speaker controls.
- **Speak order** (`section`): Team ordering controls persisted as the standup order.
- **My private prep notes** (`form`): Completed/today/blockers notes and standup checklist for the dated standup.
- **My recent prep** (`section`): History of own prepared standup notes.

**Endpoints (4):** `POST /api/projects/{id}/standup/order`, `POST /api/projects/{id}/standup/session`, `GET /api/projects/{id}/standup`, `POST /api/projects/{id}/standup`

#### Ceremony facilitation — `/projects/:id/ceremonies`

Methodology-driven ceremony panel for shared-screen facilitation: configurable steps, notes, checklists, votes, decisions, action items and refined work items.

**Elements**

- **Shared-screen facilitation** (`section`): Ceremony step progression with guide/question prompts and facilitator controls.
- **Notes, checklists and votes** (`section`): Persisted notes/documentation, votes and checklists per step.
- **Action items and items in scope** (`section`): Action items, refined work items and decision log persisted to the ceremony session.
- **Guide** (`section`): Explanation of how the panel works.

**Endpoints (2):** `POST /api/projects/{id}/ceremonies/{ceremonyId}`, `GET /api/projects/{id}/ceremonies`

#### Ceremony records — `/projects/:id/ceremonies/records`

Read-only archived ceremony artifacts with definition snapshot, notes, checklists, votes, decisions, action items and refined items; print and export.

**Elements**

- **Record filters** (`filters`): Filter records by ceremony/date/status.
- **Ceremony record detail** (`section`): Frozen snapshot of notes, checklists, votes, decisions/refined items and action items.
- **Print / Export** (`action`): Print record and export Markdown/JSON summary; records table.

**Endpoints (1):** `GET /api/projects/{id}/ceremonies/records`

#### PRINCE2 governance — `/projects/:id/prince2`

PRINCE2 v7 overlay: tailoring/principles, process ceremonies, roles, tolerances/escalation, management products/reports, registers/logs, board/stage/exception decisions and audit history.

**Elements**

- **Tailoring and principles** (`section`): Project PRINCE2 tailoring settings, principles and process ceremony links.
- **Roles, tolerances and escalation** (`section`): Role assignment cards and tolerance thresholds with escalation cards.
- **Management products and registers** (`section`): Products/reports and registers/logs tables with create/edit/delete actions.
- **Decisions and governance audit history** (`section`): Stage gates/exceptions/board decision cards; propose/decide decision modals and audit events.

**Endpoints (10):** `POST /api/projects/{projectId}/prince2/decisions/{decisionId}/decide`, `POST /api/projects/{projectId}/prince2/decisions`, `DELETE /api/projects/{projectId}/prince2/products/{productId}`, `PATCH /api/projects/{projectId}/prince2/products/{productId}`, `POST /api/projects/{projectId}/prince2/products`, `DELETE /api/projects/{projectId}/prince2/registers/{registerId}`, `PATCH /api/projects/{projectId}/prince2/registers/{registerId}`, `POST /api/projects/{projectId}/prince2/registers`, `GET /api/projects/{projectId}/prince2`, `PATCH /api/projects/{projectId}/prince2`

#### Sprint review — `/sprints/:id/review`

Sprint review with increment metrics, committed vs completed work, burndown chart, review checklist, retrospective prompts, notes and carry-over handling on completion.

**Elements**

- **Sprint increment and metrics** (`section`): Committed/completed points/hours, carry-over and progress summary.
- **Sprint burndown** (`chart`): Ideal/capacity lines, scope changes and accessible table fallback with range controls.
- **Review checklist and captured review** (`form`): Review checklist, retrospective prompts, notes and captured review details.
- **Complete sprint** (`action`): Completion modal handles carry-over; POST complete endpoint.

**Endpoints (3):** `GET /api/sprints/{id}/burndown`, `POST /api/sprints/{id}/complete`, `GET /api/sprints/{id}/review`

#### Work item detail — `/work-items/:id`

Work item detail with summary, acceptance criteria, planning fields, parent/epic links, sub-tasks, comments and timeline; edit/status move/comment/delete actions.

**Elements**

- **Work item summary and planning** (`detail`): Reference/title/type/status/priority/assignee/sprint/epic/dates/points/hours, description, acceptance criteria and dependencies.
- **Sub-tasks, comments and timeline** (`section`): Child items, comment composer and activity timeline.
- **Quick links** (`section`): Links to project, sprint/review or related records.
- **Edit / Delete / Post comment** (`action`): Edit and delete modals plus comment submission.

**Endpoints (6):** `GET /api/projects/{id}`, `POST /api/work-items/{id}/comments`, `POST /api/work-items/{id}/move`, `DELETE /api/work-items/{id}`, `GET /api/work-items/{id}`, `PATCH /api/work-items/{id}`

## Surface: Doc Drawer (`doc_drawer`)

Documentation workspace: drawers, Markdown pages, revisions/history, files, manifests, comments, connectors and templates.

### Doc Drawer library / drawer tree sidebar

Sidebar is replaced by a drawer tree: library mode lists owned/member drawers; drawer scope shows a root switcher, Drawer main page, New document (when editable), nested folder/page/file tree and empty states.

- **Drawer library** (`tree`): Library and inactive Bookmarks entries; list of drawers where the user is owner or member.
- **Drawer switcher** (`tree`): Dropdown listing accessible drawers; current drawer key/name.
- **Drawer node tree** (`tree`): Nested folders, pages and files with active highlighting, draft markers and links to page/file views; folder/page/file archive actions from node access.
- **New drawer** (`action`): Primary action for drawer managers.
- **New document** (`action`): Adds a page inside the active drawer when editable.

### Screens

#### Doc Drawer library — `/drawer`

Drawer (space) portfolio with creation actions, archived drawer restore, connector/template management and library tree sidebar.

**Elements**

- **Doc Drawer actions** (`page-header`): New document, Connectors, Templates and New drawer actions plus filter/search.
- **Drawer portfolio cards** (`section`): Accessible drawers with key/name/description/page-file counts and owner/member cues; open drawer, restore archived drawer.
- **Connectors management** (`modal`): Create/edit/test/delete external connectors and inspect connector audit.
- **Page templates management** (`modal`): Create/edit/delete document templates.
- **Delete/restore confirmations** (`modal`): Archive/restore/delete confirmations for drawers.

**Endpoints (12):** `POST /api/drawer/connectors/{id}/test`, `DELETE /api/drawer/connectors/{id}`, `PATCH /api/drawer/connectors/{id}`, `GET /api/drawer/connectors/audit`, `GET /api/drawer/connectors`, `POST /api/drawer/connectors`, `POST /api/drawer/drawers/{id}/restore`, `GET /api/drawer/drawers`, `DELETE /api/drawer/templates/{id}`, `PATCH /api/drawer/templates/{id}`, `GET /api/drawer/templates`, `POST /api/drawer/templates`

#### Drawer space — `/drawer/drawers/:id`

Drawer workspace with folder/page/file tree, archived items, recent updates and document actions; sidebar drawer tree.

**Elements**

- **Drawer actions** (`page-header`): Access, Settings, Restore drawer and Archive drawer actions; New document, New folder and Upload file.
- **Pages and files tree** (`section`): Folders/pages/files with status, active node, access override and archive/restore node actions.
- **Recently updated and archived items** (`section`): Recent drawer activity and archived node list with restore action.
- **Drawer access, settings and archive/restore dialogs** (`modal`): ACL/access form, drawer settings, archive/restore confirmations.

**Endpoints (8):** `POST /api/drawer/drawers/{drawerId}/nodes`, `PATCH /api/drawer/drawers/{id}/access`, `POST /api/drawer/drawers/{id}/archive`, `POST /api/drawer/drawers/{id}/restore`, `GET /api/drawer/drawers/{id}`, `PATCH /api/drawer/drawers/{id}`, `POST /api/drawer/nodes/{id}/archive`, `POST /api/drawer/nodes/{id}/restore`

#### Document page — `/drawer/pages/:id`

Read-only page view with rendered Markdown/Mermaid/Draw.io content, section index, referenced files, signed snapshots/manifests, comments and print/PDF.

**Elements**

- **Page header and metadata** (`detail`): Title, reference/code, status/draft badge, content hash, revision and print/PDF action.
- **Contents and section index** (`section`): Rendered page body with heading section navigation, referenced files and inline media/diagrams.
- **Signed snapshots and comments** (`section`): Manifest list with verify/attach PDF/signature/revoke actions; comment threads with resolve/reopen and composer.
- **Workflow and page actions** (`action`): Workflow state actions (publish/submit/review/approve), Access, Archive and Back to drawer.

**Endpoints (14):** `POST /api/drawer/comments/{commentId}/reopen`, `POST /api/drawer/comments/{commentId}/resolve`, `POST /api/drawer/manifests/{id}/pdf`, `POST /api/drawer/manifests/{id}/revoke`, `POST /api/drawer/manifests/{id}/signatures/{sigId}/revoke`, `POST /api/drawer/manifests/{id}/signatures`, `GET /api/drawer/manifests/{id}/verify`, `POST /api/drawer/nodes/{id}/archive`, `POST /api/drawer/nodes/{id}/workflow`, `GET /api/drawer/nodes/{id}`, `GET /api/drawer/nodes/{nodeId}/comments`, `POST /api/drawer/nodes/{nodeId}/comments`, `GET /api/drawer/nodes/{nodeId}/manifests`, `POST /api/drawer/nodes/{nodeId}/manifests`

#### Edit document page — `/drawer/pages/:id/edit`

WYSIWYG Markdown editor (Milkdown Crepe) with image upload, Draw.io insertion and connector insertion; saves a new revision.

**Elements**

- **Markdown editor** (`form`): Rich Markdown editing surface with toolbar, image upload, draw.io diagram insertion and connector insertion.
- **Save revision** (`action`): Saves content as a new revision and shows saved state.

**Endpoints (5):** `GET /api/drawer/connectors/options`, `GET /api/drawer/drawers/{drawerId}/diagrams`, `POST /api/drawer/drawers/{drawerId}/images`, `POST /api/drawer/nodes/{id}/revisions`, `GET /api/drawer/nodes/{id}`

#### Revision history — `/drawer/pages/:id/history`

Revision list and line diff comparison for a Doc Drawer page.

**Elements**

- **Revisions list** (`table`): Revisions with author/time/message and select action to compare.
- **Compare revisions** (`section`): Side-by-side or line diff between chosen revisions.
- **Compare** (`action`): Loads diff for selected revision pair.

**Endpoints (2):** `GET /api/drawer/nodes/{id}/revisions/{revisionId}`, `GET /api/drawer/nodes/{id}`

#### File node — `/drawer/files/:id`

Doc Drawer file node with metadata, preview/download, immutable version upload and archive action.

**Elements**

- **File details** (`detail`): Filename/type/size/uploaded-by/timestamps, preview area and Download action.
- **Versions** (`table`): Immutable file versions with upload new version action.
- **Upload new version / Archive** (`action`): Uploads a new version; archive confirmation.

**Endpoints (5):** `GET /api/drawer/files/{fileId}/diagram`, `GET /api/drawer/files/{id}/content`, `POST /api/drawer/nodes/{id}/archive`, `GET /api/drawer/nodes/{id}`, `POST /api/drawer/nodes/{nodeId}/files`

## Surface: Governance (`governance`)

Records/data lifecycle governance, compliance assessments/frameworks/obligations, service compliance dossiers, audit ledger and privacy queue.

### Governance sidebar tree

Permission-filtered Governance links; hidden on plugin 403 pages.

```text
└─ Governance
   ├─ Lifecycle → /governance (governance view/manage/audit)
   ├─ Compliance → /governance/compliance (governance or compliance permission)
   ├─ Services → /governance/services (governance or compliance permission)
   ├─ Audit & evidence → /governance/audit (governance/audit permission)
   └─ Privacy & data rights → /governance/privacy (core:governance.privacy.manage)
```

### Screens

#### Governance lifecycle — `/governance`

Records and data lifecycle governance: retention policies, near-line and long-term archives, legal holds, review/approval workflows and lifecycle ledger.

**Elements**

- **Lifecycle policies** (`section`): Editable per-object retention/archive policies (active/archive durations, stage rules).
- **Near-line archive entries** (`table`): Stage-1 archived records with restore and request early action/destruction controls.
- **Doc Drawer archives and pending destruction** (`section`): Drawer archive entries with restore plus pending destruction/review workflow.
- **Stage-2 archive, reviews, approvals and holds** (`table`): Long-term archive packages with restore; governance review queue; approval workflow actions; legal/retention holds with create/release dialogs.
- **Lifecycle ledger** (`timeline`): Audit trail of lifecycle actions and outcomes.
- **Run archive sweep** (`action`): Starts a lifecycle run with confirmation and result summary.

**Endpoints (10):** `POST /api/governance/lifecycle/approvals/{id}/decision`, `POST /api/governance/lifecycle/approvals`, `POST /api/governance/lifecycle/drawers/{id}/restore`, `POST /api/governance/lifecycle/holds/{id}/release`, `POST /api/governance/lifecycle/holds`, `PATCH /api/governance/lifecycle/policies/{objectType}`, `POST /api/governance/lifecycle/run`, `POST /api/governance/lifecycle/stage1/{objectType}/{id}/restore`, `POST /api/governance/lifecycle/stage2/{id}/restore`, `GET /api/governance/lifecycle`

#### Compliance assessments — `/governance/compliance`

Compliance workspace for frameworks, obligations, assessment cycles, findings/risks, schedules, evidence, mappings, templates and service dossiers with modals for lifecycle/review/approval actions.

**Elements**

- **Compliance sections** (`tabs`): Assessments, Findings, Schedules, Dossiers, Obligations, Frameworks, Mappings and Templates regions.
- **Assessment cycles** (`table`): Assessments with status/owner/due/score; create/edit/answer/submit/withdraw/assign/extend/review/migrate actions and evidence upload.
- **Findings, risks and exceptions** (`table`): Findings with severity/status/treatment; create/edit/accept/remediate, promote to improvement action or create task.
- **Schedules, obligations and frameworks** (`table`): Schedules with presets/run; obligation register with clocks/acknowledge; framework settings/mappings/templates.
- **Service compliance dossiers** (`section`): Per-service dossier cards with evidence manifest and management review pack export.

**Endpoints (28):** `PATCH /api/governance/compliance/assessments/{id}/answers`, `POST /api/governance/compliance/assessments/{id}/assign`, `POST /api/governance/compliance/assessments/{id}/evidence`, `POST /api/governance/compliance/assessments/{id}/extend`, `POST /api/governance/compliance/assessments/{id}/migrate-2022`, `POST /api/governance/compliance/assessments/{id}/review`, `POST /api/governance/compliance/assessments/{id}/submit`, `POST /api/governance/compliance/assessments/{id}/withdraw`, `GET /api/governance/compliance/assessments/{id}`, `POST /api/governance/compliance/assessments`, `GET /api/governance/compliance/evidence/{id}/bundle`, `GET /api/governance/compliance/evidence/{id}`, `POST /api/governance/compliance/findings/{id}/improvement-action`, `POST /api/governance/compliance/findings/{id}/task`, `PATCH /api/governance/compliance/findings/{id}`, `POST /api/governance/compliance/findings`, `POST /api/governance/compliance/obligations/{id}/acknowledge`, `DELETE /api/governance/compliance/obligations/{id}`, `PATCH /api/governance/compliance/obligations/{id}`, `POST /api/governance/compliance/obligations`, `PATCH /api/governance/compliance/schedules/{id}`, `POST /api/governance/compliance/schedules/presets/{id}/apply`, `POST /api/governance/compliance/schedules/run`, `POST /api/governance/compliance/schedules`, `PATCH /api/governance/compliance/settings`, `POST /api/governance/compliance/templates/{id}/versions`, `POST /api/governance/compliance/templates`, `GET /api/governance/compliance`

#### Service compliance dossiers — `/governance/services`

Per-service compliance dossier overview: accountability, obligations, assessments, findings, evidence and review history for accessible services.

**Elements**

- **Service dossiers list** (`table`): Service rows with owner/compliance status/obligations/assessments/findings and link to dossier detail.
- **Dossier summary sections** (`section`): Frameworks/obligations, schedules, assessments, findings, audit-safe evidence and review/audit history.
- **Apply yearly checklist** (`action`): Applies service-owner yearly checklist preset to the selected dossier.

**Endpoints (5):** `GET /api/governance/compliance/evidence/{id}/bundle`, `POST /api/governance/compliance/schedules/presets/{id}/apply`, `GET /api/governance/compliance/services/{id}/management-review-pack/pdf`, `GET /api/governance/compliance/services/{id}`, `GET /api/governance/compliance/services`

#### Service compliance dossier — `/governance/services/:id`

Single service compliance dossier with accountability, obligations, assessments, findings, evidence and review/audit history; export review pack/evidence bundle.

**Elements**

- **Dossier header and accountability** (`detail`): Service identity/owner and compliance posture summary.
- **Obligations, assessments, findings and evidence** (`section`): Dossier-scoped lists with links and evidence manifest/bundle download.
- **Apply yearly checklist / Download review pack** (`action`): Applies schedule preset and downloads management review pack PDF.
- **Review and audit history** (`timeline`): Dossier review/audit events.

**Endpoints (5):** `GET /api/governance/compliance/evidence/{id}/bundle`, `POST /api/governance/compliance/schedules/presets/{id}/apply`, `GET /api/governance/compliance/services/{id}/management-review-pack/pdf`, `GET /api/governance/compliance/services/{id}`, `GET /api/governance/compliance/services`

#### Governance audit & evidence ledger — `/governance/audit`

Unified cross-app audit search/export, retention and evidence KPIs, compliance exceptions, cross-app evidence index and audit ledger.

**Elements**

- **Audit search and filters** (`filters`): Search/date/category/severity/actor/source filters.
- **Retention and evidence KPIs** (`summary-cards`): Retention/evidence/compliance KPI cards.
- **Compliance exception dashboard** (`section`): Grouped exception rows by category/severity with drill links.
- **Cross-app evidence index and unified audit ledger** (`table`): Evidence records and audit event rows with detail; export action.

**Endpoints (2):** `GET /api/governance/audit`, `GET /api/governance/audit/export`

#### Privacy & data rights (staff queue) — `/governance/privacy`

Privacy handler queue inside Governance shell: list privacy requests, open request detail, verify identity, update status, prepare/release export, preview/execute erasure, extend deadline and add notes.

**Elements**

- **Privacy information page** (`section`): Public/requester privacy information cards and intake linked from the same page provider.
- **Privacy request queue** (`table`): Reference/type/requester/status/due/overdue/provider chips with search and open action.
- **Privacy request detail** (`modal`): Request fields, audit events, verification, status update, deadline extension, notes, export preparation/release/download and erasure preview/execute with override reason.

**Endpoints (12):** `POST /api/governance/privacy/requests/{id}/erasure/execute`, `POST /api/governance/privacy/requests/{id}/erasure/preview`, `GET /api/governance/privacy/requests/{id}/export`, `POST /api/governance/privacy/requests/{id}/export`, `POST /api/governance/privacy/requests/{id}/verify`, `GET /api/governance/privacy/requests/{id}`, `PATCH /api/governance/privacy/requests/{id}`, `GET /api/governance/privacy/requests`, `GET /api/privacy/request-options`, `GET /api/privacy/requests/status`, `POST /api/privacy/requests/verify`, `POST /api/privacy/requests`

## Surface: Sale Sail (`sale_sail`)

Sales CRM: leads/cold-calling/follow-ups, opportunities, campaigns, companies/contacts, activities, direct CRM mail, offer approvals, Tiny Tickets customer view, reports and mail admin.

### Sale Sail CRM sidebar tree

Grouped sidebar with Pipeline and Tiny Tickets insight groups plus a Current lead group on lead detail pages.

```text
├─ Pipeline
│  ├─ Overview → /sale-sail
│  ├─ Campaigns → /sale-sail/campaigns
│  ├─ Cold calling → /sale-sail/cold-calling
│  ├─ Follow-ups → /sale-sail/follow-ups
│  ├─ Leads → /sale-sail/leads
│  ├─ Opportunities → /sale-sail/pipeline
│  ├─ Companies & contacts → /sale-sail/companies
│  ├─ Mail → /sale-sail/mail
│  ├─ Approvals → /sale-sail/approvals (app:sale_sail:offers.approve)
│  └─ Activities → /sale-sail/activities
└─ Tiny Tickets insight
   ├─ Tiny Tickets customers → /sale-sail/customers
   └─ Reports → /sale-sail/reports
```

- **Current lead group** (`tree`): On lead detail routes shows the current lead label linking back to that lead.
- **New lead** (`action`): Primary action opens the lead creation form.

### Shared surface endpoint inventory (29)

- `POST /api/sale-sail/activities/{id}/complete`
- `DELETE /api/sale-sail/activities/{id}`
- `GET /api/sale-sail/activities`
- `DELETE /api/sale-sail/companies/{id}`
- `GET /api/sale-sail/companies`
- `DELETE /api/sale-sail/contacts/{id}`
- `GET /api/sale-sail/contacts`
- `GET /api/sale-sail/customers`
- `GET /api/sale-sail/follow-ups`
- `POST /api/sale-sail/leads/{id}/assign`
- `POST /api/sale-sail/leads/{id}/checklist/{itemId}`
- `POST /api/sale-sail/leads/{id}/claim`
- `DELETE /api/sale-sail/leads/{id}`
- `GET /api/sale-sail/leads/{id}`
- `PATCH /api/sale-sail/leads/{id}`
- `GET /api/sale-sail/leads`
- `GET /api/sale-sail/mail/settings`
- `PATCH /api/sale-sail/mail/settings`
- `GET /api/sale-sail/offers`
- `POST /api/sale-sail/opportunities/{id}/assign`
- `POST /api/sale-sail/opportunities/{id}/checklist/{itemId}`
- `POST /api/sale-sail/opportunities/{id}/claim`
- `POST /api/sale-sail/opportunities/{id}/transfer`
- `DELETE /api/sale-sail/opportunities/{id}`
- `GET /api/sale-sail/opportunities/{id}`
- `PATCH /api/sale-sail/opportunities/{id}`
- `GET /api/sale-sail/opportunities`
- `GET /api/sale-sail/overview`
- `GET /api/sale-sail/reports`

### Screens

#### Sale Sail overview — `/sale-sail`

CRM overview with pipeline counts, attention leads, recent leads/activities, unassigned pool, pending offer approvals and quick New lead/import actions.

**Elements**

- **New lead / Import vCard actions** (`page-header`): Lead creation and contact import are in the header.
- **Pipeline summary cards** (`summary-cards`): Open leads, open opportunities, prospect companies and activities with drill links.
- **Attention, recent leads and activities** (`section`): Overdue/stale/unassigned lead cues, recent leads and recent activities.
- **Reminders and owner briefing** (`section`): Reminder/lead attention modal and recent activity list.

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Campaigns — `/sale-sail/campaigns`

Campaign list/CRUD with campaign context: call scripts, information materials and owned campaign reporting/filtering.

**Elements**

- **Campaigns table** (`table`): Campaign name/status/owner/team/lead counts with edit/delete actions.
- **New campaign / Edit / Delete** (`action`): Campaign form includes call script text and information-package materials.

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Cold calling workbench — `/sale-sail/cold-calling`

Focused cold-calling queue: test call loader, contact details, editable call script, outcome controls, callback scheduling, next-7-days callbacks and CSV/JSON/vCard import.

**Elements**

- **Queue search and campaign selector** (`filters`): Search contacts, load test call table, filter by campaign, previous/next navigation and import contacts.
- **Contact card** (`detail`): Company/contact/email/phone/industry/location/website/source/value/notes on the left; best call time with local/UTC clock, current solution, stakeholders, interest, notes and next action on the right.
- **Contact outcome card** (`section`): Call script with Compose in Sale Sail, interest/needs, large call notes, next step/rating/next-action scheduling, outcome buttons (log call/next, no answer, not interested, schedule callback), callback presets and referral.
- **Upcoming callbacks and follow-ups** (`section`): Owned callbacks/next actions for the next 7 days with Open/reschedule actions.

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Follow-ups — `/sale-sail/follow-ups`

Owner-scoped 7-day follow-up calendar: overdue next actions, daily cards of next actions/callbacks and open opportunities expected to close, with links to lead/opportunity.

**Elements**

- **Overdue and daily follow-up cards** (`section`): Grouped by day with lead/opportunity links and due/overdue cues.
- **Open cold calling** (`action`): Shortcut back to the call workbench.

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Leads — `/sale-sail/leads`

Filterable/searchable lead list with status/reminder/owner/team filters, ownership/team badges, claim action and row navigation; New lead and Import vCard actions.

**Elements**

- **Lead filters/search** (`filters`): Search plus status, reminder/next-action, owner and team filters.
- **Leads table** (`table`): Lead company/contact/email/phone, status/rating/team/ownership, next-action overdue badge and value; claim/assign/delete actions.
- **New lead / Import vCard** (`action`): Create a lead or import contacts from file.

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Lead workspace — `/sale-sail/leads/:id`

Lead workspace with ownership/assignment, full contact and qualification context, next-action card, quick actions, button-style Prep assistant, call script, mail threads, opportunities, offers/pricing history, activities and edit/delete.

**Elements**

- **Lead summary and ownership** (`detail`): Company/contact/status/rating/value, team/ownership badges, claim/assign controls, phone/mailto links and conversion cues.
- **Next action card and quick actions** (`section`): Scheduled next action/type, local time editing, suggestion helpers and buttons for Info package, Opportunity, Offering, Follow-up, Recap email, Transfer lead, Log call and Templates.
- **Prep assistant and call script** (`section`): Right-side button-only checklist steps opening field modals; collapsible call script & objection cheat-sheet with Compose in Sale Sail.
- **Email threads, opportunities, offers and onboarding** (`section`): Mail compose/reply/forward/draft/send/retry threads; read-only related opportunities/offers; offers price history with PDF/approval/send actions; onboarding progress after conversion.
- **Activity log** (`timeline`): Recent calls/emails/notes/tasks and add activity/edit/delete actions.

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Opportunities — `/sale-sail/pipeline`

Opportunity pipeline list with stage/amount/currency/owner/team badges, filters/search and New opportunity; row opens opportunity detail.

**Elements**

- **Pipeline filters/search** (`filters`): Search/status/stage/owner/team filters.
- **Opportunities table** (`table`): Opportunity/company/contact/stage/amount/probability/expected close/owner/team; mark Won/Lost and delete actions.
- **New opportunity** (`action`): Opens opportunity creation form.

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Opportunity workspace — `/sale-sail/opportunities/:id`

Opportunity detail with stage/forecast/reason controls, contact/company links, ownership/team, offers & price history, mail/activities and Won conversion into Tiny Tickets.

**Elements**

- **Opportunity summary and stage actions** (`detail`): Name/account/stage/amount/probability/weighted value/expected close/owner/team; Mark Won/Lost reason modal.
- **Offers & price history** (`section`): Offers card with new offer/create draft, PDF download, submit/approve/send/delete workflow and status/email badges.
- **Activities, mail and source links** (`section`): Related activities/timeline, mail thread context, source lead link and conversion controls.
- **Convert to customer & onboard** (`action`): When Won and Tiny Tickets enabled, converts customer/contact/contract draft via cross-app grant and shows onboarding progress.

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Companies & contacts — `/sale-sail/companies`

Isolated prospect companies and contacts directory with search/CRUD, owner/team cues and New lead prefilled actions.

**Elements**

- **Prospect companies** (`section`): Company cards/table with industry/location/website/description/notes, owner/team and edit/delete/New lead actions.
- **Prospect contacts** (`section`): Contact rows with email/phone/job title/company/notes, owner/team and edit/delete/New lead actions.
- **New company / contact / Import vCard** (`action`): Create prospect records or import vCard; prefilled lead actions reuse company/contact details.

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Activities — `/sale-sail/activities`

Activity list/CRUD linked to leads/opportunities with type, due/scheduled time, completion and delete actions.

**Elements**

- **Activities table** (`table`): Activity type/notes/due/completion/linked lead or opportunity with complete/delete actions.
- **Log activity** (`action`): Opens activity form linked to lead/opportunity.

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Sale Sail mailbox — `/sale-sail/mail`

CRM mail workspace for lead/opportunity-linked plain-text threads: filters, thread list, message view, compose/reply/forward/save draft/send/retry and protected attachments.

**Elements**

- **Mailbox filters** (`filters`): Status (draft/queued/sent/failed/received), owner/team/search filters.
- **Threads and message viewer** (`section`): Thread list, message bodies with attachment links, delivery status and retry action.
- **Compose/reply/forward** (`form`): Plain-text message composer with CC me toggle, attachments and Save draft / Send email.

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Offer approvals — `/sale-sail/approvals`

Manager offer-approval queue listing pending offers with type/wording/PDF review and approve/request-changes modals.

**Elements**

- **Pending offer approvals** (`section`): Approval cards/list with opportunity/lead context, offer type/wording/amount, PDF download and Approve/Request changes actions.
- **Decision modal** (`modal`): Approve or Request changes with decision note (required for changes).

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Tiny Tickets customers (read-only) — `/sale-sail/customers`

Read-only Tiny Tickets organisations, contacts and contracts fetched through the cross-app grant, with New lead prefilled actions for expansion.

**Elements**

- **Customer organisations, contacts and contracts** (`section`): Read-only tables/search for Tiny Tickets customer records; grant error state when unavailable.
- **New lead from customer/contact** (`action`): Opens prefilled Sale Sail lead for an existing customer/contact.

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Sale Sail reports — `/sale-sail/reports`

Owner/team-scoped CRM reports: conversion, pipeline/forecast, checklist, win/loss reasons, activities and by-owner performance with currency grouping.

**Elements**

- **Report owner/team filters** (`filters`): Sales user/team selector and time/forecast controls.
- **Conversion and pipeline KPIs** (`summary-cards`): Lead conversion, open/won/lost, currency-grouped pipeline/weighted value, activity counts.
- **Forecast, owner performance and win/loss** (`section`): Forecast buckets by expected close month, byOwner table and win/loss reason summaries.

**Endpoints:** shared `sale_sail` surface inventory (29 endpoints; see above).

#### Sale Sail mail settings — `/admin/sale-sail/mail`

Admin settings for Sale Sail CRM mail: shared central sender account, inbound domain allowlist/unknown-sender policy and known prospect domains.

**Elements**

- **Sender and inbound policy** (`form`): Default shared mail account selector, allowlist domains, unknown-sender policy (ignore/create lead) and sharing mode; Save action.
- **Known prospect domains and shared accounts** (`section`): Read-only known domains from CRM records and shared account/agent status cards.

**Endpoints (2):** `GET /api/sale-sail/mail/settings`, `PATCH /api/sale-sail/mail/settings`

## Surface: Skywriter (`skywriter`)

Declarative infrastructure control plane: fleet sites/site cells/hosts/VMs, storage/networks/templates/images, operations/plans/usage/billing/backups/recovery/upgrades/healing/alerts/approvals/audit and settings.

### Skywriter sentence-case sidebar tree

Role-projected navigation groups in Microsoft sentence case: Fleet, Resources and Operations, with fallback groups when projection metadata is unavailable.

```text
├─ Fleet
│  ├─ Overview → /skywriter
│  ├─ Sites → /skywriter/sites
│  ├─ Site cells → /skywriter/site-cells
│  ├─ Hosts → /skywriter/hosts
│  └─ Virtual machines → /skywriter/virtual-machines
├─ Resources
│  ├─ Storage → /skywriter/storage
│  ├─ Networks → /skywriter/networks
│  ├─ Templates → /skywriter/templates
│  └─ Images → /skywriter/images
└─ Operations
   ├─ Operations → /skywriter/operations
   ├─ Plans → /skywriter/plans
   ├─ Usage → /skywriter/usage
   ├─ Billing → /skywriter/billing
   ├─ Backups → /skywriter/backups
   ├─ Recovery → /skywriter/recovery
   ├─ Upgrades → /skywriter/upgrades
   ├─ Healing → /skywriter/healing
   ├─ Alerts → /skywriter/alerts
   ├─ Approvals → /skywriter/approvals
   └─ Audit log → /skywriter/audit-log
```

- **Add site** (`action`): Primary action opens the site creation form.

### Shared surface endpoint inventory (235)

- `DELETE /api/skywriter/alert-rules/{id}`
- `PATCH /api/skywriter/alert-rules/{id}`
- `GET /api/skywriter/alert-rules`
- `POST /api/skywriter/alert-rules`
- `POST /api/skywriter/alerts/{id}/acknowledge`
- `POST /api/skywriter/alerts/{id}/resolve`
- `POST /api/skywriter/alerts/{id}/suppress`
- `GET /api/skywriter/alerts`
- `GET /api/skywriter/audit-log`
- `POST /api/skywriter/backup-policies/{id}/backup`
- `DELETE /api/skywriter/backup-policies/{id}`
- `PATCH /api/skywriter/backup-policies/{id}`
- `GET /api/skywriter/backup-policies`
- `POST /api/skywriter/backup-policies`
- `DELETE /api/skywriter/billing-accounts/{id}`
- `PATCH /api/skywriter/billing-accounts/{id}`
- `GET /api/skywriter/billing-accounts`
- `POST /api/skywriter/billing-accounts`
- `GET /api/skywriter/billing/showback`
- `POST /api/skywriter/clusters/{id}/rebalance`
- `DELETE /api/skywriter/clusters/{id}`
- `PATCH /api/skywriter/clusters/{id}`
- `GET /api/skywriter/clusters`
- `POST /api/skywriter/clusters`
- `POST /api/skywriter/console-sessions/{id}/end`
- `GET /api/skywriter/console-sessions`
- `POST /api/skywriter/console-signing-key/revoke`
- `POST /api/skywriter/console-signing-key/rotate`
- `POST /api/skywriter/control-plane/failover`
- `POST /api/skywriter/control-plane/refresh`
- `POST /api/skywriter/enrollments/{id}/revoke`
- `POST /api/skywriter/enrollments/{id}/rotate`
- `DELETE /api/skywriter/enrollments/{id}`
- `POST /api/skywriter/enrollments/claim`
- `POST /api/skywriter/enrollments`
- `DELETE /api/skywriter/fabric-profiles/{id}`
- `PATCH /api/skywriter/fabric-profiles/{id}`
- `GET /api/skywriter/fabric-profiles`
- `POST /api/skywriter/fabric-profiles`
- `DELETE /api/skywriter/guest-images/{id}`
- `PATCH /api/skywriter/guest-images/{id}`
- `GET /api/skywriter/guest-images`
- `POST /api/skywriter/guest-images`
- `GET /api/skywriter/healing-actions`
- `POST /api/skywriter/healing-policies/{id}/pause`
- `POST /api/skywriter/healing-policies/{id}/resume`
- `DELETE /api/skywriter/healing-policies/{id}`
- `PATCH /api/skywriter/healing-policies/{id}`
- `GET /api/skywriter/healing-policies`
- `POST /api/skywriter/healing-policies`
- `POST /api/skywriter/healing/evaluate`
- `POST /api/skywriter/healing/kill-switch`
- `POST /api/skywriter/health/evaluate`
- `POST /api/skywriter/health/scan`
- `GET /api/skywriter/health`
- `POST /api/skywriter/host-configs/{configId}/rollouts/preview`
- `POST /api/skywriter/host-configs/{configId}/rollouts`
- `DELETE /api/skywriter/host-configs/{id}`
- `PATCH /api/skywriter/host-configs/{id}`
- `GET /api/skywriter/host-configs`
- `POST /api/skywriter/host-configs`
- `DELETE /api/skywriter/host-images/{id}`
- `PATCH /api/skywriter/host-images/{id}`
- `POST /api/skywriter/host-images/{imageId}/rollouts/preview`
- `POST /api/skywriter/host-images/{imageId}/rollouts`
- `GET /api/skywriter/host-images`
- `POST /api/skywriter/host-images`
- `DELETE /api/skywriter/hosts/{id}/cmdb-link`
- `POST /api/skywriter/hosts/{id}/cmdb-link`
- `POST /api/skywriter/hosts/{id}/cmdb-reconcile`
- `POST /api/skywriter/hosts/{id}/drain`
- `POST /api/skywriter/hosts/{id}/enroll`
- `POST /api/skywriter/hosts/{id}/evacuate`
- `POST /api/skywriter/hosts/{id}/reimage`
- `POST /api/skywriter/hosts/{id}/replace`
- `POST /api/skywriter/hosts/{id}/resume`
- `POST /api/skywriter/hosts/{id}/retire`
- `POST /api/skywriter/hosts/{id}/revoke-credential`
- `POST /api/skywriter/hosts/{id}/rotate-credential`
- `POST /api/skywriter/hosts/{id}/transition`
- `DELETE /api/skywriter/hosts/{id}`
- `GET /api/skywriter/hosts/{id}`
- `PATCH /api/skywriter/hosts/{id}`
- `GET /api/skywriter/hosts`
- `POST /api/skywriter/hosts`
- `POST /api/skywriter/invoice-drafts/{id}/approval`
- `POST /api/skywriter/invoice-drafts/{id}/export`
- `POST /api/skywriter/invoice-drafts/{id}/void`
- `GET /api/skywriter/invoice-drafts`
- `POST /api/skywriter/invoice-drafts`
- `POST /api/skywriter/ip-allocations/{id}/release`
- `DELETE /api/skywriter/ip-allocations/{id}`
- `GET /api/skywriter/ip-allocations`
- `POST /api/skywriter/ip-allocations`
- `DELETE /api/skywriter/isos/{id}`
- `PATCH /api/skywriter/isos/{id}`
- `GET /api/skywriter/isos`
- `POST /api/skywriter/isos`
- `POST /api/skywriter/leases/{id}/release`
- `GET /api/skywriter/leases`
- `DELETE /api/skywriter/network-acls/{id}`
- `PATCH /api/skywriter/network-acls/{id}`
- `GET /api/skywriter/network-acls`
- `POST /api/skywriter/network-acls`
- `DELETE /api/skywriter/networks/{id}`
- `PATCH /api/skywriter/networks/{id}`
- `GET /api/skywriter/networks`
- `POST /api/skywriter/networks`
- `POST /api/skywriter/operations/{id}/approval`
- `POST /api/skywriter/operations/{id}/cancel`
- `POST /api/skywriter/operations/{id}/retry`
- `GET /api/skywriter/operations/{id}`
- `GET /api/skywriter/operations`
- `POST /api/skywriter/operations`
- `GET /api/skywriter/overview`
- `POST /api/skywriter/plans/{id}/approval`
- `POST /api/skywriter/plans/{id}/cancel`
- `POST /api/skywriter/plans/{id}/pause`
- `POST /api/skywriter/plans/{id}/resume`
- `POST /api/skywriter/plans/{id}/retry`
- `POST /api/skywriter/plans/{id}/rollback`
- `GET /api/skywriter/plans/{id}`
- `POST /api/skywriter/plans/preview`
- `GET /api/skywriter/plans`
- `POST /api/skywriter/plans`
- `POST /api/skywriter/quotas/{id}/evaluate`
- `DELETE /api/skywriter/quotas/{id}`
- `PATCH /api/skywriter/quotas/{id}`
- `GET /api/skywriter/quotas`
- `POST /api/skywriter/quotas`
- `POST /api/skywriter/rate-cards/{id}/approval`
- `DELETE /api/skywriter/rate-cards/{id}`
- `PATCH /api/skywriter/rate-cards/{id}`
- `GET /api/skywriter/rate-cards`
- `POST /api/skywriter/rate-cards`
- `POST /api/skywriter/recovery-plans/{id}/approve`
- `POST /api/skywriter/recovery-plans/{id}/drill`
- `POST /api/skywriter/recovery-plans/{id}/execute`
- `POST /api/skywriter/recovery-plans/{id}/failback`
- `POST /api/skywriter/recovery-plans/{id}/failover`
- `DELETE /api/skywriter/recovery-plans/{id}`
- `PATCH /api/skywriter/recovery-plans/{id}`
- `GET /api/skywriter/recovery-plans`
- `POST /api/skywriter/recovery-plans`
- `GET /api/skywriter/recovery-runs`
- `POST /api/skywriter/replication-policies/{id}/sync`
- `DELETE /api/skywriter/replication-policies/{id}`
- `PATCH /api/skywriter/replication-policies/{id}`
- `GET /api/skywriter/replication-policies`
- `POST /api/skywriter/replication-policies`
- `POST /api/skywriter/restore-points/{id}/verify`
- `DELETE /api/skywriter/restore-points/{id}`
- `GET /api/skywriter/restore-points`
- `POST /api/skywriter/rollouts/{id}/abort`
- `POST /api/skywriter/rollouts/{id}/approve`
- `POST /api/skywriter/rollouts/{id}/pause`
- `POST /api/skywriter/rollouts/{id}/resume`
- `POST /api/skywriter/rollouts/{id}/rollback`
- `DELETE /api/skywriter/rollouts/{id}`
- `GET /api/skywriter/rollouts/{id}`
- `GET /api/skywriter/rollouts`
- `DELETE /api/skywriter/secret-refs/{id}`
- `PATCH /api/skywriter/secret-refs/{id}`
- `POST /api/skywriter/secret-refs`
- `PATCH /api/skywriter/settings`
- `POST /api/skywriter/site-cells/{id}/enroll`
- `POST /api/skywriter/site-cells/{id}/heartbeat`
- `POST /api/skywriter/site-cells/{id}/refresh`
- `POST /api/skywriter/site-cells/{id}/revoke-credential`
- `POST /api/skywriter/site-cells/{id}/revoke`
- `POST /api/skywriter/site-cells/{id}/rotate-credential`
- `POST /api/skywriter/site-cells/{id}/rotate`
- `POST /api/skywriter/site-cells/{id}/sync`
- `GET /api/skywriter/site-cells/{id}`
- `PATCH /api/skywriter/site-cells/{id}`
- `GET /api/skywriter/site-cells`
- `POST /api/skywriter/site-cells`
- `DELETE /api/skywriter/sites/{id}`
- `GET /api/skywriter/sites/{id}`
- `PATCH /api/skywriter/sites/{id}`
- `POST /api/skywriter/sites/{siteId}/snapshots/{snapshotId}/verify`
- `GET /api/skywriter/sites/{siteId}/snapshots`
- `POST /api/skywriter/sites/{siteId}/snapshots`
- `GET /api/skywriter/sites`
- `POST /api/skywriter/sites`
- `DELETE /api/skywriter/snapshots/{id}`
- `GET /api/skywriter/snapshots`
- `POST /api/skywriter/snapshots`
- `DELETE /api/skywriter/storage-clusters/{id}`
- `PATCH /api/skywriter/storage-clusters/{id}`
- `GET /api/skywriter/storage-clusters`
- `POST /api/skywriter/storage-clusters`
- `DELETE /api/skywriter/storage-pools/{id}`
- `PATCH /api/skywriter/storage-pools/{id}`
- `GET /api/skywriter/storage-pools`
- `POST /api/skywriter/storage-pools`
- `DELETE /api/skywriter/subnets/{id}`
- `PATCH /api/skywriter/subnets/{id}`
- `GET /api/skywriter/subnets`
- `POST /api/skywriter/subnets`
- `POST /api/skywriter/templates/{id}/clone`
- `DELETE /api/skywriter/templates/{id}`
- `PATCH /api/skywriter/templates/{id}`
- `GET /api/skywriter/templates`
- `POST /api/skywriter/templates`
- `GET /api/skywriter/usage`
- `POST /api/skywriter/virtual-machines/{id}/clone`
- `DELETE /api/skywriter/virtual-machines/{id}/cmdb-link`
- `POST /api/skywriter/virtual-machines/{id}/cmdb-link`
- `POST /api/skywriter/virtual-machines/{id}/cmdb-reconcile`
- `POST /api/skywriter/virtual-machines/{id}/console`
- `POST /api/skywriter/virtual-machines/{id}/evacuate`
- `POST /api/skywriter/virtual-machines/{id}/migrate`
- `POST /api/skywriter/virtual-machines/{id}/restart`
- `POST /api/skywriter/virtual-machines/{id}/snapshot`
- `POST /api/skywriter/virtual-machines/{id}/start`
- `POST /api/skywriter/virtual-machines/{id}/stop`
- `POST /api/skywriter/virtual-machines/{id}/template`
- `DELETE /api/skywriter/virtual-machines/{id}`
- `PATCH /api/skywriter/virtual-machines/{id}`
- `GET /api/skywriter/virtual-machines`
- `POST /api/skywriter/virtual-machines`
- `DELETE /api/skywriter/vm-pools/{id}`
- `PATCH /api/skywriter/vm-pools/{id}`
- `GET /api/skywriter/vm-pools`
- `POST /api/skywriter/vm-pools`
- `DELETE /api/skywriter/vm-specs/{id}`
- `PATCH /api/skywriter/vm-specs/{id}`
- `GET /api/skywriter/vm-specs`
- `POST /api/skywriter/vm-specs`
- `POST /api/skywriter/volumes/{id}/clone`
- `DELETE /api/skywriter/volumes/{id}`
- `PATCH /api/skywriter/volumes/{id}`
- `GET /api/skywriter/volumes`
- `POST /api/skywriter/volumes`

### Screens

#### Skywriter overview — `/skywriter`

Control-plane overview: provider status, fleet sites card, control-plane HA/fencing readiness, observability health/alerts and recent operations.

**Elements**

- **Provider and control-plane status** (`summary-cards`): Provider mode/health, control-plane readiness/fencing and feature flags.
- **Sites, health and alerts** (`section`): Fleet site cards, health/observability summary and alert counts.
- **Recent operations** (`table`): Latest operations with type/status/resource and retry/cancel/detail links.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Sites — `/skywriter/sites`, `/skywriter/sites/:id`

Fleet sites list and detail: site CRUD, desired/observed state, site cells, signed snapshots, operations, CMDB correlation and site-cell lifecycle.

**Elements**

- **Sites list** (`table`): Site name/status/region/provider/agent counts with row open, Add site, edit/delete actions.
- **Site detail states** (`detail`): Desired vs observed state panels, provider status, site metadata and operations list.
- **Site cells and snapshots** (`section`): Site-cell cards with enroll/rotate/revoke/heartbeat/sync and snapshot generation/verification controls.
- **Sync site / Reconcile / Delete** (`action`): Site provider sync, delete confirmation and CMDB link status.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Site cells — `/skywriter/site-cells`, `/skywriter/site-cells/:id`

Site-cell fleet metadata/lifecycle: list, detail, autonomy projection, snapshots, relay topology and enrollment/rotation/revocation controls.

**Elements**

- **Site cells list** (`table`): Cell name/site/role/lifecycle/autonomy/heartbeat/snapshot state with row open and create action.
- **Site-cell detail** (`detail`): Protocol/version, autonomy/offline status, relay/parent and advertised capabilities; secret references only.
- **Enroll / Refresh / Sync / Rotate / Revoke** (`action`): Lifecycle and credential actions with confirmations.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Hosts — `/skywriter/hosts`, `/skywriter/hosts/:id`

KVM host fleet list/detail: host CRUD, lifecycle transitions, desired/observed, ILO management link, CMDB correlation and maintenance/migration actions.

**Elements**

- **Host filters/search** (`filters`): Search/site/status/role filters.
- **Hosts list** (`table`): Host name/site/cluster/lifecycle/state/capacity/ILO/CMDB cues with rows and lifecycle actions.
- **Host detail** (`detail`): Desired/observed state, ILO external link, lifecycle transition buttons, maintenance/evacuate/drain/replace actions and CMDB correlation card.
- **Host form / replace / maintenance / CMDB dialogs** (`modal`): Add/edit host, replace/drain/evacuate confirmations and CMDB link/reconcile/unlink modal.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Virtual machines — `/skywriter/virtual-machines`

VM fleet list with start/stop/restart, edit/delete, snapshot/clone/template actions, console hand-off, pools/specs/templates/ISOs and CMDB provenance.

**Elements**

- **VM filters/search** (`filters`): Search/site/state/owner/CMDB filters.
- **Virtual machines table** (`table`): VM name/state/site/host/resources/owner/team/CMDB badge and actions: start, stop, restart, console, snapshot, clone, convert to template, edit, delete.
- **Pools, specs, templates and ISOs** (`section`): Supporting resource tables with create/edit/delete/clone actions.
- **VM forms and console modal** (`modal`): Create/edit VM, snapshot/clone/template forms, one-time console token display and CMDB correlation modal.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Storage — `/skywriter/storage`

Storage inventory: clusters, pools, volumes, snapshots and quotas with create/edit/delete/clone/snapshot/evaluate actions and usage/quota projection.

**Elements**

- **Storage clusters and pools** (`section`): Cluster and pool tables/cards with backend/device class/replication/capacity; create/edit/delete actions.
- **Volumes and snapshots** (`table`): Volume rows with pool/site/size/IOPS/state and actions create/edit/delete/clone/create snapshot; snapshot table.
- **Quotas** (`table`): Quota rows with limits/current usage/remaining/exceeded and create/edit/delete/evaluate actions.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Networks — `/skywriter/networks`

Network intent: fabric profiles, networks, subnets, IP allocations and ACLs with validation and lifecycle actions.

**Elements**

- **Fabric profiles and networks** (`section`): Fabric profile and network tables with provider/VLAN/MTU/site and create/edit/delete actions.
- **Subnets and IP allocations** (`table`): Subnet CIDR/gateway/DNS/ranges and IP allocation rows with allocate/release/delete actions.
- **Network ACLs** (`table`): Direction/action/protocol/CIDR/port/priority entries with create/edit/delete actions.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Templates — `/skywriter/templates`

VM templates and clones management (stage-1 placeholder in baseline shell with clone/create template support on virtual machines).

**Elements**

- **Templates section** (`section`): Template list/clone support and placeholder guidance when the standalone template workflow is not enabled in this baseline.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Images — `/skywriter/images`

Guest image catalog and ISO/host image support: list/search, scope/status badges, CRUD and cloud-init preview/provider metadata.

**Elements**

- **Image filters/search** (`filters`): Search and scope/status filters.
- **Guest images table** (`table`): Name/scope/distro/format/status/checksum/capabilities/usage badges with create/edit/delete actions; read-only platform rows.
- **Guest image form** (`modal`): Data-driven guest image form including source metadata and capability fields.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Operations — `/skywriter/operations`, `/skywriter/operations/:id`

Provider operation history list/detail with retry/cancel actions and status/approval/lease metadata.

**Elements**

- **Operations filters** (`filters`): Search/status/type/site filters.
- **Operations table** (`table`): Operation type/resource/site/status/attempts/timestamps with row open and retry/cancel actions.
- **Operation detail** (`detail`): Desired generation/lease/epoch, approval reference, provider response/error and audit events.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Plans — `/skywriter/plans`, `/skywriter/plans/:id`

Durable multi-step plans: list/detail, create/preview, approval decision, pause/resume/cancel/retry/rollback and step-level state.

**Elements**

- **Plans list** (`table`): Plan type/scope/status/approval/steps/progress with row open and create action.
- **Plan detail and steps** (`detail`): Plan summary, step list with state/attempts/messages, preview/create forms and lifecycle actions (approve, pause, resume, cancel, retry, rollback).
- **Plan create/preview/rollback dialogs** (`modal`): Plan creation and preview dialogs with step selection.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Usage — `/skywriter/usage`

Read-only usage metering: billing-disabled notice, metric totals, period/metric/resource/site/project filters, summary table, quota projections and CSV export.

**Elements**

- **Usage filters** (`filters`): Period start/end, metric, source, resource type, site, project and search filters; Refresh/Export CSV.
- **Metric totals** (`summary-cards`): Usage totals grouped by metric/unit and billing-disabled notice.
- **Usage rollups and quota projections** (`table`): Rollup rows with resource/period/quantity and quota current/limit/remaining/usagePercent/nearLimit/exceeded indicators.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Billing — `/skywriter/billing`

Metered billing, showback/chargeback and invoice-draft page: rate cards, billing accounts, invoice drafts, showback/chargeback report, approvals, exports and voiding; gated by billing settings/permissions.

**Elements**

- **Billing state / showback controls** (`section`): Billing mode notice, filters/grouping and CSV/JSON showback/chargeback report downloads.
- **Rate cards** (`table`): Rate card rows with metric/scope/prices/status/approval and add/edit/delete actions.
- **Billing accounts** (`table`): Metadata-only customer/project/cost-centre/currency/cadence/status rows with add/edit/delete actions.
- **Invoice drafts** (`table`): Draft invoice rows with period/account/totals/status; create/approve/export/void actions and export status modals.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Backups — `/skywriter/backups`

Backup/replication policy and restore-point management with run/sync/verify/delete actions and provider status.

**Elements**

- **Backup and replication policies** (`table`): Policy rows with schedule/targets/status and create/edit/delete/run/sync actions.
- **Restore points** (`table`): Restore point rows with source/policy/status/timestamp and verify/delete actions.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Recovery — `/skywriter/recovery`

Disaster-recovery plans and runs: drill, approve, failover, failback and restore execution with history.

**Elements**

- **Recovery plans** (`table`): Plan rows with targets/site/steps/status and create/edit/delete/drill/approve/failover/failback/execute actions.
- **Recovery runs** (`table`): Execution history with outcome, timing and linked plan/run details.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Upgrades / rollouts — `/skywriter/upgrades`, `/skywriter/upgrades/:id`

Rolling upgrades and host image/config rollouts: list/detail, preview, create, approve, pause/resume/abort/rollback/delete with batch progress.

**Elements**

- **Rollout filters/search** (`filters`): Search/status/type/scope filters.
- **Rollouts table** (`table`): Rollout rows with target/batches/status/progress and row open; create from host image/config.
- **Rollout detail** (`detail`): Batch list with per-host state, preview/create dialogs and approve/pause/resume/abort/rollback/delete actions.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Healing — `/skywriter/healing`

Policy-bounded self-healing: policies, healing actions, evaluate run and global kill switch.

**Elements**

- **Kill switch and evaluate controls** (`section`): Global healing kill-switch toggle and Evaluate now action with result summary.
- **Healing policies** (`table`): Policy rows with scope/conditions/actions/status and create/edit/pause/resume/delete actions.
- **Healing actions** (`table`): Action history with trigger/result/status and linked resource.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Alerts — `/skywriter/alerts`

Observability alerts and alert rules: health/capacity summaries, rule CRUD and alert acknowledge/suppress/resolve lifecycle.

**Elements**

- **Alert filters/search** (`filters`): Search/status/severity/site filters.
- **Health and capacity summary** (`summary-cards`): Health evaluation/scan status and alert counts.
- **Alerts and alert rules** (`table`): Alert rows with acknowledge/suppress/resolve actions; rule rows with thresholds and create/edit/delete actions.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Approvals & leases — `/skywriter/approvals`

Shared approvals and leases: pending operation/plan decisions and active lease release.

**Elements**

- **Pending approvals** (`section`): Approval cards/list for requested operations/plans with approve/reject decision modal.
- **Active leases** (`table`): Lease rows with holder/resource/expiry and release action.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Audit log — `/skywriter/audit-log`

Filterable Skywriter audit/event history across fleet and operations with search, detail and pagination.

**Elements**

- **Audit search/filters** (`filters`): Search/date/action/actor/resource/outcome filters.
- **Audit events** (`table`): Event rows with timestamp/action/actor/scope/resource/outcome and expandable safe details.

**Endpoints:** shared `skywriter` surface inventory (235 endpoints; see above).

#### Skywriter settings — `/admin/skywriter/settings`

Skywriter administration: production readiness, provider mode/HTTPS bounds, control-plane readiness/failover, metadata-only secret references, enrollment tokens, identity credentials, console signing key, provider health and usage/billing status.

**Elements**

- **Production readiness / provider connection form** (`section`): Readiness gates, provider mode, base URL, allowed hosts, TLS/timeout/response/retry bounds and Save settings.
- **Control-plane, secret references and enrollments** (`section`): Control-plane refresh/failover controls; secret-ref metadata create/edit/deactivate; enrollment token issue/claim/rotate/revoke/delete.
- **Identity credentials and console signing key** (`section`): Rotate/revoke site-cell/host credentials and rotate/revoke console signing key.
- **Provider health and billing status** (`section`): Read-only provider capabilities/health and usage/billing mode summary.
- **Settings operational dialogs** (`modal`): Token issue/claim/confirmations and credential rotation/revocation dialogs.

**Endpoints (17):** `POST /api/skywriter/console-signing-key/revoke`, `POST /api/skywriter/console-signing-key/rotate`, `POST /api/skywriter/control-plane/failover`, `POST /api/skywriter/control-plane/refresh`, `POST /api/skywriter/enrollments/{id}/revoke`, `POST /api/skywriter/enrollments/{id}/rotate`, `DELETE /api/skywriter/enrollments/{id}`, `POST /api/skywriter/enrollments/claim`, `POST /api/skywriter/enrollments`, `POST /api/skywriter/hosts/{id}/revoke-credential`, `POST /api/skywriter/hosts/{id}/rotate-credential`, `DELETE /api/skywriter/secret-refs/{id}`, `PATCH /api/skywriter/secret-refs/{id}`, `POST /api/skywriter/secret-refs`, `PATCH /api/skywriter/settings`, `POST /api/skywriter/site-cells/{id}/revoke-credential`, `POST /api/skywriter/site-cells/{id}/rotate-credential`

## Surface: Work Plaza (`work_plaza`)

Self-service portal and manager approvals: catalogue offerings, requests, product inventory, incidents, approvals, feedback and help.

### Work Plaza portal sidebar tree

Single Self service group with the seven portal tabs.

```text
└─ Self service
   ├─ Offerings → /plaza
   ├─ My requests → /plaza/requests
   ├─ My products → /plaza/products
   ├─ My incidents → /plaza/incidents
   ├─ Approvals → /plaza/approvals
   ├─ Feedback → /plaza/feedback
   └─ Help → /plaza/help
```

### Shared surface endpoint inventory (21)

- `POST /api/plaza/approvals/{id}/decision`
- `GET /api/plaza/approvals`
- `GET /api/plaza/catalogue/{id}`
- `GET /api/plaza/catalogue`
- `GET /api/plaza/categories`
- `GET /api/plaza/cis`
- `GET /api/plaza/feedback`
- `GET /api/plaza/help/{id}`
- `GET /api/plaza/help`
- `POST /api/plaza/incidents/{id}/replies`
- `GET /api/plaza/incidents/{id}`
- `GET /api/plaza/incidents`
- `GET /api/plaza/overview`
- `POST /api/plaza/products/{id}/removal`
- `PATCH /api/plaza/products/{id}`
- `GET /api/plaza/products`
- `POST /api/plaza/requests/{id}/action`
- `POST /api/plaza/requests/{id}/messages`
- `GET /api/plaza/requests/{id}`
- `GET /api/plaza/requests`
- `POST /api/plaza/requests`

### Screens

#### Offerings / catalogue — `/plaza`

Category-first self-service catalogue landing with search and category tiles; category/search view lists offerings with pricing/subscription/approval/duration chips and dynamic per-item request form.

**Elements**

- **Category search** (`filters`): Search field plus category tile grid with icon/colour/description.
- **Offering listing** (`table`): Paginated offering cards/table with name/description/pricing/billing/approval chips, Request buttons and Load more.
- **Request offering modal** (`modal`): Dynamic item-specific request form from the offering definition; submits request and redirects to My requests.

**Endpoints:** shared `work_plaza` surface inventory (21 endpoints; see above).

#### My requests — `/plaza/requests`

Own service requests and subscriptions with detail modal, follow-up messages, cancel/reopen actions and new-request link.

**Elements**

- **My requests table** (`table`): Request cards/rows with reference/status/catalogue item/form data and open action.
- **Request detail modal** (`modal`): Request details, status/timeline, follow-up message composer and cancel/reopen actions when allowed.
- **Browse offerings** (`action`): Link back to catalogue when no requests exist.

**Endpoints:** shared `work_plaza` surface inventory (21 endpoints; see above).

#### My products / inventory — `/plaza/products`

Own product/subscription inventory with quantity/pricing/source request and removal request; product managers get All products scope, corrections and ghost-entry removal.

**Elements**

- **Product scope toggle** (`tabs`): My products vs All products (manager only).
- **Products list** (`table`): Product rows with quantity/pricing/status/source request/removal offering; Remove/dismiss actions.
- **Removal request / product correction** (`modal`): Dynamic removal form or manager quantity/status correction with note.

**Endpoints:** shared `work_plaza` surface inventory (21 endpoints; see above).

#### My incidents — `/plaza/incidents`

Own incidents with public-safe status and reply composer to the service desk.

**Elements**

- **My incidents table** (`table`): Incident cards/rows with number/title/status/updated and open action.
- **Incident detail and reply** (`modal`): Public-visible incident detail, reply textarea and send reply action; reply reopens notice where configured.

**Endpoints:** shared `work_plaza` surface inventory (21 endpoints; see above).

#### Approvals — `/plaza/approvals`

Manager approval inbox for pending requests with request summary/form data and approve/reject actions; reject requires a reason.

**Elements**

- **Approval cards** (`section`): Pending approval cards with request summary and Approve/Reject buttons; unavailable state when no permission.
- **Decision modal** (`modal`): Approve or reject with optional/required note; submits decision and refreshes.

**Endpoints:** shared `work_plaza` surface inventory (21 endpoints; see above).

#### Feedback — `/plaza/feedback`

Own closure feedback invitations and submitted ratings/comments linked to incidents.

**Elements**

- **Feedback table** (`table`): Feedback rows/cards with incident reference, score/status and comment; public feedback link when pending.

**Endpoints:** shared `work_plaza` surface inventory (21 endpoints; see above).

#### Help — `/plaza/help`

Searchable published end-user self-help knowledge articles with article reader.

**Elements**

- **Help search** (`filters`): Search published end-user help articles.
- **Help article cards/reader** (`section`): Article cards/rows with title/summary; selecting opens the article reader.

**Endpoints:** shared `work_plaza` surface inventory (21 endpoints; see above).
