<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * The outcome of evaluating routing rules for one incident.
 */
final class RoutingDecisionDTO
{
    public function __construct(
        public string $ruleId,
        public string $ruleName,
        public string $groupId,
        public ?string $assigneeId,
        public string $strategy,
        public string $explanation,
    ) {
    }
}
