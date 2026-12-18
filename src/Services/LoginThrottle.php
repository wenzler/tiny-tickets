<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Core\HttpException;
use TinyTickets\Contracts\StorageInterface;

/**
 * Small file-backed brute-force throttle for sign-in attempts. After
 * `maxAttempts` failures within `windowSeconds` for one IP + email pair, the
 * pair is blocked for one window. Successful sign-in clears the bucket.
 */
final class LoginThrottle
{
    private const FILE = 'rate_limits.json';
    private const DEFAULT_DOC = ['version' => 1, 'buckets' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly int $maxAttempts = 5,
        private readonly int $windowSeconds = 900,
        private readonly bool $readOnly = false,
    ) {
    }

    public function assertAllowed(string $ip, string $email): void
    {
        $bucket = $this->bucket($ip, $email);
        if ($bucket === null) {
            return;
        }
        $blockedUntil = (int) ($bucket['blockedUntil'] ?? 0);
        if ($blockedUntil > time()) {
            $minutes = (int) ceil(($blockedUntil - time()) / 60);
            throw HttpException::tooMany(
                sprintf('Too many failed sign-in attempts. Try again in about %d minute%s.', $minutes, $minutes === 1 ? '' : 's'),
                'login_throttled'
            );
        }
    }

    public function recordFailure(string $ip, string $email): void
    {
        if ($this->readOnly) {
            return;
        }
        $key = $this->key($ip, $email);
        $now = time();
        $this->store->mutate(self::FILE, function (array &$doc) use ($key, $now): void {
            $doc['buckets'] = $doc['buckets'] ?? [];
            $entry = is_array($doc['buckets'][$key] ?? null) ? $doc['buckets'][$key] : [];
            $attempts = array_values(array_filter(
                array_map('intval', is_array($entry['attempts'] ?? null) ? $entry['attempts'] : []),
                fn (int $timestamp): bool => $timestamp > $now - $this->windowSeconds
            ));
            $attempts[] = $now;
            $blockedUntil = 0;
            if (count($attempts) >= $this->maxAttempts) {
                $blockedUntil = $now + $this->windowSeconds;
                $attempts = [];
            }
            $doc['buckets'][$key] = ['attempts' => $attempts, 'blockedUntil' => $blockedUntil];
        }, self::DEFAULT_DOC);
    }

    public function recordSuccess(string $ip, string $email): void
    {
        if ($this->readOnly) {
            return;
        }
        $key = $this->key($ip, $email);
        $this->store->mutate(self::FILE, static function (array &$doc) use ($key): void {
            unset($doc['buckets'][$key]);
        }, self::DEFAULT_DOC);
    }

    private function bucket(string $ip, string $email): ?array
    {
        $doc = $this->store->read(self::FILE, self::DEFAULT_DOC);
        $bucket = $doc['buckets'][$this->key($ip, $email)] ?? null;
        return is_array($bucket) ? $bucket : null;
    }

    private function key(string $ip, string $email): string
    {
        return hash('sha256', strtolower(trim($ip)) . '|' . strtolower(trim($email)));
    }
}
