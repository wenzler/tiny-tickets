<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\PlatformControlClientInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\TenantDTO;

final class JsonTenantRepository implements PlatformControlClientInterface
{
    private const FILE = 'tenants.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function all(): array
    {
        $out = [];
        foreach (($this->store->read(self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item)) {
                $out[] = TenantDTO::fromArray($item);
            }
        }
        usort($out, static fn (TenantDTO $a, TenantDTO $b): int => strnatcasecmp($a->name, $b->name));
        return $out;
    }

    public function find(string $id): ?TenantDTO
    {
        foreach ($this->all() as $tenant) {
            if ($tenant->id === $id) {
                return $tenant;
            }
        }
        return null;
    }

    public function findBySlug(string $slug): ?TenantDTO
    {
        $slug = strtolower(trim($slug));
        foreach ($this->all() as $tenant) {
            if (strtolower($tenant->slug) === $slug) {
                return $tenant;
            }
        }
        return null;
    }

    public function save(TenantDTO $tenant): void
    {
        $this->store->mutate(self::FILE, static function (array &$doc) use ($tenant): void {
            $doc['items'] = $doc['items'] ?? [];
            $found = false;
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['id'] ?? null) === $tenant->id) {
                    $doc['items'][$index] = $tenant->toArray();
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $doc['items'][] = $tenant->toArray();
            }
        }, self::DEFAULT_DOC);
    }

    /** @param array<string, mixed> $default @return array<string, mixed> */
    public function readControl(string $file, array $default = []): array
    {
        return $this->store->read($file, $default);
    }

    /** @param array<string, mixed> $default */
    public function mutateControl(string $file, callable $mutator, array $default = []): mixed
    {
        return $this->store->mutate($file, $mutator, $default);
    }

    public function saveTenant(TenantDTO $tenant): void
    {
        $this->save($tenant);
    }

    public function deleteTenant(string $id): void
    {
        $this->delete($id);
    }

    public function delete(string $id): void
    {
        $this->store->mutate(self::FILE, static function (array &$doc) use ($id): void {
            $doc['items'] = array_values(array_filter(
                is_array($doc['items'] ?? null) ? $doc['items'] : [],
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id)
            ));
        }, self::DEFAULT_DOC);
    }
}
