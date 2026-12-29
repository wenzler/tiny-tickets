<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Core\HttpException;

/** Tenant-scoped idempotency receipts for mutating AppModel method requests. */
final class AppModelIdempotencyService
{
    private const FILE = 'appmodel_idempotency.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];
    private const MAX_ITEMS = 500;

    public function __construct(private readonly StorageInterface $store)
    {
    }

    /** @return array{status:int,body:mixed}|null */
    public function lookup(string $tenantId, string $scope, string $idempotencyKey, string $requestHash): ?array
    {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '') {
            return null;
        }
        $this->assertKey($idempotencyKey);
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        foreach (is_array($doc['items'] ?? null) ? $doc['items'] : [] as $row) {
            if (!is_array($row) || ($row['scope'] ?? '') !== $scope || ($row['idempotencyKey'] ?? '') !== $idempotencyKey) {
                continue;
            }
            if (($row['requestHash'] ?? '') !== $requestHash) {
                throw HttpException::conflict('This idempotency key was already used with a different request payload.', 'idempotency_conflict', [
                    'idempotencyKey' => $idempotencyKey,
                ]);
            }
            $response = is_array($row['response'] ?? null) ? $row['response'] : [];
            return [
                'status' => (int) ($response['status'] ?? 200),
                'body' => $response['body'] ?? null,
            ];
        }
        return null;
    }

    /** @param array{status:int,body:mixed} $response */
    public function remember(string $tenantId, string $scope, string $idempotencyKey, string $requestHash, array $response): void
    {
        $idempotencyKey = trim($idempotencyKey);
        if ($idempotencyKey === '' || $this->store->isReadOnly()) {
            return;
        }
        $this->assertKey($idempotencyKey);
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($scope, $idempotencyKey, $requestHash, $response): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($items as $index => $row) {
                if (is_array($row) && ($row['scope'] ?? '') === $scope && ($row['idempotencyKey'] ?? '') === $idempotencyKey) {
                    $items[$index] = [
                        'scope' => $scope,
                        'idempotencyKey' => $idempotencyKey,
                        'requestHash' => $requestHash,
                        'response' => $response,
                    ];
                    $doc['items'] = array_values($items);
                    return;
                }
            }
            $items[] = [
                'scope' => $scope,
                'idempotencyKey' => $idempotencyKey,
                'requestHash' => $requestHash,
                'response' => $response,
            ];
            if (count($items) > self::MAX_ITEMS) {
                $items = array_slice($items, -self::MAX_ITEMS);
            }
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
    }

    private function assertKey(string $key): void
    {
        if (strlen($key) > 200 || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
            throw HttpException::validation(['idempotencyKey' => 'Idempotency key must be a single line of 200 characters or fewer.']);
        }
    }
}
