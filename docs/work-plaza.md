# Work Plaza - self-service portal and manager approvals

Work Plaza is a built-in, tenant-toggleable **plugin/app** (`work_plaza`) in the platform manifest (`config/plugins.json`). It is the self-service portal and manager-approval experience (backlog #4) and a showcase of the API-as-glue architecture: a separate client that browses eligible offerings, submits requests into Tiny Tickets, tracks subscriptions/products, and exposes only portal-safe requester/manager views.

## Packaging and ownership

- Manifest app id `work_plaza`, label/brand **Work Plaza**, rail icon `bi-shop-window`, short label `WP`, entry route `/plaza`, sidebar note "Self-service portal and approvals".
- Ported in place to the framework AppModel (#142): `WorkPlazaAppModel` owns the portal/catalogue/product/request/approval/incident/feedback/help objects, methods, queries, screens/custom slots, capabilities, context declarations and app-owned role pack; `WorkPlazaAppProvider` binds methods to the Work Plaza services. It keeps manifest API prefix `/api/plaza` and framework-projected routes `/plaza...`; legacy `WorkPlazaModule`/`WorkPlazaController`, frontend `modules/work-plaza.js`/`pages/work-plaza.js`, sidebar branch and dataSource convenience calls are removed. Declares `exposedScopes`, `requestedGrants` to Tiny Tickets domain APIs.
- Toggleable per tenant through **Administration -> Apps & plugins** (`workspace_plugins.json`). Disabling Work Plaza hides its rail entry/route and gates `/api/plaza` centrally with `403 plugin_disabled`. New tenants without an explicit plugin file enable it by default; the demo tenant seeds it enabled.
- Work Plaza consumes Tiny Tickets only through `WorkPlazaApiClientInterface` (`WorkPlazaService` has no Tiny Tickets repository or domain service dependencies). `LocalWorkPlazaApiClient` forwards to Tiny Tickets' `TinyTicketsPortalApi` as the calling `work_plaza` app. `HttpWorkPlazaApiClient` calls the legacy provider alias endpoints under `/api/tiny-tickets/v1/portal/...` using short-lived delegated app tokens and the shared `RemoteProviderClient`/`HttpTransportInterface`/`StreamHttpTransport` layer (the same metadata-driven dispatcher as `/api/apps/tiny_tickets/{operation}`), so it can be deployed standalone without changing the facade/frontend.
- Work Plaza owns its user product/subscription inventory in tenant file `work_plaza_products.json` through `WorkPlazaInventoryService` (storage only, no TT repositories). Product lines carry canonical ownership `ownerId`/`ownerTeamId`/`sharedWith` (framework migration normalizes `ownerId` from `userId` and ownership/team/share fields offline); tenant transfer/clone remaps owner/team/shared ids. Tiny Tickets requests are the single request/approval/fulfilment workflow; fulfilment hooks keep the inventory projection in sync.
- Work Plaza adds no separate request/approval storage; requests, approvals, messages and decisions use existing Tiny Tickets tenant repositories (with existing transfer/clone/delete coverage). Product inventory is included in full tenant exports/clones with user/request reference remapping and is purged on tenant deletion.

## Permissions, grants and roles

- **Cross-app grants:** Work Plaza requests Tiny Tickets scopes `service_catalog:read`, `service_requests:read`, `service_requests:write`, `approvals:read`, `approvals:write`, `feedback:read`, `knowledge:read`, `incidents:read`, `incidents:write` and the narrow `cmdb:reference` scope. Tiny Tickets exposes them and `AppGrantService` enforces the tenant grant on every provider call. Defaults are requested intersected with exposed until an administrator customises them at **Administration -> Apps & plugins** (`PATCH /api/platform/apps/work_plaza/grants`). Revoking a scope returns `403 app_grant_missing` for the affected operations (including `cmdb:reference` for CI lookups), disables related capability flags and is audited.
- **Work Plaza role pack:** the app-owned `app:work_plaza:role_pack.core` declares `app:work_plaza:portal_viewer` (default read-only portal access mapped from configured actor roles), `app:work_plaza:portal_requester` (portal read, request submit/manage, incident reply, own product removal plus narrow self-service provider permissions), `app:work_plaza:portal_approver` (adds approval inbox view/decision capabilities; decisions still need an assigned step and shared four-eyes policy), `app:work_plaza:offering_owner` (grants `app:tiny_tickets:service_catalog.manageOwn` so an owner can see/create/edit/deactivate only offerings where `ownerId` is themselves; ownership cannot be reassigned and changes still go through data approval) and `app:work_plaza:product_manager` (grants scoped `app:work_plaza:products.manage` for product inventory review, quantity/status corrections and ghost-entry removal within tenant/team/owner/consuming scope). Tenant/master admins map to a derived non-assignable `app:work_plaza:tenant_admin` role; legacy Work Plaza config roles are removed. Neither offering-owner nor product-manager grants approval, fulfilment, CMDB access or other users' requests.
- **Tiny Tickets roles remain authoritative:** submitting needs `service_requests.create`/`manage`; replying needs `tickets.create`/`update`; approval decisions need the normal approval permissions and an assigned step. Existing `service_request_manager`, data governance and support roles stay owned by Tiny Tickets.
- **Standalone service principal:** tenant administrators create Work Plaza client credentials bound to an API-only service account (create/rotate/revoke via Administration or API, exchange at `POST /api/platform/app-tokens/client-credentials`). Rotation/revocation immediately invalidates outstanding tokens; secrets are shown once and hashed at rest.
- Portal projections exclude internal notes, internal timeline events, resolution/fulfilment notes, staff-only CI/change details and governance catalogue fields. Only public incident replies/events are returned. Only published `end_user` knowledge articles appear in Help; published `internal` articles and drafts stay hidden.

## Category-first catalogue and CMDB CI fields

- `/plaza` opens on a **category landing page**. It fetches only active `service_catalog_categories` entries (configured base categories plus tenant data-managed entries with label, description, icon, colour, sortOrder and active flag) via `GET /api/plaza/categories`. No offerings are fetched on the initial screen.
- Selecting a category navigates to `/plaza?category=...`; submitting search navigates to `/plaza?search=...`. The server then filters and paginates eligible offerings through `GET /api/plaza/catalogue?category=&search=&limit=&offset=` returning `{items,total,limit,offset}`; the UI loads more in pages. Overview calls remain separate from offering catalog loading.
- Service catalogue item `category` is validated against the configured category list (free text is no longer accepted). Categories are managed by data administrators in **Tiny Tickets -> Data management -> Option lists -> Service catalogue categories**, including icon, colour and order, and go through data approval.
- Dynamic request forms support field types `ci-select` (single) and `ci-multiselect` (multi) using portal-safe CMDB references from `GET /api/plaza/cis?search=&type=&limit=&offset=`. The endpoint requires the `cmdb:reference` grant and returns only minimal raw reference fields for active, non-decommissioned CIs (`id`, `ciNumber`, `name`, `type`); clients compose option labels from metadata; staff notes, ownership, criticality, compliance/dependency data and decommissioned CIs are never exposed.
- On submit, the backend validates selected CI ids against the same referenceable/type-filter rules (`ciTypes`) and snapshots minimal `{id, ciNumber, name, type}` objects into request `formData`; the offline migration `bin/migrate-remove-api-label-fields` removes legacy `label` keys from older snapshots.

## Request pricing, subscriptions and product inventory

- Catalogue items support `billingModel` (`one_time` default or `subscription`), `pricing` lines (`{unit: token|currency, amount, cadence: one_time|monthly, perSeat, currency}` where token lines carry no currency), `quantityField` (numeric request field such as `seats`), `productKey`, `removalCatalogItemId` and declarative `hooks` (`activate`/`change`/`deactivate`). Subscription items default `activate`/`change` hooks to `work_plaza_inventory`. Legacy `cost`/`currency` remain for simple one-time pricing and compatibility.
- Service requests snapshot pricing lines, billing model, computed quantity, product key and optional `productId`/`productAction` (`add`, `change`, `remove`) at creation. `ServiceRequestService` remains free of Work Plaza logic: on fulfilment it dispatches the configured hook through generic `FulfilmentHookRegistry`.
- The built-in `work_plaza_inventory` handler materializes subscription requests as Work Plaza-owned `WorkPlazaProductDTO` lines (`work_plaza_products.json`) with active/removed status, quantity, pricing snapshot, offering/product key, source request reference, removal catalog mapping, timestamps and lifecycle events. One-time offerings stay in request history and do not create product lines.
- **My products** (`/plaza/products`) lists own active/removed products with quantity and pricing (tokens/currency, per-seat and monthly/one-time labels). Unsubscribe/request removal opens the configured removal offering's form and submits a normal service request with `productAction: remove` and the product id; the product remains active until staff fulfilment, then the deactivation hook marks it removed and stores the removal request reference.
- **Change quantity** hooks are supported for requests carrying `productAction: change` linked to an existing `productId`; the existing product quantity/pricing snapshot is updated on fulfilment.
- **Planned automated Skywriter VM provisioning (#132, milestone 16):** a normal service-request queue flow where a Work Plaza offering with the `skywriter_vm_provision` hook maps approved request fields to a Skywriter VM, shows the full pricing/affected cost in the manager approval inbox/decision modal, and queues the approved request for a dedicated automation worker assigned to the normal service-request queue. The worker provisions through Skywriter without a second approval; stuck/failed requests stay visible with retry, reassign-to-human, open VM/operation and manual-fulfilment actions. See [`skywriter.md`](skywriter.md) §15.
- **Skywriter metered usage mapping (#110):** Skywriter rate cards/billing accounts/invoice drafts/showback reports stay metadata-only and disabled by default until acknowledged; metered subscriptions/showback link product/offering provenance to Skywriter resource IDs without changing Work Plaza's subscription/product inventory lifecycle or duplicating pricing logic. Core adds no charging, payment/tax engine or ERP transmission.
- **Ghost tolerance:** inventory is a convenience projection. Removal hooks are idempotent - already-removed or missing product lines are a no-op, and external deletion of a product without a removal request is tolerated. Product inventory managers can inspect `scope=all` and mark stale/ghost entries removed or correct quantities with a note; adjustments are appended to the product event list.
- Cost/token totals are grouped by unit/currency and cadence only; core has no invoicing or token-to-money conversion.

## Surfaces and APIs

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/api/plaza/overview` | Portal name/tenant/user, capability flags (including `canManageProducts`), and counts. |
| GET | `/api/plaza/categories` | Data-managed catalogue categories (label, description, icon, colour, sortOrder) for the category-first entry; no offering counts. |
| GET | `/api/plaza/catalogue` | Server-filtered/paginated eligible active visible offerings (`search`, `category`, `limit`, `offset`, max 100) with portal-safe fields, form schemas and pricing metadata. |
| GET | `/api/plaza/catalogue/{id}` | Eligible offering detail or `404 work_plaza_offering_not_found`. |
| GET | `/api/plaza/cis` | Minimal portal-safe active CI references for CI form fields; requires `cmdb:reference`. |
| GET | `/api/plaza/requests` | Signed-in user's own service requests with safe status/pricing/approval summary. |
| POST | `/api/plaza/requests` | Submit `{ catalogueItemId, formData, productId?, productAction? }`; validates eligibility/form/CI fields, snapshots offering/pricing/quantity and creates manager approval chain when required. |
| GET | `/api/plaza/requests/{id}` | Own request detail: submitted form data, safe events and cancel/reopen/message permissions. |
| POST | `/api/plaza/requests/{id}/action` | Own request `cancel` (reason required) or `reopen`. |
| POST | `/api/plaza/requests/{id}/messages` | Own request follow-up message recorded on the request event timeline. |
| GET | `/api/plaza/products` | Own product/subscription inventory; `scope=all` returns all tenant products for `app:work_plaza:products.manage` and includes removal-offering metadata for active products. |
| POST | `/api/plaza/products/{id}/removal` | Create a normal removal request via the product's configured removal catalogue item for the requester's own active product. |
| PATCH | `/api/plaza/products/{id}` | Product inventory manager correction: `quantity`, `status` (`active`/`removed`) and optional `note`; requires `app:work_plaza:products.manage`. |
| GET | `/api/plaza/incidents` | Own incidents with safe status, priority, expected dates. |
| GET | `/api/plaza/incidents/{id}` | Own incident detail with public replies/events only, expected dates, feedback link and reply/reopen state. |
| POST | `/api/plaza/incidents/{id}/replies` | Own incident public reply; replying to Resolved/Closed reopens automatically. |
| GET | `/api/plaza/approvals` | Manager approval inbox: pending `service_request` approval steps assigned to the caller. |
| POST | `/api/plaza/approvals/{id}/decision` | Approve, reject (reason required) or delegate via the shared approval primitive; updates request status/event/outbox notification. |
| GET | `/api/plaza/feedback` | Own post-closure feedback invitations/responses with tokenised public links. |
| GET | `/api/plaza/help` | Published `end_user` self-help article summaries; supports `search`. |
| GET | `/api/plaza/help/{id}` | Published `end_user` self-help article body; internal/draft returns `404 work_plaza_help_not_found`. |

## UI routes and surfaces

Work Plaza renders through framework-projected screens/custom slots (`public/assets/js/ui/work-plaza-slots.js`) and the generic product-inventory desk list at `/plaza/admin/products`:

- **Categories / Offerings** (`/plaza`) - category tile landing page with icon/colour/description and search; selecting a category (`?category=`) or search (`?search=`) loads paginated offering cards with pricing, subscription/approval/duration chips and a dynamic per-item request form.
- **My requests** (`/plaza/requests`) - own requests, safe detail modal with submitted fields (including CI reference labels), approval/status timeline, cancel/reopen and follow-up messages.
- **My products** (`/plaza/products`) - own product/subscription inventory with quantity, token/currency pricing, activation/source request, subscribe/removal request action and removed history; product managers also get an **All products** scope with **Mark removed** reconciliation action.
- **My incidents** (`/plaza/incidents`) - own incidents with public reply/event timeline, expected dates, feedback prompt where pending, and reply box that marks automatic reopen.
- **Approvals** (`/plaza/approvals`) - pending approvals assigned to the signed-in manager with request summary/form data and approve/reject actions (reject requires a reason).
- **Feedback** (`/plaza/feedback`) - own closure feedback invitations and submitted ratings/comments.
- **Help** (`/plaza/help`) - searchable published `end_user` self-help articles.
- **Product inventory desk** (`/plaza/admin/products`) - generic framework list screen using the `manage_list` method, available to product managers within their projected tenant/team/owner/consuming scope.

## Demo verification fixtures

The demo seeder enables Work Plaza and seeds:

- a tenant-managed catalogue category **Workplace & onboarding** (`bi-person-plus`, primary, sortOrder 5) alongside base categories;
- a `Work Plaza verification new starter` catalogue request by `emma.clarke@northwind.example` (from **New starter onboarding**) with a follow-up message and pending `service_request_manager` approval step, exercising the approval inbox and request timeline;
- modern offerings with token/currency recurring pricing, seats quantity field, product keys, removal mappings and the public **Cancel product subscription** removal offering;
- a fulfilled **Email account** subscription request for Emma that creates an active Work Plaza product inventory line (`work_plaza_products.json`), ready for My products/removal-request and product-manager ghost-entry verification;
- the demo Work Plaza service-principal credential and published end-user/internal Help fixtures.

## Tests

- PHP (`tests/run.php`): cross-app grant defaults/consent/revocation/audit/export; delegated app tokens, provider HTTP endpoints, standalone HTTP Work Plaza client; client credentials; catalogue category validation/query pagination, CI reference grant and safe snapshots, dynamic `ci-select`/`ci-multiselect` validation; pricing/billing/subscription validation; product inventory creation on fulfilment, removal requests, ghost tolerance, product-manager corrections; offering-owner scope and permission boundaries; inventory transfer/clone/delete; existing Work Plaza request/approval/incident/feedback/help tests; demo fixtures.
- DOM (`tests/dom/work-plaza.test.mjs`): framework runtime/projection-driven portal screens/custom slots (no legacy page/module/sidebar), category-first landing (no offerings preloaded), server category/search requests and dynamic form submission; dynamic CI picker filtering/submission; My products pricing/removal request flow; product-manager reconciliation; generic `/plaza/admin/products` inventory list; requests detail/follow-up; incidents public timeline/reply; approval reject reason and decision API; feedback/help rendering; projected access-based control gating.
