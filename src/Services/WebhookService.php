<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\JobDTO;
use TinyTickets\Dto\WebhookDeliveryDTO;
use TinyTickets\Dto\WebhookEventDTO;
use TinyTickets\Dto\WebhookSubscriptionDTO;
use TinyTickets\Support\Crypto;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/**
 * Tenant-scoped outbound webhook subscriptions and signed domain event delivery.
 *
 * Emitted domain events are persisted in tenant event storage, matched against
 * active subscriptions and queued on the durable job queue. Actual HTTP calls
 * happen only in the CLI worker (`bin/job-worker`), never on the request path.
 * Signing secrets are AES-256-GCM encrypted at rest and never returned by the API.
 */
final class WebhookService
{
    public const SUBSCRIPTIONS_FILE = 'webhook_subscriptions.json';
    public const EVENTS_FILE = 'webhook_events.json';
    public const DELIVERIES_FILE = 'webhook_deliveries.json';
    public const JOB_TYPE = 'webhook.deliver';
    public const DELIVERY_MAX_ATTEMPTS = 5;
    public const SIGNATURE_SCHEMA = 'tiny-tickets.event.v1';

    private const DEFAULT_EVENTS = [
        ['id' => 'ticket.created', 'category' => 'tickets'],
        ['id' => 'ticket.updated', 'category' => 'tickets'],
        ['id' => 'ticket.status_changed', 'category' => 'tickets'],
        ['id' => 'ticket.closed', 'category' => 'tickets'],
        ['id' => 'ticket.comment_added', 'category' => 'tickets'],
        ['id' => 'ticket.feedback_received', 'category' => 'tickets'],
        ['id' => 'change.created', 'category' => 'changes'],
        ['id' => 'change.submitted', 'category' => 'changes'],
        ['id' => 'change.approved', 'category' => 'changes'],
        ['id' => 'change.in_progress', 'category' => 'changes'],
        ['id' => 'change.completed', 'category' => 'changes'],
        ['id' => 'change.failed', 'category' => 'changes'],
        ['id' => 'service_request.created', 'category' => 'service_requests'],
        ['id' => 'problem.created', 'category' => 'problems'],
        ['id' => 'knowledge.published', 'category' => 'knowledge'],
    ];

    /** @var array<string, mixed> */
    private array $settings;
    /** @var array<string, true> */
    private array $catalog = [];
    private readonly HttpTransportInterface $transport;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly StorageInterface $store,
        private readonly UserRepositoryInterface $users,
        private ?JobService $jobs = null,
        ?HttpTransportInterface $transport = null,
        private readonly ?AuthorizationService $authorization = null,
        array $config = [],
        private readonly bool $allowPrivateHosts = false,
    ) {
        $this->transport = $transport ?? new \TinyTickets\Support\StreamHttpTransport(
            max(1, min(60, (int) ($config['timeoutSeconds'] ?? 5))),
            max(1024, min(1_048_576, (int) ($config['maxResponseBytes'] ?? 65536)))
        );
        $this->settings = array_merge([
            'replayWindowSeconds' => 300,
            'timeoutSeconds' => 5,
            'maxResponseBytes' => 65536,
            'maxSubscriptions' => 100,
            'maxEvents' => 5000,
            'maxDeliveries' => 10000,
            'events' => self::DEFAULT_EVENTS,
        ], $config);
        foreach ($this->settings['events'] as $entry) {
            $id = is_array($entry) ? (string) ($entry['id'] ?? '') : (string) $entry;
            if ($id !== '') {
                $this->catalog[$id] = true;
            }
        }
    }

    public function setJobService(JobService $jobs): void
    {
        $this->jobs = $jobs;
    }

    /** @return array<int, array{id:string,category:string}> */
    public function eventCatalog(): array
    {
        $rows = [];
        foreach (($this->settings['events'] ?? []) as $entry) {
            $id = is_array($entry) ? (string) ($entry['id'] ?? '') : (string) $entry;
            if ($id === '') {
                continue;
            }
            $rows[] = ['id' => $id, 'category' => is_array($entry) ? (string) ($entry['category'] ?? 'other') : 'other'];
        }
        return $rows;
    }

    /** @return string[] */
    public function eventTypes(): array
    {
        return array_keys($this->catalog);
    }

    /** @return array<string, int|string> */
    public function protocolSettings(): array
    {
        return [
            'signatureAlgorithm' => 'HMAC-SHA256',
            'signatureHeader' => 'X-TinyTickets-Signature',
            'timestampHeader' => 'X-TinyTickets-Timestamp',
            'replayWindowSeconds' => (int) ($this->settings['replayWindowSeconds'] ?? 300),
            'maxSubscriptions' => (int) ($this->settings['maxSubscriptions'] ?? 100),
            'maxResponseBytes' => (int) ($this->settings['maxResponseBytes'] ?? 65536),
        ];
    }

    /** @return array<string, mixed> */
    public function overview(AuthContextDTO $ctx): array
    {
        $this->requireSubscription($ctx, 'read');
        $deliveries = $this->listDeliveries($ctx, ['limit' => 25]);
        return [
            'subscriptions' => $this->listSubscriptions($ctx),
            'events' => $this->eventCatalog(),
            'deliveries' => $deliveries['items'],
            'deliveryTotal' => $deliveries['total'],
            'protocol' => $this->protocolSettings(),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function listSubscriptions(AuthContextDTO $ctx): array
    {
        $this->requireSubscription($ctx, 'read');
        $rows = array_map(
            static fn (WebhookSubscriptionDTO $s): array => $s->toPublic(),
            $this->readSubscriptions($ctx->tenant->id)
        );
        usort($rows, static fn (array $a, array $b): int => strcmp((string) $a['createdAt'], (string) $b['createdAt']) ?: strcmp((string) $a['id'], (string) $b['id']));
        return $rows;
    }

    /** @return array<string, mixed> */
    public function showSubscription(AuthContextDTO $ctx, string $id): array
    {
        $this->requireSubscription($ctx, 'read');
        return $this->findSubscriptionOrFail($ctx->tenant->id, $id)->toPublic();
    }

    /** @return array<string, mixed> */
    public function createSubscription(AuthContextDTO $ctx, array $input): array
    {
        $this->requireSubscription($ctx, 'create');
        $existing = $this->readSubscriptions($ctx->tenant->id);
        $max = max(1, (int) ($this->settings['maxSubscriptions'] ?? 100));
        if (count($existing) >= $max) {
            throw HttpException::conflict(sprintf('This tenant has reached its limit of %d webhook subscriptions.', $max), 'webhook_limit_reached');
        }
        $errors = [];
        $name = Input::str($input, 'name', '') ?? '';
        if (mb_strlen($name) < 1 || mb_strlen($name) > 100) {
            $errors['name'] = 'Enter a subscription name between 1 and 100 characters.';
        }
        $url = trim((string) ($input['url'] ?? ''));
        $this->validateUrl($url, $errors, 'url');
        $secret = (string) ($input['secret'] ?? '');
        $this->validateSecret($secret, $errors, true);
        $eventTypes = $this->validateEventTypes($input['eventTypes'] ?? null, $errors);
        $headers = $this->validateHeaders($input['headers'] ?? [], $errors);
        $description = Input::str($input, 'description', '') ?? '';
        if (mb_strlen($description) > 500) {
            $errors['description'] = 'Description must be 500 characters or fewer.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $subscription = new WebhookSubscriptionDTO(
            id: Ids::new('whk'),
            tenantId: $ctx->tenant->id,
            name: $name,
            url: $url,
            secretEncrypted: Crypto::encrypt($secret, $this->users->appSecret()),
            eventTypes: $eventTypes,
            active: Input::bool($input['active'] ?? true, true),
            headers: $headers,
            description: $description,
            lastDelivery: null,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->saveSubscription($subscription);
        return $subscription->toPublic();
    }

    /** @return array<string, mixed> */
    public function updateSubscription(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireSubscription($ctx, 'update');
        $subscription = $this->findSubscriptionOrFail($ctx->tenant->id, $id);
        $errors = [];
        if (array_key_exists('name', $input)) {
            $name = trim((string) ($input['name'] ?? ''));
            if (mb_strlen($name) < 1 || mb_strlen($name) > 100) {
                $errors['name'] = 'Enter a subscription name between 1 and 100 characters.';
            } else {
                $subscription->name = $name;
            }
        }
        if (array_key_exists('url', $input)) {
            $url = trim((string) ($input['url'] ?? ''));
            $this->validateUrl($url, $errors, 'url');
            if (!isset($errors['url'])) {
                $subscription->url = $url;
            }
        }
        if (array_key_exists('eventTypes', $input)) {
            $eventTypes = $this->validateEventTypes($input['eventTypes'], $errors);
            if (!isset($errors['eventTypes'])) {
                $subscription->eventTypes = $eventTypes;
            }
        }
        if (array_key_exists('headers', $input)) {
            $headers = $this->validateHeaders($input['headers'], $errors);
            if (!isset($errors['headers'])) {
                $subscription->headers = $headers;
            }
        }
        if (array_key_exists('description', $input)) {
            $description = trim((string) ($input['description'] ?? ''));
            if (mb_strlen($description) > 500) {
                $errors['description'] = 'Description must be 500 characters or fewer.';
            } else {
                $subscription->description = $description;
            }
        }
        if (array_key_exists('active', $input)) {
            $subscription->active = Input::bool($input['active'], $subscription->active);
        }
        $secretInput = array_key_exists('secret', $input) ? (string) ($input['secret'] ?? '') : '';
        if ($secretInput !== '') {
            $this->validateSecret($secretInput, $errors, true);
            if (!isset($errors['secret'])) {
                $subscription->secretEncrypted = Crypto::encrypt($secretInput, $this->users->appSecret());
            }
        }
        if ($subscription->active && $subscription->secretEncrypted === '') {
            $errors['secret'] = 'Set a signing secret before activating this subscription.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $subscription->updatedAt = Dates::now();
        $this->saveSubscription($subscription);
        return $subscription->toPublic();
    }

    /** @return array<string, mixed> */
    public function deleteSubscription(AuthContextDTO $ctx, string $id): array
    {
        $this->requireSubscription($ctx, 'delete');
        $subscription = $this->findSubscriptionOrFail($ctx->tenant->id, $id);
        $this->store->mutateTenant($ctx->tenant->id, self::SUBSCRIPTIONS_FILE, static function (array &$doc) use ($id): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter(
                $items,
                static fn ($row): bool => !is_array($row) || (string) ($row['id'] ?? '') !== $id
            ));
        }, ['version' => 1, 'items' => []]);
        return ['deleted' => true, 'id' => $subscription->id];
    }

    /** @return array<string, mixed> */
    public function testPing(AuthContextDTO $ctx, string $id): array
    {
        $this->requireSubscription($ctx, 'test');
        $subscription = $this->findSubscriptionOrFail($ctx->tenant->id, $id);
        if ($subscription->secretEncrypted === '') {
            throw HttpException::conflict('Configure a signing secret before sending a test delivery.', 'webhook_secret_missing');
        }
        $now = Dates::now();
        $event = new WebhookEventDTO(
            id: Ids::new('evt'),
            tenantId: $ctx->tenant->id,
            appId: 'webhooks',
            type: 'webhook.test',
            version: 1,
            privacy: 'internal',
            occurredAt: $now,
            actor: ['id' => $ctx->user->id, 'name' => $ctx->user->name, 'type' => 'user'],
            entity: ['type' => 'webhook_subscription', 'id' => $subscription->id, 'reference' => $subscription->name],
            payload: ['subscriptionId' => $subscription->id, 'subscriptionName' => $subscription->name, 'message' => 'Tiny Tickets webhook test ping'],
            correlationId: null,
            idempotencyKey: null,
            createdAt: $now,
        );
        $this->storeEvent($event);
        $delivery = $this->createDelivery($subscription, $event);
        return ['delivery' => $delivery->toPublic(), 'eventId' => $event->id];
    }

    /** @param array<string, mixed> $filters @return array{items:array<int,array<string,mixed>>,total:int} */
    public function listDeliveries(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireDelivery($ctx, 'read');
        $all = $this->readDeliveries($ctx->tenant->id);
        $subscriptionId = trim((string) ($filters['subscriptionId'] ?? ''));
        $eventId = trim((string) ($filters['eventId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $rows = [];
        foreach ($all as $delivery) {
            if ($subscriptionId !== '' && $delivery->subscriptionId !== $subscriptionId) {
                continue;
            }
            if ($eventId !== '' && $delivery->eventId !== $eventId) {
                continue;
            }
            if ($status !== '' && $delivery->status !== $status) {
                continue;
            }
            $rows[] = $delivery;
        }
        usort($rows, static fn (WebhookDeliveryDTO $a, WebhookDeliveryDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        $total = count($rows);
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $limit = max(1, min(200, (int) ($filters['limit'] ?? 100)));
        return [
            'items' => array_map(static fn (WebhookDeliveryDTO $d): array => $d->toPublic(), array_slice($rows, $offset, $limit)),
            'total' => $total,
        ];
    }

    /** @return array<string, mixed> */
    public function retryDelivery(AuthContextDTO $ctx, string $id): array
    {
        $this->requireDelivery($ctx, 'retry');
        $delivery = $this->findDeliveryOrFail($ctx->tenant->id, $id);
        if (in_array($delivery->status, [WebhookDeliveryDTO::STATUS_QUEUED, WebhookDeliveryDTO::STATUS_RETRYING], true)) {
            throw HttpException::conflict('This delivery is already queued or retrying.', 'webhook_delivery_in_progress');
        }
        if ($delivery->status === WebhookDeliveryDTO::STATUS_DELIVERED) {
            throw HttpException::conflict('This delivery already succeeded.', 'webhook_delivery_already_delivered');
        }
        $delivery->status = WebhookDeliveryDTO::STATUS_QUEUED;
        $delivery->lastError = null;
        $delivery->lastStatusCode = null;
        $delivery->generation++;
        $delivery->updatedAt = Dates::now();
        $this->saveDelivery($delivery);
        $this->enqueueDelivery($delivery);
        return $delivery->toPublic();
    }

    /** @param array<string, mixed> $filters @return array{items:array<int,array<string,mixed>>,total:int} */
    public function listEvents(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEvent($ctx, 'read');
        $events = $this->readEvents($ctx->tenant->id);
        $types = $filters['type'] ?? $filters['eventType'] ?? '';
        if (is_string($types)) {
            $types = array_values(array_filter(array_map('trim', explode(',', $types)), static fn (string $t): bool => $t !== ''));
        } elseif (!is_array($types)) {
            $types = [];
        } else {
            $types = array_values(array_filter(array_map(static fn ($t): string => trim((string) $t), $types), static fn (string $t): bool => $t !== ''));
        }
        $since = trim((string) ($filters['since'] ?? ''));
        $until = trim((string) ($filters['until'] ?? ''));
        $rows = [];
        foreach ($events as $event) {
            if ($types !== [] && !in_array($event->type, $types, true)) {
                continue;
            }
            if ($since !== '' && $event->occurredAt < $since) {
                continue;
            }
            if ($until !== '' && $event->occurredAt > $until) {
                continue;
            }
            $rows[] = $event;
        }
        usort($rows, static fn (WebhookEventDTO $a, WebhookEventDTO $b): int => strcmp($b->occurredAt, $a->occurredAt) ?: strcmp($b->id, $a->id));
        $total = count($rows);
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $limit = max(1, min(200, (int) ($filters['limit'] ?? 100)));
        return [
            'items' => array_map(static fn (WebhookEventDTO $e): array => $e->toArray(), array_slice($rows, $offset, $limit)),
            'total' => $total,
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function replayEvent(AuthContextDTO $ctx, string $eventId, array $input = []): array
    {
        $this->requireEvent($ctx, 'replay');
        $event = $this->findEventOrFail($ctx->tenant->id, $eventId);
        $subscriptionId = trim((string) ($input['subscriptionId'] ?? ''));
        $subscriptions = [];
        if ($subscriptionId !== '') {
            $subscription = $this->findSubscriptionOrFail($ctx->tenant->id, $subscriptionId);
            if (!$subscription->active) {
                throw HttpException::conflict('This webhook subscription is inactive.', 'webhook_subscription_inactive');
            }
            if (!$this->matchesSubscription($subscription, $event->type)) {
                throw HttpException::validation(['subscriptionId' => 'This subscription is not configured for the selected event type.']);
            }
            if ($subscription->secretEncrypted === '') {
                throw HttpException::conflict('Configure a signing secret before replaying this event.', 'webhook_secret_missing');
            }
            $subscriptions[] = $subscription;
        } else {
            foreach ($this->readSubscriptions($ctx->tenant->id) as $subscription) {
                if ($subscription->active && $subscription->secretEncrypted !== '' && $this->matchesSubscription($subscription, $event->type)) {
                    $subscriptions[] = $subscription;
                }
            }
        }
        if ($subscriptions === []) {
            throw HttpException::conflict('No active matching webhook subscription exists for this event.', 'webhook_subscription_inactive');
        }
        $deliveries = [];
        foreach ($subscriptions as $subscription) {
            $deliveries[] = $this->createDelivery($subscription, $event)->toPublic();
        }
        return ['eventId' => $event->id, 'deliveries' => $deliveries];
    }

    /**
     * Safe tenant-export projection: subscription configuration without the
     * encrypted signing secret. Delivery logs and domain event payloads are
     * operational history and are not exported.
     *
     * @return array<int, array<string, mixed>>
     */
    public function exportForTransfer(string $tenantId): array
    {
        $out = [];
        foreach ($this->readSubscriptions($tenantId) as $subscription) {
            $out[] = [
                'name' => $subscription->name,
                'url' => $subscription->url,
                'eventTypes' => $subscription->eventTypes,
                'active' => $subscription->active,
                'headers' => $subscription->headers,
                'description' => $subscription->description,
                'hasSecret' => false,
            ];
        }
        return $out;
    }

    /**
     * Import subscription configuration from a tenant bundle. Secrets are
     * never exported, so imported subscriptions start inactive until an
     * administrator supplies a new signing secret.
     *
     * @param array<int, mixed> $rows
     * @return array{count:int,warnings:array<int,string>}
     */
    public function importForTransfer(string $tenantId, array $rows, bool $dryRun = false): array
    {
        $count = 0;
        $warnings = [];
        $now = Dates::now();
        foreach ($rows as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $name = trim((string) ($raw['name'] ?? ''));
            $url = trim((string) ($raw['url'] ?? ''));
            $errors = [];
            if (mb_strlen($name) < 1 || mb_strlen($name) > 100) {
                $errors['name'] = 'invalid name';
            }
            $this->validateUrl($url, $errors, 'url');
            $eventTypes = $this->validateEventTypes($raw['eventTypes'] ?? null, $errors);
            $headers = $this->validateHeaders($raw['headers'] ?? [], $errors);
            $description = trim((string) ($raw['description'] ?? ''));
            if (mb_strlen($description) > 500) {
                $errors['description'] = 'description too long';
            }
            if ($errors !== []) {
                $warnings[] = sprintf('Skipped webhook subscription "%s": %s.', $name !== '' ? $name : 'unnamed', (string) reset($errors));
                continue;
            }
            $count++;
            if (!$dryRun) {
                $subscription = new WebhookSubscriptionDTO(
                    id: Ids::new('whk'),
                    tenantId: $tenantId,
                    name: $name,
                    url: $url,
                    secretEncrypted: '',
                    eventTypes: $eventTypes,
                    active: false,
                    headers: $headers,
                    description: $description,
                    lastDelivery: null,
                    createdAt: $now,
                    updatedAt: $now,
                );
                $this->saveSubscription($subscription);
                $warnings[] = sprintf('Webhook subscription "%s" was imported inactive; set a signing secret to enable delivery.', $name);
            }
        }
        return ['count' => $count, 'warnings' => $warnings];
    }

    /**
     * Observer called by AppEventService for every newly persisted domain event.
     *
     * @param array<string, mixed> $appEvent raw app event record
     */
    public function onDomainEvent(array $appEvent): void
    {
        $tenantId = (string) ($appEvent['tenantId'] ?? '');
        $type = (string) ($appEvent['type'] ?? '');
        if ($tenantId === '' || $type === '') {
            return;
        }
        $payload = is_array($appEvent['payload'] ?? null) ? $appEvent['payload'] : [];
        $actor = is_array($appEvent['actor'] ?? null) ? $appEvent['actor'] : [];
        $entity = is_array($appEvent['entity'] ?? null) ? $appEvent['entity'] : [];
        $now = Dates::now();
        $event = new WebhookEventDTO(
            id: (string) ($appEvent['id'] ?? Ids::new('evt')),
            tenantId: $tenantId,
            appId: (string) ($appEvent['appId'] ?? 'tiny_tickets'),
            type: $type,
            version: max(1, (int) ($appEvent['version'] ?? 1)),
            privacy: in_array($appEvent['privacy'] ?? 'internal', ['public', 'internal'], true) ? (string) $appEvent['privacy'] : 'internal',
            occurredAt: (string) ($appEvent['occurredAt'] ?? $now),
            actor: [
                'id' => isset($actor['id']) && $actor['id'] !== '' ? (string) $actor['id'] : (isset($appEvent['actorId']) && $appEvent['actorId'] !== '' ? (string) $appEvent['actorId'] : null),
                'name' => isset($actor['name']) && $actor['name'] !== '' ? (string) $actor['name'] : (isset($appEvent['actorName']) && $appEvent['actorName'] !== '' ? (string) $appEvent['actorName'] : null),
                'type' => (string) ($actor['type'] ?? ((isset($appEvent['actorId']) && $appEvent['actorId'] !== '') ? 'user' : 'system')),
            ],
            entity: [
                'type' => (string) ($entity['type'] ?? ''),
                'id' => isset($entity['id']) && $entity['id'] !== '' ? (string) $entity['id'] : null,
                'reference' => isset($entity['reference']) && $entity['reference'] !== '' ? (string) $entity['reference'] : null,
            ],
            payload: JobService::sanitizePayload($payload),
            correlationId: isset($appEvent['correlationId']) && $appEvent['correlationId'] !== '' ? (string) $appEvent['correlationId'] : null,
            idempotencyKey: isset($appEvent['idempotencyKey']) && $appEvent['idempotencyKey'] !== '' ? (string) $appEvent['idempotencyKey'] : null,
            createdAt: $now,
        );
        $this->storeEvent($event);
        foreach ($this->readSubscriptions($tenantId) as $subscription) {
            if (!$subscription->active || $subscription->secretEncrypted === '') {
                continue;
            }
            if ($this->matchesSubscription($subscription, $event->type)) {
                $this->createDelivery($subscription, $event);
            }
        }
    }

    /**
     * Execute one webhook delivery attempt from a claimed durable job.
     *
     * @return array<string, mixed>
     */
    public function deliverJob(JobDTO $job): array
    {
        $deliveryId = trim((string) ($job->payload['deliveryId'] ?? ''));
        $tenantId = (string) ($job->tenantId ?? '');
        if ($deliveryId === '' || $tenantId === '') {
            throw new \RuntimeException('Webhook delivery job is missing its delivery or tenant reference.');
        }
        $delivery = $this->findDelivery($tenantId, $deliveryId);
        if ($delivery === null) {
            throw new \RuntimeException('Webhook delivery record no longer exists.');
        }
        $subscription = $this->findSubscription($tenantId, $delivery->subscriptionId);
        if ($subscription === null) {
            $this->markAttemptFailure($tenantId, $delivery, null, 'Webhook subscription no longer exists.', $job);
            throw new \RuntimeException('Webhook subscription no longer exists.');
        }
        if (!$subscription->active) {
            $this->markAttemptFailure($tenantId, $delivery, null, 'Webhook subscription is inactive.', $job);
            throw new \RuntimeException('Webhook subscription is inactive.');
        }
        $event = $this->findEvent($tenantId, $delivery->eventId);
        if ($event === null) {
            $this->markAttemptFailure($tenantId, $delivery, null, 'Webhook event payload is no longer available.', $job);
            throw new \RuntimeException('Webhook event payload is no longer available.');
        }
        if ($subscription->secretEncrypted === '') {
            $this->markAttemptFailure($tenantId, $delivery, null, 'Webhook signing secret is not configured.', $job);
            throw new \RuntimeException('Webhook signing secret is not configured.');
        }
        $errors = [];
        $this->validateUrl($subscription->url, $errors, 'url');
        if ($errors !== []) {
            $message = (string) reset($errors);
            $this->markAttemptFailure($tenantId, $delivery, null, $message, $job);
            throw new \RuntimeException($message);
        }
        $secret = Crypto::decrypt($subscription->secretEncrypted, $this->users->appSecret());
        if ($secret === '') {
            $this->markAttemptFailure($tenantId, $delivery, null, 'Webhook signing secret could not be decrypted.', $job);
            throw new \RuntimeException('Webhook signing secret could not be decrypted.');
        }

        $body = json_encode($event->envelope(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $signature = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: TinyTickets-Webhook/1.0',
            'X-TinyTickets-Event: ' . $event->type,
            'X-TinyTickets-Event-Id: ' . $event->id,
            'X-TinyTickets-Delivery: ' . $delivery->id,
            'X-TinyTickets-Timestamp: ' . $timestamp,
            'X-TinyTickets-Signature: t=' . $timestamp . ',v1=' . $signature,
        ];
        foreach ($subscription->headers as $headerName => $headerValue) {
            $headers[] = $headerName . ': ' . $headerValue;
        }

        $attemptAt = Dates::now();
        $delivery->attempts++;
        $delivery->lastAttemptAt = $attemptAt;
        $delivery->updatedAt = $attemptAt;
        try {
            $response = $this->transport->request('POST', $subscription->url, $headers, $body);
        } catch (\Throwable $e) {
            $message = JobService::sanitizeError($e->getMessage() !== '' ? $e->getMessage() : get_class($e));
            $this->markAttemptFailure($tenantId, $delivery, null, $message, $job);
            throw new \RuntimeException('Webhook delivery failed: ' . $message, 0, $e);
        }
        $status = (int) ($response['status'] ?? 0);
        $responseBody = (string) ($response['body'] ?? '');
        $maxBytes = max(1, (int) ($this->settings['maxResponseBytes'] ?? 65536));
        if (strlen($responseBody) > $maxBytes) {
            $message = sprintf('Webhook response exceeded the %d byte limit.', $maxBytes);
            $this->markAttemptFailure($tenantId, $delivery, $status, $message, $job);
            throw new \RuntimeException('Webhook delivery failed: ' . $message);
        }
        if ($status < 200 || $status >= 300) {
            $message = $status > 0 ? sprintf('Webhook endpoint returned HTTP %d.', $status) : 'Webhook endpoint did not return a valid HTTP response.';
            $this->markAttemptFailure($tenantId, $delivery, $status ?: null, $message, $job);
            throw new \RuntimeException('Webhook delivery failed: ' . $message);
        }
        $finishedAt = Dates::now();
        $delivery->status = WebhookDeliveryDTO::STATUS_DELIVERED;
        $delivery->lastStatusCode = $status;
        $delivery->lastError = null;
        $delivery->deliveredAt = $finishedAt;
        $delivery->updatedAt = $finishedAt;
        $this->saveDelivery($delivery);
        $this->updateSubscriptionLastDelivery($tenantId, $subscription, $delivery);
        return [
            'deliveryId' => $delivery->id,
            'statusCode' => $status,
            'eventId' => $event->id,
        ];
    }

    /** Validate and normalize a webhook URL with SSRF protections. @param array<string,string> $errors */
    public function validateUrl(string $url, array &$errors, string $field = 'url'): bool
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2048) {
            $errors[$field] = 'Enter a webhook URL up to 2048 characters.';
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            $errors[$field] = 'Enter a valid absolute http(s) webhook URL.';
            return false;
        }
        $scheme = strtolower((string) $parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            $errors[$field] = 'Webhook URLs must use http or https.';
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            $errors[$field] = 'Webhook URLs must not include credentials.';
            return false;
        }
        $host = strtolower(trim((string) $parts['host'], '[]'));
        if ($host === '' || preg_match('/[\s\x00-\x1F\x7F]/', $host) === 1) {
            $errors[$field] = 'Enter a valid webhook host.';
            return false;
        }
        $blockedHosts = ['localhost', 'localhost.localdomain', 'metadata.google.internal', 'metadata.goog', 'instance-data'];
        $blockedSuffixes = ['.localhost', '.local', '.internal', '.home.arpa'];
        foreach ($blockedHosts as $blocked) {
            if ($host === $blocked) {
                $errors[$field] = 'Webhook URLs cannot target localhost or cloud metadata endpoints.';
                return false;
            }
        }
        foreach ($blockedSuffixes as $suffix) {
            if (str_ends_with($host, $suffix)) {
                $errors[$field] = 'Webhook URLs cannot target local or internal network hosts.';
                return false;
            }
        }
        $addresses = [];
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $addresses[] = $host;
        } else {
            $resolved = @gethostbynamel($host);
            if (is_array($resolved)) {
                $addresses = $resolved;
            }
            $resolved6 = @dns_get_record($host, DNS_AAAA);
            if (is_array($resolved6)) {
                foreach ($resolved6 as $record) {
                    if (is_array($record) && is_string($record['ipv6'] ?? null)) {
                        $addresses[] = $record['ipv6'];
                    }
                }
            }
        }
        if (!$this->allowPrivateHosts) {
            foreach ($addresses as $address) {
                if ($this->isBlockedAddress($address)) {
                    $errors[$field] = 'Webhook URLs cannot target loopback, private, link-local or cloud metadata addresses.';
                    return false;
                }
            }
        }
        return true;
    }

    private function isBlockedAddress(string $ip): bool
    {
        $ip = trim($ip, '[]');
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);
            if ($long === false) {
                return true;
            }
            $blockedRanges = [
                ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
                ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
                ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24],
                ['224.0.0.0', 4], ['240.0.0.0', 4],
            ];
            foreach ($blockedRanges as [$network, $bits]) {
                $netLong = ip2long($network);
                $mask = $bits === 0 ? 0 : (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
                if ($netLong !== false && (($long & $mask) === ($netLong & $mask))) {
                    return true;
                }
            }
            return false;
        }
        $lower = strtolower($ip);
        if ($lower === '::' || $lower === '::1') {
            return true;
        }
        if (str_starts_with($lower, '::ffff:')) {
            $mapped = substr($lower, 7);
            if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $this->isBlockedAddress($mapped);
            }
        }
        $packed = @inet_pton($ip);
        if ($packed !== false && strlen($packed) === 16) {
            $first = ord($packed[0]);
            if (($first & 0xFE) === 0xFC) {
                return true; // fc00::/7 unique local
            }
            if ($first === 0xFE && (ord($packed[1]) & 0xC0) === 0x80) {
                return true; // fe80::/10 link-local
            }
            if ($first === 0xFE && (ord($packed[1]) & 0xC0) === 0xC0) {
                return true; // fec0::/10 deprecated site-local
            }
        }
        return false;
    }

    /** @param array<string,string> $errors */
    private function validateSecret(string $secret, array &$errors, bool $required): void
    {
        if ($secret === '') {
            if ($required) {
                $errors['secret'] = 'Enter a webhook signing secret of at least 16 characters.';
            }
            return;
        }
        if (strlen($secret) < 16 || strlen($secret) > 512) {
            $errors['secret'] = 'Webhook signing secret must be between 16 and 512 characters.';
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $secret) === 1) {
            $errors['secret'] = 'Webhook signing secret must not contain control characters.';
        }
    }

    /** @return string[] */
    private function validateEventTypes(mixed $raw, array &$errors): array
    {
        if (is_string($raw)) {
            $raw = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== ''));
        }
        if (!is_array($raw) || $raw === []) {
            $errors['eventTypes'] = 'Select at least one event type or subscribe to all events (*).';
            return [];
        }
        $out = [];
        foreach ($raw as $value) {
            if (!is_string($value)) {
                continue;
            }
            $value = trim($value);
            if ($value === '*' || isset($this->catalog[$value])) {
                if (!in_array($value, $out, true)) {
                    $out[] = $value;
                }
            } else {
                $errors['eventTypes'] = sprintf('Unknown event type: %s.', $value);
                return [];
            }
        }
        if ($out === []) {
            $errors['eventTypes'] = 'Select at least one event type or subscribe to all events (*).';
        }
        return $out;
    }

    /** @return array<string,string> */
    private function validateHeaders(mixed $raw, array &$errors): array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        if (!is_array($raw)) {
            $errors['headers'] = 'Custom headers must be an object of header names and values.';
            return [];
        }
        $out = [];
        foreach ($raw as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                $errors['headers'] = 'Custom headers must be an object of header names and values.';
                return [];
            }
            $name = trim($name);
            if (preg_match('/^X-[A-Za-z0-9-]{1,64}$/', $name) !== 1) {
                $errors['headers'] = 'Custom webhook headers must start with X- and use letters, digits or hyphens.';
                return [];
            }
            if (strlen($value) > 200 || preg_match('/[\r\n\x00-\x1F\x7F]/', $value) === 1) {
                $errors['headers'] = 'Custom webhook header values must be single-line and 200 characters or fewer.';
                return [];
            }
            $out[$name] = $value;
        }
        if (count($out) > 10) {
            $errors['headers'] = 'Use at most 10 custom webhook headers.';
            return [];
        }
        return $out;
    }

    private function requireSubscription(AuthContextDTO $ctx, string $operation): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_webhook_subscription', $operation, CorePolicies::webhookObject($ctx->tenant->id))
            : ($ctx->isMasterAdmin() || $ctx->canAny(['core:admin.integrations', 'core:admin.tenant']));
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to manage webhook subscriptions.');
        }
    }

    private function requireDelivery(AuthContextDTO $ctx, string $operation): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_webhook_delivery', $operation, CorePolicies::webhookObject($ctx->tenant->id))
            : ($ctx->isMasterAdmin() || $ctx->canAny(['core:admin.integrations', 'core:admin.tenant']));
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to view or retry webhook deliveries.');
        }
    }

    private function requireEvent(AuthContextDTO $ctx, string $operation): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'core_webhook_event', $operation, CorePolicies::webhookObject($ctx->tenant->id))
            : ($ctx->isMasterAdmin() || $ctx->canAny(['core:admin.integrations', 'core:admin.tenant', 'core:events.read']));
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to read or replay domain events.');
        }
    }

    private function matchesSubscription(WebhookSubscriptionDTO $subscription, string $eventType): bool
    {
        return in_array('*', $subscription->eventTypes, true) || in_array($eventType, $subscription->eventTypes, true);
    }

    private function storeEvent(WebhookEventDTO $event): void
    {
        $max = max(1, (int) ($this->settings['maxEvents'] ?? 5000));
        $this->store->mutateTenant($event->tenantId, self::EVENTS_FILE, static function (array &$doc) use ($event, $max): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($items as $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') === $event->id) {
                    return;
                }
            }
            $items[] = $event->toArray();
            if (count($items) > $max) {
                $items = array_slice($items, -$max);
            }
            $doc['items'] = array_values($items);
        }, ['version' => 1, 'items' => []]);
    }

    /** @return WebhookDeliveryDTO */
    private function createDelivery(WebhookSubscriptionDTO $subscription, WebhookEventDTO $event): WebhookDeliveryDTO
    {
        $now = Dates::now();
        $delivery = new WebhookDeliveryDTO(
            id: Ids::new('wdl'),
            tenantId: $subscription->tenantId,
            subscriptionId: $subscription->id,
            eventId: $event->id,
            eventType: $event->type,
            url: $subscription->url,
            status: WebhookDeliveryDTO::STATUS_QUEUED,
            attempts: 0,
            generation: 1,
            lastStatusCode: null,
            lastError: null,
            lastAttemptAt: null,
            deliveredAt: null,
            createdAt: $now,
            updatedAt: $now,
        );
        $max = max(1, (int) ($this->settings['maxDeliveries'] ?? 10000));
        $this->store->mutateTenant($subscription->tenantId, self::DELIVERIES_FILE, static function (array &$doc) use ($delivery, $max): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $items[] = $delivery->toArray();
            if (count($items) > $max) {
                $items = array_slice($items, -$max);
            }
            $doc['items'] = array_values($items);
        }, ['version' => 1, 'items' => []]);
        $this->enqueueDelivery($delivery);
        return $delivery;
    }

    private function enqueueDelivery(WebhookDeliveryDTO $delivery): void
    {
        if ($this->jobs === null) {
            return;
        }
        $this->jobs->enqueueJob(
            self::JOB_TYPE,
            ['deliveryId' => $delivery->id],
            $delivery->tenantId,
            self::JOB_TYPE . ':' . $delivery->id . ':' . $delivery->generation,
            ['maxAttempts' => self::DELIVERY_MAX_ATTEMPTS]
        );
    }

    private function markAttemptFailure(string $tenantId, WebhookDeliveryDTO $delivery, ?int $statusCode, string $message, JobDTO $job): void
    {
        $now = Dates::now();
        $final = $job->attempts >= $job->maxAttempts;
        $delivery->status = $final ? WebhookDeliveryDTO::STATUS_DEAD_LETTER : WebhookDeliveryDTO::STATUS_RETRYING;
        $delivery->lastStatusCode = $statusCode;
        $delivery->lastError = JobService::sanitizeError($message);
        $delivery->updatedAt = $now;
        $this->saveDelivery($delivery);
        $subscription = $this->findSubscription($tenantId, $delivery->subscriptionId);
        if ($subscription !== null) {
            $this->updateSubscriptionLastDelivery($tenantId, $subscription, $delivery);
        }
    }

    private function updateSubscriptionLastDelivery(string $tenantId, WebhookSubscriptionDTO $subscription, WebhookDeliveryDTO $delivery): void
    {
        $subscription->lastDelivery = [
            'deliveryId' => $delivery->id,
            'eventId' => $delivery->eventId,
            'eventType' => $delivery->eventType,
            'status' => $delivery->status,
            'statusCode' => $delivery->lastStatusCode,
            'attempts' => $delivery->attempts,
            'at' => $delivery->updatedAt,
        ];
        $subscription->updatedAt = $delivery->updatedAt;
        $this->saveSubscription($subscription);
    }

    private function saveSubscription(WebhookSubscriptionDTO $subscription): void
    {
        $this->store->mutateTenant($subscription->tenantId, self::SUBSCRIPTIONS_FILE, static function (array &$doc) use ($subscription): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $found = false;
            foreach ($items as $index => $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') === $subscription->id) {
                    $items[$index] = $subscription->toArray();
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $items[] = $subscription->toArray();
            }
            $doc['items'] = array_values($items);
        }, ['version' => 1, 'items' => []]);
    }

    private function saveDelivery(WebhookDeliveryDTO $delivery): void
    {
        $this->store->mutateTenant($delivery->tenantId, self::DELIVERIES_FILE, static function (array &$doc) use ($delivery): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $found = false;
            foreach ($items as $index => $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') === $delivery->id) {
                    $items[$index] = $delivery->toArray();
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $items[] = $delivery->toArray();
            }
            $doc['items'] = array_values($items);
        }, ['version' => 1, 'items' => []]);
    }

    /** @return WebhookSubscriptionDTO[] */
    private function readSubscriptions(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::SUBSCRIPTIONS_FILE, ['version' => 1, 'items' => []]);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') !== '' && (string) ($row['tenantId'] ?? '') === $tenantId) {
                $out[] = WebhookSubscriptionDTO::fromArray($row);
            }
        }
        return $out;
    }

    private function findSubscription(string $tenantId, string $id): ?WebhookSubscriptionDTO
    {
        foreach ($this->readSubscriptions($tenantId) as $subscription) {
            if ($subscription->id === $id) {
                return $subscription;
            }
        }
        return null;
    }

    private function findSubscriptionOrFail(string $tenantId, string $id): WebhookSubscriptionDTO
    {
        $subscription = $this->findSubscription($tenantId, $id);
        if ($subscription === null) {
            throw HttpException::notFound('Webhook subscription not found.', 'webhook_subscription_not_found');
        }
        return $subscription;
    }

    /** @return WebhookEventDTO[] */
    private function readEvents(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::EVENTS_FILE, ['version' => 1, 'items' => []]);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') !== '' && (string) ($row['tenantId'] ?? '') === $tenantId) {
                $out[] = WebhookEventDTO::fromArray($row);
            }
        }
        return $out;
    }

    private function findEvent(string $tenantId, string $id): ?WebhookEventDTO
    {
        foreach ($this->readEvents($tenantId) as $event) {
            if ($event->id === $id) {
                return $event;
            }
        }
        return null;
    }

    private function findEventOrFail(string $tenantId, string $id): WebhookEventDTO
    {
        $event = $this->findEvent($tenantId, $id);
        if ($event === null) {
            throw HttpException::notFound('Webhook event not found.', 'webhook_event_not_found');
        }
        return $event;
    }

    /** @return WebhookDeliveryDTO[] */
    private function readDeliveries(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::DELIVERIES_FILE, ['version' => 1, 'items' => []]);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') !== '' && (string) ($row['tenantId'] ?? '') === $tenantId) {
                $out[] = WebhookDeliveryDTO::fromArray($row);
            }
        }
        return $out;
    }

    private function findDelivery(string $tenantId, string $id): ?WebhookDeliveryDTO
    {
        foreach ($this->readDeliveries($tenantId) as $delivery) {
            if ($delivery->id === $id) {
                return $delivery;
            }
        }
        return null;
    }

    private function findDeliveryOrFail(string $tenantId, string $id): WebhookDeliveryDTO
    {
        $delivery = $this->findDelivery($tenantId, $id);
        if ($delivery === null) {
            throw HttpException::notFound('Webhook delivery not found.', 'webhook_delivery_not_found');
        }
        return $delivery;
    }
}
