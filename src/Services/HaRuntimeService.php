<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Data\Sql\PostgresConnection;
use TinyTickets\Data\Sql\PostgresSchema;
use TinyTickets\Data\Tenant\TenantStorageRouter;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Support\Dates;

/**
 * Active-active multi-node readiness and topology contract (#90).
 *
 * HA mode runs stateless web/API nodes against one shared PostgreSQL control
 * plane, shared PostgreSQL tenant volumes, shared session/rate-limit/job state,
 * a shared blob root (or object-storage gateway mount) and one shared app
 * secret. Node-local JSON/SQLite volumes and native file sessions are
 * explicitly rejected by readiness/validation; single-node deployments remain
 * unchanged when HA is disabled.
 */
final class HaRuntimeService
{
    /** @var array<string, mixed> */
    private array $config;
    /** @var callable|null */
    private readonly mixed $controlProbe;

    public function __construct(
        array $config,
        private readonly TenantStorageRouter $store,
        private readonly TenantRepositoryInterface $tenants,
        private readonly ?UserRepositoryInterface $users = null,
        private readonly ?PostgresConnection $controlConnection = null,
        ?callable $controlProbe = null,
    ) {
        $ha = is_array($config['ha'] ?? null) ? $config['ha'] : [];
        $dataDir = (string) ($config['data_dir'] ?? $this->store->directory());
        $nodeId = trim((string) ($ha['node_id'] ?? ''));
        if ($nodeId === '') {
            $host = (string) (gethostname() ?: php_uname('n') ?: 'node');
            $nodeId = 'node_' . substr(hash('sha256', $host . '|' . $dataDir), 0, 12);
        }
        $nodeId = preg_replace('/[^A-Za-z0-9_.:@-]/', '-', $nodeId) ?: 'node';
        $role = strtolower(trim((string) ($ha['role'] ?? 'web')));
        if (!in_array($role, ['web', 'worker', 'all'], true)) {
            $role = 'web';
        }
        $controlPlane = strtolower(trim((string) ($ha['control_plane'] ?? 'local')));
        if (!in_array($controlPlane, ['local', 'postgres'], true)) {
            $controlPlane = 'local';
        }
        $sessionStore = strtolower(trim((string) ($ha['session_store'] ?? 'native')));
        if (in_array($sessionStore, ['database', 'postgres', 'db'], true)) {
            $sessionStore = 'shared';
        }
        if (!in_array($sessionStore, ['native', 'shared'], true)) {
            $sessionStore = 'native';
        }
        $blobStore = strtolower(trim((string) ($ha['blob_store'] ?? 'local')));
        if (in_array($blobStore, ['shared_volume', 'volume', 'object', 's3', 'object_storage'], true)) {
            $blobStore = 'shared';
        }
        if (!in_array($blobStore, ['local', 'shared'], true)) {
            $blobStore = 'local';
        }
        $sharedRootRaw = trim((string) ($ha['shared_blob_root'] ?? $config['shared_blob_root'] ?? ''));
        $sharedRoot = '';
        if ($sharedRootRaw !== '') {
            $sharedRoot = str_starts_with($sharedRootRaw, '/') || preg_match('#^[A-Za-z]:[\\\\/]#', $sharedRootRaw) === 1
                ? rtrim($sharedRootRaw, '/')
                : rtrim($dataDir, '/') . '/' . ltrim($sharedRootRaw, '/');
        }
        $this->config = [
            'enabled' => (bool) ($ha['enabled'] ?? false),
            'nodeId' => $nodeId,
            'role' => $role,
            'draining' => (bool) ($ha['draining'] ?? false),
            'controlPlane' => $controlPlane,
            'sessionStore' => $sessionStore,
            'blobStore' => $blobStore,
            'sharedBlobRoot' => $sharedRoot,
            'autoMigrate' => (bool) ($ha['auto_migrate'] ?? $ha['autoMigrate'] ?? false),
            'readReplicaConfigured' => trim((string) ($ha['read_replica_dsn'] ?? '')) !== '',
            'postgresConfigured' => is_array($ha['postgres'] ?? null) && (
                trim((string) ($ha['postgres']['dsn'] ?? '')) !== ''
                || trim((string) ($ha['postgres']['dbname'] ?? '')) !== ''
            ),
            'transaction' => [
                'isolationLevel' => (string) ($ha['postgres']['isolation_level'] ?? 'serializable'),
                'retryAttempts' => max(1, min(10, (int) ($ha['postgres']['retry_attempts'] ?? 4))),
                'retryBackoffMs' => max(0, min(5000, (int) ($ha['postgres']['retry_backoff_ms'] ?? 100))),
            ],
        ];
        $this->controlProbe = $controlProbe;
    }

    public function enabled(): bool
    {
        return $this->config['enabled'];
    }

    public function nodeId(): string
    {
        return $this->config['nodeId'];
    }

    public function role(): string
    {
        return $this->config['role'];
    }

    public function draining(): bool
    {
        return $this->config['draining'];
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        return $this->config;
    }

    public function sharedBlobRoot(): ?string
    {
        return $this->config['sharedBlobRoot'] !== '' ? $this->config['sharedBlobRoot'] : null;
    }

    public function controlConnection(): ?PostgresConnection
    {
        return $this->controlConnection;
    }

    /** @return array<string, mixed> */
    public function liveness(): array
    {
        return [
            'ok' => true,
            'status' => 'ok',
            'enabled' => $this->enabled(),
            'mode' => $this->enabled() ? 'ha' : 'single-node',
            'nodeId' => $this->nodeId(),
            'role' => $this->role(),
            'draining' => $this->draining(),
            'time' => Dates::now(),
        ];
    }

    /** @return array<string, mixed> */
    public function readiness(): array
    {
        if (!$this->enabled()) {
            return [
                'ok' => true,
                'ready' => true,
                'status' => 'ready',
                'mode' => 'single-node',
                'enabled' => false,
                'nodeId' => $this->nodeId(),
                'role' => $this->role(),
                'draining' => $this->draining(),
                'checks' => [[
                    'name' => 'single_node',
                    'ok' => true,
                    'message' => 'HA mode is disabled; node-local JSON/SQLite/native sessions remain supported.',
                ]],
                'checkedAt' => Dates::now(),
            ];
        }
        $checks = [];
        $checks[] = $this->checkControlPlane();
        $checks[] = [
            'name' => 'session_store',
            'ok' => $this->config['sessionStore'] === 'shared',
            'message' => $this->config['sessionStore'] === 'shared'
                ? 'Sessions use the shared control store.'
                : 'HA mode requires a shared session store (session_store=shared); native PHP file sessions are node-local.',
        ];
        $checks[] = $this->checkBlobStore();
        $checks[] = $this->checkAppSecret();
        $checks[] = $this->checkTenantStorage();
        $checks[] = [
            'name' => 'node_not_draining',
            'ok' => !$this->draining(),
            'message' => $this->draining() ? 'Node is draining and should receive no new traffic.' : 'Node is accepting traffic.',
        ];
        $ready = true;
        foreach ($checks as $check) {
            if (empty($check['ok'])) {
                $ready = false;
                break;
            }
        }
        return [
            'ok' => $ready,
            'ready' => $ready,
            'status' => $ready ? 'ready' : 'not_ready',
            'mode' => 'ha',
            'enabled' => true,
            'nodeId' => $this->nodeId(),
            'role' => $this->role(),
            'draining' => $this->draining(),
            'checks' => $checks,
            'checkedAt' => Dates::now(),
        ];
    }

    public function isReady(): bool
    {
        return (bool) ($this->readiness()['ready'] ?? false);
    }

    public function assertReady(): void
    {
        if (!$this->enabled()) {
            return;
        }
        $readiness = $this->readiness();
        if (!empty($readiness['ready'])) {
            return;
        }
        $failed = array_values(array_filter($readiness['checks'], static fn (array $check): bool => empty($check['ok'])));
        throw new HttpException(503, 'ha_not_ready', 'This node is not ready to serve traffic in HA mode.', [
            'nodeId' => $this->nodeId(),
            'checks' => array_map(static fn (array $check): array => [
                'name' => (string) ($check['name'] ?? ''),
                'message' => (string) ($check['message'] ?? ''),
                'details' => is_array($check['details'] ?? null) ? $check['details'] : [],
            ], $failed),
        ]);
    }

    /** @return array<string, mixed> */
    public function healthSummary(): array
    {
        $readiness = $this->readiness();
        return [
            'enabled' => $this->enabled(),
            'mode' => $this->enabled() ? 'ha' : 'single-node',
            'nodeId' => $this->nodeId(),
            'role' => $this->role(),
            'draining' => $this->draining(),
            'ready' => (bool) ($readiness['ready'] ?? false),
            'status' => (string) ($readiness['status'] ?? 'not_ready'),
        ];
    }

    /** @return array<string, mixed> */
    public function status(): array
    {
        $postgres = $this->controlConnection !== null ? $this->controlConnection->options : [];
        unset($postgres['applicationName']);
        return [
            'enabled' => $this->enabled(),
            'nodeId' => $this->nodeId(),
            'role' => $this->role(),
            'draining' => $this->draining(),
            'mode' => $this->enabled() ? 'ha' : 'single-node',
            'topology' => [
                'webTier' => 'active-active stateless nodes behind load balancer',
                'database' => $this->enabled() ? 'shared PostgreSQL primary + standby (writes primary only)' : 'single-node per-tenant volumes',
                'readReplicaConfigured' => $this->config['readReplicaConfigured'],
                'controlPlane' => $this->config['controlPlane'],
                'sessionStore' => $this->config['sessionStore'],
                'blobStore' => $this->config['blobStore'],
                'sharedBlobRoot' => $this->config['sharedBlobRoot'] !== '' ? $this->config['sharedBlobRoot'] : null,
                'postgresConfigured' => $this->config['postgresConfigured'] || $this->controlConnection !== null,
                'transaction' => $this->config['transaction'],
            ],
            'readiness' => $this->readiness(),
            'liveness' => $this->liveness(),
        ];
    }

    /** @return array<string, mixed> */
    private function checkControlPlane(): array
    {
        if ($this->config['controlPlane'] !== 'postgres') {
            return [
                'name' => 'control_plane',
                'ok' => false,
                'message' => 'HA mode requires a shared PostgreSQL control plane (control_plane=postgres); the local JSON control plane is single-node only.',
            ];
        }
        if ($this->controlProbe !== null) {
            try {
                $result = ($this->controlProbe)();
                $ok = is_array($result) ? (bool) ($result['ok'] ?? false) : (bool) $result;
                return [
                    'name' => 'control_plane',
                    'ok' => $ok,
                    'message' => $ok ? 'Shared control-plane store is available.' : 'Shared control-plane probe failed.',
                    'details' => is_array($result) && isset($result['error']) ? ['error' => (string) $result['error']] : [],
                ];
            } catch (\Throwable $e) {
                return [
                    'name' => 'control_plane',
                    'ok' => false,
                    'message' => 'Shared control-plane probe failed: ' . PostgresConnection::sanitizeMessage($e->getMessage()),
                ];
            }
        }
        if ($this->controlConnection === null) {
            return [
                'name' => 'control_plane',
                'ok' => false,
                'message' => 'Shared PostgreSQL control-plane connection is not configured or unavailable.',
            ];
        }
        try {
            $this->controlConnection->pdo->query('SELECT 1');
            PostgresSchema::assertReady($this->controlConnection->pdo);
            return [
                'name' => 'control_plane',
                'ok' => true,
                'message' => 'Shared PostgreSQL control plane is reachable and schema current (version ' . PostgresSchema::VERSION . ').',
            ];
        } catch (\Throwable $e) {
            return [
                'name' => 'control_plane',
                'ok' => false,
                'message' => 'Shared PostgreSQL control plane check failed: ' . PostgresConnection::sanitizeMessage($e->getMessage()),
                'details' => ['schemaVersion' => PostgresSchema::VERSION],
            ];
        }
    }

    /** @return array<string, mixed> */
    private function checkBlobStore(): array
    {
        if ($this->config['blobStore'] !== 'shared') {
            return [
                'name' => 'blob_store',
                'ok' => false,
                'message' => 'HA mode requires shared blob storage (blob_store=shared) mounted at shared_blob_root; local node blob directories are not shared.',
            ];
        }
        $root = (string) $this->config['sharedBlobRoot'];
        if ($root === '') {
            return [
                'name' => 'blob_store',
                'ok' => false,
                'message' => 'HA mode requires shared_blob_root to point at the shared volume/object-storage gateway mount.',
            ];
        }
        if (!is_dir($root) && !$this->store->isReadOnly()) {
            @mkdir($root, 0770, true);
        }
        if (!is_dir($root) || !is_writable($root)) {
            return [
                'name' => 'blob_store',
                'ok' => false,
                'message' => 'Shared blob root is missing or not writable on this node.',
                'details' => ['sharedBlobRoot' => $root],
            ];
        }
        return [
            'name' => 'blob_store',
            'ok' => true,
            'message' => 'Shared blob volume/object-gateway root is available.',
        ];
    }

    /** @return array<string, mixed> */
    private function checkAppSecret(): array
    {
        if ($this->users === null) {
            return ['name' => 'app_secret', 'ok' => true, 'message' => 'Application secret check skipped.'];
        }
        try {
            $secret = $this->users->appSecret();
            return [
                'name' => 'app_secret',
                'ok' => $secret !== '',
                'message' => $secret !== ''
                    ? 'Shared application secret is available from the control plane.'
                    : 'Application secret is not initialised.',
            ];
        } catch (\Throwable $e) {
            return [
                'name' => 'app_secret',
                'ok' => false,
                'message' => 'Shared application secret is unavailable: ' . $e->getMessage(),
            ];
        }
    }

    /** @return array<string, mixed> */
    private function checkTenantStorage(): array
    {
        $bad = [];
        try {
            foreach ($this->tenants->all() as $tenant) {
                if (!$tenant instanceof TenantDTO) {
                    continue;
                }
                $storage = is_array($tenant->storage) ? $tenant->storage : [];
                $driver = strtolower((string) ($storage['driver'] ?? 'json'));
                if ($driver !== 'pgsql') {
                    $bad[] = ['tenantId' => $tenant->id, 'slug' => $tenant->slug, 'scope' => 'default', 'driver' => $driver];
                }
                foreach (is_array($storage['appBindings'] ?? null) ? $storage['appBindings'] : [] as $appId => $binding) {
                    if (!is_array($binding) || empty($binding['recordOverride'])) {
                        continue;
                    }
                    $bindingDriver = strtolower((string) ($binding['driver'] ?? $driver));
                    if ($bindingDriver !== 'pgsql') {
                        $bad[] = ['tenantId' => $tenant->id, 'slug' => $tenant->slug, 'scope' => 'app:' . (string) $appId, 'driver' => $bindingDriver];
                    }
                }
            }
        } catch (\Throwable $e) {
            return ['name' => 'tenant_storage', 'ok' => false, 'message' => 'Tenant storage profiles could not be inspected: ' . $e->getMessage()];
        }
        if ($bad !== []) {
            return [
                'name' => 'tenant_storage',
                'ok' => false,
                'message' => 'HA mode requires PostgreSQL tenant volumes; JSON/SQLite volumes are single-node only.',
                'details' => ['tenants' => $bad],
            ];
        }
        return [
            'name' => 'tenant_storage',
            'ok' => true,
            'message' => 'All tenant record volumes and record-override app bindings use PostgreSQL.',
        ];
    }
}
