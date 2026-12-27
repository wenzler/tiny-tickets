# Skywriter stage 1.5 reference services

Minimal reference implementation for the functional single-site KVM MVP. These
are **separate external workloads** (Python 3 standard library only) and are
never loaded into the dependency-free Tiny Tickets core runtime.

- `control.py` (`skywriter-control`): implements Tiny Tickets provider API v1
  (`/api/v1/healthz`, `/api/v1/capabilities`, `/api/v1/desired`,
  `/api/v1/observed`, `/api/v1/operations`, `/api/v1/operations/{id}/cancel`),
  atomic JSON state, idempotency replay/conflict, synchronous operation dispatch
  to one host agent and metadata-only storage/network/template operations.
- `host_agent.py` (`skywriter-host-agent`): one KVM/libvirt host. Supports host
  discovery/enroll/provision/sync/retire and VM create/define/update/start/stop/
  restart/delete/simple clone. `--backend libvirt` uses safe argument-array
  `virsh`/`qemu-img` commands; `--backend fake` persists deterministic state for
  tests/demo and is not real virtualization. Optional lab boot flags
  `--memory-mib`, `--kernel`, `--initrd` and `--cmdline` allow tiny direct-kernel
  BusyBox initramfs VMs (e.g. 96 MiB) for local MVP testing.
- `common.py`: shared JSON state, HTTP/HTTPS server/client, auth and error
  helpers.
- `Dockerfile`: `control` and `agent` targets (non-root UID 65532, no
  third-party packages).

Quick start, prerequisites, Compose/systemd usage and troubleshooting are in
[`docs/skywriter-getting-started.md`](../../docs/skywriter-getting-started.md).
`bin/skywriter-kvm-demo` automates the same-host demo (preflight checks,
local Tiny Tickets tenant, certs, services, metadata resources and tiny BusyBox
VM) or remote-core API mode with API-token setup guidance; use
`bin/skywriter-kvm-demo --help` and `--check-only` on the KVM host.
Run service tests with `npm run test:skywriter-mvp` (or
`python3 -m unittest discover -s services/skywriter/tests -p 'test_*.py'`).

The MVP is single-site, synchronous and metadata-only for storage/network
records. Ceph/RBD, OVN/OVS, PXE/Redfish, console streaming, host reimage, live
migration, HA/fencing, rolling upgrades, self-healing, DR, production PKI
lifecycle and billing are explicitly outside stage 1.5 (milestone 14,
#100–#112).
