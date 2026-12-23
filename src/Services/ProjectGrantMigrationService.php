<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Support\Dates;

/**
 * Offline idempotent normalizer for Scope Crepe project_access.json documents.
 * Keeps the existing per-project document layout but canonicalizes ACL
 * principal entries (valid types/roles, trimmed ids, deterministic dedupe,
 * 200-entry cap) and the v1 `{version, items}` envelope. No runtime legacy
 * reader is required after this migration.
 */
final class ProjectGrantMigrationService
{
    public const FILE = 'project_access.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    /** @return array{tenantsScanned:int,tenantsChanged:int,documentsScanned:int,documentsChanged:int,entries:int,dryRun:bool} */
    public function migrate(StorageInterface $store, bool $dryRun = false, ?array $tenantIds = null): array
    {
        $tenantIds ??= $store->tenantIds();
        $summary = [
            'tenantsScanned' => 0,
            'tenantsChanged' => 0,
            'documentsScanned' => 0,
            'documentsChanged' => 0,
            'entries' => 0,
            'dryRun' => $dryRun,
        ];
        $allowedRoles = $this->allowedRoles();
        foreach ($tenantIds as $tenantId) {
            $tenantId = trim((string) $tenantId);
            if ($tenantId === '' || preg_match('/^[A-Za-z0-9_-]{1,80}$/', $tenantId) !== 1) {
                continue;
            }
            $summary['tenantsScanned']++;
            if (!$store->tenantFileExists($tenantId, self::FILE)) {
                continue;
            }
            $summary['documentsScanned']++;
            $raw = $store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
            $canonical = $this->normalizeDocument($tenantId, $raw, $allowedRoles, $summary);
            if ($canonical === $raw) {
                continue;
            }
            $summary['documentsChanged']++;
            $summary['tenantsChanged']++;
            if (!$dryRun) {
                $store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($canonical): void {
                    $doc = $canonical;
                }, self::DEFAULT_DOC);
            }
        }
        return $summary;
    }

    /** @return string[] */
    private function allowedRoles(): array
    {
        return array_values(array_unique(array_merge(
            ProjectPolicies::roleIds(),
            array_keys(ProjectPolicies::roleOperationGrants())
        )));
    }

    /**
     * @param array<string, mixed> $raw
     * @param string[] $allowedRoles
     * @return array{version:int,items:array<int,array<string,mixed>>}
     */
    private function normalizeDocument(string $tenantId, array $raw, array $allowedRoles, array &$summary): array
    {
        if (array_is_list($raw)) {
            $items = $raw;
        } elseif (is_array($raw['items'] ?? null)) {
            $items = $raw['items'];
        } elseif (is_array($raw['documents'] ?? null)) {
            $items = $raw['documents'];
        } elseif (is_string($raw['projectId'] ?? null)) {
            $items = [$raw];
        } else {
            $items = [];
        }
        $clean = [];
        $now = Dates::now();
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $projectId = trim((string) ($row['projectId'] ?? ''));
            if ($projectId === '') {
                continue;
            }
            $itemTenant = trim((string) ($row['tenantId'] ?? $tenantId));
            $entries = $this->normalizeEntries(
                is_array($row['entries'] ?? null) ? $row['entries'] : [],
                $allowedRoles,
                $tenantId,
                $projectId,
                $now,
                $summary
            );
            $events = [];
            foreach ((is_array($row['events'] ?? null) ? $row['events'] : []) as $event) {
                if (is_array($event)) {
                    $events[] = $event;
                }
            }
            $clean[] = [
                'id' => trim((string) ($row['id'] ?? '')) !== '' ? (string) $row['id'] : 'pacl_' . $projectId,
                'tenantId' => $itemTenant !== '' ? $itemTenant : $tenantId,
                'projectId' => $projectId,
                'entries' => $entries,
                'events' => $events,
                'updatedAt' => is_string($row['updatedAt'] ?? null) && $row['updatedAt'] !== '' ? $row['updatedAt'] : $now,
                'updatedBy' => is_string($row['updatedBy'] ?? null) && $row['updatedBy'] !== '' ? $row['updatedBy'] : null,
            ];
        }
        return ['version' => 1, 'items' => $clean];
    }

    /**
     * @param array<int, mixed> $entries
     * @param string[] $allowedRoles
     * @return array<int, array<string, mixed>>
     */
    private function normalizeEntries(array $entries, array $allowedRoles, string $tenantId, string $projectId, string $now, array &$summary): array
    {
        $out = [];
        $seen = [];
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $type = strtolower(trim((string) ($entry['principalType'] ?? '')));
            $principalId = trim((string) ($entry['principalId'] ?? ''));
            $role = trim((string) ($entry['role'] ?? ''));
            if (!in_array($type, ['user', 'group', 'directory_group'], true)
                || $principalId === ''
                || !in_array($role, $allowedRoles, true)) {
                continue;
            }
            $key = $type . '|' . strtolower($principalId) . '|' . $role;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $id = trim((string) ($entry['id'] ?? ''));
            if ($id === '') {
                $id = 'paclrow_' . substr(hash('sha256', $tenantId . '|' . $projectId . '|' . $key), 0, 16);
            }
            $createdAt = is_string($entry['createdAt'] ?? null) && $entry['createdAt'] !== '' ? $entry['createdAt'] : $now;
            $createdBy = is_string($entry['createdBy'] ?? null) && $entry['createdBy'] !== '' ? $entry['createdBy'] : null;
            $out[] = [
                'id' => $id,
                'principalType' => $type,
                'principalId' => $principalId,
                'role' => $role,
                'createdBy' => $createdBy,
                'createdAt' => $createdAt,
            ];
            if (count($out) >= 200) {
                break;
            }
        }
        $summary['entries'] += count($out);
        return $out;
    }
}
