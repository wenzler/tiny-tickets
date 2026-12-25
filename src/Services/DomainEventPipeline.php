<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Domain\AuditProjectionDefinition;
use TinyTickets\Domain\DomainEventDefinition;
use TinyTickets\Domain\DomainEventSanitizer;
use TinyTickets\Domain\NotificationDefinition;
use TinyTickets\Dto\ApprovalDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\ItsmConfig;

/**
 * Core domain event publisher with declarative notification and audit
 * projections. Services publish one event or call notify with a stable type;
 * core owns payload sanitisation, recipient resolution, dedupe, bounded output,
 * actorless attribution, read-only behaviour and audit sink writes.
 */
final class DomainEventPipeline
{
    /** @var array<string, DomainEventDefinition> */
    private array $events = [];
    /** @var array<string, NotificationDefinition[]> */
    private array $notificationsByEvent = [];
    /** @var array<string, NotificationDefinition[]> */
    private array $notificationsByType = [];
    /** @var array<string, AuditProjectionDefinition[]> */
    private array $auditsByEvent = [];

    public function __construct(
        private readonly AppEventService $appEvents,
        private readonly UserNotificationService $notifications,
        private readonly DomainAuditService $audit,
        private readonly UserRepositoryInterface $users,
        private readonly ItsmConfig $config,
        private readonly bool $readOnly = false,
    ) {
    }

    /** @param array<int, object> $definitions */
    public function registerDefinitions(array $definitions): void
    {
        foreach ($definitions as $definition) {
            if ($definition instanceof DomainEventDefinition) {
                $this->registerEvent($definition);
            } elseif ($definition instanceof NotificationDefinition) {
                $this->registerNotification($definition);
            } elseif ($definition instanceof AuditProjectionDefinition) {
                $this->registerAudit($definition);
            } else {
                throw new RuntimeException('Invalid domain event definition: ' . get_debug_type($definition));
            }
        }
    }

    public function registerEvent(DomainEventDefinition $definition): void
    {
        $key = $this->key($definition->appId, $definition->type);
        if (isset($this->events[$key])) {
            throw new RuntimeException('Duplicate domain event definition: ' . $key);
        }
        $this->events[$key] = $definition;
    }

    public function registerNotification(NotificationDefinition $definition): void
    {
        $this->notificationsByType[$this->key($definition->appId, $definition->type)][] = $definition;
        if ($definition->eventType !== null && $definition->eventType !== '') {
            $this->notificationsByEvent[$this->key($definition->appId, $definition->eventType)][] = $definition;
        }
    }

    public function registerAudit(AuditProjectionDefinition $definition): void
    {
        $this->auditsByEvent[$this->key($definition->appId, $definition->eventType)][] = $definition;
    }

    public function eventDefinition(string $appId, string $type): ?DomainEventDefinition
    {
        return $this->events[$this->key($appId, $type)] ?? null;
    }

    /** @return NotificationDefinition[] */
    public function notificationDefinitions(string $appId, string $type): array
    {
        return $this->notificationsByType[$this->key($appId, $type)] ?? [];
    }

    /** @return AuditProjectionDefinition[] */
    public function auditDefinitions(string $appId, string $eventType): array
    {
        return $this->auditsByEvent[$this->key($appId, $eventType)] ?? [];
    }

    public function notifications(): UserNotificationService
    {
        return $this->notifications;
    }

    public function auditService(): DomainAuditService
    {
        return $this->audit;
    }

    /**
     * Publish one typed domain event, write outbox/webhook event and execute
     * registered notification/audit projections.
     *
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $projectionContext safe extra data supplied to projections (not persisted in the event payload)
     * @return array<string,mixed> persisted event shape
     */
    public function publish(
        AuthContextDTO $ctx,
        string $appId,
        string $type,
        array $payload = [],
        ?string $idempotencyKey = null,
        ?string $correlationId = null,
        array $projectionContext = [],
    ): array {
        $definition = $this->eventDefinition($appId, $type);
        $safePayload = $definition !== null ? $definition->sanitize($payload) : DomainEventSanitizer::sanitizePayload($payload);
        $entity = $definition?->entity($safePayload);
        $actorless = $ctx->isActorless();
        $actorId = $actorless ? null : $ctx->actorId();
        $actorName = $ctx->actorName();
        $actorType = $actorless ? 'app' : $ctx->actorKind();
        if ($this->readOnly) {
            return [];
        }
        $event = $this->appEvents->emitForTenant(
            $ctx->tenant->id,
            $appId,
            $type,
            $safePayload,
            $idempotencyKey,
            $correlationId,
            $actorId,
            $actorName,
            $entity,
            'internal',
            $actorType,
            $actorless,
            $definition?->version ?? 1
        );
        $safeProjectionContext = DomainEventSanitizer::sanitizePayload($projectionContext);
        $data = array_merge($safePayload, $safeProjectionContext);
        $this->projectAudit($ctx, $appId, $type, $event, $data, $actorId, $actorName, $actorType, $actorless, $definition, $correlationId, $idempotencyKey);
        $this->projectEventNotifications($ctx, $appId, $type, $event, $data, $actorId, $actorName);
        return $event;
    }

    /**
     * Execute declarative notification definitions for an explicit stable type
     * (used by complex services that already build exact notification context).
     *
     * @param array<string,mixed> $data
     */
    public function notify(AuthContextDTO $ctx, string $appId, string $type, array $data = []): int
    {
        if ($this->readOnly) {
            return 0;
        }
        $definitions = $this->notificationDefinitions($appId, $type);
        if ($definitions === []) {
            return 0;
        }
        $actorless = $ctx->isActorless();
        $actorId = array_key_exists('_actorId', $data)
            ? (is_scalar($data['_actorId']) && trim((string) $data['_actorId']) !== '' ? trim((string) $data['_actorId']) : null)
            : ($actorless ? null : $ctx->actorId());
        $actorName = array_key_exists('_actorName', $data)
            ? (string) ($data['_actorName'] ?? '')
            : $ctx->actorName();
        $count = 0;
        foreach ($definitions as $definition) {
            $count += $this->deliverDefinition($definition, $ctx, $data, null, $actorId, $actorName);
        }
        return $count;
    }

    /**
     * Migrated approval notification helper: resolves pending/ordered approval
     * step recipients through declarative notification definitions while
     * preserving the existing stored DTO payload and dedupe key shapes.
     *
     * @param array<string,mixed> $params
     */
    public function notifyApprovalPending(
        AuthContextDTO $ctx,
        ApprovalDTO $approval,
        string $reference,
        string $actionHref,
        ?string $actorId = null,
        ?string $actorName = null,
        string $appId = 'tiny_tickets',
        array $params = [],
        string $type = 'approval_requested',
        string $dedupeSuffix = 'pending',
    ): int {
        if ($approval->status !== 'pending') {
            return 0;
        }
        return $this->notifyApprovalSteps(
            $ctx,
            $approval,
            $this->notifications->actionableApprovalSteps($approval),
            $type,
            $reference,
            $actionHref,
            $actorId,
            $actorName,
            $appId,
            $params,
            $dedupeSuffix
        );
    }

    /**
     * @param array<int,array<string,mixed>> $steps
     * @param array<string,mixed> $params
     */
    public function notifyApprovalSteps(
        AuthContextDTO $ctx,
        ApprovalDTO $approval,
        array $steps,
        string $type,
        string $reference,
        string $actionHref,
        ?string $actorId = null,
        ?string $actorName = null,
        string $appId = 'tiny_tickets',
        array $params = [],
        string $dedupeSuffix = 'pending',
    ): int {
        $total = 0;
        foreach ($steps as $step) {
            $recipients = $this->notifications->resolveApprovalStepRecipients($approval->tenantId, $step);
            if ($recipients === []) {
                continue;
            }
            $stepId = (string) ($step['id'] ?? '');
            $total += $this->notify($ctx, $appId, $type, [
                '_actorId' => $actorId,
                '_actorName' => $actorName ?? '',
                'recipientIds' => $recipients,
                'entityType' => $approval->parentType,
                'entityId' => $approval->parentId,
                'reference' => $reference,
                'actionHref' => $actionHref,
                'params' => array_merge([
                    'approvalId' => $approval->id,
                    'approvalTitle' => $approval->title,
                    'chainName' => $approval->chainName,
                    'parentType' => $approval->parentType,
                    'stepName' => (string) ($step['name'] ?? ''),
                ], $params),
                'dedupeKey' => 'approval:' . $approval->id . ':step:' . $stepId . ':' . $dedupeSuffix,
            ]);
        }
        return $total;
    }

    /** @param array<string,mixed> $event @param array<string,mixed> $data */
    private function projectAudit(
        AuthContextDTO $ctx,
        string $appId,
        string $eventType,
        array $event,
        array $data,
        ?string $actorId,
        string $actorName,
        string $actorType,
        bool $actorless,
        ?DomainEventDefinition $definition,
        ?string $correlationId,
        ?string $idempotencyKey,
    ): void {
        foreach ($this->auditDefinitions($appId, $eventType) as $projection) {
            if ($projection->condition !== null && !$this->truthy(($projection->condition)($ctx, $data, $this))) {
                continue;
            }
            $action = (string) $this->value($projection->action, $ctx, $data);
            if ($action === '') {
                continue;
            }
            $details = $this->value($projection->details, $ctx, $data);
            $details = is_array($details) ? DomainEventSanitizer::sanitizePayload($details) : [];
            $entry = [
                'id' => 'daud_' . substr(hash('sha256', $appId . '|' . $eventType . '|' . ($event['id'] ?? '') . '|' . $projection->id), 0, 20),
                'eventId' => $event['id'] ?? null,
                'appId' => $appId,
                'eventType' => $eventType,
                'version' => $definition?->version ?? 1,
                'action' => $action,
                'outcome' => (string) ($this->value($projection->outcome, $ctx, $data) ?: 'info'),
                'actorId' => $actorless ? null : $actorId,
                'actorName' => $actorName,
                'actorType' => $actorless ? 'app' : $actorType,
                'actorless' => $actorless,
                'targetType' => (string) $this->value($projection->targetType, $ctx, $data),
                'targetId' => $this->nullableString($this->value($projection->targetId, $ctx, $data)),
                'targetLabel' => (string) $this->value($projection->targetLabel, $ctx, $data),
                'summary' => (string) $this->value($projection->summary, $ctx, $data),
                'details' => $details,
                'correlationId' => $correlationId,
                'at' => Dates::now(),
            ];
            $dedupeKey = (string) ($event['id'] ?? $idempotencyKey ?? '') . ':' . $projection->id;
            $this->audit->record($ctx->tenant->id, $entry, $dedupeKey);
        }
    }

    /** @param array<string,mixed> $event @param array<string,mixed> $data */
    private function projectEventNotifications(
        AuthContextDTO $ctx,
        string $appId,
        string $eventType,
        array $event,
        array $data,
        ?string $actorId,
        string $actorName,
    ): void {
        foreach ($this->notificationsByEvent[$this->key($appId, $eventType)] ?? [] as $definition) {
            $this->deliverDefinition($definition, $ctx, $data, $event, $actorId, $actorName);
        }
    }

    /** @param array<string,mixed> $data @param array<string,mixed>|null $event */
    private function deliverDefinition(
        NotificationDefinition $definition,
        AuthContextDTO $ctx,
        array $data,
        ?array $event,
        ?string $actorId,
        string $actorName,
    ): int {
        if ($definition->condition !== null && !$this->truthy(($definition->condition)($ctx, $data, $this))) {
            return 0;
        }
        if ($definition->dispatch !== null) {
            $variants = ($definition->dispatch)($ctx, $data, $this);
            if (!is_array($variants)) {
                return 0;
            }
            if (isset($variants['recipients']) || isset($variants['payload']) || isset($variants['type'])) {
                $variants = [$variants];
            }
            $total = 0;
            foreach ($variants as $variant) {
                if (!is_array($variant)) {
                    continue;
                }
                $recipients = $this->normaliseRecipientList($variant['recipients'] ?? []);
                if ($recipients === []) {
                    continue;
                }
                $payload = is_array($variant['payload'] ?? null) ? $variant['payload'] : $variant;
                $total += $this->deliverPayload($definition, $ctx, $recipients, $payload, $data, $actorId, $actorName);
            }
            return $total;
        }
        $recipients = $this->resolveRecipients($definition->recipients, $ctx, $data);
        if ($recipients === []) {
            return 0;
        }
        $payload = [
            'type' => $definition->type,
            'entityType' => $this->value($definition->entityType, $ctx, $data),
            'entityId' => $this->value($definition->entityId, $ctx, $data),
            'reference' => $this->value($definition->reference, $ctx, $data),
            'actionHref' => $this->value($definition->actionHref, $ctx, $data),
            'params' => $this->value($definition->params, $ctx, $data),
            'dedupeKey' => $this->value($definition->dedupeKey, $ctx, $data),
        ];
        return $this->deliverPayload($definition, $ctx, $recipients, $payload, $data, $actorId, $actorName);
    }

    /**
     * @param string[] $recipients
     * @param array<string,mixed> $payload
     * @param array<string,mixed> $data
     */
    private function deliverPayload(
        NotificationDefinition $definition,
        AuthContextDTO $ctx,
        array $recipients,
        array $payload,
        array $data,
        ?string $actorId,
        string $actorName,
    ): int {
        $type = trim((string) ($payload['type'] ?? $definition->type));
        if ($type === '') {
            return 0;
        }
        if ($definition->excludeActor && $actorId !== null) {
            $recipients = array_values(array_filter($recipients, static fn (string $id): bool => $id !== $actorId));
        }
        if ($recipients === []) {
            return 0;
        }
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
        if ($payload['params'] ?? null instanceof \Closure) {
            $params = $this->value($payload['params'], $ctx, $data);
        }
        $params = DomainEventSanitizer::sanitizeNotificationParams(is_array($params) ? $params : []);
        $notificationPayload = [
            'appId' => $definition->appId,
            'type' => $type,
            'entityType' => (string) (is_scalar($payload['entityType'] ?? '') ? ($payload['entityType'] ?? '') : ''),
            'entityId' => (string) (is_scalar($payload['entityId'] ?? '') ? ($payload['entityId'] ?? '') : ''),
            'reference' => (string) (is_scalar($payload['reference'] ?? '') ? ($payload['reference'] ?? '') : ''),
            'actionHref' => DomainEventSanitizer::safeActionHref((string) (is_scalar($payload['actionHref'] ?? '') ? ($payload['actionHref'] ?? '') : '')),
            'actorId' => isset($payload['actorId']) ? ($payload['actorId'] !== '' ? (string) $payload['actorId'] : null) : $actorId,
            'actorName' => isset($payload['actorName']) ? (string) $payload['actorName'] : $actorName,
            'params' => $params,
            'dedupeKey' => (string) (is_scalar($payload['dedupeKey'] ?? '') ? ($payload['dedupeKey'] ?? '') : ''),
        ];
        unset($notificationPayload['params']['body'], $notificationPayload['params']['note'], $notificationPayload['params']['internal']);
        return $this->notifications->notifyMany($ctx->tenant->id, $recipients, $notificationPayload);
    }

    /** @param array<string,mixed> $spec @param array<string,mixed> $data @return string[] */
    private function resolveRecipients(mixed $spec, AuthContextDTO $ctx, array $data): array
    {
        if ($spec instanceof \Closure) {
            return $this->normaliseRecipientList(($spec)($ctx, $data, $this));
        }
        if (!is_array($spec)) {
            return [];
        }
        $kind = strtolower(trim((string) ($spec['kind'] ?? '')));
        if ($kind === '') {
            return $this->normaliseRecipientList($spec);
        }
        $tenantId = $ctx->tenant->id;
        if (in_array($kind, ['user', 'users', 'user_ids', 'assignee', 'owner', 'requester', 'approver', 'context', 'payload'], true)) {
            $path = (string) ($spec['path'] ?? $spec['key'] ?? $spec['id'] ?? '');
            $value = $path !== '' ? $this->readPath($data, $path) : ($spec['value'] ?? null);
            return $this->normaliseRecipientList($value);
        }
        if ($kind === 'role') {
            $role = (string) ($this->readPath($data, (string) ($spec['role'] ?? $spec['roleId'] ?? '')) ?? ($spec['roleId'] ?? ''));
            if ($role === '') {
                return [];
            }
            $ids = [];
            foreach ($this->users->forTenant($tenantId) as $user) {
                if ($user->active && !$user->apiOnly && $user->hasRole($role)) {
                    $ids[] = $user->id;
                }
            }
            return $this->filterRecipientSpec($ids, $spec, $ctx, $data);
        }
        if (in_array($kind, ['group', 'queue'], true)) {
            $groupId = (string) ($this->readPath($data, (string) ($spec['path'] ?? $spec['groupId'] ?? 'groupId')) ?? '');
            if ($groupId === '') {
                return [];
            }
            $permission = (string) ($spec['permission'] ?? '');
            $excludeRequesterEmail = (string) ($this->readPath($data, (string) ($spec['excludeRequesterEmailPath'] ?? '')) ?? '');
            $ids = [];
            foreach ($this->users->forTenant($tenantId) as $user) {
                if (!$user->active || $user->apiOnly || !$user->isMemberOf($groupId)) {
                    continue;
                }
                if ($excludeRequesterEmail !== '' && strcasecmp($user->email, $excludeRequesterEmail) === 0) {
                    continue;
                }
                if ($permission !== '') {
                    $permissions = $this->config->permissionsForRoles($user->roles);
                    if (!in_array('*', $permissions, true) && !in_array($permission, $permissions, true)) {
                        continue;
                    }
                }
                $ids[] = $user->id;
            }
            return $this->filterRecipientSpec($ids, $spec, $ctx, $data);
        }
        if (in_array($kind, ['approval_pending', 'approval_steps', 'approval_ordered', 'ordered_approvers', 'pending_approvers'], true)) {
            $approval = $data['approval'] ?? null;
            $steps = [];
            if ($approval instanceof ApprovalDTO) {
                $steps = ($kind === 'approval_ordered' || $kind === 'ordered_approvers' || $kind === 'pending_approvers')
                    ? $this->notifications->actionableApprovalSteps($approval)
                    : array_values(array_filter($approval->steps, static fn (array $s): bool => ($s['status'] ?? '') === 'pending'));
            } elseif (is_array($approval) && is_array($approval['steps'] ?? null)) {
                $steps = array_values(array_filter($approval['steps'], static fn ($s): bool => is_array($s) && ($s['status'] ?? '') === 'pending'));
            }
            $ids = [];
            foreach ($steps as $step) {
                foreach ($this->notifications->resolveApprovalStepRecipients($tenantId, $step) as $id) {
                    $ids[] = $id;
                }
            }
            return array_values(array_unique($ids));
        }
        return [];
    }

    /** @param string[] $ids @param array<string,mixed> $spec @param array<string,mixed> $data @return string[] */
    private function filterRecipientSpec(array $ids, array $spec, AuthContextDTO $ctx, array $data): array
    {
        $excludeActor = (bool) ($spec['excludeActor'] ?? false);
        $excludeIds = $excludeActor && $ctx->actorId() !== null ? [$ctx->actorId()] : [];
        if (isset($spec['excludePath'])) {
            $excludeIds = array_merge($excludeIds, $this->normaliseRecipientList($this->readPath($data, (string) $spec['excludePath'])));
        }
        return array_values(array_filter($ids, static fn (string $id): bool => !in_array($id, $excludeIds, true)));
    }

    /** @return string[] */
    private function normaliseRecipientList(mixed $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_string($value) || is_int($value)) {
            return [trim((string) $value)];
        }
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_string($item) || is_int($item)) {
                $id = trim((string) $item);
                if ($id !== '') {
                    $out[] = $id;
                }
            }
        }
        return array_values(array_unique($out));
    }

    private function value(mixed $value, AuthContextDTO $ctx, array $data): mixed
    {
        if ($value instanceof \Closure) {
            return $value($ctx, $data, $this);
        }
        if (is_string($value)) {
            return preg_replace_callback('/\{([A-Za-z0-9_.:-]+)\}/', function (array $m) use ($data): string {
                $found = $this->readPath($data, $m[1]);
                return is_scalar($found) ? (string) $found : '';
            }, $value) ?? $value;
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $key => $item) {
                $out[$key] = $this->value($item, $ctx, $data);
            }
            return $out;
        }
        return $value;
    }

    private function readPath(array $data, string $path): mixed
    {
        if ($path === '') {
            return null;
        }
        $current = $data;
        foreach (explode('.', $path) as $segment) {
            if (is_array($current) && array_key_exists($segment, $current)) {
                $current = $current[$segment];
            } else {
                return null;
            }
        }
        return $current;
    }

    private function nullableString(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);
        return $value !== '' ? $value : null;
    }

    private function truthy(mixed $value): bool
    {
        if (is_string($value)) {
            return $value !== '' && !in_array(strtolower($value), ['0', 'false', 'no', 'off'], true);
        }
        return (bool) $value;
    }

    private function key(string $appId, string $type): string
    {
        return trim($appId) . ':' . trim($type);
    }
}
