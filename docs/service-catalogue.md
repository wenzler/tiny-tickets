# Service catalogue backend

> **Product naming and packaging:** **Work Plaza** is the implemented self-service portal and manager-approval plugin/app (`work_plaza`, `#/plaza`, `/api/plaza`) - see [`docs/work-plaza.md`](work-plaza.md). It consumes this service-catalogue domain model, repositories and backend as its offering foundation and presents category-first eligible offerings, item request forms, own requests/incidents, product subscriptions, approvals, feedback links and published help.

## Entities and storage

- `ServiceCatalogItemDTO` (`src/Dto/ServiceCatalogItemDTO.php`) is persisted per tenant in `service_catalog_items.json` through `JsonServiceCatalogRepository` (`ServiceCatalogRepositoryInterface`). SQLite stores it in the dedicated `service_catalog_items` table / `tenant_documents`.
- Item fields: `id`, `tenantId`, `name`, `code` (unique slug), `description`, `category`, `icon`, `color`, `visibility` (`public` | `internal` | `hidden`), `sortOrder`, `active`, `ownerId`, `supportGroupId` (required owning support queue), `defaultPriority`, `version`, `formFields`, `eligibility`, `entitlement`, `cost`, `currency`, `billingModel` (`one_time` | `subscription`), `pricing`, `quantityField`, `productKey`, `removalCatalogItemId`, `hooks`, `approvalRequired`, `approverType`, `approvalThresholdCost`, `fulfilmentChecklist`, `linkedChangeTemplateId`, `referenceKnowledgeArticleId`, `fulfilmentDurationMinutes`, `createdAt`, `updatedAt`.
- `cost` and `currency` remain the legacy/simple one-time price/3-letter code. `pricing` is an optional list of pricing lines: `{unit: "token" | "currency", amount, cadence: "one_time" | "monthly", perSeat, currency}`. Token lines carry no currency code (sales/chargeback owns token valuation); currency lines require a 3-letter code. Duplicate unit+cadence lines are rejected. When `pricing` is empty, legacy `cost` is treated as a one-line currency price.
- `quantityField` names a numeric request form field (for example `seats`) used to snapshot request/product quantity. `productKey` identifies the product for inventory; subscription items default it from `code` when blank. `removalCatalogItemId` points to the normal catalogue request item used for unsubscribe/remove flows. `hooks` maps `activate`/`change`/`deactivate` to registered hook keys; currently `work_plaza_inventory` is supported and subscriptions default `activate`/`change` to it.
- `version` increments on every update and is snapshotted into submitted service requests.

## Categories

- Catalogue `category` values are validated against the data-managed option list `service_catalog_categories` (base entries in `config/itsm/lists.json` cover hardware, software, access, service and other; tenant entries are added through Option lists with `icon` Bootstrap Icons class, `color` badge colour, `sortOrder` and `active`). Free-text unknown categories are rejected with `422 validation_failed`.
- Data administrators/Data Manager manage entries (`GET/POST/PATCH/DELETE /api/lists` with data approval); Work Plaza consumes active categories in sort order through `/api/plaza/categories`. Category entries are included in tenant value-list export/clone and deletion.

## Forms and validation

- `formFields` is an array of FormRenderer field definitions (`name`, `label`, `type`, `required`, `col`, `options`, `default`, `min`, `max`, `minLength`, `maxLength`, `rows`, `help`, `placeholder`, `ciTypes`). Supported types: text, textarea, email, tel, number, select, checkbox, checkbox-group, date, datetime-local, url, hidden, `ci-select`, `ci-multiselect`.
- `ci-select`/`ci-multiselect` fields use portal-safe active CMDB references (optional `ciTypes` restricts to specific CI types). The Work Plaza provider endpoint `/api/plaza/cis` requires the narrow `cmdb:reference` grant; the same service (`ServiceCatalogService::validateFormData`) validates selected ids against active referenceable CIs and snapshots minimal `{id, ciNumber, name, type, label}` objects into request `formData` (never staff-only CMDB fields).
- The same schema renders the dynamic **New service request** form in Tiny Tickets (with staff/owned CI references) and Work Plaza; server-side validation rejects unknown fields, invalid selects, required/length/range/email/url/date/CI errors with `422 validation_failed`.

## Eligibility

`eligibility` supports `mode` (`all` default, or `any`) and rule arrays: `roles`, `groups`, `organisations`, `contracts`, `locations`, `ciIds`. Empty rule groups are ignored. Within a group any listed value may match; in `all` mode every non-empty group must match. Requester context uses the signed-in user's roles/groups/location/customer contact organisation and contracts, plus request input for organisation/contract/location/CIs. Ineligible items are hidden from `GET /api/service-catalog` and `/api/plaza/catalogue` and rejected on create. Visibility: `public` for everyone eligible, `internal` for staff roles with service request view-all/manage or catalogue manage permissions, `hidden` not offered for request creation.

## API and governance

- `GET /api/service-catalog` - eligible active visible items for the requester plus `permissions.canManage/canManageOwn`.
- `GET /api/service-catalog?manage=1` - all tenant items for catalogue managers (`app:tiny_tickets:service_catalog.manage`), or only items owned by the caller for `app:tiny_tickets:service_catalog.manageOwn` (`app:work_plaza:offering_owner` role).
- `GET /api/service-catalog/{id}`, `POST /api/service-catalog`, `PATCH /api/service-catalog/{id}`, `DELETE /api/service-catalog/{id}` (deactivate). Mutations are staged through the data approval workflow for non-approvers, including offering-owner changes; owners cannot reassign ownership. The Data Manager approves/rejects via `/api/data-changes`.
- Service request creation accepts `{ catalogueItemId, formData, productId?, productAction? }`; the request snapshots `catalogueItemId`, `catalogueItemVersion`, `catalogueItemName`, validated `formData`, `estimatedCost`, `currency`, `pricing` lines, `billingModel`, computed `quantity`, `productKey`, optional `productId`/`productAction` and `approvalPolicy` snapshot, and is bound to the catalogue item's required owning support queue. Later item edits do not alter existing requests. Creation records an audit event referencing the catalogue item and version. On fulfilment `ServiceRequestService` dispatches configured hooks via `FulfilmentHookRegistry` (the Work Plaza inventory hook materializes subscription product lines).
- `cost`/`pricing` metadata is visible to catalogue managers and the owning/eligible requester's portal projection.

## Admin and request UI

- Tiny Tickets -> Data -> Data management -> **Service catalogue** tab lists items with category label, owning support queue, pricing summary, form field count, status and cost/pricing; managers can edit metadata, required support queue, category select, JSON form fields, eligibility JSON, pricing lines JSON, fulfilment hooks JSON, billing model, quantity field, product key, removal request mapping, legacy cost/currency, approval policy, checklist and linked references. Pending changes go to Approvals. Offering owners with only `manageOwn` see **My catalogue offerings** and can only edit their own items.
- Tiny Tickets -> Service requests -> **New request** loads eligible catalogue items, renders the selected item's fields with FormRenderer (including CI pickers when metadata is available) and submits `{ catalogueItemId, formData }`. Falls back to the legacy generic form when no catalogue items exist.
- Service request detail displays the catalogue snapshot version, estimated cost, approval policy and submitted form data.

## Transfer and deletion

- Export/import/clone includes `serviceCatalogItems`; owner/support group/eligibility group/organisation/contract references are remapped where mappings exist. Work Plaza product inventory (`workPlazaProducts` in full bundles), data-managed categories (`valueLists`) and linked request/product references are included/remapped; secrets and audit logs are excluded. Tenant deletion purges `service_catalog_items.json`, `work_plaza_products.json` and SQLite tenant documents.

## Demo verification fixtures

The demo seeder creates **New starter onboarding** (tenant-managed category Workplace & onboarding, public, custom form, cost/currency, manager approval, fulfilment checklist, Workplace support queue), internal **Privileged access review** (CI picker field, role-restricted eligibility) and modern offerings: **Terminal server access** (EUR one-time), **Virtual machine** (EUR, 4 tokens/month subscription), **Storage allocation** (USD, 1 token/month subscription), **Office license** (GBP 18/seat/month subscription with `seats` quantity field and removal mapping), **Email account** (USD 6/month subscription with removal mapping) and **AD account** (GBP one-time), plus public **Cancel product subscription** removal request offering. It also seeds a fulfilled Email account subscription request/product fixture for Emma and a tenant-managed `Workplace & onboarding` category fixture alongside base categories. Demo accounts `demo-user@northwind.example` (requester, own requests only) and `demo-agent@northwind.example` (queue-scoped support agent) exercise visibility and fulfilment.
