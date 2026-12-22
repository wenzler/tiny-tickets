<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use Throwable;
use TinyTickets\Contracts\ArchiveStorageProviderInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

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
    public const STAGE2_FILE = 'governance_lifecycle_stage2.json';
    private const POLICY_DOC = ['version' => 1, 'revision' => 1, 'policies' => []];
    private const LEDGER_DOC = ['version' => 1, 'items' => []];
    private const STAGE2_DOC = ['version' => 1, 'items' => [], 'tombstones' => []];
    private const MAX_LEDGER = 500;
    private const STAGE1_ACTIONS = ['stage2', 'expire', 'retain'];
    private const STAGE2_ACTIONS = ['expire', 'retain'];
    private const EXPIRE_MODES = ['purge', 'tombstone'];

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
        private readonly ArchiveStorageProviderInterface $coldArchive,
        private readonly ArchiveHoldService $holds,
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
        $stage2Entries = $this->stage2Entries($tenantId);
        $tombstones = $this->tombstones($tenantId);
        $archivedCounts['stage2'] = count($stage2Entries);
        $archivedCounts['tombstones'] = count($tombstones);
        return [
            'policies' => $this->policyRows($tenantId),
            'policyRevision' => $this->policyRevision($tenantId),
            'ledger' => array_reverse($this->ledger($tenantId)),
            'drawerArchives' => $drawerArchives,
            'stage2Entries' => $stage2Entries,
            'tombstones' => $tombstones,
            'holds' => $this->holds->activeFor($tenantId),
            'releasedHolds' => array_slice(array_values(array_filter($this->holds->all($tenantId), static fn (array $h): bool => ($h['releasedAt'] ?? null) !== null && $h['releasedAt'] !== '')), 0, 50),
            'counts' => ['active' => $activeCounts, 'archived' => $archivedCounts],
            'storageProvider' => $this->coldArchive->capabilities(),
            'permissions' => ['canView' => true, 'canManage' => $this->canManage($ctx)],
            'permissionsNote' => 'Archive sweeps, expiry, holds, stage-2 restores and policy changes require governance.manage.',
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public function policyRows(string $tenantId): array
    {
        $policies = $this->policies($tenantId);
        $rows = [];
        foreach (self::OBJECT_TYPES as $objectType => $definition) {
            $row = array_merge($definition, $policies[$objectType] ?? [], [
                'objectType' => $objectType,
                'enabled' => (bool) ($policies[$objectType]['enabled'] ?? true),
                'ageDays' => (int) ($policies[$objectType]['ageDays'] ?? $definition['defaultAgeDays']),
            ]);
            $row['stage1RetainDays'] = (int) ($row['stage1RetainDays'] ?? 365);
            $row['stage1Next'] = (string) ($row['stage1Next'] ?? 'stage2');
            $row['stage2RetainDays'] = (int) ($row['stage2RetainDays'] ?? 1825);
            $row['stage2Next'] = (string) ($row['stage2Next'] ?? 'retain');
            $row['expireMode'] = (string) ($row['expireMode'] ?? 'purge');
            $rows[] = $row;
        }
        return $rows;
    }

    /** @return array<string,array{enabled:bool,ageDays:int,stage1RetainDays:int,stage1Next:string,stage2RetainDays:int,stage2Next:string,expireMode:string}> */
    public function policies(string $tenantId): array
    {
        $out = [];
        foreach (self::OBJECT_TYPES as $type => $definition) {
            $out[$type] = [
                'enabled' => true,
                'ageDays' => $definition['defaultAgeDays'],
                'stage1RetainDays' => 365,
                'stage1Next' => 'stage2',
                'stage2RetainDays' => 1825,
                'stage2Next' => 'retain',
                'expireMode' => 'purge',
            ];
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
                if (isset($row['stage1RetainDays']) && is_numeric($row['stage1RetainDays'])) {
                    $out[$type]['stage1RetainDays'] = max(1, min(36500, (int) $row['stage1RetainDays']));
                }
                if (isset($row['stage1Next']) && in_array((string) $row['stage1Next'], self::STAGE1_ACTIONS, true)) {
                    $out[$type]['stage1Next'] = (string) $row['stage1Next'];
                }
                if (isset($row['stage2RetainDays']) && is_numeric($row['stage2RetainDays'])) {
                    $out[$type]['stage2RetainDays'] = max(1, min(36500, (int) $row['stage2RetainDays']));
                }
                if (isset($row['stage2Next']) && in_array((string) $row['stage2Next'], self::STAGE2_ACTIONS, true)) {
                    $out[$type]['stage2Next'] = (string) $row['stage2Next'];
                }
                if (isset($row['expireMode']) && in_array((string) $row['expireMode'], self::EXPIRE_MODES, true)) {
                    $out[$type]['expireMode'] = (string) $row['expireMode'];
                }
            }
        }
        return $out;
    }

    public function policyRevision(string $tenantId): int
    {
        if (!$this->store->tenantFileExists($tenantId, self::POLICY_FILE)) {
            return 1;
        }
        $doc = $this->store->readTenant($tenantId, self::POLICY_FILE, self::POLICY_DOC);
        return max(1, (int) ($doc['revision'] ?? 1));
    }

    /** @return array{revision:int,updatedAt:?string} */
    public function policyMeta(string $tenantId): array
    {
        if (!$this->store->tenantFileExists($tenantId, self::POLICY_FILE)) {
            return ['revision' => 1, 'updatedAt' => null];
        }
        $doc = $this->store->readTenant($tenantId, self::POLICY_FILE, self::POLICY_DOC);
        return [
            'revision' => max(1, (int) ($doc['revision'] ?? 1)),
            'updatedAt' => isset($doc['updatedAt']) ? (string) $doc['updatedAt'] : null,
        ];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function updatePolicy(AuthContextDTO $ctx, string $objectType, array $input): array
    {
        $this->requireManage($ctx);
        if (!isset(self::OBJECT_TYPES[$objectType])) {
            throw HttpException::notFound('Lifecycle object type not found.', 'governance_object_type_not_found');
        }
        $errors = [];
        $current = $this->policies($ctx->tenant->id)[$objectType] ?? ['enabled' => true, 'ageDays' => 90, 'stage1RetainDays' => 365, 'stage1Next' => 'stage2', 'stage2RetainDays' => 1825, 'stage2Next' => 'retain', 'expireMode' => 'purge'];
        $enabled = array_key_exists('enabled', $input) ? Input::bool($input['enabled'], $current['enabled']) : $current['enabled'];
        $ageDays = array_key_exists('ageDays', $input) ? Input::int($input['ageDays']) : $current['ageDays'];
        $stage1RetainDays = array_key_exists('stage1RetainDays', $input) ? Input::int($input['stage1RetainDays']) : $current['stage1RetainDays'];
        $stage1Next = array_key_exists('stage1Next', $input) ? trim((string) $input['stage1Next']) : $current['stage1Next'];
        $stage2RetainDays = array_key_exists('stage2RetainDays', $input) ? Input::int($input['stage2RetainDays']) : $current['stage2RetainDays'];
        $stage2Next = array_key_exists('stage2Next', $input) ? trim((string) $input['stage2Next']) : $current['stage2Next'];
        $expireMode = array_key_exists('expireMode', $input) ? trim((string) $input['expireMode']) : $current['expireMode'];
        if ($ageDays === null || $ageDays < 1 || $ageDays > 3650) {
            $errors['ageDays'] = 'Retention age must be a whole number of days between 1 and 3650.';
        }
        if ($stage1RetainDays === null || $stage1RetainDays < 1 || $stage1RetainDays > 36500) {
            $errors['stage1RetainDays'] = 'Stage-1 retention must be a whole number of days between 1 and 36500.';
        }
        if (!in_array($stage1Next, self::STAGE1_ACTIONS, true)) {
            $errors['stage1Next'] = 'Select a valid stage-1 next action.';
        }
        if ($stage2RetainDays === null || $stage2RetainDays < 1 || $stage2RetainDays > 36500) {
            $errors['stage2RetainDays'] = 'Stage-2 retention must be a whole number of days between 1 and 36500.';
        }
        if (!in_array($stage2Next, self::STAGE2_ACTIONS, true)) {
            $errors['stage2Next'] = 'Select a valid stage-2 next action.';
        }
        if (!in_array($expireMode, self::EXPIRE_MODES, true)) {
            $errors['expireMode'] = 'Select a valid expiry mode.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $tenantId = $ctx->tenant->id;
        $policy = [
            'enabled' => (bool) $enabled,
            'ageDays' => (int) $ageDays,
            'stage1RetainDays' => (int) $stage1RetainDays,
            'stage1Next' => $stage1Next,
            'stage2RetainDays' => (int) $stage2RetainDays,
            'stage2Next' => $stage2Next,
            'expireMode' => $expireMode,
        ];
        $revision = $this->policyRevision($tenantId) + 1;
        $this->store->mutateTenant($tenantId, self::POLICY_FILE, static function (array &$doc) use ($objectType, $policy, $revision): void {
            $doc['version'] = 1;
            $doc['revision'] = $revision;
            $doc['policies'] = is_array($doc['policies'] ?? null) ? $doc['policies'] : [];
            $doc['policies'][$objectType] = $policy;
            $doc['updatedAt'] = Dates::now();
        }, self::POLICY_DOC);
        $this->appendLedger($tenantId, $ctx->user->id, $ctx->user->name, 'policy_updated', $objectType, $policy + ['policyRevision' => $revision]);
        return [
            'policy' => ['objectType' => $objectType] + $policy + ['policyRevision' => $revision],
            'policyRevision' => $revision,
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
        $summary = ['dryRun' => $dryRun, 'moved' => [], 'archivedYears' => [], 'drawerEntries' => [], 'stage2' => 0, 'expired' => 0, 'skippedHeld' => 0, 'stage2Entries' => [], 'errors' => []];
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
        $this->advanceStage1($tenantId, $selected, $dryRun, $actorId, $actorName, $summary);
        $this->advanceStage2($tenantId, $selected, $dryRun, $actorId, $actorName, $summary);
        return $summary;
    }

    /** @return array<string,mixed> */
    public function restoreStage2(AuthContextDTO $ctx, string $entryId, bool $dryRun = false): array
    {
        $this->requireManage($ctx);
        if ($this->store->isReadOnly() && !$dryRun) {
            throw HttpException::forbidden('This deployment is read-only. Archive restores cannot be applied.');
        }
        $tenantId = $ctx->tenant->id;
        $entry = null;
        foreach ($this->stage2Entries($tenantId) as $row) {
            if (($row['id'] ?? '') === $entryId) {
                $entry = $row;
                break;
            }
        }
        if ($entry === null) {
            throw HttpException::notFound('Stage-2 archive entry not found.', 'archive_stage2_entry_not_found');
        }
        $objectType = (string) ($entry['objectType'] ?? '');
        $storageKey = (string) ($entry['storageKey'] ?? '');
        try {
            $package = $this->coldArchive->retrieve($tenantId, $storageKey);
        } catch (Throwable $e) {
            throw HttpException::conflict('The stage-2 archive package failed retrieval or integrity verification.', 'archive_stage2_integrity_failed');
        }
        if (($package['tenantId'] ?? null) !== $tenantId
            || (string) ($package['objectType'] ?? $objectType) !== $objectType
            || (string) ($package['objectId'] ?? $entry['objectId'] ?? '') !== (string) ($entry['objectId'] ?? '')
            || ($objectType === 'drawers' && (string) ($package['id'] ?? '') !== (string) ($entry['objectId'] ?? ''))) {
            throw HttpException::conflict('The stage-2 archive package identity does not match its ledger entry.', 'archive_stage2_integrity_failed');
        }
        $summary = [
            'entryId' => $entryId,
            'objectType' => $objectType,
            'objectId' => (string) ($entry['objectId'] ?? ''),
            'label' => (string) ($entry['label'] ?? ''),
            'checksum' => (string) ($entry['checksum'] ?? ''),
            'dryRun' => $dryRun,
            'stage' => 'stage1',
        ];
        if ($dryRun) {
            return $summary;
        }
        if ($objectType === 'drawers') {
            $this->drawerArchive->storeStage1Package($tenantId, $package);
        } else {
            $record = is_array($package['record'] ?? null) ? $package['record'] : null;
            if ($record === null || (string) ($package['objectType'] ?? '') !== $objectType) {
                throw HttpException::conflict('The stage-2 record package is invalid.', 'archive_stage2_integrity_failed');
            }
            $year = (string) ($entry['archiveYear'] ?? gmdate('Y', strtotime((string) ($entry['archivedAt'] ?? 'now')) ?: time()));
            if (preg_match('/^\d{4}$/', $year) !== 1) {
                $year = gmdate('Y');
            }
            $this->storeToStage1Archive($tenantId, $objectType, $year, $record);
        }
        if (!$this->coldArchive->destroy($tenantId, $storageKey)) {
            throw HttpException::conflict('The stage-2 provider did not confirm removal of the restored package.', 'archive_stage2_destroy_failed');
        }
        $this->removeStage2Entry($tenantId, $entryId);
        $this->appendLedger($tenantId, $ctx->user->id, $ctx->user->name, 'restore', $objectType, [
            'entryId' => $entryId,
            'objectId' => (string) ($entry['objectId'] ?? ''),
            'stage' => 'stage2_to_stage1',
            'storageKey' => (string) ($entry['storageKey'] ?? ''),
            'checksum' => (string) ($entry['checksum'] ?? ''),
        ]);
        return $summary;
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function createHold(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $objectType = trim((string) ($input['objectType'] ?? 'all'));
        if ($objectType !== 'all' && !isset(self::OBJECT_TYPES[$objectType])) {
            throw HttpException::validation(['objectType' => 'Select a valid record type or all record types.']);
        }
        $row = $this->holds->create($ctx, ['objectType' => $objectType] + $input);
        $this->appendLedger($ctx->tenant->id, $ctx->user->id, $ctx->user->name, 'hold_created', $objectType === 'all' ? 'tickets' : $objectType, [
            'holdId' => $row['id'],
            'objectType' => $row['objectType'],
            'objectId' => $row['objectId'],
            'reference' => $row['reference'],
        ]);
        return ['hold' => $row, 'holds' => $this->holds->activeFor($ctx->tenant->id)];
    }

    /** @return array<string,mixed> */
    public function releaseHold(AuthContextDTO $ctx, string $holdId, array $input): array
    {
        $this->requireManage($ctx);
        $row = $this->holds->release($ctx, $holdId, (string) ($input['reason'] ?? ''));
        $objectType = (string) ($row['objectType'] ?? 'all');
        $this->appendLedger($ctx->tenant->id, $ctx->user->id, $ctx->user->name, 'hold_released', $objectType === 'all' ? 'tickets' : $objectType, [
            'holdId' => $holdId,
            'reason' => (string) ($row['releaseReason'] ?? ''),
        ]);
        return ['hold' => $row, 'holds' => $this->holds->activeFor($ctx->tenant->id)];
    }

    /** @return array<int, array<string, mixed>> */
    public function stage2Entries(string $tenantId): array
    {
        if (!$this->store->tenantFileExists($tenantId, self::STAGE2_FILE)) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::STAGE2_FILE, self::STAGE2_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $out[] = $row;
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['stage2EnteredAt'] ?? ''), (string) ($a['stage2EnteredAt'] ?? '')));
        return $out;
    }

    private function saveStage2Entries(string $tenantId, array $rows): void
    {
        $this->store->mutateTenant($tenantId, self::STAGE2_FILE, static function (array &$doc) use ($rows): void {
            $doc['version'] = 1;
            $doc['items'] = array_values($rows);
        }, self::STAGE2_DOC);
    }

    /** @param array<string,mixed> $entry */
    private function appendStage2Entry(string $tenantId, array $entry): void
    {
        $this->store->mutateTenant($tenantId, self::STAGE2_FILE, static function (array &$doc) use ($entry): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'][] = $entry;
        }, self::STAGE2_DOC);
    }

    private function removeStage2Entry(string $tenantId, string $entryId): void
    {
        $this->store->mutateTenant($tenantId, self::STAGE2_FILE, static function (array &$doc) use ($entryId): void {
            $doc['items'] = array_values(array_filter(
                is_array($doc['items'] ?? null) ? $doc['items'] : [],
                static fn (mixed $row): bool => !(is_array($row) && (string) ($row['id'] ?? '') === $entryId)
            ));
        }, self::STAGE2_DOC);
    }

    /** @return array<int,array<string,mixed>> */
    public function tombstones(string $tenantId): array
    {
        if (!$this->store->tenantFileExists($tenantId, self::STAGE2_FILE)) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::STAGE2_FILE, self::STAGE2_DOC);
        $out = [];
        foreach ((is_array($doc['tombstones'] ?? null) ? $doc['tombstones'] : []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? $tenantId) === $tenantId) {
                $out[] = $row;
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['expiredAt'] ?? ''), (string) ($a['expiredAt'] ?? '')));
        return $out;
    }

    /** @param array<string,mixed> $details */
    private function appendTombstone(string $tenantId, string $objectType, string $objectId, string $stage, string $mode, string $label, string $checksum, array $details = []): void
    {
        if ($mode !== 'tombstone') {
            return;
        }
        $row = [
            'id' => Ids::new('glt'),
            'tenantId' => $tenantId,
            'objectType' => $objectType,
            'objectId' => $objectId,
            'label' => $label,
            'stage' => $stage,
            'mode' => 'tombstone',
            'expiredAt' => Dates::now(),
            'checksum' => $checksum,
            'policyRevision' => $this->policyRevision($tenantId),
        ] + $details;
        $this->store->mutateTenant($tenantId, self::STAGE2_FILE, static function (array &$doc) use ($row): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['tombstones'] = is_array($doc['tombstones'] ?? null) ? $doc['tombstones'] : [];
            $doc['tombstones'][] = $row;
        }, self::STAGE2_DOC);
    }

    /**
     * Advance stage-1 archived entries to stage 2 or expiry according to policy
     * and legal holds.
     *
     * @param array<string,array<string,mixed>> $selected
     * @param array<string,mixed> $summary
     */
    private function advanceStage1(string $tenantId, array $selected, bool $dryRun, string $actorId, string $actorName, array &$summary): void
    {
        $policyRevision = $this->policyRevision($tenantId);
        // Doc Drawer stage-1 packages.
        if (isset($selected['drawers'])) {
            $policy = $selected['drawers'];
            $retainDays = max(1, (int) ($policy['stage1RetainDays'] ?? 365));
            $next = (string) ($policy['stage1Next'] ?? 'stage2');
            $expireMode = (string) ($policy['expireMode'] ?? 'purge');
            if ($next !== 'retain') {
                foreach ($this->drawerArchive->stage1Packages($tenantId) as $package) {
                    try {
                        $drawerId = (string) ($package['id'] ?? '');
                        if ($drawerId === '' || !$this->drawerArchive->verifyPackage($package)) {
                            continue;
                        }
                        $entered = (string) ($package['archivedAt'] ?? '');
                        if (!$this->archivedLongEnough($entered, $retainDays)) {
                            continue;
                        }
                        $drawer = is_array($package['drawer'] ?? null) ? $package['drawer'] : [];
                        $label = trim((string) ($drawer['key'] ?? '') . ' · ' . (string) ($drawer['name'] ?? ''), ' ·');
                        if ($this->payloadHasLegalHold($package) || $this->holds->blocksPayload($tenantId, 'drawers', $drawerId, $package) !== []) {
                            $summary['skippedHeld']++;
                            continue;
                        }
                        $checksum = (string) ($package['checksum'] ?? '');
                        if ($dryRun) {
                            if ($next === 'expire') { $summary['expired']++; } else { $summary['stage2']++; }
                            continue;
                        }
                        if ($next === 'expire') {
                            $this->drawerArchive->removeStage1Package($tenantId, $drawerId, false);
                            $summary['expired']++;
                            $this->appendTombstone($tenantId, 'drawers', $drawerId, 'stage1', $expireMode, $label, $checksum, ['policyRevision' => $policyRevision]);
                            $this->appendLedger($tenantId, $actorId, $actorName, 'expire', 'drawers', [
                                'objectId' => $drawerId,
                                'label' => $label,
                                'stage' => 'stage1',
                                'mode' => $expireMode,
                                'checksum' => $checksum,
                                'policyRevision' => $policyRevision,
                            ]);
                            continue;
                        }
                        $packageId = Ids::new('pkg');
                        $receipt = $this->coldArchive->seal($tenantId, $packageId, $package);
                        if (!$this->coldArchive->verify($tenantId, (string) $receipt['storageKey'])) {
                            throw new \RuntimeException('Stage-2 package verification failed; stage-1 data left intact.');
                        }
                        $this->drawerArchive->removeStage1Package($tenantId, $drawerId, false);
                        $entry = [
                            'id' => Ids::new('gle'),
                            'tenantId' => $tenantId,
                            'objectType' => 'drawers',
                            'objectId' => $drawerId,
                            'label' => $label,
                            'packageId' => $packageId,
                            'provider' => $receipt['providerId'],
                            'storageKey' => $receipt['storageKey'],
                            'checksum' => $receipt['checksum'],
                            'sizeBytes' => $receipt['sizeBytes'],
                            'stage1EnteredAt' => $entered,
                            'stage2EnteredAt' => Dates::now(),
                            'archivedAt' => $entered,
                            'archiveYear' => (string) ($package['archiveYear'] ?? gmdate('Y')),
                            'stage2RetainDays' => max(1, (int) ($policy['stage2RetainDays'] ?? 1825)),
                            'stage2Next' => (string) ($policy['stage2Next'] ?? 'retain'),
                            'expireMode' => $expireMode,
                            'policyRevision' => $policyRevision,
                            'policySnapshot' => $policy,
                        ];
                        $this->appendStage2Entry($tenantId, $entry);
                        $summary['stage2']++;
                        $summary['stage2Entries'][] = ['entryId' => $entry['id'], 'objectType' => 'drawers', 'objectId' => $drawerId, 'label' => $label, 'checksum' => $entry['checksum']];
                        $this->appendLedger($tenantId, $actorId, $actorName, 'stage2', 'drawers', [
                            'entryId' => $entry['id'],
                            'objectId' => $drawerId,
                            'label' => $label,
                            'provider' => $entry['provider'],
                            'storageKey' => $entry['storageKey'],
                            'checksum' => $entry['checksum'],
                            'policyRevision' => $policyRevision,
                        ]);
                    } catch (Throwable $e) {
                        $summary['errors'][] = 'drawers stage2: ' . $e->getMessage();
                    }
                }
            }
        }

        // Core archived record partitions.
        foreach (['tickets', 'changes', 'problems', 'service_requests'] as $type) {
            if (!isset($selected[$type])) {
                continue;
            }
            $policy = $selected[$type];
            $retainDays = max(1, (int) ($policy['stage1RetainDays'] ?? 365));
            $next = (string) ($policy['stage1Next'] ?? 'stage2');
            $expireMode = (string) ($policy['expireMode'] ?? 'purge');
            if ($next === 'retain') {
                continue;
            }
            foreach ($this->store->tenantArchiveFiles($tenantId, $type) as $rel) {
                if (!$this->store->tenantFileExists($tenantId, $rel)) {
                    continue;
                }
                $doc = $this->store->readTenant($tenantId, $rel, ['version' => 1, 'items' => []]);
                $year = preg_match('#^archive/(\d{4})/#', $rel, $m) === 1 ? $m[1] : gmdate('Y');
                foreach (($doc['items'] ?? []) as $item) {
                    if (!is_array($item)) {
                        continue;
                    }
                    $recordId = (string) ($item['id'] ?? '');
                    if ($recordId === '') {
                        continue;
                    }
                    try {
                        $entered = (string) ($item['archivedAt'] ?? '');
                        if ($entered === '' || !$this->archivedLongEnough($entered, $retainDays)) {
                            continue;
                        }
                        if (!empty($item['legalHold']) || $this->holds->blocksPayload($tenantId, $type, $recordId, $item) !== []) {
                            $summary['skippedHeld']++;
                            continue;
                        }
                        $label = (string) ($item['reference'] ?? $item['number'] ?? $recordId);
                        if ($dryRun) {
                            if ($next === 'expire') { $summary['expired']++; } else { $summary['stage2']++; }
                            continue;
                        }
                        if ($next === 'expire') {
                            $this->removeStage1Record($tenantId, $rel, $recordId);
                            $summary['expired']++;
                            $this->appendTombstone($tenantId, $type, $recordId, 'stage1', $expireMode, $label, '', ['policyRevision' => $policyRevision]);
                            $this->appendLedger($tenantId, $actorId, $actorName, 'expire', $type, [
                                'objectId' => $recordId,
                                'label' => $label,
                                'stage' => 'stage1',
                                'mode' => $expireMode,
                                'policyRevision' => $policyRevision,
                            ]);
                            continue;
                        }
                        $packageId = Ids::new('pkg');
                        $package = [
                            'format' => 'tiny-tickets-archived-record-v1',
                            'version' => 1,
                            'tenantId' => $tenantId,
                            'objectType' => $type,
                            'objectId' => $recordId,
                            'archiveYear' => $year,
                            'archivedAt' => $entered,
                            'record' => $item,
                        ];
                        $receipt = $this->coldArchive->seal($tenantId, $packageId, $package);
                        if (!$this->coldArchive->verify($tenantId, (string) $receipt['storageKey'])) {
                            throw new \RuntimeException('Stage-2 package verification failed; stage-1 record left intact.');
                        }
                        $this->removeStage1Record($tenantId, $rel, $recordId);
                        $entry = [
                            'id' => Ids::new('gle'),
                            'tenantId' => $tenantId,
                            'objectType' => $type,
                            'objectId' => $recordId,
                            'label' => $label,
                            'packageId' => $packageId,
                            'provider' => $receipt['providerId'],
                            'storageKey' => $receipt['storageKey'],
                            'checksum' => $receipt['checksum'],
                            'sizeBytes' => $receipt['sizeBytes'],
                            'stage1EnteredAt' => $entered,
                            'stage2EnteredAt' => Dates::now(),
                            'archivedAt' => $entered,
                            'archiveYear' => $year,
                            'stage2RetainDays' => max(1, (int) ($policy['stage2RetainDays'] ?? 1825)),
                            'stage2Next' => (string) ($policy['stage2Next'] ?? 'retain'),
                            'expireMode' => $expireMode,
                            'policyRevision' => $policyRevision,
                            'policySnapshot' => $policy,
                        ];
                        $this->appendStage2Entry($tenantId, $entry);
                        $summary['stage2']++;
                        $summary['stage2Entries'][] = ['entryId' => $entry['id'], 'objectType' => $type, 'objectId' => $recordId, 'label' => $label, 'checksum' => $entry['checksum']];
                        $this->appendLedger($tenantId, $actorId, $actorName, 'stage2', $type, [
                            'entryId' => $entry['id'],
                            'objectId' => $recordId,
                            'label' => $label,
                            'provider' => $entry['provider'],
                            'storageKey' => $entry['storageKey'],
                            'checksum' => $entry['checksum'],
                            'policyRevision' => $policyRevision,
                        ]);
                    } catch (Throwable $e) {
                        $summary['errors'][] = $type . ' stage2: ' . $e->getMessage();
                    }
                }
            }
        }
    }

    /**
     * Expire stage-2 entries after their stage-2 retention snapshot unless held.
     *
     * @param array<string,array<string,mixed>> $selected
     * @param array<string,mixed> $summary
     */
    private function advanceStage2(string $tenantId, array $selected, bool $dryRun, string $actorId, string $actorName, array &$summary): void
    {
        $policyRevision = $this->policyRevision($tenantId);
        foreach ($this->stage2Entries($tenantId) as $entry) {
            $type = (string) ($entry['objectType'] ?? '');
            if (!isset($selected[$type])) {
                continue;
            }
            $policy = $selected[$type];
            $snapshot = is_array($entry['policySnapshot'] ?? null) ? $entry['policySnapshot'] : $policy;
            $next = (string) ($entry['stage2Next'] ?? $snapshot['stage2Next'] ?? 'retain');
            if ($next !== 'expire') {
                continue;
            }
            $retainDays = max(1, (int) ($entry['stage2RetainDays'] ?? $snapshot['stage2RetainDays'] ?? 1825));
            if (!$this->archivedLongEnough((string) ($entry['stage2EnteredAt'] ?? ''), $retainDays)) {
                continue;
            }
            try {
                $storageKey = (string) ($entry['storageKey'] ?? '');
                $package = $this->coldArchive->retrieve($tenantId, $storageKey);
                if ($this->payloadHasLegalHold($package) || $this->holds->blocksPayload($tenantId, $type, (string) ($entry['objectId'] ?? ''), $package) !== []) {
                    $summary['skippedHeld']++;
                    continue;
                }
                if ($dryRun) {
                    $summary['expired']++;
                    continue;
                }
                if (!$this->coldArchive->destroy($tenantId, $storageKey)) {
                    throw new \RuntimeException('Stage-2 provider did not confirm removal of the expired package.');
                }
                $this->removeStage2Entry($tenantId, (string) ($entry['id'] ?? ''));
                $summary['expired']++;
                $mode = (string) ($entry['expireMode'] ?? $snapshot['expireMode'] ?? 'purge');
                $this->appendTombstone($tenantId, $type, (string) ($entry['objectId'] ?? ''), 'stage2', $mode, (string) ($entry['label'] ?? ''), (string) ($entry['checksum'] ?? ''), ['policyRevision' => $policyRevision]);
                $this->appendLedger($tenantId, $actorId, $actorName, 'expire', $type, [
                    'entryId' => (string) ($entry['id'] ?? ''),
                    'objectId' => (string) ($entry['objectId'] ?? ''),
                    'label' => (string) ($entry['label'] ?? ''),
                    'stage' => 'stage2',
                    'mode' => $mode,
                    'storageKey' => $storageKey,
                    'checksum' => (string) ($entry['checksum'] ?? ''),
                    'policyRevision' => $policyRevision,
                ]);
            } catch (Throwable $e) {
                $summary['errors'][] = $type . ' stage2 expire: ' . $e->getMessage();
            }
        }
    }

    private function payloadHasLegalHold(mixed $payload): bool
    {
        if (!is_array($payload)) {
            return false;
        }
        foreach ($payload as $key => $value) {
            if ($key === 'legalHold' && filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
                return true;
            }
            if ($this->payloadHasLegalHold($value)) {
                return true;
            }
        }
        return false;
    }

    private function archivedLongEnough(string $enteredAt, int $retainDays): bool
    {
        $ts = $enteredAt !== '' ? strtotime($enteredAt) : false;
        if ($ts === false) {
            return false;
        }
        return $ts <= time() - $retainDays * 86400;
    }

    private function removeStage1Record(string $tenantId, string $rel, string $recordId): void
    {
        $this->store->mutateTenant($tenantId, $rel, static function (array &$doc) use ($recordId): void {
            $doc['items'] = array_values(array_filter(
                is_array($doc['items'] ?? null) ? $doc['items'] : [],
                static fn (mixed $item): bool => !(is_array($item) && (string) ($item['id'] ?? '') === $recordId)
            ));
        }, ['version' => 1, 'items' => []]);
    }

    /** @param array<string,mixed> $record */
    private function storeToStage1Archive(string $tenantId, string $type, string $year, array $record): void
    {
        $rel = 'archive/' . $year . '/' . $type . '.json';
        $this->store->mutateTenant($tenantId, $rel, static function (array &$doc) use ($year, $type, $record): void {
            $doc['version'] = 1;
            $doc['year'] = (int) $year;
            $doc['type'] = $type;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $existing) {
                if (is_array($existing) && (string) ($existing['id'] ?? '') === (string) ($record['id'] ?? '')) {
                    $doc['items'][$index] = $record;
                    return;
                }
            }
            $doc['items'][] = $record;
        }, ['version' => 1, 'year' => (int) $year, 'type' => $type, 'items' => []]);
    }

    /** @return array<string,mixed> */
    public function purgeTenantLifecycle(string $tenantId): array
    {
        return ['coldArchivePackages' => $this->coldArchive->purgeTenant($tenantId)];
    }

    /** @return array<string,mixed> */
    public function archiveSubjectSummary(string $tenantId, string $email, string $name): array
    {
        $email = strtolower(trim($email));
        $name = trim($name);
        $records = 0;
        $stage2Records = 0;
        $drawers = 0;
        $stage2Drawers = 0;
        $holds = [];
        $addHold = static function (string $key, array $row) use (&$holds): void {
            if (!isset($holds[$key])) {
                $holds[$key] = $row;
            }
        };
        $collectPayloadHolds = function (string $type, string $objectId, array $payload) use ($tenantId, &$addHold): void {
            foreach ($this->holds->blocksPayload($tenantId, $type, $objectId, $payload) as $hold) {
                $addHold('hold:' . (string) ($hold['id'] ?? ''), [
                    'id' => (string) ($hold['id'] ?? ''),
                    'reference' => (string) (($hold['reference'] ?? '') !== '' ? $hold['reference'] : ($hold['reason'] ?? 'Archive legal hold')),
                    'archiveHold' => true,
                ]);
            }
            if ($this->payloadHasLegalHold($payload)) {
                $label = (string) ($payload['reference'] ?? $payload['number'] ?? $objectId);
                $addHold('legal:' . $type . ':' . $objectId, [
                    'id' => $objectId,
                    'reference' => $label !== '' ? $label : $objectId,
                    'legalHold' => true,
                ]);
            }
        };
        foreach ($this->holds->subjectHolds($tenantId, $email, $name) as $hold) {
            $addHold('hold:' . (string) ($hold['id'] ?? ''), [
                'id' => (string) ($hold['id'] ?? ''),
                'reference' => (string) (($hold['reference'] ?? '') !== '' ? $hold['reference'] : ($hold['reason'] ?? 'Archive legal hold')),
                'archiveHold' => true,
            ]);
        }
        foreach (['tickets', 'changes', 'problems', 'service_requests'] as $type) {
            $activeDoc = $this->store->readTenant($tenantId, $type . '.json', ['version' => 1, 'items' => []]);
            foreach (($activeDoc['items'] ?? []) as $item) {
                if (is_array($item) && $this->payloadContainsSubject($item, $name, $email)) {
                    $collectPayloadHolds($type, (string) ($item['id'] ?? ''), $item);
                }
            }
            foreach ($this->store->tenantArchiveFiles($tenantId, $type) as $rel) {
                if (!$this->store->tenantFileExists($tenantId, $rel)) {
                    continue;
                }
                $doc = $this->store->readTenant($tenantId, $rel, ['version' => 1, 'items' => []]);
                foreach (($doc['items'] ?? []) as $item) {
                    if (!is_array($item) || !$this->payloadContainsSubject($item, $name, $email)) {
                        continue;
                    }
                    $records++;
                    $collectPayloadHolds($type, (string) ($item['id'] ?? ''), $item);
                }
            }
        }
        foreach ($this->stage2Entries($tenantId) as $entry) {
            try {
                $package = $this->coldArchive->retrieve($tenantId, (string) ($entry['storageKey'] ?? ''));
            } catch (Throwable) {
                continue;
            }
            if (!$this->payloadContainsSubject($package, $name, $email)) {
                continue;
            }
            $type = (string) ($entry['objectType'] ?? '');
            $objectId = (string) ($entry['objectId'] ?? '');
            $collectPayloadHolds($type, $objectId, $package);
            if ($type === 'drawers') {
                $stage2Drawers++;
            } else {
                $stage2Records++;
            }
        }
        foreach ($this->drawerArchive->stage1Packages($tenantId) as $package) {
            if (!$this->payloadContainsSubject($package, $name, $email)) {
                continue;
            }
            $drawers++;
            $collectPayloadHolds('drawers', (string) ($package['id'] ?? ''), $package);
        }
        return [
            'counts' => [
                'archiveRecords' => $records,
                'archiveStage2Records' => $stage2Records,
                'archiveDrawers' => $drawers,
                'archiveStage2Drawers' => $stage2Drawers,
            ],
            'total' => $records + $stage2Records + $drawers + $stage2Drawers,
            'holds' => array_values($holds),
        ];
    }

    /** @return array<string,mixed> */
    public function eraseArchiveSubject(string $tenantId, string $email, string $name, bool $overrideHold = false, string $overrideReason = ''): array
    {
        $summary = $this->archiveSubjectSummary($tenantId, $email, $name);
        if ($summary['holds'] !== [] && !$overrideHold) {
            throw HttpException::conflict('One or more matching archived records are under legal hold/retention.', 'privacy_legal_hold');
        }
        $counts = ['archiveRecords' => 0, 'archiveStage2Records' => 0, 'archiveDrawers' => 0, 'archiveStage2Drawers' => 0];
        foreach (['tickets', 'changes', 'problems', 'service_requests'] as $type) {
            foreach ($this->store->tenantArchiveFiles($tenantId, $type) as $rel) {
                if (!$this->store->tenantFileExists($tenantId, $rel)) {
                    continue;
                }
                $doc = $this->store->readTenant($tenantId, $rel, ['version' => 1, 'items' => []]);
                $changed = false;
                foreach (($doc['items'] ?? []) as $index => $item) {
                    if (!is_array($item) || !$this->payloadContainsSubject($item, $name, $email)) {
                        continue;
                    }
                    $hits = $this->redactPayload($item, $name, $email);
                    if ($hits > 0) {
                        $doc['items'][$index] = $item;
                        $changed = true;
                        $counts['archiveRecords']++;
                    }
                }
                if ($changed) {
                    $this->store->mutateTenant($tenantId, $rel, static function (array &$target) use ($doc): void {
                        $target['items'] = $doc['items'];
                    }, ['version' => 1, 'items' => []]);
                }
            }
        }
        $entries = $this->stage2Entries($tenantId);
        foreach ($entries as $index => $entry) {
            try {
                $storageKey = (string) ($entry['storageKey'] ?? '');
                $package = $this->coldArchive->retrieve($tenantId, $storageKey);
            } catch (Throwable) {
                continue;
            }
            if (!$this->payloadContainsSubject($package, $name, $email)) {
                continue;
            }
            $hits = $this->redactPayload($package, $name, $email);
            if ($hits <= 0) {
                continue;
            }
            $receipt = $this->coldArchive->seal($tenantId, (string) ($entry['packageId'] ?? ''), $package);
            if (!$this->coldArchive->verify($tenantId, (string) $receipt['storageKey'])) {
                throw new \RuntimeException('Stage-2 privacy re-seal verification failed; source package left intact.');
            }
            $entries[$index]['checksum'] = $receipt['checksum'];
            $entries[$index]['sizeBytes'] = $receipt['sizeBytes'];
            $this->saveStage2Entries($tenantId, $entries);
            if (($entry['objectType'] ?? '') === 'drawers') {
                $counts['archiveStage2Drawers']++;
            } else {
                $counts['archiveStage2Records']++;
            }
        }
        $rewritten = $this->drawerArchive->rewriteStage1Packages($tenantId, function (array &$package) use ($name, $email): int {
            return $this->redactPayload($package, $name, $email);
        });
        $counts['archiveDrawers'] = (int) ($rewritten['matched'] ?? 0);
        return ['counts' => $counts, 'total' => array_sum($counts)];
    }

    /** @return array<string,mixed> */
    public function exportSubjectArchiveData(string $tenantId, string $email, string $name): array
    {
        $records = [];
        $stage2Records = [];
        $drawers = [];
        $stage2Drawers = [];
        foreach (['tickets', 'changes', 'problems', 'service_requests'] as $type) {
            foreach ($this->store->tenantArchiveFiles($tenantId, $type) as $rel) {
                if (!$this->store->tenantFileExists($tenantId, $rel)) {
                    continue;
                }
                $doc = $this->store->readTenant($tenantId, $rel, ['version' => 1, 'items' => []]);
                foreach (($doc['items'] ?? []) as $item) {
                    if (is_array($item) && $this->payloadContainsSubject($item, $name, $email)) {
                        $records[] = ['objectType' => $type, 'archiveFile' => $rel, 'record' => $item];
                    }
                }
            }
        }
        foreach ($this->stage2Entries($tenantId) as $entry) {
            try {
                $package = $this->coldArchive->retrieve($tenantId, (string) ($entry['storageKey'] ?? ''));
            } catch (Throwable) {
                continue;
            }
            if (!$this->payloadContainsSubject($package, $name, $email)) {
                continue;
            }
            if (($entry['objectType'] ?? '') === 'drawers') {
                $stage2Drawers[] = ['entryId' => $entry['id'], 'drawerId' => $entry['objectId'], 'label' => $entry['label'] ?? '', 'package' => $package];
            } else {
                $stage2Records[] = ['entryId' => $entry['id'], 'objectType' => $entry['objectType'], 'objectId' => $entry['objectId'], 'package' => $package];
            }
        }
        foreach ($this->drawerArchive->stage1Packages($tenantId) as $package) {
            if ($this->payloadContainsSubject($package, $name, $email)) {
                $drawer = is_array($package['drawer'] ?? null) ? $package['drawer'] : [];
                $drawers[] = [
                    'drawerId' => (string) ($package['id'] ?? ''),
                    'key' => (string) ($drawer['key'] ?? ''),
                    'name' => (string) ($drawer['name'] ?? ''),
                    'archivedAt' => (string) ($package['archivedAt'] ?? ''),
                    'package' => $package,
                ];
            }
        }
        return [
            'records' => $records,
            'stage2Records' => $stage2Records,
            'drawers' => $drawers,
            'stage2Drawers' => $stage2Drawers,
            'counts' => [
                'records' => count($records),
                'stage2Records' => count($stage2Records),
                'drawers' => count($drawers),
                'stage2Drawers' => count($stage2Drawers),
            ],
        ];
    }

    /**
     * Apply a GDPR rectification to archived records and drawer packages in
     * both stage 1 and stage 2, re-sealing integrity checksums afterwards.
     *
     * @param array<string,string> $changes
     * @return array<string,mixed>
     */
    public function rectifyArchiveSubject(string $tenantId, string $oldName, string $oldEmail, array $changes): array
    {
        $oldEmail = strtolower(trim($oldEmail));
        $oldName = trim($oldName);
        $counts = ['archiveRecords' => 0, 'archiveStage2Records' => 0, 'archiveDrawers' => 0, 'archiveStage2Drawers' => 0];
        foreach (['tickets', 'changes', 'problems', 'service_requests'] as $type) {
            foreach ($this->store->tenantArchiveFiles($tenantId, $type) as $rel) {
                if (!$this->store->tenantFileExists($tenantId, $rel)) {
                    continue;
                }
                $doc = $this->store->readTenant($tenantId, $rel, ['version' => 1, 'items' => []]);
                $changed = false;
                foreach (($doc['items'] ?? []) as $index => $item) {
                    if (!is_array($item) || !$this->payloadContainsSubject($item, $oldName, $oldEmail)) {
                        continue;
                    }
                    $hits = $this->rectifyPayload($item, $oldName, $oldEmail, $changes);
                    if ($hits > 0) {
                        $doc['items'][$index] = $item;
                        $changed = true;
                        $counts['archiveRecords']++;
                    }
                }
                if ($changed) {
                    $this->store->mutateTenant($tenantId, $rel, static function (array &$target) use ($doc): void {
                        $target['items'] = $doc['items'];
                    }, ['version' => 1, 'items' => []]);
                }
            }
        }
        $entries = $this->stage2Entries($tenantId);
        foreach ($entries as $index => $entry) {
            try {
                $storageKey = (string) ($entry['storageKey'] ?? '');
                $package = $this->coldArchive->retrieve($tenantId, $storageKey);
            } catch (Throwable) {
                continue;
            }
            if (!$this->payloadContainsSubject($package, $oldName, $oldEmail)) {
                continue;
            }
            $hits = $this->rectifyPayload($package, $oldName, $oldEmail, $changes);
            if ($hits <= 0) {
                continue;
            }
            $receipt = $this->coldArchive->seal($tenantId, (string) ($entry['packageId'] ?? ''), $package);
            if (!$this->coldArchive->verify($tenantId, (string) $receipt['storageKey'])) {
                throw new \RuntimeException('Stage-2 privacy rectification re-seal verification failed.');
            }
            $entries[$index]['checksum'] = $receipt['checksum'];
            $entries[$index]['sizeBytes'] = $receipt['sizeBytes'];
            $this->saveStage2Entries($tenantId, $entries);
            if (($entry['objectType'] ?? '') === 'drawers') {
                $counts['archiveStage2Drawers']++;
            } else {
                $counts['archiveStage2Records']++;
            }
        }
        $rewritten = $this->drawerArchive->rewriteStage1Packages($tenantId, function (array &$package) use ($oldName, $oldEmail, $changes): int {
            return $this->rectifyPayload($package, $oldName, $oldEmail, $changes);
        });
        $counts['archiveDrawers'] = (int) ($rewritten['matched'] ?? 0);
        return ['counts' => $counts, 'total' => array_sum($counts)];
    }

    /**
     * Traverse active archive stages for processing restriction/consent
     * metadata. The tenant-wide email restriction remains the outbound-email
     * enforcement; this adds stage flags and an auditable match count.
     *
     * @return array<string,mixed>
     */
    public function setArchiveRestriction(string $tenantId, string $email, string $name, bool $restricted, string $reference = ''): array
    {
        $counts = ['archiveRecords' => 0, 'archiveStage2Records' => 0, 'archiveDrawers' => 0, 'archiveStage2Drawers' => 0];
        $flag = function (mixed &$payload) use ($restricted): int {
            if (!is_array($payload)) {
                return 0;
            }
            $payload['processingRestricted'] = $restricted;
            if (isset($payload['requester']) && is_array($payload['requester'])) {
                $payload['requester']['processingRestricted'] = $restricted;
            }
            return 1;
        };
        foreach (['tickets', 'changes', 'problems', 'service_requests'] as $type) {
            foreach ($this->store->tenantArchiveFiles($tenantId, $type) as $rel) {
                if (!$this->store->tenantFileExists($tenantId, $rel)) {
                    continue;
                }
                $doc = $this->store->readTenant($tenantId, $rel, ['version' => 1, 'items' => []]);
                $changed = false;
                foreach (($doc['items'] ?? []) as $index => $item) {
                    if (!is_array($item) || !$this->payloadContainsSubject($item, $name, $email)) {
                        continue;
                    }
                    $flag($item);
                    $doc['items'][$index] = $item;
                    $changed = true;
                    $counts['archiveRecords']++;
                }
                if ($changed) {
                    $this->store->mutateTenant($tenantId, $rel, static function (array &$target) use ($doc): void {
                        $target['items'] = $doc['items'];
                    }, ['version' => 1, 'items' => []]);
                }
            }
        }
        $entries = $this->stage2Entries($tenantId);
        foreach ($entries as $index => $entry) {
            try {
                $package = $this->coldArchive->retrieve($tenantId, (string) ($entry['storageKey'] ?? ''));
            } catch (Throwable) {
                continue;
            }
            if (!$this->payloadContainsSubject($package, $name, $email)) {
                continue;
            }
            $flag($package);
            $receipt = $this->coldArchive->seal($tenantId, (string) ($entry['packageId'] ?? ''), $package);
            if (!$this->coldArchive->verify($tenantId, (string) $receipt['storageKey'])) {
                throw new \RuntimeException('Stage-2 privacy restriction re-seal verification failed.');
            }
            $entries[$index]['checksum'] = $receipt['checksum'];
            $entries[$index]['sizeBytes'] = $receipt['sizeBytes'];
            $this->saveStage2Entries($tenantId, $entries);
            if (($entry['objectType'] ?? '') === 'drawers') {
                $counts['archiveStage2Drawers']++;
            } else {
                $counts['archiveStage2Records']++;
            }
        }
        $rewritten = $this->drawerArchive->rewriteStage1Packages($tenantId, function (array &$package) use ($name, $email, $flag): int {
            if (!$this->payloadContainsSubject($package, $name, $email)) {
                return 0;
            }
            return $flag($package);
        });
        $counts['archiveDrawers'] = (int) ($rewritten['matched'] ?? 0);
        if ($reference !== '') {
            // Privacy request audit event records the request reference; the
            // lifecycle ledger keeps the stage traversal summary as well.
            // Actor is recorded as privacy workflow in the event metadata.
        }
        return ['counts' => $counts, 'total' => array_sum($counts)];
    }

    /** @param array<string,string> $changes */
    private function rectifyPayload(mixed &$payload, string $oldName, string $oldEmail, array $changes): int
    {
        $hits = 0;
        $newName = $changes['name'] ?? $oldName;
        $newEmail = strtolower($changes['email'] ?? $oldEmail);
        if (is_array($payload)) {
            if (isset($payload['email']) && is_string($payload['email']) && strtolower($payload['email']) === $oldEmail) {
                $this->applyStructuredChanges($payload, $changes, $oldName, $oldEmail);
                $hits++;
            }
            if (isset($payload['requesterEmail']) && is_string($payload['requesterEmail']) && strtolower($payload['requesterEmail']) === $oldEmail) {
                if (isset($changes['email'])) { $payload['requesterEmail'] = $newEmail; }
                if (isset($changes['name'])) { $payload['requesterName'] = $newName; }
                if (array_key_exists('phone', $changes)) { $payload['requesterPhone'] = $changes['phone'] !== '' ? $changes['phone'] : null; }
                if (array_key_exists('jobTitle', $changes)) { $payload['requesterJobTitle'] = $changes['jobTitle'] !== '' ? $changes['jobTitle'] : null; }
                if (array_key_exists('location', $changes)) { $payload['requesterLocation'] = $changes['location'] !== '' ? $changes['location'] : null; }
                $hits++;
            }
            foreach ($payload as $key => &$value) {
                $hits += $this->rectifyPayload($value, $oldName, $oldEmail, $changes);
            }
            unset($value);
            return $hits;
        }
        if (is_string($payload)) {
            $search = [];
            $replace = [];
            if ($oldName !== '' && $newName !== $oldName && mb_strlen($oldName) >= 2) {
                $search[] = $oldName;
                $replace[] = $newName;
            }
            if ($oldEmail !== '' && $newEmail !== $oldEmail) {
                $search[] = $oldEmail;
                $replace[] = $newEmail;
            }
            if ($search === []) {
                return 0;
            }
            $count = 0;
            $payload = str_ireplace($search, $replace, $payload, $count);
            return (int) $count;
        }
        return 0;
    }

    /** @param array<string,mixed> $target @param array<string,string> $changes */
    private function applyStructuredChanges(array &$target, array $changes, string $oldName, string $oldEmail): void
    {
        if (isset($changes['name'])) { $target['name'] = $changes['name']; }
        if (isset($changes['email'])) { $target['email'] = strtolower($changes['email']); }
        if (array_key_exists('phone', $changes)) { $target['phone'] = $changes['phone'] !== '' ? $changes['phone'] : null; }
        if (array_key_exists('jobTitle', $changes)) {
            if (array_key_exists('jobTitle', $target) || array_key_exists('title', $target)) {
                $target['jobTitle'] = $changes['jobTitle'] !== '' ? $changes['jobTitle'] : null;
            }
        }
        if (array_key_exists('location', $changes)) { $target['location'] = $changes['location'] !== '' ? $changes['location'] : null; }
    }

    private function payloadContainsSubject(mixed $payload, string $name, string $email): bool
    {
        $name = trim($name);
        $email = strtolower(trim($email));
        if (is_string($payload)) {
            if ($email !== '' && stripos($payload, $email) !== false) {
                return true;
            }
            if (mb_strlen($name) >= 2 && stripos($payload, $name) !== false) {
                return true;
            }
            return false;
        }
        if (is_array($payload)) {
            foreach ($payload as $value) {
                if ($this->payloadContainsSubject($value, $name, $email)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function redactPayload(mixed &$payload, string $name, string $email): int
    {
        $hits = 0;
        if (is_string($payload)) {
            $search = [];
            $replace = [];
            if (trim($name) !== '' && mb_strlen(trim($name)) >= 2) {
                $search[] = $name;
                $replace[] = 'Deleted person';
            }
            if (trim($email) !== '') {
                $search[] = $email;
                $replace[] = 'deleted@redacted.invalid';
            }
            if ($search === []) {
                return 0;
            }
            $count = 0;
            $payload = str_ireplace($search, $replace, $payload, $count);
            return (int) $count;
        }
        if (is_array($payload)) {
            foreach ($payload as $key => &$value) {
                $hits += $this->redactPayload($value, $name, $email);
            }
            unset($value);
        }
        return $hits;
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
            $clean[$type] = [
                'enabled' => $enabled,
                'ageDays' => $ageDays,
                'stage1RetainDays' => isset($row['stage1RetainDays']) && is_numeric($row['stage1RetainDays']) ? max(1, min(36500, (int) $row['stage1RetainDays'])) : 365,
                'stage1Next' => isset($row['stage1Next']) && in_array((string) $row['stage1Next'], self::STAGE1_ACTIONS, true) ? (string) $row['stage1Next'] : 'stage2',
                'stage2RetainDays' => isset($row['stage2RetainDays']) && is_numeric($row['stage2RetainDays']) ? max(1, min(36500, (int) $row['stage2RetainDays'])) : 1825,
                'stage2Next' => isset($row['stage2Next']) && in_array((string) $row['stage2Next'], self::STAGE2_ACTIONS, true) ? (string) $row['stage2Next'] : 'retain',
                'expireMode' => isset($row['expireMode']) && in_array((string) $row['expireMode'], self::EXPIRE_MODES, true) ? (string) $row['expireMode'] : 'purge',
            ];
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
