<?php

declare(strict_types=1);

namespace TinyTickets\Core;

use TinyTickets\Contracts\StorageInterface;

/**
 * PHP session save handler backed by a shared StorageInterface document
 * (PostgreSQL control-plane store in HA deployments). Sessions contain only
 * the existing authenticated-user/tenant/CSRF fields, so multiple web nodes
 * behind a load balancer share login state and revocation without node-local
 * session files.
 */
final class SharedSessionHandler implements \SessionHandlerInterface, \SessionIdInterface
{
    private const FILE = 'shared_sessions.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];
    private const MAX_SESSIONS = 10000;

    public function __construct(
        private readonly StorageInterface $store,
        private readonly int $lifetimeSeconds = 43200,
    ) {
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function read(string $id): string|false
    {
        $id = trim($id);
        if ($id === '') {
            return '';
        }
        $doc = $this->store->read(self::FILE, self::DEFAULT_DOC);
        $record = $this->find($doc, $id);
        if ($record === null) {
            return '';
        }
        if ((int) ($record['expiresTs'] ?? 0) < time()) {
            $this->destroy($id);
            return '';
        }
        $raw = base64_decode((string) ($record['data'] ?? ''), true);
        return $raw === false ? '' : $raw;
    }

    public function write(string $id, string $data): bool
    {
        $id = trim($id);
        if ($id === '' || preg_match('/^[A-Za-z0-9,-]{1,128}$/', $id) !== 1) {
            return false;
        }
        $now = time();
        $record = [
            'id' => $id,
            'data' => base64_encode($data),
            'updatedAt' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'updatedTs' => $now,
            'expiresTs' => $now + max(60, $this->lifetimeSeconds),
        ];
        $this->store->mutate(self::FILE, static function (array &$doc) use ($record, $now): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $kept = [];
            foreach ($items as $item) {
                if (!is_array($item) || (int) ($item['expiresTs'] ?? 0) < $now) {
                    continue;
                }
                if (($item['id'] ?? null) === $record['id']) {
                    continue;
                }
                $kept[] = $item;
            }
            $kept[] = $record;
            if (count($kept) > self::MAX_SESSIONS) {
                usort($kept, static fn (array $a, array $b): int => (int) ($a['updatedTs'] ?? 0) <=> (int) ($b['updatedTs'] ?? 0));
                $kept = array_slice($kept, -self::MAX_SESSIONS);
            }
            $doc['items'] = array_values($kept);
        }, self::DEFAULT_DOC);
        return true;
    }

    public function destroy(string $id): bool
    {
        $this->store->mutate(self::FILE, static function (array &$doc) use ($id): void {
            $doc['items'] = array_values(array_filter(
                is_array($doc['items'] ?? null) ? $doc['items'] : [],
                static fn (mixed $item): bool => !(is_array($item) && ($item['id'] ?? null) === $id)
            ));
        }, self::DEFAULT_DOC);
        return true;
    }

    public function gc(int $max_lifetime): int|false
    {
        $cutoff = time() - max(60, $max_lifetime);
        $removed = 0;
        $this->store->mutate(self::FILE, static function (array &$doc) use ($cutoff, &$removed): void {
            $kept = [];
            foreach (is_array($doc['items'] ?? null) ? $doc['items'] : [] as $item) {
                if (is_array($item) && (int) ($item['expiresTs'] ?? 0) >= $cutoff) {
                    $kept[] = $item;
                } else {
                    $removed++;
                }
            }
            $doc['items'] = array_values($kept);
        }, self::DEFAULT_DOC);
        return $removed;
    }

    public function create_sid(): string
    {
        return 'sid-' . bin2hex(random_bytes(32));
    }

    public function validateId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9,-]{1,128}$/', $id) === 1;
    }

    /** @param array<string, mixed> $doc @return array<string, mixed>|null */
    private function find(array $doc, string $id): ?array
    {
        foreach (($doc['items'] ?? []) as $item) {
            if (is_array($item) && ($item['id'] ?? null) === $id) {
                return $item;
            }
        }
        return null;
    }
}
