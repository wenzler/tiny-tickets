# Service catalogue backend

> **Product naming and packaging:** **Work Plaza** is the implemented self-service portal and manager-approval plugin/app (`work_plaza`, `#/plaza`, `/api/plaza`) — see [`work-plaza.md`](work-plaza.md). It consumes this service-catalogue domain model, repositories and backend as its offering foundation and presents eligible offerings, item request forms, own requests/incidents, manager approvals, feedback links and published help.

## Entities and storage

- `ServiceCatalogItemDTO` (`src/Dto/ServiceCatalogItemDTO.php`) is persisted per tenant in `service_catalog_items.json` through `JsonServiceCatalogRepository` (`ServiceCatalogRepositoryInterface`). SQLite stores it in the dedicated `service_catalog_items` table / `tenant_documents`.
- Item fields: `id`, `tenantId`, `name`, `code` (unique slug), `description`, `category`, `icon`, `color`, `visibility` (`public` | `internal` | `hidden`), `sortOrder`, `active`, `ownerId`, `supportGroupId` (required owning support queue), `defaultPriority`, `version`, `formFields`, `eligibility`, `entitlement`, `cost`, `currency`, `approvalRequired`, `approverType`, `approvalThresholdCost`, `fulfilmentChecklist`, `linkedChangeTemplateId`, `referenceKnowledgeArticleId`, `fulfilmentDurationMinutes`, `createdAt`, `updatedAt`.
- `cost` and `currency` are stored per item; `currency` is an optional 3-letter ISO-style code, so different offerings can use different currencies. `ownerId` records the offering owner for display/governance but does not grant catalogue-edit rights by itself — item management still requires `app:tiny_tickets:service_catalog.manage` and follows the data-approval workflow.
- `version` increments on every update and is snapshotted into submitted service requests.

## Forms and validation

- `formFields` is an array of FormRenderer field definitions (`name`, `label`, `type`, `required`, `col`, `options`, `default`, `min`, `max`, `minLength`, `maxLength`, `rows`, `help`, `placeholder`). Supported types: text, textarea, email, tel, number, select, checkbox, checkbox-group, date, datetime-local, url, hidden.
- The same schema renders the dynamic **New service request** form in Tiny Tickets and is validated server-side by `ServiceCatalogService::validateFormData()`. Unknown fields are discarded; invalid select options, required fields, length/range/email/url/date rules are rejected with `422 validation_failed`.
- Legacy `catalogItem` option-list requests continue to use the generic `service_request` form and remain compatible.

## Eligibility

`eligibility` supports `mode` (`all` default, or `any`) and rule arrays: `roles`, `groups`, `organisations`, `contracts`, `locations`, `ciIds`. Empty rule groups are ignored. Within a group any listed value may match; in `all` mode every non-empty group must match. Requester context uses the signed-in user's roles/groups/location/customer contact organisation and contracts, plus request input for organisation/contract/location/CIs. Ineligible items are hidden from `GET /api/service-catalog` and rejected on create. Visibility: `public` for everyone eligible, `internal` for staff roles with service request view-all/manage or catalogue manage permissions, `hidden` not offered for request creation.

## API and governance

- `GET /api/service-catalog` — eligible active visible items for the requester plus `permissions.canManage`.
- `GET /api/service-catalog?manage=1` — all tenant items for catalogue managers (`app:tiny_tickets:service_catalog.manage`).
- `GET /api/service-catalog/{id}`, `POST /api/service-catalog`, `PATCH /api/service-catalog/{id}`, `DELETE /api/service-catalog/{id}` (deactivate). Mutations are staged through the data approval workflow for non-approvers; the Data Manager approves/rejects via `/api/data-changes`.
- Service request creation accepts `{ catalogueItemId, formData }`; the request snapshots `catalogueItemId`, `catalogueItemVersion`, `catalogueItemName`, validated `formData`, `estimatedCost`, `currency` and `approvalPolicy` snapshot, and is bound to the catalogue item's required owning support queue (caller-supplied support groups do not override it). Later item edits do not alter existing requests. Creation records an audit event referencing the catalogue item and version.

## Admin and request UI

- Tiny Tickets → Data → Data management → **Service catalogue** tab lists items with their owning support queue and cost/currency (displaying each item's own currency), and edits item metadata, required support queue, JSON form fields, eligibility JSON, cost, currency, approval policy, checklist and linked references. Pending changes go to Approvals.
- Tiny Tickets → Service requests → **New request** loads eligible catalogue items, renders the selected item's fields with FormRenderer, and submits `{ catalogueItemId, formData }`. Falls back to the legacy generic form when no catalogue items exist.
- Service request detail displays the catalogue snapshot version, estimated cost, approval policy and submitted form data.

## Transfer and deletion

- Export/import/clone includes `serviceCatalogItems`; owner/support group/eligibility group/organisation/contract references are remapped where mappings exist. Tenant deletion purges `service_catalog_items.json` and SQLite tenant documents.

## Demo verification fixtures

The demo seeder creates **New starter onboarding** (public, custom form, cost/currency, manager approval, fulfilment checklist, Workplace support queue) and **Privileged access review** (internal, role-restricted eligibility) so the catalogue admin, dynamic request form, queue ownership and approval workflows can be exercised end-to-end. It also seeds modern-workplace/onboarding offerings: **Terminal server access** (EUR), **Virtual machine** (EUR), **Storage allocation** (USD), **Office license** (GBP, per-seat form field), **Email account** (USD) and **AD account** (GBP), demonstrating per-item forms, owners, support queues and different currencies. Demo accounts `demo-user` (requester, own requests only) and `demo-agent` (queue-scoped support agent) exercise visibility and fulfilment.
