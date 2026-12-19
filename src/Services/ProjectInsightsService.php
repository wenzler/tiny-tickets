<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\ProjectHistoryRepositoryInterface;
use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\SprintRepositoryInterface;
use TinyTickets\Contracts\WorkItemRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\DeliveryHistoryEventDTO;
use TinyTickets\Dto\DeliverySnapshotDTO;
use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\SprintDTO;
use TinyTickets\Dto\WorkItemDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ProjectCatalog;

/**
 * Scope Crepe delivery history, burndown/burn-up series, velocity and forward
 * time/cost projections.
 *
 * Persisted data is intentionally compact and bounded per tenant/project:
 * structured history events plus daily project/sprint snapshots. Reads are
 * date-ranged and capped by interval limits; projects with no persisted
 * snapshots use a documented best-effort fallback derived from current item
 * created/completed timestamps.
 */
final class ProjectInsightsService
{
    public const DAY_INTERVAL_MAX_DAYS = 180;
    public const WEEK_INTERVAL_MAX_DAYS = 730;
    public const SPRINT_BURNDOWN_MAX_DAYS = 366;

    public function __construct(
        private readonly ProjectRepositoryInterface $projects,
        private readonly SprintRepositoryInterface $sprints,
        private readonly WorkItemRepositoryInterface $items,
        private readonly ProjectHistoryRepositoryInterface $history,
        private readonly ProjectCatalog $catalog,
        private readonly ProjectAccessService $access,
    ) {
    }

    // ---------------------------------------------------------------------
    // Recording hooks (called by WorkItemService and SprintService)
    // ---------------------------------------------------------------------

    public function recordWorkItemEvent(AuthContextDTO $ctx, WorkItemDTO $item, string $type, ?WorkItemDTO $previous = null): void
    {
        if ($type === 'work_item_updated' && $previous !== null) {
            $changed = $previous->status !== $item->status
                || $previous->sprintId !== $item->sprintId
                || $previous->storyPoints !== $item->storyPoints
                || $previous->estimateHours !== $item->estimateHours
                || $previous->archived !== $item->archived;
            if (!$changed) {
                return;
            }
        }
        if ($type === 'work_item_moved' && $previous !== null && $previous->status === $item->status && $previous->sprintId === $item->sprintId) {
            return;
        }
        $now = Dates::now();
        $eventType = $type;
        if ($previous !== null && $previous->status !== $item->status) {
            $eventType = 'status_changed';
        }
        $prevPoints = $previous?->storyPoints;
        $prevHours = $previous?->estimateHours;
        $points = $item->storyPoints;
        $pointsDelta = ($points ?? 0) - ($prevPoints ?? 0);
        $fromStatus = $previous?->status;
        $fromSprint = $previous?->sprintId;
        $event = new DeliveryHistoryEventDTO(
            Ids::new('phe'),
            $ctx->tenant->id,
            $item->projectId,
            $item->sprintId ?? $fromSprint,
            $item->id,
            $eventType,
            $fromStatus,
            $item->status,
            $fromSprint,
            $item->sprintId,
            $points,
            $item->estimateHours,
            $prevPoints,
            $prevHours,
            $pointsDelta,
            [
                'title' => $item->title,
                'type' => $item->type,
                'created' => $type === 'work_item_created',
            ],
            $ctx->user->id,
            $now,
        );
        $this->history->saveEvent($event);
        $this->captureSnapshots($ctx->tenant->id, $item->projectId);
    }

    /** @param WorkItemDTO[] $deletedItems */
    public function recordWorkItemsDeleted(AuthContextDTO $ctx, string $projectId, array $deletedItems): void
    {
        $now = Dates::now();
        foreach ($deletedItems as $item) {
            $this->history->saveEvent(new DeliveryHistoryEventDTO(
                Ids::new('phe'),
                $ctx->tenant->id,
                $projectId,
                $item->sprintId,
                $item->id,
                'work_item_deleted',
                $item->status,
                null,
                $item->sprintId,
                null,
                $item->storyPoints,
                $item->estimateHours,
                $item->storyPoints,
                $item->estimateHours,
                -1 * (int) ($item->storyPoints ?? 0),
                ['title' => $item->title, 'type' => $item->type],
                $ctx->user->id,
                $now,
            ));
        }
        $this->captureSnapshots($ctx->tenant->id, $projectId);
    }

    public function recordSprintStarted(AuthContextDTO $ctx, SprintDTO $sprint): void
    {
        $this->history->saveEvent(new DeliveryHistoryEventDTO(
            Ids::new('phe'),
            $ctx->tenant->id,
            $sprint->projectId,
            $sprint->id,
            null,
            'sprint_started',
            null,
            'active',
            null,
            $sprint->id,
            null,
            null,
            null,
            null,
            0,
            ['capacityPoints' => $sprint->capacityPoints, 'name' => $sprint->name],
            $ctx->user->id,
            Dates::now(),
        ));
        $this->captureSnapshots($ctx->tenant->id, $sprint->projectId);
    }

    /** @param array<string, mixed> $metrics */
    public function recordSprintCompleted(AuthContextDTO $ctx, SprintDTO $sprint, array $metrics): void
    {
        $now = Dates::now();
        $today = Dates::day($now);
        $this->history->saveEvent(new DeliveryHistoryEventDTO(
            Ids::new('phe'),
            $ctx->tenant->id,
            $sprint->projectId,
            $sprint->id,
            null,
            'sprint_completed',
            'active',
            'completed',
            $sprint->id,
            $sprint->id,
            null,
            null,
            null,
            null,
            0,
            $metrics + ['name' => $sprint->name],
            $ctx->user->id,
            $now,
        ));
        $committedPoints = (float) ($metrics['committedPoints'] ?? 0);
        $completedPoints = (float) ($metrics['completedPoints'] ?? 0);
        $committedHours = (float) ($metrics['committedHours'] ?? 0);
        $completedHours = (float) ($metrics['completedHours'] ?? 0);
        $this->history->saveSnapshot(new DeliverySnapshotDTO(
            Ids::new('phs'),
            $ctx->tenant->id,
            $sprint->projectId,
            $sprint->id,
            'sprint',
            $today,
            max(0.0, $committedPoints - $completedPoints),
            $completedPoints,
            $committedPoints,
            max(0.0, $committedHours - $completedHours),
            $completedHours,
            $committedHours,
            (int) ($metrics['itemCount'] ?? 0),
            (int) ($metrics['completedItemCount'] ?? 0),
            $sprint->capacityPoints,
            (int) ($metrics['blockedItemCount'] ?? 0),
            $now,
            'live',
        ));
        $this->captureProjectSnapshotOnly($ctx->tenant->id, $sprint->projectId);
    }

    /** Upsert today's project snapshot and current non-completed sprint snapshots. */
    public function captureSnapshots(string $tenantId, string $projectId, ?string $date = null): void
    {
        $project = $this->projects->find($tenantId, $projectId);
        if ($project === null) {
            return;
        }
        $date ??= Dates::day(Dates::now());
        $now = Dates::now();
        $items = $this->items->forProject($tenantId, $projectId);
        $sprints = $this->sprints->forProject($tenantId, $projectId);
        $pointsToHours = $this->pointsToHours();
        $this->history->saveSnapshot($this->snapshotFromMetrics(
            $tenantId,
            $projectId,
            'project',
            null,
            $date,
            $this->metricsForItems($items, null, $pointsToHours),
            'live',
            $now,
        ));
        $existingSprintSnapshots = [];
        foreach ($this->history->snapshotsForProject($tenantId, $projectId, 'sprint') as $snapshot) {
            $existingSprintSnapshots[$snapshot->sprintId ?? ''][] = $snapshot->date;
        }
        foreach ($sprints as $sprint) {
            if ($sprint->archived) {
                continue;
            }
            if ($sprint->status === 'completed' && !empty($existingSprintSnapshots[$sprint->id])) {
                continue; // preserve the completion snapshot and earlier sprint history
            }
            $sprintItems = array_values(array_filter($items, static fn (WorkItemDTO $i): bool => $i->sprintId === $sprint->id));
            $this->history->saveSnapshot($this->snapshotFromMetrics(
                $tenantId,
                $projectId,
                'sprint',
                $sprint->id,
                $date,
                $this->metricsForItems($sprintItems, $sprint->capacityPoints, $pointsToHours),
                'live',
                $now,
            ));
        }
    }

    private function captureProjectSnapshotOnly(string $tenantId, string $projectId, ?string $date = null): void
    {
        $project = $this->projects->find($tenantId, $projectId);
        if ($project === null) {
            return;
        }
        $date ??= Dates::day(Dates::now());
        $items = $this->items->forProject($tenantId, $projectId);
        $this->history->saveSnapshot($this->snapshotFromMetrics(
            $tenantId,
            $projectId,
            'project',
            null,
            $date,
            $this->metricsForItems($items, null, $this->pointsToHours()),
            'live',
            Dates::now(),
        ));
    }

    // ---------------------------------------------------------------------
    // Read APIs
    // ---------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function forecastSeries(AuthContextDTO $ctx, string $projectId, array $params = []): array
    {
        $project = $this->findProjectOrFail($ctx, $projectId);
        $this->access->requireView($ctx, $project->id);
        $today = Dates::day(Dates::now());
        $defaultFrom = $this->addDays($today, -30);
        [$from, $to, $interval, $maxDays] = $this->parseRange($params, $defaultFrom, $today, self::DAY_INTERVAL_MAX_DAYS, self::WEEK_INTERVAL_MAX_DAYS);
        $tenantId = $ctx->tenant->id;
        $items = $this->items->forProject($tenantId, $project->id);
        $sprints = $this->sprints->forProject($tenantId, $project->id);
        $allSnapshots = $this->history->snapshotsForProject($tenantId, $project->id, 'project');
        $persisted = [];
        foreach ($allSnapshots as $snapshot) {
            $persisted[$snapshot->date] = $snapshot;
        }
        $daily = $this->buildDailySeries($project, $items, null, $persisted, $from, $to, 'project');
        $series = $this->applyInterval($daily, $interval);
        $historyMode = count($allSnapshots) > 0 ? 'snapshots' : 'derived';
        $derivedDays = count(array_filter($daily, static fn (array $p): bool => $p['source'] === 'derived'));
        $events = $this->history->eventsForProject($tenantId, $project->id);
        $scopeEvents = $this->eventsInRange($events, $from, $to, null);

        $current = $this->metricsForItems($items, null, $this->pointsToHours());
        $velocity = $this->velocityFor($project, $sprints, $items, $events, $from, $to);
        $projection = $this->projectionFor($project, $current, $velocity);
        $cost = $this->costFor($project, $current, $projection, $series, $today);

        $insufficient = (bool) $projection['insufficientHistory'];
        return [
            'project' => $this->projectHeader($project),
            'generatedAt' => Dates::now(),
            'range' => [
                'from' => $from,
                'to' => $to,
                'interval' => $interval,
                'days' => $this->diffDays($from, $to) + 1,
                'maxDays' => $maxDays,
            ],
            'series' => $series,
            'scopeChanges' => array_map(static fn (DeliveryHistoryEventDTO $e): array => [
                'id' => $e->id,
                'date' => Dates::day($e->occurredAt),
                'type' => $e->type,
                'workItemId' => $e->workItemId,
                'sprintId' => $e->sprintId,
                'fromStatus' => $e->fromStatus,
                'toStatus' => $e->toStatus,
                'storyPoints' => $e->storyPoints,
                'pointsDelta' => $e->pointsDelta,
                'occurredAt' => $e->occurredAt,
            ], $scopeEvents),
            'velocity' => $velocity,
            'projection' => $projection,
            'cost' => $cost,
            'historyMode' => $historyMode,
            'derivedDays' => $derivedDays,
            'sufficientHistory' => !$insufficient,
            'insufficientHistory' => $insufficient,
            'fallbackNote' => 'Projects with no persisted daily snapshots use a best-effort series derived from current work item created/completed timestamps and status state.',
            'note' => $projection['message'],
        ];
    }

    /** @return array<string, mixed> */
    public function sprintBurndown(AuthContextDTO $ctx, string $sprintId, array $params = []): array
    {
        $sprint = $this->sprints->find($ctx->tenant->id, $sprintId);
        if ($sprint === null) {
            throw HttpException::notFound('Sprint not found.', 'sprint_not_found');
        }
        $project = $this->findProjectOrFail($ctx, $sprint->projectId);
        $this->access->requireView($ctx, $project->id);
        $today = Dates::day(Dates::now());
        $defaultFrom = $sprint->startDate !== '' ? $sprint->startDate : $this->addDays($today, -7);
        $defaultTo = $sprint->endDate !== '' ? $sprint->endDate : $today;
        [$from, $to, $interval, $maxDays] = $this->parseRange($params, $defaultFrom, $defaultTo, self::SPRINT_BURNDOWN_MAX_DAYS, self::WEEK_INTERVAL_MAX_DAYS);
        $tenantId = $ctx->tenant->id;
        $projectItems = $this->items->forProject($tenantId, $project->id);
        $sprintItems = array_values(array_filter($projectItems, static fn (WorkItemDTO $i): bool => $i->sprintId === $sprint->id));
        $allSnapshots = $this->history->snapshotsForProject($tenantId, $project->id, 'sprint', $sprint->id);
        $persisted = [];
        foreach ($allSnapshots as $snapshot) {
            $persisted[$snapshot->date] = $snapshot;
        }
        $daily = $this->buildDailySeries($project, $sprintItems, $sprint, $persisted, $from, $to, 'sprint');
        $capacity = $sprint->capacityPoints;
        foreach ($daily as &$point) {
            if ($point['capacityPoints'] === null && $capacity !== null) {
                $point['capacityPoints'] = $capacity;
            }
            $fraction = $this->sprintElapsedFraction($sprint->startDate !== '' ? $sprint->startDate : $from, $sprint->endDate !== '' ? $sprint->endDate : $to, $point['date']);
            $initialTotal = $this->initialScopeTotal($daily);
            $point['idealRemainingPoints'] = round($initialTotal * (1.0 - $fraction), 2);
            $point['capacityRemainingPoints'] = $capacity !== null ? round($capacity * (1.0 - $fraction), 2) : null;
        }
        unset($point);
        $series = $this->applyInterval($daily, $interval);
        $events = $this->history->eventsForProject($tenantId, $project->id);
        $sprintEvents = array_values(array_filter($this->eventsInRange($events, $from, $to, $sprint->id), static fn (DeliveryHistoryEventDTO $e): bool => $e->workItemId !== null || $e->type === 'sprint_completed' || $e->type === 'sprint_started'));
        $scopeMarkers = [];
        foreach ($series as $point) {
            if (abs($point['scopeChangePoints']) > 0 || $point['scopeAddedPoints'] > 0 || $point['scopeRemovedPoints'] > 0) {
                $scopeMarkers[] = [
                    'date' => $point['date'],
                    'pointsDelta' => $point['scopeChangePoints'],
                    'addedPoints' => $point['scopeAddedPoints'],
                    'removedPoints' => $point['scopeRemovedPoints'],
                ];
            }
        }
        $historyMode = count($allSnapshots) > 0 ? 'snapshots' : 'derived';
        $latest = $series !== [] ? $series[count($series) - 1] : null;
        $insufficient = count($allSnapshots) === 0 && $sprintItems === [] && $sprintEvents === [];
        $metrics = $this->metricsForItems($sprintItems, $capacity, $this->pointsToHours());
        $currentProjectMetrics = $this->metricsForItems($projectItems, null, $this->pointsToHours());
        $costCfg = $this->catalog->costForecast();
        $rate = $project->hourlyRate ?? $costCfg['hourlyRate'];
        $effectiveCurrency = $project->currency ?? (string) $costCfg['currency'];

        return [
            'project' => $this->projectHeader($project),
            'sprint' => [
                'id' => $sprint->id,
                'projectId' => $sprint->projectId,
                'name' => $sprint->name,
                'goal' => $sprint->goal,
                'status' => $sprint->status,
                'statusLabel' => (string) ($this->catalog->sprintStatus($sprint->status)['label'] ?? $sprint->status),
                'startDate' => $sprint->startDate,
                'endDate' => $sprint->endDate,
                'capacityPoints' => $sprint->capacityPoints,
                'startedAt' => $sprint->startedAt,
                'completedAt' => $sprint->completedAt,
                'committedPoints' => $metrics['totalPoints'],
                'completedPoints' => $metrics['completedPoints'],
                'itemCount' => $metrics['itemCount'],
                'doneCount' => $metrics['completedItemCount'],
            ],
            'generatedAt' => Dates::now(),
            'range' => [
                'from' => $from,
                'to' => $to,
                'interval' => $interval,
                'days' => $this->diffDays($from, $to) + 1,
                'maxDays' => $maxDays,
            ],
            'series' => $series,
            'scopeChanges' => $scopeMarkers,
            'events' => array_map(static fn (DeliveryHistoryEventDTO $e): array => [
                'id' => $e->id,
                'date' => Dates::day($e->occurredAt),
                'type' => $e->type,
                'workItemId' => $e->workItemId,
                'fromStatus' => $e->fromStatus,
                'toStatus' => $e->toStatus,
                'storyPoints' => $e->storyPoints,
                'pointsDelta' => $e->pointsDelta,
                'occurredAt' => $e->occurredAt,
            ], $sprintEvents),
            'summary' => [
                'remainingPoints' => $latest['remainingPoints'] ?? $metrics['remainingPoints'],
                'completedPoints' => $latest['completedPoints'] ?? $metrics['completedPoints'],
                'totalPoints' => $latest['totalPoints'] ?? $metrics['totalPoints'],
                'remainingHours' => $latest['remainingHours'] ?? $metrics['remainingHours'],
                'completedHours' => $latest['completedHours'] ?? $metrics['completedHours'],
                'totalHours' => $latest['totalHours'] ?? $metrics['totalHours'],
                'itemCount' => $metrics['itemCount'],
                'completedItemCount' => $metrics['completedItemCount'],
                'blockedItemCount' => $latest['blockedItemCount'] ?? $metrics['blockedItemCount'],
                'capacityPoints' => $capacity,
                'scopeAddedPoints' => array_sum(array_column($series, 'scopeAddedPoints')),
                'scopeRemovedPoints' => array_sum(array_column($series, 'scopeRemovedPoints')),
            ],
            'cost' => [
                'unit' => (string) ($costCfg['unit'] ?? 'currency'),
                'currency' => $effectiveCurrency,
                'hourlyRate' => $rate,
                'completedCost' => round($metrics['completedHours'] * $rate, 2),
                'remainingForecast' => round($metrics['remainingHours'] * $rate, 2),
                'projectedAtCompletion' => round($metrics['totalHours'] * $rate, 2),
                'projectRemainingPoints' => $currentProjectMetrics['remainingPoints'],
            ],
            'historyMode' => $historyMode,
            'sufficientHistory' => !$insufficient,
            'insufficientHistory' => $insufficient,
            'message' => $insufficient ? 'No sprint history yet. Plan work into the sprint or start it to record progress.' : '',
            'fallbackNote' => 'Sprints without persisted snapshots use a best-effort series derived from current sprint item created/completed timestamps.',
        ];
    }

    // ---------------------------------------------------------------------
    // Series generation and fallback derivation
    // ---------------------------------------------------------------------

    /**
     * @param WorkItemDTO[] $items
     * @param array<string, DeliverySnapshotDTO> $persisted
     * @return array<int, array<string, mixed>>
     */
    private function buildDailySeries(ProjectDTO $project, array $items, ?SprintDTO $sprint, array $persisted, string $from, string $to, string $scope): array
    {
        $sortedPersisted = $persisted;
        ksort($sortedPersisted);
        $points = [];
        $previousPersisted = null;
        foreach ($sortedPersisted as $snapshotDate => $snapshotRow) {
            if ($snapshotDate < $from) {
                $previousPersisted = $snapshotRow;
            }
        }
        $cursor = $from;
        $guard = 0;
        while ($cursor <= $to && $guard < 1000) {
            $guard++;
            $snapshot = $sortedPersisted[$cursor] ?? null;
            if ($snapshot !== null) {
                $values = $this->snapshotValues($snapshot);
                $source = $snapshot->source === 'demo' ? 'snapshot' : 'snapshot';
                $previousPersisted = $snapshot;
            } elseif ($previousPersisted !== null) {
                $values = $this->snapshotValues($previousPersisted);
                $source = 'carry_forward';
            } else {
                $values = $sprint === null
                    ? $this->deriveProjectMetrics($project, $items, $cursor)
                    : $this->deriveSprintMetrics($project, $items, $sprint, $cursor);
                $source = 'derived';
            }
            $points[] = [
                'date' => $cursor,
                'scope' => $scope,
                'source' => $source,
                'remainingPoints' => $values['remainingPoints'],
                'completedPoints' => $values['completedPoints'],
                'totalPoints' => $values['totalPoints'],
                'remainingHours' => $values['remainingHours'],
                'completedHours' => $values['completedHours'],
                'totalHours' => $values['totalHours'],
                'itemCount' => $values['itemCount'],
                'completedItemCount' => $values['completedItemCount'],
                'capacityPoints' => $values['capacityPoints'],
                'blockedItemCount' => $values['blockedItemCount'],
                'scopeAddedPoints' => 0.0,
                'scopeRemovedPoints' => 0.0,
                'scopeChangePoints' => 0.0,
            ];
            $cursor = $this->addDays($cursor, 1);
        }
        $previousTotal = null;
        foreach ($points as &$point) {
            if ($previousTotal === null) {
                $point['scopeAddedPoints'] = 0.0;
                $point['scopeRemovedPoints'] = 0.0;
                $point['scopeChangePoints'] = 0.0;
            } else {
                $delta = round($point['totalPoints'] - $previousTotal, 2);
                $point['scopeChangePoints'] = $delta;
                $point['scopeAddedPoints'] = $delta > 0 ? $delta : 0.0;
                $point['scopeRemovedPoints'] = $delta < 0 ? abs($delta) : 0.0;
            }
            $previousTotal = $point['totalPoints'];
        }
        unset($point);
        return $points;
    }

    /** @return array<string, mixed> */
    private function snapshotValues(DeliverySnapshotDTO $snapshot): array
    {
        return [
            'remainingPoints' => round($snapshot->remainingPoints, 2),
            'completedPoints' => round($snapshot->completedPoints, 2),
            'totalPoints' => round($snapshot->totalPoints, 2),
            'remainingHours' => round($snapshot->remainingHours, 2),
            'completedHours' => round($snapshot->completedHours, 2),
            'totalHours' => round($snapshot->totalHours, 2),
            'itemCount' => $snapshot->itemCount,
            'completedItemCount' => $snapshot->completedItemCount,
            'capacityPoints' => $snapshot->capacityPoints,
            'blockedItemCount' => $snapshot->blockedItemCount,
        ];
    }

    /**
     * Documented fallback for projects with no snapshots: derive a point from
     * current non-archived items that existed and were completed by the date.
     *
     * @param WorkItemDTO[] $items
     * @return array<string, float|int|null>
     */
    private function deriveProjectMetrics(ProjectDTO $project, array $items, string $date): array
    {
        $pointsToHours = $this->pointsToHours();
        $totalPoints = 0.0;
        $completedPoints = 0.0;
        $totalHours = 0.0;
        $completedHours = 0.0;
        $itemCount = 0;
        $completedCount = 0;
        $blocked = 0;
        foreach ($items as $item) {
            if ($item->archived) {
                continue;
            }
            $createdDay = $item->createdAt !== '' ? Dates::day($item->createdAt) : $date;
            if ($createdDay > $date) {
                continue;
            }
            $itemCount++;
            $points = (float) ($item->storyPoints ?? 0);
            $hours = $this->effectiveHours($item, $pointsToHours);
            $totalPoints += $points;
            $totalHours += $hours;
            $doneByDate = $this->catalog->isDoneStatus($item->status)
                && $item->completedAt !== null
                && Dates::day($item->completedAt) <= $date;
            if ($doneByDate) {
                $completedPoints += $points;
                $completedHours += $hours;
                $completedCount++;
            }
            if ($this->isBlocked($item)) {
                $blocked++;
            }
        }
        return [
            'remainingPoints' => round(max(0.0, $totalPoints - $completedPoints), 2),
            'completedPoints' => round($completedPoints, 2),
            'totalPoints' => round($totalPoints, 2),
            'remainingHours' => round(max(0.0, $totalHours - $completedHours), 2),
            'completedHours' => round($completedHours, 2),
            'totalHours' => round($totalHours, 2),
            'itemCount' => $itemCount,
            'completedItemCount' => $completedCount,
            'capacityPoints' => null,
            'blockedItemCount' => $blocked,
        ];
    }

    /**
     * @param WorkItemDTO[] $sprintItems
     * @return array<string, float|int|null>
     */
    private function deriveSprintMetrics(ProjectDTO $project, array $sprintItems, SprintDTO $sprint, string $date): array
    {
        if ($date < $sprint->startDate) {
            return [
                'remainingPoints' => 0.0,
                'completedPoints' => 0.0,
                'totalPoints' => 0.0,
                'remainingHours' => 0.0,
                'completedHours' => 0.0,
                'totalHours' => 0.0,
                'itemCount' => 0,
                'completedItemCount' => 0,
                'capacityPoints' => $sprint->capacityPoints,
                'blockedItemCount' => 0,
            ];
        }
        $metrics = $this->deriveProjectMetrics($project, $sprintItems, $date);
        $metrics['capacityPoints'] = $sprint->capacityPoints;
        return $metrics;
    }

    /**
     * @param array<int, array<string, mixed>> $daily
     * @return array<int, array<string, mixed>>
     */
    private function applyInterval(array $daily, string $interval): array
    {
        if ($interval !== 'week') {
            return array_values($daily);
        }
        $buckets = [];
        foreach ($daily as $point) {
            $ts = strtotime($point['date'] . ' 00:00:00 UTC');
            $weekKey = $ts !== false ? gmdate('o-W', $ts) : $point['date'];
            if (!isset($buckets[$weekKey])) {
                $buckets[$weekKey] = $point;
                $buckets[$weekKey]['bucketStart'] = $point['date'];
                continue;
            }
            $bucket = $buckets[$weekKey];
            $bucket['date'] = $point['date'];
            $bucket['bucketEnd'] = $point['date'];
            $bucket['remainingPoints'] = $point['remainingPoints'];
            $bucket['completedPoints'] = $point['completedPoints'];
            $bucket['totalPoints'] = $point['totalPoints'];
            $bucket['remainingHours'] = $point['remainingHours'];
            $bucket['completedHours'] = $point['completedHours'];
            $bucket['totalHours'] = $point['totalHours'];
            $bucket['itemCount'] = $point['itemCount'];
            $bucket['completedItemCount'] = $point['completedItemCount'];
            $bucket['capacityPoints'] = $point['capacityPoints'];
            $bucket['blockedItemCount'] = $point['blockedItemCount'];
            $bucket['scopeAddedPoints'] = round((float) $bucket['scopeAddedPoints'] + (float) $point['scopeAddedPoints'], 2);
            $bucket['scopeRemovedPoints'] = round((float) $bucket['scopeRemovedPoints'] + (float) $point['scopeRemovedPoints'], 2);
            $bucket['scopeChangePoints'] = round((float) $bucket['scopeChangePoints'] + (float) $point['scopeChangePoints'], 2);
            $bucket['source'] = $point['source'];
            if (isset($point['idealRemainingPoints'])) {
                $bucket['idealRemainingPoints'] = $point['idealRemainingPoints'];
                $bucket['capacityRemainingPoints'] = $point['capacityRemainingPoints'];
            }
            $buckets[$weekKey] = $bucket;
        }
        return array_values($buckets);
    }

    // ---------------------------------------------------------------------
    // Velocity, projection and cost
    // ---------------------------------------------------------------------

    /**
     * @param SprintDTO[] $sprints
     * @param WorkItemDTO[] $items
     * @param DeliveryHistoryEventDTO[] $events
     * @return array<string, mixed>
     */
    private function velocityFor(ProjectDTO $project, array $sprints, array $items, array $events, string $from, string $to): array
    {
        $pointsToHours = $this->pointsToHours();
        $eventsBySprint = [];
        foreach ($events as $event) {
            if ($event->type === 'sprint_completed' && $event->sprintId !== null) {
                if (!isset($eventsBySprint[$event->sprintId]) || $eventsBySprint[$event->sprintId]->occurredAt < $event->occurredAt) {
                    $eventsBySprint[$event->sprintId] = $event;
                }
            }
        }
        $completed = array_values(array_filter($sprints, static fn (SprintDTO $s): bool => !$s->archived && $s->status === 'completed'));
        usort($completed, static fn (SprintDTO $a, SprintDTO $b): int => strcmp($a->endDate, $b->endDate) ?: strcmp($a->startDate, $b->startDate));
        $rows = [];
        $velocities = [];
        $committedSum = 0.0;
        $completedSum = 0.0;
        $committedHoursSum = 0.0;
        $completedHoursSum = 0.0;
        foreach ($completed as $sprint) {
            $event = $eventsBySprint[$sprint->id] ?? null;
            if ($event !== null) {
                $m = $event->metrics;
                $committed = (float) ($m['committedPoints'] ?? 0);
                $done = (float) ($m['completedPoints'] ?? 0);
                $committedHours = (float) ($m['committedHours'] ?? 0);
                $completedHours = (float) ($m['completedHours'] ?? 0);
                $itemCount = (int) ($m['itemCount'] ?? 0);
                $doneCount = (int) ($m['completedItemCount'] ?? 0);
                $source = 'event';
            } else {
                $sprintItems = array_values(array_filter($items, static fn (WorkItemDTO $i): bool => !$i->archived && $i->sprintId === $sprint->id));
                $m = $this->metricsForItems($sprintItems, $sprint->capacityPoints, $pointsToHours);
                $committed = (float) $m['totalPoints'];
                $done = (float) $m['completedPoints'];
                $committedHours = (float) $m['totalHours'];
                $completedHours = (float) $m['completedHours'];
                $itemCount = (int) $m['itemCount'];
                $doneCount = (int) $m['completedItemCount'];
                $source = 'derived';
            }
            $rows[] = [
                'sprintId' => $sprint->id,
                'name' => $sprint->name,
                'startDate' => $sprint->startDate,
                'endDate' => $sprint->endDate,
                'completedAt' => $sprint->completedAt,
                'capacityPoints' => $sprint->capacityPoints,
                'committedPoints' => round($committed, 2),
                'completedPoints' => round($done, 2),
                'committedHours' => round($committedHours, 2),
                'completedHours' => round($completedHours, 2),
                'variancePoints' => round($done - $committed, 2),
                'completionPercent' => $committed > 0 ? (int) round(($done / $committed) * 100) : 0,
                'itemCount' => $itemCount,
                'doneCount' => $doneCount,
                'source' => $source,
            ];
            $velocities[] = $done;
            $committedSum += $committed;
            $completedSum += $done;
            $committedHoursSum += $committedHours;
            $completedHoursSum += $completedHours;
        }
        $count = count($velocities);
        $average = $count > 0 ? array_sum($velocities) / $count : null;
        $window = $count > 0 ? array_slice($velocities, max(0, $count - 3)) : [];
        $rollingAverage = $window !== [] ? array_sum($window) / count($window) : null;
        $trend = 'insufficient_history';
        $trendDelta = null;
        if ($count >= 2) {
            $latest = $velocities[$count - 1];
            $prior = $count >= 2 ? array_slice($velocities, max(0, $count - 4), $count - 1) : [];
            $priorAvg = $prior !== [] ? array_sum($prior) / count($prior) : $velocities[$count - 2];
            $trendDelta = round($latest - $priorAvg, 2);
            if ($trendDelta > 0.5) {
                $trend = 'up';
            } elseif ($trendDelta < -0.5) {
                $trend = 'down';
            } else {
                $trend = 'flat';
            }
        }
        // Remaining sprints forecast from the current project scope.
        $current = $this->metricsForItems($items, null, $pointsToHours);
        $remaining = max(0.0, $current['remainingPoints']);
        $forecast = null;
        if ($count > 0 && $average !== null && $average > 0) {
            $positive = array_values(array_filter($velocities, static fn (float $v): bool => $v > 0));
            $highVelocity = $positive !== [] ? max($positive) : $average * 1.25;
            $lowVelocity = $positive !== [] ? min($positive) : $average * 0.75;
            if ($count === 1) {
                $lowVelocity = $average * 0.75;
                $highVelocity = $average * 1.25;
            }
            $lowVelocity = max(0.01, $lowVelocity);
            $highVelocity = max($lowVelocity, $highVelocity);
            $forecast = [
                'remainingPoints' => round($remaining, 2),
                'averageVelocity' => round($average, 2),
                'lowVelocity' => round($lowVelocity, 2),
                'highVelocity' => round($highVelocity, 2),
                'expectedSprints' => $remaining <= 0 ? 0 : (int) ceil($remaining / $average),
                'optimisticSprints' => $remaining <= 0 ? 0 : (int) ceil($remaining / $highVelocity),
                'pessimisticSprints' => $remaining <= 0 ? 0 : (int) ceil($remaining / $lowVelocity),
            ];
        }
        return [
            'sprints' => $rows,
            'completedSprintCount' => $count,
            'averageCompletedPoints' => $average !== null ? round($average, 2) : null,
            'rollingAveragePoints' => $rollingAverage !== null ? round($rollingAverage, 2) : null,
            'rollingWindowSprints' => count($window),
            'trend' => $trend,
            'trendDelta' => $trendDelta,
            'trendDescription' => match ($trend) {
                'up' => 'Completed velocity is trending up.',
                'down' => 'Completed velocity is trending down.',
                'flat' => 'Completed velocity is broadly flat.',
                default => 'At least two completed sprints are needed to describe a velocity trend.',
            },
            'committedPoints' => round($committedSum, 2),
            'completedPoints' => round($completedSum, 2),
            'committedVsCompletedVariance' => round($completedSum - $committedSum, 2),
            'committedVsCompletedVariancePercent' => $committedSum > 0 ? round((($completedSum - $committedSum) / $committedSum) * 100, 1) : null,
            'committedHours' => round($committedHoursSum, 2),
            'completedHours' => round($completedHoursSum, 2),
            'remainingSprints' => $forecast,
            'note' => 'Velocity uses completed sprints; remaining-sprint forecasts use delivered throughput and are estimates, not commitments.',
        ];
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $velocity
     * @return array<string, mixed>
     */
    private function projectionFor(ProjectDTO $project, array $current, array $velocity): array
    {
        $remainingPoints = max(0.0, (float) $current['remainingPoints']);
        $sprintDays = max(1, $project->sprintLengthDays);
        $today = Dates::day(Dates::now());
        $positive = array_values(array_filter($velocity['sprints'], static fn (array $row): bool => (float) $row['completedPoints'] > 0));
        $average = $velocity['averageCompletedPoints'];
        $hasVelocity = count($positive) >= 1 && $average !== null && $average > 0;
        // Use every completed sprint (including zero-completion ones) for the expected average,
        // but positive sprints for optimistic/pessimistic bounds.
        $allCompleted = array_map(static fn (array $row): float => (float) $row['completedPoints'], $velocity['sprints']);
        if ((int) $current['itemCount'] === 0 && $velocity['completedSprintCount'] === 0) {
            return [
                'remainingPoints' => 0.0,
                'remainingHours' => 0.0,
                'sprintLengthDays' => $sprintDays,
                'expectedSprints' => null,
                'optimisticSprints' => null,
                'pessimisticSprints' => null,
                'expectedCompletionDate' => null,
                'rangeStartDate' => null,
                'rangeEndDate' => null,
                'confidence' => 'insufficient',
                'basis' => 'no_history',
                'insufficientHistory' => true,
                'message' => 'No delivery history yet. Create work items and complete a sprint to build a completion projection.',
                'target' => $this->targetComparison($project, null, null, null, false),
                'fallback' => false,
            ];
        }
        if ($remainingPoints <= 0) {
            return [
                'remainingPoints' => 0.0,
                'remainingHours' => round(max(0.0, (float) $current['remainingHours']), 2),
                'sprintLengthDays' => $sprintDays,
                'expectedSprints' => 0,
                'optimisticSprints' => 0,
                'pessimisticSprints' => 0,
                'expectedCompletionDate' => $today,
                'rangeStartDate' => $today,
                'rangeEndDate' => $today,
                'confidence' => 'high',
                'basis' => 'all_remaining_work_completed',
                'insufficientHistory' => false,
                'message' => 'All current scope is already completed.',
                'target' => $this->targetComparison($project, $today, $today, $today, true),
                'fallback' => false,
            ];
        }
        if (!$hasVelocity) {
            $target = $this->targetComparison($project, null, null, null, false);
            return [
                'remainingPoints' => round($remainingPoints, 2),
                'remainingHours' => round(max(0.0, (float) $current['remainingHours']), 2),
                'sprintLengthDays' => $sprintDays,
                'expectedSprints' => null,
                'optimisticSprints' => null,
                'pessimisticSprints' => null,
                'expectedCompletionDate' => null,
                'rangeStartDate' => null,
                'rangeEndDate' => null,
                'confidence' => 'insufficient',
                'basis' => 'insufficient_history',
                'insufficientHistory' => true,
                'message' => 'Not enough completed-sprint history to project a completion range. Complete a sprint with estimated work to establish velocity.',
                'target' => $target,
                'fallback' => false,
            ];
        }
        $avg = (float) $average;
        $positiveVelocities = array_map(static fn (array $row): float => (float) $row['completedPoints'], $positive);
        $highVelocity = max($positiveVelocities);
        $lowVelocity = min($positiveVelocities);
        if (count($velocity['sprints']) === 1 || $lowVelocity <= 0) {
            $lowVelocity = $avg * 0.75;
            $highVelocity = $avg * 1.25;
        }
        $expectedSprints = (int) ceil($remainingPoints / $avg);
        $optimisticSprints = max(1, (int) ceil($remainingPoints / max(0.01, $highVelocity)));
        $pessimisticSprints = max($expectedSprints, (int) ceil($remainingPoints / max(0.01, $lowVelocity)));
        $expectedDate = $this->addDays($today, max(0, $expectedSprints) * $sprintDays);
        $rangeStart = $this->addDays($today, max(0, $optimisticSprints) * $sprintDays);
        $rangeEnd = $this->addDays($today, max(0, $pessimisticSprints) * $sprintDays);
        if ($rangeStart > $rangeEnd) {
            [$rangeStart, $rangeEnd] = [$rangeEnd, $rangeStart];
        }
        $count = count($allCompleted);
        $confidence = 'low';
        if ($count >= 3) {
            $spread = $avg > 0 ? (max($positiveVelocities) - min($positiveVelocities)) / $avg : 1.0;
            $confidence = $spread <= 0.35 ? 'high' : 'medium';
        } elseif ($count >= 2) {
            $confidence = 'medium';
        }
        if ((int) $current['unestimatedItems'] > 0) {
            $confidence = $confidence === 'high' ? 'medium' : $confidence;
        }
        $target = $this->targetComparison($project, $expectedDate, $rangeStart, $rangeEnd, true);
        return [
            'remainingPoints' => round($remainingPoints, 2),
            'remainingHours' => round(max(0.0, (float) $current['remainingHours']), 2),
            'sprintLengthDays' => $sprintDays,
            'expectedSprints' => $expectedSprints,
            'optimisticSprints' => $optimisticSprints,
            'pessimisticSprints' => $pessimisticSprints,
            'expectedCompletionDate' => $expectedDate,
            'rangeStartDate' => $rangeStart,
            'rangeEndDate' => $rangeEnd,
            'confidence' => $confidence,
            'basis' => 'completed_sprint_velocity',
            'velocityUsed' => round($avg, 2),
            'optimisticVelocity' => round($highVelocity, 2),
            'pessimisticVelocity' => round($lowVelocity, 2),
            'insufficientHistory' => false,
            'message' => sprintf(
                'Projected completion between %s and %s (expected %s) based on %d completed sprint(s).',
                $rangeStart,
                $rangeEnd,
                $expectedDate,
                $count
            ),
            'target' => $target,
            'fallback' => false,
        ];
    }

    /** @return array<string, mixed>|null */
    private function targetComparison(ProjectDTO $project, ?string $expectedDate, ?string $rangeStart, ?string $rangeEnd, bool $hasProjection): ?array
    {
        $targetDate = $project->targetDate;
        if ($targetDate === null || $targetDate === '') {
            return null;
        }
        if (!$hasProjection || $expectedDate === null) {
            return [
                'targetDate' => $targetDate,
                'status' => 'unknown',
                'expectedCompletionDate' => null,
                'rangeStartDate' => null,
                'rangeEndDate' => null,
                'bufferDays' => null,
                'rangeMeetsTarget' => null,
                'message' => 'A target date is set, but there is not enough history to compare it with a projection yet.',
            ];
        }
        $bufferDays = $this->diffDays($expectedDate, $targetDate);
        $status = $expectedDate <= $targetDate ? 'on_track' : 'at_risk';
        return [
            'targetDate' => $targetDate,
            'status' => $status,
            'expectedCompletionDate' => $expectedDate,
            'rangeStartDate' => $rangeStart,
            'rangeEndDate' => $rangeEnd,
            'bufferDays' => $bufferDays,
            'rangeMeetsTarget' => $rangeEnd !== null && $rangeEnd <= $targetDate,
            'message' => $status === 'on_track'
                ? sprintf('Expected completion %s has %d day(s) of buffer before the target %s.', $expectedDate, $bufferDays, $targetDate)
                : sprintf('Expected completion %s is %d day(s) after the target %s.', $expectedDate, abs($bufferDays), $targetDate),
        ];
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $projection
     * @param array<int, array<string, mixed>> $series
     * @return array<string, mixed>
     */
    private function costFor(ProjectDTO $project, array $current, array $projection, array $series, string $today): array
    {
        $cfg = $this->catalog->costForecast();
        $rate = $project->hourlyRate ?? (float) $cfg['hourlyRate'];
        $unit = (string) ($cfg['unit'] ?? 'currency');
        $currency = $project->currency ?? (string) $cfg['currency'];
        $completedHours = (float) $current['completedHours'];
        $remainingHours = (float) $current['remainingHours'];
        $totalHours = (float) $current['totalHours'];
        $completedCost = round($completedHours * $rate, 2);
        $remainingCost = round($remainingHours * $rate, 2);
        $projectedCost = round($totalHours * $rate, 2);
        $rows = [];
        foreach ($series as $point) {
            if ($point['date'] > $today) {
                continue;
            }
            $rows[] = [
                'date' => $point['date'],
                'kind' => 'actual',
                'actualCost' => round((float) $point['completedHours'] * $rate, 2),
                'actualHours' => round((float) $point['completedHours'], 2),
                'actualCompletedPoints' => round((float) $point['completedPoints'], 2),
                'forecastCost' => null,
                'forecastCostLow' => null,
                'forecastCostHigh' => null,
                'forecastHours' => null,
            ];
        }
        $expectedDate = $projection['expectedCompletionDate'] ?? null;
        $rangeStart = $projection['rangeStartDate'] ?? null;
        $rangeEnd = $projection['rangeEndDate'] ?? null;
        if (!$projection['insufficientHistory'] && $expectedDate !== null && $rangeEnd !== null && $remainingHours > 0) {
            $finished = is_string($projection['basis'] ?? null) && $projection['basis'] === 'all_remaining_work_completed';
            if ($finished) {
                $rows[] = [
                    'date' => $expectedDate,
                    'kind' => 'forecast',
                    'actualCost' => null,
                    'actualHours' => null,
                    'actualCompletedPoints' => null,
                    'forecastCost' => $projectedCost,
                    'forecastCostLow' => $projectedCost,
                    'forecastCostHigh' => $projectedCost,
                    'forecastHours' => round($totalHours, 2),
                ];
            } else {
                $endDate = max($expectedDate, $rangeEnd);
                $step = max(1, (int) ceil(max(1, $this->diffDays($today, $endDate)) / 12));
                $cursor = $this->addDays($today, min($step, max(1, $this->diffDays($today, $rangeEnd))));
                $guard = 0;
                $dates = [];
                while ($cursor <= $endDate && $guard < 32) {
                    $guard++;
                    $dates[] = $cursor;
                    $cursor = $this->addDays($cursor, $step);
                }
                if ($dates === [] || end($dates) !== $endDate) {
                    $dates[] = $endDate;
                }
                foreach (array_unique($dates) as $date) {
                    $expectedFraction = $this->dateProgressFraction($today, $expectedDate, $date);
                    $lowFraction = $this->dateProgressFraction($today, $rangeEnd, $date);
                    $highFraction = $rangeStart !== null ? $this->dateProgressFraction($today, $rangeStart, $date) : $expectedFraction;
                    $costAt = static fn (float $fraction): float => round($completedCost + $remainingCost * min(1.0, max(0.0, $fraction)), 2);
                    $hoursAt = static fn (float $fraction): float => round($completedHours + $remainingHours * min(1.0, max(0.0, $fraction)), 2);
                    $rows[] = [
                        'date' => $date,
                        'kind' => 'forecast',
                        'actualCost' => null,
                        'actualHours' => null,
                        'actualCompletedPoints' => null,
                        'forecastCost' => $costAt($expectedFraction),
                        'forecastCostLow' => $costAt($lowFraction),
                        'forecastCostHigh' => $costAt($highFraction),
                        'forecastHours' => $hoursAt($expectedFraction),
                    ];
                }
            }
        }
        $targetCost = null;
        $target = $projection['target'] ?? null;
        if (is_array($target) && $target['status'] !== 'unknown' && $target['targetDate'] !== null && $expectedDate !== null) {
            $seconds = $this->diffDays($today, (string) $target['targetDate']);
            $fraction = $this->dateProgressFraction($today, $expectedDate, (string) $target['targetDate']);
            $targetCost = [
                'targetDate' => $target['targetDate'],
                'projectedCostAtTarget' => round($completedCost + $remainingCost * min(1.0, max(0.0, $fraction)), 2),
                'projectedHoursAtTarget' => round($completedHours + $remainingHours * min(1.0, max(0.0, $fraction)), 2),
                'progressFraction' => round($fraction, 3),
                'daysFromToday' => $seconds,
                'status' => $target['status'],
            ];
        }
        return [
            'unit' => $unit,
            'currency' => $currency,
            'hourlyRate' => $rate,
            'pointsToHours' => $this->pointsToHours(),
            'completedCost' => $completedCost,
            'remainingForecast' => $remainingCost,
            'projectedAtCompletion' => $projectedCost,
            'totalHours' => round($totalHours, 2),
            'completedHours' => round($completedHours, 2),
            'remainingHours' => round($remainingHours, 2),
            'unestimatedItems' => (int) $current['unestimatedItems'],
            'targetComparison' => $targetCost,
            'series' => $rows,
            'note' => sprintf(
                'Costs use the project hourly rate (%s %s/h) and %s cost unit. The model is unit-agnostic so abstract token units can replace currency through configuration.',
                $currency,
                number_format($rate, 2, '.', ''),
                $unit
            ),
        ];
    }

    // ---------------------------------------------------------------------
    // Metric helpers
    // ---------------------------------------------------------------------

    /**
     * @param WorkItemDTO[] $items
     * @return array<string, float|int|null>
     */
    private function metricsForItems(array $items, ?int $capacityPoints, float $pointsToHours): array
    {
        $totalPoints = 0.0;
        $completedPoints = 0.0;
        $totalHours = 0.0;
        $completedHours = 0.0;
        $itemCount = 0;
        $completedCount = 0;
        $blocked = 0;
        $unestimated = 0;
        foreach ($items as $item) {
            if ($item->archived) {
                continue;
            }
            $itemCount++;
            $points = (float) ($item->storyPoints ?? 0);
            if ($item->storyPoints === null && $item->estimateHours === null) {
                $unestimated++;
            }
            $hours = $this->effectiveHours($item, $pointsToHours);
            $totalPoints += $points;
            $totalHours += $hours;
            if ($this->catalog->isDoneStatus($item->status)) {
                $completedPoints += $points;
                $completedHours += $hours;
                $completedCount++;
            }
            if ($this->isBlocked($item)) {
                $blocked++;
            }
        }
        return [
            'remainingPoints' => round(max(0.0, $totalPoints - $completedPoints), 2),
            'completedPoints' => round($completedPoints, 2),
            'totalPoints' => round($totalPoints, 2),
            'remainingHours' => round(max(0.0, $totalHours - $completedHours), 2),
            'completedHours' => round($completedHours, 2),
            'totalHours' => round($totalHours, 2),
            'itemCount' => $itemCount,
            'completedItemCount' => $completedCount,
            'capacityPoints' => $capacityPoints,
            'blockedItemCount' => $blocked,
            'unestimatedItems' => $unestimated,
        ];
    }

    private function effectiveHours(WorkItemDTO $item, float $pointsToHours): float
    {
        if ($item->estimateHours !== null) {
            return (float) $item->estimateHours;
        }
        if ($item->storyPoints !== null) {
            return (float) $item->storyPoints * $pointsToHours;
        }
        return 0.0;
    }

    private function isBlocked(WorkItemDTO $item): bool
    {
        foreach ($item->labels as $label) {
            $text = strtolower(trim((string) $label));
            if ($text === 'blocked' || $text === 'impediment' || str_starts_with($text, 'blocked:') || str_starts_with($text, 'blocked-')) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed> */
    private function snapshotFromMetrics(
        string $tenantId,
        string $projectId,
        string $scope,
        ?string $sprintId,
        string $date,
        array $metrics,
        string $source,
        string $recordedAt,
    ): DeliverySnapshotDTO {
        return new DeliverySnapshotDTO(
            Ids::new('phs'),
            $tenantId,
            $projectId,
            $sprintId,
            $scope,
            $date,
            (float) $metrics['remainingPoints'],
            (float) $metrics['completedPoints'],
            (float) $metrics['totalPoints'],
            (float) $metrics['remainingHours'],
            (float) $metrics['completedHours'],
            (float) $metrics['totalHours'],
            (int) $metrics['itemCount'],
            (int) $metrics['completedItemCount'],
            $metrics['capacityPoints'] !== null ? (int) $metrics['capacityPoints'] : null,
            (int) $metrics['blockedItemCount'],
            $recordedAt,
            $source,
        );
    }

    /**
     * @param DeliveryHistoryEventDTO[] $events
     * @return DeliveryHistoryEventDTO[]
     */
    private function eventsInRange(array $events, string $from, string $to, ?string $sprintId): array
    {
        $out = [];
        foreach ($events as $event) {
            $day = Dates::day($event->occurredAt);
            if ($day < $from || $day > $to) {
                continue;
            }
            if ($sprintId !== null && $event->sprintId !== $sprintId && $event->fromSprintId !== $sprintId && $event->toSprintId !== $sprintId) {
                continue;
            }
            $out[] = $event;
        }
        usort($out, static fn (DeliveryHistoryEventDTO $a, DeliveryHistoryEventDTO $b): int => strcmp($a->occurredAt, $b->occurredAt));
        return $out;
    }

    // ---------------------------------------------------------------------
    // Range, date and identity helpers
    // ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $params
     * @return array{0:string,1:string,2:string,3:int}
     */
    private function parseRange(array $params, string $defaultFrom, string $defaultTo, int $maxDaysDay, int $maxDaysWeek): array
    {
        $from = trim((string) ($params['from'] ?? ''));
        $to = trim((string) ($params['to'] ?? ''));
        $from = $from !== '' ? $from : $defaultFrom;
        $to = $to !== '' ? $to : $defaultTo;
        $interval = strtolower(trim((string) ($params['interval'] ?? 'day')));
        if ($interval === '') {
            $interval = 'day';
        }
        $errors = [];
        if (!$this->isDate($from)) {
            $errors['from'] = 'Enter a valid from date (YYYY-MM-DD).';
        }
        if (!$this->isDate($to)) {
            $errors['to'] = 'Enter a valid to date (YYYY-MM-DD).';
        }
        if (!in_array($interval, ['day', 'week'], true)) {
            $errors['interval'] = 'Select a valid interval (day or week).';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($from > $to) {
            throw HttpException::validation(['to' => 'The to date must be on or after the from date.']);
        }
        $days = $this->diffDays($from, $to) + 1;
        $maxDays = $interval === 'week' ? $maxDaysWeek : $maxDaysDay;
        if ($days > $maxDays) {
            throw HttpException::validation(['to' => sprintf('The date range cannot exceed %d days for the %s interval.', $maxDays, $interval)]);
        }
        return [$from, $to, $interval, $maxDays];
    }

    private function isDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return false;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private function addDays(string $date, int $days): string
    {
        $ts = strtotime($date . ' 00:00:00 UTC');
        if ($ts === false) {
            $ts = time();
        }
        return gmdate('Y-m-d', $ts + $days * 86400);
    }

    private function diffDays(string $from, string $to): int
    {
        $a = strtotime($from . ' 00:00:00 UTC');
        $b = strtotime($to . ' 00:00:00 UTC');
        if ($a === false || $b === false) {
            return 0;
        }
        return (int) round(($b - $a) / 86400);
    }

    private function sprintElapsedFraction(string $startDate, string $endDate, string $date): float
    {
        $total = $this->diffDays($startDate, $endDate);
        if ($total <= 0) {
            return $date >= $endDate ? 1.0 : 0.0;
        }
        $elapsed = $this->diffDays($startDate, $date);
        return min(1.0, max(0.0, $elapsed / $total));
    }

    /** @param array<int, array<string, mixed>> $daily */
    private function initialScopeTotal(array $daily): float
    {
        foreach ($daily as $point) {
            if ((float) $point['totalPoints'] > 0) {
                return (float) $point['totalPoints'];
            }
        }
        return 0.0;
    }

    private function dateProgressFraction(string $from, string $completionDate, string $date): float
    {
        if ($date <= $from) {
            return 0.0;
        }
        $total = $this->diffDays($from, $completionDate);
        if ($total <= 0) {
            return $date >= $completionDate ? 1.0 : 0.0;
        }
        return min(1.0, max(0.0, $this->diffDays($from, $date) / $total));
    }

    private function pointsToHours(): float
    {
        return (float) $this->catalog->costForecast()['pointsToHours'];
    }

    private function findProjectOrFail(AuthContextDTO $ctx, string $id): ProjectDTO
    {
        $project = $this->projects->find($ctx->tenant->id, $id);
        if ($project === null) {
            throw HttpException::notFound('Project not found.', 'project_not_found');
        }
        return $project;
    }

    /** @return array<string, mixed> */
    private function projectHeader(ProjectDTO $project): array
    {
        $type = $this->catalog->projectType($project->type) ?? [];
        return [
            'id' => $project->id,
            'key' => $project->key,
            'name' => $project->name,
            'type' => $project->type,
            'typeLabel' => (string) ($type['label'] ?? $project->type),
            'startDate' => $project->startDate,
            'targetDate' => $project->targetDate,
            'sprintLengthDays' => $project->sprintLengthDays,
            'hourlyRate' => $project->hourlyRate,
            'currency' => $project->currency ?? $this->catalog->costForecast()['currency'],
            'configuredCurrency' => $project->currency,
            'archived' => $project->archived,
        ];
    }
}
