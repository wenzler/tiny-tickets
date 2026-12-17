<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\TenantDirectoryRepositoryInterface;
use TinyTickets\Dto\TenantDirectoryDTO;

final class JsonTenantDirectoryRepository implements TenantDirectoryRepositoryInterface
{
    private const FILE = 'tenant_directories.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly JsonFileStore $store)
    {
    }

    /** @return TenantDirectoryDTO[] */
    public function all(): array
    {
        $out = [];
        foreach (($this->store->read(self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item)) {
                $out[] = TenantDirectoryDTO::fromArray($item);
            }
        }
        return $out;
    }

    public function find(string $tenantId): ?TenantDirectoryDTO
    {
        foreach (($this->store->read(self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                return TenantDirectoryDTO::fromArray($item);
            }
        }
        return null;
    }

    public function save(TenantDirectoryDTO $directory): void
    {
        $this->store->mutate(self::FILE, static function (array &$doc) use ($directory): void {
            $doc['items'] = $doc['items'] ?? [];
            foreach ($doc['items'] as $index => $item) {
                if (is_array($item) && ($item['tenantId'] ?? null) === $directory->tenantId) {
                    $doc['items'][$index] = $directory->toArray();
                    return;
                }
            }
            $doc['items'][] = $directory->toArray();
        }, self::DEFAULT_DOC);
    }
}
