<?php
declare(strict_types=1);
namespace TinyTickets\Support;

use RuntimeException;

/**
 * Content-addressed-agnostic binary store for attachments under the data
 * directory (outside public/). Files are stored under random attachment ids
 * with no user-controlled path component or extension; metadata lives in
 * attachments.json. Access is only possible through authenticated service
 * methods.
 */
final class AttachmentStorage
{
    private string $directory;

    public function __construct(string $dataDirectory)
    {
        $this->directory = rtrim($dataDirectory, '/') . '/attachments';
    }

    public function directory(): string
    {
        return $this->directory;
    }

    public function write(string $id, string $bytes): void
    {
        $path = $this->pathFor($id);
        $this->ensureDirectory();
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

    public function read(string $id): ?string
    {
        $path = $this->pathFor($id);
        if (!is_file($path)) {
            return null;
        }
        $bytes = @file_get_contents($path);
        return $bytes === false ? null : $bytes;
    }

    public function exists(string $id): bool
    {
        return is_file($this->pathFor($id));
    }

    public function delete(string $id): void
    {
        $path = $this->pathFor($id);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    private function pathFor(string $id): string
    {
        if (preg_match('/^att_[a-f0-9]{16,64}$/', $id) !== 1) {
            throw new RuntimeException('Invalid attachment identifier.');
        }
        return rtrim($this->directory, '/') . '/' . $id . '.bin';
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0770, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Unable to create attachment storage directory.');
        }
        $htaccess = $this->directory . '/.htaccess';
        if (!is_file($htaccess)) {
            @file_put_contents($htaccess, "# Deny all web access to stored attachments.\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
            @chmod($htaccess, 0660);
        }
    }
}
