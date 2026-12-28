# Skywriter host-agent systemd thin-package reference

`deploy/systemd/skywriter-host-agent.service` is a reference hardened
systemd unit for running the reference Python host agent directly on a KVM
host (the thin-package / no-container alternative to the Compose `host`
profile). It is deployment documentation, not an installer, and it starts no
service from Tiny Tickets core.

## Container vs systemd/thin-agent trade-offs

| Concern | Container (`deploy/compose/skywriter/compose.yaml` `host` profile) | systemd thin package |
| --- | --- | --- |
| Packaging | OCI image, immutable root filesystem, read-only container root, `cap_drop: ALL` plus minimal adds | Host Python package/binary under `/opt/skywriter`, systemd hardening directives, dedicated `skywriter` user/group |
| Host access | Explicit `/dev/kvm`, `/run/libvirt`, `/var/lib/libvirt`, `/etc/ceph:ro`, `/run/ovs` mounts; never `privileged: true` | Explicit `DeviceAllow=/dev/kvm rw`, `SupplementaryGroups=libvirt`, `ReadWritePaths=/var/lib/skywriter /var/lib/libvirt /run/libvirt`; no blanket filesystem access |
| Secret injection | Read-only secret file mounted by the orchestrator, never in the image or Compose env | External mode-0600 file referenced by `SKYWRITER_HOST_AGENT_TOKEN_FILE`; loaded from `/etc/skywriter/` root-owned configuration |
| Network | `network_mode: host` or private interface with firewall policy; no core bearer token | Loopback/private bind (`127.0.0.1:9100` default) or explicit private interface; core data directories are never mounted or readable |
| Operational trade-off | Easier image rollback, but needs a working container runtime and explicit device/cgroup grants on the KVM host | Fewer runtime layers and simpler device/socket access, but package updates, unit hardening drift and host OS security patches are the operator's responsibility |

## Unit hardening contract

The reference unit runs as the dedicated non-root `skywriter` user/group with
`NoNewPrivileges=true`, `ProtectSystem=strict`, `ProtectHome=true`,
`PrivateTmp=true`, `PrivateMounts=true`, kernel/control-group protections,
`CapabilityBoundingSet=` (empty), `RestrictNamespaces=true`,
`LockPersonality=true`, `RestrictSUIDSGID=true`, `RestrictRealtime=true`,
`RemoveIPC=true`, `UMask=0077`, and an allowlist of `/dev/kvm`. Only
`/var/lib/skywriter`, `/var/lib/libvirt` and `/run/libvirt` are writable.
The unit must never run as `root`, use `CapabilityBoundingSet=CAP_*`, mount
or reference the Tiny Tickets core data directory (`/var/lib/tiny-tickets`,
`../data`, `tiny-tickets-data`), or contain literal tokens/private keys.
`deploy/systemd/skywriter-host-agent.env.example` contains non-secret
defaults only; keep real credentials in an external mode-0600 file injected
outside Tiny Tickets.

## Install outline (operator-managed)

1. Create the `skywriter` system user/group and add it to the host's
   `libvirt` group; install the reference agent under `/opt/skywriter`.
2. Copy the unit to `/etc/systemd/system/skywriter-host-agent.service`,
   review `ReadWritePaths`/`DeviceAllow` for your storage/OVN/Ceph layout, and
   keep `/etc/skywriter/host-agent.env` root-owned with non-secret overrides.
3. Provision the external token file (for example
   `/etc/skywriter/host-agent-token`) with root:skywriter ownership and mode
   `0600`; never place its value in the unit, env example, git or Tiny
   Tickets.
4. Run `systemd-analyze verify`/`systemctl daemon-reload` and
   `systemctl enable --now skywriter-host-agent.service`, then verify the
   agent health through the provider callback path. Tiny Tickets core never
   executes this unit or talks to hosts directly.

## Threat model notes

- The host agent is a host-local privileged helper limited to KVM/libvirt
  operations; compromise grants control of guests on that host, not of Tiny
  Tickets core data, tenant databases or core auth tokens.
- Keep `/var/lib/skywriter`, VM disks and libvirt sockets inaccessible to
  unprivileged host users; do not widen `ProtectSystem` or add broad
  capabilities for convenience.
- Token/certificate rotation and revocation are tracked as metadata-only
  identity records in Tiny Tickets (#109); real credential issuance stays
  with the external PKI/vault/provider.
- `bin/skywriter-compose-check --static-only` statically validates this
  systemd contract, the env example, and the Compose container threat model.
