<?php
declare(strict_types=1);
namespace TinyTickets\Support;

use RuntimeException;
use TinyTickets\Contracts\StorageInterface;

/**
 * Binary attachment store. Blobs always live under the owning tenant's blob
 * directory (`tenantStore->tenantBlobDirectory($tenantId)/attachments`); there
 * is no shared/global attachment directory in the tenant-isolated architecture.
 */
final class AttachmentStorage
{
    public function __construct(
        private readonly string $dataDirectory,
        private readonly StorageInterface $tenantStore,
    ) {
    }

    public function directory(string $tenantId): string
    {
        if (!method_exists($this->tenantStore, 'tenantBlobDirectory')) {
            throw new RuntimeException('Tenant blob directory provider is not configured.');
        }
        return rtrim((string) $this->tenantStore->tenantBlobDirectory($tenantId), '/') . '/attachments';
    }

    public function write(string $id, string $bytes, string $tenantId): void
    {
        $path = $this->pathFor($id, $tenantId);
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

    public function read(string $id, string $tenantId): ?string
    {
        $path = $this->pathFor($id, $tenantId);
        if (!is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path);
        return $bytes === false ? null : $bytes;
    }

    public function exists(string $id, string $tenantId): bool
    {
        return is_file($this->pathFor($id, $tenantId));
    }

    public function delete(string $id, string $tenantId): void
    {
        $path = $this->pathFor($id, $tenantId);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function pathFor(string $id, string $tenantId): string
    {
        if (preg_match('/^att_[a-f0-9]{16,64}$/', $id) !== 1) {
            throw new RuntimeException('Invalid attachment identifier.');
        }
        if (preg_match('/^[A-Za-z0-9_-]{1,80}$/', $tenantId) !== 1) {
            throw new RuntimeException('Invalid tenant identifier.');
        }
        return $this->directory($tenantId) . '/' . $id . '.bin';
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
