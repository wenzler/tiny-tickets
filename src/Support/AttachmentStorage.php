<?php
declare(strict_types=1);
namespace TinyTickets\Support;

use RuntimeException;
use TinyTickets\Contracts\StorageInterface;

/**
 * Binary attachment store. Blobs live under the owning tenant's blob directory
 * (`tenantStore->tenantBlobDirectory($tenantId)/attachments`) in single-node
 * mode, or under the configured shared HA root
 * (`sharedRoot/attachments/<tenant>/<app>`) when multi-node HA is enabled.
 */
final class AttachmentStorage
{
    public function __construct(
        private readonly string $dataDirectory,
        private readonly StorageInterface $tenantStore,
        private readonly ?string $sharedRoot = null,
    ) {
    }

    public static function appForEntityType(string $entityType): string
    {
        $entityType = strtolower(trim($entityType));
        if (str_starts_with($entityType, 'sale_sail_')) {
            return 'sale_sail';
        }
        if (str_starts_with($entityType, 'drawer_')) {
            return 'doc_drawer';
        }
        return 'tiny_tickets';
    }

    public function directory(string $tenantId, string $appId = 'tiny_tickets'): string
    {
        if (is_string($this->sharedRoot) && trim($this->sharedRoot) !== '') {
            return rtrim(trim($this->sharedRoot), '/') . '/attachments/' . $tenantId . '/' . $appId;
        }
        if (!method_exists($this->tenantStore, 'tenantBlobDirectory')) {
            throw new RuntimeException('Tenant blob directory provider is not configured.');
        }
        return rtrim((string) $this->tenantStore->tenantBlobDirectory($tenantId, $appId), '/') . '/attachments';
    }

    /** Remove all shared attachment blobs for a tenant (cascade deletion). */
    public function purgeTenant(string $tenantId): int
    {
        if (!is_string($this->sharedRoot) || trim($this->sharedRoot) === '') {
            return 0;
        }
        $dir = rtrim(trim($this->sharedRoot), '/') . '/attachments/' . $tenantId;
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                @rmdir($file->getPathname());
            } elseif (@unlink($file->getPathname())) {
                $count++;
            }
        }
        @rmdir($dir);
        return $count;
    }

    public function sharedRoot(): ?string
    {
        return is_string($this->sharedRoot) && trim($this->sharedRoot) !== '' ? rtrim(trim($this->sharedRoot), '/') : null;
    }

    public function write(string $id, string $bytes, string $tenantId, string $appId = 'tiny_tickets'): void
    {
        $path = $this->pathFor($id, $tenantId, $appId);
        $this->ensureDirectory(dirname($path));
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(6));
        $written = @file_put_contents($tmp, $bytes, LOCK_EX);
        if ($written === false || $written !== strlen($bytes)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to store attachment.');
        }
        @chmod($tmp, 0660);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to finalise attachment storage.');
        }
        @chmod($path, 0660);
    }

    public function read(string $id, string $tenantId, string $appId = 'tiny_tickets'): ?string
    {
        $path = $this->pathFor($id, $tenantId, $appId);
        if (!is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path);
        return $bytes === false ? null : $bytes;
    }

    public function exists(string $id, string $tenantId, string $appId = 'tiny_tickets'): bool
    {
        return is_file($this->pathFor($id, $tenantId, $appId));
    }

    public function delete(string $id, string $tenantId, string $appId = 'tiny_tickets'): void
    {
        $path = $this->pathFor($id, $tenantId, $appId);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** @return array<int,array{id:string,appId:string,path:string,sizeBytes:int}> */
    public function storedBlobs(string $tenantId): array
    {
        $out = [];
        $seen = [];
        foreach (['tiny_tickets', 'sale_sail', 'doc_drawer'] as $appId) {
            $dir = $this->directory($tenantId, $appId);
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . '/att_*.bin') ?: [] as $path) {
                if (!is_file($path) || isset($seen[$path])) {
                    continue;
                }
                $seen[$path] = true;
                $id = basename($path, '.bin');
                if (preg_match('/^att_[a-f0-9]{16,64}$/', $id) !== 1) {
                    continue;
                }
                $out[] = [
                    'id' => $id,
                    'appId' => $appId,
                    'path' => $path,
                    'sizeBytes' => max(0, (int) @filesize($path)),
                ];
            }
        }
        return $out;
    }

    private function pathFor(string $id, string $tenantId, string $appId = 'tiny_tickets'): string
    {
        if (preg_match('/^att_[a-f0-9]{16,64}$/', $id) !== 1) {
            throw new RuntimeException('Invalid attachment identifier.');
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $tenantId) !== 1) {
            throw new RuntimeException('Invalid tenant identifier.');
        }
        return $this->directory($tenantId, $appId) . '/' . $id . '.bin';
    }

    private function ensureDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create attachment storage directory.');
        }
        $htaccess = $directory . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "# Deny all web access to stored attachments.\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
            @chmod($htaccess, 0660);
        }
    }
}
