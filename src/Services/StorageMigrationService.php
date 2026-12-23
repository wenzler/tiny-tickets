<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Data\Json\JsonFileStore;
use TinyTickets\Data\Sql\PostgresConnection;
use TinyTickets\Data\Sql\PostgresDocumentStore;
use TinyTickets\Data\Sql\SqlDocumentStore;

/**
 * Offline JSON (generation-2 tenant tree) -> SQLite migration with dry-run,
 * canonical checksum/count verification and atomic target replacement.
 */
final class StorageMigrationService
{
    /** @return array<string, mixed> */
    public function dryRun(string $sourceDir): array
    {
        $snapshot = $this->readSource($sourceDir);
        return [
            'mode' => 'dry-run',
            'source' => rtrim($sourceDir, '/'),
            'documents' => $snapshot['documentCount'],
            'counts' => $snapshot['counts'],
            'checksum' => $snapshot['checksum'],
            'warnings' => $snapshot['warnings'],
        ];
    }

    /** @return array<string, mixed> */
    public function apply(string $sourceDir, string $targetPath, bool $replace = false): array
    {
        $snapshot = $this->readSource($sourceDir);
        if (is_file($targetPath) && !$replace) {
            throw new RuntimeException('Target SQLite database already exists: ' . $targetPath . '. Refusing unsafe cutover; move it away or pass --replace.');
        }
        $targetDir = dirname($targetPath);
        if (!is_dir($targetDir) && !@mkdir($targetDir, 0770, true) && !is_dir($targetDir)) {
            throw new RuntimeException('Unable to create target directory: ' . $targetDir);
        }
        $tmp = $targetPath . '.tmp.' . bin2hex(random_bytes(6));
        @unlink($tmp);
        @unlink($tmp . '-wal');
        @unlink($tmp . '-shm');
        try {
            $writer = new SqlDocumentStore($targetDir, $tmp, false);
            foreach ($snapshot['global'] as $file => $doc) {
                $writer->mutate($file, static function (array &$current) use ($doc): void {
                    $current = $doc;
                }, $doc);
            }
            foreach ($snapshot['tenants'] as $tenantId => $files) {
                foreach ($files as $rel => $doc) {
                    $writer->mutateTenant($tenantId, $rel, static function (array &$current) use ($doc): void {
                        $current = $doc;
                    }, $doc);
                }
            }
            $integrity = $writer->connection()->pdo->query('PRAGMA integrity_check')->fetchColumn();
            if ($integrity !== 'ok') {
                throw new RuntimeException('SQLite integrity check failed: ' . (string) $integrity);
            }
            unset($writer);

            // Independent read-back verification of counts and canonical checksums.
            $reader = new SqlDocumentStore($targetDir, $tmp, true);
            $readGlobal = [];
            foreach (array_keys($snapshot['global']) as $file) {
                $readGlobal[$file] = $reader->read($file, $snapshot['global'][$file]);
            }
            $readTenants = [];
            foreach ($snapshot['tenants'] as $tenantId => $files) {
                foreach ($files as $rel => $doc) {
                    $readTenants[$tenantId][$rel] = $reader->readTenant($tenantId, $rel, $doc);
                }
            }
            unset($reader);
            $sourceHash = $this->canonicalHash(['global' => $snapshot['global'], 'tenants' => $snapshot['tenants']]);
            $readHash = $this->canonicalHash(['global' => $readGlobal, 'tenants' => $readTenants]);
            if (!hash_equals($sourceHash, $readHash) || $this->canonicalHash($readGlobal) !== $this->canonicalHash($snapshot['global']) || $this->canonicalHash($readTenants) !== $this->canonicalHash($snapshot['tenants'])) {
                throw new RuntimeException('Migration verification failed: SQLite read-back did not match the source JSON data.');
            }
            foreach (['-wal', '-shm'] as $suffix) {
                @unlink($tmp . $suffix);
            }
            foreach (['-wal', '-shm'] as $suffix) {
                @unlink($targetPath . $suffix);
            }
            if (!@rename($tmp, $targetPath)) {
                throw new RuntimeException('Unable to finalise SQLite database at ' . $targetPath);
            }
            @chmod($targetPath, 0660);
        } catch (\Throwable $e) {
            @unlink($tmp);
            @unlink($tmp . '-wal');
            @unlink($tmp . '-shm');
            throw $e;
        }
        return [
            'mode' => 'apply',
            'source' => rtrim($sourceDir, '/'),
            'target' => $targetPath,
            'documents' => $snapshot['documentCount'],
            'counts' => $snapshot['counts'],
            'checksum' => $snapshot['checksum'],
            'verified' => true,
            'warnings' => $snapshot['warnings'],
        ];
    }

    /** @return array<string, mixed> */
    public function applyPostgres(string $sourceDir, PostgresConnection $connection, bool $replace = false): array
    {
        $snapshot = $this->readSource($sourceDir);
        if ($connection->readOnly) {
            throw new RuntimeException('The PostgreSQL connection is read-only; migration cannot run.');
        }
        $writer = new PostgresDocumentStore($sourceDir, $connection);
        if (!$replace && !$writer->isEmpty()) {
            throw new RuntimeException('Target PostgreSQL database is not empty. Refusing unsafe cutover; use an empty database or pass --replace.');
        }
        return $connection->transaction(function () use ($sourceDir, $writer, $snapshot, $replace): array {
            if ($replace) {
                $writer->clearAll();
            }
            foreach ($snapshot['global'] as $file => $doc) {
                $writer->mutate($file, static function (array &$current) use ($doc): void {
                    $current = $doc;
                }, $doc);
            }
            foreach ($snapshot['tenants'] as $tenantId => $files) {
                foreach ($files as $rel => $doc) {
                    $writer->mutateTenant($tenantId, $rel, static function (array &$current) use ($doc): void {
                        $current = $doc;
                    }, $doc);
                }
            }
            $readGlobal = [];
            foreach (array_keys($snapshot['global']) as $file) {
                $readGlobal[$file] = $writer->read($file, $snapshot['global'][$file]);
            }
            $readTenants = [];
            foreach ($snapshot['tenants'] as $tenantId => $files) {
                foreach ($files as $rel => $doc) {
                    $readTenants[$tenantId][$rel] = $writer->readTenant($tenantId, $rel, $doc);
                }
            }
            $sourceHash = $this->canonicalHash(['global' => $snapshot['global'], 'tenants' => $snapshot['tenants']]);
            $readHash = $this->canonicalHash(['global' => $readGlobal, 'tenants' => $readTenants]);
            if (!hash_equals($sourceHash, $readHash) || $this->canonicalHash($readGlobal) !== $this->canonicalHash($snapshot['global']) || $this->canonicalHash($readTenants) !== $this->canonicalHash($snapshot['tenants'])) {
                throw new RuntimeException('Migration verification failed: PostgreSQL read-back did not match the source JSON data.');
            }
            return [
                'mode' => 'apply',
                'source' => rtrim($sourceDir, '/'),
                'target' => 'postgresql',
                'documents' => $snapshot['documentCount'],
                'counts' => $snapshot['counts'],
                'checksum' => $snapshot['checksum'],
                'verified' => true,
                'warnings' => $snapshot['warnings'],
            ];
        });
    }

    /** @return array{global:array<string,array<string,mixed>>,tenants:array<string,array<string,array<string,mixed>>>,counts:array<string,int>,checksum:string,documentCount:int,warnings:string[]} */
    private function readSource(string $sourceDir): array
    {
        $sourceDir = rtrim($sourceDir, '/');
        if (!is_dir($sourceDir)) {
            throw new RuntimeException('Source data directory does not exist: ' . $sourceDir);
        }
        $store = new JsonFileStore($sourceDir, true);
        if ($store->legacyLayoutDetected()) {
            throw new RuntimeException('Source data directory still uses the generation-1 flat layout. Run bin/migrate-json-layout first.');
        }
        if (!is_file($sourceDir . '/tenants.json') || !is_file($sourceDir . '/secrets.json')) {
            throw new RuntimeException('Source data directory does not contain an initialised Tiny Tickets installation (tenants.json and secrets.json are required).');
        }
        $global = [];
        foreach (['tenants.json', 'secrets.json', 'rate_limits.json'] as $file) {
            if (is_file($sourceDir . '/' . $file)) {
                $default = $file === 'rate_limits.json' ? ['version' => 1, 'buckets' => []] : [];
                $global[$file] = $store->read($file, $default);
            }
        }
        $tenants = [];
        $warnings = [];
        $rootTenants = $sourceDir . '/tenants';
        if (is_dir($rootTenants)) {
            $ids = scandir($rootTenants) ?: [];
            sort($ids, SORT_STRING);
            foreach ($ids as $tenantId) {
                if ($tenantId === '.' || $tenantId === '..') {
                    continue;
                }
                $tenantDir = $rootTenants . '/' . $tenantId;
                if (!is_dir($tenantDir) || preg_match('/^[A-Za-z0-9_-]{1,80}$/', $tenantId) !== 1) {
                    continue;
                }
                $files = [];
                $this->collectJsonFiles($tenantDir, '', $files);
                ksort($files, SORT_STRING);
                foreach (array_keys($files) as $rel) {
                    $tenants[$tenantId][$rel] = $store->readTenant($tenantId, $rel, ['version' => 1, 'items' => []]);
                }
            }
        }
        if ($tenants === []) {
            $warnings[] = 'No tenant directories were found under ' . $rootTenants . '.';
        }
        $counts = [];
        $documentCount = 0;
        foreach ($global as $file => $doc) {
            $documentCount++;
            $counts[$file] = $this->docCount($doc, $file);
        }
        foreach ($tenants as $tenantId => $files) {
            foreach ($files as $rel => $doc) {
                $documentCount++;
                $key = $rel;
                $counts[$key] = ($counts[$key] ?? 0) + $this->docCount($doc, $rel);
            }
        }
        ksort($counts, SORT_STRING);
        $checksum = $this->canonicalHash(['global' => $global, 'tenants' => $tenants]);
        return [
            'global' => $global,
            'tenants' => $tenants,
            'counts' => $counts,
            'checksum' => $checksum,
            'documentCount' => $documentCount,
            'warnings' => $warnings,
        ];
    }

    /** @param array<int, string> $out */
    private function collectJsonFiles(string $root, string $prefix, array &$out): void
    {
        $dir = $prefix === '' ? $root : $root . '/' . $prefix;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || str_ends_with($entry, '.lock')) {
                continue;
            }
            $rel = $prefix === '' ? $entry : $prefix . '/' . $entry;
            $path = $root . '/' . $rel;
            if (is_dir($path)) {
                $this->collectJsonFiles($root, $rel, $out);
            } elseif (is_file($path) && str_ends_with($entry, '.json')) {
                $out[$rel] = true;
            }
        }
    }

    private function docCount(array $doc, string $file): int
    {
        if ($file === 'secrets.json') {
            return is_array($doc['users'] ?? null) ? count($doc['users']) : 0;
        }
        if (is_array($doc['items'] ?? null)) {
            return count($doc['items']);
        }
        return 1;
    }

    private function canonicalHash(mixed $value): string
    {
        return hash('sha256', json_encode($this->canonicalize($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    private function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(fn (mixed $v): mixed => $this->canonicalize($v), $value);
        }
        ksort($value, SORT_STRING);
        $out = [];
        foreach ($value as $key => $item) {
            $out[$key] = $this->canonicalize($item);
        }
        return $out;
    }
}
