<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use Throwable;
use TinyTickets\Archive\ArchiveObjectProviderRegistry;
use TinyTickets\Contracts\ArchiveObjectProviderInterface;
use TinyTickets\Contracts\ArchiveStorageProviderInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Governance records/data lifecycle coordinator.
 *
 * Provider-driven lifecycle engine: archive providers declare object types and
 * own stage-1 storage, while this service applies tenant policies, advances
 * stage-1 entries to stage-2 cold storage, handles expiry/review/anonymisation,
 * allocates reviews and four-eyes approval requests, and exposes cross-stage
 * privacy traversal helpers.
 */
final class DataLifecycleService
{
    public const POLICY_FILE = 'governance_lifecycle_policies.json';
    public const LEDGER_FILE = 'governance_lifecycle_ledger.json';
    public const STAGE2_FILE = 'governance_lifecycle_stage2.json';
    public const REVIEW_FILE = 'governance_lifecycle_reviews.json';
    public const APPROVAL_FILE = 'governance_lifecycle_approvals.json';
    private const POLICY_DOC = ['version' => 1, 'revision' => 1, 'policies' => []];
    private const LEDGER_DOC = ['version' => 1, 'items' => []];
    private const STAGE2_DOC = ['version' => 1, 'items' => [], 'tombstones' => []];
    private const REVIEW_DOC = ['version' => 1, 'items' => []];
    private const APPROVAL_DOC = ['version' => 1, 'items' => []];
    private const MAX_LEDGER = 500;

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ArchiveStorageProviderInterface $coldArchive,
        private readonly ArchiveHoldService $holds,
        private readonly ArchiveObjectProviderRegistry $providers,
        private readonly ItsmConfig $config,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?AppEventService $events = null,
    ) {
    }

    public function authorization(): AuthorizationService
    {
        if ($this->authorization === null) {
            throw new \RuntimeException('Governance authorization service is not configured.');
        }
        return $this->authorization;
    }

    public function canView(AuthContextDTO $ctx): bool
    {
        return GovernancePolicies::can($ctx, 'governance_lifecycle', 'read');
    }

    public function canManage(AuthContextDTO $ctx): bool
    {
        return GovernancePolicies::can($ctx, 'governance_lifecycle', 'manage');
    }

    public function canApprove(AuthContextDTO $ctx): bool
    {
        return GovernancePolicies::can($ctx, 'governance_lifecycle', 'approve');
    }

    /** @return array<string, bool> */
    public function accessPayload(AuthContextDTO $ctx): array
    {
        return GovernancePolicies::accessMap($ctx, 'governance_lifecycle', GovernancePolicies::lifecycleObject($ctx->tenant->id));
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

    /** @return array<string,array<string,mixed>> */
    public function objectTypes(): array
    {
        return $this->providers->descriptors();
    }

    /** @return array<int,array{id:string,label:string}> */
    public function stage1Actions(): array
    {
        return $this->configuredActions('stage1Actions', [
            ['id' => 'stage2', 'label' => 'Move to long-term stage 2'],
            ['id' => 'expire', 'label' => 'Expire after stage-1 retention'],
            ['id' => 'retain', 'label' => 'Retain in stage 1'],
            ['id' => 'review', 'label' => 'Flag for governance review'],
            ['id' => 'anonymize', 'label' => 'Anonymise in place'],
        ]);
    }

    /** @return array<int,array{id:string,label:string}> */
    public function stage2Actions(): array
    {
        return $this->configuredActions('stage2Actions', [
            ['id' => 'retain', 'label' => 'Retain in long-term storage'],
            ['id' => 'expire', 'label' => 'Expire after stage-2 retention'],
            ['id' => 'review', 'label' => 'Flag for governance review'],
            ['id' => 'anonymize', 'label' => 'Anonymise in place'],
        ]);
    }

    /** @return array<int,array{id:string,label:string}> */
    public function expireModes(): array
    {
        return $this->configuredActions('expireModes', [
            ['id' => 'purge', 'label' => 'Purge package and leave ledger entry'],
            ['id' => 'tombstone', 'label' => 'Tombstone (purge payload, keep minimal audit record)'],
            ['id' => 'anonymize', 'label' => 'Anonymise payload and retain anonymised record'],
        ]);
    }

    /** @return array<int,array{id:string,label:string}> */
    public function approvalActions(): array
    {
        return $this->configuredActions('approvalActions', [
            ['id' => 'early_expire', 'label' => 'Early expire archive entry'],
            ['id' => 'early_anonymise', 'label' => 'Early anonymise archive entry'],
            ['id' => 'hold_release', 'label' => 'Release legal hold (four-eyes)'],
        ]);
    }

    /** @return string[] */
    private function stage1ActionIds(): array
    {
        return array_column($this->stage1Actions(), 'id');
    }

    /** @return string[] */
    private function stage2ActionIds(): array
    {
        return array_column($this->stage2Actions(), 'id');
    }

    /** @return string[] */
    private function expireModeIds(): array
    {
        return array_column($this->expireModes(), 'id');
    }

    /** @return string[] */
    private function approvalActionIds(): array
    {
        return array_column($this->approvalActions(), 'id');
    }

    /** @return array<int,array{id:string,label:string}> */
    private function configuredActions(string $key, array $fallback): array
    {
        $cfg = $this->lifecycleConfig();
        $rows = $cfg[$key] ?? null;
        if (!is_array($rows) || $rows === []) {
            return $fallback;
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id'])) {
                continue;
            }
            $out[] = ['id' => (string) $row['id'], 'label' => (string) ($row['label'] ?? $row['id'])];
        }
        return $out === [] ? $fallback : $out;
    }

    /** @return array<string,mixed> */
    private function lifecycleConfig(): array
    {
        $governance = $this->config->get('governance', []);
        $lifecycle = is_array($governance) && is_array($governance['lifecycle'] ?? null) ? $governance['lifecycle'] : [];
        return is_array($lifecycle) ? $lifecycle : [];
    }

    /** @return array{enabled:bool,ageDays:int,stage1RetainDays:int,stage1Next:string,stage2RetainDays:int,stage2Next:string,expireMode:string} */
    private function policyDefaults(): array
    {
        $cfg = is_array($this->lifecycleConfig()['defaults'] ?? null) ? $this->lifecycleConfig()['defaults'] : [];
        $stage1 = array_column($this->stage1Actions(), 'id');
        $stage2 = array_column($this->stage2Actions(), 'id');
        $modes = array_column($this->expireModes(), 'id');
        $stage1Next = (string) ($cfg['stage1Next'] ?? 'stage2');
        if (!in_array($stage1Next, $stage1, true)) { $stage1Next = $stage1[0] ?? 'stage2'; }
        $stage2Next = (string) ($cfg['stage2Next'] ?? 'retain');
        if (!in_array($stage2Next, $stage2, true)) { $stage2Next = $stage2[0] ?? 'retain'; }
        $expireMode = (string) ($cfg['expireMode'] ?? 'purge');
        if (!in_array($expireMode, $modes, true)) { $expireMode = $modes[0] ?? 'purge'; }
        return [
            'enabled' => (bool) ($cfg['enabled'] ?? true),
            'ageDays' => max(1, min(3650, (int) ($cfg['ageDays'] ?? 90))),
            'stage1RetainDays' => max(1, min(36500, (int) ($cfg['stage1RetainDays'] ?? 365))),
            'stage1Next' => $stage1Next,
            'stage2RetainDays' => max(1, min(36500, (int) ($cfg['stage2RetainDays'] ?? 1825))),
            'stage2Next' => $stage2Next,
            'expireMode' => $expireMode,
        ];
    }

    /** @return array<string,mixed> */
    public function overview(AuthContextDTO $ctx): array
    {
        $this->requireView($ctx);
        $tenantId = $ctx->tenant->id;
        $policies = $this->policies($tenantId);
        $descriptors = $this->providers->descriptors();
        $activeCounts = [];
        $archivedCounts = [];
        $stage1Summaries = [];
        $drawerArchives = [];
        foreach ($descriptors as $type => $descriptor) {
            $provider = $this->providers->providerFor($type);
            if ($provider === null) {
                continue;
            }
            $activeCounts[$type] = $provider->activeCount($tenantId, $type);
            $archivedCounts[$type] = $provider->stage1Count($tenantId, $type);
            foreach ($provider->stage1Entries($tenantId, $type) as $entry) {
                $summary = $entry;
                unset($summary['payload']);
                $summary['provider'] = $provider->id();
                $stage1Summaries[] = $summary;
                if ($type === 'drawers') {
                    $drawerArchives[] = [
                        'id' => $entry['drawerId'] ?? $entry['id'] ?? '',
                        'drawerId' => $entry['drawerId'] ?? $entry['objectId'] ?? '',
                        'key' => $entry['key'] ?? '',
                        'name' => $entry['name'] ?? '',
                        'archivedAt' => $entry['archivedAt'] ?? '',
                        'archiveYear' => $entry['archiveYear'] ?? '',
                        'archiveEntryId' => $entry['archiveEntryId'] ?? '',
                        'checksum' => $entry['checksum'] ?? '',
                        'counts' => is_array($entry['counts'] ?? null) ? $entry['counts'] : [],
                        'storageStage' => 'stage1',
                    ];
                }
            }
        }
        $stage2Entries = $this->stage2Entries($tenantId);
        $tombstones = $this->tombstones($tenantId);
        $archivedCounts['stage2'] = count($stage2Entries);
        $archivedCounts['tombstones'] = count($tombstones);
        $pendingDestruction = array_values(array_filter(
            $stage2Entries,
            static fn (array $row): bool => !empty($row['pendingDestruction'])
        ));
        $reviews = $this->reviews($tenantId);
        $approvals = $this->approvals($tenantId);
        $authorization = $this->authorization();
        $policies = array_map(static function (array $row) use ($authorization, $ctx, $tenantId): array {
            $row['access'] = GovernancePolicies::accessMap($ctx, 'governance_lifecycle_policy', GovernancePolicies::lifecyclePolicyObject($tenantId, (string) ($row['objectType'] ?? '')));
            return $row;
        }, $this->policyRows($tenantId));
        $stage1Summaries = array_map(static function (array $row) use ($authorization, $ctx, $tenantId): array {
            $row['access'] = GovernancePolicies::accessMap($ctx, 'governance_lifecycle_stage1', GovernancePolicies::lifecycleStageObject($tenantId, (string) ($row['objectType'] ?? ''), (string) ($row['id'] ?? '')));
            return $row;
        }, $stage1Summaries);
        $stage2Entries = array_map(static function (array $row) use ($authorization, $ctx, $tenantId): array {
            $row['access'] = GovernancePolicies::accessMap($ctx, 'governance_lifecycle_stage2', GovernancePolicies::lifecycleStageObject($tenantId, (string) ($row['objectType'] ?? ''), (string) ($row['id'] ?? '')));
            return $row;
        }, $stage2Entries);
        $pendingDestruction = array_map(static function (array $row) use ($authorization, $ctx, $tenantId): array {
            $row['access'] = GovernancePolicies::accessMap($ctx, 'governance_lifecycle_stage2', GovernancePolicies::lifecycleStageObject($tenantId, (string) ($row['objectType'] ?? ''), (string) ($row['id'] ?? '')));
            return $row;
        }, $pendingDestruction);
        $holds = array_map(static function (array $row) use ($authorization, $ctx): array {
            $row['access'] = GovernancePolicies::accessMap($ctx, 'governance_lifecycle_hold', GovernancePolicies::lifecycleHoldObject($row));
            return $row;
        }, $this->holds->activeFor($tenantId));
        $releasedHolds = array_map(static function (array $row) use ($authorization, $ctx): array {
            $row['access'] = GovernancePolicies::accessMap($ctx, 'governance_lifecycle_hold', GovernancePolicies::lifecycleHoldObject($row));
            return $row;
        }, array_slice(array_values(array_filter($this->holds->all($tenantId), static fn (array $h): bool => ($h['releasedAt'] ?? null) !== null && $h['releasedAt'] !== '')), 0, 50));
        $approvals = array_map(static function (array $row) use ($authorization, $ctx): array {
            $row['access'] = GovernancePolicies::accessMap($ctx, 'governance_lifecycle_approval', GovernancePolicies::lifecycleApprovalObject($row));
            return $row;
        }, $approvals);
        return [
            'policies' => $policies,
            'policyRevision' => $this->policyRevision($tenantId),
            'ledger' => array_reverse($this->ledger($tenantId)),
            'stage1Entries' => $stage1Summaries,
            'drawerArchives' => $drawerArchives,
            'stage2Entries' => $stage2Entries,
            'pendingDestruction' => $pendingDestruction,
            'tombstones' => $tombstones,
            'holds' => $holds,
            'releasedHolds' => $releasedHolds,
            'reviews' => array_reverse($reviews),
            'approvals' => $approvals,
            'providers' => $this->providers->metadata(),
            'counts' => ['active' => $activeCounts, 'archived' => $archivedCounts],
            'storageProvider' => $this->coldArchive->capabilities(),
            'permissions' => [
                'canView' => true,
                'canManage' => $this->canManage($ctx),
                'canApprove' => $this->canApprove($ctx),
            ],
            'access' => $this->accessPayload($ctx),
            'permissionsNote' => 'Archive sweeps, expiry, holds, stage-2 restores and policy changes require governance.manage; manual early actions require a separate four-eyes approver (governance.manage or governance.approve).',
        ];
    }

    /** @return array<int,array<string,mixed>> */
    public function stage1Entries(string $tenantId, ?string $objectType = null): array
    {
        $out = [];
        foreach ($this->providers->descriptors() as $type => $descriptor) {
            if ($objectType !== null && $objectType !== $type) {
                continue;
            }
            $provider = $this->providers->providerFor($type);
            if ($provider === null) {
                continue;
            }
            foreach ($provider->stage1Entries($tenantId, $type) as $entry) {
                $summary = $entry;
                unset($summary['payload']);
                $summary['provider'] = $provider->id();
                $out[] = $summary;
            }
        }
        return $out;
    }

    /** @return array<int,array<string,mixed>> */
    public function policyRows(string $tenantId): array
    {
        $policies = $this->policies($tenantId);
        $rows = [];
        foreach ($this->providers->descriptors() as $objectType => $definition) {
            $row = array_merge($definition, $policies[$objectType] ?? [], [
                'objectType' => $objectType,
                'enabled' => (bool) ($policies[$objectType]['enabled'] ?? true),
                'ageDays' => (int) ($policies[$objectType]['ageDays'] ?? ($definition['defaultAgeDays'] ?? 90)),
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
        $defaults = $this->policyDefaults();
        $out = [];
        foreach ($this->providers->descriptors() as $type => $definition) {
            $out[$type] = $defaults;
            $out[$type]['ageDays'] = max(1, (int) ($definition['defaultAgeDays'] ?? $defaults['ageDays']));
        }
        if ($this->store->tenantFileExists($tenantId, self::POLICY_FILE)) {
            $doc = $this->store->readTenant($tenantId, self::POLICY_FILE, self::POLICY_DOC);
            $stored = is_array($doc['policies'] ?? null) ? $doc['policies'] : [];
            $stage1Ids = $this->stage1ActionIds();
            $stage2Ids = $this->stage2ActionIds();
            $modeIds = $this->expireModeIds();
            foreach ($this->providers->descriptors() as $type => $definition) {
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
                if (isset($row['stage1Next']) && in_array((string) $row['stage1Next'], $stage1Ids, true)) {
                    $out[$type]['stage1Next'] = (string) $row['stage1Next'];
                }
                if (isset($row['stage2RetainDays']) && is_numeric($row['stage2RetainDays'])) {
                    $out[$type]['stage2RetainDays'] = max(1, min(36500, (int) $row['stage2RetainDays']));
                }
                if (isset($row['stage2Next']) && in_array((string) $row['stage2Next'], $stage2Ids, true)) {
                    $out[$type]['stage2Next'] = (string) $row['stage2Next'];
                }
                if (isset($row['expireMode']) && in_array((string) $row['expireMode'], $modeIds, true)) {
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
        $descriptors = $this->providers->descriptors();
        if (!isset($descriptors[$objectType])) {
            throw HttpException::notFound('Lifecycle object type not found.', 'governance_object_type_not_found');
        }
        $descriptor = $descriptors[$objectType];
        $errors = [];
        $current = $this->policies($ctx->tenant->id)[$objectType] ?? $this->policyDefaults();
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
        if (!in_array($stage1Next, $this->stage1ActionIds(), true)) {
            $errors['stage1Next'] = 'Select a valid stage-1 next action.';
        }
        if ($stage2RetainDays === null || $stage2RetainDays < 1 || $stage2RetainDays > 36500) {
            $errors['stage2RetainDays'] = 'Stage-2 retention must be a whole number of days between 1 and 36500.';
        }
        if (!in_array($stage2Next, $this->stage2ActionIds(), true)) {
            $errors['stage2Next'] = 'Select a valid stage-2 next action.';
        }
        if (!in_array($expireMode, $this->expireModeIds(), true)) {
            $errors['expireMode'] = 'Select a valid expiry mode.';
        }
        if (!($descriptor['supportsAnonymise'] ?? true)) {
            if ($stage1Next === 'anonymize') {
                $errors['stage1Next'] = 'The selected object provider does not support anonymisation.';
            }
            if ($stage2Next === 'anonymize') {
                $errors['stage2Next'] = 'The selected object provider does not support anonymisation.';
            }
            if ($expireMode === 'anonymize') {
                $errors['expireMode'] = 'The selected object provider does not support anonymisation.';
            }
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
        $dryRun = Input::bool($input['dryRun'] ?? false, false);
        $requested = $input['objectTypes'] ?? null;
        if ($requested !== null && !is_array($requested)) {
            throw HttpException::validation(['objectTypes' => 'Object types must be a list.']);
        }
        $policies = $this->policies($tenantId);
        $descriptors = $this->providers->descriptors();
        $selected = [];
        foreach ($descriptors as $type => $definition) {
            if (!($policies[$type]['enabled'] ?? true)) {
                continue;
            }
            if ($requested !== null && !in_array($type, array_map('strval', $requested), true)) {
                continue;
            }
            $selected[$type] = $policies[$type];
        }
        $summary = [
            'dryRun' => $dryRun, 'moved' => [], 'archivedYears' => [], 'drawerEntries' => [],
            'archiveEntries' => [], 'stage2' => 0, 'expired' => 0, 'anonymized' => 0,
            'reviewRequired' => 0, 'skippedHeld' => 0, 'stage2Entries' => [], 'errors' => [],
        ];
        foreach ($selected as $type => $policy) {
            $provider = $this->providers->providerFor($type);
            if ($provider === null) {
                continue;
            }
            $ageDays = max(1, (int) ($policy['ageDays'] ?? 90));
            try {
                $result = $provider->archiveEligible($tenantId, $type, $ageDays, $dryRun);
                $moved = (int) ($result['moved'] ?? 0);
                $summary['moved'][$type] = $moved;
                foreach ((array) ($result['archivedYears'] ?? []) as $year) {
                    $summary['archivedYears'][] = (string) $year;
                }
                $entries = is_array($result['entries'] ?? null) ? $result['entries'] : [];
                if ($type === 'drawers') {
                    $summary['drawerEntries'] = $entries;
                }
                foreach ($entries as $entry) {
                    if (is_array($entry)) {
                        $summary['archiveEntries'][] = ['objectType' => $type] + $entry;
                    }
                }
                foreach ((array) ($result['errors'] ?? []) as $error) {
                    $summary['errors'][] = $type . ': ' . $error;
                }
                $details = [
                    'ageDays' => $ageDays,
                    'moved' => $moved,
                    'archivedYears' => array_values(array_map('strval', (array) ($result['archivedYears'] ?? []))),
                ];
                if ($type === 'drawers') {
                    $details['entries'] = array_map(static fn (array $entry): array => [
                        'drawerId' => $entry['drawerId'] ?? $entry['id'] ?? '',
                        'key' => $entry['key'] ?? '',
                        'name' => $entry['name'] ?? '',
                        'archiveEntryId' => $entry['archiveEntryId'] ?? '',
                        'checksum' => $entry['checksum'] ?? '',
                    ], $entries);
                }
                $this->appendLedger($tenantId, $actorId, $actorName, $dryRun ? 'preview' : 'archive', $type, $details);
            } catch (Throwable $e) {
                $summary['errors'][] = $type . ': ' . $e->getMessage();
            }
        }
        $summary['archivedYears'] = array_values(array_unique($summary['archivedYears']));
        sort($summary['archivedYears']);
        $this->advanceStage1($tenantId, $selected, $dryRun, $actorId, $actorName, $summary);
        $this->advanceStage2($tenantId, $selected, $dryRun, $actorId, $actorName, $summary);
        if (!$dryRun && $this->events !== null) {
            $archived = array_sum(array_map('intval', is_array($summary['moved']) ? $summary['moved'] : []));
            if ($archived > 0 || $summary['stage2'] > 0 || $summary['expired'] > 0 || $summary['anonymized'] > 0) {
                $this->events->emitForTenant($tenantId, 'governance', 'lifecycle.stage_changed', [
                    'objectTypes' => array_keys(is_array($summary['moved']) ? $summary['moved'] : []),
                    'archived' => $archived,
                    'stage2' => (int) $summary['stage2'],
                    'expired' => (int) $summary['expired'],
                    'anonymized' => (int) $summary['anonymized'],
                ], 'lifecycle.stage_changed:' . $tenantId . ':' . Dates::now(), null, $actorId);
            }
        }
        return $summary;
    }

    /**
     * @param array<string,array<string,mixed>> $selected
     * @param array<string,mixed> $summary
     */
    private function advanceStage1(string $tenantId, array $selected, bool $dryRun, string $actorId, string $actorName, array &$summary): void
    {
        $policyRevision = $this->policyRevision($tenantId);
        foreach ($selected as $type => $policy) {
            $provider = $this->providers->providerFor($type);
            if ($provider === null) {
                continue;
            }
            $retainDays = max(1, (int) ($policy['stage1RetainDays'] ?? 365));
            $next = (string) ($policy['stage1Next'] ?? 'stage2');
            $expireMode = (string) ($policy['expireMode'] ?? 'purge');
            if ($next === 'retain') {
                continue;
            }
            foreach ($provider->stage1Entries($tenantId, $type) as $entry) {
                $entryId = (string) ($entry['id'] ?? '');
                if ($entryId === '') {
                    continue;
                }
                try {
                    if (!empty($entry['anonymisedAt'])) {
                        continue;
                    }
                    $entered = (string) ($entry['stage1EnteredAt'] ?? $entry['archivedAt'] ?? '');
                    if ($entered === '' || !$this->archivedLongEnough($entered, $retainDays)) {
                        continue;
                    }
                    $payload = is_array($entry['payload'] ?? null) ? $entry['payload'] : [];
                    $holds = $this->entryHolds($tenantId, $type, (string) $entry['objectId'], $entry['label'] ?? $entryId, $payload);
                    if ($holds !== []) {
                        $summary['skippedHeld']++;
                        continue;
                    }
                    if ($next === 'review') {
                        if ($dryRun) {
                            $summary['reviewRequired']++;
                        } elseif ($this->markReviewRequired($tenantId, $type, $entry, 'stage1', $actorId, $actorName)) {
                            $summary['reviewRequired']++;
                        }
                        continue;
                    }
                    if ($next === 'anonymize' || ($next === 'expire' && $expireMode === 'anonymize')) {
                        if ($dryRun) {
                            $summary['anonymized']++;
                            continue;
                        }
                        $this->anonymiseStage1Entry($tenantId, $type, $entry, $actorId, $actorName, [
                            'policyRevision' => $policyRevision,
                        ]);
                        $summary['anonymized']++;
                        continue;
                    }
                    if ($next === 'expire') {
                        if ($dryRun) {
                            $summary['expired']++;
                            continue;
                        }
                        $this->expireStage1Entry($tenantId, $type, $entry, $expireMode, $actorId, $actorName, [
                            'policyRevision' => $policyRevision,
                        ]);
                        $summary['expired']++;
                        continue;
                    }
                    // Move to long-term stage 2.
                    if ($dryRun) {
                        $summary['stage2']++;
                        continue;
                    }
                    $packageId = Ids::new('pkg');
                    $package = $provider->stage2Package($tenantId, $type, $entry);
                    $receipt = $this->coldArchive->seal($tenantId, $packageId, $package);
                    if (!$this->coldArchive->verify($tenantId, (string) $receipt['storageKey'])) {
                        throw new \RuntimeException('Stage-2 package verification failed; stage-1 data left intact.');
                    }
                    $provider->removeStage1Entry($tenantId, $type, $entryId);
                    $stage2Entry = [
                        'id' => Ids::new('gle'),
                        'tenantId' => $tenantId,
                        'objectType' => $type,
                        'objectId' => (string) $entry['objectId'],
                        'entryId' => $entryId,
                        'label' => (string) ($entry['label'] ?? $entry['objectId']),
                        'packageId' => $packageId,
                        'provider' => $receipt['providerId'],
                        'storageKey' => $receipt['storageKey'],
                        'checksum' => $receipt['checksum'],
                        'sizeBytes' => $receipt['sizeBytes'],
                        'stage1EnteredAt' => $entered,
                        'stage2EnteredAt' => Dates::now(),
                        'archivedAt' => (string) ($entry['archivedAt'] ?? $entered),
                        'archiveYear' => (string) ($entry['archiveYear'] ?? gmdate('Y')),
                        'stage2RetainDays' => max(1, (int) ($policy['stage2RetainDays'] ?? 1825)),
                        'stage2Next' => (string) ($policy['stage2Next'] ?? 'retain'),
                        'expireMode' => $expireMode,
                        'policyRevision' => $policyRevision,
                        'policySnapshot' => $policy,
                    ];
                    $this->appendStage2Entry($tenantId, $stage2Entry);
                    $summary['stage2']++;
                    $summary['stage2Entries'][] = [
                        'entryId' => $stage2Entry['id'], 'objectType' => $type,
                        'objectId' => $stage2Entry['objectId'], 'label' => $stage2Entry['label'],
                        'checksum' => $stage2Entry['checksum'],
                    ];
                    $this->appendLedger($tenantId, $actorId, $actorName, 'stage2', $type, [
                        'entryId' => $stage2Entry['id'],
                        'objectId' => $stage2Entry['objectId'],
                        'label' => $stage2Entry['label'],
                        'provider' => $stage2Entry['provider'],
                        'storageKey' => $stage2Entry['storageKey'],
                        'checksum' => $stage2Entry['checksum'],
                        'policyRevision' => $policyRevision,
                    ]);
                    $this->resolveReviewsFor($tenantId, $type, (string) $entry['objectId'], 'stage1', $actorId, $actorName, 'moved_to_stage2');
                } catch (Throwable $e) {
                    $summary['errors'][] = $type . ' stage2: ' . $e->getMessage();
                }
            }
        }
    }

    /**
     * @param array<string,array<string,mixed>> $selected
     * @param array<string,mixed> $summary
     */
    private function advanceStage2(string $tenantId, array $selected, bool $dryRun, string $actorId, string $actorName, array &$summary): void
    {
        $policyRevision = $this->policyRevision($tenantId);
        $entries = $this->rawStage2Entries($tenantId);
        foreach ($entries as $entry) {
            $type = (string) ($entry['objectType'] ?? '');
            if (!isset($selected[$type])) {
                continue;
            }
            $provider = $this->providers->providerFor($type);
            if ($provider === null) {
                continue;
            }
            $policy = $selected[$type];
            $snapshot = is_array($entry['policySnapshot'] ?? null) ? $entry['policySnapshot'] : $policy;
            $next = (string) ($entry['stage2Next'] ?? $snapshot['stage2Next'] ?? 'retain');
            if (in_array($next, ['retain', 'stage2'], true)) {
                continue;
            }
            $retainDays = max(1, (int) ($entry['stage2RetainDays'] ?? $snapshot['stage2RetainDays'] ?? 1825));
            if (!$this->archivedLongEnough((string) ($entry['stage2EnteredAt'] ?? ''), $retainDays)) {
                continue;
            }
            if (!empty($entry['anonymisedAt'])) {
                continue;
            }
            try {
                $storageKey = (string) ($entry['storageKey'] ?? '');
                $package = $this->coldArchive->retrieve($tenantId, $storageKey);
                $holds = $this->entryHolds($tenantId, $type, (string) ($entry['objectId'] ?? ''), (string) ($entry['label'] ?? ''), $package);
                if ($holds !== []) {
                    if (!$dryRun) {
                        $refs = array_values(array_map(static fn (array $h): string => (string) ($h['reference'] ?? $h['id'] ?? ''), $holds));
                        $this->updateStage2Entry($tenantId, (string) $entry['id'], [
                            'destructionStatus' => 'blocked',
                            'destructionBlockedAt' => Dates::now(),
                            'destructionBlockedReason' => 'legal_hold',
                            'blockedByHolds' => array_values(array_filter($refs)),
                        ]);
                    }
                    $summary['skippedHeld']++;
                    continue;
                }
                if ($next === 'review') {
                    if ($dryRun) {
                        $summary['reviewRequired']++;
                    } elseif ($this->markReviewRequired($tenantId, $type, $entry, 'stage2', $actorId, $actorName)) {
                        $summary['reviewRequired']++;
                    }
                    continue;
                }
                $mode = (string) ($entry['expireMode'] ?? $snapshot['expireMode'] ?? 'purge');
                if ($next === 'anonymize' || ($next === 'expire' && $mode === 'anonymize')) {
                    if ($dryRun) {
                        $summary['anonymized']++;
                        continue;
                    }
                    $package = $provider->anonymisePackage($tenantId, $type, $package);
                    $receipt = $this->coldArchive->seal($tenantId, (string) ($entry['packageId'] ?? Ids::new('pkg')), $package);
                    if (!$this->coldArchive->verify($tenantId, (string) $receipt['storageKey'])) {
                        throw new \RuntimeException('Stage-2 anonymisation re-seal verification failed; source package left intact.');
                    }
                    $this->updateStage2Entry($tenantId, (string) $entry['id'], [
                        'storageKey' => $receipt['storageKey'],
                        'checksum' => $receipt['checksum'],
                        'sizeBytes' => $receipt['sizeBytes'],
                        'anonymisedAt' => Dates::now(),
                        'destructionStatus' => 'anonymised',
                        'destructionBlockedReason' => null,
                        'blockedByHolds' => [],
                    ]);
                    $summary['anonymized']++;
                    $this->appendLedger($tenantId, $actorId, $actorName, 'anonymize', $type, [
                        'entryId' => (string) ($entry['id'] ?? ''),
                        'objectId' => (string) ($entry['objectId'] ?? ''),
                        'label' => (string) ($entry['label'] ?? ''),
                        'stage' => 'stage2',
                        'mode' => 'anonymize',
                        'storageKey' => $receipt['storageKey'],
                        'checksum' => $receipt['checksum'],
                        'policyRevision' => $policyRevision,
                    ]);
                    $this->resolveReviewsFor($tenantId, $type, (string) ($entry['objectId'] ?? ''), 'stage2', $actorId, $actorName, 'anonymised');
                    continue;
                }
                if ($next !== 'expire') {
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
                if ($mode === 'tombstone') {
                    $this->appendTombstone($tenantId, $type, (string) ($entry['objectId'] ?? ''), 'stage2', $mode, (string) ($entry['label'] ?? ''), (string) ($entry['checksum'] ?? ''), ['policyRevision' => $policyRevision]);
                }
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
                $this->resolveReviewsFor($tenantId, $type, (string) ($entry['objectId'] ?? ''), 'stage2', $actorId, $actorName, $mode === 'tombstone' ? 'expired_tombstone' : 'expired');
            } catch (Throwable $e) {
                $summary['errors'][] = $type . ' stage2 expire: ' . $e->getMessage();
            }
        }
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
        foreach ($this->rawStage2Entries($tenantId) as $row) {
            if ((string) ($row['id'] ?? '') === $entryId) {
                $entry = $row;
                break;
            }
        }
        if ($entry === null) {
            throw HttpException::notFound('Stage-2 archive entry not found.', 'archive_stage2_entry_not_found');
        }
        $objectType = (string) ($entry['objectType'] ?? '');
        $provider = $this->providers->providerFor($objectType);
        if ($provider === null) {
            throw HttpException::conflict('The archive provider for this stage-2 entry is unavailable.', 'archive_provider_unavailable');
        }
        $storageKey = (string) ($entry['storageKey'] ?? '');
        try {
            $package = $this->coldArchive->retrieve($tenantId, $storageKey);
        } catch (Throwable) {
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
        $provider->storeStage2Package($tenantId, $objectType, $package);
        if (!$this->coldArchive->destroy($tenantId, $storageKey)) {
            throw HttpException::conflict('The stage-2 provider did not confirm removal of the restored package.', 'archive_stage2_destroy_failed');
        }
        $this->removeStage2Entry($tenantId, $entryId);
        $this->appendLedger($tenantId, $ctx->user->id, $ctx->user->name, 'restore', $objectType, [
            'entryId' => $entryId,
            'objectId' => (string) ($entry['objectId'] ?? ''),
            'label' => (string) ($entry['label'] ?? ''),
            'stage' => 'stage2_to_stage1',
            'storageKey' => $storageKey,
            'checksum' => (string) ($entry['checksum'] ?? ''),
        ]);
        $this->resolveReviewsFor($tenantId, $objectType, (string) ($entry['objectId'] ?? ''), 'stage2', $ctx->user->id, $ctx->user->name, 'restored_to_stage1');
        return $summary;
    }

    /** @return array<string,mixed> */
    public function restoreStage1Entry(AuthContextDTO $ctx, string $objectType, string $entryId, bool $dryRun = false): array
    {
        $this->requireManage($ctx);
        if ($this->store->isReadOnly() && !$dryRun) {
            throw HttpException::forbidden('This deployment is read-only. Archive restores cannot be applied.');
        }
        $provider = $this->providers->providerFor($objectType);
        if ($provider === null) {
            throw HttpException::notFound('Lifecycle object type not found.', 'governance_object_type_not_found');
        }
        $tenantId = $ctx->tenant->id;
        $result = $provider->restoreStage1Entry($tenantId, $objectType, $entryId, $dryRun);
        if (!$dryRun) {
            $details = [
                'objectId' => (string) ($result['objectId'] ?? $entryId),
                'label' => (string) ($result['label'] ?? $entryId),
                'archiveYear' => (string) ($result['archiveYear'] ?? ''),
                'checksum' => (string) ($result['checksum'] ?? ''),
            ];
            if ($objectType === 'drawers') {
                $details += [
                    'drawerId' => (string) ($result['drawerId'] ?? $result['objectId'] ?? $entryId),
                    'key' => (string) ($result['key'] ?? ''),
                    'name' => (string) ($result['name'] ?? ''),
                    'archiveEntryId' => (string) ($result['archiveEntryId'] ?? ''),
                ];
            }
            $this->appendLedger($tenantId, $ctx->user->id, $ctx->user->name, 'restore', $objectType, $details);
            $this->resolveReviewsFor($tenantId, $objectType, $entryId, 'stage1', $ctx->user->id, $ctx->user->name, 'restored_to_production');
        }
        return $result;
    }

    /** @return array<string,mixed> */
    public function restoreDrawer(AuthContextDTO $ctx, string $drawerId, bool $dryRun = false): array
    {
        return $this->restoreStage1Entry($ctx, 'drawers', $drawerId, $dryRun);
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function createHold(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $descriptors = $this->providers->descriptors();
        $objectType = trim((string) ($input['objectType'] ?? 'all'));
        if ($objectType !== 'all' && !isset($descriptors[$objectType])) {
            throw HttpException::validation(['objectType' => 'Select a valid record type or all record types.']);
        }
        $row = $this->holds->create($ctx, ['objectType' => $objectType] + $input);
        $this->appendLedger($ctx->tenant->id, $ctx->user->id, $ctx->user->name, 'hold_created', $objectType === 'all' ? 'all' : $objectType, [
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
        $this->appendLedger($ctx->tenant->id, $ctx->user->id, $ctx->user->name, 'hold_released', $objectType === 'all' ? 'all' : $objectType, [
            'holdId' => $holdId,
            'reason' => (string) ($row['releaseReason'] ?? ''),
        ]);
        return ['hold' => $row, 'holds' => $this->holds->activeFor($ctx->tenant->id)];
    }

    /** @return array<int,array<string,mixed>> */
    private function rawStage2Entries(string $tenantId): array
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

    /** @return array<int, array<string, mixed>> */
    public function stage2Entries(string $tenantId): array
    {
        $raw = $this->rawStage2Entries($tenantId);
        $pendingApprovals = array_values(array_filter($this->approvals($tenantId), static fn (array $row): bool => ($row['status'] ?? '') === 'pending'));
        $out = [];
        foreach ($raw as $row) {
            $snapshot = is_array($row['policySnapshot'] ?? null) ? $row['policySnapshot'] : [];
            $next = (string) ($row['stage2Next'] ?? $snapshot['stage2Next'] ?? 'retain');
            $retainDays = max(1, (int) ($row['stage2RetainDays'] ?? $snapshot['stage2RetainDays'] ?? 1825));
            $due = $this->archivedLongEnough((string) ($row['stage2EnteredAt'] ?? ''), $retainDays);
            $hasPendingApproval = false;
            foreach ($pendingApprovals as $approval) {
                if (($approval['stage'] ?? '') !== 'stage2' || ($approval['objectType'] ?? '') !== ($row['objectType'] ?? '')) {
                    continue;
                }
                $approvalEntryId = (string) ($approval['entryId'] ?? '');
                if ($approvalEntryId === (string) ($row['id'] ?? '') || $approvalEntryId === (string) ($row['objectId'] ?? '') || ($approval['objectId'] ?? '') === ($row['objectId'] ?? '')) {
                    $hasPendingApproval = true;
                    break;
                }
            }
            $status = 'retained';
            if (!empty($row['anonymisedAt'])) {
                $status = 'anonymised';
            } elseif ($next === 'expire') {
                if ($due) {
                    $status = ($row['destructionStatus'] ?? '') === 'blocked' ? 'blocked' : 'pending_destruction';
                } else {
                    $status = 'scheduled_destruction';
                }
            } elseif ($next === 'review') {
                $status = $due ? 'review_pending' : 'scheduled_review';
            } elseif ($next === 'anonymize') {
                $status = $due ? 'anonymisation_pending' : 'scheduled_anonymisation';
            }
            if ($hasPendingApproval && in_array($status, ['pending_destruction', 'blocked', 'review_pending', 'anonymisation_pending'], true)) {
                $status = 'pending_approval';
            }
            $row['destructionDue'] = $due;
            $row['destructionStatus'] = $status;
            $row['pendingDestruction'] = in_array($status, ['pending_destruction', 'blocked', 'pending_approval', 'review_pending', 'anonymisation_pending'], true);
            $out[] = $row;
        }
        return $out;
    }

    private function saveStage2Entries(string $tenantId, array $rows): void
    {
        $this->store->mutateTenant($tenantId, self::STAGE2_FILE, static function (array &$doc) use ($rows): void {
            $doc['version'] = 1;
            $doc['items'] = array_values($rows);
            $doc['tombstones'] = is_array($doc['tombstones'] ?? null) ? $doc['tombstones'] : [];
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

    /** @param array<string,mixed> $patch */
    private function updateStage2Entry(string $tenantId, string $entryId, array $patch): void
    {
        $this->store->mutateTenant($tenantId, self::STAGE2_FILE, static function (array &$doc) use ($entryId, $patch): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') === $entryId) {
                    $doc['items'][$index] = array_merge($row, $patch);
                    return;
                }
            }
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

    /** @return array<int,array<string,mixed>> */
    public function reviews(string $tenantId, ?string $status = null): array
    {
        if (!$this->store->tenantFileExists($tenantId, self::REVIEW_FILE)) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::REVIEW_FILE, self::REVIEW_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (!is_array($row) || ($row['tenantId'] ?? $tenantId) !== $tenantId) {
                continue;
            }
            if ($status !== null && ($row['status'] ?? '') !== $status) {
                continue;
            }
            $out[] = $row;
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['requestedAt'] ?? ''), (string) ($a['requestedAt'] ?? '')));
        return $out;
    }

    /** @param array<string,mixed> $entry */
    private function markReviewRequired(string $tenantId, string $objectType, array $entry, string $stage, string $actorId, string $actorName): bool
    {
        $objectId = (string) ($entry['objectId'] ?? $entry['id'] ?? '');
        foreach ($this->reviews($tenantId, 'pending') as $existing) {
            if (($existing['objectType'] ?? '') === $objectType && ($existing['objectId'] ?? '') === $objectId && ($existing['stage'] ?? '') === $stage) {
                return false;
            }
        }
        $now = Dates::now();
        $row = [
            'id' => Ids::new('glr'),
            'tenantId' => $tenantId,
            'objectType' => $objectType,
            'objectId' => $objectId,
            'entryId' => (string) ($entry['id'] ?? $objectId),
            'stage' => $stage,
            'label' => (string) ($entry['label'] ?? $objectId),
            'checksum' => (string) ($entry['checksum'] ?? ''),
            'status' => 'pending',
            'reason' => 'retention_review',
            'requestedAt' => $now,
            'requestedBy' => $actorId,
            'requestedByName' => $actorName,
            'resolvedAt' => null,
            'resolvedBy' => null,
            'resolvedByName' => null,
            'resolution' => null,
        ];
        $this->store->mutateTenant($tenantId, self::REVIEW_FILE, static function (array &$doc) use ($row): void {
            $doc['version'] = 1;
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'][] = $row;
        }, self::REVIEW_DOC);
        $this->appendLedger($tenantId, $actorId, $actorName, 'review_required', $objectType, [
            'reviewId' => $row['id'], 'objectId' => $objectId, 'label' => $row['label'], 'stage' => $stage,
        ]);
        return true;
    }

    private function resolveReviewsFor(string $tenantId, string $objectType, string $objectId, string $stage, string $actorId, string $actorName, string $resolution): void
    {
        if (!$this->store->tenantFileExists($tenantId, self::REVIEW_FILE)) {
            return;
        }
        $changed = false;
        $now = Dates::now();
        $this->store->mutateTenant($tenantId, self::REVIEW_FILE, static function (array &$doc) use ($tenantId, $objectType, $objectId, $stage, $actorId, $actorName, $resolution, &$changed, $now): void {
            $doc['items'] = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($doc['items'] as $index => $row) {
                if (!is_array($row) || ($row['tenantId'] ?? '') !== $tenantId || ($row['status'] ?? '') !== 'pending') {
                    continue;
                }
                if (($row['objectType'] ?? '') === $objectType && ($row['objectId'] ?? '') === $objectId && ($row['stage'] ?? '') === $stage) {
                    $row['status'] = 'resolved';
                    $row['resolvedAt'] = $now;
                    $row['resolvedBy'] = $actorId;
                    $row['resolvedByName'] = $actorName;
                    $row['resolution'] = $resolution;
                    $doc['items'][$index] = $row;
                    $changed = true;
                }
            }
        }, self::REVIEW_DOC);
        if ($changed) {
            $this->appendLedger($tenantId, $actorId, $actorName, 'review_resolved', $objectType, [
                'objectId' => $objectId, 'stage' => $stage, 'resolution' => $resolution,
            ]);
        }
    }

    /** @return array<int,array<string,mixed>> */
    public function approvals(string $tenantId, ?string $status = null): array
    {
        if (!$this->store->tenantFileExists($tenantId, self::APPROVAL_FILE)) {
            return [];
        }
        $doc = $this->store->readTenant($tenantId, self::APPROVAL_FILE, self::APPROVAL_DOC);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (!is_array($row) || ($row['tenantId'] ?? $tenantId) !== $tenantId) {
                continue;
            }
            if ($status !== null && ($row['status'] ?? '') !== $status) {
                continue;
            }
            $out[] = $row;
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['requestedAt'] ?? ''), (string) ($a['requestedAt'] ?? '')));
        return $out;
    }

    private function saveApprovalRows(string $tenantId, array $rows): void
    {
        $this->store->mutateTenant($tenantId, self::APPROVAL_FILE, static function (array &$doc) use ($rows): void {
            $doc['version'] = 1;
            $doc['items'] = array_values($rows);
        }, self::APPROVAL_DOC);
    }

    /** @return array<string,mixed> */
    private function findApprovalRaw(string $tenantId, string $id): array
    {
        if (!$this->store->tenantFileExists($tenantId, self::APPROVAL_FILE)) {
            throw HttpException::notFound('Lifecycle approval request not found.', 'archive_approval_not_found');
        }
        $doc = $this->store->readTenant($tenantId, self::APPROVAL_FILE, self::APPROVAL_DOC);
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && ($row['tenantId'] ?? $tenantId) === $tenantId && (string) ($row['id'] ?? '') === $id) {
                return $row;
            }
        }
        throw HttpException::notFound('Lifecycle approval request not found.', 'archive_approval_not_found');
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function requestApproval(AuthContextDTO $ctx, array $input): array
    {
        $this->requireManage($ctx);
        $tenantId = $ctx->tenant->id;
        $action = strtolower(trim((string) ($input['action'] ?? '')));
        if (!in_array($action, $this->approvalActionIds(), true)) {
            throw HttpException::validation(['action' => 'Select a valid lifecycle approval action.']);
        }
        $reason = trim((string) ($input['reason'] ?? $input['note'] ?? ''));
        if (mb_strlen($reason) < 3) {
            throw HttpException::validation(['reason' => 'Enter a reason of at least 3 characters.']);
        }
        if (mb_strlen($reason) > 2000) {
            throw HttpException::validation(['reason' => 'Reason must be 2000 characters or fewer.']);
        }
        $entryId = trim((string) ($input['entryId'] ?? ''));
        $objectId = trim((string) ($input['objectId'] ?? $entryId));
        $stage = strtolower(trim((string) ($input['stage'] ?? 'stage2')));
        $objectType = trim((string) ($input['objectType'] ?? ''));
        $mode = null;
        $overrideHold = false;
        $label = '';
        if ($action === 'hold_release') {
            $holdId = trim((string) ($input['holdId'] ?? $input['objectId'] ?? ''));
            if ($holdId === '') {
                throw HttpException::validation(['holdId' => 'Select a legal hold to release.']);
            }
            $hold = null;
            foreach ($this->holds->all($tenantId) as $row) {
                if ((string) ($row['id'] ?? '') === $holdId) {
                    $hold = $row;
                    break;
                }
            }
            if ($hold === null) {
                throw HttpException::notFound('Archive hold not found.', 'archive_hold_not_found');
            }
            if (($hold['releasedAt'] ?? null) !== null && ($hold['releasedAt'] ?? '') !== '') {
                throw HttpException::conflict('This hold has already been released.', 'archive_hold_already_released');
            }
            $objectType = (string) ($hold['objectType'] ?? 'all');
            $objectId = $holdId;
            $entryId = $holdId;
            $stage = 'hold';
            $label = (string) (($hold['reference'] ?? '') !== '' ? $hold['reference'] : ($hold['reason'] ?? $holdId));
            $mode = null;
            $overrideHold = false;
        } else {
            $descriptors = $this->providers->descriptors();
            if (!isset($descriptors[$objectType])) {
                throw HttpException::validation(['objectType' => 'Select a valid lifecycle object type.']);
            }
            if (!in_array($stage, ['stage1', 'stage2'], true)) {
                throw HttpException::validation(['stage' => 'Select stage1 or stage2.']);
            }
            if ($entryId === '' && $objectId === '') {
                throw HttpException::validation(['objectId' => 'Choose an archive entry.']);
            }
            if ($action === 'early_anonymise') {
                $mode = 'anonymize';
            } else {
                $mode = strtolower(trim((string) ($input['mode'] ?? '')));
                if ($mode === '') {
                    $mode = (string) ($this->policies($tenantId)[$objectType]['expireMode'] ?? 'purge');
                }
                if (!in_array($mode, $this->expireModeIds(), true)) {
                    throw HttpException::validation(['mode' => 'Select a valid expiry mode.']);
                }
            }
            if ($mode === 'anonymize' && !($descriptors[$objectType]['supportsAnonymise'] ?? true)) {
                throw HttpException::validation(['mode' => 'The selected archive provider does not support anonymisation.']);
            }
            $overrideHold = Input::bool($input['overrideHold'] ?? false, false);
            $provider = $this->providers->providerFor($objectType);
            if ($provider === null) {
                throw HttpException::validation(['objectType' => 'Select a valid lifecycle object type.']);
            }
            if ($stage === 'stage1') {
                $entry = $provider->findStage1Entry($tenantId, $objectType, $entryId !== '' ? $entryId : $objectId);
                if ($entry === null) {
                    throw HttpException::notFound('Archived entry not found.', 'archive_entry_not_found');
                }
                $objectId = (string) $entry['objectId'];
                $entryId = (string) $entry['id'];
                $label = (string) ($entry['label'] ?? $objectId);
                $holds = $this->entryHolds($tenantId, $objectType, $objectId, $label, is_array($entry['payload'] ?? null) ? $entry['payload'] : []);
            } else {
                $target = null;
                foreach ($this->rawStage2Entries($tenantId) as $row) {
                    if (($row['objectType'] ?? '') !== $objectType) {
                        continue;
                    }
                    if (($entryId !== '' && ((string) ($row['id'] ?? '') === $entryId || (string) ($row['objectId'] ?? '') === $entryId)) || (string) ($row['objectId'] ?? '') === $objectId) {
                        $target = $row;
                        break;
                    }
                }
                if ($target === null) {
                    throw HttpException::notFound('Stage-2 archive entry not found.', 'archive_stage2_entry_not_found');
                }
                $objectId = (string) ($target['objectId'] ?? '');
                $entryId = (string) ($target['id'] ?? $entryId);
                $label = (string) ($target['label'] ?? $objectId);
                try {
                    $package = $this->coldArchive->retrieve($tenantId, (string) ($target['storageKey'] ?? ''));
                } catch (Throwable) {
                    throw HttpException::conflict('The stage-2 archive package failed retrieval or integrity verification.', 'archive_stage2_integrity_failed');
                }
                $holds = $this->entryHolds($tenantId, $objectType, $objectId, $label, $package);
            }
            if ($holds !== [] && !$overrideHold) {
                throw HttpException::conflict('A legal/retention hold blocks this action. Request a four-eyes hold override with a reason to proceed.', 'archive_hold_override_required');
            }
        }
        foreach ($this->approvals($tenantId, 'pending') as $existing) {
            if (($existing['action'] ?? '') === $action && ($existing['objectType'] ?? '') === $objectType
                && ($existing['objectId'] ?? '') === $objectId && ($existing['stage'] ?? '') === $stage) {
                throw HttpException::conflict('A matching lifecycle approval request is already pending four-eyes approval.', 'archive_approval_already_pending');
            }
        }
        $now = Dates::now();
        $row = [
            'id' => Ids::new('gla'),
            'tenantId' => $tenantId,
            'action' => $action,
            'objectType' => $objectType,
            'objectId' => $objectId,
            'entryId' => $entryId !== '' ? $entryId : $objectId,
            'stage' => $stage,
            'mode' => $mode,
            'overrideHold' => (bool) $overrideHold,
            'label' => $label,
            'reason' => $reason,
            'status' => 'pending',
            'requestedBy' => $ctx->user->id,
            'requestedByName' => $ctx->user->name,
            'requestedAt' => $now,
            'approvedBy' => null,
            'approvedByName' => null,
            'approvedAt' => null,
            'approvalNote' => null,
            'rejectedBy' => null,
            'rejectedByName' => null,
            'rejectedAt' => null,
            'rejectionReason' => null,
            'executedAt' => null,
            'result' => null,
        ];
        $rows = $this->approvals($tenantId);
        array_unshift($rows, $row);
        $this->saveApprovalRows($tenantId, $rows);
        $this->appendLedger($tenantId, $ctx->user->id, $ctx->user->name, 'approval_requested', $objectType, [
            'approvalId' => $row['id'], 'action' => $action, 'objectId' => $objectId, 'entryId' => $row['entryId'],
            'stage' => $stage, 'mode' => $mode, 'overrideHold' => (bool) $overrideHold, 'reason' => $reason,
        ]);
        return ['approval' => $row, 'approvals' => $this->approvals($tenantId)];
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    public function decideApproval(AuthContextDTO $ctx, string $id, array $input): array
    {
        if (!$this->canApprove($ctx)) {
            throw HttpException::forbidden('You do not have permission to approve lifecycle actions.');
        }
        $tenantId = $ctx->tenant->id;
        $row = $this->findApprovalRaw($tenantId, $id);
        if (($row['status'] ?? '') !== 'pending') {
            throw HttpException::conflict('This lifecycle approval request is no longer pending.', 'archive_approval_not_pending');
        }
        if ((string) ($row['requestedBy'] ?? '') === $ctx->user->id) {
            throw HttpException::conflict('Four-eyes approval requires a different approver than the requester.', 'archive_approval_self_approval');
        }
        $decision = strtolower(trim((string) ($input['decision'] ?? $input['action'] ?? 'approve')));
        if (!in_array($decision, ['approve', 'reject'], true)) {
            throw HttpException::validation(['decision' => 'Select approve or reject.']);
        }
        $note = trim((string) ($input['note'] ?? $input['reason'] ?? ''));
        if (mb_strlen($note) > 2000) {
            throw HttpException::validation(['note' => 'Decision note must be 2000 characters or fewer.']);
        }
        if ($decision === 'reject' && mb_strlen($note) < 3) {
            throw HttpException::validation(['note' => 'Enter a rejection reason of at least 3 characters.']);
        }
        $now = Dates::now();
        $rows = $this->approvals($tenantId);
        if ($decision === 'reject') {
            $updated = $row;
            $updated['status'] = 'rejected';
            $updated['rejectedBy'] = $ctx->user->id;
            $updated['rejectedByName'] = $ctx->user->name;
            $updated['rejectedAt'] = $now;
            $updated['rejectionReason'] = $note;
            foreach ($rows as $index => $candidate) {
                if ((string) ($candidate['id'] ?? '') === $id) {
                    $rows[$index] = $updated;
                    break;
                }
            }
            $this->saveApprovalRows($tenantId, $rows);
            $this->appendLedger($tenantId, $ctx->user->id, $ctx->user->name, 'approval_rejected', (string) ($updated['objectType'] ?? ''), [
                'approvalId' => $id, 'requestedBy' => (string) ($updated['requestedBy'] ?? ''), 'reason' => $note,
            ]);
            return ['approval' => $updated, 'approvals' => $this->approvals($tenantId)];
        }
        $result = $this->executeApproval($ctx, $row, $note);
        $updated = $row;
        $updated['status'] = 'approved';
        $updated['approvedBy'] = $ctx->user->id;
        $updated['approvedByName'] = $ctx->user->name;
        $updated['approvedAt'] = $now;
        $updated['approvalNote'] = $note;
        $updated['executedAt'] = Dates::now();
        $updated['result'] = $result;
        foreach ($rows as $index => $candidate) {
            if ((string) ($candidate['id'] ?? '') === $id) {
                $rows[$index] = $updated;
                break;
            }
        }
        $this->saveApprovalRows($tenantId, $rows);
        $this->appendLedger($tenantId, $ctx->user->id, $ctx->user->name, 'approval_approved', (string) ($updated['objectType'] ?? ''), [
            'approvalId' => $id, 'action' => (string) ($updated['action'] ?? ''), 'requestedBy' => (string) ($updated['requestedBy'] ?? ''),
            'overrideHold' => (bool) ($updated['overrideHold'] ?? false), 'result' => $result,
        ]);
        return ['approval' => $updated, 'approvals' => $this->approvals($tenantId)];
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function executeApproval(AuthContextDTO $ctx, array $row, string $note): array
    {
        $tenantId = $ctx->tenant->id;
        $action = (string) ($row['action'] ?? '');
        $reason = (string) ($row['reason'] ?? '');
        $overrideHold = (bool) ($row['overrideHold'] ?? false);
        if ($action === 'hold_release') {
            $hold = $this->holds->release($ctx, (string) ($row['objectId'] ?? ''), $reason);
            $this->appendLedger($tenantId, $ctx->user->id, $ctx->user->name, 'hold_released', (string) ($row['objectType'] ?? 'all'), [
                'holdId' => (string) ($row['objectId'] ?? ''),
                'approvalId' => (string) ($row['id'] ?? ''),
                'reason' => $reason,
                'requestedBy' => (string) ($row['requestedBy'] ?? ''),
            ]);
            return ['action' => 'hold_released', 'hold' => $hold];
        }
        $objectType = (string) ($row['objectType'] ?? '');
        $provider = $this->providers->providerFor($objectType);
        if ($provider === null) {
            throw HttpException::conflict('The archive provider for this approval target is unavailable.', 'archive_provider_unavailable');
        }
        $stage = (string) ($row['stage'] ?? '');
        $entryId = (string) ($row['entryId'] ?? $row['objectId'] ?? '');
        $objectId = (string) ($row['objectId'] ?? $entryId);
        $mode = (string) ($row['mode'] ?? '');
        if ($action === 'early_anonymise') {
            $mode = 'anonymize';
        }
        if (!in_array($mode, $this->expireModeIds(), true)) {
            $mode = 'purge';
        }
        if ($stage === 'stage1') {
            $entry = $provider->findStage1Entry($tenantId, $objectType, $entryId);
            if ($entry === null) {
                throw HttpException::notFound('Archived entry not found.', 'archive_entry_not_found');
            }
            $holds = $this->entryHolds($tenantId, $objectType, (string) $entry['objectId'], (string) ($entry['label'] ?? ''), is_array($entry['payload'] ?? null) ? $entry['payload'] : []);
            if ($holds !== [] && !$overrideHold) {
                throw HttpException::conflict('A legal/retention hold blocks this action. Request a four-eyes hold override with a reason to proceed.', 'archive_hold_override_required');
            }
            $details = [
                'approvalId' => (string) ($row['id'] ?? ''), 'requestedBy' => (string) ($row['requestedBy'] ?? ''),
                'requestedByName' => (string) ($row['requestedByName'] ?? ''), 'approvedBy' => $ctx->user->id,
                'approvedByName' => $ctx->user->name, 'reason' => $reason, 'approvalNote' => $note,
                'overrideHold' => $overrideHold, 'manual' => true,
            ];
            if ($mode === 'anonymize') {
                $this->anonymiseStage1Entry($tenantId, $objectType, $entry, $ctx->user->id, $ctx->user->name, $details);
                return ['action' => 'anonymized', 'objectType' => $objectType, 'objectId' => (string) $entry['objectId'], 'label' => (string) ($entry['label'] ?? ''), 'stage' => 'stage1', 'mode' => 'anonymize'];
            }
            $this->expireStage1Entry($tenantId, $objectType, $entry, $mode, $ctx->user->id, $ctx->user->name, $details);
            return ['action' => 'expired', 'objectType' => $objectType, 'objectId' => (string) $entry['objectId'], 'label' => (string) ($entry['label'] ?? ''), 'stage' => 'stage1', 'mode' => $mode];
        }
        if ($stage === 'stage2') {
            $target = null;
            foreach ($this->rawStage2Entries($tenantId) as $candidate) {
                if (($candidate['objectType'] ?? '') !== $objectType) {
                    continue;
                }
                if ((string) ($candidate['id'] ?? '') === $entryId || (string) ($candidate['objectId'] ?? '') === $objectId) {
                    $target = $candidate;
                    break;
                }
            }
            if ($target === null) {
                throw HttpException::notFound('Stage-2 archive entry not found.', 'archive_stage2_entry_not_found');
            }
            $storageKey = (string) ($target['storageKey'] ?? '');
            try {
                $package = $this->coldArchive->retrieve($tenantId, $storageKey);
            } catch (Throwable) {
                throw HttpException::conflict('The stage-2 archive package failed retrieval or integrity verification.', 'archive_stage2_integrity_failed');
            }
            $holds = $this->entryHolds($tenantId, $objectType, $objectId, (string) ($target['label'] ?? ''), $package);
            if ($holds !== [] && !$overrideHold) {
                throw HttpException::conflict('A legal/retention hold blocks this action. Request a four-eyes hold override with a reason to proceed.', 'archive_hold_override_required');
            }
            $details = [
                'approvalId' => (string) ($row['id'] ?? ''), 'requestedBy' => (string) ($row['requestedBy'] ?? ''),
                'requestedByName' => (string) ($row['requestedByName'] ?? ''), 'approvedBy' => $ctx->user->id,
                'approvedByName' => $ctx->user->name, 'reason' => $reason, 'approvalNote' => $note,
                'overrideHold' => $overrideHold, 'manual' => true,
            ];
            if ($mode === 'anonymize') {
                $package = $provider->anonymisePackage($tenantId, $objectType, $package);
                $receipt = $this->coldArchive->seal($tenantId, (string) ($target['packageId'] ?? Ids::new('pkg')), $package);
                if (!$this->coldArchive->verify($tenantId, (string) $receipt['storageKey'])) {
                    throw new \RuntimeException('Stage-2 anonymisation re-seal verification failed; source package left intact.');
                }
                $anonymisedAt = Dates::now();
                $this->updateStage2Entry($tenantId, (string) ($target['id'] ?? ''), [
                    'storageKey' => $receipt['storageKey'], 'checksum' => $receipt['checksum'], 'sizeBytes' => $receipt['sizeBytes'],
                    'anonymisedAt' => $anonymisedAt, 'destructionStatus' => 'anonymised', 'blockedByHolds' => [], 'destructionBlockedReason' => null,
                ]);
                $this->appendLedger($tenantId, $ctx->user->id, $ctx->user->name, 'anonymize', $objectType, [
                    'entryId' => (string) ($target['id'] ?? ''), 'objectId' => $objectId, 'label' => (string) ($target['label'] ?? ''),
                    'stage' => 'stage2', 'mode' => 'anonymize', 'storageKey' => $receipt['storageKey'], 'checksum' => $receipt['checksum'],
                ] + $details);
                $this->resolveReviewsFor($tenantId, $objectType, $objectId, 'stage2', $ctx->user->id, $ctx->user->name, 'anonymised');
                return ['action' => 'anonymized', 'objectType' => $objectType, 'objectId' => $objectId, 'label' => (string) ($target['label'] ?? ''), 'stage' => 'stage2', 'mode' => 'anonymize'];
            }
            if (!$this->coldArchive->destroy($tenantId, $storageKey)) {
                throw new \RuntimeException('Stage-2 provider did not confirm removal of the early-expired package.');
            }
            $this->removeStage2Entry($tenantId, (string) ($target['id'] ?? ''));
            if ($mode === 'tombstone') {
                $this->appendTombstone($tenantId, $objectType, $objectId, 'stage2', $mode, (string) ($target['label'] ?? ''), (string) ($target['checksum'] ?? ''), [
                    'approvalId' => (string) ($row['id'] ?? ''), 'overrideHold' => $overrideHold,
                ]);
            }
            $this->appendLedger($tenantId, $ctx->user->id, $ctx->user->name, 'expire', $objectType, [
                'entryId' => (string) ($target['id'] ?? ''), 'objectId' => $objectId, 'label' => (string) ($target['label'] ?? ''),
                'stage' => 'stage2', 'mode' => $mode, 'storageKey' => $storageKey, 'checksum' => (string) ($target['checksum'] ?? ''),
            ] + $details);
            $this->resolveReviewsFor($tenantId, $objectType, $objectId, 'stage2', $ctx->user->id, $ctx->user->name, $mode === 'tombstone' ? 'expired_tombstone' : 'expired');
            return ['action' => 'expired', 'objectType' => $objectType, 'objectId' => $objectId, 'label' => (string) ($target['label'] ?? ''), 'stage' => 'stage2', 'mode' => $mode];
        }
        throw HttpException::validation(['stage' => 'Select stage1 or stage2.']);
    }

    /** @param array<string,mixed> $entry @param array<string,mixed> $details */
    private function anonymiseStage1Entry(string $tenantId, string $objectType, array $entry, string $actorId, string $actorName, array $details = []): void
    {
        $provider = $this->providers->providerFor($objectType);
        if ($provider === null) {
            return;
        }
        $now = Dates::now();
        $payload = $provider->anonymisePayload($tenantId, $objectType, is_array($entry['payload'] ?? null) ? $entry['payload'] : []);
        $provider->saveStage1Entry($tenantId, $objectType, (string) $entry['id'], $payload, [
            'objectId' => (string) ($entry['objectId'] ?? $entry['id']),
            'label' => (string) ($entry['label'] ?? $entry['id']),
            'archivedAt' => (string) ($entry['archivedAt'] ?? $now),
            'stage1EnteredAt' => (string) ($entry['stage1EnteredAt'] ?? ($entry['archivedAt'] ?? $now)),
            'archiveYear' => (string) ($entry['archiveYear'] ?? gmdate('Y')),
            'checksum' => (string) ($entry['checksum'] ?? ''),
            'anonymisedAt' => $now,
        ]);
        $this->appendLedger($tenantId, $actorId, $actorName, 'anonymize', $objectType, [
            'objectId' => (string) ($entry['objectId'] ?? $entry['id']),
            'label' => (string) ($entry['label'] ?? $entry['id']),
            'stage' => 'stage1',
            'mode' => 'anonymize',
            'checksum' => (string) hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: ''),
        ] + $details);
        $this->resolveReviewsFor($tenantId, $objectType, (string) ($entry['objectId'] ?? $entry['id']), 'stage1', $actorId, $actorName, 'anonymised');
    }

    /** @param array<string,mixed> $entry @param array<string,mixed> $details */
    private function expireStage1Entry(string $tenantId, string $objectType, array $entry, string $mode, string $actorId, string $actorName, array $details = []): void
    {
        $provider = $this->providers->providerFor($objectType);
        if ($provider === null) {
            return;
        }
        $provider->removeStage1Entry($tenantId, $objectType, (string) $entry['id']);
        $label = (string) ($entry['label'] ?? $entry['id']);
        $objectId = (string) ($entry['objectId'] ?? $entry['id']);
        if ($mode === 'tombstone') {
            $this->appendTombstone($tenantId, $objectType, $objectId, 'stage1', $mode, $label, (string) ($entry['checksum'] ?? ''), array_intersect_key($details, array_flip(['approvalId', 'overrideHold'])));
        }
        $this->appendLedger($tenantId, $actorId, $actorName, 'expire', $objectType, [
            'objectId' => $objectId,
            'label' => $label,
            'stage' => 'stage1',
            'mode' => $mode,
            'checksum' => (string) ($entry['checksum'] ?? ''),
        ] + $details);
        $this->resolveReviewsFor($tenantId, $objectType, $objectId, 'stage1', $actorId, $actorName, $mode === 'tombstone' ? 'expired_tombstone' : 'expired');
    }

    /** @param array<string,mixed> $payload @return array<int,array<string,mixed>> */
    private function entryHolds(string $tenantId, string $objectType, string $objectId, string $label, array $payload): array
    {
        $holds = $this->holds->blocksPayload($tenantId, $objectType, $objectId, $payload);
        if ($this->payloadHasLegalHold($payload)) {
            $holds[] = ['id' => $objectId, 'reference' => $label !== '' ? $label : $objectId, 'legalHold' => true];
        }
        return $holds;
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
        foreach ($this->providers->descriptors() as $type => $descriptor) {
            $provider = $this->providers->providerFor($type);
            if ($provider === null) {
                continue;
            }
            foreach ($provider->activePayloads($tenantId, $type) as $item) {
                if (is_array($item) && $this->payloadContainsSubject($item, $name, $email)) {
                    $collectPayloadHolds($type, (string) ($item['id'] ?? ''), $item);
                }
            }
            foreach ($provider->stage1Entries($tenantId, $type) as $entry) {
                $payload = is_array($entry['payload'] ?? null) ? $entry['payload'] : [];
                if (!$this->payloadContainsSubject($payload, $name, $email)) {
                    continue;
                }
                if ($type === 'drawers') { $drawers++; } else { $records++; }
                $collectPayloadHolds($type, (string) ($entry['objectId'] ?? ''), $payload);
            }
        }
        foreach ($this->rawStage2Entries($tenantId) as $entry) {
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
        foreach ($this->providers->descriptors() as $type => $descriptor) {
            $provider = $this->providers->providerFor($type);
            if ($provider === null) {
                continue;
            }
            foreach ($provider->stage1Entries($tenantId, $type) as $entry) {
                $payload = is_array($entry['payload'] ?? null) ? $entry['payload'] : [];
                if (!$this->payloadContainsSubject($payload, $name, $email)) {
                    continue;
                }
                $hits = $this->redactPayload($payload, $name, $email);
                if ($hits <= 0) {
                    continue;
                }
                $label = (string) ($entry['label'] ?? '');
                $this->redactPayload($label, $name, $email);
                $provider->saveStage1Entry($tenantId, $type, (string) $entry['id'], $payload, [
                    'objectId' => (string) $entry['objectId'], 'label' => $label,
                    'archivedAt' => (string) ($entry['archivedAt'] ?? ''), 'stage1EnteredAt' => (string) ($entry['stage1EnteredAt'] ?? ''),
                    'archiveYear' => (string) ($entry['archiveYear'] ?? ''), 'checksum' => (string) ($entry['checksum'] ?? ''),
                    'anonymisedAt' => $entry['anonymisedAt'] ?? null,
                ]);
                if ($type === 'drawers') { $counts['archiveDrawers']++; } else { $counts['archiveRecords']++; }
            }
        }
        $entries = $this->rawStage2Entries($tenantId);
        $changed = false;
        foreach ($entries as $index => $entry) {
            $type = (string) ($entry['objectType'] ?? '');
            $provider = $this->providers->providerFor($type);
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
            if ($provider !== null) {
                $package = $provider->resealPackage($tenantId, $type, $package);
            }
            $receipt = $this->coldArchive->seal($tenantId, (string) ($entry['packageId'] ?? ''), $package);
            if (!$this->coldArchive->verify($tenantId, (string) $receipt['storageKey'])) {
                throw new \RuntimeException('Stage-2 privacy re-seal verification failed; source package left intact.');
            }
            $entries[$index]['checksum'] = $receipt['checksum'];
            $entries[$index]['sizeBytes'] = $receipt['sizeBytes'];
            $label = (string) ($entry['label'] ?? '');
            if ($this->redactPayload($label, $name, $email) > 0) {
                $entries[$index]['label'] = $label;
            }
            $changed = true;
            if ($type === 'drawers') { $counts['archiveStage2Drawers']++; } else { $counts['archiveStage2Records']++; }
        }
        if ($changed) {
            $this->saveStage2Entries($tenantId, $entries);
        }
        return ['counts' => $counts, 'total' => array_sum($counts)];
    }

    /** @return array<string,mixed> */
    public function exportSubjectArchiveData(string $tenantId, string $email, string $name): array
    {
        $records = [];
        $stage2Records = [];
        $drawers = [];
        $stage2Drawers = [];
        foreach ($this->providers->descriptors() as $type => $descriptor) {
            $provider = $this->providers->providerFor($type);
            if ($provider === null) {
                continue;
            }
            foreach ($provider->stage1Entries($tenantId, $type) as $entry) {
                $payload = is_array($entry['payload'] ?? null) ? $entry['payload'] : [];
                if (!$this->payloadContainsSubject($payload, $name, $email)) {
                    continue;
                }
                if ($type === 'drawers') {
                    $package = $payload;
                    $drawer = is_array($package['drawer'] ?? null) ? $package['drawer'] : [];
                    $drawers[] = [
                        'drawerId' => (string) ($package['id'] ?? ''),
                        'key' => (string) ($drawer['key'] ?? ''),
                        'name' => (string) ($drawer['name'] ?? ''),
                        'archivedAt' => (string) ($package['archivedAt'] ?? ''),
                        'package' => $package,
                    ];
                } else {
                    $records[] = [
                        'objectType' => $type,
                        'archiveFile' => 'archive/' . (string) ($entry['archiveYear'] ?? '0000') . '/' . $type . '.json',
                        'record' => $payload,
                    ];
                }
            }
        }
        foreach ($this->rawStage2Entries($tenantId) as $entry) {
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
     * Apply a GDPR rectification to archived records and packages in both
     * stage 1 and stage 2, re-sealing integrity checksums afterwards.
     *
     * @param array<string,string> $changes
     * @return array<string,mixed>
     */
    public function rectifyArchiveSubject(string $tenantId, string $oldName, string $oldEmail, array $changes): array
    {
        $oldEmail = strtolower(trim($oldEmail));
        $oldName = trim($oldName);
        $counts = ['archiveRecords' => 0, 'archiveStage2Records' => 0, 'archiveDrawers' => 0, 'archiveStage2Drawers' => 0];
        foreach ($this->providers->descriptors() as $type => $descriptor) {
            $provider = $this->providers->providerFor($type);
            if ($provider === null) {
                continue;
            }
            foreach ($provider->stage1Entries($tenantId, $type) as $entry) {
                $payload = is_array($entry['payload'] ?? null) ? $entry['payload'] : [];
                if (!$this->payloadContainsSubject($payload, $oldName, $oldEmail)) {
                    continue;
                }
                $hits = $this->rectifyPayload($payload, $oldName, $oldEmail, $changes);
                if ($hits <= 0) {
                    continue;
                }
                $label = (string) ($entry['label'] ?? '');
                $this->rectifyPayload($label, $oldName, $oldEmail, $changes);
                $provider->saveStage1Entry($tenantId, $type, (string) $entry['id'], $payload, [
                    'objectId' => (string) $entry['objectId'], 'label' => $label,
                    'archivedAt' => (string) ($entry['archivedAt'] ?? ''), 'stage1EnteredAt' => (string) ($entry['stage1EnteredAt'] ?? ''),
                    'archiveYear' => (string) ($entry['archiveYear'] ?? ''), 'checksum' => (string) ($entry['checksum'] ?? ''),
                    'anonymisedAt' => $entry['anonymisedAt'] ?? null,
                ]);
                if ($type === 'drawers') { $counts['archiveDrawers']++; } else { $counts['archiveRecords']++; }
            }
        }
        $entries = $this->rawStage2Entries($tenantId);
        $changed = false;
        foreach ($entries as $index => $entry) {
            $type = (string) ($entry['objectType'] ?? '');
            $provider = $this->providers->providerFor($type);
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
            if ($provider !== null) {
                $package = $provider->resealPackage($tenantId, $type, $package);
            }
            $receipt = $this->coldArchive->seal($tenantId, (string) ($entry['packageId'] ?? ''), $package);
            if (!$this->coldArchive->verify($tenantId, (string) $receipt['storageKey'])) {
                throw new \RuntimeException('Stage-2 privacy rectification re-seal verification failed.');
            }
            $entries[$index]['checksum'] = $receipt['checksum'];
            $entries[$index]['sizeBytes'] = $receipt['sizeBytes'];
            $label = (string) ($entry['label'] ?? '');
            if ($this->rectifyPayload($label, $oldName, $oldEmail, $changes) > 0) {
                $entries[$index]['label'] = $label;
            }
            $changed = true;
            if ($type === 'drawers') { $counts['archiveStage2Drawers']++; } else { $counts['archiveStage2Records']++; }
        }
        if ($changed) {
            $this->saveStage2Entries($tenantId, $entries);
        }
        return ['counts' => $counts, 'total' => array_sum($counts)];
    }

    /**
     * Traverse active archive stages for processing restriction/consent
     * metadata.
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
        foreach ($this->providers->descriptors() as $type => $descriptor) {
            $provider = $this->providers->providerFor($type);
            if ($provider === null) {
                continue;
            }
            foreach ($provider->stage1Entries($tenantId, $type) as $entry) {
                $payload = is_array($entry['payload'] ?? null) ? $entry['payload'] : [];
                if (!$this->payloadContainsSubject($payload, $name, $email)) {
                    continue;
                }
                $flag($payload);
                $provider->saveStage1Entry($tenantId, $type, (string) $entry['id'], $payload, [
                    'objectId' => (string) $entry['objectId'], 'label' => (string) ($entry['label'] ?? ''),
                    'archivedAt' => (string) ($entry['archivedAt'] ?? ''), 'stage1EnteredAt' => (string) ($entry['stage1EnteredAt'] ?? ''),
                    'archiveYear' => (string) ($entry['archiveYear'] ?? ''), 'checksum' => (string) ($entry['checksum'] ?? ''),
                    'anonymisedAt' => $entry['anonymisedAt'] ?? null,
                ]);
                if ($type === 'drawers') { $counts['archiveDrawers']++; } else { $counts['archiveRecords']++; }
            }
        }
        $entries = $this->rawStage2Entries($tenantId);
        $changed = false;
        foreach ($entries as $index => $entry) {
            $type = (string) ($entry['objectType'] ?? '');
            $provider = $this->providers->providerFor($type);
            try {
                $package = $this->coldArchive->retrieve($tenantId, (string) ($entry['storageKey'] ?? ''));
            } catch (Throwable) {
                continue;
            }
            if (!$this->payloadContainsSubject($package, $name, $email)) {
                continue;
            }
            $flag($package);
            if ($provider !== null) {
                $package = $provider->resealPackage($tenantId, $type, $package);
            }
            $receipt = $this->coldArchive->seal($tenantId, (string) ($entry['packageId'] ?? ''), $package);
            if (!$this->coldArchive->verify($tenantId, (string) $receipt['storageKey'])) {
                throw new \RuntimeException('Stage-2 privacy restriction re-seal verification failed.');
            }
            $entries[$index]['checksum'] = $receipt['checksum'];
            $entries[$index]['sizeBytes'] = $receipt['sizeBytes'];
            $changed = true;
            if ($type === 'drawers') { $counts['archiveStage2Drawers']++; } else { $counts['archiveStage2Records']++; }
        }
        if ($changed) {
            $this->saveStage2Entries($tenantId, $entries);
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
            foreach ($payload as &$value) {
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

    /** @return array<string, array<string,mixed>> */
    public function exportPoliciesForTenant(string $tenantId): array
    {
        return $this->policies($tenantId);
    }

    /** @param array<string,mixed> $rows @return int */
    public function importPolicies(string $tenantId, array $rows, bool $dry = false): int
    {
        $defaults = $this->policyDefaults();
        $stage1Ids = $this->stage1ActionIds();
        $stage2Ids = $this->stage2ActionIds();
        $modeIds = $this->expireModeIds();
        $clean = [];
        foreach ($this->providers->descriptors() as $type => $definition) {
            $row = is_array($rows[$type] ?? null) ? $rows[$type] : [];
            $enabled = array_key_exists('enabled', $row) ? (bool) $row['enabled'] : true;
            $ageDays = isset($row['ageDays']) && is_numeric($row['ageDays']) ? (int) $row['ageDays'] : (int) ($definition['defaultAgeDays'] ?? $defaults['ageDays']);
            if ($ageDays < 1 || $ageDays > 3650) {
                $ageDays = (int) ($definition['defaultAgeDays'] ?? $defaults['ageDays']);
            }
            $supportsAnonymise = (bool) ($definition['supportsAnonymise'] ?? true);
            $stage1Next = isset($row['stage1Next']) && in_array((string) $row['stage1Next'], $stage1Ids, true) ? (string) $row['stage1Next'] : $defaults['stage1Next'];
            $stage2Next = isset($row['stage2Next']) && in_array((string) $row['stage2Next'], $stage2Ids, true) ? (string) $row['stage2Next'] : $defaults['stage2Next'];
            $expireMode = isset($row['expireMode']) && in_array((string) $row['expireMode'], $modeIds, true) ? (string) $row['expireMode'] : $defaults['expireMode'];
            if (!$supportsAnonymise) {
                if ($stage1Next === 'anonymize') { $stage1Next = in_array('stage2', $stage1Ids, true) ? 'stage2' : ($stage1Ids[0] ?? 'retain'); }
                if ($stage2Next === 'anonymize') { $stage2Next = in_array('retain', $stage2Ids, true) ? 'retain' : ($stage2Ids[0] ?? 'retain'); }
                if ($expireMode === 'anonymize') { $expireMode = in_array('purge', $modeIds, true) ? 'purge' : ($modeIds[0] ?? 'purge'); }
            }
            $clean[$type] = [
                'enabled' => $enabled,
                'ageDays' => $ageDays,
                'stage1RetainDays' => isset($row['stage1RetainDays']) && is_numeric($row['stage1RetainDays']) ? max(1, min(36500, (int) $row['stage1RetainDays'])) : $defaults['stage1RetainDays'],
                'stage1Next' => $stage1Next,
                'stage2RetainDays' => isset($row['stage2RetainDays']) && is_numeric($row['stage2RetainDays']) ? max(1, min(36500, (int) $row['stage2RetainDays'])) : $defaults['stage2RetainDays'],
                'stage2Next' => $stage2Next,
                'expireMode' => $expireMode,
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
