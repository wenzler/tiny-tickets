<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\ProjectDTO;

final class JsonProjectRepository implements ProjectRepositoryInterface
{
    private const FILE = 'projects.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = ProjectDTO::fromArray($item);
            }
        }
        return $out;
    }

    public function find(string $tenantId, string $id): ?ProjectDTO
    {
        foreach ($this->forTenant($tenantId) as $project) {
            if ($project->id === $id) {
                return $project;
            }
        }
        return null;
    }

    public function findByKey(string $tenantId, string $key): ?ProjectDTO
    {
        $key = strtoupper(trim($key));
        foreach ($this->forTenant($tenantId) as $project) {
            if ($project->key === $key) {
                return $project;
            }
        }
        return null;
    }

    public function save(ProjectDTO $project): void
    {
        $this->store->mutateTenant($project->tenantId, self::FILE, static function (array &$doc) use ($project): void {
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $project->id) {
                    $doc['items'][$index] = $project->toArray();
                    return;
                }
            }
            $doc['items'][] = $project->toArray();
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
