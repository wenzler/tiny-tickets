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
    /** @var callable(array<string,mixed>):void|null */
    private $listener = null;

    public function __construct(private readonly TenantStorageRouter $storage)
    {
    }

    /** Register a synchronous observer for newly persisted domain events (e.g. webhook fan-out). */
    public function setEventListener(?callable $listener): void
    {
        $this->listener = $listener;
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function emit(AuthContextDTO $ctx, string $appId, string $type, array $payload = [], ?string $idempotencyKey = null, ?string $correlationId = null): array
    {
        return $this->emitForTenant($ctx->tenant->id, $appId, $type, $payload, $idempotencyKey, $correlationId, $ctx->user->id, $ctx->user->name);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    public function emitForTenant(string $tenantId, string $appId, string $type, array $payload = [], ?string $idempotencyKey = null, ?string $correlationId = null, ?string $actorId = null, ?string $actorName = null, ?array $entity = null, string $privacy = 'internal', ?string $actorType = null, bool $actorless = false, int $version = 1): array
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
        $privacy = in_array($privacy, ['public', 'internal'], true) ? $privacy : 'internal';
        $entity ??= self::deriveEntity($payload);
        $event = null;
        $created = false;
        $resolvedActorType = $actorType ?? ($actorId !== null && $actorId !== '' ? 'user' : 'system');
        $this->storage->mutateTenantApp($tenantId, $appId, self::EVENTS_FILE, static function (array &$doc) use ($tenantId, $appId, $type, $payload, $idempotencyKey, $correlationId, $actorId, $actorName, $entity, $privacy, $resolvedActorType, $actorless, $version, &$event, &$created): void {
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
                'version' => max(1, $version),
                'privacy' => $privacy,
                'payload' => $payload,
                'status' => 'queued',
                'attempts' => 0,
                'idempotencyKey' => $idempotencyKey,
                'correlationId' => $correlationId,
                'actorId' => $actorId,
                'actorName' => $actorName,
                'actor' => array_merge([
                    'id' => $actorId,
                    'name' => $actorName,
                    'type' => $resolvedActorType,
                ], $actorless ? ['actorless' => true] : []),
                'entity' => $entity,
                'occurredAt' => $now,
                'dispatchedAt' => null,
                'deliveredTo' => [],
                'lastError' => null,
            ];
            $items[] = $event;
            $doc['items'] = array_values($items);
            $created = true;
        }, self::DEFAULT_DOC);
        $result = is_array($event) ? $event : [];
        if ($created && is_callable($this->listener)) {
            try {
                ($this->listener)($result);
            } catch (\Throwable $e) {
                // Outbound integration fan-out must never roll back or fail the domain mutation.
                error_log('[tiny-tickets] Domain event listener failed: ' . $e->getMessage());
            }
        }
        return $result;
    }

    /** @param array<string, mixed> $payload @return array{type:string,id:?string,reference:?string} */
    private static function deriveEntity(array $payload): array
    {
        $map = [
            'ticketId' => ['ticket', 'reference'],
            'changeId' => ['change', 'reference'],
            'problemId' => ['problem', 'reference'],
            'serviceRequestId' => ['service_request', 'reference'],
            'knowledgeArticleId' => ['knowledge_article', 'reference'],
            'attachmentId' => ['attachment', 'reference'],
            'releaseId' => ['release', 'reference'],
            'projectId' => ['project', 'reference'],
            'workItemId' => ['work_item', 'reference'],
            'drawerId' => ['drawer', 'reference'],
            'nodeId' => ['drawer_node', 'reference'],
            'leadId' => ['lead', 'reference'],
            'opportunityId' => ['opportunity', 'reference'],
            'offerId' => ['offer', 'reference'],
            'privacyRequestId' => ['privacy_request', 'reference'],
        ];
        foreach ($map as $idKey => [$entityType, $referenceKey]) {
            $id = $payload[$idKey] ?? null;
            if (is_string($id) && $id !== '') {
                $reference = $payload[$referenceKey] ?? null;
                return [
                    'type' => $entityType,
                    'id' => $id,
                    'reference' => is_string($reference) && $reference !== '' ? $reference : null,
                ];
            }
        }
        return ['type' => '', 'id' => null, 'reference' => null];
    }

    /** @return array<int, array<string, mixed>> */
    public function listForTenant(string $tenantId, string $appId): array
    {
        $this->assertAppId($appId);
        $doc = $this->storage->readTenantApp($tenantId, $appId, self::EVENTS_FILE, self::DEFAULT_DOC);
        return array_values(array_filter(is_array($doc['items'] ?? null) ? $doc['items'] : [], 'is_array'));
    }

    /**
     * Dispatch queued events from a producer app's outbox to a consumer
     * handler. The consumer inbox lives in the consumer app's namespace and
     * deduplicates redeliveries by event id. When no consumer is supplied the
     * producer consumes its own events (in-process monolith default).
     *
     * @param callable(array<string, mixed>):mixed $handler
     * @return array{dispatched:int,skipped:int,failed:int,events:array<int,array<string,mixed>>}
     */
    public function dispatch(string $tenantId, string $producerApp, callable $handler, int $limit = 50, ?string $consumerApp = null): array
    {
        $this->assertAppId($producerApp);
        $consumer = $consumerApp === null || $consumerApp === '' ? $producerApp : $consumerApp;
        $this->assertAppId($consumer);
        $limit = max(1, min(500, $limit));
        $inboxDoc = $this->storage->readTenantApp($tenantId, $consumer, self::INBOX_FILE, self::DEFAULT_DOC);
        $seen = [];
        foreach ((is_array($inboxDoc['items'] ?? null) ? $inboxDoc['items'] : []) as $row) {
            if (is_array($row) && is_string($row['eventId'] ?? null)) {
                $seen[$row['eventId']] = true;
            }
        }
        $events = $this->listForTenant($tenantId, $producerApp);
        $summary = ['dispatched' => 0, 'skipped' => 0, 'failed' => 0, 'events' => []];
        $processed = [];
        $touched = false;
        foreach ($events as $index => $event) {
            if (count($processed) >= $limit) {
                break;
            }
            $eventId = (string) ($event['id'] ?? '');
            if ($eventId === '') {
                continue;
            }
            $deliveredTo = is_array($events[$index]['deliveredTo'] ?? null) ? $events[$index]['deliveredTo'] : [];
            $status = (string) ($event['status'] ?? 'queued');
            if (isset($seen[$eventId])) {
                if (in_array($consumer, $deliveredTo, true) && $status !== 'queued') {
                    continue;
                }
                $events[$index]['status'] = 'dispatched';
                $events[$index]['dispatchedAt'] = $events[$index]['dispatchedAt'] ?? Dates::now();
                if (!in_array($consumer, $deliveredTo, true)) {
                    $deliveredTo[] = $consumer;
                }
                $events[$index]['deliveredTo'] = array_values(array_unique($deliveredTo));
                $summary['skipped']++;
                $touched = true;
                continue;
            }
            if (in_array($consumer, $deliveredTo, true)) {
                continue;
            }
            if (!in_array($status, ['queued', 'dispatched'], true)) {
                continue;
            }
            try {
                $handler($event);
                $events[$index]['status'] = 'dispatched';
                $events[$index]['attempts'] = (int) ($events[$index]['attempts'] ?? 0) + 1;
                $events[$index]['dispatchedAt'] = Dates::now();
                $events[$index]['lastError'] = null;
                if (!isset($events[$index]['deliveredTo'])) {
                    $events[$index]['deliveredTo'] = [];
                }
                if (is_array($events[$index]['deliveredTo']) && !in_array($consumer, $events[$index]['deliveredTo'], true)) {
                    $events[$index]['deliveredTo'][] = $consumer;
                }
                $seen[$eventId] = true;
                $processed[] = [
                    'eventId' => $eventId,
                    'producerApp' => $producerApp,
                    'consumerApp' => $consumer,
                    'type' => (string) ($event['type'] ?? ''),
                    'processedAt' => Dates::now(),
                    'appId' => $producerApp,
                ];
                $summary['dispatched']++;
                $touched = true;
            } catch (\Throwable $e) {
                $events[$index]['status'] = 'failed';
                $events[$index]['attempts'] = (int) ($events[$index]['attempts'] ?? 0) + 1;
                $events[$index]['lastError'] = JobService::sanitizeError($e->getMessage() !== '' ? $e->getMessage() : get_class($e));
                $summary['failed']++;
                $touched = true;
            }
            $summary['events'][] = $events[$index];
        }
        if ($touched) {
            $this->storage->mutateTenantApp($tenantId, $producerApp, self::EVENTS_FILE, static function (array &$doc) use ($events): void {
                $doc['version'] = 1;
                $doc['items'] = array_values($events);
            }, self::DEFAULT_DOC);
        }
        if ($processed !== []) {
            $this->storage->mutateTenantApp($tenantId, $consumer, self::INBOX_FILE, static function (array &$doc) use ($processed): void {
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

    /**
     * Deliver producer-app events into an explicit consumer app inbox.
     *
     * @param callable(array<string, mixed>):mixed $handler
     * @return array{dispatched:int,skipped:int,failed:int,events:array<int,array<string,mixed>>}
     */
    public function dispatchTo(string $tenantId, string $producerApp, string $consumerApp, callable $handler, int $limit = 50): array
    {
        return $this->dispatch($tenantId, $producerApp, $handler, $limit, $consumerApp);
    }

    /** @return array<int, array<string, mixed>> */
    public function listInbox(string $tenantId, string $consumerApp): array
    {
        $this->assertAppId($consumerApp);
        $doc = $this->storage->readTenantApp($tenantId, $consumerApp, self::INBOX_FILE, self::DEFAULT_DOC);
        return array_values(array_filter(is_array($doc['items'] ?? null) ? $doc['items'] : [], 'is_array'));
    }

    private function assertAppId(string $appId): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $appId) !== 1) {
            throw HttpException::validation(['appId' => 'Select a valid app.']);
        }
    }
}
