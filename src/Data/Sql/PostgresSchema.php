<?php

declare(strict_types=1);

namespace TinyTickets\Data\Sql;

use PDO;
use RuntimeException;

/**
 * Versioned PostgreSQL schema for Tiny Tickets.
 *
 * High-volume operational tables (tickets, changes, problems, service_requests)
 * are declaratively RANGE-partitioned by UTC created_at (monthly partitions
 * created on demand) and archive_records is LIST-partitioned by year. Queue /
 * support group is indexed routing metadata, never a partition key. Archive
 * partitions are only written by explicit archival/restore operations.
 */
final class PostgresSchema
{
    public const VERSION = 4;

    /** @return array<string, int> version => migration name */
    public static function migrations(): array
    {
        return [
            1 => 'core_storage_and_partitioned_archive',
            2 => 'relational_collection_tables',
            3 => 'durable_jobs_table',
            4 => 'knowledge_quality_tables',
        ];
    }

    /** @return array<int, string> */
    public static function migrationStatements(): array
    {
        return array_merge(self::baseStatements(), self::collectionStatements(), PostgresJobRepository::migrationStatements());
    }

    public static function ensure(PDO $pdo, bool $readOnly = false, bool $runMigrations = true): void
    {
        if ($readOnly || !$runMigrations) {
            self::assertReady($pdo);
            return;
        }
        // Serialize concurrent node startups with a PostgreSQL advisory lock;
        // production deployments can additionally pre-apply migrations via the
        // one-off bin/postgres-migrate admin process.
        $locked = false;
        try {
            $pdo->exec("SELECT pg_advisory_lock(hashtext('tiny_tickets_schema_migrations'))");
            $locked = true;
        } catch (\Throwable) {
            $locked = false;
        }
        try {
            $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version INTEGER PRIMARY KEY, name TEXT NOT NULL, applied_at TIMESTAMPTZ NOT NULL DEFAULT NOW())');
            $applied = [];
            foreach ($pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $applied[(int) $row['version']] = true;
            }
            $batches = [
                1 => self::baseStatements(),
                2 => self::collectionStatements(),
                3 => PostgresJobRepository::migrationStatements(),
                4 => self::collectionStatements(),
            ];
            foreach ($batches as $version => $statements) {
                if (isset($applied[$version])) {
                    continue;
                }
                $pdo->beginTransaction();
                try {
                    foreach ($statements as $sql) {
                        $pdo->exec($sql);
                    }
                    $stmt = $pdo->prepare('INSERT INTO schema_migrations (version, name, applied_at) VALUES (?, ?, NOW())');
                    $stmt->execute([$version, self::migrations()[$version]]);
                    $pdo->commit();
                } catch (\Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
            }
        } finally {
            if ($locked) {
                try {
                    $pdo->exec("SELECT pg_advisory_unlock(hashtext('tiny_tickets_schema_migrations'))");
                } catch (\Throwable) {
                }
            }
        }
    }

    public static function assertReady(PDO $pdo): void
    {
        try {
            $stmt = $pdo->query('SELECT COUNT(*) FROM schema_migrations');
            $count = $stmt === false ? 0 : (int) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            throw new RuntimeException('PostgreSQL schema is not initialised. Start the tenant volume once in read-write mode to initialise the schema before using read-only mode.');
        }
        if ($count < self::VERSION) {
            throw new RuntimeException('PostgreSQL schema is not up to date; run the offline migration/startup migration before read-only mode.');
        }
    }

    /** @return array<int, string> */
    public static function baseStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS app_settings (name TEXT PRIMARY KEY, payload JSONB NOT NULL)",
            "CREATE TABLE IF NOT EXISTS tenants (id TEXT PRIMARY KEY, slug TEXT UNIQUE NOT NULL, name TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, updated_at TIMESTAMPTZ, payload JSONB NOT NULL)",
            "CREATE TABLE IF NOT EXISTS users (id TEXT PRIMARY KEY, tenant_id TEXT, email TEXT UNIQUE NOT NULL, name TEXT, active BOOLEAN NOT NULL DEFAULT TRUE, updated_at TIMESTAMPTZ, seq BIGINT NOT NULL DEFAULT 0, payload JSONB NOT NULL)",
            "CREATE INDEX IF NOT EXISTS idx_users_tenant ON users(tenant_id)",
            "CREATE TABLE IF NOT EXISTS global_documents (scope TEXT NOT NULL, name TEXT NOT NULL, payload JSONB NOT NULL, PRIMARY KEY (scope, name))",
            "CREATE TABLE IF NOT EXISTS tenant_documents (tenant_id TEXT NOT NULL, name TEXT NOT NULL, payload JSONB NOT NULL, updated_at TIMESTAMPTZ, PRIMARY KEY (tenant_id, name))",
            "CREATE TABLE IF NOT EXISTS sequence_counters (kind TEXT NOT NULL, tenant_id TEXT NOT NULL, value BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (kind, tenant_id))",
            "CREATE TABLE IF NOT EXISTS archive_records (tenant_id TEXT NOT NULL, year TEXT NOT NULL, type TEXT NOT NULL, id TEXT NOT NULL, seq BIGINT NOT NULL DEFAULT 0, reference TEXT, search_vector TSVECTOR, payload JSONB NOT NULL, PRIMARY KEY (tenant_id, year, type, id)) PARTITION BY LIST (year)",
            "CREATE INDEX IF NOT EXISTS idx_archive_lookup ON archive_records(tenant_id, type, year)",
            "CREATE INDEX IF NOT EXISTS idx_archive_id_lookup ON archive_records(tenant_id, type, id)",
            "CREATE INDEX IF NOT EXISTS idx_archive_reference ON archive_records(tenant_id, type, reference)",
            "CREATE INDEX IF NOT EXISTS idx_archive_search_gin ON archive_records USING GIN (search_vector)",
        ];
    }

    /** @return array<int, string> */
    public static function collectionStatements(): array
    {
        $statements = [];
        foreach (SqlCollectionCatalog::specs() as $spec) {
            $table = $spec['table'];
            $columns = $spec['columns'];
            $partitioned = in_array($table, SqlCollectionCatalog::highVolumeTables(), true);
            $defs = [
                'tenant_id TEXT NOT NULL',
                'id TEXT NOT NULL',
                'seq BIGINT NOT NULL DEFAULT 0',
                'archived BOOLEAN NOT NULL DEFAULT FALSE',
                'status TEXT',
                'updated_at TIMESTAMPTZ',
            ];
            foreach (array_keys($columns) as $column) {
                if (in_array($column, ['tenant_id', 'id', 'seq', 'archived', 'status', 'updated_at'], true)) {
                    continue;
                }
                $defs[] = '"' . str_replace('"', '""', $column) . '" ' . self::columnType($column, $partitioned);
            }
            if ($partitioned) {
                $defs[] = 'search_vector TSVECTOR';
            }
            $defs[] = 'payload JSONB NOT NULL';
            $defs[] = $partitioned ? 'PRIMARY KEY (tenant_id, id, created_at)' : 'PRIMARY KEY (tenant_id, id)';
            $create = 'CREATE TABLE IF NOT EXISTS ' . $table . ' (' . implode(', ', $defs) . ')';
            if ($partitioned) {
                $create .= ' PARTITION BY RANGE (created_at)';
            }
            $statements[] = $create;
            $statements[] = 'CREATE INDEX IF NOT EXISTS idx_' . $table . '_tenant_status ON ' . $table . '(tenant_id, status)';
            $statements[] = 'CREATE INDEX IF NOT EXISTS idx_' . $table . '_tenant_updated ON ' . $table . '(tenant_id, updated_at)';
            $statements[] = 'CREATE INDEX IF NOT EXISTS idx_' . $table . '_tenant_id_lookup ON ' . $table . '(tenant_id, id)';
            foreach (array_keys($columns) as $column) {
                if (in_array($column, ['tenant_id', 'id', 'seq', 'archived', 'status', 'updated_at'], true)) {
                    continue;
                }
                $safe = preg_replace('/[^a-zA-Z0-9_]/', '_', $column);
                $statements[] = 'CREATE INDEX IF NOT EXISTS idx_' . $table . '_' . $safe . ' ON ' . $table . '(tenant_id, "' . str_replace('"', '""', $column) . '")';
            }
            if ($partitioned) {
                $statements[] = 'CREATE INDEX IF NOT EXISTS idx_' . $table . '_tenant_created ON ' . $table . '(tenant_id, created_at)';
                $statements[] = 'CREATE INDEX IF NOT EXISTS idx_' . $table . '_search_gin ON ' . $table . ' USING GIN (search_vector)';
            }
            if ($table === 'tickets') {
                $statements[] = 'CREATE INDEX IF NOT EXISTS idx_tickets_tenant_group_status_created ON tickets(tenant_id, group_id, status, created_at)';
                $statements[] = 'CREATE INDEX IF NOT EXISTS idx_tickets_tenant_assignee_status ON tickets(tenant_id, assignee_id, status)';
                $statements[] = 'CREATE INDEX IF NOT EXISTS idx_tickets_tenant_status_created ON tickets(tenant_id, status, created_at)';
                $statements[] = 'CREATE INDEX IF NOT EXISTS idx_tickets_tenant_number ON tickets(tenant_id, number)';
                $statements[] = 'CREATE INDEX IF NOT EXISTS idx_tickets_tenant_requester_updated ON tickets(tenant_id, requester_email, updated_at)';
            } elseif (in_array($table, ['changes', 'problems', 'service_requests'], true)) {
                $groupColumn = $table === 'changes' ? 'group_id' : 'support_group_id';
                if (isset($columns[$groupColumn])) {
                    $statements[] = 'CREATE INDEX IF NOT EXISTS idx_' . $table . '_tenant_group_status_created ON ' . $table . '(tenant_id, ' . $groupColumn . ', status, created_at)';
                }
                $statements[] = 'CREATE INDEX IF NOT EXISTS idx_' . $table . '_tenant_status_created ON ' . $table . '(tenant_id, status, created_at)';
            }
        }
        return $statements;
    }

    public static function columnType(string $column, bool $partitioned = false): string
    {
        if ($column === 'created_at' && $partitioned) {
            return 'TIMESTAMPTZ NOT NULL';
        }
        if (in_array($column, ['archived', 'major_incident', 'active', 'is_default', 'outbound_enabled', 'inbound_enabled', 'enabled', 'restricted'], true)) {
            return 'BOOLEAN';
        }
        if (in_array($column, ['created_at', 'resolved_at', 'closed_at', 'fulfilled_at', 'actual_end_at', 'lease_expires_at', 'triggered_at', 'start_at', 'end_at', 'due_date', 'due_at', 'completed_at', 'next_update_due_at', 'last_seen_at'], true)) {
            return 'TIMESTAMPTZ';
        }
        if (in_array($column, ['order', 'size_bytes', 'revision_number', 'score', 'near_breach_percent'], true)) {
            return 'BIGINT';
        }
        return 'TEXT';
    }

    /** @return string[] */
    public static function partitionedTables(): array
    {
        return SqlCollectionCatalog::highVolumeTables();
    }

    public static function ensureTimePartition(PDO $pdo, string $table, string $timestamp): string
    {
        if (!in_array($table, SqlCollectionCatalog::highVolumeTables(), true)) {
            throw new RuntimeException('Table is not time-partitioned: ' . $table);
        }
        $year = '1970';
        $month = '01';
        if (preg_match('/^(\d{4})-(\d{2})/', $timestamp, $m) === 1 && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            $year = $m[1];
            $month = $m[2];
        }
        $name = $table . '_' . $year . '_' . $month;
        $start = sprintf('%s-%s-01T00:00:00Z', $year, $month);
        $nextMonth = ((int) $month === 12) ? 1 : ((int) $month + 1);
        $nextYear = ((int) $month === 12) ? ((int) $year + 1) : (int) $year;
        $end = sprintf('%04d-%02d-01T00:00:00Z', $nextYear, $nextMonth);
        $lock = $pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
        $lock->execute(['tt_partition:' . $name]);
        $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $name . ' PARTITION OF ' . $table . " FOR VALUES FROM ('" . $start . "') TO ('" . $end . "')");
        return $name;
    }

    public static function ensureArchiveYearPartition(PDO $pdo, string $year): string
    {
        if (preg_match('/^\d{4}$/', $year) !== 1) {
            throw new RuntimeException('Invalid archive year.');
        }
        $name = 'archive_records_' . $year;
        $lock = $pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(?))');
        $lock->execute(['tt_partition:' . $name]);
        $pdo->exec('CREATE TABLE IF NOT EXISTS ' . $name . ' PARTITION OF archive_records FOR VALUES IN (\'' . $year . '\')');
        return $name;
    }

    public static function archivePartitionName(string $year): string
    {
        return 'archive_records_' . $year;
    }
}
