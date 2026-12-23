<?php

declare(strict_types=1);

namespace TinyTickets\Data\Tenant;

use RuntimeException;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Data\Json\JsonFileStore;
use TinyTickets\Dto\StorageCapabilitiesDTO;

/**
 * A fixed-tenant JSON volume. The control plane owns tenants/users/jobs; a
 * tenant volume owns only that tenant's documents (including archives).
 */
final class TenantJsonVolumeStore implements StorageInterface
{
    private readonly JsonFileStore $store;

    public function __construct(
        private readonly string $tenantId,
        private readonly string $directory,
        private readonly bool $readOnly = false,
    ) {
        $this->store = new JsonFileStore($this->directory, $readOnly);
    }

    public function directory(): string
    {
        return $this->directory;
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

    public function legacyLayoutDetected(): bool
    {
        return false;
    }

    public function read(string $file, array $default = []): array
    {
        return $this->store->read($file, $default);
    }

    public function mutate(string $file, callable $mutator, array $default = []): mixed
    {
        if ($this->readOnly) {
            throw new RuntimeException('The data store is read-only.');
        }
        return $this->store->mutate($file, $mutator, $default);
    }

    public function appendLine(string $file, string $line, int $mode = 0660): void
    {
        if ($this->readOnly) {
            throw new RuntimeException('The data store is read-only.');
        }
        $this->store->appendLine($file, $line, $mode);
    }

    public function restrict(string $file, int $mode): void
    {
        $this->store->restrict($file, $mode);
    }

    public function tenantDirectory(string $tenantId): string
    {
        $this->assertTenant($tenantId);
        return $this->directory;
    }

    public function readTenant(string $tenantId, string $file, array $default = []): array
    {
        $this->assertTenant($tenantId);
        return $this->store->read($file, $default);
    }

    public function mutateTenant(string $tenantId, string $file, callable $mutator, array $default = []): mixed
    {
        $this->assertTenant($tenantId);
        if ($this->readOnly) {
            throw new RuntimeException('The data store is read-only.');
        }
        return $this->store->mutate($file, $mutator, $default);
    }

    public function tenantFileExists(string $tenantId, string $file): bool
    {
        $this->assertTenant($tenantId);
        return is_file($this->directory . '/' . $file);
    }

    /** @return string[] */
    public function tenantIds(): array
    {
        return is_dir($this->directory) ? [$this->tenantId] : [];
    }

    public function deleteTenantDirectory(string $tenantId): bool
    {
        $this->assertTenant($tenantId);
        if ($this->readOnly) {
            throw new RuntimeException('The data store is read-only.');
        }
        if (!is_dir($this->directory)) {
            return false;
        }
        $this->removeDirectory($this->directory);
        return true;
    }

    /** @return string[] */
    public function tenantArchiveFiles(string $tenantId, string $type): array
    {
        $this->assertTenant($tenantId);
        if (preg_match('/^[a-z_]+$/', $type) !== 1) {
            return [];
        }
        $files = array_merge(
            glob($this->directory . '/archive/*/' . $type . '.json') ?: [],
            glob($this->directory . '/apps/*/archive/*/' . $type . '.json') ?: []
        );
        $out = [];
        foreach ($files as $file) {
            $year = basename(dirname($file));
            if (preg_match('/^\d{4}$/', $year) === 1) {
                $out['archive/' . $year . '/' . $type . '.json'] = true;
            }
        }
        $out = array_keys($out);
        rsort($out, SORT_STRING);
        return $out;
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    private function assertTenant(string $tenantId): void
    {
        if ($tenantId !== $this->tenantId) {
            throw new RuntimeException('Tenant volume is bound to a different tenant.');
        }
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
}
