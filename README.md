# Tiny Tickets

Tiny Tickets is a small, self-hosted ITSM platform built with dependency-free **PHP 8** and a vanilla ES-module browser UI (no build step; locally bundled Bootstrap 5.3, Bootstrap Table, Bootstrap Icons and jQuery). A local JSON control plane manages the installation, while every tenant owns a physically isolated storage volume (JSON directory, SQLite file or dedicated PostgreSQL database) including its blobs, archives, jobs and app namespaces.

## Direction and architecture

- **Modular monolith, dependency-free core.** `src/App.php` is the manual composition root; modules own routes, forms, metadata, policies and lifecycle hooks through shared registries. No Composer framework, no container library, no runtime bundler.
- **Data-driven ITSM.** Workflows, categories, option lists, roles/permissions, forms, routing, SLA policies and app settings are defined in `config/itsm/*.json`, `config/forms/*.json` and typed app-settings definitions rather than hard-coded screens.
- **Tenant isolation first.** Every repository query/mutation is tenant-scoped. Tenants can use per-tenant JSON, SQLite or PostgreSQL volumes with tenant blobs/archives; backups/restores create fresh tenant volumes and cascade deletion purges all tenant data.
- **Explicit authorization layering.** Tenant isolation, capabilities, scoped role assignments (`tenant`, `queue`, `ci`, `project`, `drawer`, `team`, `admin_area`), object policy decisions, field redaction, cross-app provider grants and audit are separate layers. See [`docs/authorization-layering.md`](docs/authorization-layering.md).
- **Built-in vs plugin/app boundaries.** Apps (Tiny Tickets, Governance, Doc Drawer, Scope Crepe, Sale Sail, Skywriter, Work Plaza) are manifest-declared, toggleable where appropriate, and communicate through generic provider contracts/granted scopes rather than direct repository access. Read [`docs/design-vision.md`](docs/design-vision.md) before contributing.

The machine-readable product model is [`docs/product/application-model.json`](docs/product/application-model.json); a detailed capability catalogue is in [`docs/feature-overview.md`](docs/feature-overview.md).

## Requirements

- PHP 8.1 or newer (tested on PHP 8.3) with `json`, `session`, `openssl` and `mbstring`.
- A writable data directory (created automatically on first run, outside the web root).
- Optional: Node.js/npm for the jsdom frontend test suite; PHP `pdo_sqlite`/`pdo_pgsql` and a PostgreSQL DSN for SQLite/PostgreSQL storage tests; `ldap` extension is **not** needed (a dependency-free LDAP client is bundled).

## Quick start

```sh
php -S 127.0.0.1:8080 -t public public/router.php
```

Open <http://127.0.0.1:8080>. The setup wizard creates the first tenant, authentication source (local accounts or LDAP/Active Directory), support group, administrator account and default mail account. A fresh installation has no login until setup runs.

- **Scripted install / restore:** `php bin/install` initialises non-interactively (options in [`docs/install.md`](docs/install.md)); tenant dump/backup restore and storage options are supported.
- **Demo tenant:** tick *Create a sample demo tenant* in setup, use **Tenants -> Add demo tenant**, `php bin/seed-demo --tenant`, or seed a fresh installation with `php bin/seed-demo` (`demo@northwind.example / demo`). See [`docs/demo.md`](docs/demo.md).
- **Read-only demo hosting:** set `TINY_TICKETS_READ_ONLY=1` and make the seeded data directory read-only; see [`docs/demo.md`](docs/demo.md).
- **Apache:** point the document root at `public/` (or alias it under a subdirectory; `.htaccess` has no hard-coded `RewriteBase`). Subdirectory and Apache Basic examples are in [`docs/install.md`](docs/install.md).
- **Data directory:** defaults to `<project>/data`; override with `TINY_TICKETS_DATA_DIR`. Keep `data/` outside the public web root; `data/.htaccess` is only defence in depth.

## Functional overview

### Service desk and ITSM operations

- **Incidents and major incidents** – report, priority matrix, routing, assignment, workflow, public replies/internal notes, SLA clocks, major-incident command roles and structured public/stakeholder/internal updates. See [`docs/itsm-modules.md`](docs/itsm-modules.md) and [`docs/major-incidents.md`](docs/major-incidents.md).
- **SLA/SLM and business calendars** – contract/service/CI/priority targets, pause/reopen recalculations, calendars, alerts and service-owner reporting. See [`docs/sla-calendars.md`](docs/sla-calendars.md) and [`docs/service-profiles.md`](docs/service-profiles.md).
- **Problems, changes, releases and service requests** – problem lifecycle/workarounds, change approvals with collisions, templates/freeze/maintenance calendar, releases/deployments, service catalogue/request fulfilment. See [`docs/itsm-modules.md`](docs/itsm-modules.md), [`docs/change-templates-and-calendar.md`](docs/change-templates-and-calendar.md), [`docs/release-management.md`](docs/release-management.md) and [`docs/service-catalogue.md`](docs/service-catalogue.md).
- **Knowledge, feedback, PIR and continual improvement** – KCS articles with inside/end-user audiences, CSAT invitations, post-incident reviews, improvement actions and KPI reports. See [`docs/itsm-modules.md`](docs/itsm-modules.md), [`docs/knowledge-quality.md`](docs/knowledge-quality.md), [`docs/continual-improvement.md`](docs/continual-improvement.md) and [`docs/reporting.md`](docs/reporting.md).
- **Customers, contracts, contacts and sites** – tenant-managed customer master data, entitlements, LDAP linkage and customer dashboards. See [`docs/customers.md`](docs/customers.md).
- **CMDB/DCIM, assets and vulnerabilities** – typed CIs with ownership, dependencies, rooms/racks/slot placement, unracked pool, discovery plugins, service profiles and imported vulnerability definitions/findings. See [`docs/itsm-modules.md`](docs/itsm-modules.md), [`docs/ci-discovery.md`](docs/ci-discovery.md) and [`docs/vulnerabilities.md`](docs/vulnerabilities.md).
- **Views, reporting and operations** – saved cross-entity views, operations/reporting dashboards, scheduled CSV report delivery and durable jobs. See [`docs/views.md`](docs/views.md), [`docs/reporting.md`](docs/reporting.md), [`docs/operations-dashboard.md`](docs/operations-dashboard.md) and [`docs/jobs.md`](docs/jobs.md).

### Shared apps and collaboration

- **Shared Teams & groups** – one shared group record/membership store (`groups.json`, `/api/groups`) used for support queues, scoped `team` role assignments, team-owned Doc Drawers and Sale Sail team ownership; no duplicate team store. See [`docs/roles-and-directory.md`](docs/roles-and-directory.md).
- **Sale Sail CRM** – isolated prospects/leads/opportunities, cold-calling assistant, priced offers with approval/PDF mail, shared-team ownership views and explicit mail sharing modes (`owner_only` default, `team_shared`, `tenant_view_all`) with ownership/collision cues. See [`docs/sale-sail.md`](docs/sale-sail.md) and [`docs/sale-sail-mail.md`](docs/sale-sail-mail.md).
- **Doc Drawer** – versioned spaces/pages/files, review/publish approvals, signed snapshot manifests, restricted node ACLs, team-owned drawers with scoped administration, connectors and offline `.drawio` embeds. See [`docs/doc-drawer.md`](docs/doc-drawer.md) and [`docs/drawer-connectors.md`](docs/drawer-connectors.md).
- **Scope Crepe project management** – portfolio, backlog, board, planning, roadmap, delivery reports, sprints, ceremonies, standups, dependencies, PRINCE2 governance overlay and project ACLs. See [`docs/project-management.md`](docs/project-management.md) and [`docs/prince2.md`](docs/prince2.md).
- **Work Plaza** – category-first employee portal, request/incident timelines, own product inventory, removal requests, manager approvals, help and feedback. See [`docs/work-plaza.md`](docs/work-plaza.md).
- **Governance, privacy and archiving** – lifecycle policies, near-line/cold archives, legal holds, compliance frameworks/assessments/obligations/findings, governance audit/evidence ledger, GDPR privacy request centre, retention and orphan cleanup. See [`docs/governance.md`](docs/governance.md), [`docs/archiving.md`](docs/archiving.md), [`docs/privacy-requests.md`](docs/privacy-requests.md), [`docs/retention.md`](docs/retention.md) and [`docs/attachments.md`](docs/attachments.md).

- **Skywriter infrastructure control plane (stage 1 complete: #91 foundation, #92 deployment/communication contract, #93 fleet hosts/ILA pointer, #94 storage/network/IPAM/quota intent, #95 VM shells/console gateway contract, #96 approvals/leases/epochs/lifecycle governance, #97 secrets provider contract/credential hardening, #98 usage metering/billing contracts and #99 mock-provider verification/demo fixtures/docs closure)** — Built-in `skywriter` manifest app with platform fleet sites, clusters, KVM hosts (nullable validated `ilaRef` ILA pointer, lifecycle transitions, observed separation, redacted tenant projection), host images/configurations, tenant-scoped operations/observed projections, namespaced roles/policies, deterministic local mock provider and hardened HTTP adapter, typed `skywriter_settings` (local/http, allowlist/TLS/timeout/retry, mounted mTLS cert/key/CA paths; no secret values), audit/events and Microsoft-style sentence-case navigation (`Overview`, `Sites`, `Hosts`, `Virtual machines`, `Storage`, `Networks`, `Templates`, `Images`, `Operations`, `Usage`, `Approvals`, `Audit log`, `Skywriter settings`). Optional `docker/core/Dockerfile` multi-target core image, reference Compose profiles under [`deploy/compose/skywriter/`](deploy/compose/skywriter/README.md) (core local mock, external control/worker/usage/console/site-cell, host-agent, bootstrap, secrets/data/observability/identity), external OCI image contract and scoped actorless core callback endpoints (`/api/skywriter/provider/{observed,operations,usage,heartbeat}`) with idempotency/sanitization are implemented. Storage clusters/pools, tenant volumes/snapshots/quotas, fabric profiles, networks/subnets, IP allocation intent and network ACLs are implemented with local mock provider vertical slices and quota admission hooks (#94). Tenant VM specs/pools/templates/ISO media/virtual-machine shells, lifecycle actions (`start`/`stop`/`restart`/`delete`), snapshots/clones/volume-network attach-detach and audited one-time console session hand-off are implemented with quota/approval hooks and local mock provider slices (#95). Shared-approval high-risk gates, four-eyes decisions, epoch-fenced operation leases, ordered/idempotent provider callbacks with stale-generation/epoch/expiry rejection, governance events/audit and operational-only lease/session/callback records are implemented (#96). Metadata-only Skywriter secret references (`skywriter_secret_refs.json`, `/api/skywriter/secret-refs`, Skywriter settings Secret references card) capture provider/purpose/scope locators without accepting/storing values, reject secret-like/PEM input, require platform secret authority with redacted non-manager views and redacted-field search safety, audit/event metadata without locators or values, export/clone only tenant-scoped locators with resolution timestamps cleared and document the external `SkywriterSecretStoreInterface`/OpenBao-Vault-Docker-Kubernetes-dev adapters, rotation/revocation/break-glass runbook and #13/#69 production gates (#97). Bounded usage metering (`skywriter_usage_records.json`/`skywriter_usage_rollups.json`, `/api/skywriter/usage`, Usage page with filters, quota projections and CSV export) validates metrics/units/periods/resources, dedupes record idempotency keys, rolls up safe totals and emits `usage.recorded`/`usage.rolled_up`/`quota.threshold_reached` while billing stays disabled; later RateCard/BillingAccount/InvoiceDraft contracts are documented only (#98). Demo fixtures seed a local/mock Skywriter fleet/ILA hosts/storage/network/VM/console/approval/secret-ref/usage showcase with demo operator/approver accounts, and an integrated PHP test plus per-slice suites verify the stage 1 flow end to end (#99). Stage 2/M2 (HA/live migration/multi-site/DR, real external infrastructure services, production #13/#69 gates and billing) remains deferred; see [`docs/skywriter.md`](docs/skywriter.md) and [`docs/demo.md`](docs/demo.md).

### Administration, identity and platform

- **Users, roles and scoped assignments** – canonical namespaced roles/permissions, tenant/platform principals, shared teams, object policies, field facets and delegated administration. See [`docs/roles-and-directory.md`](docs/roles-and-directory.md), [`docs/authorization-hardening.md`](docs/authorization-hardening.md) and [`docs/scoped-resources-and-settings.md`](docs/scoped-resources-and-settings.md).
- **Local, LDAP/AD, OIDC, MFA, SCIM and tokens** – one identity namespace per tenant, simple-bind LDAP directory, optional OIDC PKCE, TOTP MFA/session controls, SCIM 2.0, quotas/rate limits and hashed bearer tokens (including external mail/inbound/discovery agents). See [`docs/auth-hardening.md`](docs/auth-hardening.md), [`docs/scim.md`](docs/scim.md), [`docs/quotas.md`](docs/quotas.md) and [`docs/install.md`](docs/install.md).
- **Mail and notifications** – core renders/queues notifications; external `bin/mail-agent` handles SMTP/IMAP leases, retries, bounces and Sale Sail CRM mail. See [`docs/mail-agent.md`](docs/mail-agent.md) and [`docs/user-notifications.md`](docs/user-notifications.md).
- **Install-to-install federation and versioned provider API v1 (#87)** – explicit connected-installation peer registry/trust bootstrap and encrypted credentials, `/api/provider/v1/{provider}/...` negotiation/handshake/gateway idempotency/preconditions, cross-install external references with safe cached projections, and scoped Tiny Tickets incident search/read/link operations for remote installed apps (e.g. Scope Crepe) without shared databases or tenant-wide permissions. See [`docs/platform-shell.md`](docs/platform-shell.md) and [`docs/api-contract.md`](docs/api-contract.md).
- **Stateless multi-node HA and PostgreSQL topology (#90)** – explicit active-active stateless web/worker mode over one shared PostgreSQL primary with managed standby/fencing, shared control plane (`PostgresPlatformControlClient`), shared session handler, shared throttles/rate limits/jobs/outbox, shared blob root/object-gateway storage for attachments/Doc Drawer/cold archives, `/api/health/live` + `/api/health/ready` checks and `503 ha_not_ready` gating, readiness/storage rejection of node-local JSON/SQLite/native-session/local-blob configurations, PostgreSQL connect/serialization retry/timeouts/advisory document locks and one-off `bin/postgres-migrate`. Single-node deployments remain compatible; see [`docs/ha-operations.md`](docs/ha-operations.md).
- **Identity federation for cross-install users (#89)** – tenant-configurable trusted OIDC issuer/audience/client registry (write-only encrypted secrets/JWKS, claim mapping, non-admin roles, domains, scope ceilings, optional peer binding), public provider discovery, signed user-assertion exchange with replay protection and no token chaining, mapped/JIT tenant users and short-lived delegated provider tokens with full actor/grant/scope audit; LDAP remains per-install (not SSO), secrets excluded from exports and Administration -> Authentication provider management. See [`docs/identity-federation.md`](docs/identity-federation.md).
- **Standalone/remote app frontends and sessionless auth (#88)** – manifest `frontend.standalone` deployment contract, public bootstrap/health, tenant-aware OIDC authorization-code + PKCE login without a Tiny Tickets PHP session, one-time hashed codes/rotating refresh tokens exchanged for delegated `ttapp_...` provider tokens, exact-origin CORS/CSP/CSRF rules, lightweight metadata-driven standalone client and OpenAPI metadata. Bundled in-shell apps remain unchanged. See [`docs/standalone-apps.md`](docs/standalone-apps.md).
- **Storage, transfer and lifecycle** – per-tenant JSON/SQLite/PostgreSQL volumes, app bindings, portable backups/restores, tenant export/import/clone, schema/data migrations and cascade deletion. See [`docs/storage.md`](docs/storage.md) and [`docs/tenant-transfer.md`](docs/tenant-transfer.md).
- **Webhooks, monitoring, integrations and extensibility** – signed outbound webhooks, domain event/replay pipeline, monitoring ingestion, jobs and generic provider contracts. See [`docs/webhooks.md`](docs/webhooks.md), [`docs/domain-events.md`](docs/domain-events.md), [`docs/monitoring-ingestion.md`](docs/monitoring-ingestion.md) and [`docs/architecture-modules.md`](docs/architecture-modules.md).
- **UI foundation** – data-driven forms, design tokens/templates, shared decorators/access maps, key-based i18n (`en`/`de`/`ru`) and OpenAPI route/policy coverage. See [`docs/design-system.md`](docs/design-system.md), [`docs/i18n.md`](docs/i18n.md) and [`docs/api-contract.md`](docs/api-contract.md).

## Configuration and operations

Runtime settings live in `config/config.php` and environment variables (`TINY_TICKETS_DATA_DIR`, `TINY_TICKETS_URL`, `TINY_TICKETS_READ_ONLY`, storage/session/security flags); the complete table and authentication reference are in [`docs/install.md`](docs/install.md). Data-file and `secrets.json` references are in [`docs/storage.md`](docs/storage.md); core ITSM rules are in [`docs/itsm-modules.md`](docs/itsm-modules.md); API endpoint notes are in [`docs/api/endpoint-notes.md`](docs/api/endpoint-notes.md) with the generated contract in [`docs/api/openapi.json`](docs/api/openapi.json). Security baseline, CSP/session/CSRF/secrets/production notes are in [`docs/security.md`](docs/security.md).

Operational commands and scheduled processes are documented in their owning docs: `php bin/install` ([install](docs/install.md)), `php bin/seed-demo` ([demo](docs/demo.md)), `php bin/mail-agent` ([mail-agent](docs/mail-agent.md)), `php bin/job-worker`/`bin/send-reports` ([jobs](docs/jobs.md)), `php bin/archive-records` ([archiving](docs/archiving.md)), `php bin/cleanup-attachments`/`bin/retention` ([attachments](docs/attachments.md), [retention](docs/retention.md)), `php bin/tenant-backup`/`bin/tenant-restore` ([tenant-transfer](docs/tenant-transfer.md)), `php bin/postgres-migrate --dry-run|--json` ([HA operations](docs/ha-operations.md)), `php bin/openapi.php --check|--write` ([api-contract](docs/api-contract.md)) and `php bin/skywriter-compose-check` ([Skywriter deployment contract](deploy/compose/skywriter/README.md)).

## Documentation index

| Topic | Start here |
| --- | --- |
| Architecture direction, contributor rules and feature checklist | [`docs/design-vision.md`](docs/design-vision.md), [`docs/architecture-modules.md`](docs/architecture-modules.md) |
| Authorization, visibility and scoping layers | [`docs/authorization-layering.md`](docs/authorization-layering.md), [`docs/roles-and-directory.md`](docs/roles-and-directory.md), [`docs/authorization-hardening.md`](docs/authorization-hardening.md) |
| Installation, configuration, authentication and upgrades | [`docs/install.md`](docs/install.md), [`docs/auth-hardening.md`](docs/auth-hardening.md), [`docs/security.md`](docs/security.md) |
| Storage, data files, backups and transfers | [`docs/storage.md`](docs/storage.md), [`docs/tenant-transfer.md`](docs/tenant-transfer.md), [`docs/archiving.md`](docs/archiving.md) |
| ITSM process rules and modules | [`docs/itsm-modules.md`](docs/itsm-modules.md), [`docs/service-catalogue.md`](docs/service-catalogue.md), [`docs/sla-calendars.md`](docs/sla-calendars.md), [`docs/release-management.md`](docs/release-management.md), [`docs/reporting.md`](docs/reporting.md), [`docs/major-incidents.md`](docs/major-incidents.md) |
| Sale Sail CRM and mail | [`docs/sale-sail.md`](docs/sale-sail.md), [`docs/sale-sail-mail.md`](docs/sale-sail-mail.md) |
| Other apps and roadmap | [`docs/doc-drawer.md`](docs/doc-drawer.md), [`docs/project-management.md`](docs/project-management.md), [`docs/prince2.md`](docs/prince2.md), [`docs/work-plaza.md`](docs/work-plaza.md), [`docs/governance.md`](docs/governance.md), [`docs/privacy-requests.md`](docs/privacy-requests.md), [`docs/skywriter.md`](docs/skywriter.md) (Skywriter #91–#99 implemented — stage 1 complete; M2 hand-off documented), [`deploy/compose/skywriter/`](deploy/compose/skywriter/README.md) (optional core image/Compose reference) |
| API contract and endpoint notes | [`docs/api-contract.md`](docs/api-contract.md), [`docs/api/openapi.json`](docs/api/openapi.json), [`docs/api/endpoint-notes.md`](docs/api/endpoint-notes.md), [`docs/api/bot-actors.md`](docs/api/bot-actors.md) |
| Mail, notifications, attachments, jobs and webhooks | [`docs/mail-agent.md`](docs/mail-agent.md), [`docs/user-notifications.md`](docs/user-notifications.md), [`docs/attachments.md`](docs/attachments.md), [`docs/jobs.md`](docs/jobs.md), [`docs/webhooks.md`](docs/webhooks.md) |
| Standalone/remote app deployment and auth | [`docs/standalone-apps.md`](docs/standalone-apps.md) |
| Cross-install identity federation | [`docs/identity-federation.md`](docs/identity-federation.md) |
| Stateless multi-node HA and PostgreSQL topology | [`docs/ha-operations.md`](docs/ha-operations.md) |
| UI, i18n and design system | [`docs/design-system.md`](docs/design-system.md), [`docs/i18n.md`](docs/i18n.md) |
| Demo tenant, testing and product model | [`docs/demo.md`](docs/demo.md), [`docs/testing.md`](docs/testing.md), [`docs/product/application-model.json`](docs/product/application-model.json), [`docs/product/design-guide.md`](docs/product/design-guide.md) |
| Full feature catalogue (moved README detail) | [`docs/feature-overview.md`](docs/feature-overview.md) |

## Testing

```sh
# Dependency-free PHP domain/API/integration suite (temporary data dirs; never writes data/)
php tests/run.php

# i18n catalog/placeholder/key check
npm run test:i18n

# Browser DOM/UI suite (jsdom + real Bootstrap bundle)
npm install
npm run test:dom

# Everything (PHP + i18n + OpenAPI check + DOM)
npm run test:all
```

The PHP suite covers setup/install, auth/roles/scopes/teams, tickets, SLA, routing, assets/DCIM, changes/releases/problems/service requests/knowledge, customers, apps (Governance, Doc Drawer, Scope Crepe, Sale Sail, Skywriter, Work Plaza), privacy, transfers/clones, storage backends, platform checks, the Skywriter provider callback/mTLS/deployment contract, install-to-install federation/provider API v1, standalone app deployment + sessionless OIDC/PKCE, trusted identity federation and stateless multi-node PostgreSQL HA readiness/shared-state behavior. DOM tests cover page modules and shared UI widgets, including connected-installation peer management, identity-federation provider management and the metadata-driven standalone client, the Skywriter sentence-case shell, sites/hosts/ILA/storage/networks/virtual-machines/console/operations/usage/approvals/leases/secret-refs/audit flows, settings page and local mock-provider demo fixtures. Full suite descriptions and storage-test environment flags are in [`docs/testing.md`](docs/testing.md).

## Security and license

- Serve over HTTPS, set `TINY_TICKETS_URL` correctly, keep `TINY_TICKETS_DEBUG=false`, keep `data/` outside the web root and writable only by the PHP process, and protect `secrets.json`/agent config files. See [`docs/security.md`](docs/security.md).
- Tiny Tickets is free software under the **GNU General Public License, version 3 only (GPL-3.0-only)**. It is distributed **without any warranty**, including merchantability or fitness for a particular purpose; see [`LICENSE`](LICENSE) or <https://www.gnu.org/licenses/gpl-3.0.html>. Copyright (C) 2026 Tiny Tickets contributors.
