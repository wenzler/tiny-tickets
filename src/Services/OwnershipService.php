<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\TeamContextDTO;
use TinyTickets\Support\ResourceOwnership;

/**
 * Kernel ownership/team-manager/team-member/consuming-team predicates over the
 * universal ownerId/ownerTeamId/sharedWith metadata convention. Tenant and
 * platform scopes are checked before any ownership relation; consuming teams
 * only consume explicitly shared capabilities and never manage or transfer.
 */
final class OwnershipService
{
    public const CONSUME_OPERATIONS = ['read', 'list', 'view', 'use', 'consume', 'download', 'reference', 'export'];

    public function __construct(private readonly TeamHierarchyService $teams)
    {
    }

    public function teams(): TeamHierarchyService
    {
        return $this->teams;
    }

    /** @param array<string,mixed>|object $resource @return array<string,mixed> */
    public function resourceArray(array|object $resource): array
    {
        if (is_array($resource)) {
            return $resource;
        }
        if (method_exists($resource, 'toArray')) {
            $array = $resource->toArray();
            return is_array($array) ? $array : [];
        }
        return get_object_vars($resource);
    }

    /** @param array<string,mixed>|object $resource */
    public function ownerId(array|object $resource): ?string
    {
        return ResourceOwnership::ownerId($this->resourceArray($resource));
    }

    /** @param array<string,mixed>|object $resource */
    public function ownerTeamId(array|object $resource): ?string
    {
        return ResourceOwnership::ownerTeamId($this->resourceArray($resource));
    }

    /** @param array<string,mixed>|object $resource @return string[] */
    public function sharedTeams(array|object $resource, ?string $capability = null): array
    {
        return ResourceOwnership::sharedTeams($this->resourceArray($resource), $capability);
    }

    /** @param array<string,mixed>|object $resource */
    public function shareAllows(array|object $resource, string $teamId, ?string $capability = null): bool
    {
        return ResourceOwnership::shareAllows($this->resourceArray($resource), $teamId, $capability);
    }

    /** @param array<string,mixed>|object $resource */
    public function isResourceOwner(AuthContextDTO $ctx, array|object $resource): bool
    {
        $data = $this->resourceArray($resource);
        if (!$this->scopeReadable($ctx, $data)) {
            return false;
        }
        $ownerId = ResourceOwnership::ownerId($data);
        return $ownerId !== null && $ctx->user !== null && $ownerId === $ctx->user->id;
    }

    /** @param array<string,mixed>|object $resource */
    public function isOwningTeamManager(AuthContextDTO $ctx, array|object $resource, ?TeamContextDTO $tc = null, bool $includeSubtree = false): bool
    {
        $data = $this->resourceArray($resource);
        if (!$this->scopeReadable($ctx, $data)) {
            return false;
        }
        $ownerTeamId = ResourceOwnership::ownerTeamId($data);
        if ($ownerTeamId === null) {
            return false;
        }
        $tc ??= $this->teams->contextFor($ctx);
        return $tc->canManage($ownerTeamId) || ($includeSubtree && $tc->managesSubtree($ownerTeamId));
    }

    /** @param array<string,mixed>|object $resource */
    public function isOwningTeamMember(AuthContextDTO $ctx, array|object $resource, ?TeamContextDTO $tc = null): bool
    {
        $data = $this->resourceArray($resource);
        if (!$this->scopeReadable($ctx, $data)) {
            return false;
        }
        $ownerTeamId = ResourceOwnership::ownerTeamId($data);
        if ($ownerTeamId === null) {
            return false;
        }
        $tc ??= $this->teams->contextFor($ctx);
        return $tc->isMemberOf($ownerTeamId);
    }

    /** @param array<string,mixed>|object $resource */
    public function isConsumingTeamMember(AuthContextDTO $ctx, array|object $resource, ?string $capability = null, ?TeamContextDTO $tc = null): bool
    {
        $data = $this->resourceArray($resource);
        if (!$this->scopeReadable($ctx, $data)) {
            return false;
        }
        $tc ??= $this->teams->contextFor($ctx);
        foreach ($tc->memberTeamIds as $teamId) {
            if (ResourceOwnership::shareAllows($data, $teamId, $capability)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,mixed>|object $resource */
    public function canManage(AuthContextDTO $ctx, array|object $resource, ?TeamContextDTO $tc = null, bool $includeSubtree = false): bool
    {
        $data = $this->resourceArray($resource);
        if (!$this->scopeReadable($ctx, $data)) {
            return false;
        }
        if ($this->isResourceOwner($ctx, $data)) {
            return true;
        }
        return $this->isOwningTeamManager($ctx, $data, $tc, $includeSubtree);
    }

    /** @param array<string,mixed>|object $resource */
    public function canConsume(AuthContextDTO $ctx, array|object $resource, ?string $capability = null, ?TeamContextDTO $tc = null): bool
    {
        $data = $this->resourceArray($resource);
        if (!$this->scopeReadable($ctx, $data)) {
            return false;
        }
        $tc ??= $this->teams->contextFor($ctx);
        if ($this->canManage($ctx, $data, $tc, false)) {
            return true;
        }
        if ($this->isOwningTeamMember($ctx, $data, $tc)) {
            return true;
        }
        return $this->isConsumingTeamMember($ctx, $data, $capability, $tc);
    }

    /** @param array<string,mixed>|object $resource */
    public function canTransferOwnership(AuthContextDTO $ctx, array|object $resource, ?TeamContextDTO $tc = null): bool
    {
        $data = $this->resourceArray($resource);
        if (!$this->scopeReadable($ctx, $data)) {
            return false;
        }
        return $this->canManage($ctx, $data, $tc, false);
    }

    /** @param array<string,mixed>|object $resource */
    public function canShare(AuthContextDTO $ctx, array|object $resource, ?TeamContextDTO $tc = null): bool
    {
        return $this->canManage($ctx, $resource, $tc, false);
    }

    public function isConsumeOperation(string $operation): bool
    {
        return in_array(strtolower(trim($operation)), self::CONSUME_OPERATIONS, true);
    }

    /**
     * @param array<string,mixed> $resource
     */
    private function scopeReadable(AuthContextDTO $ctx, array $resource): bool
    {
        $tenantId = $resource['tenantId'] ?? null;
        if (is_string($tenantId) && trim($tenantId) !== '' && $tenantId !== $ctx->tenant->id) {
            return false;
        }
        if (($resource['scope'] ?? null) === 'platform' && !$ctx->isPlatformAdmin()) {
            return false;
        }
        if (($resource['scope'] ?? null) === 'platform' && $ctx->isActorless()) {
            return false;
        }
        return true;
    }
}
