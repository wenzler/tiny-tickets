<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use RuntimeException;
use TinyTickets\Contracts\ArchiveStorageProviderInterface;
use TinyTickets\Support\Dates;

/**
 * Reference stage-2 provider: dependency-free local cold directory outside the
 * active tenant documents. Remote/tape/object-storage adapters implement the
 * same interface in external workers/providers; core never performs network I/O.
 */
final class LocalColdArchiveProvider implements ArchiveStorageProviderInterface
{
    public const ID = 'local_cold_directory';
    private const FORMAT = 'tiny-tickets-cold-archive-v1';

    /** @param (callable(string):?string)|null $tenantRootResolver */
    public function __construct(
        private readonly string $root,
        private readonly mixed $tenantRootResolver = null,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function capabilities(): array
    {
        return [
            'id' => self::ID,
            'label' => 'Local cold archive directory',
            'durable' => true,
            'offline' => true,
            'checksum' => 'sha256',
            'remoteErase' => true,
        ];
    }

    public function root(): string
    {
        return $this->root;
    }

    public function seal(string $tenantId, string $packageId, array $package): array
    {
        $this->assertTenant($tenantId);
        $this->assertPackageId($packageId);
        $dir = $this->tenantDirectory($tenantId);
        $this->ensureDirectory($dir);
        $json = json_encode($package, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $checksum = hash('sha256', $json);
        $storedAt = Dates::now();
        $storageKey = $tenantId . '/' . $packageId . '.json';
        $envelope = [
            'format' => self::FORMAT,
            'version' => 1,
            'providerId' => self::ID,
            'tenantId' => $tenantId,
            'packageId' => $packageId,
            'checksum' => $checksum,
            'sizeBytes' => strlen($json),
            'storedAt' => $storedAt,
            'package' => $package,
        ];
        $path = $dir . '/' . $packageId . '.json';
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(6));
        $encoded = json_encode($envelope, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $written = @file_put_contents($tmp, $encoded, LOCK_EX);
        if ($written === false || $written !== strlen($encoded)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to write long-term archive package.');
        }
        @chmod($tmp, 0660);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to finalise long-term archive package.');
        }
        return [
            'providerId' => self::ID,
            'packageId' => $packageId,
            'storageKey' => $storageKey,
            'checksum' => $checksum,
            'sizeBytes' => strlen($json),
            'storedAt' => $storedAt,
        ];
    }

    public function retrieve(string $tenantId, string $storageKey): array
    {
        $this->assertTenant($tenantId);
        $path = $this->pathForStorageKey($tenantId, $storageKey);
        if (!is_file($path)) {
            throw new RuntimeException('Long-term archive package not found.');
        }
        $raw = @file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('Unable to read long-term archive package.');
        }
        $envelope = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($envelope)
            || ($envelope['format'] ?? '') !== self::FORMAT
            || ($envelope['tenantId'] ?? '') !== $tenantId
            || !is_array($envelope['package'] ?? null)) {
            throw new RuntimeException('Long-term archive package envelope is invalid.');
        }
        $json = json_encode($envelope['package'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $checksum = hash('sha256', $json);
        if (!hash_equals((string) ($envelope['checksum'] ?? ''), $checksum)) {
            throw new RuntimeException('Long-term archive package failed checksum verification.');
        }
        return $envelope['package'];
    }

    public function verify(string $tenantId, string $storageKey): bool
    {
        try {
            $this->retrieve($tenantId, $storageKey);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    public function destroy(string $tenantId, string $storageKey): bool
    {
        $this->assertTenant($tenantId);
        $path = $this->pathForStorageKey($tenantId, $storageKey);
        if (!is_file($path)) {
            return false;
        }
        if (!@unlink($path)) {
            throw new RuntimeException('Unable to destroy long-term archive package.');
        }
        return true;
    }

    public function listForTenant(string $tenantId): array
    {
        $this->assertTenant($tenantId);
        $dir = $this->tenantDirectory($tenantId);
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (scandir($dir) ?: [] as $file) {
            if (!is_string($file) || !str_ends_with($file, '.json') || str_starts_with($file, '.')) {
                continue;
            }
            $raw = @file_get_contents($dir . '/' . $file);
            if ($raw === false) {
                continue;
            }
            $envelope = json_decode($raw, true);
            if (!is_array($envelope) || ($envelope['tenantId'] ?? '') !== $tenantId) {
                continue;
            }
            $out[] = [
                'providerId' => self::ID,
                'packageId' => (string) ($envelope['packageId'] ?? ''),
                'storageKey' => $tenantId . '/' . $file,
                'checksum' => (string) ($envelope['checksum'] ?? ''),
                'sizeBytes' => (int) ($envelope['sizeBytes'] ?? 0),
                'storedAt' => (string) ($envelope['storedAt'] ?? ''),
                'verified' => $this->verify($tenantId, $tenantId . '/' . $file),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strcmp($b['storedAt'], $a['storedAt']));
        return $out;
    }

    public function purgeTenant(string $tenantId): int
    {
        $this->assertTenant($tenantId);
        $dir = $this->tenantDirectory($tenantId);
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        foreach (scandir($dir) ?: [] as $file) {
            if (is_string($file) && str_ends_with($file, '.json')) {
                if (@unlink($dir . '/' . $file)) {
                    $count++;
                }
            }
        }
        @rmdir($dir);
        return $count;
    }

    private function pathForStorageKey(string $tenantId, string $storageKey): string
    {
        $prefix = $tenantId . '/';
        if (!str_starts_with($storageKey, $prefix)) {
            throw new RuntimeException('Invalid long-term archive storage key.');
        }
        $file = substr($storageKey, strlen($prefix));
        if (preg_match('/^[A-Za-z0-9_.-]{1,160}\.json$/', $file) !== 1 || str_contains($file, '..')) {
            throw new RuntimeException('Invalid long-term archive storage key.');
        }
        return $this->tenantDirectory($tenantId) . '/' . $file;
    }

    private function tenantDirectory(string $tenantId): string
    {
        if (is_callable($this->tenantRootResolver)) {
            $override = ($this->tenantRootResolver)($tenantId);
            if (is_string($override) && trim($override) !== '') {
                return rtrim(trim($override), '/');
            }
        }
        return rtrim($this->root, '/') . '/' . $tenantId;
    }

    private function ensureDirectory(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create long-term archive directory.');
        }
        $htaccess = rtrim($this->root, '/') . '/.htaccess';
        if (is_dir(rtrim($this->root, '/')) && !is_file($htaccess)) {
            @file_put_contents($htaccess, "# Deny all web access to the cold archive.\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
            @chmod($htaccess, 0660);
        }
    }

    private function assertTenant(string $tenantId): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $tenantId) !== 1) {
            throw new RuntimeException('Invalid tenant identifier.');
        }
    }

    private function assertPackageId(string $packageId): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,120}$/', $packageId) !== 1) {
            throw new RuntimeException('Invalid archive package identifier.');
        }
    }
}
