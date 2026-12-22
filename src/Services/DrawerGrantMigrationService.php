<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;

/**
 * Offline idempotent normalizer for Doc Drawer drawer and node ACL entries.
 * Keeps the existing drawer_drawers.json / drawer_nodes.json layout but
 * canonicalizes principal entries (deduplicated, trimmed, valid role only)
 * with no runtime legacy reader.
 */
final class DrawerGrantMigrationService
{
    private const FILES = ['drawer_drawers.json', 'drawer_nodes.json'];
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
        $allowedRoles = DrawerPolicies::roleGrants();
        foreach ($tenantIds as $tenantId) {
            $tenantId = trim((string) $tenantId);
            if ($tenantId === '' || preg_match('/^[A-Za-z0-9_-]{1,80}$/', $tenantId) !== 1) {
                continue;
            }
            $summary['tenantsScanned']++;
            $tenantChanged = false;
            foreach (self::FILES as $file) {
                if (!$store->tenantFileExists($tenantId, $file)) {
                    continue;
                }
                $summary['documentsScanned']++;
                $raw = $store->readTenant($tenantId, $file, self::DEFAULT_DOC);
                $canonical = $this->normalizeDocument($raw, $allowedRoles, $summary);
                if ($canonical === $raw) {
                    continue;
                }
                $summary['documentsChanged']++;
                $tenantChanged = true;
                if (!$dryRun) {
                    $store->mutateTenant($tenantId, $file, static function (array &$doc) use ($canonical): void {
                        $doc = $canonical;
                    }, self::DEFAULT_DOC);
                }
            }
            if ($tenantChanged) {
                $summary['tenantsChanged']++;
            }
        }
        return $summary;
    }

    /** @param array<string, mixed> $raw @param string[] $allowedRoles @return array<string, mixed> */
    private function normalizeDocument(array $raw, array $allowedRoles, array &$summary): array
    {
        $items = is_array($raw['items'] ?? null) ? array_values($raw['items']) : [];
        $clean = [];
        foreach ($items as $row) {
            if (!is_array($row)) {
                continue;
            }
            $row['access'] = $this->normalizeEntries($row['access'] ?? [], $allowedRoles, $summary);
            $clean[] = $row;
        }
        return ['version' => 1, 'items' => $clean];
    }

    /** @param mixed $entries @param string[] $allowedRoles @return array<int, array{principalType:string,principalId:string,role:string}> */
    private function normalizeEntries(mixed $entries, array $allowedRoles, array &$summary): array
    {
        if (!is_array($entries)) {
            return [];
        }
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
            $out[] = ['principalType' => $type, 'principalId' => $principalId, 'role' => $role];
            if (count($out) >= 200) {
                break;
            }
        }
        $summary['entries'] += count($out);
        return $out;
    }
}
