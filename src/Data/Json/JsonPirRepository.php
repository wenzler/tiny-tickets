<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\PirRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\PirDTO;

final class JsonPirRepository implements PirRepositoryInterface
{
    private const FILE = 'pirs.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = PirDTO::fromArray($item);
            }
        }
        usort($out, static fn (PirDTO $a, PirDTO $b): int => [$b->updatedAt, $b->id] <=> [$a->updatedAt, $a->id]);
        return $out;
    }

    public function find(string $tenantId, string $id): ?PirDTO
    {
        foreach ($this->forTenant($tenantId) as $pir) {
            if ($pir->id === $id) {
                return $pir;
            }
        }
        return null;
    }

    public function findForTicket(string $tenantId, string $ticketId): ?PirDTO
    {
        foreach ($this->forTenant($tenantId) as $pir) {
            if ($pir->ticketId === $ticketId) {
                return $pir;
            }
        }
        return null;
    }

    public function save(PirDTO $pir): void
    {
        $this->store->mutateTenant($pir->tenantId, self::FILE, static function (array &$doc) use ($pir): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $pir->id) {
                    $doc['items'][$index] = $pir->toArray();
                    return;
                }
            }
            $doc['items'][] = $pir->toArray();
        }, self::DEFAULT_DOC);
    }
}
