<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\SequenceRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;

/**
 * Atomic per-tenant counters, stored in data/counters.json.
 */
final class JsonSequenceRepository implements SequenceRepositoryInterface
{
    private const FILE = 'counters.json';
    private const DEFAULT_DOC = ['version' => 1, 'ticketCounters' => [], 'assetCounters' => [], 'changeCounters' => [], 'problemCounters' => [], 'serviceRequestCounters' => [], 'knowledgeCounters' => [], 'releaseCounters' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly string $prefix = 'INC-',
        private readonly string $assetPrefix = 'CI-',
        private readonly string $changePrefix = 'CHG-',
        private readonly string $problemPrefix = 'PRB-',
        private readonly string $serviceRequestPrefix = 'SR-',
        private readonly string $knowledgePrefix = 'KB-',
        private readonly string $releasePrefix = 'REL-',
    ) {
    }

    public function nextTicketNumber(string $tenantId): string
    {
        return $this->next('ticketCounters', $tenantId, $this->prefix);
    }

    public function nextAssetNumber(string $tenantId): string
    {
        return $this->next('assetCounters', $tenantId, $this->assetPrefix);
    }

    public function nextChangeNumber(string $tenantId): string
    {
        return $this->next('changeCounters', $tenantId, $this->changePrefix);
    }

    public function nextProblemNumber(string $tenantId): string
    {
        return $this->next('problemCounters', $tenantId, $this->problemPrefix);
    }

    public function nextServiceRequestNumber(string $tenantId): string
    {
        return $this->next('serviceRequestCounters', $tenantId, $this->serviceRequestPrefix);
    }

    public function nextKnowledgeNumber(string $tenantId): string
    {
        return $this->next('knowledgeCounters', $tenantId, $this->knowledgePrefix);
    }

    public function nextReleaseNumber(string $tenantId): string
    {
        return $this->next('releaseCounters', $tenantId, $this->releasePrefix);
    }

    private function next(string $bucket, string $tenantId, string $prefix): string
    {
        $number = (int) $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($bucket, $tenantId): int {
            $doc[$bucket] = is_array($doc[$bucket] ?? null) ? $doc[$bucket] : [];
            $next = (int) ($doc[$bucket][$tenantId] ?? 0) + 1;
            $doc[$bucket][$tenantId] = $next;
            return $next;
        }, self::DEFAULT_DOC);

        return $prefix . str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }
}
