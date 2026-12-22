<?php
declare(strict_types=1);
namespace TinyTickets\Data\Sql;

use PDO;
use RuntimeException;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\StorageCapabilitiesDTO;

/**
 * SQLite (PDO) storage backend. Each logical Tiny Tickets collection is stored
 * in a dedicated relational table with tenant/id keys, archived/status/
 * updated_at columns, explicit indexed columns for core/filter fields and a
 * JSON payload column for the full DTO shape. Global settings, tenant
 * documents, sequence counters and archive records use dedicated tables.
 * Mutations run in BEGIN IMMEDIATE transactions and replace a collection's
 * rows atomically so readers never observe partial updates.
 */
final class SqlDocumentStore implements StorageInterface
{
    private readonly SqlConnection $connection;
    private readonly PDO $pdo;
    /** @var array<string, array{table:string,columns:array<string,mixed>}>|null */
    private ?array $specs = null;
    /** @var array<string, \PDOStatement> */
    private array $statements = [];

    public function __construct(private readonly string $dataDir, string $databasePath, bool $readOnly = false)
    {
        $this->connection = new SqlConnection($databasePath, $readOnly);
        $this->pdo = $this->connection->pdo;
        $statements = [];
        foreach ($this->collectionSpecs() as $spec) {
            $statements = array_merge($statements, $this->ddlFor($spec['table'], $spec['columns']));
        }
        SqlSchema::ensure($this->pdo, $statements, $readOnly);
    }

    public function connection(): SqlConnection
    {
        return $this->connection;
    }

    public function directory(): string
    {
        return $this->dataDir;
    }

    public function capabilities(): StorageCapabilitiesDTO
    {
        return new StorageCapabilitiesDTO(
            driver: 'sqlite',
            tenantScopedTree: false,
            archivePartitions: true,
            transactions: true,
            multiWriter: true,
            fullTextHistorySearch: false,
            materializedReadModels: false,
            legacyLayoutDetected: false,
        );
    }

    public function legacyLayoutDetected(): bool
    {
        return false;
    }

    public function isReadOnly(): bool
    {
        return $this->connection->readOnly;
    }

    /** @return array<string, mixed> */
    public function read(string $file, array $default = []): array
    {
        $this->assertFile($file);
        return match (true) {
            $file === 'secrets.json' => $this->readSecrets($default),
            $file === 'tenants.json' => $this->readTenants($default),
            default => $this->readGlobalDocument($file, $default),
        };
    }

    public function mutate(string $file, callable $mutator, array $default = []): mixed
    {
        $this->assertWritable();
        $this->assertFile($file);
        return $this->connection->transaction(function () use ($file, $mutator, $default): mixed {
            $doc = $this->read($file, $default);
            $result = $mutator($doc);
            if ($file === 'secrets.json') {
                $this->syncSecrets($doc);
            } elseif ($file === 'tenants.json') {
                $this->syncTenants($doc);
            } else {
                $this->writeGlobalDocument($file, $doc);
            }
            return $result;
        });
    }

    public function appendLine(string $file, string $line, int $mode = 0660): void
    {
        $this->assertWritable();
        $this->assertFile($file);
        $path = $this->dataDir . '/' . $file;
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create data directory.');
        }
        $handle = @fopen($path, 'a+');
        if ($handle === false) {
            throw new RuntimeException('Unable to open log file: ' . $file);
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new RuntimeException('Unable to lock log file: ' . $file);
            }
            if (fwrite($handle, $line . "\n") === false) {
                throw new RuntimeException('Unable to write log file: ' . $file);
            }
            @chmod($path, $mode);
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function restrict(string $file, int $mode): void
    {
        if (!$this->isReadOnly() && $file === 'secrets.json') {
            @chmod($this->connection->path, $mode);
        }
    }

    public function tenantDirectory(string $tenantId): string
    {
        $this->assertTenantId($tenantId);
        return $this->dataDir . '/tenants/' . $tenantId;
    }

    /** @return array<string, mixed> */
    public function readTenant(string $tenantId, string $file, array $default = []): array
    {
        $this->assertTenantId($tenantId);
        $this->assertFile($file);
        if ($file === 'counters.json') {
            return $this->readCounters($tenantId, $default);
        }
        if (($archive = $this->matchArchive($file)) !== null) {
            return $this->readArchive($tenantId, $archive[0], $archive[1], $default);
        }
        $spec = $this->specs()[ $file ] ?? null;
        if ($spec !== null) {
            return $this->readCollection($tenantId, $spec, $default);
        }
        return $this->readTenantDocument($tenantId, $file, $default);
    }

    public function mutateTenant(string $tenantId, string $file, callable $mutator, array $default = []): mixed
    {
        $this->assertWritable();
        $this->assertTenantId($tenantId);
        $this->assertFile($file);
        return $this->connection->transaction(function () use ($tenantId, $file, $mutator, $default): mixed {
            $doc = $this->readTenant($tenantId, $file, $default);
            $result = $mutator($doc);
            if ($file === 'counters.json') {
                $this->syncCounters($tenantId, $doc);
            } elseif (($archive = $this->matchArchive($file)) !== null) {
                $this->syncArchive($tenantId, $archive[0], $archive[1], $doc);
            } elseif (($spec = $this->specs()[$file] ?? null) !== null) {
                $this->syncCollection($tenantId, $spec, $doc);
            } else {
                $stmt = $this->stmt('INSERT INTO tenant_documents (tenant_id, name, payload, updated_at) VALUES (?, ?, ?, ?) ON CONFLICT(tenant_id, name) DO UPDATE SET payload = excluded.payload, updated_at = excluded.updated_at');
                $stmt->execute([$tenantId, $file, $this->encode($doc), gmdate('Y-m-d\TH:i:s\Z')]);
            }
            return $result;
        });
    }

    public function tenantFileExists(string $tenantId, string $file): bool
    {
        $this->assertTenantId($tenantId);
        $this->assertFile($file);
        if ($file === 'counters.json') {
            $stmt = $this->stmt('SELECT 1 FROM sequence_counters WHERE tenant_id = ? LIMIT 1');
            $stmt->execute([$tenantId]);
            return $stmt->fetchColumn() !== false;
        }
        if (($archive = $this->matchArchive($file)) !== null) {
            $stmt = $this->stmt('SELECT 1 FROM archive_records WHERE tenant_id = ? AND year = ? AND type = ? LIMIT 1');
            $stmt->execute([$tenantId, $archive[0], $archive[1]]);
            return $stmt->fetchColumn() !== false;
        }
        $spec = $this->specs()[$file] ?? null;
        if ($spec !== null) {
            $stmt = $this->stmt('SELECT 1 FROM ' . $spec['table'] . ' WHERE tenant_id = ? LIMIT 1');
            $stmt->execute([$tenantId]);
            return $stmt->fetchColumn() !== false;
        }
        $stmt = $this->stmt('SELECT 1 FROM tenant_documents WHERE tenant_id = ? AND name = ? LIMIT 1');
        $stmt->execute([$tenantId, $file]);
        return $stmt->fetchColumn() !== false;
    }

    /** @return string[] */
    public function tenantArchiveFiles(string $tenantId, string $type): array
    {
        $this->assertTenantId($tenantId);
        if (preg_match('/^[a-z_]+$/', $type) !== 1) {
            return [];
        }
        $stmt = $this->stmt('SELECT DISTINCT year FROM archive_records WHERE tenant_id = ? AND type = ? ORDER BY year DESC');
        $stmt->execute([$tenantId, $type]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $year) {
            $out[] = 'archive/' . $year . '/' . $type . '.json';
        }
        return $out;
    }

    /** @return string[] */
    /**
     * Bounded reporting query over a dedicated tenant table. Date, filter and
     * limit predicates run in SQLite so reports avoid loading whole collections.
     *
     * @param array<string, mixed> $criteria
     * @return array<int, array<string, mixed>>
     */
    public function reportingRows(string $collectionFile, string $tenantId, array $criteria, int $limit, ?callable $filter = null): array
    {
        $spec = $this->specs()[$collectionFile] ?? null;
        if ($spec === null) {
            return [];
        }
        $table = $spec['table'];
        $where = ['tenant_id = ?', 'archived = 0'];
        $params = [$tenantId];
        if (($criteria['applyDate'] ?? true) === true) {
            $where[] = "json_extract(payload, '$.createdAt') >= ?";
            $params[] = (string) ($criteria['dateFrom'] ?? '');
            $where[] = "json_extract(payload, '$.createdAt') <= ?";
            $params[] = (string) ($criteria['dateTo'] ?? '');
        }
        foreach (['priority' => 'priority', 'category' => 'category', 'customerOrganisationId' => 'customerOrganisationId', 'contractId' => 'contractId'] as $key => $field) {
            if (isset($criteria[$key]) && $criteria[$key] !== null) {
                $where[] = "json_extract(payload, '$.{$field}') = ?";
                $params[] = (string) $criteria[$key];
            }
        }
        if (isset($criteria['groupId']) && $criteria['groupId'] !== null) {
            $field = preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', (string) ($criteria['groupField'] ?? 'groupId')) === 1 ? (string) ($criteria['groupField'] ?? 'groupId') : 'groupId';
            $where[] = "json_extract(payload, '$.{$field}') = ?";
            $params[] = (string) $criteria['groupId'];
        }
        if (isset($criteria['serviceId']) && $criteria['serviceId'] !== null) {
            $where[] = "EXISTS (SELECT 1 FROM json_each(payload, '$.assetIds') je WHERE je.value = ?)";
            $params[] = (string) $criteria['serviceId'];
        }
        $sql = 'SELECT payload FROM ' . $table . ' WHERE ' . implode(' AND ', $where)
            . " ORDER BY COALESCE(json_extract(payload, '$.createdAt'), updated_at) DESC, id";
        if ($filter === null) {
            $sql .= ' LIMIT ?';
        }
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $index => $value) {
            $stmt->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        if ($filter === null) {
            $stmt->bindValue(count($params) + 1, max(1, $limit + 1), PDO::PARAM_INT);
        }
        $stmt->execute();
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $payload) {
            $row = $this->decode((string) $payload, $collectionFile);
            if ($filter !== null && !$filter($row)) {
                continue;
            }
            $out[] = $row;
            if ($filter !== null && count($out) > $limit) {
                break;
            }
        }
        return $out;
    }

    public function tenantIds(): array
    {
        $rows = $this->pdo->query('SELECT id FROM tenants ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_map('strval', $rows));
    }

    public function deleteTenantDirectory(string $tenantId): bool
    {
        $this->assertWritable();
        $this->assertTenantId($tenantId);
        $changed = false;
        $this->connection->transaction(function () use ($tenantId, &$changed): void {
            foreach ($this->specs() as $spec) {
                $stmt = $this->stmt('DELETE FROM ' . $spec['table'] . ' WHERE tenant_id = ?');
                $stmt->execute([$tenantId]);
                $changed = $changed || $stmt->rowCount() > 0;
            }
            foreach ([
                'DELETE FROM tenant_documents WHERE tenant_id = ?',
                'DELETE FROM sequence_counters WHERE tenant_id = ?',
                'DELETE FROM archive_records WHERE tenant_id = ?',
                'DELETE FROM jobs WHERE tenant_id = ?',
            ] as $sql) {
                $stmt = $this->stmt($sql);
                $stmt->execute([$tenantId]);
                $changed = $changed || $stmt->rowCount() > 0;
            }
        });
        $dir = $this->tenantDirectory($tenantId);
        if (is_dir($dir)) {
            $this->deleteDirectory($dir);
            $changed = true;
        }
        return $changed;
    }

    /** @return array<string, mixed> */
    private function readSecrets(array $default): array
    {
        $stmt = $this->stmt('SELECT payload FROM app_settings WHERE name = ?');
        $stmt->execute(['app']);
        $raw = $stmt->fetchColumn();
        if ($raw === false) {
            return $default;
        }
        $app = $this->decode((string) $raw, 'app_settings');
        $users = [];
        foreach ($this->pdo->query('SELECT payload FROM users ORDER BY seq, id')->fetchAll() as $row) {
            $users[] = $this->decode((string) $row['payload'], 'users');
        }
        return ['version' => (int) ($default['version'] ?? 1), 'app' => $app, 'users' => $users];
    }

    /** @param array<string, mixed> $doc */
    private function syncSecrets(array $doc): void
    {
        $app = is_array($doc['app'] ?? null) ? $doc['app'] : [];
        $stmt = $this->stmt('INSERT INTO app_settings (name, payload) VALUES (?, ?) ON CONFLICT(name) DO UPDATE SET payload = excluded.payload');
        $stmt->execute(['app', $this->encode($app)]);
        $this->pdo->exec('DELETE FROM users');
        $users = is_array($doc['users'] ?? null) ? $doc['users'] : [];
        $insert = $this->stmt('INSERT INTO users (id, tenant_id, email, name, active, updated_at, seq, payload) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach (array_values($users) as $seq => $user) {
            if (!is_array($user)) {
                continue;
            }
            $insert->execute([
                (string) ($user['id'] ?? ''),
                isset($user['tenantId']) && $user['tenantId'] !== '' ? (string) $user['tenantId'] : null,
                strtolower((string) ($user['email'] ?? '')),
                (string) ($user['name'] ?? ''),
                (int) (bool) ($user['active'] ?? true),
                isset($user['updatedAt']) ? (string) $user['updatedAt'] : null,
                $seq,
                $this->encode($user),
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function readTenants(array $default): array
    {
        $items = [];
        foreach ($this->pdo->query('SELECT payload FROM tenants ORDER BY seq, id')->fetchAll() as $row) {
            $items[] = $this->decode((string) $row['payload'], 'tenants');
        }
        if ($items === [] && !$this->hasTableRows('tenants')) {
            return $default;
        }
        $doc = $default;
        $doc['version'] = (int) ($default['version'] ?? 1);
        $doc['items'] = $items;
        return $doc;
    }

    /** @param array<string, mixed> $doc */
    private function syncTenants(array $doc): void
    {
        $this->pdo->exec('DELETE FROM tenants');
        $insert = $this->stmt('INSERT INTO tenants (id, slug, name, seq, updated_at, payload) VALUES (?, ?, ?, ?, ?, ?)');
        foreach (array_values(is_array($doc['items'] ?? null) ? $doc['items'] : []) as $seq => $item) {
            if (!is_array($item)) {
                continue;
            }
            $insert->execute([
                (string) ($item['id'] ?? ''),
                strtolower(trim((string) ($item['slug'] ?? ''))),
                (string) ($item['name'] ?? ''),
                $seq,
                isset($item['updatedAt']) ? (string) $item['updatedAt'] : null,
                $this->encode($item),
            ]);
        }
    }

    /** @return array<string, mixed> */
    private function readGlobalDocument(string $file, array $default): array
    {
        $stmt = $this->stmt('SELECT payload FROM global_documents WHERE scope = ? AND name = ?');
        $stmt->execute(['global', $file]);
        $raw = $stmt->fetchColumn();
        return $raw === false ? $default : $this->decode((string) $raw, $file);
    }

    private function writeGlobalDocument(string $file, array $doc): void
    {
        $stmt = $this->stmt('INSERT INTO global_documents (scope, name, payload) VALUES (?, ?, ?) ON CONFLICT(scope, name) DO UPDATE SET payload = excluded.payload');
        $stmt->execute(['global', $file, $this->encode($doc)]);
    }

    /** @param array{table:string,columns:array<string,mixed>} $spec @return array<string, mixed> */
    private function readCollection(string $tenantId, array $spec, array $default): array
    {
        $stmt = $this->stmt('SELECT payload FROM ' . $spec['table'] . ' WHERE tenant_id = ? ORDER BY seq, id');
        $stmt->execute([$tenantId]);
        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $items[] = $this->decode((string) $row['payload'], $spec['table']);
        }
        $doc = $default;
        $doc['version'] = (int) ($default['version'] ?? 1);
        $doc['items'] = $items;
        return $doc;
    }

    /** @param array{table:string,columns:array<string,mixed>} $spec @param array<string, mixed> $doc */
    private function syncCollection(string $tenantId, array $spec, array $doc): void
    {
        $table = $spec['table'];
        $columns = array_merge(['tenant_id', 'id', 'seq', 'archived', 'status', 'updated_at'], array_keys($spec['columns']));
        $stmt = $this->stmt('DELETE FROM ' . $table . ' WHERE tenant_id = ?');
        $stmt->execute([$tenantId]);
        $insertColumns = array_merge($columns, ['payload']);
        $placeholders = implode(', ', array_fill(0, count($insertColumns), '?'));
        $quotedColumns = implode(', ', array_map(static fn (string $c): string => '"' . str_replace('"', '""', $c) . '"', $insertColumns));
        $insert = $this->stmt('INSERT INTO ' . $table . ' (' . $quotedColumns . ') VALUES (' . $placeholders . ')');
        foreach (array_values(is_array($doc['items'] ?? null) ? $doc['items'] : []) as $seq => $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (string) ($item['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $values = [
                $tenantId,
                $id,
                $seq,
                (int) (bool) ($item['archived'] ?? false),
                isset($item['status']) ? (string) $item['status'] : null,
                isset($item['updatedAt']) ? (string) $item['updatedAt'] : (isset($item['updated_at']) ? (string) $item['updated_at'] : null),
            ];
            foreach ($spec['columns'] as $path) {
                $values[] = $this->columnValue($item, $path);
            }
            $values[] = $this->encode($item);
            $insert->execute($values);
        }
    }

    /** @return array<string, mixed> */
    private function readTenantDocument(string $tenantId, string $file, array $default): array
    {
        $stmt = $this->stmt('SELECT payload FROM tenant_documents WHERE tenant_id = ? AND name = ?');
        $stmt->execute([$tenantId, $file]);
        $raw = $stmt->fetchColumn();
        return $raw === false ? $default : $this->decode((string) $raw, $file);
    }

    /** @return array<string, mixed> */
    private function readCounters(string $tenantId, array $default): array
    {
        $doc = $default;
        $doc['version'] = (int) ($default['version'] ?? 1);
        $rows = $this->stmt('SELECT kind, value FROM sequence_counters WHERE tenant_id = ?');
        $rows->execute([$tenantId]);
        $found = false;
        foreach ($rows->fetchAll() as $row) {
            $found = true;
            $doc[(string) $row['kind']] = array_merge(is_array($doc[(string) $row['kind']] ?? null) ? $doc[(string) $row['kind']] : [], [$tenantId => (int) $row['value']]);
        }
        if (!$found) {
            return $default;
        }
        return $doc;
    }

    /** @param array<string, mixed> $doc */
    private function syncCounters(string $tenantId, array $doc): void
    {
        $delete = $this->stmt('DELETE FROM sequence_counters WHERE tenant_id = ?');
        $delete->execute([$tenantId]);
        $insert = $this->stmt('INSERT INTO sequence_counters (kind, tenant_id, value) VALUES (?, ?, ?)');
        foreach ($doc as $bucket => $values) {
            if ($bucket === 'version' || !is_array($values)) {
                continue;
            }
            foreach ($values as $counterTenant => $value) {
                if ($counterTenant === $tenantId) {
                    $insert->execute([(string) $bucket, $tenantId, (int) $value]);
                }
            }
        }
    }

    /** @return array{0:string,1:string}|null */
    private function matchArchive(string $file): ?array
    {
        if (preg_match('#^archive/(\d{4})/([a-z_]+)\.json$#', $file, $m) === 1) {
            return [$m[1], $m[2]];
        }
        return null;
    }

    /** @return array<string, mixed> */
    private function readArchive(string $tenantId, string $year, string $type, array $default): array
    {
        $stmt = $this->stmt('SELECT payload FROM archive_records WHERE tenant_id = ? AND year = ? AND type = ? ORDER BY seq, id');
        $stmt->execute([$tenantId, $year, $type]);
        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $items[] = $this->decode((string) $row['payload'], 'archive');
        }
        if ($items === []) {
            return $default;
        }
        $doc = $default;
        $doc['version'] = (int) ($default['version'] ?? 1);
        $doc['year'] = (int) $year;
        $doc['type'] = $type;
        $doc['items'] = $items;
        return $doc;
    }

    /** @param array<string, mixed> $doc */
    private function syncArchive(string $tenantId, string $year, string $type, array $doc): void
    {
        $delete = $this->stmt('DELETE FROM archive_records WHERE tenant_id = ? AND year = ? AND type = ?');
        $delete->execute([$tenantId, $year, $type]);
        $insert = $this->stmt('INSERT INTO archive_records (tenant_id, year, type, id, seq, payload) VALUES (?, ?, ?, ?, ?, ?)');
        foreach (array_values(is_array($doc['items'] ?? null) ? $doc['items'] : []) as $seq => $item) {
            if (!is_array($item) || !isset($item['id'])) {
                continue;
            }
            $insert->execute([$tenantId, $year, $type, (string) $item['id'], $seq, $this->encode($item)]);
        }
    }

    /** @param array<string, mixed> $row */
    private function columnValue(array $row, mixed $path): mixed
    {
        $value = $row;
        foreach ((is_array($path) ? $path : [$path]) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        if (is_array($value) || is_object($value)) {
            return $this->encode($value);
        }
        return $value;
    }

    /** @return array<string, array{table:string,columns:array<string,mixed>}> */
    private function collectionSpecs(): array
    {
        if ($this->specs !== null) {
            return $this->specs;
        }
        $this->specs = [
            'groups.json' => ['table' => 'groups', 'columns' => ['code' => 'code', 'name' => 'name', 'active' => 'active']],
            'access_grants.json' => ['table' => 'access_grants', 'columns' => ['app_id' => 'appId', 'object_type' => 'objectType', 'object_id' => 'objectId', 'principal_type' => 'principalType', 'principal_id' => 'principalId', 'role' => 'role']],
            'assets.json' => ['table' => 'assets', 'columns' => ['ci_number' => 'ciNumber', 'type' => 'type', 'name' => 'name', 'lifecycle_status' => 'lifecycleStatus', 'owner_id' => 'ownerId', 'support_group_id' => 'supportGroupId']],
            'tickets.json' => ['table' => 'tickets', 'columns' => ['number' => 'number', 'title' => 'title', 'priority' => 'priority', 'category' => 'category', 'group_id' => 'groupId', 'assignee_id' => 'assigneeId', 'reported_by_id' => 'reportedById', 'requester_email' => ['requester', 'email']]],
            'changes.json' => ['table' => 'changes', 'columns' => ['reference' => 'reference', 'title' => 'title', 'type' => 'type', 'risk' => 'risk', 'impact' => 'impact', 'category' => 'category', 'created_by_id' => 'createdById']],
            'problems.json' => ['table' => 'problems', 'columns' => ['reference' => 'reference', 'title' => 'title', 'priority' => 'priority', 'category' => 'category', 'owner_id' => 'ownerId', 'support_group_id' => 'supportGroupId', 'created_by_id' => 'createdById']],
            'service_requests.json' => ['table' => 'service_requests', 'columns' => ['reference' => 'reference', 'title' => 'title', 'priority' => 'priority', 'catalog_item' => 'catalogItem', 'requested_by_id' => 'requestedById', 'support_group_id' => 'supportGroupId', 'assignee_id' => 'assigneeId']],
            'service_catalog_items.json' => ['table' => 'service_catalog_items', 'columns' => ['code' => 'code', 'name' => 'name', 'category' => 'category', 'visibility' => 'visibility', 'active' => 'active']],
            'knowledge.json' => ['table' => 'knowledge_articles', 'columns' => ['reference' => 'reference', 'title' => 'title', 'category' => 'category']],
            'attachments.json' => ['table' => 'attachments', 'columns' => ['entity_type' => 'entityType', 'entity_id' => 'entityId', 'filename' => 'filename', 'sha256' => 'sha256', 'size_bytes' => 'sizeBytes']],
            'routing_rules.json' => ['table' => 'routing_rules', 'columns' => ['name' => 'name', 'order' => 'order', 'active' => 'active']],
            'outbox.json' => ['table' => 'outbox_messages', 'columns' => ['queue_id' => 'queueId', 'ticket_number' => 'ticketNumber', 'created_at' => 'createdAt', 'lease_expires_at' => 'leaseExpiresAt']],
            'mail_queues.json' => ['table' => 'mail_queues', 'columns' => ['email' => 'email', 'is_default' => 'isDefault', 'outbound_enabled' => 'outboundEnabled', 'inbound_enabled' => 'inboundEnabled']],
            'tenant_directories.json' => ['table' => 'tenant_directories', 'columns' => ['enabled' => 'enabled']],
            'tenant_categories.json' => ['table' => 'categories', 'columns' => ['object_type' => 'objectType', 'key' => 'key', 'name' => 'name', 'active' => 'active']],
            'tenant_value_lists.json' => ['table' => 'data_list_entries', 'columns' => ['list_key' => 'listKey', 'key' => 'key', 'label' => 'label', 'active' => 'active']],
            'sla_levels.json' => ['table' => 'sla_levels', 'columns' => ['criticality' => 'criticality', 'environment' => 'environment']],
            'change_templates.json' => ['table' => 'change_templates', 'columns' => ['name' => 'name', 'active' => 'active', 'version' => 'version']],
            'change_calendar_windows.json' => ['table' => 'change_calendar_windows', 'columns' => ['name' => 'name', 'type' => 'type', 'start_at' => 'start', 'end_at' => 'end', 'active' => 'active']],
            'releases.json' => ['table' => 'releases', 'columns' => ['reference' => 'reference', 'name' => 'name', 'version' => 'version', 'owner_id' => 'ownerId', 'support_group_id' => 'supportGroupId']],
            'sla_calendars.json' => ['table' => 'sla_calendars', 'columns' => ['name' => 'name', 'timezone' => 'timezone', 'is_default' => 'isDefault', 'active' => 'active']],
            'sla_policies.json' => ['table' => 'sla_policies', 'columns' => ['near_breach_percent' => 'nearBreachPercent']],
            'sla_alerts.json' => ['table' => 'sla_alerts', 'columns' => ['entity_type' => 'entityType', 'entity_id' => 'entityId', 'reference' => 'reference', 'clock' => 'clock', 'threshold' => 'threshold', 'triggered_at' => 'triggeredAt']],
            'feedback.json' => ['table' => 'feedback', 'columns' => ['ticket_id' => 'ticketId', 'score' => 'score', 'created_at' => 'createdAt']],
            'pirs.json' => ['table' => 'pirs', 'columns' => ['ticket_id' => 'ticketId', 'title' => 'title']],
            'improvement_actions.json' => ['table' => 'improvement_actions', 'columns' => ['priority' => 'priority', 'owner_id' => 'ownerId', 'source_type' => 'sourceType', 'source_id' => 'sourceId', 'due_date' => 'dueDate']],
            'customer_organisations.json' => ['table' => 'customer_organisations', 'columns' => ['code' => 'code', 'name' => 'name', 'active' => 'active']],
            'customer_contacts.json' => ['table' => 'customer_contacts', 'columns' => ['name' => 'name', 'email' => 'email', 'organisation_id' => 'organisationId']],
            'customer_sites.json' => ['table' => 'customer_sites', 'columns' => ['code' => 'code', 'name' => 'name', 'organisation_id' => 'organisationId']],
            'customer_contracts.json' => ['table' => 'contracts', 'columns' => ['reference' => 'reference', 'name' => 'name', 'organisation_id' => 'organisationId']],
            'vulnerabilities.json' => ['table' => 'vulnerabilities', 'columns' => ['cve_id' => 'cveId', 'severity' => 'severity']],
            'views.json' => ['table' => 'views', 'columns' => ['name' => 'name', 'entity' => 'entity']],
            'projects.json' => ['table' => 'projects', 'columns' => ['key' => 'key', 'name' => 'name', 'type' => 'type']],
            'work_items.json' => ['table' => 'work_items', 'columns' => ['reference' => 'reference', 'project_id' => 'projectId', 'type' => 'type', 'priority' => 'priority', 'assignee_id' => 'assigneeId']],
            'sprints.json' => ['table' => 'sprints', 'columns' => ['project_id' => 'projectId', 'name' => 'name']],
            'standups.json' => ['table' => 'standups', 'columns' => ['project_id' => 'projectId', 'user_id' => 'userId', 'date' => 'date']],
            'standup_sessions.json' => ['table' => 'standup_sessions', 'columns' => ['project_id' => 'projectId', 'date' => 'date']],
            'ceremony_sessions.json' => ['table' => 'ceremony_sessions', 'columns' => ['project_id' => 'projectId', 'ceremony_id' => 'ceremonyId']],
            'drawer_drawers.json' => ['table' => 'drawer_drawers', 'columns' => ['key' => 'key', 'name' => 'name', 'visibility' => 'visibility']],
            'drawer_nodes.json' => ['table' => 'drawer_nodes', 'columns' => ['drawer_id' => 'drawerId', 'parent_id' => 'parentId', 'type' => 'type', 'title' => 'title', 'restricted' => 'restricted']],
            'drawer_revisions.json' => ['table' => 'drawer_revisions', 'columns' => ['drawer_id' => 'drawerId', 'node_id' => 'nodeId', 'revision_number' => 'revisionNumber', 'hash' => 'hash', 'created_at' => 'createdAt']],
            'drawer_files.json' => ['table' => 'drawer_files', 'columns' => ['drawer_id' => 'drawerId', 'node_id' => 'nodeId', 'filename' => 'filename', 'mime' => 'mime', 'sha256' => 'sha256', 'size_bytes' => 'sizeBytes']],
            'mail_agents.json' => ['table' => 'mail_agents', 'columns' => ['email' => 'email', 'status' => 'status', 'last_seen_at' => 'lastSeenAt']],
            'tasks.json' => ['table' => 'tasks', 'columns' => ['parent_type' => 'parentType', 'parent_id' => 'parentId', 'title' => 'title', 'assignee_id' => 'assigneeId', 'group_id' => 'groupId', 'due_at' => 'dueAt', 'completed_at' => 'completedAt', 'completed_by_id' => 'completedById']],
            'approvals.json' => ['table' => 'approvals', 'columns' => ['parent_type' => 'parentType', 'parent_id' => 'parentId', 'title' => 'title', 'chain_name' => 'chainName', 'mode' => 'mode', 'requested_by_id' => 'requestedById', 'due_at' => 'dueAt']],
            'major_incident_updates.json' => ['table' => 'major_incident_updates', 'columns' => ['ticket_id' => 'ticketId', 'visibility' => 'visibility', 'channel' => 'channel', 'author_id' => 'authorId', 'next_update_due_at' => 'nextUpdateDueAt', 'created_at' => 'createdAt']],
        ];
        return $this->specs;
    }

    /** @return array<string, array{table:string,columns:array<string,mixed>}> */
    private function specs(): array
    {
        return $this->collectionSpecs();
    }

    /** @param array<string, mixed> $columns @return array<int, string> */
    private function ddlFor(string $table, array $columns): array
    {
        $defs = [
            'tenant_id TEXT NOT NULL',
            'id TEXT NOT NULL',
            'seq INTEGER NOT NULL DEFAULT 0',
            'archived INTEGER NOT NULL DEFAULT 0',
            'status TEXT',
            'updated_at TEXT',
        ];
        foreach (array_keys($columns) as $column) {
            if (in_array($column, ['tenant_id', 'id', 'seq', 'archived', 'status', 'updated_at'], true)) {
                continue;
            }
            $defs[] = '"' . str_replace('"', '""', $column) . '" TEXT';
        }
        $defs[] = 'payload TEXT NOT NULL';
        $defs[] = 'PRIMARY KEY (tenant_id, id)';
        $out = ['CREATE TABLE IF NOT EXISTS ' . $table . ' (' . implode(', ', $defs) . ')'];
        $out[] = 'CREATE INDEX IF NOT EXISTS idx_' . $table . '_tenant_status ON ' . $table . '(tenant_id, status)';
        $out[] = 'CREATE INDEX IF NOT EXISTS idx_' . $table . '_tenant_updated ON ' . $table . '(tenant_id, updated_at)';
        foreach (array_keys($columns) as $column) {
            if (in_array($column, ['tenant_id', 'id', 'seq', 'archived', 'status', 'updated_at'], true)) {
                continue;
            }
            $safe = preg_replace('/[^a-zA-Z0-9_]/', '_', $column);
            $out[] = 'CREATE INDEX IF NOT EXISTS idx_' . $table . '_' . $safe . ' ON ' . $table . '(tenant_id, "' . str_replace('"', '""', $column) . '")';
        }
        return $out;
    }

    private function hasTableRows(string $table): bool
    {
        return (bool) $this->pdo->query('SELECT 1 FROM ' . $table . ' LIMIT 1')->fetchColumn();
    }

    private function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function decode(string $raw, string $context): array
    {
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException('Stored SQLite JSON is invalid (' . $context . '): ' . $e->getMessage());
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Stored SQLite JSON is not an object (' . $context . ').');
        }
        return $decoded;
    }

    private function stmt(string $sql): \PDOStatement
    {
        return $this->statements[$sql] ??= $this->pdo->prepare($sql);
    }

    private function assertWritable(): void
    {
        if ($this->isReadOnly()) {
            throw new RuntimeException('The data store is read-only.');
        }
    }

    private function assertTenantId(string $tenantId): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $tenantId) !== 1) {
            throw new RuntimeException('Invalid tenant identifier.');
        }
    }

    private function assertFile(string $file): void
    {
        if (preg_match('#^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#', $file) !== 1) {
            throw new RuntimeException('Invalid data file name.');
        }
        foreach (explode('/', $file) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException('Invalid data file name.');
            }
        }
    }

    private function deleteDirectory(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->deleteDirectory($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
