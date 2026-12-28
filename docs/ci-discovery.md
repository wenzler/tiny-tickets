# CI discovery and autoregistration

`bin/ci-discovery` is a CLI helper that turns inventory context plus a plugin/JSON source into full configuration-item JSON definitions and submits them to the Tiny Tickets assets API. It is designed for two workflows:

1. **Admin discovery scan** - an administrator provides IP ranges, location, owner, tenant hints and segment defaults (for example "this segment is all Linux servers from Dell") and a plugin discovers hosts and emits full CI definitions. An example plugin using `nmap` is provided at `plugins/nmap_discover.py`.
2. **Host autoregistration** - a host (for example from Puppet or a post-install script) calls the tool with its own full CI JSON on stdin/file, or with single-host flags, using a tightly scoped registration token. Administrators can also write their own "assemble all CI data as JSON" command/plugin.

Core does not do the network scanning itself; plugins/scripts do, keeping discovery isolated from the web application.

## Token types and least privilege

Create a tenant-bound service account with the `ci_discovery` role (in an LDAP tenant provisioned from a directory entry; in a local tenant a local service account with no password) and an API token of the appropriate type:

| Token type | Capability | Can do |
| --- | --- | --- |
| `ci_register` | `ci.register` | Register **new** CIs (`POST /api/assets`) only; cannot list/update/decommission. |
| `ci_register_update` | `ci.register`, `ci.updateAny` | Register new CIs, list tenant CIs, update any CI in the tenant; cannot decommission/reactivate. |

Use `ci_register` for host self-registration and `ci_register_update` only for admin discovery/update jobs. Tokens are hashed at rest and can be revoked immediately.

## Usage

```sh
# Admin scan using the example nmap plugin (dry-run shows the CI JSON)
bin/ci-discovery --dry-run \
  --ip-range 10.20.0.0/24 --location "London DC1" \
  --tenant northwind --owner "Payroll team" --owner-id usr_... \
  --support-group-id grp_... --type server --criticality high --environment production \
  --default-vendor Dell --default-os "Linux" \
  --plugin "python3 plugins/nmap_discover.py"

# Submit/update using a register-update token
TINY_TICKETS_API_URL=https://tickets.example.org/tickets \
TINY_TICKETS_TOKEN=tt_... \
bin/ci-discovery --update \
  --ip-range 10.20.0.0/24 --location "London DC1" --tenant northwind \
  --default-vendor Dell --default-os "Linux" \
  --plugin "python3 plugins/nmap_discover.py"

# Host self-registration from Puppet/post-install (register-new token, JSON on stdin)
bin/ci-discovery --api-url https://tickets.example.org/tickets --token "$TOKEN" \
  --input - <<'JSON'
{
  "name": "srv-payroll-01",
  "type": "server",
  "hostname": "srv-payroll-01.corp.example",
  "ipAddress": "10.20.0.15",
  "operatingSystem": "Ubuntu 24.04 LTS",
  "vendor": "Dell",
  "environment": "production",
  "criticality": "high",
  "ownerId": "usr_...",
  "supportGroupId": "grp_..."
}
JSON
```

Useful flags:

- Context: `--ip-range`/`--ip-ranges` (repeatable/comma-separated), `--location`, `--owner` (hint passed to plugins), `--tenant` (validated against token tenant when contacting the API), `--param KEY=VALUE` (repeatable).
- Default CI fields applied when a definition omits them: `--type`, `--criticality`, `--environment`, `--default-os`, `--default-vendor`, `--location`, `--owner-id`, `--support-group-id`, `--asset-tag`, `--description`, `--notes`, `--model`, `--serial-number`.
- Sources: `--plugin COMMAND` (+ repeatable `--plugin-arg`), `--input FILE|-`, or single-host flags `--hostname`, `--ip-address`, `--name`.
- `--update` finds an existing CI by `assetTag`, `hostname`, `ipAddress` or `name` and `PATCH`es it; otherwise a new CI is created.
- `--dry-run` prints resolved definitions without calling the API.
- API URL/token can be passed as `--api-url`/`--token` or `TINY_TICKETS_API_URL`/`TINY_TICKETS_TOKEN`. Include any subdirectory prefix in the API URL or base URL.

## Plugin protocol

A plugin is an executable/command that receives the context JSON on **stdin**:

```json
{
  "action": "discover",
  "tenant": "northwind",
  "ipRanges": ["10.20.0.0/24"],
  "location": "London DC1",
  "owner": "Payroll team",
  "defaults": {
    "type": "server",
    "criticality": "high",
    "environment": "production",
    "vendor": "Dell",
    "operatingSystem": "Linux",
    "ownerId": "usr_..."
  },
  "params": {"segment": "linux-dell"},
  "generatedAt": "2026-01-01T00:00:00Z"
}
```

and writes **stdout** JSON containing full CI definitions - one object, an array, or `{ "ci": [...] }`/`{ "items": [...] }`. Fields are the same as `config/forms/asset.json` (and the assets API): name, type, description, lifecycleStatus, criticality, environment, ownerId, supportGroupId, location, vendor, operatingSystem, model, serialNumber, assetTag, hostname, ipAddress, notes, etc. Exit non-zero and write diagnostics to stderr on failure. Defaults from `context.defaults` are merged only for missing/empty fields, so a plugin-provided value wins.

### Example nmap plugin

`plugins/nmap_discover.py` requires `python3` and `nmap` (OS fingerprinting needs the privileges nmap needs, often root/CAP_NET_RAW). It runs `nmap -O --osscan-guess -sV -T4 -oX - <ranges>` (plus optional `params.nmapArgs` / `params.nmapPath` / `params.timeout`) and maps hosts to server CI definitions:

- `hostname` from reverse/DNS hostname if present, else IP as name
- `ipAddress`, `operatingSystem` from best OS match
- `vendor` from nmap OS class vendor/family or detected service product
- `notes` with open ports/services and detected product/MAC summary

You can copy/adapt it as a starting point for your own admin script or replace it with a plugin that collects inventory from your CMDB/virtualisation/cloud APIs.

## Relationship to Skywriter CMDB correlation (#118)

Skywriter VM/host CI correlation is handled by the built-in explicit CMDB link model (`SkywriterCmdbLinkDTO`), not by guest-image credentials or `bin/ci-discovery`: tenant VMs create/link CIs in their owning tenant with metadata-only provenance and lifecycle sync, platform host links use platform scope and never leak into tenant views, and `AssetService` remains authoritative for CI ownership/criticality/service/compliance fields and governed decommission rules. `bin/ci-discovery` remains the admin discovery/non-Skywriter-host boundary (for example Puppet/post-install registration or network discovery). Do not bake tenant-wide `ci_register`/`ci_register_update` tokens into Skywriter guest images; if optional guest/config-management enrichment is added later it must use a narrow per-instance short-lived credential bound to one VM/CI and only permitted inventory fields.

## Relationship to Skywriter guest images and cloud-init (#119)

Skywriter guest image catalog entries (`SkywriterGuestImageDTO`, tenant `skywriter_guest_images.json` / platform `skywriter_fleet.json` `guest_images`) hold credential-free metadata and source references only—no image binaries, guest agents, tenant tokens or static CI-registration credentials are baked into images or stored by core. Per-VM first-boot cloud-init NoCloud profiles are generated from public SSH keys, safe network config, hostname and optional server-hashed console password; the reference host agent renders per-VM seed media with restrictive permissions and cleans it on delete. `bin/ci-discovery` remains the separate admin discovery/non-Skywriter-host boundary; if optional guest/config-management CI enrichment is added later it must use a narrow per-instance short-lived credential bound to one VM/CI and only permitted inventory fields.
