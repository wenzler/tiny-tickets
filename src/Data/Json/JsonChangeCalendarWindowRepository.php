<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\ChangeCalendarWindowRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\ChangeCalendarWindowDTO;

final class JsonChangeCalendarWindowRepository implements ChangeCalendarWindowRepositoryInterface
{
    private const FILE = 'change_calendar_windows.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = ChangeCalendarWindowDTO::fromArray($item);
            }
        }
        usort($out, static fn (ChangeCalendarWindowDTO $a, ChangeCalendarWindowDTO $b): int => [$a->start, $a->id] <=> [$b->start, $b->id]);
        return $out;
    }

    public function find(string $tenantId, string $id): ?ChangeCalendarWindowDTO
    {
        foreach ($this->forTenant($tenantId) as $window) {
            if ($window->id === $id) {
                return $window;
            }
        }
        return null;
    }

    public function save(ChangeCalendarWindowDTO $window): void
    {
        $this->store->mutateTenant($window->tenantId, self::FILE, static function (array &$doc) use ($window): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $window->id) {
                    $doc['items'][$index] = $window->toArray();
                    return;
                }
            }
            $doc['items'][] = $window->toArray();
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
