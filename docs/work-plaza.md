# Work Plaza — self-service portal and manager approvals

Work Plaza is a built-in, tenant-toggleable **plugin/app** (`work_plaza`) in the platform manifest (`config/plugins.json`). It is the self-service portal and manager-approval experience (backlog #4): a plaza of eligible offerings that submit requests into Tiny Tickets and expose only portal-safe requester/manager views.

## Packaging and ownership

- Manifest app id `work_plaza`, label/brand **Work Plaza**, rail icon `bi-shop-window`, short label `WP`, entry route `/plaza`, sidebar note "Self-service portal and approvals".
- Owns backend module `work_plaza` (routes under `/api/plaza`) and frontend module `work-plaza` (`#/plaza`); declared `exposedScopes`, `requestedGrants` to Tiny Tickets domain APIs and API prefix `/api/plaza`.
- Toggleable per tenant through **Administration → Apps & plugins** (`workspace_plugins.json`). Disabling Work Plaza hides its rail entry/route and gates `/api/plaza` centrally with `403 plugin_disabled`. New tenants without an explicit plugin file enable it by default; the demo tenant seeds it enabled.
- The app is in-shell today over the shared session/CSRF/API-token model, but it is structured as an **API consumer**: `WorkPlazaService` depends only on `WorkPlazaApiClientInterface` (no Tiny Tickets repositories or domain services). `LocalWorkPlazaApiClient` forwards calls to Tiny Tickets' `TinyTicketsPortalApi` as the calling `work_plaza` app. For standalone deployment, `HttpWorkPlazaApiClient` calls the provider HTTP endpoints under `/api/tiny-tickets/v1/portal/...` using short-lived delegated app tokens (`POST /api/platform/app-tokens/exchange`, `ttapp_…`, audience `tiny_tickets`, granted scope subset, acting user and tenant) and `HttpTransportInterface`/`StreamHttpTransport`; replace the local adapter with the HTTP client without changing `WorkPlazaService`/controller/frontend. Provider HTTP endpoints require delegated app tokens — ordinary user bearer tokens cannot call them directly — and re-check grants, token scopes, plugin enablement and actor permissions. It adds no separate storage files; requests, approvals, messages and decisions use the existing tenant repositories (and therefore existing transfer/clone/delete coverage).

## Permissions, grants and data boundaries

- **Cross-app grants:** Work Plaza's manifest requests Tiny Tickets scopes `service_catalog:read`, `service_requests:read`, `service_requests:write`, `approvals:read`, `approvals:write`, `feedback:read`, `knowledge:read`, `incidents:read` and `incidents:write`; Tiny Tickets exposes them and `AppGrantService` enforces the tenant grant on every provider call. Defaults are requested ∩ exposed until a tenant/master administrator customises them at **Administration → Apps & plugins** (`PATCH /api/platform/apps/work_plaza/grants`). Revoking a scope returns `403 app_grant_missing` for the affected operations, disables the related overview capability flags and is audited (calling app + actor + action + scopes). Saving an empty scope list revokes all scopes explicitly.
- **Standalone service principal:** for background/standalone jobs without an interactive user, tenant administrators can create a Work Plaza client credential bound to an existing API-only service account (`POST /api/platform/apps/work_plaza/credentials`, rotate/revoke actions, or Administration → Apps & plugins) and exchange `clientId`/`clientSecret` at `POST /api/platform/app-tokens/client-credentials` (JSON or HTTP Basic) for short-lived delegated app tokens. Rotation/revocation invalidates old tokens immediately; credential metadata/scopes/actor are audited and secrets are shown once.
- **Role separation:** Work Plaza has no dedicated human roles and does not bypass Tiny Tickets roles. The effective capability is the tenant's grant to `work_plaza` **plus** the acting user's own Tiny Tickets permissions, ownership/assignment and the provider's portal-safe own-scope projections. E.g. submitting also needs `service_requests.create`/`manage`, replying also needs `tickets.create`/`update`, approval decisions need the normal approval permissions and assigned step. Future Work Plaza-owned resources may introduce `app:work_plaza:*` roles separately.
- The provider returns portal-safe projections only: eligible catalogue fields, own requests/incidents, assigned approval inbox rows, own feedback and published `end_user` help. No staff notes, resolution/fulfilment internals, staff CI/change details or other tenants' records.
- Any authenticated user in a tenant with Work Plaza enabled can browse eligible offerings, submit requests, view **their own** requests and incidents, read published **end-user** help articles and see their own feedback invitations when the corresponding app grant and user permission are present.
- `My requests` / `My incidents` are strictly scoped to records whose requester email matches the signed-in user. Other users' records, on-behalf requests, other tenants and staff-only records return `404`.
- Approval inbox is available only to users with `approvals.view`/`decide`/`manage`; it lists pending approval-chain steps assigned to that user/role/group for `service_request` parents. Non-managers receive `403`.
- Portal projections exclude internal notes, internal timeline events, resolution notes, fulfilment notes, staff-only request/CI details and governance catalogue fields. Only public incident replies/events are returned; internal updates never appear.
- Only published knowledge articles whose audience is `end_user` are exposed as portal help summaries/details. Published `internal` (agents-only) articles, drafts, in-review and archived articles are not exposed; internal articles remain available in the staff KCS workspace. The default knowledge audience is `internal`, and staff list/modal views show audience badges plus an audience filter.

## Surfaces and APIs

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/plaza/overview` | Portal name/tenant/user, capability flags and counts (offerings, own requests/open incidents, pending approvals, pending feedback, help articles). |
| GET | `/api/plaza/catalogue` | Eligible active visible offerings (portal-safe fields and form schemas); supports `search`, `category`. |
| GET | `/api/plaza/catalogue/{id}` | Eligible offering detail or `404 work_plaza_offering_not_found`. |
| GET | `/api/plaza/requests` | Signed-in user's own service requests with safe status/approval summary. |
| POST | `/api/plaza/requests` | Submit `{ catalogueItemId, formData }`; server validates offering eligibility and per-item form fields, snapshots the catalogue item and creates a manager approval chain when `approvalRequired`. |
| GET | `/api/plaza/requests/{id}` | Own request detail: submitted form data, status, approval state, safe events and cancel/reopen/message permissions. |
| POST | `/api/plaza/requests/{id}/action` | Own request `cancel` (reason required) or `reopen`. |
| POST | `/api/plaza/requests/{id}/messages` | Own request follow-up message recorded on the request event timeline. |
| GET | `/api/plaza/incidents` | Signed-in user's own incidents with safe status, priority, expected response/resolution dates. |
| GET | `/api/plaza/incidents/{id}` | Own incident detail with public replies/events only, expected dates, closure feedback link and reply/reopen state. |
| POST | `/api/plaza/incidents/{id}/replies` | Own incident public reply; replying to a Resolved/Closed incident reopens it automatically. |
| GET | `/api/plaza/approvals` | Manager approval inbox: pending `service_request` approval steps assigned to the caller, with safe request summary/form data. |
| POST | `/api/plaza/approvals/{id}/decision` | Approve, reject (reason required) or delegate via the shared approval primitive. Service-request decisions update status, add an audit event and queue a `service_request_decided` outbox email to the requester. |
| GET | `/api/plaza/feedback` | Own post-closure feedback invitations/responses with tokenised public feedback links for pending/non-expired items. |
| GET | `/api/plaza/help` | Published `end_user` self-help article summaries; supports `search`. |
| GET | `/api/plaza/help/{id}` | Published `end_user` self-help article body; internal/draft articles return `404 work_plaza_help_not_found`. |

## UI routes and surfaces

Work Plaza uses the plugin shell/sidebar tree at `#/plaza`:

- **Offerings** (`#/plaza`) — searchable/category-filtered eligible offering cards with cost/approval/time metadata; opens a dynamic per-item FormRenderer form and submits the request.
- **My requests** (`#/plaza?tab=requests`) — own requests, safe detail modal with submitted fields, approval/status timeline, cancel/reopen and follow-up messages.
- **My incidents** (`#/plaza?tab=incidents`) — own incidents with public reply/event timeline, expected dates, feedback prompt where pending, and a reply box that marks automatic reopen.
- **Approvals** (`#/plaza?tab=approvals`) — pending approvals assigned to the signed-in manager with request summary/form data and approve/reject actions (reject requires a reason).
- **Feedback** (`#/plaza?tab=feedback`) — own closure feedback invitations and submitted ratings/comments.
- **Help** (`#/plaza?tab=help`) — searchable published `end_user` self-help articles.

The existing Tiny Tickets staff SPA is unchanged; staff still use the full incident/service-request/KCS pages, while Work Plaza is a separately gated app surface.

## Demo verification fixture

The demo seeder enables Work Plaza and creates a `Work Plaza verification new starter` catalogue request by `emma.clarke@northwind.example` from **New starter onboarding**. It includes a requester follow-up message and a pending `service_request_manager` approval step so the manager approval inbox (`alex.morgan@northwind.example`) and Work Plaza request timeline can be verified end to end.

## Tests

- PHP (`tests/run.php`): cross-app grants (defaults, explicit consent/revocation, validation, admin gating, `app_grant_missing`, overview capability update, audit, export, Work Plaza client contract reflection); delegated app token exchange/expiry/tamper/app-token chaining/missing-scope checks, provider HTTP portal endpoints requiring app tokens and the standalone `HttpWorkPlazaApiClient` consuming all portal operations end to end; service-principal client credential create/rotate/revoke, Basic/JSON exchange, current-grant override and immediate token invalidation; manifest/module/API-prefix ownership and plugin-disabled gating; catalogue eligibility/safe projection; request validation and own scoping; approval-chain creation, manager inbox, reject reason validation, approve/reject status updates, audit events and `service_request_decided` outbox mail; own incident safety (internal notes/resolution notes excluded), public reply auto-reopen; own feedback links; published end-user help only with published internal articles excluded; HTTP overview/request list; demo verification fixture; platform main-app/all-disabled handling.
- DOM (`tests/dom/work-plaza.test.mjs`): manifest/module/sidebar; offerings search and dynamic form submission; requests detail/follow-up; incidents public timeline/reply; approval reject reason and decision API; feedback/help rendering and help detail. Knowledge DOM regression coverage also checks audience badges/filter and modal audience display.
