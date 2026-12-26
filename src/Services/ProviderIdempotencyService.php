<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\ProviderApiContract;

/**
 * Gateway-level idempotency receipts for mutating provider operations when a
 * caller supplies X-Idempotency-Key. Replays with the same request hash return
 * the stored result; reusing a key for a different payload fails with
 * idempotency_conflict. Provider-managed idempotency operations (for example
 * Skywriter callbacks) opt out and manage their own receipts.
 */
final class ProviderIdempotencyService
{
    public const FILE = 'provider_idempotency.json';
    public const DEFAULT_DOC = ['version' => 1, 'entries' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ?ItsmConfig $itsm = null,
    ) {
    }

    public function requestHash(string $method, string $provider, string $operation, array $params): string
    {
        $clean = [];
        foreach ($params as $key => $value) {
            if (in_array((string) $key, ['_correlationId', '_idempotencyKey'], true)) {
                continue;
            }
            $clean[(string) $key] = $value;
        }
        $clean = self::canonicalise($clean);
        return hash('sha256', strtoupper($method) . '|' . $provider . '|' . $operation . '|' . json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed>|null cached receipt; throws on hash conflict */
    public function lookup(string $tenantId, string $callingApp, string $provider, string $operation, string $idempotencyKey, string $requestHash): ?array
    {
        if ($idempotencyKey === '') {
            return null;
        }
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        foreach (($doc['entries'] ?? []) as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (
                ($entry['callingApp'] ?? '') === $callingApp
                && ($entry['provider'] ?? '') === $provider
                && ($entry['operation'] ?? '') === $operation
                && ($entry['idempotencyKey'] ?? '') === $idempotencyKey
            ) {
                if (!hash_equals((string) ($entry['requestHash'] ?? ''), $requestHash)) {
                    throw new HttpException(409, 'idempotency_conflict', 'This idempotency key was already used with a different request payload.', [
                        'provider' => $provider,
                        'operation' => $operation,
                        'idempotencyKey' => $idempotencyKey,
                    ]);
                }
                return $entry;
            }
        }
        return null;
    }

    /** @param array<string,mixed> $result */
    public function store(
        string $tenantId,
        string $callingApp,
        string $provider,
        string $operation,
        string $idempotencyKey,
        string $requestHash,
        array $result,
        int $status,
    ): void {
        if ($idempotencyKey === '' || $this->store->isReadOnly()) {
            return;
        }
        $max = ProviderApiContract::fromConfig($this->itsm?->get('federation', []) ?? [])['limits']['maxIdempotencyReceiptsPerTenant'];
        $now = Dates::now();
        $entry = [
            'id' => Ids::new('pidem'),
            'tenantId' => $tenantId,
            'callingApp' => $callingApp,
            'provider' => $provider,
            'operation' => $operation,
            'idempotencyKey' => $idempotencyKey,
            'requestHash' => $requestHash,
            'status' => $status,
            'result' => $result,
            'createdAt' => $now,
        ];
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($entry, $max): void {
            $rows = is_array($doc['entries'] ?? null) ? array_values($doc['entries']) : [];
            $rows[] = $entry;
            if (count($rows) > $max) {
                $rows = array_slice($rows, -$max);
            }
            $doc['version'] = 1;
            $doc['entries'] = $rows;
            $doc['updatedAt'] = Dates::now();
        }, self::DEFAULT_DOC);
    }

    private static function canonicalise(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalise($item);
        }
        return $value;
    }
}
