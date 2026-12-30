<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\CapabilityAssignmentDTO;
use TinyTickets\Model\EvaluationContext;

/**
 * An app runtime provider may contribute additional scoped capability
 * assignments derived from app-domain records (for example project ACL rows).
 * Contributions are merged with framework role-pack/user assignments; they do
 * not bypass capability/scope/actor-kind enforcement.
 */
interface CapabilityAssignmentContributorInterface
{
    public function appId(): string;

    /** @return array<int, CapabilityAssignmentDTO|array<string,mixed>> */
    public function capabilityAssignments(EvaluationContext $context): array;
}
