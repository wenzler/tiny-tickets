# Skywriter getting started: local mock and single-site KVM MVP

This guide covers the two working ways to try Skywriter today:

- **Path A — local mock demo:** one Tiny Tickets web instance, no external services, no KVM required. This demonstrates the authored UI/API, approvals, operations, audit and simulated observed state.
- **Path B — functional single-site KVM MVP (stage 1.5):** one Tiny Tickets web instance, one reference `skywriter-control` service and one reference `skywriter-host-agent` on a single KVM/libvirt host. This can create/define/start/stop/restart/delete a real libvirt domain; with the fake host-agent backend it can be validated without KVM.

> Stage 1 (#91–#99) delivered the core Skywriter app and provider contracts with a local mock provider. Stage 1.5 (#113–#117) adds the minimal reference control/host-agent services and wiring for one real single-site KVM host. Stage 2 (#100–#119) contracts #100–#111, CMDB correlation #118, guest image catalog/cloud-init provisioning/image helper #119 and end-to-end mock/demo/docs closure #112 are implemented — stage 2/M2 is complete in core/reference scope; full production external Skywriter services remain separate.

## Fast path — one-command KVM demo helper (`bin/skywriter-kvm-demo`)

`bin/skywriter-kvm-demo` is a dependency-free Python 3 helper that automates the same-host KVM demo (local Tiny Tickets **and** reference control/host-agent on this KVM host) and an optional remote-core mode where the reference services run here and an existing Tiny Tickets core is configured over its HTTP API.

It runs preflight checks first (`virsh`, `qemu-img`, `qemu-system-x86_64`, `python3`, `openssl`, `/dev/kvm` read/write, `qemu:///system`, libvirt `default` network, ports, disk/memory, PHP 8.1+ in local mode, boot assets), prints `[ OK ]`/`[WARN]`/`[FAIL]` with hints, and prompts before making changes. Re-running reuses the existing installation, services, certificates, fleet records and VM.

```sh
# Preflight only — no files or services changed:
bin/skywriter-kvm-demo --check-only

# Interactive same-host setup (check-and-continue prompts):
bin/skywriter-kvm-demo

# Non-interactive demo/CI run:
bin/skywriter-kvm-demo --yes
```

Local mode defaults:

- Work directory `~/.local/share/skywriter-kvm-demo` (or `$XDG_DATA_HOME/skywriter-kvm-demo`): Tiny Tickets data under `data/`, generated CA/cert/key under `certs/`, assets/logs/state and local `api-token`/`admin-password.txt` (both mode `0600`) there. Keep it out of version control.
- Ports: web `127.0.0.1:8080`, control TLS `https://127.0.0.1:8443`, host agent `http://127.0.0.1:9100` (override with `--web-port`/`--control-port`/`--agent-port`).
- Installs tenant `Skywriter Lab` with admin `admin@skywriter.demo`, enables Skywriter, saves provider settings and CA path, creates site/cluster/host/storage/network metadata and a tiny BusyBox direct-kernel VM (`busybox-tiny-demo`, `--memory-mib=96`) and starts it through the real provider path.
- Auto-detects a readable kernel or offers `apt-get download` of `linux-image-$(uname -r)`, builds a BusyBox initramfs (needs `busybox`, `cpio`, `gzip`), or accepts `--kernel=FILE --initrd=FILE [--cmdline=...]`.
- `--image=/path/to/cloud.qcow2` (alias `--guest-image`) switches the demo VM from the tiny BusyBox direct-kernel lab harness to an official cloud image booted with cloud-init NoCloud: the helper registers local image metadata (format/checksum/size via `bin/skywriter-image`-style inspection, no upload/credentials), starts the host agent with `--image-dir` restricted to that directory, creates a cloud-init guest VM and injects public keys from `--guest-ssh-pubkey-file` (optional; otherwise use the serial console/console password). Optional tuning: `--guest-image-name`, `--guest-distro`, `--guest-version`, `--guest-default-user` (default `ubuntu`; use `debian` for Debian cloud images), `--guest-firmware=uefi|bios`, `--guest-memory-mib=2048`. The default BusyBox path remains a lab smoke only.
- `--no-vm` skips VM creation/start; `--stop` stops the detached web/control/host-agent services recorded in `--work-dir` (stop running VMs in the UI/`virsh` first). `--regenerate-certs` requires the control service to be stopped.
- `--control-cert`/`--control-key`/`--control-ca-cert` use an existing TLS certificate instead of the self-signed development certificate.

### Remote mode — KVM host calling an existing core over its API

Remote mode starts only the reference host-agent/control services on this KVM host and configures an existing Tiny Tickets core through its HTTPS/HTTP API. PHP is not required on the KVM host for this mode.

**Create the API token in Tiny Tickets:**

1. Sign in to the existing core as a master/platform administrator, or an account with the Skywriter permissions below.
2. Open **Administration → Users & roles → edit your account → API tokens → Create API token** (API equivalent: `POST /api/users/{userId}/tokens` with `{"name": "skywriter-kvm-demo", "type": "full"}`).
3. Choose token type **`full`** so it inherits the account roles (other token types are integration-scoped, e.g. mail/SCIM/CI).
4. Copy the one-time `tt_...` token immediately into a `chmod 600` file. Pass it with `--api-token-file=FILE`, set `TINY_TICKETS_API_TOKEN`, or enter it at the hidden interactive prompt. Never commit it or put it in shell history.
5. Required permissions: `app:skywriter:view`, `app:skywriter:settings.manage`, `app:skywriter:site.manage`, `app:skywriter:host.manage`, `app:skywriter:storage.manage`, `app:skywriter:network.manage`, `app:skywriter:operation.manage`, `app:skywriter:plan.manage`, `app:skywriter:vm.manage` (or master `*`).
6. For a multi-tenant master, pass `--tenant=SLUG` so requests target `/t/<slug>/...`.

```sh
# Preflight the KVM host plus remote URL/token/permissions:
bin/skywriter-kvm-demo --check-only --mode remote \
  --remote-url=https://tickets.example \
  --api-token-file="$HOME/.config/tt-token" --tenant=demo

# Run remote setup:
bin/skywriter-kvm-demo --mode remote \
  --remote-url=https://tickets.example \
  --api-token-file="$HOME/.config/tt-token" --tenant=demo \
  --control-public-url=https://kvm01.example:8443 \
  --core-ca-cert-path=/etc/tiny-tickets/skywriter-ca.crt \
  --cert-host=kvm01.example
```

Remote-mode notes:

- `--control-public-url` is the HTTPS URL the **core server** uses to reach this KVM host's control service (it becomes the provider `baseUrl` and certificate SAN; add extra SANs with repeatable `--cert-host`). `--core-ca-cert-path` is the CA certificate path **as seen by the core runtime**; copy the generated `workdir/certs/ca.crt` there (or pass the path interactively after the first run generates it, or use `--control-cert`/`--control-key`/`--control-ca-cert` with an existing certificate). If the core uses a publicly trusted certificate, omit `--core-ca-cert-path`.
- Pass `--core-ca-file=FILE` when the script itself must verify a private CA on the core URL, and `--allow-private-hosts` to force `allowPrivateHosts=true` if private/loopback auto-detection cannot resolve the control hostname; for public endpoints leave it off.
- Remote mode binds control on `0.0.0.0` by default because the core must reach it. The reference control service has no authentication: use a private network/VPN/firewall and restrict with `--control-bind=PRIVATE_IP`; never publish it to the public internet.
- The helper never prints the API token, stores only the local demo token in `workdir/api-token` mode `0600`, and validates `/api/auth/context` permissions before changing the core.

## Path A — local mock demo (fastest, no infrastructure)

Requirements: PHP 8.1+ (`json`, `session`, `openssl`, `mbstring`) and a writable data directory.

```sh
# From the repository root. Use a temporary data dir for experiments if you like:
# export TINY_TICKETS_DATA_DIR=/tmp/tiny-tickets-demo-data
php -S 127.0.0.1:8080 -t public public/router.php
```

Open <http://127.0.0.1:8080> and complete setup, ticking **Create a sample demo tenant** (or run `php bin/seed-demo` against an empty installation).

1. Sign in as `demo@northwind.example` / `demo` (or `demo-skywriter-operator@northwind.example` / `demo`).
2. Open **Skywriter** in the rail. The demo fleet/hosts/VMs/storage/networks/usage/quota fixtures are seeded with `providerMode=local`.
3. Try `Overview`, `Sites`, `Site cells`, `Hosts`, `Virtual machines`, `Storage`, `Networks`, `Images`, `Operations`, `Plans`, `Usage`, `Billing`, `Backups`, `Recovery`, `Upgrades`, `Healing`, `Alerts`, `Approvals` and `Audit log`; stage 2 demo fixtures include curated tenant/platform guest images, a cloud-init VM, VM CMDB links plus a platform host CI link and explicit CI-conflict sample, an online site cell and verified snapshot, an alert rule/open alert, a verified backup restore point and drilled recovery plan.
4. As `demo-skywriter-approver@northwind.example` / `demo`, inspect the pending VM-delete approval in **Approvals**.
5. **Skywriter settings** shows the provider mode and metadata-only secret references.

In this mode, all provider operations are simulated in-process by `LocalSkywriterProvider`. There is no libvirt/KVM, Ceph, OVN or PXE interaction.

For the legacy Compose local-mock core profile see [`deploy/compose/skywriter/README.md`](../deploy/compose/skywriter/README.md).

## Path B — functional single-site KVM MVP

### What works in this MVP

- Site provisioning metadata (`site.provision`/`update`/`delete`/`sync`).
- KVM host lifecycle operations: `host.discover`, `host.enroll`, `host.provision`/`sync` (`available`/`ready`/maintenance transitions) and `host.retire`. Host observed facts (hostname, CPU/RAM, libvirt/KVM availability, backend) are returned by the host agent.
- VM shell lifecycle through real libvirt when `SKYWRITER_BACKEND=libvirt`: `virtual_machine.create`/`define`/`update`/`start`/`stop`/`restart`/`delete` and simple `clone` disk copy. A qcow2 disk is created under the configured VM directory and a libvirt domain XML is defined/started with the configured vCPU/memory/NIC count.
- Storage cluster/pool/network/template records are accepted as **metadata-only** operations in the MVP (they let core records/VM shells be created). They do not provision Ceph/RBD or OVN/OVS yet.
- Guest image provisioning (#119): core stores credential-free catalog metadata and per-VM cloud-init profile; the reference host agent verifies/copies a local base image (allowlisted by `--image-dir`/state-dir), creates a copied/resized per-VM disk and attaches a per-VM cloud-init NoCloud CIDATA seed ISO as a read-only cdrom with optional UEFI/serial-console flags; VM delete removes the seed directory. Host agent image operations are `guest_image.prepare`/`guest_image.verify` (`POST /v1/images/prepare` too). Core accepts catalog `provisioningModes` `cloud_init|kickstart|preseed|autoinstall`, but automated seed generation is cloud-init NoCloud only; Kickstart/preseed/autoinstall are documented installer-fallback mode metadata (use installer ISO/manual/answer-file flows) and no guest agent or baked tenant credential is used.
- The fake backend (`SKYWRITER_BACKEND=fake`) simulates the same lifecycle for tests/demos without KVM; it is not real virtualization.

**Optional tiny lab VM boot:** the reference host agent accepts lab-only direct kernel boot options `--memory-mib=96 --kernel=/path/vmlinuz --initrd=/path/initrd --cmdline='console=ttyS0,115200 rdinit=/init panic=1'` (or environment `SKYWRITER_LAB_MEMORY_MIB`, `SKYWRITER_BOOT_KERNEL`, `SKYWRITER_BOOT_INITRD`, `SKYWRITER_BOOT_CMDLINE`). This lets a tiny BusyBox initramfs boot with ~96 MiB actual QEMU memory for local MVP testing; core VM validation/form currently remains in whole GiB (minimum 1 GiB), so a lab override is an explicit host-agent setting rather than a core VM contract change. With a real BusyBox initramfs the VM boots directly from kernel+initrd in about a second and stays running without a guest OS disk.

**Not in the MVP (deferred to later stage 2/full services):** console proxy/noVNC/SPICE, volume/snapshot/template/image real data-plane operations, Ceph/RBD, OVN/OVS, PXE/Redfish bootstrap, host OS reinstall (`host.reimage` returns an explicit not-implemented failure), live migration, HA/fencing, rolling upgrades, self-healing, DR, billing. The core UI still exposes these features and returns clear provider errors when an unsupported operation is requested.

### Prerequisites for a real single KVM host

- Tiny Tickets web + PHP 8.1+ (same quick-start/install as Path A; Apache/PHP-FPM or the provided core image works).
- Linux KVM host with `/dev/kvm`, `libvirtd`/libvirt and `virsh`, `qemu-img`, and a working libvirt `default` network (or edit the generated domain XML/agent code for your bridge/network).
- Python 3.10+ (stdlib only; no `pip install` needed) for the reference control and host-agent services.
- Write access for the host-agent user to `/var/lib/skywriter` (or your chosen state/VM directory), `/run/libvirt/libvirt-sock` and `/var/lib/libvirt` if libvirt needs storage pool access.
- A local TLS certificate for the control service (or a real trusted certificate). `bin/skywriter-mvp-certs` generates a self-signed development certificate plus CA bundle.

> Security boundary for this MVP: bind control/host-agent to loopback or a private network, never publish them to the public internet, keep generated keys private, and do not mount Tiny Tickets `data/` into either service. Production hardening/PKI/enrollment lifecycle is tracked separately in stage 2 (#109/#111). `allowPrivateHosts` is an explicit opt-in for self-hosted private/loopback provider endpoints; keep it off for public providers.

### Option 1 — bare-host services (simplest for one machine)

Use three terminals (or systemd/background services) from the repository root. Adjust paths to your layout.

**1. Generate local TLS files**

```sh
php bin/skywriter-mvp-certs --dir="$PWD/.secrets/skywriter-mvp" --host=127.0.0.1 --host=localhost
```

The helper writes `ca.crt`, `server.crt` and `server.key` (key mode 0600). If your Tiny Tickets web server runs as another OS user (e.g. `www-data`), make sure that user can read `ca.crt` (and `.secrets/skywriter-mvp` traversal); keep `server.key` restricted to the control-service user.

**2. Start the reference host agent**

Real libvirt/KVM:

```sh
mkdir -p var/skywriter-host/vms
python3 services/skywriter/host_agent.py \
  --listen 127.0.0.1:9100 \
  --backend libvirt \
  --state-dir var/skywriter-host \
  --vm-dir var/skywriter-host/vms
```

For a non-KVM workstation or dry run, replace `--backend libvirt` with `--backend fake` (state is stored in `var/skywriter-host/fake-host.json`).

Check: `curl http://127.0.0.1:9100/healthz`.

**3. Start the reference control service**

```sh
mkdir -p var/skywriter-control
python3 services/skywriter/control.py \
  --listen 127.0.0.1:8443 \
  --state-file var/skywriter-control/state.json \
  --host-agent-url http://127.0.0.1:9100 \
  --tls-cert "$PWD/.secrets/skywriter-mvp/server.crt" \
  --tls-key "$PWD/.secrets/skywriter-mvp/server.key"
```

Check over HTTPS with the generated CA:

```sh
curl --cacert .secrets/skywriter-mvp/ca.crt https://127.0.0.1:8443/api/v1/healthz
curl --cacert .secrets/skywriter-mvp/ca.crt https://127.0.0.1:8443/api/v1/capabilities
```

`/api/v1/healthz` reports `hostAgent.available: true` and the backend (`fake` or `libvirt`).

**4. Configure the Tiny Tickets tenant**

Start Tiny Tickets and create/install a tenant (or reuse the demo tenant). Then run:

```sh
php bin/skywriter-mvp-setup \
  --tenant=<tenant-slug> \
  --provider-url=https://127.0.0.1:8443 \
  --allowed-host=127.0.0.1 \
  --allow-private-hosts \
  --ca-cert-path="$PWD/.secrets/skywriter-mvp/ca.crt"
```

The command enables the Skywriter app for the tenant, saves the typed provider settings (no secrets), checks `/api/v1/healthz` and prints capabilities. Use `--dry-run --json` to inspect without saving. For a tenant using the core web UI, `Administration -> Infrastructure -> Skywriter settings` should show `Remote HTTP`, the URL, allowed host, `allowPrivateHosts` and the CA path.

If the web server/PHP process runs as a different OS user than your shell, ensure that user can read certificate/CA paths; absolute paths are resolved by the PHP web process.

**5. Create minimal core records and a VM**

In the Skywriter UI (or API) as a platform/tenant operator with the required roles:

1. Add a **Site** (`Add site`; e.g. `Lab Site`). Its operation should complete and the site becomes `Ready`.
2. Optionally add a **Cluster** under the site.
3. Add a **Host** under the site/cluster (name, hostname, CPU/memory). Open the host and run `Enroll host`, then transition to `Available`, then `Ready`:
   - `Enroll host` calls `host.enroll` and observed state becomes `enrolled`.
   - `Available`/`Ready` exercise `host.sync` and `host.provision`; observed facts come from the host agent.
4. Create the minimal metadata records needed for a VM shell (these are metadata-only in the MVP):
   - **Storage** -> add a storage cluster (backend `Local` or `Ceph` label; no real Ceph yet) and a storage pool.
   - **Networks** -> add a network at the site.
5. Open **Virtual machines** -> `Create virtual machine`: select the site/cluster/host, 1+ vCPU, memory, a disk using the storage pool (size e.g. 1–2 GiB) and a NIC using the network. Save.
   - VM create calls `virtual_machine.create`; host agent creates a qcow2 disk and defines the libvirt domain; observed state becomes `defined`.
6. Use `Start`, `Stop`, `Restart`, `Delete` on the VM. With the real backend these map to `virsh start`, graceful shutdown (`virsh shutdown`, then destroy after timeout), `virsh reboot`/start, and `virsh undefine --nvram --remove-all-storage` plus disk cleanup. With fake backend the state is simulated in the host-agent JSON state.
7. Confirm observed state/last observed facts on the VM/host detail pages and entries in **Operations**/**Audit log**. The core audit must not contain key material or raw host logs.

The generated VM has a blank disk (no guest OS installed). It can still be defined, started and stopped for MVP validation; installing/booting a guest OS image is outside this MVP.

**6. Stop/cleanup**

Stop the Python processes (`Ctrl-C`), remove `.secrets/skywriter-mvp` if no longer needed, and delete the site/host/VM test records from Tiny Tickets (or use a throwaway data directory). The reference services keep state only in `var/skywriter-control`/`var/skywriter-host`; they never read Tiny Tickets `data/`.

### Option 2 — Docker Compose MVP

The MVP compose file builds the core web image and both reference services from this repo; it is separate from the full multi-profile contract compose file.

```sh
cd deploy/compose/skywriter
php ../../../bin/skywriter-mvp-certs \
  --dir="$PWD/.secrets/mvp" \
  --host=skywriter-control --host=127.0.0.1 --host=localhost
# The control container runs as UID 65532 and only needs server.key; web reads ca.crt.
chmod 755 .secrets/mvp
chown 65532:65532 .secrets/mvp/server.key

docker compose -f compose.mvp.yaml up -d --build
```

Open <http://localhost:8080> and create/install a tenant (see `README.md` / `docs/install.md`; `docker compose -f compose.mvp.yaml --profile cli run --rm tiny-tickets-cli bin/install ...` works with the same data volume). Then configure the tenant **inside the web container** so the CA path exists in its filesystem:

```sh
docker compose -f compose.mvp.yaml exec tiny-tickets-web \
  php bin/skywriter-mvp-setup \
  --tenant=<tenant-slug> \
  --provider-url=https://skywriter-control:8443 \
  --allowed-host=skywriter-control \
  --allow-private-hosts \
  --ca-cert-path=/run/secrets/skywriter-mvp/ca.crt
```

`skywriter-control` reaches the host agent over the internal compose network; the host agent is not published. The default `compose.mvp.yaml` maps `/dev/kvm` and host libvirt paths (`/run/libvirt`, `/var/lib/libvirt`) for real KVM and needs the host libvirt group GID (`LIBVIRT_GID`) to access the socket. For a no-KVM development run use the fake override (`compose.mvp.fake.yaml` resets the device mapping and switches the backend to `fake`):

```sh
docker compose -f compose.mvp.yaml -f compose.mvp.fake.yaml up -d --build
```

On bare hosts, the reference systemd unit is [`deploy/systemd/skywriter-host-agent.service`](../deploy/systemd/skywriter-host-agent.service) (adjust `User`, `SupplementaryGroups`, paths and optionally the token file).

### Guest images and cloud-init helper (optional)

Catalog entries are managed in the Skywriter **Images** page (`#/skywriter/images`) or API `/api/skywriter/guest-images`: tenant images are tenant-scoped/exported/cloned, platform images are shared read-only to tenants and mutable only by platform admins. Required metadata includes distro/version/architecture/format, a credential-free source locator (HTTPS URL without query/credentials, safe path, or registry digest), SHA-256 checksum, size, compatible firmwares and provisioning modes. Core never downloads/builds image binaries or stores secrets.

Use the optional dependency-free helper to inspect/verify a local cloud image and generate catalog metadata or NoCloud seed media (no credentials are baked into images):

```sh
# Inspect format/size/SHA-256 and emit metadata JSON for the catalog:
bin/skywriter-image inspect --file /var/lib/libvirt/images/debian-12.qcow2
bin/skywriter-image metadata --file /var/lib/libvirt/images/debian-12.qcow2 \
  --name "Debian 12 cloud" --distro debian --version 12 \
  --firmware bios --firmware uefi --default-user debian --out metadata.json

# Verify against expected checksum/size and optionally prepare a safe local copy:
bin/skywriter-image verify --file /var/lib/libvirt/images/debian-12.qcow2 \
  --checksum sha256:<64hex> --size <bytes>
bin/skywriter-image prepare --source /var/lib/libvirt/images/debian-12.qcow2 \
  --output-dir /var/lib/skywriter/images --resize-gib 20

# Dry-run or write a per-instance NoCloud seed directory/ISO:
bin/skywriter-image seed --instance-id iid-demo-1 --hostname demo.example.test \
  --user debian --ssh-key-file ~/.ssh/id_ed25519.pub --dry-run
```

In the **Virtual machines** or **Templates** form choose a guest image and supply first-boot cloud-init options: hostname, SSH public keys (one per line; private keys are rejected), optional network config, optional console password (hashed server-side and never returned/stored in plaintext), serial console toggle and provisioning mode. Each VM/template clone gets a unique instance-id/seed id. Preview metadata/seed files without persisting with `POST /api/skywriter/cloud-init/preview` (requires `app:skywriter:view`). Starting the host agent with `--image-dir=/var/lib/skywriter/images` allows the VM to reference local catalog paths under that root (in addition to the state directory); paths outside allowed roots fail with `path_not_allowed`, and checksum/size mismatches fail with `guest_image_checksum_mismatch`/`guest_image_size_mismatch`.

## Verification and troubleshooting

Run the automated checks from the repository root:

```sh
php tests/run.php
npm run test:dom
npm run test:skywriter-mvp
php bin/skywriter-compose-check --static-only
```

The PHP suite includes an integrated stage 1.5 test that starts the reference control + host agent on loopback (fake backend), generates a temporary CA/cert, configures a temporary tenant through the real `HttpSkywriterProvider`/`StreamHttpTransport`, and walks site → host enroll/ready → VM create/start/stop/restart/delete. It skips cleanly if `python3` is not installed.

| Symptom | Check/fix |
| --- | --- |
| `provider_transport_error` / health unreachable | Confirm control is listening and `curl --cacert ... https://127.0.0.1:8443/api/v1/healthz` works. Check `TINY_TICKETS_URL`/base URL, allowed host and CA path. |
| Health returns `degraded` / host agent unavailable | Check `curl http://127.0.0.1:9100/healthz`; start host agent before control or check `--host-agent-url`. |
| `host_command_missing` / `virsh` errors | Install libvirt/`qemu-img`, verify `virsh version` as the agent user, and check `/dev/kvm` and `/run/libvirt/libvirt-sock` permissions. |
| TLS `peer name`/certificate failure | Regenerate cert with the hostname/IP used in `--provider-url` (e.g. `--host=skywriter-control` for Compose or `--host=127.0.0.1` bare-host) and pass its `ca.crt` as `--ca-cert-path`. |
| `provider_ssrf_blocked` | Use `--allow-private-hosts` for loopback/private self-hosted control endpoints (never combine with untrusted endpoints). |
| VM start fails | Check `virsh list --all`, `virsh dominfo sw-<id>`, libvirt default network (`virsh net-list --all`), disk directory permissions and free space. |
| `host.reimage` fails | Expected in stage 1.5: host OS reinstall is not implemented; use `host.sync`/provision transitions for the MVP. |
| `guest_image_checksum_mismatch` / `guest_image_size_mismatch` | Verify the local base file matches the catalog checksum/size (`bin/skywriter-image verify`); re-register metadata if the image was replaced. |
| `path_not_allowed` / `guest_image_source_unavailable` | The reference host agent requires a local catalog `path` under `--image-dir` or its state dir; URLs/registry sources must be fetched/prepared locally first. |
| Console/volume snapshot/Ceph/OVN errors | Expected: those data-plane features are outside the MVP and return `provider_operation_unsupported`/clear failures; they remain stage 2/full external service work. |

## Boundaries and next steps

- Stage 1 core + local mock remains the dependency-free default; existing single-node installations/tests are unchanged.
- Stage 1.5 adds a **reference** Python control/host-agent for one KVM host. The services are intentionally small and synchronous; they are not a production control plane, have no durable workflow engine, queue, HA, multi-site autonomy, PKI/enrollment lifecycle or self-healing.
- Real Ceph/RBD, OVN/OVS, PXE/Redfish, console gateway and real external execution of HA, live migration, rolling upgrades, DR, observability and billing remain outside core; milestone 14 #100–#119 stage 2 contracts/closure — including CMDB correlation #118, guest image/cloud-init provisioning #119 and end-to-end mock/demo/docs closure #112 — are implemented in core/reference scope. The MVP is the working baseline those slices build on.
