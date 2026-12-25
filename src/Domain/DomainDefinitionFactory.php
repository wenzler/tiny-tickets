<?php

declare(strict_types=1);

namespace TinyTickets\Domain;

use TinyTickets\Services\DomainEventPipeline;

/** Small helpers for declaring app domain events, notification and audit projections. */
final class DomainDefinitionFactory
{
    public static function event(string $appId, string $type, string $entityType = '', ?string $entityIdKey = null, ?string $referenceKey = null, ?\Closure $sanitizer = null): DomainEventDefinition
    {
        return new DomainEventDefinition(
            appId: $appId,
            type: $type,
            version: 1,
            entityType: $entityType,
            entityIdKey: $entityIdKey,
            referenceKey: $referenceKey,
            sanitizer: $sanitizer,
        );
    }

    public static function notification(string $appId, string $type): NotificationDefinition
    {
        return new NotificationDefinition(
            id: 'notify.' . $appId . '.' . $type,
            appId: $appId,
            type: $type,
            recipients: ['kind' => 'context', 'path' => 'recipientIds'],
            entityType: '{entityType}',
            entityId: '{entityId}',
            reference: '{reference}',
            actionHref: '{actionHref}',
            params: static fn (\TinyTickets\Dto\AuthContextDTO $ctx, array $data, DomainEventPipeline $pipeline): array => is_array($data['params'] ?? null) ? $data['params'] : [],
            dedupeKey: '{dedupeKey}',
        );
    }

    /** @param string[] $appIds @return array<int, NotificationDefinition> */
    public static function notificationsForApps(array $appIds, string $type): array
    {
        $out = [];
        foreach ($appIds as $appId) {
            $out[] = self::notification($appId, $type);
        }
        return $out;
    }

    /** @param string[] $detailKeys */
    public static function audit(string $appId, string $eventType, string $entityType, string $entityIdKey, string $referenceKey, array $detailKeys = [], string $outcome = 'success'): AuditProjectionDefinition
    {
        return new AuditProjectionDefinition(
            id: 'audit.' . $appId . '.' . $eventType,
            appId: $appId,
            eventType: $eventType,
            action: $eventType,
            summary: static function (\TinyTickets\Dto\AuthContextDTO $ctx, array $data) use ($eventType, $referenceKey): string {
                $reference = trim((string) ($data[$referenceKey] ?? $data['reference'] ?? ''));
                return trim($eventType . ($reference !== '' ? ' ' . $reference : ''));
            },
            targetType: $entityType,
            targetId: '{' . $entityIdKey . '}',
            targetLabel: '{' . $referenceKey . '}',
            details: static function (\TinyTickets\Dto\AuthContextDTO $ctx, array $data) use ($detailKeys): array {
                $out = [];
                foreach ($detailKeys as $key) {
                    if (array_key_exists($key, $data)) {
                        $out[$key] = $data[$key];
                    }
                }
                return $out;
            },
            outcome: $outcome,
        );
    }
}
