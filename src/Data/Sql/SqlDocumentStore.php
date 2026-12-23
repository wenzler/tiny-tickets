<?php
declare(strict_types=1);
namespace TinyTickets\Data\Sql;

use PDO;
use RuntimeException;
use TinyTickets\Contracts\RecordStoreInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\TicketFilterDTO;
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
final class SqlDocumentStore implements StorageInterface, RecordStoreInterface
{
    use SqlStoreHelpers;

    private readonly SqlConnection $connection;
    private readonly PDO $pdo;
    /** @var array<string, array{table:string,columns:array<string,mixed>}>|null */
    private ?array $specs = null;
    /** @var array<string, \PDOStatement> */
    private array $statements = [];
    private bool $ftsAvailable = true;

    public function __construct(private readonly string $dataDir, string $databasePath, bool $readOnly = false)
    {
        $this->connection = new SqlConnection($databasePath, $readOnly);
        $this->pdo = $this->connection->pdo;
        $statements = [];
        foreach ($this->collectionSpecs() as $spec) {
            $statements = array_merge($statements, $this->ddlFor($spec['table'], $spec['columns']));
        }
        if (!$readOnly) {
            $this->ensureColumns();
        }
        SqlSchema::ensure($this->pdo, $statements, $readOnly);
        if (!$readOnly) {
            $this->ensureSearchSchema();
        } else {
            $this->detectSearchSchema();
        }
    }

    public function connection(): SqlConnection
    {
        return $this->connection;
    }

    public function capabilities(): StorageCapabilitiesDTO
    {
        return new StorageCapabilitiesDTO(
            driver: 'sqlite',
            tenantScopedTree: false,
            archivePartitions: true,
            transactions: true,
            multiWriter: true,
            fullTextHistorySearch: $this->ftsAvailable,
            materializedReadModels: false,
            legacyLayoutDetected: false,
        );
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

    public function restrict(string $file, int $mode): void
    {
        if (!$this->isReadOnly() && $file === 'secrets.json') {
            @chmod($this->connection->path, $mode);
        }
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
        $this->connection->transaction(function () use ($tenantId, $file, $spec, $id, $row): void {
            $delete = $this->pdo->prepare('DELETE FROM ' . $spec['table'] . ' WHERE tenant_id = ? AND id = ?');
            $delete->execute([$tenantId, $id]);
            $seqStmt = $this->pdo->prepare('SELECT COALESCE(MAX(seq), -1) + 1 FROM ' . $spec['table'] . ' WHERE tenant_id = ?');
            $seqStmt->execute([$tenantId]);
            $seq = (int) $seqStmt->fetchColumn();
            $this->insertCollectionRow($this->pdo, $spec, $tenantId, $row, $seq);
            if ($file === 'tickets.json') {
                $this->syncTicketSearchRow($tenantId, $id);
            }
        });
    }

    /**
     * @param string[] $statusOrder
     * @param string[] $priorityOrder
     * @return array{items: array<int, array<string, mixed>>, total: int}
     */
    public function searchTickets(TicketFilterDTO $filter, int $offset, int $limit, array $statusOrder = [], array $priorityOrder = []): array
    {
        return SqlTicketSearch::search($this->pdo, 'sqlite', $filter, $offset, $limit, $statusOrder, $priorityOrder, $this->ftsAvailable);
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
            if ($this->ftsAvailable) {
                foreach (['DELETE FROM tickets_fts WHERE tenant_id = ?', 'DELETE FROM archive_fts WHERE tenant_id = ?'] as $sql) {
                    try {
                        $stmt = $this->pdo->prepare($sql);
                        $stmt->execute([$tenantId]);
                    } catch (\Throwable) {
                    }
                }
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
        $delete = $this->pdo->prepare('DELETE FROM ' . $spec['table'] . ' WHERE tenant_id = ?');
        $delete->execute([$tenantId]);
        foreach (array_values(is_array($doc['items'] ?? null) ? $doc['items'] : []) as $seq => $item) {
            if (!is_array($item)) {
                continue;
            }
            $this->insertCollectionRow($this->pdo, $spec, $tenantId, $item, $seq);
        }
        if ($spec['table'] === 'tickets') {
            $this->rebuildTicketSearch($tenantId);
        }
    }

    /** @param array{table:string,columns:array<string,mixed>} $spec @param array<string, mixed> $item */
    private function insertCollectionRow(PDO $pdo, array $spec, string $tenantId, array $item, int $seq): void
    {
        $id = (string) ($item['id'] ?? '');
        if ($id === '') {
            return;
        }
        $columns = array_merge(['tenant_id', 'id', 'seq', 'archived', 'status', 'updated_at'], array_keys($spec['columns']));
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
        $insertColumns = array_merge($columns, ['payload']);
        $placeholders = implode(', ', array_fill(0, count($insertColumns), '?'));
        $quotedColumns = implode(', ', array_map(static fn (string $c): string => '"' . str_replace('"', '""', $c) . '"', $insertColumns));
        $stmt = $pdo->prepare('INSERT INTO ' . $spec['table'] . ' (' . $quotedColumns . ') VALUES (' . $placeholders . ')');
        $stmt->execute($values);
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
        $insert = $this->stmt('INSERT INTO archive_records (tenant_id, year, type, id, seq, reference, payload) VALUES (?, ?, ?, ?, ?, ?, ?)');
        foreach (array_values(is_array($doc['items'] ?? null) ? $doc['items'] : []) as $seq => $item) {
            if (!is_array($item) || !isset($item['id'])) {
                continue;
            }
            $reference = strtolower(trim((string) ($item['number'] ?? $item['reference'] ?? '')));
            $insert->execute([$tenantId, $year, $type, (string) $item['id'], $seq, $reference !== '' ? $reference : null, $this->encode($item)]);
        }
        $this->rebuildArchiveSearch($tenantId, $year, $type);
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
            return $value ? 1 : 0;
        }
        if (is_array($value) || is_object($value)) {
            return $this->encode($value);
        }
        return $value;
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

    private function ensureColumns(): void
    {
        foreach ($this->specs() as $spec) {
            $table = $spec['table'];
            $existing = [];
            foreach ($this->pdo->query('PRAGMA table_info("' . str_replace('"', '""', $table) . '")')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $existing[(string) $row['name']] = true;
            }
            if ($existing === []) {
                continue;
            }
            foreach (['created_at', 'resolved_at', 'closed_at', 'fulfilled_at', 'actual_end_at', 'description', 'requester_name', 'resolution_notes', 'major_incident', 'requester_email'] as $column) {
                if (isset($spec['columns'][$column]) && !isset($existing[$column])) {
                    $this->pdo->exec('ALTER TABLE "' . str_replace('"', '""', $table) . '" ADD COLUMN "' . $column . '" TEXT');
                }
            }
        }
    }

    private function ensureSearchSchema(): void
    {
        foreach ([
            'CREATE INDEX IF NOT EXISTS idx_tickets_tenant_group_status_created ON tickets(tenant_id, group_id, status, created_at)',
            'CREATE INDEX IF NOT EXISTS idx_tickets_tenant_assignee_status ON tickets(tenant_id, assignee_id, status)',
            'CREATE INDEX IF NOT EXISTS idx_tickets_tenant_status_created ON tickets(tenant_id, status, created_at)',
            'CREATE INDEX IF NOT EXISTS idx_tickets_tenant_number ON tickets(tenant_id, number)',
            'CREATE INDEX IF NOT EXISTS idx_archive_id_lookup ON archive_records(tenant_id, type, id)',
            'CREATE INDEX IF NOT EXISTS idx_archive_reference ON archive_records(tenant_id, type, reference)',
        ] as $sql) {
            $this->pdo->exec($sql);
        }
        $hasTicketsFts = $this->sqliteTableExists('tickets_fts');
        $hasArchiveFts = $this->sqliteTableExists('archive_fts');
        try {
            $this->pdo->exec("CREATE VIRTUAL TABLE IF NOT EXISTS tickets_fts USING fts5(tenant_id UNINDEXED, ticket_id UNINDEXED, number, title, description, requester_name, requester_email, category, resolution_notes, tokenize='unicode61')");
            $this->pdo->exec("CREATE VIRTUAL TABLE IF NOT EXISTS archive_fts USING fts5(tenant_id UNINDEXED, year UNINDEXED, type UNINDEXED, record_id UNINDEXED, number, title, description, requester_name, requester_email, category, resolution_notes, tokenize='unicode61')");
            $this->ftsAvailable = true;
        } catch (\Throwable $e) {
            $this->ftsAvailable = false;
            return;
        }
        if (!$hasTicketsFts) {
            try {
                $this->pdo->exec("INSERT INTO tickets_fts (tenant_id, ticket_id, number, title, description, requester_name, requester_email, category, resolution_notes) SELECT tenant_id, id, COALESCE(number,''), COALESCE(title,''), COALESCE(description,''), COALESCE(requester_name,''), COALESCE(requester_email,''), COALESCE(category,''), COALESCE(resolution_notes,'') FROM tickets WHERE archived = 0");
            } catch (\Throwable) {
                $this->ftsAvailable = false;
            }
        }
        if (!$hasArchiveFts) {
            try {
                $this->pdo->exec("INSERT INTO archive_fts (tenant_id, year, type, record_id, number, title, description, requester_name, requester_email, category, resolution_notes) SELECT tenant_id, year, type, id, COALESCE(json_extract(payload, '$.number'), ''), COALESCE(json_extract(payload, '$.title'), ''), COALESCE(json_extract(payload, '$.description'), ''), COALESCE(json_extract(payload, '$.requester.name'), ''), COALESCE(json_extract(payload, '$.requester.email'), ''), COALESCE(json_extract(payload, '$.category'), ''), COALESCE(json_extract(payload, '$.resolutionNotes'), '') FROM archive_records");
            } catch (\Throwable) {
                $this->ftsAvailable = false;
            }
        }
    }

    private function sqliteTableExists(string $table): bool
    {
        $stmt = $this->pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ? LIMIT 1");
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    }

    private function detectSearchSchema(): void
    {
        try {
            $this->ftsAvailable = $this->sqliteTableExists('tickets_fts') && $this->sqliteTableExists('archive_fts');
        } catch (\Throwable $e) {
            $this->ftsAvailable = false;
        }
    }

    private function rebuildTicketSearch(string $tenantId): void
    {
        if (!$this->ftsAvailable) {
            return;
        }
        try {
            $delete = $this->pdo->prepare('DELETE FROM tickets_fts WHERE tenant_id = ?');
            $delete->execute([$tenantId]);
            $insert = $this->pdo->prepare("INSERT INTO tickets_fts (tenant_id, ticket_id, number, title, description, requester_name, requester_email, category, resolution_notes) SELECT tenant_id, id, COALESCE(number,''), COALESCE(title,''), COALESCE(description,''), COALESCE(requester_name,''), COALESCE(requester_email,''), COALESCE(category,''), COALESCE(resolution_notes,'') FROM tickets WHERE tenant_id = ? AND archived = 0");
            $insert->execute([$tenantId]);
        } catch (\Throwable $e) {
            $this->ftsAvailable = false;
        }
    }

    private function syncTicketSearchRow(string $tenantId, string $id): void
    {
        if (!$this->ftsAvailable) {
            return;
        }
        try {
            $delete = $this->pdo->prepare('DELETE FROM tickets_fts WHERE tenant_id = ? AND ticket_id = ?');
            $delete->execute([$tenantId, $id]);
            $insert = $this->pdo->prepare("INSERT INTO tickets_fts (tenant_id, ticket_id, number, title, description, requester_name, requester_email, category, resolution_notes) SELECT tenant_id, id, COALESCE(number,''), COALESCE(title,''), COALESCE(description,''), COALESCE(requester_name,''), COALESCE(requester_email,''), COALESCE(category,''), COALESCE(resolution_notes,'') FROM tickets WHERE tenant_id = ? AND id = ? AND archived = 0");
            $insert->execute([$tenantId, $id]);
        } catch (\Throwable $e) {
            $this->ftsAvailable = false;
        }
    }

    private function rebuildArchiveSearch(string $tenantId, string $year, string $type): void
    {
        if (!$this->ftsAvailable) {
            return;
        }
        try {
            $delete = $this->pdo->prepare('DELETE FROM archive_fts WHERE tenant_id = ? AND year = ? AND type = ?');
            $delete->execute([$tenantId, $year, $type]);
            $insert = $this->pdo->prepare("INSERT INTO archive_fts (tenant_id, year, type, record_id, number, title, description, requester_name, requester_email, category, resolution_notes) SELECT tenant_id, year, type, id, COALESCE(json_extract(payload, '$.number'), ''), COALESCE(json_extract(payload, '$.title'), ''), COALESCE(json_extract(payload, '$.description'), ''), COALESCE(json_extract(payload, '$.requester.name'), ''), COALESCE(json_extract(payload, '$.requester.email'), ''), COALESCE(json_extract(payload, '$.category'), ''), COALESCE(json_extract(payload, '$.resolutionNotes'), '') FROM archive_records WHERE tenant_id = ? AND year = ? AND type = ?");
            $insert->execute([$tenantId, $year, $type]);
        } catch (\Throwable) {
            $this->ftsAvailable = false;
        }
    }

    private function hasTableRows(string $table): bool
    {
        return (bool) $this->pdo->query('SELECT 1 FROM ' . $table . ' LIMIT 1')->fetchColumn();
    }

    private function stmt(string $sql): \PDOStatement
    {
        return $this->statements[$sql] ??= $this->pdo->prepare($sql);
    }

}
