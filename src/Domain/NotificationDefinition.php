<?php

declare(strict_types=1);

namespace TinyTickets\Domain;

/**
 * Declarative notification projection for a domain event or notification type.
 * Either a full dispatch closure or declarative recipients/templates may be used.
 */
final class NotificationDefinition
{
    /**
     * @param array<string,mixed>|callable $recipients declarative recipient spec or resolver closure
     * @param mixed $entityType
     * @param mixed $entityId
     * @param mixed $reference
     * @param mixed $actionHref
     * @param array<string,mixed>|callable $params
     * @param mixed $dedupeKey
     */
    public function __construct(
        public readonly string $id,
        public readonly string $appId,
        public readonly string $type,
        public readonly ?string $eventType = null,
        public readonly mixed $recipients = [],
        public readonly mixed $entityType = '',
        public readonly mixed $entityId = '',
        public readonly mixed $reference = '',
        public readonly mixed $actionHref = '',
        public readonly mixed $params = [],
        public readonly mixed $dedupeKey = '',
        public readonly ?\Closure $condition = null,
        public readonly ?\Closure $dispatch = null,
        public readonly bool $excludeActor = true,
        public readonly array $metadata = [],
    ) {
    }
}
