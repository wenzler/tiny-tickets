<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Data\Json\JsonAccessGrantRepository;
use TinyTickets\Dto\AccessGrantDTO;
use TinyTickets\Support\Dates;

/**
 * Offline, idempotent normalizer for tenant access_grants.json documents.
 * Future app ACL migrations can follow the same script pattern: read only the
 * persisted grant document, rewrite it to the current v1 shape under
 * --dry-run/idempotency, and never keep a runtime legacy reader.
 */
final class AccessGrantMigrationService
{
    /** @return array{tenantsScanned:int,tenantsChanged:int,grants:int,dryRun:bool} */
    public function migrate(StorageInterface $store, bool $dryRun = false, ?array $tenantIds = null): array
    {
        $tenantIds ??= $store->tenantIds();
        $summary = ['tenantsScanned' => 0, 'tenantsChanged' => 0, 'grants' => 0, 'dryRun' => $dryRun];
        foreach ($tenantIds as $tenantId) {
            $tenantId = trim((string) $tenantId);
            if ($tenantId === '' || preg_match('/^[A-Za-z0-9_-]{1,80}$/', $tenantId) !== 1) {
                continue;
            }
            $summary['tenantsScanned']++;
            if (!$store->tenantFileExists($tenantId, JsonAccessGrantRepository::FILE)) {
                continue;
            }
            $raw = $store->readTenant($tenantId, JsonAccessGrantRepository::FILE, JsonAccessGrantRepository::DEFAULT_DOC);
            $canonical = $this->normalizeDocument($tenantId, $raw);
            $summary['grants'] += count($canonical['items']);
            if ($canonical === $raw) {
                continue;
            }
            $summary['tenantsChanged']++;
            if (!$dryRun) {
                $store->mutateTenant($tenantId, JsonAccessGrantRepository::FILE, static function (array &$doc) use ($canonical): void {
                    $doc = $canonical;
                }, JsonAccessGrantRepository::DEFAULT_DOC);
            }
        }
        return $summary;
    }

    /** @param array<string, mixed> $raw @return array{version:int,items:array<int,array<string,mixed>>} */
    private function normalizeDocument(string $tenantId, array $raw): array
    {
        if (array_is_list($raw)) {
            $items = $raw;
        } elseif (is_array($raw['items'] ?? null)) {
            $items = $raw['items'];
        } elseif (is_array($raw['grants'] ?? null)) {
            $items = $raw['grants'];
        } else {
            $items = [];
        }
        $clean = [];
        $seen = [];
        $now = Dates::now();
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $appId = trim((string) ($row['appId'] ?? ''));
            $objectType = strtolower(trim((string) ($row['objectType'] ?? '')));
            $objectId = trim((string) ($row['objectId'] ?? ''));
            $principalType = strtolower(trim((string) ($row['principalType'] ?? '')));
            $principalId = trim((string) ($row['principalId'] ?? ''));
            $role = trim((string) ($row['role'] ?? ''));
            if ($appId === '' || $objectType === '' || $objectId === '' || $role === ''
                || !in_array($principalType, AccessGrantDTO::PRINCIPAL_TYPES, true) || $principalId === '') {
                continue;
            }
            $key = $appId . '|' . $objectType . '|' . $objectId . '|' . $principalType . '|' . mb_strtolower($principalId) . '|' . $role;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $id = trim((string) ($row['id'] ?? ''));
            if ($id === '') {
                $id = 'agr_' . substr(hash('sha256', $tenantId . '|' . $key), 0, 16);
            }
            $createdAt = is_string($row['createdAt'] ?? null) && $row['createdAt'] !== '' ? $row['createdAt'] : $now;
            $updatedAt = is_string($row['updatedAt'] ?? null) && $row['updatedAt'] !== '' ? $row['updatedAt'] : $createdAt;
            $clean[] = [
                'id' => $id,
                'tenantId' => $tenantId,
                'appId' => $appId,
                'objectType' => $objectType,
                'objectId' => $objectId,
                'principalType' => $principalType,
                'principalId' => $principalId,
                'role' => $role,
                'createdAt' => $createdAt,
                'updatedAt' => $updatedAt,
                'metadata' => is_array($row['metadata'] ?? null) ? $row['metadata'] : [],
            ];
        }
        return ['version' => 1, 'items' => $clean];
    }
}
