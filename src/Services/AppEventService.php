<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Core\HttpException;
use TinyTickets\Data\Tenant\TenantStorageRouter;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/**
 * Tenant-scoped app event outbox/inbox. Domain changes append an event in the
 * owning app namespace; a local dispatcher (monolith) or external bus adapter
 * (split deployment) delivers it to consumers with inbox deduplication.
 */
final class AppEventService
{
    private const EVENTS_FILE = 'events.json';
    private const INBOX_FILE = 'event_inbox.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly TenantStorageRouter $storage)
    {
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function emit(AuthContextDTO $ctx, string $appId, string $type, array $payload = [], ?string $idempotencyKey = null, ?string $correlationId = null): array
    {
        return $this->emitForTenant($ctx->tenant->id, $appId, $type, $payload, $idempotencyKey, $correlationId, $ctx->user->id);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function emitForTenant(string $tenantId, string $appId, string $type, array $payload = [], ?string $idempotencyKey = null, ?string $correlationId = null, ?string $actorId = null): array
    {
        $this->assertAppId($appId);
        $type = trim($type);
        if ($type === '' || preg_match('/^[a-z0-9][a-z0-9_.:-]{0,99}$/', $type) !== 1) {
            throw HttpException::validation(['type' => 'Enter a valid event type (letters, digits, _ . : -; maximum 100 characters).']);
        }
        $idempotencyKey = $idempotencyKey !== null ? trim($idempotencyKey) : null;
        if ($idempotencyKey !== null && (strlen($idempotencyKey) > 200 || preg_match('/[\x00-\x1F\x7F]/', $idempotencyKey) === 1)) {
            throw HttpException::validation(['idempotencyKey' => 'Idempotency key must be a single line of 200 characters or fewer.']);
        }
        $payload = JobService::sanitizePayload($payload);
        $event = null;
        $this->storage->mutateTenantApp($tenantId, $appId, self::EVENTS_FILE, static function (array &$doc) use ($tenantId, $appId, $type, $payload, $idempotencyKey, $correlationId, $actorId, &$event): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                foreach ($items as $row) {
                    if (is_array($row) && ($row['idempotencyKey'] ?? null) === $idempotencyKey) {
                        $event = $row;
                        return;
                    }
                }
            }
            $now = Dates::now();
            $event = [
                'id' => Ids::new('evt'),
                'tenantId' => $tenantId,
                'appId' => $appId,
                'type' => $type,
                'payload' => $payload,
                'status' => 'queued',
                'attempts' => 0,
                'idempotencyKey' => $idempotencyKey,
                'correlationId' => $correlationId,
                'actorId' => $actorId,
                'occurredAt' => $now,
                'dispatchedAt' => null,
                'lastError' => null,
            ];
            $items[] = $event;
            $doc['items'] = array_values($items);
        }, self::DEFAULT_DOC);
        return is_array($event) ? $event : [];
    }

    /** @return array<int, array<string, mixed>> */
    public function listForTenant(string $tenantId, string $appId): array
    {
        $this->assertAppId($appId);
        $doc = $this->storage->readTenantApp($tenantId, $appId, self::EVENTS_FILE, self::DEFAULT_DOC);
        return array_values(array_filter(is_array($doc['items'] ?? null) ? $doc['items'] : [], 'is_array'));
    }

    /**
     * Dispatch queued events to a handler with inbox deduplication.
     *
     * @param callable(array<string, mixed>):mixed $handler
     * @return array{dispatched:int,skipped:int,failed:int,events:array<int,array<string,mixed>>}
     */
    public function dispatch(string $tenantId, string $appId, callable $handler, int $limit = 50): array
    {
        $this->assertAppId($appId);
        $limit = max(1, min(500, $limit));
        $inboxDoc = $this->storage->readTenantApp($tenantId, $appId, self::INBOX_FILE, self::DEFAULT_DOC);
        $seen = [];
        foreach ((is_array($inboxDoc['items'] ?? null) ? $inboxDoc['items'] : []) as $row) {
            if (is_array($row) && is_string($row['eventId'] ?? null)) {
                $seen[$row['eventId']] = true;
            }
        }
        $events = $this->listForTenant($tenantId, $appId);
        $summary = ['dispatched' => 0, 'skipped' => 0, 'failed' => 0, 'events' => []];
        $processed = [];
        foreach ($events as $index => $event) {
            if (count($processed) >= $limit) {
                break;
            }
            if (($event['status'] ?? 'queued') !== 'queued') {
                continue;
            }
            $eventId = (string) ($event['id'] ?? '');
            if ($eventId === '') {
                continue;
            }
            if (isset($seen[$eventId])) {
                $events[$index]['status'] = 'dispatched';
                $events[$index]['dispatchedAt'] = $events[$index]['dispatchedAt'] ?? Dates::now();
                $summary['skipped']++;
                continue;
            }
            try {
                $handler($event);
                $events[$index]['status'] = 'dispatched';
                $events[$index]['attempts'] = (int) ($events[$index]['attempts'] ?? 0) + 1;
                $events[$index]['dispatchedAt'] = Dates::now();
                $events[$index]['lastError'] = null;
                $seen[$eventId] = true;
                $processed[] = ['eventId' => $eventId, 'processedAt' => Dates::now(), 'appId' => $appId];
                $summary['dispatched']++;
            } catch (\Throwable $e) {
                $events[$index]['status'] = 'failed';
                $events[$index]['attempts'] = (int) ($events[$index]['attempts'] ?? 0) + 1;
                $events[$index]['lastError'] = JobService::sanitizeError($e->getMessage() !== '' ? $e->getMessage() : get_class($e));
                $summary['failed']++;
            }
            $summary['events'][] = $events[$index];
        }
        if ($summary['dispatched'] > 0 || $summary['failed'] > 0) {
            $this->storage->mutateTenantApp($tenantId, $appId, self::EVENTS_FILE, static function (array &$doc) use ($events): void {
                $doc['version'] = 1;
                $doc['items'] = array_values($events);
            }, self::DEFAULT_DOC);
        }
        if ($processed !== []) {
            $this->storage->mutateTenantApp($tenantId, $appId, self::INBOX_FILE, static function (array &$doc) use ($processed): void {
                $doc['version'] = 1;
                $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
                foreach ($processed as $row) {
                    $items[] = $row;
                }
                $doc['items'] = array_slice(array_values($items), -2000);
            }, self::DEFAULT_DOC);
        }
        return $summary;
    }

    private function assertAppId(string $appId): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $appId) !== 1) {
            throw HttpException::validation(['appId' => 'Select a valid app.']);
        }
    }
}
