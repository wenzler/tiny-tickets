# Skywriter infrastructure control plane — architecture and stage 1 plan

Skywriter is the built-in Tiny Tickets app (`skywriter`) for declarative infrastructure: desired sites, KVM hosts, storage, network fabric and virtual-machine shells, with explicit approvals, audit and observed-state projections. Tiny Tickets is the authoring, policy, approval, audit and administration surface; external Skywriter services and host runtimes perform reconciliation. This document is the **Milestone 10 stage 1 plan** (foundation + M1 single-site declarative lifecycle), the component/deployment contract, and the direction for later stages.

The epic remains **#77** (`Built-in Skywriter: autonomous declarative infrastructure control plane`). Stage 1 implementation is split into **#91–#99**: **#91 foundation, #92 Docker/OCI/compose/provider contract and #93 fleet sites/KVM hosts/ILA pointer are implemented** (see below); **#94–#99 remain planned**. Nothing in this document adds infrastructure libraries, external daemons or third-party PHP dependencies to Tiny Tickets core.

## 0. Implementation status

### #91 foundation slice — implemented

- **App contract:** `config/plugins.json` declares builtIn toggleable app `skywriter` (`moduleIds`/`frontendModules` `skywriter`, API prefix `/api/skywriter`, storage namespace `skywriter`, primary action `Add site`, admin section Infrastructure -> `Skywriter settings`, runtime provider `TinyTickets\Apps\SkywriterAppProvider`). Disabling the app gates its API (`403 plugin_disabled`) and hides/denies frontend routes/sidebar state.
- **Backend/API:** `SkywriterModule` contributes meta/config and routes: overview; sites list/create/show/update/delete; operations list/create/show/cancel/retry; observations list/show; audit log; provider health/capabilities; settings get/patch. `SkywriterService` enforces validation, platform-scoped site mutation constraints, tenant isolation, idempotency, read-only refusal, desired/observed separation and audit/events.
- **Storage classification:** platform fleet sites live in the platform control document `skywriter_fleet.json` through `PlatformControlClientInterface` (`JsonSkywriterRepository`), never in tenant volumes. Tenant-scoped `skywriter_operations.json`, `skywriter_observations.json` and `skywriter_settings.json` are app-routed tenant documents; full export/clone remaps/imports them and cascade deletion purges them while leaving platform fleet sites untouched. Platform sites are excluded from tenant exports.
- **Roles/policies:** namespaced roles `app:skywriter:platform_admin`, `app:skywriter:platform_operator` (declared `platformScoped: true` and assignable with platform scope), `app:skywriter:site_operator`, `app:skywriter:tenant_operator`, `app:skywriter:viewer`, `app:skywriter:approver`, `app:skywriter:provider_agent`; permissions `app:skywriter:view`, `app:skywriter:site.manage`, `app:skywriter:operation.manage`, `app:skywriter:approve`, `app:skywriter:settings.read`, `app:skywriter:settings.manage`, `app:skywriter:provider.ingest`, `app:skywriter:provider.usage`, `app:skywriter:secret.manage`. `SkywriterPolicies` defines `skywriter_site` (platform mutation constraint, redacted tenant read projection), `skywriter_operation`, `skywriter_observation`, `skywriter_audit_log`, `skywriter_settings`, `skywriter_provider` and `skywriter` workspace objects. Tenant administrators cannot grant platform-scoped roles; platform roles assigned at tenant scope do not widen into platform/fleet authority.
- **Provider seam:** `SkywriterProviderInterface` (`capabilities`, `health`, `syncDesired`, `getObserved`, `createOperation`, `getOperation`, `cancelOperation`). `LocalSkywriterProvider` is deterministic and in-process; it resolves desired -> operation -> observed with idempotency and a mock `input.simulate=fail` hook for failure/retry tests. `HttpSkywriterProvider` uses the shared `ProviderHttpPolicy`/`ProviderHttpExecutor` hardening (HTTPS/SSRF/no redirects/host allowlist/TLS/timeouts/response limit/retries/correlation/idempotency headers) and structured `provider_*` errors. mTLS/provider-credential/callback wiring remains #92/#96/#97.
- **Typed settings/forms/i18n:** `AppSettingsDefinition skywriter_settings` (`providerMode` local/http, `baseUrl`, `allowedHosts`, `verifyTls`, `timeoutSeconds`, `maxResponseBytes`, `retryCount`, `billingMode` fixed `disabled`; HTTPS/allowlist validation; audited; read/manage authorization; no secret fields/values), forms `config/forms/skywriter_site.json` and `skywriter_settings.json`, `config/itsm/skywriter.json` vocabularies/metrics (compute.vcpu/vcpu_hour, compute.memory/gib_hour, storage.block/object/snapshot/template_iso gib_month, network egress/ingress gib, network.ip ip_hour, console.session minute, operations.manual operation), and complete en/de/ru keys.
- **UI shell:** `public/assets/js/modules/skywriter.js`, `pages/skywriter.js`, `pages/skywriter-settings.js`, `ui/skywriter-widgets.js` and plugin sidebar implement Microsoft-style sentence-case labels (`Overview`, `Sites`, `Hosts`, `Virtual machines`, `Storage`, `Networks`, `Templates`, `Images`, `Operations`, `Approvals`, `Audit log`; `Add site`, `Retry operation`, `Cancel operation`, `Sync site`; `Skywriter settings`). Overview, sites CRUD/detail, operations/detail/retry/cancel, audit log and settings are functional; later-slice sections render clear stage-1 placeholders rather than broken routes.
- **Verification:** PHP `tests/run.php` and DOM `tests/dom/skywriter.test.mjs` (5 tests) cover #91–#93 foundation, fleet/host/ILA, callback/mTLS and deployment-contract behaviour; i18n and OpenAPI checks pass via `npm run test:all`; `bin/skywriter-compose-check --static-only` validates the deployment contract without Docker.

### #92 deployment and communication contract — implemented

- **Core image:** `docker/core/Dockerfile` is a multi-target (`web`, `worker`, `cli`) PHP 8.3 + Apache image pinned to a base digest, with `mod_rewrite`/`mod_headers`, `.htaccess` `AllowOverride All`, PDO SQLite/PostgreSQL, `TINY_TICKETS_DATA_DIR=/var/lib/tiny-tickets`, `/var/lib/tiny-tickets` volume, `/api/health` healthcheck and non-root `www-data` worker/cli targets. `.dockerignore` excludes runtime data, `.env*`, docs/tests and git metadata. Core still runs without Docker.
- **Reference Compose:** `deploy/compose/skywriter/compose.yaml` defines profiles `core` (web/worker; local/mock needs no external infra or secrets), `skywriter` (control api/worker, usage worker, console gateway, dev site cell), `host` (site-cell + host-agent with explicit `/dev/kvm`, libvirt/Ceph/OVS mounts, host network/PID, no privileged mode and dropped capabilities), `bootstrap` (isolated provisioning network/ports/capabilities), `secrets` (dev OpenBao/Vault), `data` (PostgreSQL + optional NATS), `observability` (Prometheus/Grafana/Loki/OTel), `identity` (optional Keycloak), `mail` (optional mail agent using core HTTP only) and `cli`. `.env.example` is non-secret only; main Compose declares external secrets only (no literal secret values or core data mounts on external services); `compose.mtls.example.yaml` shows mounted client cert/key/CA files under gitignored `.secrets/`.
- **OCI image contract:** external images (`skywriter-control` api/worker/usage worker, `skywriter-site-cell`, `skywriter-host-agent`, `skywriter-bootstrap`, `skywriter-console-gateway`) live in the separate Skywriter repository/registry; core references coordinates only. The contract requires pinned base digests, OCI labels/source/version/revision/licenses, multi-arch builds, SBOM/provenance generation and vulnerability scan in external CI, non-root/read-only root where possible, no secrets in layers, graceful shutdown, `/healthz`/`/readyz`/`/metrics`, outbound-only site cells, explicit host-agent mount/capability threat model and short-lived console token gateway.
- **Outbound HTTP configuration:** `HttpSkywriterProvider` keeps shared HTTPS/SSRF/host-allowlist/TLS verification/timeout/response-limit/retry/idempotency/correlation hardening and now supports mounted mTLS client cert/key + custom CA paths (`skywriter_settings.mtlsCertPath`, `mtlsKeyPath`, `caCertPath`, absolute path validation, cert/key pair validation, no key contents) forwarded through `ProviderHttpPolicy`/`StreamHttpTransport`; an optional bearer token supplier remains available for the provider-credential seam (#97 wiring). Settings UI/forms/i18n expose the mTLS path fields.
- **Provider callbacks:** `POST /api/skywriter/provider/{observed,operations,usage,heartbeat}` are declared actorless provider operations (`provider.observed`, `provider.operations`, `provider.usage`, `provider.heartbeat` scopes; manifest self grant + exposed scopes; actorless path allowlist derived from provider operation descriptors, not hard-coded paths). `ProviderOperationController`/`AppGrantService` enforce actorless token audience, current tenant grants, token scope subset, plugin enablement and audit; `SkywriterService::ingestProviderCallback` enforces `X-Idempotency-Key` (200 idempotent replay, 409 conflict on different payload), bounded payload sizes, sanitized secret-free receipts/observations/results, stale observed-generation rejection, operation transition validation and audit/domain-event projections (`provider.usage_received`, `provider.heartbeat`; observation/operation events). Callback receipts live in tenant `skywriter_callback_receipts.json` (bounded, operational, not exported).
- **Checks:** `bin/skywriter-compose-check` validates the Dockerfile/Compose/mTLS/secret/posture contract statically and runs `docker compose config` for all profiles + the local/mock `core` profile when Docker Compose is available (skips cleanly otherwise; `--require-docker` for CI). PHP tests cover callback auth/scope/audience/revocation, idempotency/conflict, payload size/malformed JSON, mTLS settings/providers, secret sanitization, callback audit events and deployment contract files; DOM settings test covers the mTLS fields. `npm run test:all` remains Docker-free for ordinary suites.

### #93 fleet sites, KVM hosts, ILA pointer and observed inventory — implemented

- **Platform fleet records:** `SkywriterClusterDTO`, `SkywriterKvmHostDTO`, `SkywriterHostImageDTO` and `SkywriterHostConfigDTO` live with sites in the platform control document `skywriter_fleet.json` (`JsonSkywriterRepository`) and are never stored in tenant volumes or exported/cloned/deleted with tenants. Tenant host/cluster projections are read-only redacted views (non-platform actors lose `ilaRef`, raw `observed` facts, audit actor fields and transition authority).
- **Lifecycle and desired/observed split:** host states `discovered → quarantined → enrolled → available → assigned → ready → maintenance → retired` are validated against `config/itsm/skywriter.json` `hostTransitions`; unknown hardware defaults to `quarantined`. Observed provider fields (`observedState`, `providerStatus`, `observedGeneration`, `lastObservedAt`, `lastError`, bounded `observed` facts) are stored separately from desired fields and callbacks never overwrite desired state/generation. Policy-gated actions `POST /api/skywriter/hosts/{id}/{transition,enroll,reimage,retire}` enforce allowed transitions and configurable `hostGates` approval-reference hooks (`409 approval_required`), record desired-generation/audit events (`host.transitioned`) and typed provider operations (`host.discover`, `host.enroll`, `host.provision`, `host.sync`, `host.reimage`, `host.retire`); the deterministic local mock converges observed state and supports drift/failure paths. Unknown site/cluster/host/image references are rejected (`422 validation_failed`); deleting referenced sites/clusters/images is blocked (`409 skywriter_site_in_use`/`skywriter_cluster_in_use`/`skywriter_host_image_in_use`), deleting hosts clears host-config references.
- **ILA pointer property:** every KVM host accepts nullable `ilaRef: {id, url?, label?, lastResolvedAt?}`. Validation requires safe ID `[A-Za-z0-9._:/-]` 1–160 chars, optional HTTP(S) URL ≤500 chars without userinfo/query/fragment, label ≤160 chars, ISO resolution timestamp and no extra keys/credentials; `ilaRef: null` clears it and saving never depends on ILA availability. Host lists support `search` (name/hostname/description/site/cluster/ILA fields), `siteId`, `clusterId`, `state`, `observedState` and `ila=linked|unlinked`; host API/detail returns the pointer, tenant projections redact it; the UI renders an **ILA pointer** external link (`target="_blank" rel="noopener noreferrer"`) with graceful no-pointer/hidden states. Platform hosts are excluded from tenant export/import/clone; tenant projections follow field redaction allowlists.
- **Host images and configurations:** `HostImage` (format, version, non-secret source URL, checksum, size, active flag) and `HostConfig` (site/cluster/host inheritance, image, boot mode, CPU/memory, NUMA, network/storage profiles) have validated platform CRUD APIs, list filters, audit/events (`host_image.*`, `host_config.*`) and reference consistency checks.
- **API/UI/tests:** routes `/api/skywriter/{clusters,hosts,host-images,host-configs}` plus host lifecycle actions; forms `skywriter_cluster.json`, `skywriter_host.json`, `skywriter_host_image.json`, `skywriter_host_config.json`; hosts page with filters, external ILA links, add/edit modals, fleet cards and host detail with desired/observed cards, ILA pointer card, transition actions and operations; en/de/ru i18n covers all host/action/error keys; OpenAPI/policy catalog/product model updated. PHP/DOM tests cover CRUD/request validation, ILA edge cases/search/filter/redaction, lifecycle/approval gates, provider mock convergence and host callback idempotency/stale-generation/sanitization, read-only and export/deletion boundaries.

### Remaining stage 1 slices

#94 storage/network/IPAM/quota; #95 VM shell/console gateway; #96 approvals/operation leases/epochs/callbacks/events/audit/tenant lifecycle; #97 secrets contract/credential hardening; #98 usage metering and later billing contracts; #99 integrated mock-provider verification, demo fixtures and docs/OpenAPI/i18n closure.


## 1. Boundaries and non-negotiables

- **Core stays small and dependency-free.** Tiny Tickets provides the manifest app, authoring/control UI and API, platform/tenant storage, roles/policies, shared approvals/tasks, domain events, notifications, Governance audit/ledger projections and provider contracts. It never imports libvirt, Ceph, OVN/OVS, PXE, Redfish, Vault/OpenBao, PostgreSQL, NATS, Temporal, Prometheus or identity-server libraries, and never runs a long-running reconciler or site relay.
- **External execution is a provider deployment.** `skywriter-control`, `skywriter-site-cell`, `skywriter-host-agent`, `skywriter-bootstrap` and `skywriter-console-gateway` are separately deployed OCI services/agents. They own durable plans, retries, timers, compensations, site snapshots, fencing/epochs, reconcilers and host/VM data-plane calls.
- **One identity and tenancy model.** Skywriter uses Tiny Tickets tenants, users, roles/assignments, teams, service accounts and approvals. External services do not create a second user directory, tenant store or session system. Core is the source of tenant/project scope and approval decisions; external services cache only the minimum operational identifiers needed for reconciliation and display.
- **Core is not in the VM data path.** No guest agents, no interactive host login, no direct database/blob access from external containers to Tiny Tickets storage, and no production autonomous self-healing claims before auth/provider hardening (#13/#69). Unknown hardware is quarantined until policy admission.
- **Current-generation Tiny Tickets data.** Tenant-scoped Skywriter intent, operations, usage and observed projections live in app-owned Tiny Tickets documents with offline `bin/migrate-*` scripts if their persisted shape changes. Raw high-frequency runtime/reconciliation/workflow state belongs to the external control plane, not Tiny Tickets.
- **Stage 1 = foundation + M1 single-site declarative lifecycle.** Stage 2/M2 (live migration, HA/fencing/auto-restart, drain/rebalance, host replacement, rolling upgrades, multi-site federation/autonomous relays, cross-site DR) is explicitly deferred.
- **Secrets never live in Tiny Tickets.** Core stores secret references/metadata only; external secret providers own values.
- **UI naming follows Microsoft style.** Menu items, navigation groups, buttons and field labels use sentence-style capitalization (capitalize the first word and proper nouns only), imperative verbs for actions, no end punctuation and no title case. See §9.

## 2. Stage 1 scope

### In scope

1. **Tiny Tickets `skywriter` app:** manifest/registration, module/controller/routes `/api/skywriter`, roles/permissions/policies, platform and tenant repositories/DTOs, service facade, provider seam (deterministic local mock + hardened HTTP adapter), forms, UI module/pages, en/de/ru i18n, OpenAPI coverage, events/audit/approvals, read-only mode, export/clone/delete policy and demo fixtures.
2. **Declarative inventory:** sites, KVM hosts (with `ilaRef` ILA pointer property), host images/configs, storage clusters/pools, networks/subnets/fabric profiles, VM specs/pools, templates, ISOs, quotas and operations. Desired records plus observed projections; provider is the source of physical truth.
3. **Single-site lifecycle through providers:** PXE/Redfish discovery and policy-gated host enrollment, host provisioning to ready, storage pools/volumes/snapshots/clones, OVN/VLAN/network/IPAM, VM shell create/define/start/stop/delete and console sessions, templates/snapshots/clones, bounded observability/alerts projection.
4. **Operations and governance:** operation records with desired generation, lease/epoch fencing, provider status callbacks, shared approval gates for high-risk actions, event/notification/audit projections, tenant/platform isolation and field privacy.
5. **Deployment packaging:** Docker/OCI image build plan for Tiny Tickets core and external Skywriter services, compose profiles, health checks, secret injection, mTLS/token boundaries and core communication contracts.
6. **Future-ready metering:** append-safe usage records/rollups and interfaces so later per-use billing can be added without changing resource models; billing/charging is disabled by default in stage 1.

### Out of scope for stage 1

- Actual production autonomous self-healing, live migration, HA fencing, rolling upgrades, multi-site federation, cross-site DR/backup/replication and automatic host replacement.
- Guest OS/application management, guest agents, desktop brokering/AD join/profile management, hardware repair/cabling/racking.
- Embedding or bundling Keycloak/AuthentiK, Vault/OpenBao, PostgreSQL, NATS, Temporal, Prometheus/Grafana/Loki or libvirt/Ceph/OVN/PXE/Redfish control code in Tiny Tickets core or its default install.
- Charging/invoicing/payment processing; stage 1 collects usage and prepares contracts only.
- Replacing Tiny Tickets CMDB/assets: Skywriter correlates/provenance-links to CIs; it does not replace the service/asset model.

## 3. Component inventory

### 3.1 Tiny Tickets core components (built-in app)

| Component | Planned paths / names | Responsibility |
| --- | --- | --- |
| App manifest/runtime | `config/plugins.json` (`skywriter`), `src/Apps/SkywriterAppProvider.php` | Manifest entry (`builtIn: true`, `kind: app`, storage namespace `skywriter`, API `/api/skywriter`, frontend `skywriter`, events/provides/requires), provider registration, app documents, app settings, transfer/delete/archive/privacy contributions. |
| Backend module/API | `src/Modules/SkywriterModule.php`, `src/Controllers/SkywriterController.php` | Routes/meta/options and thin HTTP facade for sites, hosts, storage, networks, VMs, operations, approvals, usage, secret refs and provider callbacks. |
| Service facade | `src/Services/SkywriterService.php` | Validation, policy gates, desired-generation writes, operation creation, provider hand-off, observed projection state, approvals/read-only and lifecycle rules. |
| Provider seam | `src/Contracts/SkywriterProviderInterface.php`, `src/Services/LocalSkywriterProvider.php`, `src/Services/HttpSkywriterProvider.php` | Deterministic local/mock provider for tests/demo and hardened remote adapter for the external control plane (allowlist, TLS/mTLS, bounded timeouts/response size, idempotency, no secrets in payload/logs). |
| Persistence | `src/Dto/Skywriter*.php`, `src/Contracts/SkywriterRepositoryInterface.php`, `src/Data/Json/JsonSkywriterRepository.php` | Platform-scoped fleet records and tenant-scoped workload/operation/usage records, current-generation documents, version checks, filtering/pagination hooks; no raw runtime/lease duplication in core. |
| Authorization/policies | `src/Services/SkywriterPolicies.php`, `config/itsm/roles.json`, `config/itsm/permissions.json` | Object operations and role grants; platform/site/tenant scopes; field redaction; separation of read/work/approve/admin; provider-agent permissions. |
| Configuration/forms | `config/itsm/skywriter.json`, `config/forms/skywriter_*.json` | Controlled vocabularies (host states, VM states, operation types, storage/network kinds, metrics/units), data-driven forms for sites/hosts/VMs/storage/network/ILA pointers. |
| Frontend/UI | `public/assets/js/modules/skywriter.js`, `public/assets/js/pages/skywriter*.js`, `public/assets/js/ui/skywriter-widgets.js`, i18n keys | Lazy app shell, sentence-case navigation/pages, provider status/observed projections, approvals/operations, ILA external links, console launch hand-off and clear permission/error states. |
| Integrations | Shared `ApprovalService`, tasks, `DomainEventPipeline`, `NotificationService`, `AppSettingsDefinition` (`skywriter_settings`), `PlatformControlClientInterface`/platform store | Reuse identity/tenancy/approvals/audit/events/notifications/settings; no duplicate framework mechanics. |

### 3.2 External Skywriter deployable components (OCI images)

These are separate deployable implementation units. Language/runtime choice belongs to the external Skywriter repository; Tiny Tickets depends only on the HTTP/provider contract and OCI deployment contract.

| Service / image | Responsibility | Inputs/owned state | Interfaces |
| --- | --- | --- | --- |
| `skywriter-control` (API) | External control-plane API, desired-state compiler, fleet/site registry, operation queue/leases/epoch allocation, provider gateway, usage ingestion/rollup, core audit/observed sync, console session broker. | Durable control DB (PostgreSQL recommended), site registry, operation/plan/lease state, idempotency keys, outbound relay queue. | Core → control HTTPS API (mTLS and/or scoped provider token); control → core `/api/skywriter/provider/*` callbacks; site cells → control outbound HTTPS/mTLS. |
| `skywriter-control-worker` (same image, worker command) | Background reconciliation scheduler, retries/timeouts/compensations, usage aggregation, stale-site detection, core sync/outbox replay. | Same control DB; bounded worker leases; no core DB access. | Internal DB/queue; control API; core ingestion endpoints. |
| `skywriter-site-cell` | One per site; stores last signed desired snapshot and local operation/audit buffer; autonomous local reconciliation during WAN loss; enforces local leases/epochs; reports observations/events/usage. | Local durable volume (`/var/lib/skywriter/site`), signed snapshot, local event/lease buffer; no public inbound exposure. | Outbound HTTPS/mTLS to control; local mTLS/unix socket to host agents/bootstrap; no direct core DB. |
| `skywriter-host-agent` | One per KVM host; libvirt/QEMU lifecycle, OVS/OVN host wiring, Ceph/RBD client attachment, snapshot/clone primitives, host metrics; no guest agent. | Host filesystem/socket mounts (`/run/libvirt`, `/var/lib/libvirt`, `/etc/ceph`, `/run/ovs`), `/dev/kvm`; local state; secrets resolved from mounted secret provider agent, never core. | Local mTLS/unix socket to site cell; libvirt/Ceph/OVN host sockets; host network/pid/devices in container deployment. |
| `skywriter-bootstrap` | PXE/Redfish onboarding worker for unknown hardware; DHCP/TFTP/HTTP boot or adopted Tinkerbell/MAAS integration; Redfish BMC power/boot/ISO; quarantine until policy admission; enrolls host agents/site cells. | Provisioning network config, boot artifacts, BMC secret refs, enrollment tokens; no core secrets. | Isolated provisioning VLAN/ports; control/site-cell API; Redfish HTTPS to BMC; adopted PXE/MAAS service. |
| `skywriter-console-gateway` | SPICE/noVNC WebSocket proxy and one-time console session token validation; records session start/end audit metadata; never stores guest credentials. | Short-lived session signing keys/secret refs; no persistent VM data. | Browser/UI → gateway via core/control session hand-off; gateway → site cell/host-agent; control/core auth check. |
| `skywriter-usage-worker` (same control image worker target or separate image) | Ingests provider/site usage reports, deduplicates by idempotency key, rolls up per tenant/resource/period, sends bounded summaries to core. | Usage ledger/rollups in control DB; no charge/rate card application in stage 1. | Control DB; core `/api/skywriter/provider/usage`; provider metrics feeds. |
| **Later-stage (not built in stage 1)** `skywriter-billing-worker` | Applies rate cards/adjustments, closes billing periods, emits statements/invoice drafts/exports to external ERP/finance. | Billing accounts/rate cards/invoice exports; no payment credentials in core. | Usage rollups; core data-admin/billing APIs; external accounting adapter. |

### 3.3 Adopted deployment dependencies (optional profiles, never core dependencies)

- **PostgreSQL** — external control-plane durable state/workflow/usage ledger (separate database from Tiny Tickets tenant databases).
- **OpenBao/Vault** — external secret provider and optional PKI for mTLS/short-lived credentials (stage 1 production prerequisite; dev uses Docker secrets or dev OpenBao).
- **NATS JetStream** — optional internal event/command bus for control/site cells at scale; stage 1 can start with control DB work queues and add NATS behind the same contract.
- **Temporal/equivalent** — optional durable workflow engine for M2/complex multi-step upgrades; stage 1 control worker owns bounded plans/retries.
- **libvirt/QEMU + KVM, Ceph/RBD (+ optional RGW), OVN/OVS** — data-plane hosts/services managed by host agents and site cells.
- **Tinkerbell/MAAS or equivalent** — optional adopted PXE/Redfish boot orchestration for `skywriter-bootstrap`.
- **Kea/PowerDNS** — optional IPAM/DNS adapter; stage 1 IPAM remains declarative intent with provider hook.
- **Prometheus/Grafana/Loki/OpenTelemetry Collector** — optional observability profile; Tiny Tickets projects bounded health/alerts, not raw metrics storage.
- **Keycloak/AuthentiK** — optional external identity provider for future federation/OIDC; stage 1 uses Tiny Tickets local/LDAP/OIDC auth and service tokens, never a second user store.

### 3.4 Stage 1 domain resources

Platform-scoped fleet records (platform store/control-plane, not tenant exportable): `Site`, `Cluster`, `Host`/`KvmHost`, `HostImage`, `HostConfig`, `StorageCluster`, `StoragePool`, `Network`, `Subnet`, `FabricProfile`, `BootstrapProfile`.

Tenant-scoped workload records (tenant volume/app documents, project/team scopes where applicable): `VmSpec`, `VmPool`, `VirtualMachine`, `Volume`, `Snapshot`, `Template`, `Iso`, `Quota`, `Operation`, `Lease`, `ConsoleSession`, `UsageRecord`/`UsageRollup` (bounded summaries), `SecretRef`, `AuditProjection`/events.

Host lifecycle states: `discovered → quarantined → enrolled → available → assigned → ready → maintenance → retired`. VM shell states: `pending → defined → running → stopped → error → deleting → deleted` (plus operation/lease status separate from observed VM state). Observed provider fields are distinct from desired fields (`desiredGeneration`/`observedGeneration`, `providerStatus`, `lastObservedAt`, `lastError`); conflicts show both, never overwrite desired silently.

### 3.5 ILA pointer on KVM hosts

Every KVM host record has a nullable pointer property to the external **ILA** record: `ilaRef`.

```json
{
  "ilaRef": {
    "id": "ila-host-123",
    "url": "https://ila.example/hosts/ila-host-123",
    "label": "Frankfurt KVM 01",
    "lastResolvedAt": "2026-12-25T10:00:00.000Z"
  }
}
```

- **Pointer only:** `id` is the external ILA key, `url` is an optional http(s) deep link, `label` is a display cache; no ILA inventory fields are duplicated as authoritative Skywriter data and no credentials are allowed in the URL.
- **Validation:** `id` required when `ilaRef` is set (1–160 chars, safe `[A-Za-z0-9._:/-]`); `url` optional http(s), max 500 chars, no userinfo/query secrets; tenant/platform field policy controls visibility; admins/operators set it via the host form/API and it is searchable/filterable in host lists; UI renders an **ILA pointer** link (opens externally in a new tab) and never blocks saving on ILA availability.
- **Lifecycle:** platform-host records are not tenant-exported; if a tenant-visible projection includes the pointer, apply field redaction/allowlist rules; clone/import keeps the pointer only where the target tenant has a matching/explicitly retained reference (or clears it with a warning). Optional later ILA lookup adapter can refresh `label`/`lastResolvedAt` asynchronously through a provider, never in the request path.

## 4. Docker/OCI image build and deployment plan

### 4.1 Image set and build contracts

| Image | Build target / planned Dockerfile | Notes |
| --- | --- | --- |
| `tiny-tickets-core` | `docker/core/Dockerfile` (implemented; multi-target `web`, `worker`, `cli`) | PHP 8.3 + Apache (mod_rewrite/headers, matching existing `.htaccess`) or nginx+FPM build target; extensions `json`, `session`, `openssl`, `mbstring`, optional `pdo_sqlite`/`pdo_pgsql`; no Composer; data volume `/var/lib/tiny-tickets`; env `TINY_TICKETS_DATA_DIR=/var/lib/tiny-tickets`; **web** command serves `public/`, **worker** command runs `php bin/job-worker --once`/loop wrapper, **cli** runs `bin/install`/migrations; healthcheck `GET /api/health`; non-root runtime where possible, writable volumes only. |
| `skywriter-control` | `skywriter/docker/control/Dockerfile` (external repo; targets `api`, `worker`) | Minimal non-root runtime, read-only root filesystem, config from env/mounted files, secrets via files/OpenBao agent; HTTP 8443 mTLS API, `/healthz`, `/readyz`, `/metrics`; DB migrations run as explicit job/CLI command. |
| `skywriter-site-cell` | `skywriter/docker/site-cell/Dockerfile` | Non-root except local socket/volume permissions; local persistent volume `/var/lib/skywriter/site`; outbound-only 443 to control; `/healthz`; per-site config from env + mounted join/mTLS refs. |
| `skywriter-host-agent` | `skywriter/docker/host-agent/Dockerfile` | Runs on each KVM host with host PID/network namespace and explicit device/socket/file mounts (`/dev/kvm`, `/run/libvirt`, `/var/lib/libvirt`, `/etc/ceph`, `/run/ovs`); read-only root, no package installs at runtime; signed/pinned image; healthcheck local socket/HTTP; optional systemd unit alternative documented. |
| `skywriter-bootstrap` | `skywriter/docker/bootstrap/Dockerfile` | Provisioning-network profile: host network and required DHCP/TFTP/HTTP boot ports/caps; isolated VLAN only; BMC/Redfish egress allowlisted; no core network access beyond control API. |
| `skywriter-console-gateway` | `skywriter/docker/console-gateway/Dockerfile` | Stateless non-root, read-only root; pinned noVNC/SPICE assets; mTLS/secret refs; websocket proxy; health endpoint; no guest credential storage. |

All Skywriter images: pinned base image digests, OCI labels (`org.opencontainers.image.source`, version, revision, licenses), multi-architecture builds (`linux/amd64`, `linux/arm64` where service supports it), SBOM/provenance generation and vulnerability scan in CI, no build secrets baked into layers, no shell/debug tooling in runtime images, graceful shutdown and health/readiness endpoints. Images are versioned independently from Tiny Tickets core; the core app declares a compatible provider API (`v1`) and minimum control-plane capability version.

**Implemented external image contract (#92):**

- **Ownership/registry boundary:** external services are built, scanned and published from the separate Skywriter implementation repository. Tiny Tickets references them through `SKYWRITER_REGISTRY`, `SKYWRITER_IMAGE_TAG` and `SKYWRITER_USAGE_WORKER_IMAGE` in `deploy/compose/skywriter/.env.example`; no external service code, runtime libraries or credentials are added to core. `skywriter-control` exposes `api`, `worker` and `usage-worker` commands in one image (or a separately pinned usage image); site-cell, host-agent, bootstrap and console-gateway are separate images.
- **Build hygiene:** pin base image digests (never `:latest`); OCI labels for source/version/revision/licenses; multi-arch manifests (`linux/amd64`, `linux/arm64` where supported); generate SBOM and provenance attestations and run vulnerability scanning in external CI; no build secrets in layers; no package manager or debug shell tooling in final runtime layers.
- **Runtime posture:** run non-root (`65532`/service UID) with read-only root filesystem and tmpfs for temporary files where possible; mount only explicit config/secrets/state volumes; control-plane API listens on internal HTTPS 8443 with mTLS; site-cell is outbound-only to control (no inbound public route) with local `/var/lib/skywriter/site` volume; host-agent runs only on KVM hosts with explicit `/dev/kvm`, `/run/libvirt`, `/var/lib/libvirt`, `/etc/ceph` (read-only), `/run/ovs` mounts, host network/PID, `cap_drop: [ALL]` plus minimal capabilities, never `privileged: true` and never access to core data; bootstrap runs on an isolated provisioning network/VLAN with DHCP/TFTP/HTTP boot ports bound to an explicit address and minimal network caps; console-gateway is stateless non-root/read-only, uses a short-lived signing key secret file and one-time session token validation, never stores guest credentials.
- **Lifecycle/observability:** every service exposes `/healthz` (liveness), `/readyz` (readiness) and bounded `/metrics` (or equivalent protected metrics endpoint) as applicable, handles SIGTERM with graceful shutdown (`stop_grace_period`), and runs DB migrations as an explicit one-shot CLI/job rather than on container start. Image-level `HEALTHCHECK` is owned by each external image; core image defines its own `/api/health` healthcheck.
- **Secrets:** external images consume secret files/mounted secrets (OpenBao/Vault agent, Docker/Kubernetes secrets); no secret values are baked into images, passed in plain env where a `_FILE`/mounted-file path is supported, or exposed by core APIs/settings. Core's `skywriter_settings` stores only non-secret endpoint/policy/mounted path locators (`mtlsCertPath`, `mtlsKeyPath`, `caCertPath`) and never certificate/key contents.

### 4.2 Compose profiles and local/production deployment

Implemented reference layout (#92):

- Tiny Tickets repo: `docker/core/Dockerfile` (core image targets `web`/`worker`/`cli`), `.dockerignore`, `deploy/compose/skywriter/compose.yaml`, `.env.example`, `compose.mtls.example.yaml`, `observability/` reference configs, `deploy/compose/skywriter/README.md` and `bin/skywriter-compose-check`; core remains runnable without Docker or Skywriter.
- External Skywriter repo: build paths `docker/control`, `docker/site-cell`, `docker/host-agent`, `docker/bootstrap`, `docker/console-gateway` (plus usage-worker target/command), build matrix and CI publishing to the operator's registry (placeholder `SKYWRITER_REGISTRY`).
- `compose.yaml` profiles:
  - `core`: `tiny-tickets-core` web + `tiny-tickets-worker` (same image different command) + optional existing `mail-agent` sidecar; named data volume; publish only core HTTP behind TLS reverse proxy.
  - `skywriter`: `skywriter-control` api + worker, `skywriter-usage-worker`, `skywriter-console-gateway`, one `skywriter-dev-site-cell` for local validation; internal mTLS network; only needed internal ports exposed.
  - `host`: `skywriter-site-cell` + `skywriter-host-agent` on a KVM host (host mounts/network); not co-located with core by default.
  - `bootstrap`: `skywriter-bootstrap` on provisioning network; isolated.
  - `secrets`: OpenBao/Vault (dev/dev mode for demo only, production external managed vault).
  - `data`: PostgreSQL for external control plane; optional NATS JetStream.
  - `observability`: Prometheus, Grafana, Loki, OpenTelemetry Collector.
  - `identity`: optional Keycloak/AuthentiK for future federation tests (not required stage 1).
- `.env.example` documents non-secret variables only; the main compose file declares external secret names only (no literal secret values, no core data mounts on external services); dev secrets use Docker/Kubernetes secrets or a gitignored `./.secrets/` mount with documented permissions. `compose.mtls.example.yaml` shows mounted core client cert/key/CA files for outbound mTLS.
- Tiny Tickets local/mock mode needs no external containers: `skywriter_settings.providerMode=local` uses `LocalSkywriterProvider` for tests/demo; `providerMode=http` points at `skywriter-control` with hardened remote settings. The `core` Compose profile starts web+worker with no external profiles or secrets and is validated independently.
- Build commands: from the repo root, `docker buildx build --target web|worker|cli ...`; multi-arch/SBOM/provenance example and external registry boundary are in `deploy/compose/skywriter/README.md`. `bin/skywriter-compose-check` runs static contract checks always and `docker compose ... config --quiet` for all profiles plus the core-only profile when Docker Compose is available (skips cleanly when Docker is absent; `--require-docker` for CI container jobs).

### 4.3 Communication with Tiny Tickets core

**Rule:** external services communicate with Tiny Tickets over its HTTP API only, using scoped service credentials/mTLS. They never read or write Tiny Tickets data directories, JSON tenant files, SQL tenant databases or `secrets.json`.

| Flow | Direction | Auth / transport | Payloads |
| --- | --- | --- | --- |
| Core UI/API operation (create/change/delete desired resource, start/stop VM, request console) | Tiny Tickets `SkywriterService` → `skywriter-control` | Outbound HTTPS from core via `HttpSkywriterProvider`; allowlisted base URL, TLS verify, mTLS client cert or actorless provider token (#69); bounded timeout/retry; idempotency key; no secrets. | Desired record + generation, tenant/project/site IDs, operation ID/type, approval reference, requested lease/epoch, safe metadata. |
| Control → core callback (operation status, observed state, events, usage rollups, heartbeat/site health) | `skywriter-control` → Tiny Tickets `/api/skywriter/provider/*` | Actorless/provider service principal token scoped to `app:skywriter:provider.ingest` / `provider.usage` / `provider.observed`; mTLS at ingress where enabled; idempotency/dedupe keys; audit actor is the provider service account. | Operation status transitions, observations, audit events, usage records/rollups, health/metrics summaries; never secrets or raw host logs. |
| Site cell ↔ control | Outbound `skywriter-site-cell` → `skywriter-control` (HTTPS long-poll/lease queue/stream, mTLS) | Site enrollment certificate/token issued by control; site identity pinned; no inbound browser/public route to site cells. | Desired signed snapshot fetch, lease/heartbeat, operation result, local event/usage buffer, drift/fencing report. |
| Host agent/local bootstrap ↔ site cell | `skywriter-host-agent`/`bootstrap` → local `skywriter-site-cell` over unix socket or mTLS | Local pinned certificates/mTLS; separate host identity; no core token on host agents. | Desired host/VM actions, observed libvirt/Ceph/OVN facts, local metrics, enrollment/join flow. |
| Console browser session | Core UI → core/control session broker → `skywriter-console-gateway` | Core/control authorization; one-time short-lived console token; mTLS gateway → site cell/host agent; origin/CSP/websocket origin checks. | Session start/stop, VM id/site/tenant, short-lived token ref; audit metadata. |
| Approvals/notifications | Tiny Tickets core owns `ApprovalService`, tasks and notifications; control references approval IDs/statuses | Internal core auth/rbac; external services do not send SMTP or duplicate approval logic. | Approval request/decision IDs; event/notification projections remain in core. |
| Secret resolution | External containers → OpenBao/Vault or mounted Docker/Kubernetes secrets | AppRole/Kubernetes auth/short-lived tokens/mTLS; never through Tiny Tickets API. | Secret values remain external; core stores only `secretRef` identifiers/status. |

**Control-plane source of truth:** Tiny Tickets owns desired intent, policy/approval decisions and audit projections; `skywriter-control` owns operational plans/queues/leases/observed snapshots and reports back. Desired and observed are separate fields so a site cell can keep operating autonomously from the last signed desired snapshot during WAN loss.

**Implemented provider callback contract (#92):**

| Endpoint | Scope / actorless operation | Payload / behavior |
| --- | --- | --- |
| `POST /api/skywriter/provider/observed` | `provider.observed` | Observed projection (`resourceType`, `resourceId`, optional `siteId`/`operationId`, `desiredGeneration`, `observedGeneration`, `state`, `providerStatus`, safe `observed`, optional `lastError`/`observedAt`); updates tenant observation + site observed projection, publishes `observation.recorded`; rejects stale observed generations (`409 stale_generation`). |
| `POST /api/skywriter/provider/operations` | `provider.operations` | Operation status transition/result (`operationId`, `status`, optional `providerStatus`, `observedGeneration`, safe `result`, `error`); validates transitions, updates operation, publishes succeeded/failed/cancelled event/audit. |
| `POST /api/skywriter/provider/usage` | `provider.usage` | Bounded usage records/summaries (`records` ≤ 200, optional `periodStart`/`periodEnd`); stage 1 stores a secret-free idempotency receipt and publishes `provider.usage_received`; metering/rollups are #98. |
| `POST /api/skywriter/provider/heartbeat` | `provider.heartbeat` | Bounded heartbeat (`siteId?`, `status?`, `observedAt?`, safe `details`); stores receipt and publishes `provider.heartbeat`. |

- **Authentication/authorization:** `POST /api/skywriter/provider/*` requires a short-lived `ttapp_...` **actorless** token issued from a tenant `app_credentials.json` credential for app `skywriter`/provider `skywriter`, with the endpoint scope in the token and current effective self-grant. `ProviderOperationController` + `AppGrantService` enforce token audience, actorless operation declaration, current grants/scopes, plugin enablement, audience and audit (`app_call`); revocation invalidates outstanding tokens immediately. The actorless path allowlist is derived from declared actorless provider operation descriptors (`ProviderOperationRegistry::allowsActorlessPath`) rather than a hard-coded path list.
- **Idempotency/limits/sanitization:** every callback requires `X-Idempotency-Key` (missing/invalid → `422 validation_failed`); same key + same sanitized payload returns `200` with `idempotentReplay: true` and the original receipt; same key + different payload returns `409 idempotency_conflict`; payloads over `skywriter.callbacks.maxPayloadBytes` (default 64 KiB) return `413 payload_too_large`; malformed JSON returns `400 invalid_json`. Callback data is recursively sanitized (secret/internal keys removed, strings bounded) before hashing/storing; receipts live in tenant `skywriter_callback_receipts.json` bounded by `maxReceipts` (default 500), are never exported and are purged with the tenant. No raw host logs, status payloads with secrets or approval/identity/SMTP duplication cross the boundary.
- **Outbound configuration:** core uses `HttpSkywriterProvider` with `skywriter_settings` (`providerMode=http`, HTTPS base URL, allowed hosts, `verifyTls`, timeout/response/retry bounds, optional mounted `mtlsCertPath`/`mtlsKeyPath`/`caCertPath`) and optional token-supplier seam for the external provider credential; callback mTLS at core ingress (where enabled) is terminated by the deployment reverse proxy/ingress in front of core, with callback token checks still required defense in depth. External services never read/write core JSON/SQL directories, `secrets.json` or blobs.

## 5. Provider contract (stage 1 seam)

`SkywriterProviderInterface` (local mock and HTTP adapter implement the same contract; exact DTO shapes finalized in #91):

- Implemented signatures: `capabilities(): array`, `health(): array`, `syncDesired(array $snapshot): array`, `getObserved(array $scope): array`, `createOperation(array $request): array`, `getOperation(string $operationId): array`, `cancelOperation(string $operationId): array`.
- HTTP adapter paths (control plane contract v1): `GET /api/v1/healthz`, `GET /api/v1/capabilities`, `POST /api/v1/desired`, `GET /api/v1/observed`, `POST /api/v1/operations`, `GET /api/v1/operations/{id}`, `POST /api/v1/operations/{id}/cancel`; requests carry `X-Correlation-Id` and `X-Idempotency-Key` headers from the operation metadata.
- Local mock `createOperation` resolves `site.provision`/`site.update`/`site.sync`/`operation.sync` to observed `ready`, `site.delete` to `retired`, host `host.discover` to `quarantined`, `host.enroll` to `enrolled`, `host.provision`/`host.reimage` to `ready`, `host.sync` to the requested lifecycle state, `host.retire` to `retired`, and `input.simulate=fail` to a failed operation/observation; host observed facts include bounded libvirt/cpu/memory/NUMA/interface/storage mock metadata; all calls stay in-process with no files/network.

- `capabilities()` / `health()` — provider/site compatibility and version handshake.
- `syncDesired(tenantId, Snapshot)` / `getObserved(scope, filters)` — desired generation hand-off and bounded observed projections (implemented as `syncDesired(array $snapshot)` / `getObserved(array $scope)`).
- `createOperation(OperationRequest)` / `getOperation(operationId)` / `cancelOperation(operationId)` — idempotent requested actions with desired generation, approval reference and correlation. Lease/epoch fencing and provider callbacks are delivered in #96.
- Host/storage/network/VM lifecycle methods through a typed operation catalog (provision host, reimage, create/delete volume/snapshot, create network/subnet, create/start/stop/delete VM, console session request, template/snapshot clone) rather than unbounded shell/SSH commands.
- `ingestProviderCallback`/webhook-style idempotent processing in `SkywriterService` for observations/operation results/usage/heartbeat is implemented in #92 (scoped actorless callbacks, idempotency receipts, stale-generation/transition checks, secret sanitization, audit events). Lease/epoch fencing and deeper callback workflows remain #96; usage metering remains #98.
- `usage(scope, period)` and `secretRef` resolution metadata (no secret values returned to core; planned #97/#98; #91 catalogs metric/unit metadata in `config/itsm/skywriter.json` and #92 adds the bounded usage callback receipt contract without charging).
- Local adapter exercises deterministic in-memory/temp storage in PHP tests/demo with no external binaries; remote adapter uses existing `RemoteProviderClient`/`ProviderHttpPolicy` hardening (allowlist, SSRF/TLS, bounded size/timeouts, retries with idempotency, audit/correlation IDs).

## 6. Usage metering and later per-use billing

**Stage 1 collects usage but does not charge.** `billingMode`/billing settings default to disabled; stage 1 exposes read-only usage summaries and stores bounded usage rollups; rate cards, invoices and payment/ERP adapters are later stages.

### Metered resource dimensions (planned)

| Resource / metric key | Unit | Measurement source | Notes |
| --- | --- | --- | --- |
| `compute.vcpu` | `vcpu_hour` | Host agent/site cell samples running VM vCPU allocation × running time | Aggregate by tenant/project/VM; sample interval configurable (default 1h, minimum 5m). |
| `compute.memory` | `gib_hour` | Running VM configured memory × running time | GiB = 2^30 bytes; use configured allocation, not guest balloon stats. |
| `storage.block` | `gib_month` | Ceph/RBD allocated/used capacity over the period | Average sampled GiB integrated over billing period (or documented policy); snapshots separate. |
| `storage.object` | `gib_month` | RGW/object bucket sampled bytes | Optional when RGW is deployed. |
| `storage.snapshot` | `gib_month` | Snapshot logical/allocated GiB over period | Reflect deleted snapshots for the period they existed. |
| `storage.template_iso` | `gib_month` | Stored templates/ISOs per tenant/shared scope | Shared templates may be platform-funded; scope metadata explicit. |
| `network.egress` / `network.ingress` | `gib` | Provider/site-cell counters | Optional; OVN counters per VM/network; never bill internal control traffic. |
| `network.ip` | `ip_hour` | Static/floating IPAM allocations | Optional public/floating addresses only. |
| `console.session` | `minute` | Console gateway session start/end events | Optional; audit session IDs, no session content. |
| `operations.manual` | `operation` | Provider operation records | Operational metric only by default; optionally billable later. |

### Stage 1 contracts (issue #98)

- `UsageRecord`: `id`, `tenantId`, optional `projectId`, `resourceType`, `resourceId`, `metric`, `quantity`, `unit`, `periodStart`, `periodEnd`, `source` (`provider`/`site`/`manual`), `idempotencyKey`, `billableCandidate` (bool), safe `metadata`, `ingestedAt`; immutable, validated units/metrics, deduplicated by `idempotencyKey`, field-redacted.
- `UsageRollup`/usage summary query: bounded grouped totals per tenant/project/site/resource/metric/period; no raw high-frequency series in core. Raw ledger remains in `skywriter-control`; core stores approved bounded rollups for UI/reports/export and future billing.
- `Quota`/limit intent separate from billing: vCPU/RAM/storage/VM/IP/quota requests evaluated by policy/provider; usage projections show current vs limit; enforcement may be admission-time or provider-side.
- Event/audit: `usage.recorded`, `usage.rolled_up`, `quota.threshold_reached` safe events; no secrets; tenant export includes tenant-scoped usage summaries per policy, excludes platform/operational-only counters as documented.

### Later-stage billing plan (not stage 1 implementation)

1. **Rate cards and pricing:** data-managed `RateCard` records (scope tenant/project/site/resource class/metric, unit price in token or currency, currency, cadence, tiers/included quantities, effective dates, priority, approval state); reuse existing service-catalogue pricing conventions `{unit: token|currency, amount, cadence, perSeat, currency}` and extend with `metric`/`resourceClass`; seed/demo only; maker-checker/audit; no hard-coded prices.
2. **Statements/invoice drafts:** `BillingAccount`/cost center optional, period close idempotent, usage rollup × rate card with credits/adjustments/tax notes; export to external ERP/finance adapter; no payment credential storage/PCI in core or Skywriter.
3. **Service-catalog/Work Plaza integration:** later link VM/storage/network request offerings to Skywriter provisioning/usage and subscription product inventory; preserve existing `Work Plaza`/service-catalogue snapshots and avoid duplicate billing logic.
4. **Showback/chargeback reports:** usage/usage-cost reports by tenant/project/team/service/CI, export CSV/PDF, governance/audit retention; billing disabled by default until explicitly enabled by tenant/platform policy and legal/finance review.

## 7. Secrets storage plan

- **No secret values in Tiny Tickets core:** never in tenant/platform documents, API responses, audit summaries, exports/clones/backups, logs, frontend state or attachments. Core stores only secret references and non-secret metadata.
- **`SecretRef` shape (planned):** `id`, `provider` (`openbao`/`vault`/`docker_secret`/`kubernetes_secret`/`dev_file`), `path`/`key` (non-secret locator), optional `version`, `purpose` (`bmc`/`site_join`/`mtls_client`/`object_store`/`console_signing`/`provider_api`...), `scope` (platform/site/host/tenant), `rotationPolicyDays`, `expiresAt`, `lastResolvedAt`, `lastRotatedAt`, `metadata` (non-secret labels only). Resolution happens in external Skywriter/secret-provider agents; core never sees values.
- **External provider seam:** `SkywriterSecretStoreInterface`/provider adapter in external services (OpenBao/Vault preferred production; Kubernetes secrets/CSI or Docker secrets for container deployments; `dev_file`/env only for local dev). Core can expose secret-ref CRUD/status metadata through `SkywriterService` for admins, requiring `app:skywriter:secret.manage`/platform-admin authority and audited; resolving/using a ref is provider-side.
- **Credential classes and lifecycle:** site enrollment/join tokens are one-time, short-lived, hashed at rest and rotated on re-enrollment; host-agent/site-cell mTLS certs issued by control PKI/Vault PKI with revocation; BMC/Redfish credentials scoped per host/site and never exposed to tenants; Ceph/RBD/object-store credentials per site/cluster; console session signing key rotated regularly; provider-to-core tokens are actorless service credentials from #69 with minimal scopes and revocation; no SSH interactive host login by default.
- **Hardening/prerequisites:** production enrollment, BMC, console and host control gates depend on #13 (OIDC/MFA/session/auth audit) and #69 (actorless provider credentials, remote mTLS/SSRF/TLS/timeouts/audit); compose files use Docker secrets/read-only mounts, `.env.example` contains placeholders only; secret rotation/break-glass runbook documented; logs redact secret references where needed.
- **Tiny Tickets-vs-external split:** core's existing `secrets.json` / encrypted write-only provider credentials may hold only the app-level provider credential metadata/hash needed to authenticate to `skywriter-control`; BMC/site/host/volume encryption/console secrets are external vault-only.

## 8. Authorization, approvals and lifecycle plan

- **Roles (namespaced, implemented in #91; extended by #96):** `app:skywriter:platform_admin`, `app:skywriter:platform_operator` (platform-scoped), `app:skywriter:site_operator`, `app:skywriter:tenant_operator`, `app:skywriter:viewer`, `app:skywriter:approver`, and provider service role `app:skywriter:provider_agent`. Permissions: `app:skywriter:view`, `app:skywriter:site.manage`, `app:skywriter:operation.manage`, `app:skywriter:approve`, `app:skywriter:settings.read`, `app:skywriter:settings.manage`, `app:skywriter:provider.ingest`, `app:skywriter:provider.usage`, `app:skywriter:secret.manage`. Roles are additive; platform fleet records require platform-scoped role assignments, tenant workload records follow tenant isolation, and tenant-scoped platform role assignments do not grant platform authority. A redacted site read projection is visible to tenant viewers so workload operations can target sites without exposing platform audit fields.
- **Approval/policy gates:** host enrollment, host reimage/retire, storage deletion/snapshot deletion, network/fabric changes, VM delete/console/privileged actions and quota changes follow configured policy; high-risk operations can require shared `ApprovalService` (four-eyes-aware) before provider hand-off. Read-only deployment rejects writes (`403 read_only`).
- **Audit/events:** desired writes, approval decisions, provider callbacks, operation transitions, lease/epoch changes, secret-ref metadata changes, console session start/stop and usage ingest produce domain audit/event projections with safe details; Governance ledger source registers them; no raw secrets/host logs.
- **Tenant lifecycle:** tenant-scoped Skywriter documents included in full export/clone/import with remapped tenant/user/project references; platform fleet records excluded; secretRefs exported as locators/metadata (never values) or stripped per policy; cascade deletion purges tenant-scoped records and leaves platform fleet records managed separately; offline migrations for persisted shape changes; archive/privacy providers for tenant records where applicable.
- **CMDB correlation:** host/VM records can carry provenance references/CI links; reconciliation updates observed status/provenance without silently overwriting CMDB ownership/fields; ILA pointer is a property on KVM hosts as described in §3.5.

## 9. Menu and UI naming — Microsoft style

Use Microsoft Writing Style Guide conventions for Skywriter menus, navigation, buttons, fields and table headers:

- **Sentence-style capitalization:** capitalize the first word and proper nouns only — `Virtual machines`, `Storage pools`, `Audit log`, `Site cells`, `Create host`, `Open console`. Do not use title case (`Virtual Machines`, `Storage Pools`) or all caps.
- **Concise noun phrases for navigation; imperative verbs for actions.** No trailing periods. Use an ellipsis only when a command opens a dialog that needs more input (`Add storage pool…` if it always opens a dialog; otherwise `Add storage pool`).
- **Consistent Microsoft-style terms:** `Sign in` (not `Log in`), `Email` (not `E-mail`), `On-premises` (not `on premise`), `Set up` (verb) vs `Setup` (noun), `Virtual machine` (not `VM` in visible labels; `VM` may appear in dense tables/metrics where space is constrained), `IP address`, `Data center` (or consistent local spelling), proper nouns `Skywriter`, `Tiny Tickets`, `ILA`, `KVM`, `Ceph`, `OVN`, `Redfish`.
- **Planned navigation map (labels to implement in #91/#99):**
  - Rail/sidebar app label: **Skywriter**
  - Fleet: **Overview**, **Sites**, **Hosts**, **Virtual machines**
  - Resources: **Storage**, **Networks**, **Templates**, **Images**
  - Operations: **Operations**, **Approvals**, **Audit log**
  - Administration (app-contributed admin section): **Skywriter settings** (under an appropriate Administration group, e.g. Infrastructure or Integrations; exact group follows existing admin grouping).
  - Detail tabs/sections: **Desired state**, **Observed state**, **ILA pointer**, **Storage**, **Network**, **Operations**, **Approvals**, **Audit log**, **Secrets** (metadata only).
- **Planned common actions:** `Add site`, `Add host`, `Enroll host`, `Create virtual machine`, `Start`, `Stop`, `Restart`, `Delete`, `Open console`, `Create pool`, `Create volume`, `Create snapshot`, `Clone template`, `Create network`, `Create subnet`, `Approve`, `Reject`, `Request changes`, `Retry operation`, `Refresh`.
- **Forms/validation copy:** sentence case labels (`Display name`, `ILA pointer`, `Host name`, `Site`, `CPU cores`, `Memory (GiB)`), help text short and plain, errors state what to fix. All new strings go through stable i18n keys in `en`/`de`/`ru`; preserve proper nouns and Microsoft-style sentence case in English.

## 10. Stage 1 slices and GitHub mapping

| Issue | Slice | Primary outcome |
| --- | --- | --- |
| **#91** | Foundation: app contract, roles/policies, storage, provider seam, UI shell — **implemented** | `skywriter` manifest/app registered and tested against the deterministic local mock provider (desired -> operation -> observed -> audit), platform/tenant storage separation, namespaced roles/policies, typed settings, sentence-case UI shell/pages and no external infra dependency. |
| **#92** | Docker/OCI images, compose profiles and core communication contract — **implemented** | `docker/core/Dockerfile` targets, `deploy/compose/skywriter/` profiles/`.env.example`/mTLS example, external OCI image contract, callback API with actorless scoped tokens/idempotency/sanitization, outbound mTLS settings and static/Docker Compose checks. |
| **#93** | Sites, KVM hosts, ILA pointer and observed inventory — **implemented** | Platform clusters/KVM hosts/host images/configs, lifecycle transitions and approval-reference gates, nullable validated `ilaRef` pointer/API/UI/search/redaction, desired vs observed projections, local mock host operations and tests. |
| **#94** | Storage pools/volumes and network/subnet/IPAM intent | Ceph/RBD storage pool/volume/snapshot and OVN/VLAN/network/subnet desired models, provider operations, quota counters/usage hooks. |
| **#95** | Virtual machine shell lifecycle and console gateway | `VmSpec`/`VirtualMachine` create/define/start/stop/delete, templates/snapshots/clones, console session hand-off/audit, provider/local-mock vertical slice. |
| **#96** | Approvals, operation leases/epochs, events/audit, tenant lifecycle | High-risk approval hooks, operation/lease state machine, provider callbacks, event/notification/audit projections, transfer/clone/delete/read-only/archive/privacy coverage. |
| **#97** | Secrets provider contract and credential hardening | `SecretRef` model, external secret-store contract, dev Docker secrets pattern, no-secret export/API/log guarantee, rotation/revocation/prerequisite docs and tests. |
| **#98** | Usage metering and later per-use billing contracts | `UsageRecord`/rollup ingestion/query, meter/unit validation, quota/usage projections, billing contracts/schema (disabled by default), later rate-card/statement plan. |
| **#99** | End-to-end mock-provider verification, demo fixtures and docs/OpenAPI/i18n | Seed/demo fixtures, provider contract conformance tests, PHP/DOM tests, OpenAPI/i18n/docs links, stage 1 acceptance checklist and M2 hand-off list. |

### Stage 1 acceptance gates

- `npm run test:all` remains green; no new PHP/core dependencies or external binaries are required for the default install/test/demo.
- App enablement, roles/scopes, tenant/platform isolation, approvals, read-only, transfer/clone/delete and mock-provider desired → operation/lease → observed → audit/event flow are covered by PHP/DOM/OpenAPI/i18n tests.
- HTTP provider adapter uses existing remote hardening (allowlist/TLS/mTLS, timeouts, response limits, idempotency, SSRF policy) and has fake-transport tests; external services communicate only through core API contracts, never core storage.
- Compose reference and image definitions validate without committed secrets; secrets are references/external only and documented rotation works.
- Menu/button/field names follow the Microsoft-style convention in §9; en/de/ru keys are complete.
- `docs/skywriter.md`, `docs/itsm-modules.md`, `docs/design-system.md`, `docs/security.md`, `README.md` docs index and product model link to the plan and accurately distinguish stage 1 from stage 2/M2.

## 11. Risks and open decisions

- **Provider implementation language/bus:** external repo may choose Go/Rust/Python and DB/NATS/Temporal; stage 1 contracts keep those behind the HTTP/provider boundary. Revisit NATS/Temporal only when scale/M2 requires durable multi-step workflows.
- **Platform-scoped storage:** Tiny Tickets keeps tenant volumes and platform control files; platform fleet records (sites, clusters, hosts, host images/configurations) use the explicit platform control-store document `skywriter_fleet.json` (#91/#93) rather than a tenant volume.
- **Host-agent container privileges:** host runtime requires explicit host mounts/capabilities; provide a systemd/package alternative and document the container threat model. Never grant host-agent access to Tiny Tickets core data/secrets.
- **ILA contract:** `ilaRef` is an external pointer property `{id, url?, label?, lastResolvedAt?}` implemented in #93 (validated pointer only, no credentials/inventory copies). If ILA exposes a lookup API, add an asynchronous optional adapter; core display/save remains resilient without ILA availability.
- **Billing/tax/ERP:** stage 1 records usage only; later stages need finance/legal decisions on units, rounding, included quotas, currency/token conversion, tax and invoice numbering before enabling billing.
- **Identity federation:** future enterprise installs may use OIDC/federated identity (#13/#89); stage 1 keeps Tiny Tickets as identity source and external Skywriter services as service consumers, not a second IdP.


## 12. Stage 1 implementation log

- **#91 (implemented):** Added `skywriter` manifest/runtime provider, `SkywriterModule`/`SkywriterController`/`SkywriterService`, DTOs (`SkywriterSiteDTO`, `SkywriterOperationDTO`, `SkywriterObservationDTO`), repository contract/JSON implementation with explicit platform control-store fleet sites and tenant app documents, `SkywriterPolicies` with platform-scope role metadata support in `ItsmConfig`/`UserService`, `SkywriterProviderInterface` with `LocalSkywriterProvider` and `HttpSkywriterProvider`, typed `skywriter_settings`, Skywriter config/forms, en/de/ru i18n, sentence-case plugin shell/pages/settings admin section, OpenAPI/policy catalog entries, product-model role/component/capability/gap/decision updates, and PHP/DOM tests. No external runtime dependencies were added.

- **#92 (implemented):** Added optional core Docker image (`docker/core/Dockerfile` multi-target web/worker/cli, `.dockerignore`), reference Compose profiles and docs (`deploy/compose/skywriter/`), static/Docker Compose contract validator (`bin/skywriter-compose-check`), external OCI image contract, provider callback operations/endpoints (`observed`, `operations`, `usage`, `heartbeat`) with actorless scoped tokens/idempotency/receipts/sanitization/audit events, typed mTLS path settings and UI/form fields, transport/HTTP policy client cert/CA support, fake-transport/payload/callback tests and documentation/product-model updates. No external infrastructure dependency was added to core.

- **#93 (implemented):** Added platform fleet `SkywriterClusterDTO`/`SkywriterKvmHostDTO`/`SkywriterHostImageDTO`/`SkywriterHostConfigDTO` repository/API/service/forms/UI; nullable validated `ilaRef` ILA pointer with search/filter/external-link UI/redaction and clear semantics; host lifecycle transitions with configurable approval-reference gates and typed local-mock host operations; separate desired/observed projections with host callback sanitization/stale-generation/idempotency; host image/config reference validation and conflict guards; audit/events, en/de/ru i18n, OpenAPI/policy catalog/product-model updates, PHP/DOM tests, read-only/transfer/deletion boundary coverage. No external infrastructure or runtime dependency was added to core.
