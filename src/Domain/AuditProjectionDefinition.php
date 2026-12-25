<?php

declare(strict_types=1);

namespace TinyTickets\Domain;

/** Declarative audit projection for a domain event. */
final class AuditProjectionDefinition
{
    /**
     * @param string|callable(AuthContextDTO,array<string,mixed>,array<string,mixed>):mixed $action
     * @param string|callable $summary
     * @param string|callable $targetType
     * @param string|callable $targetId
     * @param string|callable $targetLabel
     * @param array<string,mixed>|callable $details
     * @param string|callable $outcome
     */
    public function __construct(
        public readonly string $id,
        public readonly string $appId,
        public readonly string $eventType,
        public readonly mixed $action,
        public readonly mixed $summary,
        public readonly mixed $targetType = '',
        public readonly mixed $targetId = '',
        public readonly mixed $targetLabel = '',
        public readonly mixed $details = [],
        public readonly mixed $outcome = 'info',
        public readonly ?\Closure $condition = null,
    ) {
    }
}
