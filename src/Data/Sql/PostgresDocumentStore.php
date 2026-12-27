<?php

declare(strict_types=1);

namespace TinyTickets\Data\Sql;

use PDO;
use RuntimeException;
use TinyTickets\Contracts\RecordStoreInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\StorageCapabilitiesDTO;
use TinyTickets\Dto\TicketFilterDTO;

/**
 * PostgreSQL PDO storage backend. Uses the shared relational collection model
 * with monthly declarative partitions for high-volume records, yearly LIST
 * partitions for archive records, indexed exact lookups and tsvector/GIN term
 * search. Blob files (attachments/Doc Drawer) stay on disk like the SQLite
 * backend; only metadata lives in PostgreSQL.
 */
final class PostgresDocumentStore implements StorageInterface, RecordStoreInterface
{
    use SqlStoreHelpers;

    private readonly PDO $pdo;
    /** @var array<string, \PDOStatement> */
    private array $statements = [];

    public function __construct(private readonly string $dataDir, private readonly PostgresConnection $connection)
    {
        $this->pdo = $connection->pdo;
        PostgresSchema::ensure($this->pdo, $connection->readOnly, $connection->autoMigrate());
    }

    public function connection(): PostgresConnection
    {
        return $this->connection;
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function isReadOnly(): bool
    {
        return $this->connection->readOnly;
    }

    public function capabilities(): StorageCapabilitiesDTO
    {
        return new StorageCapabilitiesDTO(
            driver: 'pgsql',
            tenantScopedTree: false,
            archivePartitions: true,
            transactions: true,
            multiWriter: true,
            fullTextHistorySearch: true,
            materializedReadModels: false,
            legacyLayoutDetected: false,
        );
    }

    public function restrict(string $file, int $mode): void
    {
        // Credentials are supplied via environment/config, never stored as DB files.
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
            $this->lockDocumentRow(null, $file);
            $this->acquireDocumentLock('global:' . $file);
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
        $spec = $this->specs()[$file] ?? null;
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
            $this->lockDocumentRow($tenantId, $file);
            $this->acquireDocumentLock('tenant:' . $tenantId . ':' . $file);
            $doc = $this->readTenant($tenantId, $file, $default);
            $result = $mutator($doc);
            if ($file === 'counters.json') {
                $this->syncCounters($tenantId, $doc);
            } elseif (($archive = $this->matchArchive($file)) !== null) {
                $this->syncArchive($tenantId, $archive[0], $archive[1], $doc);
            } elseif (($spec = $this->specs()[$file] ?? null) !== null) {
                $this->syncCollection($tenantId, $spec, $doc);
            } else {
                $stmt = $this->stmt('INSERT INTO tenant_documents (tenant_id, name, payload, updated_at) VALUES (?, ?, ?::jsonb, NOW()) ON CONFLICT (tenant_id, name) DO UPDATE SET payload = EXCLUDED.payload, updated_at = EXCLUDED.updated_at');
                $stmt->execute([$tenantId, $file, $this->encode($doc)]);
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

    public function tenantIds(): array
    {
        $rows = $this->pdo->query('SELECT id FROM tenants ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        return array_values(array_map('strval', $rows));
    }

    /** @return array<string, mixed>|null */
    public function findCollectionRow(string $tenantId, string $file, string $id): ?array
    {
        $this->assertTenantId($tenantId);
        $this->assertFile($file);
        $spec = $this->specs()[$file] ?? null;
        if ($spec === null || $id === '') {
            return null;
        }
        $stmt = $this->stmt('SELECT payload FROM ' . $spec['table'] . ' WHERE tenant_id = ? AND id = ? LIMIT 1');
        $stmt->execute([$tenantId, $id]);
        $raw = $stmt->fetchColumn();
        return $raw === false ? null : $this->decode((string) $raw, $file);
    }

    /** @return array<string, mixed>|null */
    public function findArchivedRow(string $tenantId, string $type, string $id): ?array
    {
        $this->assertTenantId($tenantId);
        if (preg_match('/^[a-z_]+$/', $type) !== 1 || $id === '') {
            return null;
        }
        $stmt = $this->stmt('SELECT payload FROM archive_records WHERE tenant_id = ? AND type = ? AND id = ? ORDER BY year DESC LIMIT 1');
        $stmt->execute([$tenantId, $type, $id]);
        $raw = $stmt->fetchColumn();
        return $raw === false ? null : $this->decode((string) $raw, 'archive');
    }

    /** @param array<string, mixed> $row */
    public function saveCollectionRow(string $tenantId, string $file, array $row): void
    {
        $this->assertWritable();
        $this->assertTenantId($tenantId);
        $this->assertFile($file);
        $spec = $this->specs()[$file] ?? null;
        $id = (string) ($row['id'] ?? '');
        if ($spec === null || $id === '') {
            throw new RuntimeException('Invalid collection row save.');
        }
        $this->connection->transaction(function () use ($tenantId, $spec, $id, $row): void {
            $this->acquireDocumentLock('tenant:' . $tenantId . ':collection:' . $spec['table']);
            $delete = $this->pdo->prepare('DELETE FROM ' . $spec['table'] . ' WHERE tenant_id = ? AND id = ?');
            $delete->execute([$tenantId, $id]);
            $seqStmt = $this->pdo->prepare('SELECT COALESCE(MAX(seq), -1) + 1 FROM ' . $spec['table'] . ' WHERE tenant_id = ?');
            $seqStmt->execute([$tenantId]);
            $seq = (int) $seqStmt->fetchColumn();
            $this->insertCollectionRow($spec, $tenantId, $row, $seq);
        });
    }

    /**
     * @param string[] $statusOrder
     * @param string[] $priorityOrder
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function searchTickets(TicketFilterDTO $filter, int $offset, int $limit, array $statusOrder = [], array $priorityOrder = []): array
    {
        return SqlTicketSearch::search($this->pdo, 'pgsql', $filter, $offset, $limit, $statusOrder, $priorityOrder, true);
    }

    /**
     * Bounded reporting window push-down with partition pruning for date ranges
     * on high-volume tables.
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
        $where = ['tenant_id = ?', 'archived = FALSE'];
        $params = [$tenantId];
        $hasCreatedColumn = isset($spec['columns']['created_at']);
        if (($criteria['applyDate'] ?? true) === true) {
            if ($hasCreatedColumn) {
                $where[] = 'created_at >= ?::timestamptz';
                $params[] = (string) ($criteria['dateFrom'] ?? '');
                $where[] = 'created_at <= ?::timestamptz';
                $params[] = (string) ($criteria['dateTo'] ?? '');
            } else {
                $where[] = "(payload ->> 'createdAt') >= ?";
                $params[] = (string) ($criteria['dateFrom'] ?? '');
                $where[] = "(payload ->> 'createdAt') <= ?";
                $params[] = (string) ($criteria['dateTo'] ?? '');
            }
        }
        foreach (['priority', 'category', 'customerOrganisationId', 'contractId'] as $field) {
            if (isset($criteria[$field]) && $criteria[$field] !== null) {
                $expr = $this->filterExpression($spec, $field);
                $where[] = $expr . ' = ?';
                $params[] = (string) $criteria[$field];
            }
        }
        if (isset($criteria['groupId']) && $criteria['groupId'] !== null) {
            $field = preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', (string) ($criteria['groupField'] ?? 'groupId')) === 1 ? (string) ($criteria['groupField'] ?? 'groupId') : 'groupId';
            $where[] = $this->filterExpression($spec, $field) . ' = ?';
            $params[] = (string) $criteria['groupId'];
        }
        if (isset($criteria['serviceId']) && $criteria['serviceId'] !== null) {
            $where[] = "EXISTS (SELECT 1 FROM jsonb_array_elements_text(COALESCE(payload -> 'assetIds', '[]'::jsonb)) je(value) WHERE je.value = ?)";
            $params[] = (string) $criteria['serviceId'];
        }
        $orderExpr = $hasCreatedColumn ? 'COALESCE(created_at, updated_at)' : "COALESCE(payload ->> 'createdAt', '')";
        $sql = 'SELECT payload FROM ' . $table . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY ' . $orderExpr . ' DESC, id ASC';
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

    public function deleteTenantDirectory(string $tenantId): bool
    {
        $this->assertWritable();
        $this->assertTenantId($tenantId);
        $changed = false;
        $this->connection->transaction(function () use ($tenantId, &$changed): void {
            foreach ($this->specs() as $spec) {
                $stmt = $this->pdo->prepare('DELETE FROM ' . $spec['table'] . ' WHERE tenant_id = ?');
                $stmt->execute([$tenantId]);
                $changed = $changed || $stmt->rowCount() > 0;
            }
            foreach ([
                'DELETE FROM tenant_documents WHERE tenant_id = ?',
                'DELETE FROM sequence_counters WHERE tenant_id = ?',
                'DELETE FROM archive_records WHERE tenant_id = ?',
                'DELETE FROM jobs WHERE tenant_id = ?',
            ] as $sql) {
                $stmt = $this->pdo->prepare($sql);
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

    public function isEmpty(): bool
    {
        $tables = ['app_settings', 'users', 'tenants', 'global_documents', 'tenant_documents', 'sequence_counters', 'archive_records', 'jobs'];
        foreach ($this->specs() as $spec) {
            $tables[] = $spec['table'];
        }
        foreach (array_values(array_unique($tables)) as $table) {
            try {
                $stmt = $this->pdo->query('SELECT 1 FROM ' . $table . ' LIMIT 1');
                if ($stmt !== false && $stmt->fetchColumn() !== false) {
                    return false;
                }
            } catch (\Throwable) {
                continue;
            }
        }
        return true;
    }

    public function clearAll(): void
    {
        $this->assertWritable();
        $tables = ['app_settings', 'users', 'tenants', 'global_documents', 'tenant_documents', 'sequence_counters', 'archive_records', 'jobs'];
        foreach ($this->specs() as $spec) {
            $tables[] = $spec['table'];
        }
        $this->connection->transaction(function () use ($tables): void {
            $unique = array_values(array_unique($tables));
            $this->pdo->exec('TRUNCATE TABLE ' . implode(', ', $unique) . ' CASCADE');
        });
    }

    /** @return array<string, mixed> */
    private function readSecrets(array $default): array
    {
        $stmt = $this->stmt('SELECT payload FROM app_settings WHERE name = ?');
        $stmt->execute(['app']);
        $raw = $stmt->fetchColumn();
        $app = $raw === false ? (is_array($default['app'] ?? null) ? $default['app'] : []) : $this->decode((string) $raw, 'app_settings');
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
        $stmt = $this->stmt('INSERT INTO app_settings (name, payload) VALUES (?, ?::jsonb) ON CONFLICT (name) DO UPDATE SET payload = EXCLUDED.payload');
        $stmt->execute(['app', $this->encode($app)]);
        $this->pdo->exec('DELETE FROM users');
        $users = is_array($doc['users'] ?? null) ? $doc['users'] : [];
        $insert = $this->stmt('INSERT INTO users (id, tenant_id, email, name, active, updated_at, seq, payload) VALUES (?, ?, ?, ?, ?::boolean, ?::timestamptz, ?, ?::jsonb)');
        foreach (array_values($users) as $seq => $user) {
            if (!is_array($user)) {
                continue;
            }
            $insert->execute([
                (string) ($user['id'] ?? ''),
                isset($user['tenantId']) && $user['tenantId'] !== '' ? (string) $user['tenantId'] : null,
                strtolower((string) ($user['email'] ?? '')),
                (string) ($user['name'] ?? ''),
                (bool) ($user['active'] ?? true) ? 'true' : 'false',
                isset($user['updatedAt']) && $user['updatedAt'] !== '' ? (string) $user['updatedAt'] : null,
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
        $hasRows = (bool) $this->pdo->query('SELECT 1 FROM tenants LIMIT 1')->fetchColumn();
        if ($items === [] && !$hasRows) {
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
        $insert = $this->stmt('INSERT INTO tenants (id, slug, name, seq, updated_at, payload) VALUES (?, ?, ?, ?, ?::timestamptz, ?::jsonb)');
        foreach (array_values(is_array($doc['items'] ?? null) ? $doc['items'] : []) as $seq => $item) {
            if (!is_array($item)) {
                continue;
            }
            $insert->execute([
                (string) ($item['id'] ?? ''),
                strtolower(trim((string) ($item['slug'] ?? ''))),
                (string) ($item['name'] ?? ''),
                $seq,
                isset($item['updatedAt']) && $item['updatedAt'] !== '' ? (string) $item['updatedAt'] : null,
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
        $stmt = $this->stmt('INSERT INTO global_documents (scope, name, payload) VALUES (?, ?, ?::jsonb) ON CONFLICT (scope, name) DO UPDATE SET payload = EXCLUDED.payload');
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
        $delete = $this->pdo->prepare('DELETE FROM ' . $spec['table'] . ' WHERE tenant_id = ?');
        $delete->execute([$tenantId]);
        foreach (array_values(is_array($doc['items'] ?? null) ? $doc['items'] : []) as $seq => $item) {
            if (!is_array($item)) {
                continue;
            }
            $this->insertCollectionRow($spec, $tenantId, $item, $seq);
        }
    }

    /** @param array{table:string,columns:array<string,mixed>} $spec @param array<string, mixed> $item */
    private function insertCollectionRow(array $spec, string $tenantId, array $item, int $seq): void
    {
        $id = (string) ($item['id'] ?? '');
        if ($id === '') {
            return;
        }
        $table = $spec['table'];
        $partitioned = in_array($table, SqlCollectionCatalog::highVolumeTables(), true);
        $createdAt = $this->partitionTimestamp($item);
        if ($partitioned) {
            PostgresSchema::ensureTimePartition($this->pdo, $table, $createdAt);
        }
        $columns = array_merge(['tenant_id', 'id', 'seq', 'archived', 'status', 'updated_at'], array_keys($spec['columns']));
        if ($partitioned) {
            $columns[] = 'search_vector';
        }
        $columns[] = 'payload';
        $placeholders = [];
        $values = [
            $tenantId,
            $id,
            $seq,
            (bool) ($item['archived'] ?? false) ? 'true' : 'false',
            isset($item['status']) ? (string) $item['status'] : null,
            isset($item['updatedAt']) ? (string) $item['updatedAt'] : (isset($item['updated_at']) ? (string) $item['updated_at'] : null),
        ];
        foreach ($spec['columns'] as $column => $path) {
            $value = $this->columnValue($item, $path);
            if ($partitioned && $column === 'created_at' && ($value === null || $value === '')) {
                $value = $createdAt;
            }
            $values[] = $value;
        }
        if ($partitioned) {
            $values[] = $this->searchText($item);
        }
        $values[] = $this->encode($item);
        foreach ($columns as $column) {
            if ($column === 'search_vector') {
                $placeholders[] = "to_tsvector('simple'::regconfig, ?::text)";
                continue;
            }
            if ($column === 'payload') {
                $placeholders[] = '?::jsonb';
                continue;
            }
            $type = $this->columnSqlType($table, $column, $partitioned);
            $placeholders[] = '?::' . strtolower($type);
        }
        $quotedColumns = implode(', ', array_map(static fn (string $c): string => '"' . str_replace('"', '""', $c) . '"', $columns));
        $stmt = $this->pdo->prepare('INSERT INTO ' . $table . ' (' . $quotedColumns . ') VALUES (' . implode(', ', $placeholders) . ')');
        $stmt->execute($values);
    }

    /** @param array{table:string,columns:array<string,mixed>} $spec */
    private function columnSqlType(string $table, string $column, bool $partitioned): string
    {
        if (in_array($column, ['tenant_id', 'id', 'status'], true)) {
            return 'text';
        }
        if ($column === 'seq') {
            return 'bigint';
        }
        if ($column === 'archived') {
            return 'boolean';
        }
        if ($column === 'updated_at') {
            return 'timestamptz';
        }
        $type = PostgresSchema::columnType($column, $partitioned);
        return strtolower(explode(' ', $type)[0]);
    }

    /** @param array<string, mixed> $item */
    private function partitionTimestamp(array $item): string
    {
        $value = $item['createdAt'] ?? $item['updatedAt'] ?? null;
        if (is_string($value) && preg_match('/^\d{4}-\d{2}/', $value) === 1) {
            return $value;
        }
        return '1970-01-01T00:00:00.000Z';
    }

    /** @param array<string, mixed> $item */
    private function searchText(array $item): string
    {
        $parts = [];
        foreach (['id', 'number', 'reference', 'title', 'name', 'description', 'category', 'resolutionNotes', 'status', 'priority'] as $key) {
            $value = $item[$key] ?? null;
            if (is_string($value) || is_int($value) || is_float($value)) {
                $parts[] = (string) $value;
            }
        }
        if (is_array($item['requester'] ?? null)) {
            foreach (['name', 'email'] as $key) {
                if (isset($item['requester'][$key]) && is_string($item['requester'][$key])) {
                    $parts[] = $item['requester'][$key];
                }
            }
        }
        return mb_substr(implode(' ', $parts), 0, 20000);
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
        if ($path === ['requester', 'email'] && is_string($value)) {
            return strtolower(trim($value));
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value) || is_object($value)) {
            return $this->encode($value);
        }
        if ($value !== null && !is_string($value) && !is_int($value) && !is_float($value)) {
            return (string) $value;
        }
        return $value;
    }

    /** @param array{table:string,columns:array<string,mixed>} $spec */
    private function filterExpression(array $spec, string $jsonKey): string
    {
        foreach ($spec['columns'] as $column => $path) {
            if ($path === $jsonKey || (is_array($path) && ($path[0] ?? null) === $jsonKey && count($path) === 1)) {
                return '"' . str_replace('"', '""', $column) . '"';
            }
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9_]*$/', $jsonKey) !== 1) {
            return "(payload ->> 'id')";
        }
        return "(payload ->> '" . $jsonKey . "')";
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
        return $found ? $doc : $default;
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
        PostgresSchema::ensureArchiveYearPartition($this->pdo, $year);
        $delete = $this->stmt('DELETE FROM archive_records WHERE tenant_id = ? AND year = ? AND type = ?');
        $delete->execute([$tenantId, $year, $type]);
        $insert = $this->stmt("INSERT INTO archive_records (tenant_id, year, type, id, seq, reference, search_vector, payload) VALUES (?, ?, ?, ?, ?, ?, to_tsvector('simple'::regconfig, ?::text), ?::jsonb)");
        foreach (array_values(is_array($doc['items'] ?? null) ? $doc['items'] : []) as $seq => $item) {
            if (!is_array($item) || !isset($item['id'])) {
                continue;
            }
            $reference = strtolower(trim((string) ($item['number'] ?? $item['reference'] ?? '')));
            $insert->execute([
                $tenantId,
                $year,
                $type,
                (string) $item['id'],
                $seq,
                $reference !== '' ? $reference : null,
                $this->searchText($item),
                $this->encode($item),
            ]);
        }
    }

    /**
     * Lock an existing document row (SELECT ... FOR UPDATE) where applicable;
     * advisory locks below also cover missing rows and whole collections.
     */
    private function lockDocumentRow(?string $tenantId, string $file): void
    {
        if ($tenantId === null) {
            if ($file === 'secrets.json') {
                $stmt = $this->pdo->prepare('SELECT 1 FROM app_settings WHERE name = ? FOR UPDATE');
                $stmt->execute(['app']);
                return;
            }
            if ($file === 'tenants.json') {
                $stmt = $this->pdo->prepare('SELECT id FROM tenants ORDER BY id FOR UPDATE');
                $stmt->execute();
                return;
            }
            if (isset($this->specs()[$file]) || $file === 'counters.json' || $this->matchArchive($file) !== null) {
                return;
            }
            $stmt = $this->pdo->prepare('SELECT 1 FROM global_documents WHERE scope = ? AND name = ? FOR UPDATE');
            $stmt->execute(['global', $file]);
            return;
        }
        if (isset($this->specs()[$file]) || $file === 'counters.json' || $this->matchArchive($file) !== null) {
            return;
        }
        $stmt = $this->pdo->prepare('SELECT 1 FROM tenant_documents WHERE tenant_id = ? AND name = ? FOR UPDATE');
        $stmt->execute([$tenantId, $file]);
    }

    private function acquireDocumentLock(string $key): void
    {
        $stmt = $this->pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
        $stmt->execute(['tt_doc:' . $key]);
    }

    private function stmt(string $sql): \PDOStatement
    {
        return $this->statements[$sql] ??= $this->pdo->prepare($sql);
    }
}
