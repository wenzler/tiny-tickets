<?php
declare(strict_types=1);
namespace TinyTickets\Data\Sql;

use PDO;

/** Versioned SQLite schema and migrations for Tiny Tickets. */
final class SqlSchema
{
    public const VERSION = 8;

    /** @return array<int, string> */
    private static function baseStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS app_settings (name TEXT PRIMARY KEY, payload TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS tenants (id TEXT PRIMARY KEY, slug TEXT UNIQUE NOT NULL, name TEXT NOT NULL, seq INTEGER NOT NULL DEFAULT 0, updated_at TEXT, payload TEXT NOT NULL)",
            "CREATE TABLE IF NOT EXISTS users (id TEXT PRIMARY KEY, tenant_id TEXT, email TEXT UNIQUE NOT NULL, name TEXT, active INTEGER NOT NULL DEFAULT 1, updated_at TEXT, seq INTEGER NOT NULL DEFAULT 0, payload TEXT NOT NULL)",
            "CREATE INDEX IF NOT EXISTS idx_users_tenant ON users(tenant_id)",
            "CREATE TABLE IF NOT EXISTS global_documents (scope TEXT NOT NULL, name TEXT NOT NULL, payload TEXT NOT NULL, PRIMARY KEY (scope, name))",
            "CREATE TABLE IF NOT EXISTS tenant_documents (tenant_id TEXT NOT NULL, name TEXT NOT NULL, payload TEXT NOT NULL, updated_at TEXT, PRIMARY KEY (tenant_id, name))",
            "CREATE TABLE IF NOT EXISTS sequence_counters (kind TEXT NOT NULL, tenant_id TEXT NOT NULL, value INTEGER NOT NULL DEFAULT 0, PRIMARY KEY (kind, tenant_id))",
            "CREATE TABLE IF NOT EXISTS archive_records (tenant_id TEXT NOT NULL, year TEXT NOT NULL, type TEXT NOT NULL, id TEXT NOT NULL, seq INTEGER NOT NULL DEFAULT 0, payload TEXT NOT NULL, PRIMARY KEY (tenant_id, year, type, id))",
            "CREATE INDEX IF NOT EXISTS idx_archive_lookup ON archive_records(tenant_id, type, year)",
        ];
    }

    /** @return array<int, string> */
    private static function jobStatements(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS jobs (id TEXT PRIMARY KEY, tenant_id TEXT, type TEXT NOT NULL, status TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 5, available_at TEXT NOT NULL, leased_by TEXT, leased_until TEXT, idempotency_key TEXT, last_error TEXT, payload TEXT NOT NULL, result TEXT, created_at TEXT NOT NULL, updated_at TEXT NOT NULL, finished_at TEXT)",
            "CREATE UNIQUE INDEX IF NOT EXISTS idx_jobs_idempotency ON jobs(COALESCE(tenant_id, ''), idempotency_key) WHERE idempotency_key IS NOT NULL",
            "CREATE INDEX IF NOT EXISTS idx_jobs_claim ON jobs(status, available_at, leased_until)",
            "CREATE INDEX IF NOT EXISTS idx_jobs_tenant_status ON jobs(tenant_id, status)",
            "CREATE INDEX IF NOT EXISTS idx_jobs_type_status ON jobs(type, status)",
        ];
    }

    /** @param array<int, string> $entityStatements */
    public static function ensure(PDO $pdo, array $entityStatements = [], bool $readOnly = false): void
    {
        if ($readOnly) {
            return;
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (version INTEGER PRIMARY KEY, name TEXT NOT NULL, applied_at TEXT NOT NULL)');
        $applied = [];
        foreach ($pdo->query('SELECT version FROM schema_migrations')->fetchAll() as $row) {
            $applied[(int) $row['version']] = true;
        }
        $migrations = [
            1 => ['name' => 'core_storage_tables', 'statements' => self::baseStatements()],
            2 => ['name' => 'relational_entity_tables', 'statements' => $entityStatements],
            3 => ['name' => 'release_management_table', 'statements' => $entityStatements],
            4 => ['name' => 'sla_calendars_and_policy_tables', 'statements' => $entityStatements],
            5 => ['name' => 'durable_jobs_table', 'statements' => self::jobStatements()],
            6 => ['name' => 'access_grants_table', 'statements' => $entityStatements],
            7 => ['name' => 'ticket_search_archive_reference', 'statements' => [
                'ALTER TABLE archive_records ADD COLUMN reference TEXT',
                "UPDATE archive_records SET reference = LOWER(COALESCE(json_extract(payload, '$.number'), json_extract(payload, '$.reference'), '')) WHERE reference IS NULL",
                'CREATE INDEX IF NOT EXISTS idx_archive_reference ON archive_records(tenant_id, type, reference)',
                'CREATE INDEX IF NOT EXISTS idx_tickets_tenant_number_lower ON tickets(tenant_id, number)',
                'CREATE INDEX IF NOT EXISTS idx_tickets_tenant_group_status_created ON tickets(tenant_id, group_id, status, created_at)',
                'CREATE INDEX IF NOT EXISTS idx_tickets_tenant_assignee_status ON tickets(tenant_id, assignee_id, status)',
                'CREATE INDEX IF NOT EXISTS idx_tickets_tenant_status_created ON tickets(tenant_id, status, created_at)',
            ]],
            8 => ['name' => 'knowledge_quality_tables', 'statements' => $entityStatements],
        ];
        foreach ($migrations as $version => $migration) {
            if (isset($applied[$version])) {
                continue;
            }
            $pdo->exec('BEGIN IMMEDIATE');
            try {
                foreach ($migration['statements'] as $sql) {
                    $pdo->exec($sql);
                }
                $stmt = $pdo->prepare('INSERT INTO schema_migrations (version, name, applied_at) VALUES (?, ?, ?)');
                $stmt->execute([$version, $migration['name'], gmdate('Y-m-d\TH:i:s\Z')]);
                $pdo->exec('COMMIT');
            } catch (\Throwable $e) {
                $pdo->exec('ROLLBACK');
                throw $e;
            }
        }
    }
}
