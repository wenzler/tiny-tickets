# Domain events, notifications and audit projections

Milestone 11 (#85) adds a declarative in-process domain event pipeline on top of the existing tenant app-event outbox (`AppEventService`), in-app notification inbox (`UserNotificationService`) and audit stores. Apps declare event/notification/audit definitions once; domain services publish one typed event or call `notify()` with a stable notification type, and core handles sanitisation, recipient resolution, dedupe, caps, actorless attribution, read-only behaviour and audit projection writes.

## Authoring contract

Providers may return definition objects from `domainEvents()` (or register them at runtime with `$app->domainEvents->registerDefinitions([...])` / `registerEvent()` / `registerNotification()` / `registerAudit()`):

- `TinyTickets\Domain\DomainEventDefinition` - producer `appId`, event `type`, `version`, optional entity shape (`entityType`, `entityIdKey`, `referenceKey`), optional payload sanitizer closure. Published events keep the existing `AppEventService` outbox/webhook payload shape with `version`, `entity`, `actor` and sanitised `payload`.
- `TinyTickets\Domain\NotificationDefinition` - stable notification type key, optional triggering `eventType`, declarative `recipients` (spec or closure), entity/reference/action-href templates, params template/closure, dedupe key template, optional `dispatch` closure for multi-variant/step notifications. Recipient specs support `user`/`users`/`assignee`/`owner`/`requester` path lookups, `role`, `group`/`queue` membership (with optional permission/exclusion filters), explicit context/payload paths and approval step/ordered approvers.
- `TinyTickets\Domain\AuditProjectionDefinition` - event type, action/summary/outcome/target/details templates or closures. Rows are stored in tenant `domain_audit.json` with bounded history and deduplicated by event id + projection id, and exposed to the unified Governance audit ledger through `DomainEventAuditSource` (`source=domain_events`).

Example:

```php
$app->domainEvents->registerDefinitions([
    new DomainEventDefinition('my_app', 'widget.created', 1, 'widget', 'widgetId', 'reference'),
    new NotificationDefinition(
        id: 'my_app.widget.created.notify',
        appId: 'my_app',
        type: 'widget_created',
        eventType: 'widget.created',
        recipients: ['kind' => 'owner', 'path' => 'ownerId'],
        entityType: 'widget',
        entityId: '{widgetId}',
        reference: '{reference}',
        actionHref: '#/widgets/{widgetId}',
        params: ['reference' => '{reference}'],
        dedupeKey: 'widget.created:{widgetId}',
    ),
    new AuditProjectionDefinition(
        id: 'my_app.widget.created.audit',
        appId: 'my_app',
        eventType: 'widget.created',
        action: 'widget.created',
        summary: 'Widget {reference} created',
        targetType: 'widget',
        targetId: '{widgetId}',
        targetLabel: '{reference}',
    ),
]);
$app->domainEvents->publish($ctx, 'my_app', 'widget.created', ['widgetId' => $widgetId, 'reference' => $reference, 'ownerId' => $ownerId]);
```

## Sanitisation and safety

- Event payloads and notification/audit params are recursively filtered to drop secret/token/password/hash/credential keys and internal body/note/content fields; strings are bounded and action hrefs must be in-app `#/...` routes.
- `UserNotificationService` remains the single writer for `user_notifications.json`; it keeps per-user history capped at 200 and deduplicates by `dedupeKey`.
- Actorless provider principals (`actorType=app`) publish without a user row: event/audit records carry `actorType: app`, `actorless: true` and `actorId: null`; notifications never fabricate a user actor id.
- Read-only deployments skip event publication, notification projections and audit writes.
- Existing DTO timelines and domain-specific audit stores remain unchanged; declarative projections are additive and surfaced by the Governance ledger source registry.

## Migrated call sites

- Shared tasks: task create/update assignment/due notifications and `task.created`/`task.updated`/`task.assigned`/`task.due` events + audit.
- Shared approvals: pending/ordered/delegated/decided/cancelled/expired notifications and `approval.created`/`approval.decided`/`approval.delegated`/`approval.cancelled`/`approval.expired` events + audit.
- Tiny Tickets incidents: assignment/queue/status/reply notifications and ticket create/update/comment events + audit; internal notes never enter payloads/params.
- Service requests / Work Plaza: request submitted/follow-up/action/decision events + audit, approval/decision/status notifications.
- Sale Sail offers: submitted/approved/changes-requested events + audit and approver/submitter notifications.
- Skywriter governance: site/host/storage/network/VM/template/ISO/console/usage/approval/lease/plan lifecycle events + audit projections (`operation.requested|approved|leased|running|succeeded|failed|cancelled`, `approval.requested|decided`, `lease.acquired|renewed|released|expired`, `console_session.*`, `virtual_machine.*`, `storage_*`, `network*`, `quota.*`, `ip_allocation.*`, `plan.requested|planned|approval_requested|approved|leased|running|paused|resumed|retried|succeeded|failed|cancelled|rolling_back|rolled_back`, `plan.step_running|succeeded|failed|compensating|compensated|cancelled|updated`); payloads exclude raw lease/console tokens and secrets; secret-reference metadata events `secret_ref.created|updated|deactivated` carry only id/name/provider/purpose/scope/active/rotation/expiry and never locator paths/keys or secret values. Usage/quota events `usage.recorded`, `usage.rolled_up`, `quota.threshold_reached` and `provider.usage_received` carry only safe counters/metrics/periods/quantities/quota limits (no secret values, record metadata or raw host logs). Plan lifecycle changes notify the requester through the existing in-app notification inbox (`skywriter_plan_updated`) and shared approval notifications. Site-cell and signed-snapshot events `site_cell.created|updated|enrolled|rotated|revoked|heartbeat|status_changed|autonomy_changed|synced|relay_acknowledged` and `site.snapshot_generated|superseded|verified` carry only safe identifiers, status/topology counts, digest/generation metadata and no key material, secrets or raw host logs. Control-plane HA/fencing events `control_plane.leader_changed|failover_completed|readiness_changed|fenced|unfenced|callback_rejected|stale_callback_rejected` and `site.fenced|site.unfenced|host.fenced|host.unfenced` carry only cluster/leader/epoch/quorum/readiness/fencing metadata and safe rejection reasons; lease tokens, credentials and secret values are never included. Host maintenance/migration events `host.drained|host.evacuated|host.resumed|host.replaced`, `cluster.rebalanced` and `virtual_machine.migration_started|virtual_machine.migrated|virtual_machine.evacuated|virtual_machine.migration_failed` carry only safe host/VM/cluster/site identifiers, migration mode/state, replacement/fencing references and drain/maintenance-window metadata; no credentials, tokens, raw host logs or CMDB-owned custom fields are included. Backup/replication/disaster-recovery events `backup_policy.created|updated|deleted`, `replication_policy.created|updated|deleted|synced`, `restore_point.created|verified|failed`, `recovery_plan.created|updated|deleted`, `recovery.run_requested|approved|completed|failed`, `recovery.drill_completed|drill_failed`, `recovery.failover_completed|failback_completed|restore_completed` and `recovery.fencing_applied` carry only safe policy/restore-point/plan/run/scope/site/status/RPO-RTO/checksum/fencing metadata (no secret values, credentials, raw backup payloads or host logs). Rollout events `rollout.created|approval_requested|approved|started|batch_started|batch_completed|batch_failed|paused|resumed|aborted|completed|failed|rolled_back|rollback_failed|deleted` carry only safe rollout/source/strategy/status/site/plan/batch/host-count/error metadata (no secrets, credentials, raw host logs or command output). Self-healing policy/action events `healing.policy_created|updated|paused|resumed|deleted`, `healing.kill_switch_changed`, `healing.evaluated`, `healing.action_proposed`, `healing.action_executed`, `healing.suppressed` and `healing.escalated` carry only safe policy/action/resource/trigger/action/status/reason/attempt/evaluation/plan/operation/approval/incident metadata and summary counts; no secrets, raw logs, command output or external control-plane credentials are included. Host ILA metadata events `host.ila_resolution_requested`, `host.ila_resolved` and `host.ila_resolution_failed` carry only host/site/ILA id, safe display label, resolution timestamp, operation id and bounded failure reason; provider ILA payload secrets/raw responses are never persisted or audited. CMDB correlation events `cmdb.linked|synced|conflict|decommissioned|unlinked` carry only safe link ids, scope/sync mode/status, resource type/id/name, CI id/number/name/type/lifecycle snapshot, provenance and safe error code (sourceSystem=skywriter); no secrets, credentials, raw logs or CMDB-owned custom fields are included. Guest image events `guest_image.created|updated|deleted` carry only safe guest-image identifiers/name/scope/distro/version/release/architecture/format/status/capability metadata; no image binaries, credentials, source tokens, private keys, plaintext console passwords or password hashes are included. Observability/alert events `alert_rule.created|updated|deleted`, `alert.opened|acknowledged|suppressed|resolved|escalated` carry only safe rule/alert/scope/site/resource/metric/comparator/threshold/value/severity/status/summary/incident/task/plan/CI/service metadata and suppression/resolution reasons; no raw metrics, secrets, credentials, raw logs or notification payloads are included. Enrollment/identity/deployment events `enrollment.created|claimed|rotated|revoked`, `identity.credential_issued|rotated|revoked`, `console_signing_key.rotated|revoked` and `deployment_mode.changed` carry only safe target/site/certificate serial/fingerprint/subject/issuer/date/secretRefId/keyRef/keyId/keyVersion/rotationSerial/status/reason/enrollmentId/tokenPrefix metadata; raw enrollment tokens/token hashes, private keys, secret values and raw host logs are never included. Billing events `rate_card.created|updated|approval_requested|approved|rejected|deleted`, `billing_account.created|updated|deleted`, `invoice.draft_created|approval_requested|approved|rejected|exported|voided` and `billing.period_closed` carry only safe rate-card/billing-account/invoice identifiers, period/currency/snapshot/line-count/status/external-ref metadata; payment credentials, secrets, raw logs and charge execution never appear.
