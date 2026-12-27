<?php
declare(strict_types=1);
namespace TinyTickets\Support;

use RuntimeException;
use TinyTickets\Contracts\StorageInterface;

/** Content-addressed blob store for Doc Drawer files and inline images. */
final class DrawerStorage
{
    public function __construct(
        private readonly StorageInterface $store,
        private readonly ?string $sharedRoot = null,
    ) {
    }

    public function write(string $tenantId, string $sha256, string $bytes): void
    {
        if (preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1) {
            throw new RuntimeException('Invalid drawer blob hash.');
        }
        $dir = $this->directory($tenantId);
        $this->ensureDirectory($dir);
        $path = $dir . '/' . $sha256 . '.bin';
        if (is_file($path) && @filesize($path) === strlen($bytes)) {
            return;
        }
        $tmp = $path . '.tmp-' . bin2hex(random_bytes(6));
        $written = @file_put_contents($tmp, $bytes, LOCK_EX);
        if ($written === false || $written !== strlen($bytes)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to store drawer file.');
        }
        @chmod($tmp, 0660);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new RuntimeException('Unable to finalise drawer file storage.');
        }
        @chmod($path, 0660);
    }

    public function read(string $tenantId, string $sha256): ?string
    {
        if (preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1) {
            return null;
        }
        $path = $this->directory($tenantId) . '/' . $sha256 . '.bin';
        if (!is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path);
        return $bytes === false ? null : $bytes;
    }

    public function exists(string $tenantId, string $sha256): bool
    {
        if (preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1) {
            return false;
        }
        return is_file($this->directory($tenantId) . '/' . $sha256 . '.bin');
    }

    public function delete(string $tenantId, string $sha256): void
    {
        if (preg_match('/^[a-f0-9]{64}$/', $sha256) !== 1) {
            return;
        }
        $path = $this->directory($tenantId) . '/' . $sha256 . '.bin';
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function directory(string $tenantId): string
    {
        if (is_string($this->sharedRoot) && trim($this->sharedRoot) !== '') {
            return rtrim(trim($this->sharedRoot), '/') . '/drawer_blobs/' . $tenantId;
        }
        $base = method_exists($this->store, 'tenantBlobDirectory') ? $this->store->tenantBlobDirectory($tenantId, 'doc_drawer') : $this->store->tenantDirectory($tenantId);
        return rtrim($base, '/') . '/drawer_blobs';
    }

    /** Remove all shared drawer blobs for a tenant (cascade deletion). */
    public function purgeTenant(string $tenantId): int
    {
        if (!is_string($this->sharedRoot) || trim($this->sharedRoot) === '') {
            return 0;
        }
        $dir = rtrim(trim($this->sharedRoot), '/') . '/drawer_blobs/' . $tenantId;
        if (!is_dir($dir)) {
            return 0;
        }
        $count = 0;
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..' && is_file($dir . '/' . $entry) && @unlink($dir . '/' . $entry)) {
                $count++;
            }
        }
        @rmdir($dir);
        return $count;
    }

    private function ensureDirectory(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0770, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create drawer storage directory.');
        }
        $htaccess = $dir . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "# Deny all web access to stored Doc Drawer files.\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
            @chmod($htaccess, 0660);
        }
    }
}
