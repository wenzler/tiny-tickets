<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\AccessGrantRepositoryInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\AccessGrantDTO;

/**
 * Access grant repository over StorageInterface. Both JSON and SQLite stores
 * persist the same tenant document shape (`access_grants.json`, version 1).
 */
final class JsonAccessGrantRepository implements AccessGrantRepositoryInterface
{
    public const FILE = 'access_grants.json';
    public const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $row) {
            if (!is_array($row) || ($row['tenantId'] ?? null) !== $tenantId) {
                continue;
            }
            $grant = AccessGrantDTO::fromArray($row);
            if ($grant->id !== '' && $grant->objectId !== '' && $grant->principalType !== '' && $grant->principalId !== '' && $grant->role !== '') {
                $out[] = $grant;
            }
        }
        return $out;
    }

    public function forObject(string $tenantId, string $appId, string $objectType, string $objectId): array
    {
        $out = [];
        foreach ($this->forTenant($tenantId) as $grant) {
            if ($grant->appId === $appId && $grant->objectType === $objectType && $grant->objectId === $objectId) {
                $out[] = $grant;
            }
        }
        return $out;
    }

    public function find(string $tenantId, string $id): ?AccessGrantDTO
    {
        foreach ($this->forTenant($tenantId) as $grant) {
            if ($grant->id === $id) {
                return $grant;
            }
        }
        return null;
    }

    public function save(AccessGrantDTO $grant): void
    {
        $this->store->mutateTenant($grant->tenantId, self::FILE, static function (array &$doc) use ($grant): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $row) {
                if (is_array($row) && ($row['id'] ?? null) === $grant->id) {
                    $doc['items'][$index] = $grant->toArray();
                    return;
                }
            }
            $doc['items'][] = $grant->toArray();
        }, self::DEFAULT_DOC);
    }

    public function replaceForObject(string $tenantId, string $appId, string $objectType, string $objectId, array $grants): void
    {
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $appId, $objectType, $objectId, $grants): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $kept = [];
            foreach ($items as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if (($row['tenantId'] ?? null) === $tenantId
                    && ($row['appId'] ?? null) === $appId
                    && ($row['objectType'] ?? null) === $objectType
                    && ($row['objectId'] ?? null) === $objectId) {
                    continue;
                }
                $kept[] = $row;
            }
            foreach ($grants as $grant) {
                if ($grant instanceof AccessGrantDTO) {
                    $kept[] = $grant->toArray();
                }
            }
            $doc['items'] = array_values($kept);
        }, self::DEFAULT_DOC);
    }

    public function delete(string $tenantId, string $id): bool
    {
        $removed = false;
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $id, &$removed): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $kept = [];
            foreach ($items as $row) {
                if (is_array($row) && ($row['tenantId'] ?? null) === $tenantId && ($row['id'] ?? null) === $id) {
                    $removed = true;
                    continue;
                }
                $kept[] = $row;
            }
            $doc['items'] = array_values($kept);
        }, self::DEFAULT_DOC);
        return $removed;
    }

    public function deleteForObject(string $tenantId, string $appId, string $objectType, string $objectId): int
    {
        $removed = 0;
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $appId, $objectType, $objectId, &$removed): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $kept = [];
            foreach ($items as $row) {
                if (is_array($row)
                    && ($row['tenantId'] ?? null) === $tenantId
                    && ($row['appId'] ?? null) === $appId
                    && ($row['objectType'] ?? null) === $objectType
                    && ($row['objectId'] ?? null) === $objectId) {
                    $removed++;
                    continue;
                }
                $kept[] = $row;
            }
            $doc['items'] = array_values($kept);
        }, self::DEFAULT_DOC);
        return $removed;
    }
}
