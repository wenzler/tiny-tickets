<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\RecordStoreInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Dto\TicketFilterDTO;
use TinyTickets\Dto\TicketSearchResultDTO;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\JsonArchiveStore;

/**
 * JSON-file implementation of the ticket repository. Filtering, searching,
 * sorting and pagination happen here so that services and controllers work
 * with the same query object regardless of the storage backend.
 */
final class JsonTicketRepository implements TicketRepositoryInterface
{
    private const FILE = 'tickets.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];
    private const SORTABLE = ['number', 'title', 'status', 'priority', 'category', 'createdAt', 'updatedAt', 'requesterName', 'assigneeId', 'groupId'];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ItsmConfig $config,
        private readonly ?JsonArchiveStore $archive = null,
    ) {
    }

    public function search(TicketFilterDTO $filter, int $offset = 0, int $limit = 25): TicketSearchResultDTO
    {
        if ($this->store instanceof RecordStoreInterface
            && (!method_exists($this->store, 'supportsRecordStoreForTenant') || $this->store->supportsRecordStoreForTenant($filter->tenantId, 'tiny_tickets'))) {
            $result = $this->store->searchTickets(
                $filter,
                $offset,
                $limit,
                $this->config->statusIds(),
                $this->config->priorityIds(),
            );
            $items = [];
            foreach ($result['items'] as $raw) {
                if (is_array($raw)) {
                    $items[] = TicketDTO::fromArray($raw);
                }
            }
            return new TicketSearchResultDTO($items, (int) $result['total']);
        }
        $items = [];
        $sources = [];
        $archiveScope = ($filter->exactLookup && $filter->archiveScope === 'exclude') ? 'include' : $filter->archiveScope;
        if ($archiveScope !== 'only') {
            foreach ($this->rawItems($filter->tenantId) as $raw) {
                $sources[] = [$raw, false];
            }
        }
        if ($archiveScope !== 'exclude' && $this->archive !== null) {
            foreach ($this->archive->forType($filter->tenantId, 'tickets') as $raw) {
                $sources[] = [$raw, true];
            }
        }
        foreach ($sources as [$raw, $isArchived]) {
            if (!is_array($raw) || ($raw['tenantId'] ?? null) !== $filter->tenantId) {
                continue;
            }
            $ticket = TicketDTO::fromArray($raw);
            $ticket->archived = $isArchived || (bool) ($raw['archived'] ?? false);
            if ($this->matches($ticket, $filter)) {
                $items[] = $ticket;
            }
        }

        usort($items, fn (TicketDTO $a, TicketDTO $b): int => $this->compare($a, $b, $filter->sort, $filter->order));

        $total = count($items);
        $offset = max(0, $offset);
        $limit = max(0, $limit);
        $page = $limit > 0 ? array_slice($items, $offset, $limit) : [];

        return new TicketSearchResultDTO($page, $total);
    }

    /** @return TicketDTO[] all active (non-archived) tickets for a tenant */
    public function forTenant(string $tenantId): array
    {
        return $this->search(new TicketFilterDTO(tenantId: $tenantId, scope: 'all', archiveScope: 'exclude'), 0, 1_000_000)->items;
    }

    public function find(string $tenantId, string $id): ?TicketDTO
    {
        if ($this->store instanceof RecordStoreInterface
            && (!method_exists($this->store, 'supportsRecordStoreForTenant') || $this->store->supportsRecordStoreForTenant($tenantId, 'tiny_tickets'))) {
            $row = $this->store->findCollectionRow($tenantId, self::FILE, $id);
            if ($row !== null) {
                return TicketDTO::fromArray($row);
            }
            $archived = $this->store->findArchivedRow($tenantId, 'tickets', $id);
            if ($archived !== null) {
                $ticket = TicketDTO::fromArray($archived);
                $ticket->archived = true;
                return $ticket;
            }
            return null;
        }
        foreach ($this->rawItems($tenantId) as $raw) {
            if (is_array($raw) && ($raw['id'] ?? null) === $id && ($raw['tenantId'] ?? null) === $tenantId) {
                return TicketDTO::fromArray($raw);
            }
        }
        if ($this->archive !== null) {
            $found = $this->archive->find('tickets', $tenantId, $id);
            if ($found !== null) {
                $ticket = TicketDTO::fromArray($found);
                $ticket->archived = true;
                return $ticket;
            }
        }
        return null;
    }

    public function save(TicketDTO $ticket): void
    {
        if ($this->store instanceof RecordStoreInterface
            && (!method_exists($this->store, 'supportsRecordStoreForTenant') || $this->store->supportsRecordStoreForTenant($ticket->tenantId, 'tiny_tickets'))) {
            $this->store->saveCollectionRow($ticket->tenantId, self::FILE, $ticket->toArray());
            return;
        }
        $this->store->mutateTenant($ticket->tenantId, self::FILE, static function (array &$doc) use ($ticket): void {
            $doc['items'] = $doc['items'] ?? [];
            $found = false;
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $ticket->id) {
                    $doc['items'][$index] = $ticket->toArray();
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $doc['items'][] = $ticket->toArray();
            }
        }, self::DEFAULT_DOC);
    }

    public function countOpenAssignedByUser(string $tenantId): array
    {
        $active = $this->config->activeStatuses();
        $counts = [];
        foreach ($this->rawItems($tenantId) as $raw) {
            if (!is_array($raw) || ($raw['tenantId'] ?? null) !== $tenantId) {
                continue;
            }
            $assigneeId = $raw['assigneeId'] ?? null;
            if (!is_string($assigneeId) || $assigneeId === '') {
                continue;
            }
            if (!in_array($raw['status'] ?? '', $active, true)) {
                continue;
            }
            $counts[$assigneeId] = ($counts[$assigneeId] ?? 0) + 1;
        }
        return $counts;
    }

    public function assetLinkStats(string $tenantId): array
    {
        $active = $this->config->activeStatuses();
        $stats = [];
        foreach ($this->rawItems($tenantId) as $raw) {
            if (!is_array($raw) || ($raw['tenantId'] ?? null) !== $tenantId) {
                continue;
            }
            $assetIds = is_array($raw['assetIds'] ?? null) ? $raw['assetIds'] : [];
            $open = in_array($raw['status'] ?? '', $active, true);
            foreach ($assetIds as $assetId) {
                if (!is_string($assetId) || $assetId === '') {
                    continue;
                }
                if (!isset($stats[$assetId])) {
                    $stats[$assetId] = ['total' => 0, 'open' => 0];
                }
                $stats[$assetId]['total']++;
                if ($open) {
                    $stats[$assetId]['open']++;
                }
            }
        }
        return $stats;
    }

    /** @return array<int, mixed> */
    private function rawItems(string $tenantId): array
    {
        $items = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? [];
        return is_array($items) ? $items : [];
    }

    private function matches(TicketDTO $ticket, TicketFilterDTO $filter): bool
    {
        $email = strtolower((string) $filter->userEmail);
        $requesterEmail = strtolower($ticket->requester->email);

        if ($filter->scope === 'own') {
            if ($requesterEmail !== $email) {
                return false;
            }
        } elseif ($filter->scope === 'agent') {
            $byAssignee = $filter->userId !== null && $ticket->assigneeId === $filter->userId;
            $byGroup = $ticket->groupId !== null && in_array($ticket->groupId, $filter->groupIds, true);
            $byAsset = $ticket->assetIds !== [] && array_intersect($ticket->assetIds, $filter->assetScopeIds) !== [];
            $byReporter = $filter->userId !== null && $ticket->reportedById === $filter->userId;
            $byRequester = $email !== '' && $requesterEmail === $email;
            if (!$byAssignee && !$byGroup && !$byAsset && !$byReporter && !$byRequester) {
                return false;
            }
        }

        if ($filter->status !== null && $filter->status !== '' && $ticket->status !== $filter->status) {
            return false;
        }
        if ($filter->statuses !== [] && !in_array($ticket->status, $filter->statuses, true)) {
            return false;
        }
        if ($filter->filterGroupIds !== [] && ($ticket->groupId === null || !in_array($ticket->groupId, $filter->filterGroupIds, true))) {
            return false;
        }
        if ($filter->priority !== null && $filter->priority !== '' && $ticket->priority !== $filter->priority) {
            return false;
        }
        if ($filter->category !== null && $filter->category !== '' && $ticket->category !== $filter->category) {
            return false;
        }
        if ($filter->groupId !== null && $filter->groupId !== '' && $ticket->groupId !== $filter->groupId) {
            return false;
        }
        if ($filter->assetId !== null && $filter->assetId !== '' && !in_array($filter->assetId, $ticket->assetIds, true)) {
            return false;
        }
        if ($filter->assigneeId !== null && $filter->assigneeId !== '' && $ticket->assigneeId !== $filter->assigneeId) {
            return false;
        }
        if ($filter->unassigned && $ticket->assigneeId !== null) {
            return false;
        }
        if ($filter->reportedById !== null && $filter->reportedById !== '' && $ticket->reportedById !== $filter->reportedById) {
            return false;
        }
        if ($filter->majorIncident && !$ticket->majorIncident) {
            return false;
        }
        if ($filter->dateFrom !== null && $ticket->createdAt < $filter->dateFrom) {
            return false;
        }
        if ($filter->dateTo !== null && $ticket->createdAt > $filter->dateTo) {
            return false;
        }
        if ($filter->searchSince !== null && $ticket->createdAt < $filter->searchSince) {
            return false;
        }

        $search = $filter->search !== null ? mb_strtolower(trim($filter->search)) : '';
        if ($search !== '') {
            if ($filter->exactLookup) {
                if (strtolower($ticket->number) !== $search && strtolower($ticket->id) !== strtolower(trim((string) $filter->search))) {
                    return false;
                }
            } else {
                $haystack = mb_strtolower(implode(' ', [
                    $ticket->number,
                    $ticket->title,
                    $ticket->description,
                    $ticket->requester->name,
                    $ticket->requester->email,
                    $ticket->category,
                    $this->config->categoryLabel($ticket->category),
                    (string) $this->config->subcategoryLabel($ticket->category, $ticket->subcategory),
                    $ticket->resolutionNotes ?? '',
                ]));
                $tokens = preg_split('/[^\p{L}\p{N}_]+/u', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                if ($tokens === []) {
                    return false;
                }
                foreach ($tokens as $token) {
                    if (!str_contains($haystack, $token)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private function compare(TicketDTO $a, TicketDTO $b, string $sort, string $order): int
    {
        $sort = in_array($sort, self::SORTABLE, true) ? $sort : 'updatedAt';
        $direction = strtolower($order) === 'asc' ? 1 : -1;

        $result = match ($sort) {
            'number' => strnatcasecmp($a->number, $b->number),
            'title' => strnatcasecmp($a->title, $b->title),
            'status' => $this->config->statusRank($a->status) <=> $this->config->statusRank($b->status),
            'priority' => $this->config->priorityRank($a->priority) <=> $this->config->priorityRank($b->priority),
            'category' => strnatcasecmp($this->config->categoryLabel($a->category), $this->config->categoryLabel($b->category)),
            'requesterName' => strnatcasecmp($a->requester->name, $b->requester->name),
            'assigneeId' => strcmp((string) $a->assigneeId, (string) $b->assigneeId),
            'groupId' => strcmp((string) $a->groupId, (string) $b->groupId),
            'createdAt' => strcmp($a->createdAt, $b->createdAt),
            default => strcmp($a->updatedAt, $b->updatedAt),
        };

        if ($result !== 0) {
            return $result * $direction;
        }

        // Deterministic tie-breakers keep pagination stable across pages.
        $updated = strcmp($b->updatedAt, $a->updatedAt);
        return $updated !== 0 ? $updated : strcmp($a->id, $b->id);
    }
}
