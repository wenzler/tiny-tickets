<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\SprintRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\SprintDTO;

final class JsonSprintRepository implements SprintRepositoryInterface
{
    private const FILE = 'sprints.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = SprintDTO::fromArray($item);
            }
        }
        return $out;
    }

    public function forProject(string $tenantId, string $projectId): array
    {
        $out = [];
        foreach ($this->forTenant($tenantId) as $sprint) {
            if ($sprint->projectId === $projectId) {
                $out[] = $sprint;
            }
        }
        return $out;
    }

    public function find(string $tenantId, string $id): ?SprintDTO
    {
        foreach ($this->forTenant($tenantId) as $sprint) {
            if ($sprint->id === $id) {
                return $sprint;
            }
        }
        return null;
    }

    public function save(SprintDTO $sprint): void
    {
        $this->store->mutateTenant($sprint->tenantId, self::FILE, static function (array &$doc) use ($sprint): void {
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $row) {
                if (is_array($row) && ($row['id'] ?? null) === $sprint->id) {
                    $doc['items'][$index] = $sprint->toArray();
                    return;
                }
            }
            $doc['items'][] = $sprint->toArray();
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
