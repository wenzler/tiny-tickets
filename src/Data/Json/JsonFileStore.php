<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use RuntimeException;

/**
 * Low-level document store for JSON files.
 *
 * Every file is guarded by a sibling `.lock` file. Reads take a shared lock,
 * writes take an exclusive lock, mutate a fresh copy of the document, and
 * atomically replace the file with rename(). This keeps concurrent PHP
 * requests from corrupting JSON documents or losing updates inside one file.
 * The store knows nothing about tickets or users: repositories own the shape.
 */
final class JsonFileStore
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

    /**
     * Read and decode a JSON document.
     *
     * @param array<string, mixed> $default returned when the file does not exist
     * @return array<string, mixed>
     */
    public function read(string $file, array $default = []): array
    {
        $path = $this->path($file);
        if ($this->readOnly) {
            if (!is_file($path)) {
                return $default;
            }
            $raw = @file_get_contents($path);
            if ($raw === false) {
                throw new RuntimeException('Unable to read data file: ' . $file);
            }
            return $this->decode($raw, $file, $default);
        }
        $lock = $this->openLock($path);
        if ($lock === null) {
            return $default;
        }
        try {
            if (!flock($lock, LOCK_SH)) {
                throw new RuntimeException('Unable to lock data file: ' . $file);
            }
            if (!is_file($path)) {
                return $default;
            }
            $raw = file_get_contents($path);
            if ($raw === false) {
                throw new RuntimeException('Unable to read data file: ' . $file);
            }
            return $this->decode($raw, $file, $default);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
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
