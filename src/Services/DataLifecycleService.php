<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use Throwable;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/**
 * Governance records/data lifecycle coordinator.
 *
 * Phase 1 manages tenant-scoped retention policies and a bounded lifecycle
 * ledger for the core ITSM record archive (stage 1 yearly partitions) and
 * Doc Drawer near-line drawer packages. Retention defaults are 90 days unless
 * a tenant overrides them through Governance.
 */
final class DataLifecycleService
{
    public const POLICY_FILE = 'governance_lifecycle_policies.json';
    public const LEDGER_FILE = 'governance_lifecycle_ledger.json';
    private const POLICY_DOC = ['version' => 1, 'policies' => []];
    private const LEDGER_DOC = ['version' => 1, 'items' => []];
    private const MAX_LEDGER = 500;

    /** @var array<string, array{label:string,description:string,defaultAgeDays:int,provider:string}> */
    private const OBJECT_TYPES = [
        'tickets' => ['label' => 'Incidents', 'description' => 'Closed/cancelled incidents move into the yearly tenant archive.', 'defaultAgeDays' => 90, 'provider' => 'records'],
        'changes' => ['label' => 'Changes', 'description' => 'Completed/failed/cancelled changes move into the yearly tenant archive.', 'defaultAgeDays' => 90, 'provider' => 'records'],
        'problems' => ['label' => 'Problems', 'description' => 'Closed/cancelled problems move into the yearly tenant archive.', 'defaultAgeDays' => 90, 'provider' => 'records'],
        'service_requests' => ['label' => 'Service requests', 'description' => 'Fulfilled/rejected/cancelled requests move into the yearly tenant archive.', 'defaultAgeDays' => 90, 'provider' => 'records'],
        'drawers' => ['label' => 'Doc Drawer spaces', 'description' => 'Archived Doc Drawer spaces move into integrity-checked near-line packages with their folders, pages, files and blobs.', 'defaultAgeDays' => 90, 'provider' => 'doc_drawer'],
    ];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ArchiveService $recordsArchive,
        private readonly DrawerArchiveService $drawerArchive,
    ) {
    }

    public function canView(AuthContextDTO $ctx): bool
    {
        return $ctx->isMasterAdmin()
            || $ctx->can('core:governance.manage')
            || $ctx->can('core:governance.view');
    }

    public function canManage(AuthContextDTO $ctx): bool
    {
        return $ctx->isMasterAdmin() || $ctx->can('core:governance.manage');
    }

    public function requireView(AuthContextDTO $ctx): void
    {
        if (!$this->canView($ctx)) {
            throw HttpException::forbidden('You do not have permission to view governance data lifecycle settings.');
        }
    }

    public function requireManage(AuthContextDTO $ctx): void
    {
        if (!$this->canManage($ctx)) {
            throw HttpException::forbidden('You do not have permission to manage governance data lifecycle settings.');
        }
    }

    /** @return array<string,mixed> */
    public function overview(AuthContextDTO $ctx): array
    {
        $this->requireView($ctx);
        $tenantId = $ctx->tenant->id;
        $policies = $this->policies($tenantId);
        $drawerArchives = $this->drawerArchive->listArchived($tenantId);
        $activeCounts = [];
        foreach (['tickets', 'changes', 'problems', 'service_requests'] as $type) {
            $doc = $this->store->readTenant($tenantId, $type . '.json', ['version' => 1, 'items' => []]);
            $activeCounts[$type] = count(is_array($doc['items'] ?? null) ? $doc['items'] : []);
        }
        $drawerDoc = $this->store->readTenant($tenantId, 'drawer_drawers.json', ['version' => 1, 'items' => []]);
        $activeCounts['drawers'] = count(is_array($drawerDoc['items'] ?? null) ? $drawerDoc['items'] : []);
        $archivedCounts = [];
        foreach (['tickets', 'changes', 'problems', 'service_requests'] as $type) {
            $count = 0;
            foreach ($this->store->tenantArchiveFiles($tenantId, $type) as $rel) {
                if ($this->store->tenantFileExists($tenantId, $rel)) {
                    $doc = $this->store->readTenant($tenantId, $rel, ['version' => 1, 'items' => []]);
                    $count += count(is_array($doc['items'] ?? null) ? $doc['items'] : []);
                }
            }
            $archivedCounts[$type] = $count;
        }
        $archivedCounts['drawers'] = count($drawerArchives);
        return [
            'policies' => $this->policyRows($tenantId),
            'ledger' => array_reverse($this->ledger($tenantId)),
            'drawerArchives' => $drawerArchives,
            'counts' => ['active' => $activeCounts, 'archived' => $archivedCounts],
            'permissions' => ['canView' => true, 'canManage' => $this->canManage($ctx)],
            'permissionsNote' => 'Archive sweeps, restores and policy changes require governance.manage.',
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public function policyRows(string $tenantId): array
    {
        $policies = $this->policies($tenantId);
        $rows = [];
        foreach (self::OBJECT_TYPES as $objectType => $definition) {
            $rows[] = array_merge($definition, $policies[$objectType] ?? [], [
                'objectType' => $objectType,
                'enabled' => (bool) ($policies[$objectType]['enabled'] ?? true),
                'ageDays' => (int) ($policies[$objectType]['ageDays'] ?? $definition['defaultAgeDays']),
            ]);
        }
        return $rows;
    }

    /** @return array<string,array{enabled:bool,ageDays:int}> */
    public function policies(string $tenantId): array
    {
        $out = [];
        foreach (self::OBJECT_TYPES as $type => $definition) {
            $out[$type] = ['enabled' => true, 'ageDays' => $definition['defaultAgeDays']];
        }
        if ($this->store->tenantFileExists($tenantId, self::POLICY_FILE)) {
            $doc = $this->store->readTenant($tenantId, self::POLICY_FILE, self::POLICY_DOC);
            $stored = is_array($doc['policies'] ?? null) ? $doc['policies'] : [];
            foreach (self::OBJECT_TYPES as $type => $definition) {
                $row = is_array($stored[$type] ?? null) ? $stored[$type] : [];
                if (array_key_exists('enabled', $row)) {
                    $out[$type]['enabled'] = (bool) $row['enabled'];
                }
                if (isset($row['ageDays']) && is_numeric($row['ageDays'])) {
                    $out[$type]['ageDays'] = max(1, min(3650, (int) $row['ageDays']));
                }
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function updatePolicy(AuthContextDTO $ctx, string $objectType, array $input): array
    {
        $this->requireManage($ctx);
        if (!isset(self::OBJECT_TYPES[$objectType])) {
            throw HttpException::notFound('Lifecycle object type not found.', 'governance_object_type_not_found');
        }
        $errors = [];
        $current = $this->policies($ctx->tenant->id)[$objectType] ?? ['enabled' => true, 'ageDays' => 90];
        $enabled = array_key_exists('enabled', $input) ? \TinyTickets\Support\Input::bool($input['enabled'], $current['enabled']) : $current['enabled'];
        $ageDays = array_key_exists('ageDays', $input) ? \TinyTickets\Support\Input::int($input['ageDays']) : $current['ageDays'];
        if ($ageDays === null || $ageDays < 1 || $ageDays > 3650) {
            $errors['ageDays'] = 'Retention age must be a whole number of days between 1 and 3650.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $tenantId = $ctx->tenant->id;
        $this->store->mutateTenant($tenantId, self::POLICY_FILE, static function (array &$doc) use ($objectType, $enabled, $ageDays): void {
            $doc['version'] = 1;
            $doc['policies'] = is_array($doc['policies'] ?? null) ? $doc['policies'] : [];
            $doc['policies'][$objectType] = ['enabled' => (bool) $enabled, 'ageDays' => (int) $ageDays];
            $doc['updatedAt'] = Dates::now();
        }, self::POLICY_DOC);
        $this->appendLedger($tenantId, $ctx->user->id, $ctx->user->name, 'policy_updated', $objectType, [
            'ageDays' => (int) $ageDays,
            'enabled' => (bool) $enabled,
        ]);
        return [
            'policy' => ['objectType' => $objectType, 'enabled' => (bool) $enabled, 'ageDays' => (int) $ageDays],
            'policies' => $this->policyRows($tenantId),
        ];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function run(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        if ($this->store->isReadOnly()) {
            throw HttpException::forbidden('This deployment is read-only. Archive lifecycle changes cannot be applied.');
        }
        return $this->executeRun($ctx->tenant->id, $input, $ctx->user->id, $ctx->user->name);
    }

    /** @return string[] */
    public function tenantIds(): array
    {
        return $this->store->tenantIds();
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function runSystem(string $tenantId, array $input): array
    {
        if ($this->store->isReadOnly()) {
            throw new \RuntimeException('The deployment is read-only; archive lifecycle jobs cannot be applied.');
        }
        return $this->executeRun($tenantId, $input, 'system', 'Data lifecycle scheduler');
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    private function executeRun(string $tenantId, array $input, string $actorId, string $actorName): array
    {
        $dryRun = \TinyTickets\Support\Input::bool($input['dryRun'] ?? false, false);
        $requested = $input['objectTypes'] ?? null;
        if ($requested !== null && !is_array($requested)) {
            throw HttpException::validation(['objectTypes' => 'Object types must be a list.']);
        }
        $policies = $this->policies($tenantId);
        $selected = [];
        foreach (self::OBJECT_TYPES as $type => $definition) {
            if (!($policies[$type]['enabled'] ?? true)) {
                continue;
            }
            if ($requested !== null && !in_array($type, array_map('strval', $requested), true)) {
                continue;
            }
            $selected[$type] = $policies[$type];
        }
        $summary = ['dryRun' => $dryRun, 'moved' => [], 'archivedYears' => [], 'drawerEntries' => [], 'errors' => []];
        foreach ($selected as $type => $policy) {
            $ageDays = max(1, (int) ($policy['ageDays'] ?? 90));
            if ($type === 'drawers') {
                try {
                    $result = $this->drawerArchive->archiveEligible($tenantId, $ageDays, $dryRun);
                    $summary['moved']['drawers'] = (int) $result['archived'];
                    $summary['drawerEntries'] = $result['entries'];
                    foreach ($result['errors'] as $error) {
                        $summary['errors'][] = 'drawers: ' . $error;
                    }
                    $this->appendLedger($tenantId, $actorId, $actorName, $dryRun ? 'preview' : 'archive', 'drawers', [
                        'ageDays' => $ageDays,
                        'moved' => (int) $result['archived'],
                        'entries' => array_map(static fn (array $entry): array => [
                            'drawerId' => $entry['drawerId'] ?? $entry['id'] ?? '',
                            'key' => $entry['key'] ?? '',
                            'name' => $entry['name'] ?? '',
                            'archiveEntryId' => $entry['archiveEntryId'] ?? '',
                            'checksum' => $entry['checksum'] ?? '',
                        ], $result['entries']),
                        'errors' => $result['errors'],
                    ]);
                } catch (Throwable $e) {
                    $summary['errors'][] = 'drawers: ' . $e->getMessage();
                }
                continue;
            }
            try {
                $result = $this->recordsArchive->run($ageDays, $dryRun, $tenantId, [$type]);
                $moved = (int) ($result['moved'][$type] ?? 0);
                $summary['moved'][$type] = $moved;
                foreach ((array) ($result['archivedYears'] ?? []) as $year) {
                    $summary['archivedYears'][] = (string) $year;
                }
                $this->appendLedger($tenantId, $actorId, $actorName, $dryRun ? 'preview' : 'archive', $type, [
                    'ageDays' => $ageDays,
                    'moved' => $moved,
                    'archivedYears' => array_values(array_map('strval', (array) ($result['archivedYears'] ?? []))),
                ]);
            } catch (Throwable $e) {
                $summary['errors'][] = $type . ': ' . $e->getMessage();
            }
        }
        $summary['archivedYears'] = array_values(array_unique($summary['archivedYears']));
        sort($summary['archivedYears']);
        return $summary;
    }

    /** @return array<string,mixed> */
    public function restoreDrawer(AuthContextDTO $ctx, string $drawerId, bool $dryRun = false): array
    {
        $this->requireManage($ctx);
        if ($this->store->isReadOnly() && !$dryRun) {
            throw HttpException::forbidden('This deployment is read-only. Archive restores cannot be applied.');
        }
        $tenantId = $ctx->tenant->id;
        $result = $this->drawerArchive->restore($tenantId, $drawerId, $dryRun);
        if (!$dryRun) {
            $this->appendLedger($tenantId, $ctx->user->id, $ctx->user->name, 'restore', 'drawers', [
                'drawerId' => $drawerId,
                'key' => $result['key'] ?? '',
                'name' => $result['name'] ?? '',
                'archiveEntryId' => $result['archiveEntryId'] ?? '',
                'checksum' => $result['checksum'] ?? '',
            ]);
        }
        return $result;
    }

    /** @return array<string, array{enabled:bool, ageDays:int}> */
    public function exportPoliciesForTenant(string $tenantId): array
    {
        return $this->policies($tenantId);
    }

    /** @param array<string,mixed> $rows descendant map of objectType => policy */
    public function importPolicies(string $tenantId, array $rows, bool $dry = false): int
    {
        $clean = [];
        foreach (self::OBJECT_TYPES as $type => $definition) {
            $row = is_array($rows[$type] ?? null) ? $rows[$type] : [];
            $enabled = array_key_exists('enabled', $row) ? (bool) $row['enabled'] : true;
            $ageDays = isset($row['ageDays']) && is_numeric($row['ageDays']) ? (int) $row['ageDays'] : $definition['defaultAgeDays'];
            if ($ageDays < 1 || $ageDays > 3650) {
                $ageDays = $definition['defaultAgeDays'];
            }
            $clean[$type] = ['enabled' => $enabled, 'ageDays' => $ageDays];
        }
        if ($dry) {
            return count($clean);
        }
        $this->store->mutateTenant($tenantId, self::POLICY_FILE, static function (array &$doc) use ($clean): void {
            $doc['version'] = 1;
            $doc['policies'] = $clean;
            $doc['updatedAt'] = Dates::now();
        }, self::POLICY_DOC);
        return count($clean);
    }

    /** @return array<int,array<string,mixed>> */
    public function ledger(string $tenantId): array
    {
        if (!$this->store->tenantFileExists($tenantId, self::LEDGER_FILE)) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::LEDGER_FILE, self::LEDGER_DOC);
        $rows = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    /** @param array<string,mixed> $details */
    private function appendLedger(string $tenantId, string $actorId, string $actorName, string $action, string $objectType, array $details): void
    {
        $entry = [
            'id' => Ids::new('glg'),
            'tenantId' => $tenantId,
            'at' => Dates::now(),
            'action' => $action,
            'objectType' => $objectType,
            'actorId' => $actorId,
            'actorName' => $actorName,
            'details' => $details,
        ];
        $this->store->mutateTenant($tenantId, self::LEDGER_FILE, static function (array &$doc) use ($entry): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'][] = $entry;
            if (count($doc['items']) > self::MAX_LEDGER) {
                $doc['items'] = array_slice($doc['items'], -self::MAX_LEDGER);
            }
        }, self::LEDGER_DOC);
    }
}
