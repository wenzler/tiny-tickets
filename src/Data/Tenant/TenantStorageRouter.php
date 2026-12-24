<?php

declare(strict_types=1);

namespace TinyTickets\Data\Tenant;

use RuntimeException;
use TinyTickets\Contracts\RecordStoreInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Data\Json\JsonFileStore;
use TinyTickets\Data\Sql\PostgresConnection;
use TinyTickets\Data\Sql\PostgresDocumentStore;
use TinyTickets\Data\Sql\SqlDocumentStore;
use TinyTickets\Dto\StorageCapabilitiesDTO;
use TinyTickets\Dto\TicketFilterDTO;
use TinyTickets\Support\TenantStorageProfile;

/**
 * Routes platform/global documents to the local JSON control store and all
 * tenant-scoped operations to that tenant's isolated storage volume.
 *
 * Each tenant has a default volume (JSON directory, SQLite file or dedicated
 * PostgreSQL database), a tenant blob store and optional per-app bindings.
 * App-owned documents default to apps/<appId>/ inside the tenant volume and
 * blobs to blobs/<appId>/; an app binding may override the record backend
 * and/or blob location. Every binding belongs to exactly one tenant.
 */
final class TenantStorageRouter implements StorageInterface, RecordStoreInterface
{
    private const APP_FILE_MAP = [
        'tickets.json' => 'tiny_tickets',
        'changes.json' => 'tiny_tickets',
        'releases.json' => 'tiny_tickets',
        'problems.json' => 'tiny_tickets',
        'service_requests.json' => 'tiny_tickets',
        'knowledge.json' => 'tiny_tickets',
        'knowledge_feedback.json' => 'tiny_tickets',
        'knowledge_versions.json' => 'tiny_tickets',
        'feedback.json' => 'tiny_tickets',
        'pirs.json' => 'tiny_tickets',
        'improvement_actions.json' => 'tiny_tickets',
        'assets.json' => 'tiny_tickets',
        'customer_organisations.json' => 'tiny_tickets',
        'customer_contacts.json' => 'tiny_tickets',
        'customer_sites.json' => 'tiny_tickets',
        'customer_contracts.json' => 'tiny_tickets',
        'vulnerabilities.json' => 'tiny_tickets',
        'sla_levels.json' => 'tiny_tickets',
        'sla_calendars.json' => 'tiny_tickets',
        'sla_policies.json' => 'tiny_tickets',
        'sla_alerts.json' => 'tiny_tickets',
        'change_templates.json' => 'tiny_tickets',
        'change_calendar_windows.json' => 'tiny_tickets',
        'service_catalog_items.json' => 'tiny_tickets',
        'major_incident_updates.json' => 'tiny_tickets',
        'projects.json' => 'scope_crepe',
        'work_items.json' => 'scope_crepe',
        'sprints.json' => 'scope_crepe',
        'project_history.json' => 'scope_crepe',
        'project_access.json' => 'scope_crepe',
        'prince2_governance.json' => 'scope_crepe',
        'standups.json' => 'scope_crepe',
        'standup_sessions.json' => 'scope_crepe',
        'ceremony_sessions.json' => 'scope_crepe',
        'work_plaza_products.json' => 'work_plaza',
    ];

    private const APP_PREFIX_MAP = [
        'drawer_' => 'doc_drawer',
        'sale_sail_' => 'sale_sail',
        'governance_' => 'governance',
        'privacy_' => 'governance',
    ];

    private const ARCHIVE_TYPE_APP = [
        'tickets' => 'tiny_tickets',
        'changes' => 'tiny_tickets',
        'problems' => 'tiny_tickets',
        'service_requests' => 'tiny_tickets',
        'customers' => 'tiny_tickets',
        'customer_organisations' => 'tiny_tickets',
        'customer_contacts' => 'tiny_tickets',
        'customer_sites' => 'tiny_tickets',
        'customer_contracts' => 'tiny_tickets',
        'contracts' => 'tiny_tickets',
        'drawer_drawers' => 'doc_drawer',
        'projects' => 'scope_crepe',
        'work_items' => 'scope_crepe',
        'sprints' => 'scope_crepe',
        'standups' => 'scope_crepe',
        'standup_sessions' => 'scope_crepe',
        'ceremony_sessions' => 'scope_crepe',
        'prince2_governance' => 'scope_crepe',
        'work_plaza_products' => 'work_plaza',
    ];

    private readonly JsonFileStore $controlStore;
    /** @var array<string, StorageInterface> */
    private array $tenantStores = [];

    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly string $dataDir,
        JsonFileStore $controlStore,
        private readonly array $config,
        private readonly bool $readOnly = false,
    ) {
        $this->controlStore = $controlStore;
    }

    public function controlStore(): JsonFileStore
    {
        return $this->controlStore;
    }

    public function directory(): string
    {
        return $this->dataDir;
    }

    public function capabilities(): StorageCapabilitiesDTO
    {
        return new StorageCapabilitiesDTO(
            driver: 'json',
            tenantScopedTree: true,
            archivePartitions: true,
            transactions: false,
            multiWriter: false,
            fullTextHistorySearch: false,
            materializedReadModels: false,
            legacyLayoutDetected: false,
        );
    }

    public function capabilitiesForTenant(string $tenantId, ?string $appId = null): StorageCapabilitiesDTO
    {
        return $this->storeForApp($tenantId, $appId)->capabilities();
    }

    /** Whether this tenant/app volume supports indexed row/search operations. */
    public function supportsRecordStoreForTenant(string $tenantId, ?string $appId = null): bool
    {
        return in_array($this->profileFor($tenantId, $appId)['driver'], ['sqlite', 'pgsql'], true);
    }

    public function legacyLayoutDetected(): bool
    {
        return false;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    public function read(string $file, array $default = []): array
    {
        return $this->controlStore->read($file, $default);
    }

    public function mutate(string $file, callable $mutator, array $default = []): mixed
    {
        return $this->controlStore->mutate($file, $mutator, $default);
    }

    public function appendLine(string $file, string $line, int $mode = 0660): void
    {
        $this->controlStore->appendLine($file, $line, $mode);
    }

    public function restrict(string $file, int $mode): void
    {
        $this->controlStore->restrict($file, $mode);
    }

    public function tenantDirectory(string $tenantId, ?string $appId = null): string
    {
        $this->assertTenantId($tenantId);
        $profile = $this->profileFor($tenantId, $appId);
        return $this->tenantRoot($tenantId, $profile['config'], $appId !== null && !empty($profile['recordOverride']) ? $appId : null);
    }

    /** Logical app namespace directory inside a tenant volume (apps live inside tenants). */
    public function tenantAppDirectory(string $tenantId, string $appId): string
    {
        $this->assertTenantId($tenantId);
        if (preg_match(TenantStorageProfile::APP_ID_PATTERN, $appId) !== 1) {
            throw new RuntimeException('Invalid app identifier.');
        }
        $profile = $this->profileFor($tenantId, $appId);
        if (!empty($profile['recordOverride'])) {
            return $this->tenantRoot($tenantId, $profile['config'], $appId);
        }
        return rtrim($this->tenantDirectory($tenantId), '/') . '/apps/' . $appId;
    }

    public function tenantBlobRoot(string $tenantId): string
    {
        $this->assertTenantId($tenantId);
        $profile = $this->profileFor($tenantId);
        return $this->blobBaseForProfile($tenantId, $profile, null);
    }

    /** Tenant/app blob directory: <blob base>/blobs/<appId>. */
    public function tenantBlobDirectory(string $tenantId, string $appId = 'core'): string
    {
        $this->assertTenantId($tenantId);
        if (preg_match(TenantStorageProfile::APP_ID_PATTERN, $appId) !== 1) {
            throw new RuntimeException('Invalid app identifier.');
        }
        $profile = $this->profileFor($tenantId, $appId === 'core' ? null : $appId);
        $base = $this->blobBaseForProfile($tenantId, $profile, $appId === 'core' ? null : $appId);
        return rtrim($base, '/') . '/blobs/' . $appId;
    }

    /** Per-tenant/app cold archive directory, inside the tenant blob area by default. */
    public function tenantColdArchiveDirectory(string $tenantId, string $appId = 'core'): ?string
    {
        $this->assertTenantId($tenantId);
        $profile = $this->profileFor($tenantId, $appId === 'core' ? null : $appId);
        $blob = is_array($profile['config']['blob'] ?? null) ? $profile['config']['blob'] : [];
        if (isset($blob['coldPath']) && is_string($blob['coldPath']) && trim($blob['coldPath']) !== '') {
            return $this->resolvePath(trim($blob['coldPath']));
        }
        return rtrim($this->tenantBlobDirectory($tenantId, $appId), '/') . '/cold_archive';
    }

    public function readTenant(string $tenantId, string $file, array $default = []): array
    {
        [$store, $mapped] = $this->resolveTenantFile($tenantId, $file);
        return $store->readTenant($tenantId, $mapped, $default);
    }

    public function mutateTenant(string $tenantId, string $file, callable $mutator, array $default = []): mixed
    {
        [$store, $mapped] = $this->resolveTenantFile($tenantId, $file);
        return $store->mutateTenant($tenantId, $mapped, $mutator, $default);
    }

    public function tenantFileExists(string $tenantId, string $file): bool
    {
        [$store, $mapped] = $this->resolveTenantFile($tenantId, $file);
        return $store->tenantFileExists($tenantId, $mapped);
    }

    /** @return array<string, mixed> */
    public function readTenantApp(string $tenantId, string $appId, string $file, array $default = []): array
    {
        [$store, $mapped] = $this->resolveTenantAppFile($tenantId, $appId, $file);
        return $store->readTenant($tenantId, $mapped, $default);
    }

    public function mutateTenantApp(string $tenantId, string $appId, string $file, callable $mutator, array $default = []): mixed
    {
        [$store, $mapped] = $this->resolveTenantAppFile($tenantId, $appId, $file);
        return $store->mutateTenant($tenantId, $mapped, $mutator, $default);
    }

    public function tenantAppFileExists(string $tenantId, string $appId, string $file): bool
    {
        [$store, $mapped] = $this->resolveTenantAppFile($tenantId, $appId, $file);
        return $store->tenantFileExists($tenantId, $mapped);
    }

    /** @return array<string, mixed> */
    public function appStorageSummary(string $tenantId, string $appId): array
    {
        $this->assertTenantId($tenantId);
        if (preg_match(TenantStorageProfile::APP_ID_PATTERN, $appId) !== 1) {
            throw new RuntimeException('Invalid app identifier.');
        }
        $profile = $this->profileFor($tenantId, $appId);
        $blob = is_array($profile['config']['blob'] ?? null) ? $profile['config']['blob'] : [];
        return [
            'driver' => $profile['driver'],
            'region' => $profile['region'],
            'blobRegion' => $profile['blobRegion'],
            'recordOverride' => (bool) $profile['recordOverride'],
            'blobConfigured' => isset($blob['path']) || isset($blob['endpoint']) || isset($blob['bucket']),
        ];
    }

    /** @return string[] */
    public function tenantIds(): array
    {
        $ids = [];
        $doc = $this->controlStore->read('tenants.json', ['version' => 1, 'items' => []]);
        foreach (($doc['items'] ?? []) as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && $item['id'] !== '') {
                $ids[$item['id']] = true;
            }
        }
        foreach ($this->controlStore->tenantIds() as $id) {
            $ids[$id] = true;
        }
        if (is_dir($this->dataDir . '/tenants')) {
            foreach (scandir($this->dataDir . '/tenants') ?: [] as $entry) {
                if (is_string($entry) && preg_match('/^[A-Za-z0-9_-]{1,80}$/', $entry) === 1 && is_dir($this->dataDir . '/tenants/' . $entry)) {
                    $ids[$entry] = true;
                }
            }
        }
        $out = array_keys($ids);
        sort($out, SORT_STRING);
        return $out;
    }

    public function deleteTenantDirectory(string $tenantId): bool
    {
        if ($this->readOnly) {
            throw new RuntimeException('The data store is read-only.');
        }
        $this->assertTenantId($tenantId);
        $storage = $this->tenantRecord($tenantId)['storage'] ?? null;
        $appIds = is_array($storage['appBindings'] ?? null) ? array_keys($storage['appBindings']) : [];
        $profiles = ['' => $this->profileFor($tenantId)];
        foreach ($appIds as $appId) {
            if (is_string($appId) && $appId !== '') {
                $profiles[$appId] = $this->profileFor($tenantId, $appId);
            }
        }
        $this->invalidate($tenantId);
        $removed = false;
        $removedPaths = [];
        foreach ($profiles as $appId => $profile) {
            $appKey = $appId === '' ? null : $appId;
            $driver = $profile['driver'];
            $config = $profile['config'];
            if ($driver === 'sqlite') {
                $db = $this->sqlitePath($tenantId, $config, $appKey);
                foreach ([$db, $db . '-wal', $db . '-shm'] as $file) {
                    if (is_file($file) && @unlink($file)) {
                        $removed = true;
                    }
                }
            } elseif ($driver === 'pgsql') {
                $store = $this->storeForProfile($tenantId, $profile, $appKey);
                if ($store instanceof PostgresDocumentStore) {
                    $removed = $store->deleteTenantDirectory($tenantId) || $removed;
                }
            }
            $root = $this->tenantRoot($tenantId, $config, $appKey);
            $skipRoot = $driver === 'sqlite' && !$this->pathInsideTenants($root);
            if (is_dir($root) && !$skipRoot && $this->isSafeRemovalPath($root) && !isset($removedPaths[$root])) {
                $this->removeDirectory($root);
                $removedPaths[$root] = true;
                $removed = true;
            }
            $blobBase = $this->blobBaseForProfile($tenantId, $profile, $appKey);
            if (is_dir($blobBase) && $blobBase !== $root && $this->isSafeRemovalPath($blobBase) && !isset($removedPaths[$blobBase])) {
                $this->removeDirectory($blobBase);
                $removedPaths[$blobBase] = true;
                $removed = true;
            }
            if ($blobBase === $root && $skipRoot) {
                $appBlob = $this->tenantBlobDirectory($tenantId, $appKey ?? 'core');
                if (is_dir($appBlob) && $this->isSafeRemovalPath($appBlob) && !isset($removedPaths[$appBlob])) {
                    $this->removeDirectory($appBlob);
                    $removedPaths[$appBlob] = true;
                    $removed = true;
                }
            }
            $blob = is_array($config['blob'] ?? null) ? $config['blob'] : [];
            $coldPath = isset($blob['coldPath']) && is_string($blob['coldPath']) ? trim($blob['coldPath']) : '';
            if ($coldPath !== '') {
                $coldDir = $this->resolvePath($coldPath);
                if (is_dir($coldDir) && $this->isSafeRemovalPath($coldDir) && !isset($removedPaths[$coldDir])) {
                    $this->removeDirectory($coldDir);
                    $removedPaths[$coldDir] = true;
                    $removed = true;
                }
            }
        }
        return $removed;
    }

    /** @return string[] */
    public function tenantArchiveFiles(string $tenantId, string $type): array
    {
        $appId = $this->archiveTypeApp($type);
        return $this->storeForApp($tenantId, $appId)->tenantArchiveFiles($tenantId, $type);
    }

    /** @return array<string, mixed>|null */
    public function findCollectionRow(string $tenantId, string $file, string $id): ?array
    {
        $appId = $this->appForFile($file);
        $store = $this->storeForApp($tenantId, $appId);
        if (!$store instanceof RecordStoreInterface) {
            return null;
        }
        return $store->findCollectionRow($tenantId, $this->mapFileForStore($file, $appId, $store), $id);
    }

    /** @return array<string, mixed>|null */
    public function findArchivedRow(string $tenantId, string $type, string $id): ?array
    {
        $appId = $this->archiveTypeApp($type);
        $store = $this->storeForApp($tenantId, $appId);
        return $store instanceof RecordStoreInterface ? $store->findArchivedRow($tenantId, $type, $id) : null;
    }

    /** @param array<string, mixed> $row */
    public function saveCollectionRow(string $tenantId, string $file, array $row): void
    {
        $appId = $this->appForFile($file);
        $store = $this->storeForApp($tenantId, $appId);
        if (!$store instanceof RecordStoreInterface) {
            throw new RuntimeException('Tenant storage backend is not an indexed SQL backend.');
        }
        $store->saveCollectionRow($tenantId, $this->mapFileForStore($file, $appId, $store), $row);
    }

    /**
     * @param string[] $statusOrder
     * @param string[] $priorityOrder
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function searchTickets(TicketFilterDTO $filter, int $offset, int $limit, array $statusOrder = [], array $priorityOrder = []): array
    {
        $store = $this->storeForApp($filter->tenantId, 'tiny_tickets');
        if ($store instanceof RecordStoreInterface) {
            return $store->searchTickets($filter, $offset, $limit, $statusOrder, $priorityOrder);
        }
        return ['items' => [], 'total' => 0];
    }

    /**
     * @param array<string, mixed> $criteria
     * @return array<int, array<string, mixed>>
     */
    public function reportingRows(string $collectionFile, string $tenantId, array $criteria, int $limit, ?callable $filter = null): array
    {
        $appId = $this->appForFile($collectionFile);
        $store = $this->storeForApp($tenantId, $appId);
        if ($store instanceof RecordStoreInterface) {
            return $store->reportingRows($collectionFile, $tenantId, $criteria, $limit, $filter);
        }
        return [];
    }

    /** Used by storage configuration to verify a candidate default profile before saving it. */
    public function probeProfile(string $tenantId, array $storage, bool $connect = true): array
    {
        $this->assertTenantId($tenantId);
        $profile = $this->resolveProfile($tenantId, (string) ($storage['driver'] ?? 'json'), is_array($storage['config'] ?? null) ? $storage['config'] : [], []);
        return $this->probeResolvedProfile($tenantId, $profile, $connect, null);
    }

    /** Verify one candidate app binding before saving it. */
    public function probeAppBinding(string $tenantId, string $appId, array $binding): array
    {
        $this->assertTenantId($tenantId);
        if (preg_match(TenantStorageProfile::APP_ID_PATTERN, $appId) !== 1) {
            throw new RuntimeException('Invalid app identifier.');
        }
        $config = is_array($binding['config'] ?? null) ? $binding['config'] : [];
        if (empty($binding['recordOverride'])) {
            $blob = is_array($config['blob'] ?? null) ? $config['blob'] : [];
            if (isset($blob['path']) && is_string($blob['path']) && trim($blob['path']) !== '' && !$this->readOnly) {
                $dir = $this->resolvePath(trim($blob['path']));
                if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
                    throw new RuntimeException('Unable to create app blob directory.');
                }
            }
            return ['ok' => true, 'driver' => $this->profileFor($tenantId)['driver'], 'recordOverride' => false];
        }
        $profile = $this->resolveProfile(
            $tenantId,
            (string) ($binding['driver'] ?? 'json'),
            $config,
            ['region' => $binding['region'] ?? 'local', 'blobRegion' => $binding['blobRegion'] ?? 'local', 'recordOverride' => true]
        );
        return $this->probeResolvedProfile($tenantId, $profile, true, $appId);
    }

    public function profileSummary(string $tenantId): array
    {
        $record = $this->tenantRecord($tenantId);
        $storage = is_array($record['storage'] ?? null) ? $record['storage'] : null;
        $summary = TenantStorageProfile::publicSummary($storage);
        $profile = $this->profileFor($tenantId);
        $blob = is_array($profile['config']['blob'] ?? null) ? $profile['config']['blob'] : [];
        $blobConfigured = isset($blob['path']) || isset($blob['endpoint']) || isset($blob['bucket']);
        $summary['blobConfigured'] = $blobConfigured;
        $summary['blobStore']['configured'] = $blobConfigured;
        return $summary;
    }

    public function invalidate(string $tenantId): void
    {
        foreach (array_keys($this->tenantStores) as $key) {
            if ($key === $tenantId || str_starts_with($key, $tenantId . '|')) {
                unset($this->tenantStores[$key]);
            }
        }
    }

    public function tenantRecord(string $tenantId): ?array
    {
        $doc = $this->controlStore->read('tenants.json', ['version' => 1, 'items' => []]);
        foreach (($doc['items'] ?? []) as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $tenantId) {
                return $item;
            }
        }
        return null;
    }

    /** @return array{driver:string,region:string,state:string,blobRegion:string,recordOverride:bool,config:array<string,mixed>} */
    private function profileFor(string $tenantId, ?string $appId = null): array
    {
        $this->assertTenantId($tenantId);
        $record = $this->tenantRecord($tenantId);
        $storage = is_array($record['storage'] ?? null) ? $record['storage'] : null;
        if ($storage === null) {
            return $this->resolveProfile($tenantId, 'json', [], []);
        }
        $driver = strtolower((string) ($storage['driver'] ?? 'json'));
        $config = [];
        if (isset($storage['configEncrypted']) && is_string($storage['configEncrypted']) && $storage['configEncrypted'] !== '') {
            $config = TenantStorageProfile::decryptConfig($storage['configEncrypted'], $this->appSecret());
        } elseif (is_array($storage['config'] ?? null)) {
            $config = $storage['config'];
        }
        $default = $this->resolveProfile($tenantId, $driver, $config, $storage);
        if ($appId === null || $appId === '') {
            return $default;
        }
        $binding = is_array($storage['appBindings'][$appId] ?? null) ? $storage['appBindings'][$appId] : null;
        if ($binding === null) {
            return $default;
        }
        $bindingConfig = [];
        if (isset($binding['configEncrypted']) && is_string($binding['configEncrypted']) && $binding['configEncrypted'] !== '') {
            $bindingConfig = TenantStorageProfile::decryptConfig($binding['configEncrypted'], $this->appSecret());
        } elseif (is_array($binding['config'] ?? null)) {
            $bindingConfig = $binding['config'];
        }
        if (!empty($binding['recordOverride'])) {
            $bindingDriver = strtolower((string) ($binding['driver'] ?? $driver));
            $profile = $this->resolveProfile($tenantId, $bindingDriver, $bindingConfig, $binding);
            $profile['recordOverride'] = true;
            return $profile;
        }
        $merged = $default['config'];
        $defaultBlob = is_array($merged['blob'] ?? null) ? $merged['blob'] : [];
        $bindingBlob = is_array($bindingConfig['blob'] ?? null) ? $bindingConfig['blob'] : [];
        if ($bindingBlob !== []) {
            $merged['blob'] = array_replace_recursive($defaultBlob, $bindingBlob);
        }
        $merged['driver'] = $default['driver'];
        $profile = $this->resolveProfile($tenantId, $default['driver'], $merged, $binding);
        $profile['recordOverride'] = false;
        return $profile;
    }

    /** @return array{driver:string,region:string,state:string,blobRegion:string,recordOverride:bool,config:array<string,mixed>} */
    private function resolveProfile(string $tenantId, string $driver, array $config, array $storage): array
    {
        if (!in_array($driver, TenantStorageProfile::DRIVERS, true)) {
            throw new RuntimeException('Unsupported tenant storage driver: ' . $driver);
        }
        $config['driver'] = $driver;
        $config['recordOverride'] = !empty($storage['recordOverride']);
        $region = trim((string) ($storage['region'] ?? 'local')) ?: 'local';
        $blob = is_array($config['blob'] ?? null) ? $config['blob'] : [];
        return [
            'driver' => $driver,
            'region' => $region,
            'state' => (string) ($storage['state'] ?? 'active'),
            'blobRegion' => (string) ($storage['blobRegion'] ?? $blob['region'] ?? $region),
            'recordOverride' => (bool) ($storage['recordOverride'] ?? false),
            'config' => $config,
        ];
    }

    private function storeFor(string $tenantId): StorageInterface
    {
        $this->assertTenantId($tenantId);
        if (isset($this->tenantStores[$tenantId])) {
            return $this->tenantStores[$tenantId];
        }
        return $this->tenantStores[$tenantId] = $this->createStore($tenantId, $this->profileFor($tenantId), null);
    }

    private function storeForApp(string $tenantId, ?string $appId): StorageInterface
    {
        $this->assertTenantId($tenantId);
        if ($appId === null || $appId === '' || $appId === 'core') {
            return $this->storeFor($tenantId);
        }
        $profile = $this->profileFor($tenantId, $appId);
        if (empty($profile['recordOverride'])) {
            return $this->storeFor($tenantId);
        }
        $key = $tenantId . '|' . $appId;
        if (isset($this->tenantStores[$key])) {
            return $this->tenantStores[$key];
        }
        return $this->tenantStores[$key] = $this->createStore($tenantId, $profile, $appId);
    }

    private function storeForProfile(string $tenantId, array $profile, ?string $appId): StorageInterface
    {
        $key = $tenantId . ($appId !== null && $appId !== '' ? '|' . $appId : '');
        if (isset($this->tenantStores[$key])) {
            return $this->tenantStores[$key];
        }
        return $this->tenantStores[$key] = $this->createStore($tenantId, $profile, $appId);
    }

    private function createStore(string $tenantId, array $profile, ?string $appId): StorageInterface
    {
        $driver = $profile['driver'];
        $config = $profile['config'];
        if ($driver === 'json') {
            return new TenantJsonVolumeStore($tenantId, $this->tenantRoot($tenantId, $config, $appId), $this->readOnly);
        }
        if ($driver === 'sqlite') {
            return new SqlDocumentStore($this->dataDir, $this->sqlitePath($tenantId, $config, $appId), $this->readOnly);
        }
        $connection = $this->postgresConnection($config, false);
        return new PostgresDocumentStore($this->tenantRoot($tenantId, $config, $appId), $connection);
    }

    /** @return array{0:StorageInterface,1:string} */
    private function resolveTenantAppFile(string $tenantId, string $appId, string $file): array
    {
        $this->assertTenantId($tenantId);
        if (preg_match(TenantStorageProfile::APP_ID_PATTERN, $appId) !== 1) {
            throw new RuntimeException('Invalid app identifier.');
        }
        $profile = $this->profileFor($tenantId, $appId);
        $store = !empty($profile['recordOverride'])
            ? $this->storeForProfile($tenantId, $profile, $appId)
            : $this->storeFor($tenantId);
        $mapped = $file;
        if (empty($profile['recordOverride']) && $store instanceof TenantJsonVolumeStore) {
            $mapped = 'apps/' . $appId . '/' . ltrim($file, '/');
        }
        return [$store, $mapped];
    }

    /** @return array{0:StorageInterface,1:string} */
    private function resolveTenantFile(string $tenantId, string $file): array
    {
        $appId = $this->appForFile($file);
        $profile = $this->profileFor($tenantId, $appId);
        $store = $appId !== null && !empty($profile['recordOverride'])
            ? $this->storeForProfile($tenantId, $profile, $appId)
            : $this->storeFor($tenantId);
        return [$store, $this->mapFileForStore($file, $appId, $store, !empty($profile['recordOverride']))];
    }

    private function mapFileForStore(string $file, ?string $appId, StorageInterface $store, bool $recordOverride = false): string
    {
        if ($appId === null || $appId === '' || $recordOverride) {
            return $file;
        }
        if ($store instanceof TenantJsonVolumeStore) {
            $normalized = ltrim($file, '/');
            if (str_starts_with($normalized, 'apps/' . $appId . '/')) {
                return $normalized;
            }
            return 'apps/' . $appId . '/' . $normalized;
        }
        return $file;
    }

    private function appForFile(string $file): ?string
    {
        $file = ltrim(str_replace('\\', '/', $file), '/');
        if (str_starts_with($file, 'apps/')) {
            $parts = explode('/', $file);
            return isset($parts[1]) && preg_match(TenantStorageProfile::APP_ID_PATTERN, $parts[1]) === 1 ? $parts[1] : null;
        }
        if (str_starts_with($file, 'archive/')) {
            if (preg_match('#^archive/\d{4}/([a-z0-9_]+)\.json$#', $file, $m) === 1) {
                return $this->archiveTypeApp($m[1]);
            }
            return null;
        }
        if (isset(self::APP_FILE_MAP[$file])) {
            return self::APP_FILE_MAP[$file];
        }
        foreach (self::APP_PREFIX_MAP as $prefix => $appId) {
            if (str_starts_with($file, $prefix)) {
                return $appId;
            }
        }
        return null;
    }

    private function archiveTypeApp(string $type): ?string
    {
        if (isset(self::ARCHIVE_TYPE_APP[$type])) {
            return self::ARCHIVE_TYPE_APP[$type];
        }
        if (str_starts_with($type, 'sale_sail_')) {
            return 'sale_sail';
        }
        if (str_starts_with($type, 'governance_') || str_starts_with($type, 'privacy_')) {
            return 'governance';
        }
        if (str_starts_with($type, 'drawer_')) {
            return 'doc_drawer';
        }
        return null;
    }

    /** @param array<string, mixed> $config */
    private function tenantRoot(string $tenantId, array $config, ?string $appId = null): string
    {
        $path = $config['path'] ?? null;
        if (is_string($path) && trim($path) !== '') {
            $resolved = $this->resolvePath(trim($path));
            if (($config['driver'] ?? 'json') === 'sqlite') {
                return dirname($resolved);
            }
            return rtrim($resolved, '/');
        }
        $base = rtrim($this->dataDir, '/') . '/tenants/' . $tenantId;
        if ($appId !== null && $appId !== '' && !empty($config['recordOverride'])) {
            return $base . '/apps/' . $appId;
        }
        return $base;
    }

    /** @param array<string, mixed> $config */
    private function sqlitePath(string $tenantId, array $config, ?string $appId = null): string
    {
        $path = $config['path'] ?? null;
        if (is_string($path) && trim($path) !== '') {
            return $this->resolvePath(trim($path));
        }
        return $this->tenantRoot($tenantId, $config, $appId) . '/storage.sqlite';
    }

    private function blobBaseForProfile(string $tenantId, array $profile, ?string $appId): string
    {
        $config = $profile['config'];
        $blob = is_array($config['blob'] ?? null) ? $config['blob'] : [];
        if (isset($blob['path']) && is_string($blob['path']) && trim($blob['path']) !== '') {
            return rtrim($this->resolvePath(trim($blob['path'])), '/');
        }
        if (($config['driver'] ?? 'json') === 'sqlite' && isset($config['path']) && is_string($config['path']) && trim($config['path']) !== '') {
            $db = $this->sqlitePath($tenantId, $config, $appId);
            return dirname($db) . '/' . pathinfo($db, PATHINFO_FILENAME) . '_blobs';
        }
        return $this->tenantRoot($tenantId, $config, $appId);
    }

    private function resolvePath(string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $path) === 1) {
            return $path;
        }
        return rtrim($this->dataDir, '/') . '/' . ltrim($path, '/');
    }

    /** @param array<string, mixed> $config */
    private function postgresConnection(array $config, bool $readOnly): PostgresConnection
    {
        $mapped = [
            'postgres_dsn' => (string) ($config['dsn'] ?? ''),
            'postgres_host' => (string) ($config['host'] ?? '127.0.0.1'),
            'postgres_port' => (int) ($config['port'] ?? 5432),
            'postgres_dbname' => (string) ($config['dbname'] ?? ''),
            'postgres_user' => (string) ($config['user'] ?? ''),
            'postgres_password' => (string) ($config['password'] ?? ''),
            'postgres_sslmode' => (string) ($config['sslmode'] ?? 'prefer'),
        ];
        return PostgresConnection::fromConfig($mapped, $readOnly);
    }

    private function probeResolvedProfile(string $tenantId, array $profile, bool $connect, ?string $appId): array
    {
        if (!$connect) {
            return ['ok' => true, 'driver' => $profile['driver']];
        }
        if ($profile['driver'] === 'json') {
            $dir = $this->tenantRoot($tenantId, $profile['config'], $appId);
            if (!$this->readOnly && !is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
                throw new RuntimeException('Unable to create tenant JSON volume directory.');
            }
            return ['ok' => true, 'driver' => 'json'];
        }
        if ($profile['driver'] === 'sqlite') {
            $path = $this->sqlitePath($tenantId, $profile['config'], $appId);
            $dir = dirname($path);
            if (!$this->readOnly && !is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
                throw new RuntimeException('Unable to create tenant SQLite directory.');
            }
            $store = new SqlDocumentStore($this->dataDir, $path, $this->readOnly);
            return ['ok' => true, 'driver' => 'sqlite', 'capabilities' => $store->capabilities()->toArray()];
        }
        $conn = $this->postgresConnection($profile['config'], $connect);
        if ($connect) {
            $conn->pdo->query('SELECT 1');
        }
        return ['ok' => true, 'driver' => 'pgsql'];
    }

    private function appSecret(): string
    {
        $doc = $this->controlStore->read('secrets.json', []);
        $secret = $doc['app']['appSecret'] ?? null;
        if (!is_string($secret) || $secret === '') {
            throw new RuntimeException('Application secret is not initialised for tenant storage credentials.');
        }
        return $secret;
    }

    /** Refuse to recursively delete filesystem roots, the control data dir or shared tenant parent. */
    private function isSafeRemovalPath(string $path): bool
    {
        $real = realpath($path);
        if ($real === false || $real === '/' || preg_match('#^[A-Za-z]:[\\\\/]?$#', $real) === 1) {
            return false;
        }
        $dataReal = realpath($this->dataDir);
        if ($dataReal !== false) {
            if ($real === $dataReal || str_starts_with($dataReal . DIRECTORY_SEPARATOR, $real . DIRECTORY_SEPARATOR)) {
                return false;
            }
            $tenantsReal = realpath($this->dataDir . '/tenants');
            if ($tenantsReal !== false && $real === $tenantsReal) {
                return false;
            }
            if (str_starts_with($real, $dataReal . DIRECTORY_SEPARATOR)) {
                $relative = substr($real, strlen($dataReal) + 1);
                if ($relative === 'tenants' || str_starts_with($relative, 'tenants' . DIRECTORY_SEPARATOR)) {
                    return true;
                }
                $protected = ['tenants', 'attachments', 'cold-archive', '.htaccess', 'secrets.json', 'tenants.json', 'rate_limits.json', 'jobs.json'];
                return !in_array($relative, $protected, true);
            }
        }
        return true;
    }

    private function pathInsideTenants(string $path): bool
    {
        $real = realpath($path);
        $base = realpath($this->dataDir . '/tenants');
        if ($real !== false && $base !== false) {
            return $real === $base || str_starts_with($real, $base . DIRECTORY_SEPARATOR);
        }
        return str_starts_with(rtrim($path, '/'), rtrim($this->dataDir, '/') . '/tenants/');
    }

    private function removeDirectory(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function assertTenantId(string $tenantId): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $tenantId) !== 1) {
            throw new RuntimeException('Invalid tenant identifier.');
        }
    }
}
