<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\SlaCalendarRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\SlaCalendarDTO;

final class JsonSlaCalendarRepository implements SlaCalendarRepositoryInterface
{
    private const FILE = 'sla_calendars.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = SlaCalendarDTO::fromArray($item);
            }
        }
        usort($out, static fn (SlaCalendarDTO $a, SlaCalendarDTO $b): int => strnatcasecmp($a->name, $b->name) ?: strcmp($a->id, $b->id));
        return $out;
    }

    public function find(string $tenantId, string $id): ?SlaCalendarDTO
    {
        foreach ($this->forTenant($tenantId) as $calendar) {
            if ($calendar->id === $id) {
                return $calendar;
            }
        }
        return null;
    }

    public function save(SlaCalendarDTO $calendar): void
    {
        $this->store->mutateTenant($calendar->tenantId, self::FILE, static function (array &$doc) use ($calendar): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $calendar->id) {
                    $doc['items'][$index] = $calendar->toArray();
                    return;
                }
            }
            $doc['items'][] = $calendar->toArray();
        }, self::DEFAULT_DOC);
    }

    public function delete(string $tenantId, string $id): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $id): void {
            $doc['items'] = array_values(array_filter(
                $doc['items'] ?? [],
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id && ($item['tenantId'] ?? null) === $tenantId)
            ));
        }, self::DEFAULT_DOC);
    }
}
