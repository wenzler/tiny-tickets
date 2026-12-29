<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\CapabilityAssignmentDTO;
use TinyTickets\Model\RoleDefinition;

/**
 * Optional app-owned role execution hook. Resolvers may narrow the
 * capabilities declared by a role for a principal/context; the framework
 * rejects undeclared capabilities and any capability outside the role ceiling.
 */
interface CapabilityRoleResolverInterface
{
    /** App namespace (for app:<id>: roles) or core for core roles. */
    public function appId(): string;

    /**
     * @param array<string,mixed> $context
     * @return string[] capability ids active for this assignment/context
     */
    public function resolveCapabilities(
        CapabilityAssignmentDTO $assignment,
        RoleDefinition $role,
        AuthContextDTO $ctx,
        array $context = [],
    ): array;
}
