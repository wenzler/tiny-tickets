<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\RecordStoreInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\ReportQueryDTO;
use TinyTickets\Support\ItsmConfig;

/**
 * Bounded collection reader for reporting. SQLite storage pushes date,
 * filter and row-limit predicates into tenant table queries; JSON storage
 * applies the same semantics in PHP and reports whether the row limit was hit.
 */
final class ReportingQueryService
{
    private const FILES = [
        'tickets' => 'tickets.json',
        'changes' => 'changes.json',
        'releases' => 'releases.json',
        'problems' => 'problems.json',
        'service_requests' => 'service_requests.json',
        'knowledge' => 'knowledge.json',
        'feedback' => 'feedback.json',
        'improvement_actions' => 'improvement_actions.json',
        'pirs' => 'pirs.json',
        'customer_organisations' => 'customer_organisations.json',
        'customer_contracts' => 'customer_contracts.json',
    ];

    /** @var array<string, array<int, string>> */
    private const SUPPORTED_FILTERS = [
        'tickets' => ['priority', 'category', 'groupId', 'serviceId', 'customerOrganisationId', 'contractId'],
        'changes' => ['category', 'serviceId', 'customerOrganisationId', 'contractId'],
        'releases' => [],
        'problems' => ['priority', 'category', 'groupId', 'serviceId', 'customerOrganisationId', 'contractId'],
        'service_requests' => ['priority', 'category', 'groupId', 'serviceId', 'customerOrganisationId', 'contractId'],
        'knowledge' => ['category', 'serviceId'],
        'feedback' => [],
        'improvement_actions' => [],
        'pirs' => [],
        'customer_organisations' => [],
        'customer_contracts' => [],
    ];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ?ItsmConfig $config = null,
    ) {
    }

    public function driver(): string
    {
        return $this->store->capabilities()->driver;
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, total: int, truncated: bool, scanned: int, mode: string}
     */
    public function query(string $tenantId, string $collection, ReportQueryDTO $query, int $limit, bool $applyDate = true, ?callable $filter = null): array
    {
        $file = self::FILES[$collection] ?? null;
        if ($file === null) {
            return ['rows' => [], 'total' => 0, 'truncated' => false, 'scanned' => 0, 'mode' => $this->driver()];
        }
        $limit = max(1, $limit);
        if ($this->store instanceof RecordStoreInterface
            && (!method_exists($this->store, 'supportsRecordStoreForTenant') || $this->store->supportsRecordStoreForTenant($tenantId, 'tiny_tickets'))) {
            try {
                $criteria = $this->criteria($collection, $query, $applyDate);
                $rows = $this->store->reportingRows($file, $tenantId, $criteria, $limit, $filter);
                $truncated = count($rows) > $limit;
                if ($truncated) {
                    $rows = array_slice($rows, 0, $limit);
                }
                return ['rows' => $rows, 'total' => count($rows), 'truncated' => $truncated, 'scanned' => count($rows), 'mode' => $this->driver()];
            } catch (\Throwable $e) {
                // Older SQL builds fall back to bounded PHP filtering below.
                error_log('[tiny-tickets] reporting SQL window fallback: ' . $e->getMessage());
            }
        }
        $doc = $this->store->readTenant($tenantId, $file, ['version' => 1, 'items' => []]);
        $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
        $matched = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            if (!$this->matches($item, $tenantId, $collection, $query, $applyDate)) {
                continue;
            }
            if ($filter !== null && !$filter($item)) {
                continue;
            }
            $matched[] = $item;
        }
        $total = count($matched);
        usort($matched, static function (array $a, array $b): int {
            return strcmp((string) ($b['createdAt'] ?? $b['updatedAt'] ?? ''), (string) ($a['createdAt'] ?? $a['updatedAt'] ?? ''));
        });
        $rows = array_slice($matched, 0, $limit);
        return ['rows' => $rows, 'total' => $total, 'truncated' => $total > $limit, 'scanned' => count($items), 'mode' => 'json'];
    }

    /** @return array<string, mixed> */
    private function criteria(string $collection, ReportQueryDTO $query, bool $applyDate): array
    {
        $supported = self::SUPPORTED_FILTERS[$collection] ?? [];
        $criteria = ['applyDate' => $applyDate];
        if ($applyDate) {
            $criteria['dateFrom'] = $query->fromUtc;
            $criteria['dateTo'] = $query->toUtc;
        }
        if (in_array('priority', $supported, true) && $query->priority !== null) {
            $criteria['priority'] = $query->priority;
        }
        if (in_array('category', $supported, true) && $query->category !== null) {
            $criteria['category'] = $query->category;
        }
        if (in_array('groupId', $supported, true) && $query->groupId !== null) {
            $criteria['groupId'] = $query->groupId;
            $criteria['groupField'] = in_array($collection, ['problems', 'service_requests'], true) ? 'supportGroupId' : 'groupId';
        }
        if (in_array('serviceId', $supported, true) && $query->serviceId !== null) {
            $criteria['serviceId'] = $query->serviceId;
        }
        if (in_array('customerOrganisationId', $supported, true) && $query->customerOrganisationId !== null) {
            $criteria['customerOrganisationId'] = $query->customerOrganisationId;
        }
        if (in_array('contractId', $supported, true) && $query->contractId !== null) {
            $criteria['contractId'] = $query->contractId;
        }
        return $criteria;
    }

    private function matches(array $row, string $tenantId, string $collection, ReportQueryDTO $query, bool $applyDate): bool
    {
        if (($row['tenantId'] ?? null) !== $tenantId) {
            return false;
        }
        if (($row['archived'] ?? false) === true) {
            return false;
        }
        if ($applyDate) {
            $created = (string) ($row['createdAt'] ?? '');
            if ($created === '' || $created < $query->fromUtc || $created > $query->toUtc) {
                return false;
            }
        }
        $supported = self::SUPPORTED_FILTERS[$collection] ?? [];
        if (in_array('priority', $supported, true) && $query->priority !== null && (string) ($row['priority'] ?? '') !== $query->priority) {
            return false;
        }
        if (in_array('category', $supported, true) && $query->category !== null && (string) ($row['category'] ?? '') !== $query->category) {
            return false;
        }
        if (in_array('groupId', $supported, true) && $query->groupId !== null) {
            $field = in_array($collection, ['problems', 'service_requests'], true) ? 'supportGroupId' : 'groupId';
            if ((string) ($row[$field] ?? '') !== $query->groupId) {
                return false;
            }
        }
        if (in_array('serviceId', $supported, true) && $query->serviceId !== null) {
            $assetIds = is_array($row['assetIds'] ?? null) ? $row['assetIds'] : [];
            if (!in_array($query->serviceId, $assetIds, true)) {
                return false;
            }
        }
        if (in_array('customerOrganisationId', $supported, true) && $query->customerOrganisationId !== null && (string) ($row['customerOrganisationId'] ?? '') !== $query->customerOrganisationId) {
            return false;
        }
        if (in_array('contractId', $supported, true) && $query->contractId !== null && (string) ($row['contractId'] ?? '') !== $query->contractId) {
            return false;
        }
        return true;
    }
}
