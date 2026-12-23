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
 * tenant-scoped operations to that tenant's own isolated storage volume.
 * Each tenant has one JSON directory, SQLite file or PostgreSQL database;
 * credentials and backend config are stored encrypted on the control record.
 */
final class TenantStorageRouter implements StorageInterface, RecordStoreInterface
{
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

    public function capabilitiesForTenant(string $tenantId): StorageCapabilitiesDTO
    {
        return $this->storeFor($tenantId)->capabilities();
    }

    /** Whether this tenant's volume supports indexed row/search operations. */
    public function supportsRecordStoreForTenant(string $tenantId): bool
    {
        return in_array($this->profileFor($tenantId)['driver'], ['sqlite', 'pgsql'], true);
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

    public function tenantDirectory(string $tenantId): string
    {
        $this->assertTenantId($tenantId);
        $profile = $this->profileFor($tenantId);
        return $this->tenantRoot($tenantId, $profile['config']);
    }

    public function tenantBlobDirectory(string $tenantId): string
    {
        $this->assertTenantId($tenantId);
        $profile = $this->profileFor($tenantId);
        $blob = is_array($profile['config']['blob'] ?? null) ? $profile['config']['blob'] : [];
        $path = isset($blob['path']) && is_string($blob['path']) && trim($blob['path']) !== '' ? trim($blob['path']) : null;
        if ($path !== null) {
            return $this->resolvePath($path);
        }
        $config = $profile['config'];
        if (($config['driver'] ?? 'json') === 'sqlite' && isset($config['path']) && is_string($config['path']) && trim($config['path']) !== '') {
            $db = $this->sqlitePath($tenantId, $config);
            return dirname($db) . '/' . pathinfo($db, PATHINFO_FILENAME) . '_blobs';
        }
        return $this->tenantRoot($tenantId, $config);
    }

    /** Per-tenant cold archive directory, inside the tenant blob/storage area by default. */
    public function tenantColdArchiveDirectory(string $tenantId): ?string
    {
        $this->assertTenantId($tenantId);
        $profile = $this->profileFor($tenantId);
        $blob = is_array($profile['config']['blob'] ?? null) ? $profile['config']['blob'] : [];
        if (isset($blob['coldPath']) && is_string($blob['coldPath']) && trim($blob['coldPath']) !== '') {
            return $this->resolvePath(trim($blob['coldPath']));
        }
        return rtrim($this->tenantBlobDirectory($tenantId), '/') . '/cold_archive';
    }

    /** Logical app namespace directory inside a tenant volume (apps live inside tenants). */
    public function tenantAppDirectory(string $tenantId, string $appId): string
    {
        $this->assertTenantId($tenantId);
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $appId) !== 1) {
            throw new RuntimeException('Invalid app identifier.');
        }
        return rtrim($this->tenantDirectory($tenantId), '/') . '/apps/' . $appId;
    }

    public function readTenant(string $tenantId, string $file, array $default = []): array
    {
        return $this->storeFor($tenantId)->readTenant($tenantId, $file, $default);
    }

    public function mutateTenant(string $tenantId, string $file, callable $mutator, array $default = []): mixed
    {
        return $this->storeFor($tenantId)->mutateTenant($tenantId, $file, $mutator, $default);
    }

    public function tenantFileExists(string $tenantId, string $file): bool
    {
        return $this->storeFor($tenantId)->tenantFileExists($tenantId, $file);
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
        $profile = $this->profileFor($tenantId);
        $driver = $profile['driver'];
        $config = $profile['config'];
        unset($this->tenantStores[$tenantId]);
        $removed = false;
        if ($driver === 'sqlite') {
            $db = $this->sqlitePath($tenantId, $config);
            foreach ([$db, $db . '-wal', $db . '-shm'] as $file) {
                if (is_file($file) && @unlink($file)) {
                    $removed = true;
                }
            }
        } elseif ($driver === 'pgsql') {
            $store = $this->storeFor($tenantId);
            if ($store instanceof PostgresDocumentStore) {
                $removed = $store->deleteTenantDirectory($tenantId) || $removed;
            }
        }
        $root = $this->tenantRoot($tenantId, $config);
        $skipRoot = $driver === 'sqlite' && !$this->pathInsideTenants($root);
        if (is_dir($root) && !$skipRoot && $this->isSafeRemovalPath($root)) {
            $this->removeDirectory($root);
            $removed = true;
        }
        $blobRoot = $this->tenantBlobDirectory($tenantId);
        if (is_dir($blobRoot) && $blobRoot !== $root && $this->isSafeRemovalPath($blobRoot)) {
            $this->removeDirectory($blobRoot);
            $removed = true;
        }
        return $removed;
    }

    /** @return string[] */
    public function tenantArchiveFiles(string $tenantId, string $type): array
    {
        return $this->storeFor($tenantId)->tenantArchiveFiles($tenantId, $type);
    }

    /** @return array<string, mixed>|null */
    public function findCollectionRow(string $tenantId, string $file, string $id): ?array
    {
        $store = $this->storeFor($tenantId);
        return $store instanceof RecordStoreInterface ? $store->findCollectionRow($tenantId, $file, $id) : null;
    }

    /** @return array<string, mixed>|null */
    public function findArchivedRow(string $tenantId, string $type, string $id): ?array
    {
        $store = $this->storeFor($tenantId);
        return $store instanceof RecordStoreInterface ? $store->findArchivedRow($tenantId, $type, $id) : null;
    }

    /** @param array<string, mixed> $row */
    public function saveCollectionRow(string $tenantId, string $file, array $row): void
    {
        $store = $this->storeFor($tenantId);
        if (!$store instanceof RecordStoreInterface) {
            throw new RuntimeException('Tenant storage backend is not an indexed SQL backend.');
        }
        $store->saveCollectionRow($tenantId, $file, $row);
    }

    /**
     * @param string[] $statusOrder
     * @param string[] $priorityOrder
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function searchTickets(TicketFilterDTO $filter, int $offset, int $limit, array $statusOrder = [], array $priorityOrder = []): array
    {
        $store = $this->storeFor($filter->tenantId);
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
        $store = $this->storeFor($tenantId);
        if ($store instanceof RecordStoreInterface) {
            return $store->reportingRows($collectionFile, $tenantId, $criteria, $limit, $filter);
        }
        return [];
    }

    /** Used by storage configuration to verify a candidate profile before saving it. */
    public function probeProfile(string $tenantId, array $storage, bool $connect = true): array
    {
        $this->assertTenantId($tenantId);
        $profile = $this->resolveProfile($tenantId, $storage['driver'] ?? 'json', is_array($storage['config'] ?? null) ? $storage['config'] : [], []);
        if (!$connect) {
            return ['ok' => true, 'driver' => $profile['driver']];
        }
        if ($profile['driver'] === 'json') {
            $dir = $this->tenantRoot($tenantId, $profile['config']);
            if (!$this->readOnly && !is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
                throw new RuntimeException('Unable to create tenant JSON volume directory.');
            }
            return ['ok' => true, 'driver' => 'json'];
        }
        if ($profile['driver'] === 'sqlite') {
            $path = $this->sqlitePath($tenantId, $profile['config']);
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

    public function profileSummary(string $tenantId): array
    {
        $record = $this->tenantRecord($tenantId);
        $storage = is_array($record['storage'] ?? null) ? $record['storage'] : null;
        $summary = TenantStorageProfile::publicSummary($storage);
        $profile = $this->profileFor($tenantId);
        $blob = is_array($profile['config']['blob'] ?? null) ? $profile['config']['blob'] : [];
        $summary['blobConfigured'] = isset($blob['path']) || isset($blob['endpoint']) || isset($blob['bucket']);
        return $summary;
    }

    public function invalidate(string $tenantId): void
    {
        unset($this->tenantStores[$tenantId]);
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

    /** @return array{driver:string,region:string,state:string,blobRegion:string,config:array<string,mixed>} */
    private function profileFor(string $tenantId): array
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
        return $this->resolveProfile($tenantId, $driver, $config, $storage);
    }

    /** @return array{driver:string,region:string,state:string,blobRegion:string,config:array<string,mixed>} */
    private function resolveProfile(string $tenantId, string $driver, array $config, array $storage): array
    {
        if (!in_array($driver, TenantStorageProfile::DRIVERS, true)) {
            throw new RuntimeException('Unsupported tenant storage driver: ' . $driver);
        }
        $config['driver'] = $driver;
        $region = trim((string) ($storage['region'] ?? 'local')) ?: 'local';
        $blob = is_array($config['blob'] ?? null) ? $config['blob'] : [];
        return [
            'driver' => $driver,
            'region' => $region,
            'state' => (string) ($storage['state'] ?? 'active'),
            'blobRegion' => (string) ($storage['blobRegion'] ?? $blob['region'] ?? $region),
            'config' => $config,
        ];
    }

    private function storeFor(string $tenantId): StorageInterface
    {
        $this->assertTenantId($tenantId);
        if (isset($this->tenantStores[$tenantId])) {
            return $this->tenantStores[$tenantId];
        }
        $profile = $this->profileFor($tenantId);
        $driver = $profile['driver'];
        $config = $profile['config'];
        if ($driver === 'json') {
            $store = new TenantJsonVolumeStore($tenantId, $this->tenantRoot($tenantId, $config), $this->readOnly);
        } elseif ($driver === 'sqlite') {
            $store = new SqlDocumentStore($this->dataDir, $this->sqlitePath($tenantId, $config), $this->readOnly);
        } else {
            $connection = $this->postgresConnection($config, false);
            $store = new PostgresDocumentStore($this->tenantRoot($tenantId, $config), $connection);
        }
        return $this->tenantStores[$tenantId] = $store;
    }

    /** @param array<string, mixed> $config */
    private function tenantRoot(string $tenantId, array $config): string
    {
        $path = $config['path'] ?? null;
        if (is_string($path) && trim($path) !== '') {
            $resolved = $this->resolvePath(trim($path));
            if (($config['driver'] ?? 'json') === 'sqlite') {
                return dirname($resolved);
            }
            return rtrim($resolved, '/');
        }
        return rtrim($this->dataDir, '/') . '/tenants/' . $tenantId;
    }

    /** @param array<string, mixed> $config */
    private function sqlitePath(string $tenantId, array $config): string
    {
        $path = $config['path'] ?? null;
        if (is_string($path) && trim($path) !== '') {
            return $this->resolvePath(trim($path));
        }
        return $this->tenantRoot($tenantId, $config) . '/storage.sqlite';
    }

    private function resolvePath(string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('#^[A-Za-z]:[\\/]#', $path) === 1) {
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
                // Allow explicit custom tenant paths under the data dir, but never
                // the shared tenant parent or top-level control/legacy directories.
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
