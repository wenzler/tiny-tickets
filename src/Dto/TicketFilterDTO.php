<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Backend-neutral query object for listing or aggregating incidents. The
 * service layer translates the caller's permissions into `scope`,
 * `userId`, `userEmail` and `groupIds`; the repository only applies them.
 */
final class TicketFilterDTO
{
    /**
     * @param string[] $groupIds
     */
    public function __construct(
        public string $tenantId,
        public string $scope = 'all', // all | agent | own
        public ?string $userId = null,
        public ?string $userEmail = null,
        public array $groupIds = [],
        public ?string $status = null,
        public ?string $priority = null,
        public ?string $category = null,
        public ?string $groupId = null,
        public ?string $assetId = null,
        public ?string $assigneeId = null,
        public bool $unassigned = false,
        public bool $majorIncident = false,
        public ?string $search = null,
        public string $sort = 'updatedAt',
        public string $order = 'desc',
        /** @var string[] */
        public array $assetScopeIds = [],
        public ?string $reportedById = null,
        public string $archiveScope = 'exclude',
        /** @var string[] */
        public array $statuses = [],
        /** @var string[] */
        public array $filterGroupIds = [],
        /** Normalized UTC lower/upper created-at bounds for scoped history/archive searches. */
        public ?string $dateFrom = null,
        public ?string $dateTo = null,
        /** Default active-term recency lower bound (createdAt UTC) computed by the service. */
        public ?string $searchSince = null,
        /** True for exact reference/id lookups, which are indexed across active and archive records. */
        public bool $exactLookup = false,
    ) {
    }
}
