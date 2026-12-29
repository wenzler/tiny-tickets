<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/** Resolved team relationships for one actor in a tenant/active-team context. */
final class TeamContextDTO
{
    /**
     * @param string[] $memberTeamIds active teams the actor belongs to
     * @param string[] $managerTeamIds teams the actor manages directly
     * @param string[] $deputyTeamIds teams where the actor is a deputy
     * @param string[] $managedTeamIds direct manager + deputy teams
     * @param string[] $managedSubtreeIds managed/deputy teams plus active descendants
     * @param string[] $teamSubtreeIds subtrees rooted at the actor's member/manager/deputy teams
     * @param string[] $teamIds all teams related to the actor (member/manager/deputy)
     */
    public function __construct(
        public readonly string $tenantId,
        public readonly ?string $userId,
        public readonly ?string $activeTeamId = null,
        public readonly array $memberTeamIds = [],
        public readonly array $managerTeamIds = [],
        public readonly array $deputyTeamIds = [],
        public readonly array $managedTeamIds = [],
        public readonly array $managedSubtreeIds = [],
        public readonly array $teamSubtreeIds = [],
        public readonly array $teamIds = [],
    ) {
    }

    public function isMemberOf(string $teamId): bool
    {
        return $teamId !== '' && in_array($teamId, $this->memberTeamIds, true);
    }

    public function isManagerOf(string $teamId): bool
    {
        return $teamId !== '' && in_array($teamId, $this->managerTeamIds, true);
    }

    public function isDeputyOf(string $teamId): bool
    {
        return $teamId !== '' && in_array($teamId, $this->deputyTeamIds, true);
    }

    /** Direct management authority (manager or deputy) for one team. */
    public function canManage(string $teamId): bool
    {
        return $teamId !== '' && in_array($teamId, $this->managedTeamIds, true);
    }

    /** Parent/manager subtree oversight bounded to managed teams and active descendants. */
    public function managesSubtree(string $teamId): bool
    {
        return $teamId !== '' && in_array($teamId, $this->managedSubtreeIds, true);
    }

    public function inActorSubtree(string $teamId): bool
    {
        return $teamId !== '' && in_array($teamId, $this->teamSubtreeIds, true);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'tenantId' => $this->tenantId,
            'userId' => $this->userId,
            'activeTeamId' => $this->activeTeamId,
            'memberTeamIds' => $this->memberTeamIds,
            'managerTeamIds' => $this->managerTeamIds,
            'deputyTeamIds' => $this->deputyTeamIds,
            'managedTeamIds' => $this->managedTeamIds,
            'managedSubtreeIds' => $this->managedSubtreeIds,
            'teamSubtreeIds' => $this->teamSubtreeIds,
            'teamIds' => $this->teamIds,
        ];
    }
}
