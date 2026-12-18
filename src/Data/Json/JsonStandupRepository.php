<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\StandupRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\StandupDTO;

final class JsonStandupRepository implements StandupRepositoryInterface
{
    private const FILE = 'standups.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = StandupDTO::fromArray($item);
            }
        }
        return $out;
    }

    public function forProject(string $tenantId, string $projectId): array
    {
        $out = [];
        foreach ($this->forTenant($tenantId) as $standup) {
            if ($standup->projectId === $projectId) {
                $out[] = $standup;
            }
        }
        return $out;
    }

    public function find(string $tenantId, string $id): ?StandupDTO
    {
        foreach ($this->forTenant($tenantId) as $standup) {
            if ($standup->id === $id) {
                return $standup;
            }
        }
        return null;
    }

    public function findByDateAndUser(string $tenantId, string $projectId, string $date, string $userId): ?StandupDTO
    {
        foreach ($this->forProject($tenantId, $projectId) as $standup) {
            if ($standup->date === $date && $standup->userId === $userId) {
                return $standup;
            }
        }
        return null;
    }

    public function save(StandupDTO $standup): void
    {
        $this->store->mutateTenant($standup->tenantId, self::FILE, static function (array &$doc) use ($standup): void {
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $row) {
                if (is_array($row) && ($row['id'] ?? null) === $standup->id) {
                    $doc['items'][$index] = $standup->toArray();
                    return;
                }
            }
            $doc['items'][] = $standup->toArray();
        }, self::DEFAULT_DOC);
    }

    public function delete(string $tenantId, string $id): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($id): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter(
                $items,
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id)
            ));
        }, self::DEFAULT_DOC);
    }
}
