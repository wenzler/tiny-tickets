<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\SequenceRepositoryInterface;

/**
 * Atomic per-tenant counters, stored in data/counters.json.
 */
final class JsonSequenceRepository implements SequenceRepositoryInterface
{
    private const FILE = 'counters.json';
    private const DEFAULT_DOC = ['version' => 1, 'ticketCounters' => []];

    public function __construct(
        private readonly JsonFileStore $store,
        private readonly string $prefix = 'INC-',
    ) {
    }

    public function nextTicketNumber(string $tenantId): string
    {
        $number = (int) $this->store->mutate(self::FILE, static function (array &$doc) use ($tenantId): int {
            $doc['ticketCounters'] = $doc['ticketCounters'] ?? [];
            $next = (int) ($doc['ticketCounters'][$tenantId] ?? 0) + 1;
            $doc['ticketCounters'][$tenantId] = $next;
            return $next;
        }, self::DEFAULT_DOC);

        return $this->prefix . str_pad((string) $number, 6, '0', STR_PAD_LEFT);
    }
}
