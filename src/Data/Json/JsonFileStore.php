<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use RuntimeException;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Dto\StorageCapabilitiesDTO;

/**
 * Low-level document store for JSON files.
 *
 * Every file is guarded by a sibling `.lock` file. Reads take a shared lock,
 * writes take an exclusive lock, mutate a fresh copy of the document, and
 * atomically replace the file with rename(). This keeps concurrent PHP
 * requests from corrupting JSON documents or losing updates inside one file.
 * The store knows nothing about tickets or users: repositories own the shape.
 */
final class JsonFileStore implements StorageInterface
{
    public function __construct(
        private readonly string $directory,
        private readonly bool $readOnly = false,
    ) {
        $this->ensureDirectory();
    }

    public function directory(): string
    {
        return $this->directory;
    }

    /** Explicit limits of the JSON backend (small/demo/test deployment). */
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
            legacyLayoutDetected: $this->legacyLayoutDetected(),
        );
    }

    /** True when generation-1 flat tenant files are still present at the data root. */
    public function legacyLayoutDetected(): bool
    {
        foreach (glob($this->directory . '/*.json') ?: [] as $file) {
            $name = basename($file);
            if (!in_array($name, ['tenants.json', 'secrets.json', 'rate_limits.json'], true)) {
                return true;
            }
        }
        return is_dir($this->directory . '/archive');
    }

    /**
     * Read and decode a JSON document.
     *
     * @param array<string, mixed> $default returned when the file does not exist
     * @return array<string, mixed>
     */
    public function read(string $file, array $default = []): array
    {
        $path = $this->path($file);
        if (!is_file($path)) {
            return $default;
        }
        // Reads never need to create or write a sibling lock file: mutations
        // replace documents atomically via rename(), so file_get_contents()
        // always sees a complete old or new snapshot. This also keeps reads
        // working on readable-but-not-writable data directories and never
        // masks an unreadable file as an empty collection.
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Unable to read data file: ' . $file . ' (check file permissions)');
        }
        return $this->decode($raw, $file, $default);
    }

    /**
     * Run a read-modify-write cycle under an exclusive lock. The callback
     * receives the document by reference and its return value is passed back.
     * Nothing is written when the callback throws.
     */
    public function mutate(string $file, callable $mutator, array $default = []): mixed
    {
        if ($this->readOnly) {
            throw new RuntimeException('The data store is read-only.');
        }
        $path = $this->path($file);
        $this->ensureParentDirectory($path);
        $lock = $this->openLock($path);
        if ($lock === null) {
            throw new RuntimeException('Unable to open lock file for: ' . $file);
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Unable to lock data file: ' . $file);
            }
            $document = $default;
            if (is_file($path)) {
                $raw = file_get_contents($path);
                if ($raw === false) {
                    throw new RuntimeException('Unable to read data file: ' . $file);
                }
                $document = $this->decode($raw, $file, $default);
            }

            $result = $mutator($document);
            $this->writeAtomically($path, $document);
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Append one line to a plain-text log file under an exclusive lock. */
    public function appendLine(string $file, string $line, int $mode = 0660): void
    {
        if ($this->readOnly) {
            throw new RuntimeException('The data store is read-only.');
        }
        $path = $this->path($file);
        $lock = $this->openLock($path);
        if ($lock === null) {
            throw new RuntimeException('Unable to open lock file for: ' . $file);
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('Unable to lock file: ' . $file);
            }
            $written = file_put_contents($path, $line . "\n", FILE_APPEND);
            if ($written === false) {
                throw new RuntimeException('Unable to append to file: ' . $file);
            }
            @chmod($path, $mode);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function restrict(string $file, int $mode): void
    {
        if ($this->readOnly) {
            return;
        }
        $path = $this->path($file);
        if (is_file($path)) {
            @chmod($path, $mode);
        }
    }

    /** Physical directory for one tenant's data tree (generation 2 layout). */
    public function tenantDirectory(string $tenantId): string
    {
        $this->assertTenantId($tenantId);
        return $this->directory . '/tenants/' . $tenantId;
    }

    /**
     * Read a tenant-scoped document from tenants/<tenantId>/<file>.
     *
     * @param array<string, mixed> $default
     * @return array<string, mixed>
     */
    public function readTenant(string $tenantId, string $file, array $default = []): array
    {
        $this->assertTenantId($tenantId);
        return $this->read('tenants/' . $tenantId . '/' . $file, $default);
    }

    /**
     * Atomically mutate a tenant-scoped document in tenants/<tenantId>/<file>.
     */
    public function mutateTenant(string $tenantId, string $file, callable $mutator, array $default = []): mixed
    {
        $this->assertTenantId($tenantId);
        return $this->mutate('tenants/' . $tenantId . '/' . $file, $mutator, $default);
    }

    public function tenantFileExists(string $tenantId, string $file): bool
    {
        $this->assertTenantId($tenantId);
        return is_file($this->path('tenants/' . $tenantId . '/' . $file));
    }

    /** @return string[] tenant ids with a directory in the current generation */
    public function tenantIds(): array
    {
        $root = $this->directory . '/tenants';
        if (!is_dir($root)) {
            return [];
        }
        $out = [];
        foreach (scandir($root) ?: [] as $entry) {
            if (!is_string($entry) || preg_match('/^[A-Za-z0-9_-]{1,80}$/', $entry) !== 1) {
                continue;
            }
            if (is_dir($root . '/' . $entry)) {
                $out[] = $entry;
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    /** Remove a tenant's whole data tree (records, archive, counters, preferences). */
    public function deleteTenantDirectory(string $tenantId): bool
    {
        if ($this->readOnly) {
            throw new RuntimeException('The data store is read-only.');
        }
        $dir = $this->tenantDirectory($tenantId);
        if (!is_dir($dir)) {
            return false;
        }
        $this->deleteDirectory($dir);
        return true;
    }

    private function assertTenantId(string $tenantId): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $tenantId) !== 1) {
            throw new RuntimeException('Invalid tenant identifier.');
        }
    }

    private function deleteDirectory(string $dir): void
    {
        $items = scandir($dir);
        if ($items === false) {
            throw new RuntimeException('Unable to read tenant data directory.');
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            if (is_dir($path) && !is_link($path)) {
                $this->deleteDirectory($path);
            } else {
                if (!@unlink($path)) {
                    throw new RuntimeException('Unable to delete tenant data file.');
                }
            }
        }
        if (!@rmdir($dir)) {
            throw new RuntimeException('Unable to delete tenant data directory.');
        }
    }

    private function path(string $file): string
    {
        if (preg_match('#^[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*$#', $file) !== 1) {
            throw new RuntimeException('Invalid data file name.');
        }
        foreach (explode('/', $file) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new RuntimeException('Invalid data file name.');
            }
        }
        return $this->directory . '/' . $file;
    }

    /** @return resource|null */
    private function openLock(string $path)
    {
        $handle = @fopen($path . '.lock', 'c+');
        if ($handle === false) {
            return null;
        }
        @chmod($path . '.lock', 0660);
        return $handle;
    }

    /** @return array<string, mixed> */
    private function decode(string $raw, string $file, array $default): array
    {
        if (trim($raw) === '') {
            return $default;
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RuntimeException('Data file is not valid JSON (' . $file . '): ' . $e->getMessage());
        }
        if (!is_array($decoded)) {
            throw new RuntimeException('Data file does not contain a JSON object: ' . $file);
        }
        return $decoded;
    }

    private function writeAtomically(string $path, array $document): void
    {
        $this->ensureParentDirectory($path);
        $json = json_encode(
            $document,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
        ) . "\n";
        $temp = $path . '.tmp.' . bin2hex(random_bytes(5));
        if (file_put_contents($temp, $json, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write temporary data file.');
        }
        @chmod($temp, 0660);
        if (!rename($temp, $path)) {
            @unlink($temp);
            throw new RuntimeException('Unable to replace data file: ' . basename($path));
        }
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    /** @return string[] */
    public function tenantArchiveFiles(string $tenantId, string $type): array
    {
        $this->assertTenantId($tenantId);
        if (preg_match('/^[a-z_]+$/', $type) !== 1) {
            return [];
        }
        $root = $this->tenantDirectory($tenantId) . '/archive';
        $files = glob($root . '/*/' . $type . '.json') ?: [];
        rsort($files, SORT_STRING);
        $out = [];
        foreach ($files as $file) {
            $year = basename(dirname($file));
            if (preg_match('/^\d{4}$/', $year) === 1) {
                $out[] = 'archive/' . $year . '/' . $type . '.json';
            }
        }
        return $out;
    }

    private function ensureParentDirectory(string $path): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create data directory.');
        }
    }

    private function ensureDirectory(): void
    {
        if ($this->readOnly) {
            if (!is_dir($this->directory) || !is_readable($this->directory)) {
                throw new RuntimeException('Data directory is not readable: ' . $this->directory);
            }
            return;
        }
        if (!is_dir($this->directory) && !mkdir($this->directory, 0770, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Unable to create data directory: ' . $this->directory);
        }
        if (!is_writable($this->directory)) {
            throw new RuntimeException('Data directory is not writable: ' . $this->directory);
        }
    }
}
