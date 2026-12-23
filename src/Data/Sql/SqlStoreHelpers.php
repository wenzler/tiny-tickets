<?php

declare(strict_types=1);

namespace TinyTickets\Data\Sql;

use RuntimeException;

/**
 * Shared filesystem/document helpers for the SQLite and PostgreSQL stores.
 * Database persistence and dialect-specific queries stay in each store.
 */
trait SqlStoreHelpers
{
    public function directory(): string
    {
        return $this->dataDir;
    }

    public function legacyLayoutDetected(): bool
    {
        return false;
    }

    public function tenantDirectory(string $tenantId): string
    {
        $this->assertTenantId($tenantId);
        return $this->dataDir . '/tenants/' . $tenantId;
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

    /** @return array{0:string,1:string}|null */
    protected function matchArchive(string $file): ?array
    {
        if (preg_match('#^archive/(\d{4})/([a-z_]+)\.json$#', $file, $m) === 1) {
            return [$m[1], $m[2]];
        }
        return null;
    }

    /** @return array<string, array{table:string,columns:array<string,mixed>}> */
    protected function collectionSpecs(): array
    {
        return SqlCollectionCatalog::specs();
    }

    /** @return array<string, array{table:string,columns:array<string,mixed>}> */
    protected function specs(): array
    {
        return $this->collectionSpecs();
    }

    protected function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    protected function decode(string $raw, string $context): array
    {
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException('Stored SQL JSON is invalid (' . $context . '): ' . $e->getMessage());
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Stored SQL JSON is not an object (' . $context . ').');
        }
        return $decoded;
    }

    protected function assertWritable(): void
    {
        if ($this->isReadOnly()) {
            throw new RuntimeException('The data store is read-only.');
        }
    }

    protected function assertTenantId(string $tenantId): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $tenantId) !== 1) {
            throw new RuntimeException('Invalid tenant identifier.');
        }
    }

    protected function assertFile(string $file): void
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

    protected function deleteDirectory(string $dir): void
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
