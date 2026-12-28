# Skywriter reference Compose deployment

This directory is the optional stage 1 deployment contract for Tiny Tickets core
plus the separately deployed Skywriter services. Tiny Tickets remains runnable
without Docker, Skywriter or any external infrastructure; the default provider
mode is `local` (`LocalSkywriterProvider`) and needs only the `core` profile.

## Files

- `compose.yaml` — reference profiles and service contracts.
- `.env.example` — non-secret configuration template. Copy to `.env` (gitignored); never put secret values in it.
- `compose.mtls.example.yaml` — optional overlay demonstrating mounted core client certificate/key/CA files under `.secrets/` (gitignored).
- `observability/` — minimal Prometheus, Loki and OpenTelemetry Collector reference configs.
- `../../docker/core/Dockerfile` — optional Tiny Tickets core image (targets `web`, `worker`, `cli`).

## Profiles

| Profile | Services | Notes |
| --- | --- | --- |
| `core` | `tiny-tickets-web`, `tiny-tickets-worker` | Local/mock mode needs no external services or secrets. Shared named data volume `/var/lib/tiny-tickets`. |
| `skywriter` | `skywriter-control` (api), `skywriter-control-worker`, `skywriter-usage-worker`, `skywriter-console-gateway`, `skywriter-dev-site-cell` | Internal mTLS network only; images come from the separate external Skywriter repository/registry. |
| `host` | `skywriter-site-cell`, `skywriter-host-agent` | Run on a KVM host; host-agent gets explicit `/dev/kvm`, libvirt/Ceph/OVS mounts, host network/PID and minimal capabilities (never `privileged: true`). |
| `bootstrap` | `skywriter-bootstrap` | Provisioning network/boot ports (DHCP/TFTP/HTTP) with isolated bind address/capabilities and no core network share beyond the control API. |
| `secrets` | `openbao` | Local dev OpenBao/Vault only; production uses an externally managed vault/PKI through Docker/Kubernetes secrets or an agent. |
| `data` | `postgres`, `nats` | External control-plane PostgreSQL ledger/queue and optional NATS JetStream. |
| `observability` | `prometheus`, `grafana`, `loki`, `otel-collector` | Reference metrics/logs/traces profile bound to localhost by default. |
| `identity` | `keycloak` | Optional future federation test profile; not required for stage 1 (Tiny Tickets owns identity/tenancy). |
| `mail` | `tiny-tickets-mail-agent` | Optional sidecar using the core HTTP API and a mounted `mail_agent_config` secret; never mounts the core data volume. |
| `cli` | `tiny-tickets-cli` | One-shot install/migration CLI target. |

## Local mock core quick start

```sh
cp .env.example .env
docker compose --env-file .env --profile core up --build -d
curl http://localhost:8080/api/health
docker compose --env-file .env --profile core down
```

Run first-run setup in the CLI target against the same data volume:

```sh
docker compose --env-file .env --profile cli run --rm tiny-tickets-cli \
  bin/install --tenant-name="Example" --admin-name="Admin" \
  --admin-email="admin@example.test" --admin-password-file=/run/secrets/install_admin_password
```

(Provision the password through a secret mount or environment handover for your
orchestrator; never commit it to `.env` or the repository.)

## Stage 1.5 single-site KVM MVP

For the runnable one-web + one-KVM-host MVP (reference Python `skywriter-control` and `skywriter-host-agent` built from `services/skywriter/Dockerfile`), use [`compose.mvp.yaml`](compose.mvp.yaml) and the step-by-step [`docs/skywriter-getting-started.md`](../../../docs/skywriter-getting-started.md). It is intentionally separate from the full stage 1 contract compose file above and uses local built images rather than the external registry placeholders.

```sh
# From deploy/compose/skywriter:
php ../../../bin/skywriter-mvp-certs --dir="$PWD/.secrets/mvp" \
  --host=skywriter-control --host=127.0.0.1 --host=localhost
chmod 755 .secrets/mvp && chown 65532:65532 .secrets/mvp/server.key
docker compose -f compose.mvp.yaml up -d --build
# No-KVM/dev fake backend override:
docker compose -f compose.mvp.yaml -f compose.mvp.fake.yaml up -d --build
```

The MVP supports site/host/VM define/start/stop/restart/delete against libvirt/QEMU on one KVM host (or the deterministic fake backend); storage/network records are metadata-only and Ceph/OVN/PXE/Redfish/console/HA/DR/scheduling remain out of scope for the MVP.

## Control-plane HA and failover (#103)

The reference topology uses a **single writable leader** control plane with external managed failover/fencing (Patroni/repmgr/managed PostgreSQL or equivalent + PgBouncer/cluster proxy); **no multi-master/active-active database** or shared core DB is supported or claimed. Core stores non-secret `skywriter_settings.haMode` (`single`/`leader_standby`), bounded allowlisted HTTPS `failoverEndpoints` and `readReplicaMaxLagSeconds`; `HttpSkywriterProvider` retries fallback endpoints within bounds preserving idempotency/correlation headers, and sends `X-Skywriter-Leader-Epoch` and `X-Skywriter-Fencing-Token` headers. Provider callbacks with stale leader epochs/fencing tokens are rejected and audited; leases/old operations from an older leader epoch are invalidated. Read replicas serve only stale-tolerant overview/reporting reads and never writes, leases or coordination. External `skywriter-control` HA/leader election is out of core scope; core ships only the contract, projection, runbook and simulation/tests. See [`docs/ha-operations.md`](../../../docs/ha-operations.md) §6 and [`docs/skywriter.md`](../../../docs/skywriter.md) §13.

## Provider contract expectations

Core and external Skywriter services use **one evolving provider contract** (`providerApiVersion` `v1-2026.12`) with no `v1`/`v2` compatibility routes or fallback before an explicit end-user release. `GET /api/v1/capabilities` must report the current `providerApiVersion`, `apiVersion: v1` and a bounded `supportedFeatures` list; requests carry `X-Skywriter-Contract-Version: v1-2026.12` (plus correlation/idempotency, `X-Skywriter-Leader-Epoch` and `X-Skywriter-Fencing-Token` headers). Mismatched contract versions fail with `provider_version_incompatible` and required unsupported features fail with `provider_feature_unsupported`; update core, reference services, images and tests together when the contract evolves.

## Build commands

```sh
# From the repository root:
docker buildx build --target web    -t tiny-tickets-core:web    .
docker buildx build --target worker -t tiny-tickets-core:worker .
docker buildx build --target cli    -t tiny-tickets-core:cli    .

# Multi-arch/Oci supply chain example:
docker buildx build --platform linux/amd64,linux/arm64 --target web \
  --sbom=true --provenance=true \
  --build-arg PHP_IMAGE=php:8.3-apache-bookworm@sha256:<pinned-digest> \
  -t "$TINY_TICKETS_REGISTRY/tiny-tickets-core:<version>" --push .
```

The external Skywriter images (`skywriter-control`, `skywriter-site-cell`,
`skywriter-host-agent`, `skywriter-bootstrap`, `skywriter-console-gateway`,
optional usage-worker target) are built and published by the separate Skywriter
implementation repository. This repository references them by coordinates
(`SKYWRITER_REGISTRY`, `SKYWRITER_IMAGE_TAG`, `SKYWRITER_USAGE_WORKER_IMAGE`)
and never embeds their runtime code or dependencies in core. External CI must
publish pinned base digests, OCI labels, multi-arch manifests, SBOM/provenance
and scan results; see [`docs/skywriter.md`](../../../docs/skywriter.md#4-dockeroci-image-build-and-deployment-plan).

## Secrets and mTLS

Compose declares **external secret names** only; no secret values or certificate
material live here. Provision secrets with Docker/Kubernetes secrets or your
external secret manager (OpenBao/Vault). Required secret names are listed in
`compose.yaml` under top-level `secrets:` (database password, control-plane TLS
and client credentials, site-cell/host-agent join tokens, console signing key,
Grafana/Keycloak dev passwords, mail-agent config). For a local non-Swarm
Compose run, create a gitignored override file that maps those names to files
under `.secrets/` (`chmod 700 .secrets`, files readable only by the container
user or orchestrator) or use your orchestrator's secret injection.

Core → control outbound authentication supports mounted client certificates via
`skywriter_settings` (`mtlsCertPath`, `mtlsKeyPath`, optional `caCertPath`), or
an actorless provider token supplied by the provider credential seam. Use
`compose.mtls.example.yaml` as an overlay example:

```sh
mkdir -p .secrets && chmod 700 .secrets
# Place cert/key/ca files in .secrets/ (never commit them)
docker compose -f compose.yaml -f compose.mtls.example.yaml \
  --env-file .env --profile core --profile skywriter up -d
```

Then configure `Administration -> Infrastructure -> Skywriter settings` with
provider mode `http`, base URL `https://skywriter-control:8443`, the allowed
host, and absolute mounted paths such as `/run/secrets/skywriter_core_client_cert`.

External Skywriter services authenticate to core callback endpoints
`/api/skywriter/provider/{observed,operations,plans,usage,heartbeat}` with short-lived
actorless `ttapp_...` tokens issued from a `skywriter` provider credential
(client ID/secret kept in an external secret) and per-callback scopes
(`provider.observed`, `provider.operations`, `provider.usage`,
`provider.heartbeat`). Each callback requires `X-Idempotency-Key`; replays with
the same payload return the stored receipt, conflicting payloads return `409`,
and payloads are size-limited and secret-sanitized. External containers never
read or mount the Tiny Tickets data directory/database.

## Secret references, injection, rotation and break-glass

- Tiny Tickets stores only metadata-only `SecretRef` locators (`skywriter_secret_refs.json`, `/api/skywriter/secret-refs`, **Skywriter settings** Secret references card). The core API rejects secret-like fields/PEM private keys (`secretValue`), never stores or returns values (`hasValue=false`), redacts locators for non-managers and keeps locators/values out of audit/exports. See [`docs/skywriter.md`](../../../docs/skywriter.md#7-secrets-storage-contract-and-credential-hardening).
- Keep real values outside Compose: use Docker/Kubernetes secrets or gitignored `.secrets/` files (directory mode `700`, files readable only by the container/orchestrator user) mounted read-only; `.env.example` and `compose.yaml` contain non-secret placeholders/external secret names only. `dev_file` refs are local-dev only; production prefers OpenBao/Vault with workload identity/short-lived credentials and CSI/agent-mounted files or dynamic PKI.
- External Skywriter services implement the provider-side `SkywriterSecretStoreInterface` contract and resolve secrets with their own AppRole/Kubernetes auth/mTLS identity; values never cross into core APIs, logs, events or provider payloads.
- **Rotation:** create the new version in the external provider, update ref metadata (`version`/`lastRotatedAt`/`expiresAt`/rotation days), reload/restart the external consumer or run its rotation job, verify health, then revoke the old version. **Revocation/compromise:** deactivate the ref metadata via API/UI, revoke the external version/leases, rotate dependent tokens/certs and review audit. **Break-glass:** use the vault's break-glass account/MFA and operator CLI, never Tiny Tickets secret entry/display. Keep `.secrets/` out of images, backups and logs.
- **Production gates:** production enrollment, ILO/Redfish, console/host control and secret resolution require **#13** (OIDC/MFA/session/auth audit) and **#69** (actorless provider credentials, remote mTLS/SSRF/allowlist/timeouts/audit hardening); local mock/`core` profile works without either. Core #109 adds platform enrollment/certificate identity metadata, rotation/revocation fencing, console signing-key rotation and a production readiness API/mode that rejects local mock/`dev_file`/unsafe provider configs until enabled by a platform admin and all metadata checks pass; keep real PKI/vault/TLS verification external.
- **Host-agent thin-package packaging (#111):** [`deploy/systemd/README.md`](../../systemd/README.md) compares the container and systemd/thin-package deployments, lists the operator-managed install outline and threat model, and ships `deploy/systemd/skywriter-host-agent.env.example` with non-secret defaults only; `bin/skywriter-compose-check` validates both alongside the unit and Compose contracts.
- **Host-agent threat model and systemd alternative:** `deploy/systemd/skywriter-host-agent.service` documents the hardened thin-package deployment (dedicated `skywriter` user/group, `NoNewPrivileges=true`, `ProtectSystem=strict`, `ProtectHome=true`, private tmp/mounts, kernel/control-group protections, `CapabilityBoundingSet=`, restrictive `ReadWritePaths=/var/lib/skywriter /var/lib/libvirt /run/libvirt`, `/dev/kvm` `DeviceAllow`, `UMask=0077`, mode-0600 external token file injection, no Tiny Tickets core data mounts). Container deployments must keep explicit `/dev/kvm`/libvirt/Ceph/OVS mounts, no `privileged: true`, non-root/read-only posture and no core data mounts; `bin/skywriter-compose-check` statically validates these contracts.

## Validation and CI

```sh
# Static contract checks always; Docker Compose config validation runs when docker compose exists
php bin/skywriter-compose-check

# CI container job (fail if Docker Compose is unavailable or config is invalid)
php bin/skywriter-compose-check --require-docker

# Equivalent direct Compose validation for all profiles
docker compose -f compose.yaml --env-file .env.example \
  --profile core --profile skywriter --profile host --profile bootstrap \
  --profile secrets --profile data --profile observability --profile identity \
  --profile mail --profile cli config --quiet
```

Local mock smoke validation: `docker compose --profile core config --quiet`
must pass without external profiles or secrets; the `core` services must not
reference external secrets or mount other services' data.

## Host-agent and bootstrap threat notes

- `skywriter-host-agent` runs only on KVM hosts, with explicit host device/socket
  binds (`/dev/kvm`, `/run/libvirt`, `/var/lib/libvirt`, `/etc/ceph`,
  `/run/ovs`), host network/PID, `cap_drop: [ALL]` and only `NET_ADMIN`/`SYS_ADMIN`
  added for libvirt/OVS/Ceph operations. It must not run privileged or share
  core storage; host agents hold no core bearer token.
- `skywriter-site-cell` is outbound-only to `skywriter-control` (no inbound
  published ports) and uses a one-time/short-lived join token and local data
  volume for the signed desired snapshot/lease buffer.
- `skywriter-bootstrap` runs on the isolated provisioning network/VLAN with
  DHCP/TFTP/HTTP boot ports bound to an explicit address and only the required
  network capabilities; ILO/Redfish egress must be allowlisted by host firewall.
- `skywriter-console-gateway` validates short-lived one-time console session
  tokens and never stores guest credentials; keep the signing key in a secret
  file and rotate it externally.
