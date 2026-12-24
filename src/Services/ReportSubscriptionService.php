<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use DateTimeImmutable;
use DateTimeZone;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\JobDTO;
use TinyTickets\Dto\ReportSubscriptionDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/**
 * Tenant-scoped scheduled KPI report subscriptions.
 *
 * Scheduling enqueues durable `report_deliver` jobs (idempotent per
 * subscription + period); the job worker renders the bounded KPI CSV and
 * queues one outbox email per recipient. No direct SMTP and no worker-side
 * external scheduling dependency is required.
 */
final class ReportSubscriptionService
{
    public const SUBSCRIPTIONS_FILE = 'report_subscriptions.json';
    public const RUNS_FILE = 'report_runs.json';
    public const JOB_TYPE = 'report_deliver';
    public const MAX_RUNS = 500;
    private const FILTER_KEYS = ['serviceId', 'groupId', 'customerOrganisationId', 'contractId', 'priority', 'category'];

    /** @var JobService|null */
    private ?JobService $jobs = null;

    public function __construct(
        private readonly StorageInterface $store,
        private readonly TenantRepositoryInterface $tenants,
        private readonly UserRepositoryInterface $users,
        private readonly AuthService $auth,
        private readonly ReportingService $reporting,
        private readonly NotificationService $notifications,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    public function setJobService(JobService $jobs): void
    {
        $this->jobs = $jobs;
    }

    /** @return array<string, mixed> */
    public function overview(AuthContextDTO $ctx): array
    {
        $this->requireSubscription($ctx, 'read');
        return [
            'subscriptions' => $this->list($ctx),
            'runs' => $this->listRuns($ctx, ['limit' => 25])['items'],
            'runTotal' => $this->listRuns($ctx, ['limit' => 1])['total'],
            'schedules' => ReportSubscriptionDTO::SCHEDULES,
            'filterKeys' => self::FILTER_KEYS,
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public function list(AuthContextDTO $ctx): array
    {
        $this->requireSubscription($ctx, 'read');
        $rows = array_map(static fn (ReportSubscriptionDTO $s): array => $s->toPublic(), $this->readSubscriptions($ctx->tenant->id));
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']) ?: strcmp((string) $a['id'], (string) $b['id']));
        return $rows;
    }

    /** @return array<string, mixed> */
    public function show(AuthContextDTO $ctx, string $id): array
    {
        $this->requireSubscription($ctx, 'read');
        return $this->findOrFail($ctx->tenant->id, $id)->toPublic();
    }

    /** @return array<string, mixed> */
    public function create(AuthContextDTO $ctx, array $input): array
    {
        $this->requireSubscription($ctx, 'create');
        $errors = [];
        $clean = $this->validated($input, $ctx->tenant, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $subscription = new ReportSubscriptionDTO(
            id: Ids::new('rptsub'),
            tenantId: $ctx->tenant->id,
            name: $clean['name'],
            report: $clean['report'],
            format: $clean['format'],
            recipients: $clean['recipients'],
            schedule: $clean['schedule'],
            dayOfWeek: $clean['dayOfWeek'],
            dayOfMonth: $clean['dayOfMonth'],
            hourUtc: $clean['hourUtc'],
            minuteUtc: $clean['minuteUtc'],
            timezone: $clean['timezone'],
            windowDays: $clean['windowDays'],
            filters: $clean['filters'],
            enabled: $clean['enabled'],
            createdById: $ctx->user->id,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->saveSubscription($subscription);
        return $subscription->toPublic();
    }

    /** @return array<string, mixed> */
    public function update(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireSubscription($ctx, 'update');
        $existing = $this->findOrFail($ctx->tenant->id, $id);
        $errors = [];
        $merged = array_merge($existing->toArray(), $input);
        $clean = $this->validated($merged, $ctx->tenant, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $existing->name = $clean['name'];
        $existing->report = $clean['report'];
        $existing->format = $clean['format'];
        $existing->recipients = $clean['recipients'];
        $existing->schedule = $clean['schedule'];
        $existing->dayOfWeek = $clean['dayOfWeek'];
        $existing->dayOfMonth = $clean['dayOfMonth'];
        $existing->hourUtc = $clean['hourUtc'];
        $existing->minuteUtc = $clean['minuteUtc'];
        $existing->timezone = $clean['timezone'];
        $existing->windowDays = $clean['windowDays'];
        $existing->filters = $clean['filters'];
        $existing->enabled = $clean['enabled'];
        $existing->updatedAt = Dates::now();
        $this->saveSubscription($existing);
        return $existing->toPublic();
    }

    /** @return array<string, mixed> */
    public function delete(AuthContextDTO $ctx, string $id): array
    {
        $this->requireSubscription($ctx, 'delete');
        $subscription = $this->findOrFail($ctx->tenant->id, $id);
        $this->store->mutateTenant($ctx->tenant->id, self::SUBSCRIPTIONS_FILE, static function (array &$doc) use ($id): void {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $doc['items'] = array_values(array_filter($items, static fn ($row): bool => !is_array($row) || (string) ($row['id'] ?? '') !== $id));
        }, ['version' => 1, 'items' => []]);
        return ['deleted' => true, 'id' => $subscription->id];
    }

    /** @return array<string, mixed> */
    public function enqueueNow(AuthContextDTO $ctx, string $id): array
    {
        $this->requireSubscription($ctx, 'run');
        $subscription = $this->findOrFail($ctx->tenant->id, $id);
        if ($subscription->recipients === []) {
            throw HttpException::conflict('Add at least one recipient before running this report.', 'report_subscription_no_recipients');
        }
        $runKey = 'manual:' . Ids::new('run');
        $job = $this->enqueueJob($subscription, $runKey, null, $ctx->user->id);
        return ['jobId' => $job->id, 'subscriptionId' => $subscription->id, 'runKey' => $runKey, 'status' => $job->status];
    }

    /**
     * Scan tenants/subscriptions and enqueue due report delivery jobs.
     *
     * @return array{checked:int,due:int,enqueued:int,skipped:int,jobs:array<int,array<string,mixed>>}
     */
    public function enqueueDue(?string $tenantId = null, bool $dryRun = false, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $tenants = $tenantId !== null && $tenantId !== ''
            ? array_values(array_filter([$this->tenants->find($tenantId)]))
            : $this->tenants->all();
        $summary = ['checked' => 0, 'due' => 0, 'enqueued' => 0, 'skipped' => 0, 'jobs' => []];
        foreach ($tenants as $tenant) {
            foreach ($this->readSubscriptions($tenant->id) as $subscription) {
                if (!$subscription->enabled) {
                    continue;
                }
                $summary['checked']++;
                $due = $this->dueSlot($subscription, $now);
                if ($due === null) {
                    continue;
                }
                $summary['due']++;
                if ($dryRun) {
                    $summary['jobs'][] = [
                        'subscriptionId' => $subscription->id,
                        'tenantId' => $tenant->id,
                        'name' => $subscription->name,
                        'periodKey' => $due['periodKey'],
                        'scheduledFor' => $due['scheduledFor'],
                        'dryRun' => true,
                    ];
                    continue;
                }
                if ($this->jobs === null) {
                    throw new HttpException(500, 'server_error', 'Report delivery job service is not configured.');
                }
                $jobResult = $this->enqueueJobResult($subscription, $due['periodKey'], $due['periodKey'], $subscription->createdById);
                $job = $jobResult['job'];
                if ($jobResult['created']) {
                    $summary['enqueued']++;
                } else {
                    $summary['skipped']++;
                }
                $summary['jobs'][] = [
                    'subscriptionId' => $subscription->id,
                    'tenantId' => $tenant->id,
                    'name' => $subscription->name,
                    'jobId' => $job->id,
                    'periodKey' => $due['periodKey'],
                    'scheduledFor' => $due['scheduledFor'],
                    'status' => $job->status,
                ];
            }
        }
        return $summary;
    }

    /** @return array{periodKey:string,scheduledFor:string}|null */
    public function dueSlot(ReportSubscriptionDTO $subscription, DateTimeImmutable $nowUtc): ?array
    {
        $nowUtc = $nowUtc->setTimezone(new DateTimeZone('UTC'));
        $periodKey = match ($subscription->schedule) {
            'daily' => $nowUtc->format('Y-m-d'),
            'weekly' => $nowUtc->format('o-\WW'),
            'monthly' => $nowUtc->format('Y-m'),
            default => null,
        };
        if ($periodKey === null) {
            return null;
        }
        if ($subscription->lastPeriodKey === $periodKey) {
            return null;
        }
        if ($subscription->schedule === 'weekly' && (int) $nowUtc->format('N') !== (int) $subscription->dayOfWeek) {
            return null;
        }
        if ($subscription->schedule === 'monthly' && (int) $nowUtc->format('j') !== (int) $subscription->dayOfMonth) {
            return null;
        }
        $scheduled = $nowUtc->setTime($subscription->hourUtc, $subscription->minuteUtc, 0);
        if ($nowUtc < $scheduled) {
            return null;
        }
        return ['periodKey' => $periodKey, 'scheduledFor' => $scheduled->format('Y-m-d\TH:i:s\Z')];
    }

    private function enqueueJob(ReportSubscriptionDTO $subscription, string $runKey, ?string $periodKey, string $triggeredBy): JobDTO
    {
        return $this->enqueueJobResult($subscription, $runKey, $periodKey, $triggeredBy)['job'];
    }

    /** @return array{job:JobDTO,created:bool} */
    private function enqueueJobResult(ReportSubscriptionDTO $subscription, string $runKey, ?string $periodKey, string $triggeredBy): array
    {
        if ($this->jobs === null) {
            throw new HttpException(500, 'server_error', 'Report delivery job service is not configured.');
        }
        return $this->jobs->enqueue([
            'type' => self::JOB_TYPE,
            'payload' => [
                'subscriptionId' => $subscription->id,
                'runKey' => $runKey,
                'periodKey' => $periodKey,
                'triggeredBy' => $triggeredBy,
            ],
            'tenantId' => $subscription->tenantId,
            'idempotencyKey' => self::JOB_TYPE . ':' . $subscription->id . ':' . $runKey,
            'maxAttempts' => 3,
        ]);
    }

    /**
     * Execute a claimed report delivery job.
     *
     * @return array<string, mixed>
     */
    public function deliverJob(JobDTO $job): array
    {
        $subscriptionId = trim((string) ($job->payload['subscriptionId'] ?? ''));
        $tenantId = (string) ($job->tenantId ?? '');
        $runKey = trim((string) ($job->payload['runKey'] ?? ''));
        $periodKey = isset($job->payload['periodKey']) && is_string($job->payload['periodKey']) ? $job->payload['periodKey'] : null;
        $triggeredBy = isset($job->payload['triggeredBy']) && is_string($job->payload['triggeredBy']) && $job->payload['triggeredBy'] !== ''
            ? $job->payload['triggeredBy']
            : null;
        if ($subscriptionId === '' || $tenantId === '' || $runKey === '') {
            throw new \RuntimeException('Scheduled report job is missing subscription, tenant or run key.');
        }
        $existingRun = $this->findRunByKey($tenantId, $subscriptionId, $runKey);
        if ($existingRun !== null && in_array($existingRun['status'] ?? '', ['queued', 'delivered', 'skipped'], true)) {
            return $existingRun;
        }
        $subscription = $this->findSubscription($tenantId, $subscriptionId);
        if ($subscription === null) {
            throw new \RuntimeException('Report subscription no longer exists.');
        }
        $tenant = $this->tenants->find($tenantId);
        if ($tenant === null) {
            throw new \RuntimeException('Tenant no longer exists.');
        }
        $runId = Ids::new('rptrun');
        $startedAt = Dates::now();
        try {
            if (!$subscription->enabled && $periodKey !== null) {
                return $this->recordRun($tenant, $subscription, [
                    'id' => $runId, 'runKey' => $runKey, 'periodKey' => $periodKey, 'status' => 'skipped',
                    'recipients' => $subscription->recipients, 'messageIds' => [], 'startedAt' => $startedAt,
                    'finishedAt' => Dates::now(), 'error' => 'Subscription is inactive.', 'triggeredById' => $triggeredBy,
                ]);
            }
            $actorId = $triggeredBy ?? $subscription->createdById;
            $actor = $this->users->findById($actorId);
            if ($actor === null || !$actor->active) {
                throw new \RuntimeException('Report subscription owner is missing or inactive.');
            }
            if ($actor->tenantId !== $tenantId && $actor->tenantId !== null) {
                throw new \RuntimeException('Report subscription owner does not belong to the subscription tenant.');
            }
            $ctx = $this->auth->contextForUser($actor, $tenantId);
            $timezone = $subscription->timezone !== '' ? $subscription->timezone : (($tenant->timezone ?? '') !== '' ? $tenant->timezone : 'UTC');
            try {
                $tz = new DateTimeZone($timezone);
            } catch (\Throwable) {
                $tz = new DateTimeZone('UTC');
                $timezone = 'UTC';
            }
            $toDate = new DateTimeImmutable('now', $tz);
            $fromDate = $toDate->modify('-' . max(0, $subscription->windowDays - 1) . ' days');
            $params = array_merge($subscription->filters, [
                'from' => $fromDate->format('Y-m-d'),
                'to' => $toDate->format('Y-m-d'),
                'timezone' => $timezone,
            ]);
            $csv = $this->reporting->kpiCsv($ctx, $params);
            $subject = sprintf('[Tiny Tickets] %s - %s', $tenant->name, $subscription->name);
            $summaryLine = sprintf(
                'Scheduled KPI report "%s" for %s (%s to %s, %s timezone). %d recipient(s).',
                $subscription->name,
                $tenant->name,
                $params['from'],
                $params['to'],
                $timezone,
                count($subscription->recipients)
            );
            $textBody = $summaryLine . "\n\n" . $csv['content'];
            $htmlBody = '<p>' . htmlspecialchars($summaryLine, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p><pre style="font-size:12px;white-space:pre-wrap">' . htmlspecialchars($csv['content'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</pre>';
            $messageIds = [];
            foreach ($subscription->recipients as $recipient) {
                $message = $this->notifications->queueTransactionalEmail(
                    $tenant,
                    $recipient,
                    '',
                    'scheduled_report',
                    $subject,
                    $textBody,
                    $htmlBody,
                    null,
                    $subscription->name
                );
                if ($message !== null) {
                    $messageIds[] = $message->id;
                }
            }
            if ($messageIds === []) {
                throw new \RuntimeException('No outbox message could be queued (check mail accounts, recipient privacy restrictions and recipients).');
            }
            $run = [
                'id' => $runId,
                'tenantId' => $tenantId,
                'subscriptionId' => $subscription->id,
                'subscriptionName' => $subscription->name,
                'runKey' => $runKey,
                'periodKey' => $periodKey,
                'triggeredById' => $triggeredBy,
                'status' => 'queued',
                'recipients' => $subscription->recipients,
                'messageIds' => $messageIds,
                'filters' => $params,
                'reportFilename' => $csv['filename'],
                'reportSha256' => hash('sha256', $csv['content']),
                'createdAt' => $startedAt,
                'finishedAt' => Dates::now(),
                'error' => null,
            ];
            $this->saveRun($run);
            $subscription->lastRunAt = Dates::now();
            $subscription->lastRunStatus = 'queued';
            $subscription->lastError = null;
            $subscription->lastPeriodKey = $periodKey ?? $subscription->lastPeriodKey;
            $subscription->lastRunId = $runId;
            $subscription->updatedAt = Dates::now();
            $this->saveSubscription($subscription);
            return $run;
        } catch (\Throwable $e) {
            $message = JobService::sanitizeError($e->getMessage() !== '' ? $e->getMessage() : get_class($e));
            $this->saveRun([
                'id' => $runId,
                'tenantId' => $tenantId,
                'subscriptionId' => $subscription->id,
                'subscriptionName' => $subscription->name,
                'runKey' => $runKey,
                'periodKey' => $periodKey,
                'triggeredById' => $triggeredBy,
                'status' => 'failed',
                'recipients' => $subscription->recipients,
                'messageIds' => [],
                'filters' => $subscription->filters,
                'createdAt' => $startedAt,
                'finishedAt' => Dates::now(),
                'error' => $message,
            ]);
            $subscription->lastRunAt = Dates::now();
            $subscription->lastRunStatus = 'failed';
            $subscription->lastError = $message;
            $subscription->lastRunId = $runId;
            if ($periodKey !== null) {
                $subscription->lastPeriodKey = $periodKey;
            }
            $subscription->updatedAt = Dates::now();
            $this->saveSubscription($subscription);
            throw new \RuntimeException('Scheduled report delivery failed: ' . $message);
        }
    }

    /** @return array<string, mixed> */
    private function recordRun(TenantDTO $tenant, ReportSubscriptionDTO $subscription, array $run): array
    {
        $run['tenantId'] = $tenant->id;
        $run['subscriptionId'] = $subscription->id;
        $run['subscriptionName'] = $subscription->name;
        $this->saveRun($run);
        if (($run['periodKey'] ?? null) !== null) {
            $subscription->lastPeriodKey = (string) $run['periodKey'];
        }
        $subscription->lastRunAt = Dates::now();
        $subscription->lastRunStatus = (string) ($run['status'] ?? 'skipped');
        $subscription->lastError = isset($run['error']) ? (string) $run['error'] : null;
        $subscription->lastRunId = (string) ($run['id'] ?? '');
        $subscription->updatedAt = Dates::now();
        $this->saveSubscription($subscription);
        return $run;
    }

    /** @param array<string, mixed> $filters @return array{items:array<int,array<string,mixed>>,total:int} */
    public function listRuns(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireSubscription($ctx, 'read_log');
        $all = $this->readRuns($ctx->tenant->id);
        $subscriptionId = trim((string) ($filters['subscriptionId'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $rows = array_values(array_filter($all, static function (array $row) use ($subscriptionId, $status): bool {
            if ($subscriptionId !== '' && (string) ($row['subscriptionId'] ?? '') !== $subscriptionId) {
                return false;
            }
            if ($status !== '' && (string) ($row['status'] ?? '') !== $status) {
                return false;
            }
            return true;
        }));
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
        $total = count($rows);
        $offset = max(0, (int) ($filters['offset'] ?? 0));
        $limit = max(1, min(200, (int) ($filters['limit'] ?? 100)));
        return ['items' => array_slice($rows, $offset, $limit), 'total' => $total];
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string,string> $errors
     * @return array<string,mixed>
     */
    private function validated(array $input, TenantDTO $tenant, array &$errors): array
    {
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 1 || mb_strlen($name) > 100) {
            $errors['name'] = 'Enter a report subscription name between 1 and 100 characters.';
        }
        $report = strtolower(trim((string) ($input['report'] ?? 'kpis')));
        if ($report !== 'kpis') {
            $errors['report'] = 'Only the standard KPI report is available for scheduled delivery.';
        }
        $format = strtolower(trim((string) ($input['format'] ?? 'csv')));
        if ($format !== 'csv') {
            $errors['format'] = 'Only CSV scheduled report delivery is supported.';
        }
        $recipientsRaw = $input['recipients'] ?? [];
        if (is_string($recipientsRaw)) {
            $recipientsRaw = preg_split('/[\s,;]+/', trim($recipientsRaw)) ?: [];
        }
        $recipients = [];
        if (!is_array($recipientsRaw)) {
            $errors['recipients'] = 'Enter one or more recipient email addresses.';
            $recipientsRaw = [];
        }
        foreach ($recipientsRaw as $email) {
            if (!is_string($email)) {
                continue;
            }
            $email = strtolower(trim($email));
            if ($email === '') {
                continue;
            }
            if (!Input::isEmail($email)) {
                $errors['recipients'] = sprintf('Invalid recipient email address: %s.', $email);
                continue;
            }
            if (!in_array($email, $recipients, true)) {
                $recipients[] = $email;
            }
        }
        if ($recipients === [] && !isset($errors['recipients'])) {
            $errors['recipients'] = 'Enter at least one recipient email address.';
        }
        if (count($recipients) > 20) {
            $errors['recipients'] = 'A scheduled report can have at most 20 recipients.';
        }
        $schedule = strtolower(trim((string) ($input['schedule'] ?? 'weekly')));
        if (!in_array($schedule, ReportSubscriptionDTO::SCHEDULES, true)) {
            $errors['schedule'] = 'Select daily, weekly or monthly.';
        }
        $dayOfWeek = null;
        if ($schedule === 'weekly') {
            $dayOfWeek = Input::int($input['dayOfWeek'] ?? null);
            if ($dayOfWeek === null || $dayOfWeek < 1 || $dayOfWeek > 7) {
                $errors['dayOfWeek'] = 'Select a weekday for weekly delivery.';
            }
        }
        $dayOfMonth = null;
        if ($schedule === 'monthly') {
            $dayOfMonth = Input::int($input['dayOfMonth'] ?? null);
            if ($dayOfMonth === null || $dayOfMonth < 1 || $dayOfMonth > 28) {
                $errors['dayOfMonth'] = 'Select a day of month between 1 and 28 for monthly delivery.';
            }
        }
        $hourUtc = Input::int($input['hourUtc'] ?? 7);
        if ($hourUtc === null || $hourUtc < 0 || $hourUtc > 23) {
            $errors['hourUtc'] = 'Select an hour between 0 and 23 UTC.';
            $hourUtc = 7;
        }
        $minuteUtc = Input::int($input['minuteUtc'] ?? 0);
        if ($minuteUtc === null || $minuteUtc < 0 || $minuteUtc > 59) {
            $errors['minuteUtc'] = 'Select a minute between 0 and 59.';
            $minuteUtc = 0;
        }
        $timezone = trim((string) ($input['timezone'] ?? ''));
        if ($timezone === '') {
            $timezone = trim((string) ($tenant->timezone ?? '')) ?: 'UTC';
        }
        try {
            new DateTimeZone($timezone);
        } catch (\Throwable) {
            $errors['timezone'] = 'Select a valid IANA timezone.';
            $timezone = 'UTC';
        }
        $windowDays = Input::int($input['windowDays'] ?? 30);
        if ($windowDays === null || $windowDays < 1 || $windowDays > 3660) {
            $errors['windowDays'] = 'Report window must be between 1 and 3660 days.';
            $windowDays = 30;
        }
        $filters = [];
        $rawFilters = $input['filters'] ?? [];
        if (!is_array($rawFilters)) {
            $errors['filters'] = 'Report filters must be an object.';
            $rawFilters = [];
        }
        foreach ($rawFilters as $key => $value) {
            if (!is_string($key) || !in_array($key, self::FILTER_KEYS, true)) {
                continue;
            }
            if (!is_string($value)) {
                continue;
            }
            $value = trim($value);
            if ($value !== '') {
                $filters[$key] = mb_substr($value, 0, 160);
            }
        }
        $enabled = array_key_exists('enabled', $input) ? Input::bool($input['enabled'], true) : true;
        return [
            'name' => $name,
            'report' => 'kpis',
            'format' => 'csv',
            'recipients' => $recipients,
            'schedule' => $schedule,
            'dayOfWeek' => $dayOfWeek,
            'dayOfMonth' => $dayOfMonth,
            'hourUtc' => $hourUtc,
            'minuteUtc' => $minuteUtc,
            'timezone' => $timezone,
            'windowDays' => $windowDays,
            'filters' => $filters,
            'enabled' => $enabled,
        ];
    }

    /**
     * Export safe subscription configuration for tenant bundles (no run log,
     * no secrets; recipients are tenant data). Imported subscriptions keep
     * their schedule and start with fresh IDs and run history.
     *
     * @return array<int, array<string, mixed>>
     */
    public function exportForTransfer(string $tenantId): array
    {
        $out = [];
        foreach ($this->readSubscriptions($tenantId) as $subscription) {
            $out[] = [
                'name' => $subscription->name,
                'report' => $subscription->report,
                'format' => $subscription->format,
                'recipients' => $subscription->recipients,
                'schedule' => $subscription->schedule,
                'dayOfWeek' => $subscription->dayOfWeek,
                'dayOfMonth' => $subscription->dayOfMonth,
                'hourUtc' => $subscription->hourUtc,
                'minuteUtc' => $subscription->minuteUtc,
                'timezone' => $subscription->timezone,
                'windowDays' => $subscription->windowDays,
                'filters' => $subscription->filters,
                'enabled' => $subscription->enabled,
            ];
        }
        return $out;
    }

    /**
     * @param array<int,mixed> $rows
     * @param array<string,array<string,string>> $filterMaps old-id -> new-id maps per filter key
     * @return array{count:int,warnings:array<int,string>}
     */
    public function importForTransfer(string $tenantId, array $rows, string $createdById, bool $dryRun = false, array $filterMaps = []): array
    {
        $tenant = $this->tenants->find($tenantId);
        if ($tenant === null) {
            return ['count' => 0, 'warnings' => []];
        }
        $count = 0;
        $warnings = [];
        $now = Dates::now();
        foreach ($rows as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $errors = [];
            $candidate = $raw;
            $rawFilters = is_array($raw['filters'] ?? null) ? $raw['filters'] : [];
            foreach (self::FILTER_KEYS as $filterKey) {
                if (!isset($rawFilters[$filterKey]) || !is_string($rawFilters[$filterKey]) || $rawFilters[$filterKey] === '') {
                    continue;
                }
                if (isset($filterMaps[$filterKey]) && is_array($filterMaps[$filterKey])) {
                    $mapped = $filterMaps[$filterKey][$rawFilters[$filterKey]] ?? null;
                    if (is_string($mapped) && $mapped !== '') {
                        $rawFilters[$filterKey] = $mapped;
                    } else {
                        unset($rawFilters[$filterKey]);
                    }
                }
            }
            $candidate['filters'] = $rawFilters;
            $clean = $this->validated($candidate, $tenant, $errors);
            if ($errors !== []) {
                $warnings[] = sprintf('Skipped scheduled report "%s": %s.', (string) ($raw['name'] ?? 'unnamed'), (string) reset($errors));
                continue;
            }
            $count++;
            if (!$dryRun) {
                $this->saveSubscription(new ReportSubscriptionDTO(
                    id: Ids::new('rptsub'),
                    tenantId: $tenantId,
                    name: $clean['name'],
                    report: $clean['report'],
                    format: $clean['format'],
                    recipients: $clean['recipients'],
                    schedule: $clean['schedule'],
                    dayOfWeek: $clean['dayOfWeek'],
                    dayOfMonth: $clean['dayOfMonth'],
                    hourUtc: $clean['hourUtc'],
                    minuteUtc: $clean['minuteUtc'],
                    timezone: $clean['timezone'],
                    windowDays: $clean['windowDays'],
                    filters: $clean['filters'],
                    enabled: $clean['enabled'],
                    createdById: $createdById,
                    createdAt: $now,
                    updatedAt: $now,
                ));
            }
        }
        return ['count' => $count, 'warnings' => $warnings];
    }

    private function requireSubscription(AuthContextDTO $ctx, string $operation): void
    {
        $allowed = $this->authorization !== null
            ? $this->authorization->can($ctx, 'report_subscription', $operation, CorePolicies::tenantObject($ctx->tenant->id))
            : $ctx->isMasterAdmin() || $ctx->can('app:tiny_tickets:reports.view');
        if (!$allowed) {
            throw HttpException::forbidden('You do not have permission to manage scheduled reports.');
        }
    }

    /** @return ReportSubscriptionDTO[] */
    private function readSubscriptions(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::SUBSCRIPTIONS_FILE, ['version' => 1, 'items' => []]);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') !== '' && (string) ($row['tenantId'] ?? '') === $tenantId) {
                $out[] = ReportSubscriptionDTO::fromArray($row);
            }
        }
        return $out;
    }

    private function findSubscription(string $tenantId, string $id): ?ReportSubscriptionDTO
    {
        foreach ($this->readSubscriptions($tenantId) as $subscription) {
            if ($subscription->id === $id) {
                return $subscription;
            }
        }
        return null;
    }

    private function findOrFail(string $tenantId, string $id): ReportSubscriptionDTO
    {
        $subscription = $this->findSubscription($tenantId, $id);
        if ($subscription === null) {
            throw HttpException::notFound('Report subscription not found.', 'report_subscription_not_found');
        }
        return $subscription;
    }

    private function saveSubscription(ReportSubscriptionDTO $subscription): void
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

    /** @return array<int, array<string, mixed>> */
    private function readRuns(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::RUNS_FILE, ['version' => 1, 'items' => []]);
        $out = [];
        foreach (($doc['items'] ?? []) as $row) {
            if (is_array($row) && (string) ($row['tenantId'] ?? '') === $tenantId) {
                $out[] = $row;
            }
        }
        return $out;
    }

    /** @return array<string, mixed>|null */
    private function findRunByKey(string $tenantId, string $subscriptionId, string $runKey): ?array
    {
        foreach ($this->readRuns($tenantId) as $row) {
            if ((string) ($row['subscriptionId'] ?? '') === $subscriptionId && (string) ($row['runKey'] ?? '') === $runKey) {
                return $row;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $run */
    private function saveRun(array $run): void
    {
        $tenantId = (string) ($run['tenantId'] ?? '');
        if ($tenantId === '') {
            return;
        }
        $this->store->mutateTenant($tenantId, self::RUNS_FILE, static function (array &$doc) use ($run): void {
            $doc['version'] = 1;
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $found = false;
            foreach ($items as $index => $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') === (string) ($run['id'] ?? '')) {
                    $items[$index] = $run;
                    $found = true;
                    break;
                }
            }
            if (!$found) {
                $items[] = $run;
            }
            if (count($items) > self::MAX_RUNS) {
                $items = array_slice($items, -self::MAX_RUNS);
            }
            $doc['items'] = array_values($items);
        }, ['version' => 1, 'items' => []]);
    }
}
