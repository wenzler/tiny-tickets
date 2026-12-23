<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\CeremonySessionRepositoryInterface;
use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\SprintRepositoryInterface;
use TinyTickets\Contracts\WorkItemRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\SprintDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Dto\WorkItemDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ProjectCatalog;

/**
 * Scrum sprint lifecycle: planning room, sprint creation, start, review
 * checklist, retrospective notes and completion with carry-over handling.
 */
final class SprintService
{
    public function __construct(
        private readonly SprintRepositoryInterface $sprints,
        private readonly ProjectRepositoryInterface $projects,
        private readonly WorkItemRepositoryInterface $items,
        private readonly WorkItemService $workItems,
        private readonly ProjectCatalog $catalog,
        private readonly ProjectAccessService $access,
        private readonly ?CeremonySessionRepositoryInterface $ceremonySessions = null,
        private readonly ?ProjectInsightsService $insights = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function listForProject(AuthContextDTO $ctx, string $projectId): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireView($ctx, $project->id);
        $rows = [];
        foreach ($this->sprints->forProject($ctx->tenant->id, $project->id) as $sprint) {
            if ($sprint->archived) {
                continue;
            }
            $rows[] = $this->transform($sprint, $project->key, $ctx, $project);
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($b['startDate'], $a['startDate']));
        return [
            'project' => $this->projectHeader($project) + ['access' => $this->access->projectAccessMap($ctx, $project)],
            'sprints' => $rows,
            'supportsSprints' => $this->catalog->supports($project->type, 'sprints'),
            'total' => count($rows),
            'access' => $this->access->projectAccessMap($ctx, $project),
        ];
    }

    /** @return array<string, mixed> */
    public function planning(AuthContextDTO $ctx, string $projectId): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireView($ctx, $project->id);
        if (!$this->catalog->supports($project->type, 'sprints')) {
            throw HttpException::conflict('Sprint planning is only available for Scrum projects.', 'sprints_not_supported');
        }
        $tenantId = $ctx->tenant->id;
        $active = null;
        $planned = [];
        $completed = [];
        foreach ($this->sprints->forProject($tenantId, $project->id) as $sprint) {
            if ($sprint->archived) {
                continue;
            }
            if ($sprint->status === 'active') {
                $active = $sprint;
            } elseif ($sprint->status === 'planned') {
                $planned[] = $sprint;
            } elseif ($sprint->status === 'completed') {
                $completed[] = $sprint;
            }
        }
        $backlog = $this->workItems->list($ctx, ['projectId' => $project->id, 'sprintId' => 'none'])['rows'];
        $activeRows = $active !== null
            ? $this->workItems->list($ctx, ['projectId' => $project->id, 'sprintId' => $active->id])['rows']
            : [];
        $plannedBySprint = [];
        foreach ($planned as $sprint) {
            $plannedBySprint[] = $this->transform($sprint, $project->key, $ctx, $project) + [
                'items' => $this->workItems->list($ctx, ['projectId' => $project->id, 'sprintId' => $sprint->id])['rows'],
            ];
        }
        usort($completed, static fn (SprintDTO $a, SprintDTO $b): int => strcmp($b->endDate, $a->endDate));
        return [
            'project' => $this->projectHeader($project) + ['access' => $this->access->projectAccessMap($ctx, $project)],
            'activeSprint' => $active !== null ? $this->transform($active, $project->key, $ctx, $project) + ['items' => $activeRows] : null,
            'plannedSprints' => $plannedBySprint,
            'completedSprints' => array_map(fn (SprintDTO $s): array => $this->transform($s, $project->key, $ctx, $project), array_slice($completed, 0, 5)),
            'backlog' => $backlog,
            'pushableStatuses' => $this->catalog->statusesFor($project->type),
            'planningTechniques' => $this->catalog->planningTechniques(),
            'definitionOfDone' => $this->catalog->definitionOfDone(),
            'sprintLengthDays' => $project->sprintLengthDays,
            'totalBacklog' => count($backlog),
            'permissions' => [
                'canCeremony' => $this->access->canCeremony($ctx, $project->id) && !$project->archived,
                'canWork' => $this->access->canWork($ctx, $project->id) && !$project->archived,
            ],
            'access' => $this->access->projectAccessMap($ctx, $project),
        ];
    }

    public function create(AuthContextDTO $ctx, string $projectId, array $input): SprintDTO
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireCeremony($ctx, $project->id);
        $this->requireScrum($project);
        if ($project->archived) {
            throw HttpException::conflict('Archived projects are read-only.', 'project_archived');
        }
        $errors = [];
        $clean = $this->validate($input, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $sprint = new SprintDTO(
            Ids::new('spr'),
            $ctx->tenant->id,
            $project->id,
            $clean['name'],
            $clean['goal'],
            'planned',
            $clean['startDate'],
            $clean['endDate'],
            $clean['capacityPoints'],
            $this->catalog->initialReviewChecklist(),
            '',
            '',
            null,
            null,
            $now,
            $now,
            false,
        );
        $this->sprints->save($sprint);
        return $sprint;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): SprintDTO
    {
        $sprint = $this->findOrFail($ctx, $id);
        $project = $this->projectOrFail($ctx, $sprint->projectId);
        $this->access->requireCeremony($ctx, $project->id);
        if ($sprint->archived || $sprint->status === 'completed') {
            throw HttpException::conflict('Completed sprints are read-only.', 'sprint_completed');
        }
        $raw = array_merge($sprint->toArray(), $input);
        $errors = [];
        $clean = $this->validate($raw, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $sprint->name = $clean['name'];
        $sprint->goal = $clean['goal'];
        $sprint->startDate = $clean['startDate'];
        $sprint->endDate = $clean['endDate'];
        $sprint->capacityPoints = $clean['capacityPoints'];
        $sprint->updatedAt = Dates::now();
        $this->sprints->save($sprint);
        return $sprint;
    }

    public function start(AuthContextDTO $ctx, string $id): SprintDTO
    {
        $sprint = $this->findOrFail($ctx, $id);
        $project = $this->projectOrFail($ctx, $sprint->projectId);
        $this->access->requireCeremony($ctx, $project->id);
        $this->requireScrum($project);
        if ($sprint->status !== 'planned') {
            throw HttpException::conflict('Only planned sprints can be started.', 'sprint_not_planned');
        }
        foreach ($this->sprints->forProject($ctx->tenant->id, $project->id) as $other) {
            if ($other->id !== $sprint->id && $other->status === 'active' && !$other->archived) {
                throw HttpException::conflict(sprintf('%s is already active. Complete it before starting another sprint.', $other->name), 'sprint_already_active');
            }
        }
        $now = Dates::now();
        $sprint->status = 'active';
        $sprint->startedAt = $now;
        $sprint->updatedAt = $now;
        $this->sprints->save($sprint);
        $this->insights?->recordSprintStarted($ctx, $sprint);
        return $sprint;
    }

    public function complete(AuthContextDTO $ctx, string $id, array $input): SprintDTO
    {
        $sprint = $this->findOrFail($ctx, $id);
        $project = $this->projectOrFail($ctx, $sprint->projectId);
        $this->access->requireCeremony($ctx, $project->id);
        $this->requireScrum($project);
        if ($sprint->status !== 'active') {
            throw HttpException::conflict('Only the active sprint can be completed.', 'sprint_not_active');
        }
        $errors = [];
        $checklist = $this->catalog->initialReviewChecklist();
        if (is_array($input['reviewChecklist'] ?? null)) {
            foreach ($checklist as $itemId => $_) {
                $row = $input['reviewChecklist'][$itemId] ?? null;
                if (is_array($row)) {
                    $checklist[$itemId] = [
                        'checked' => (bool) ($row['checked'] ?? false),
                        'notes' => mb_substr(trim((string) ($row['notes'] ?? '')), 0, 1000),
                    ];
                }
            }
        }
        $reviewNotes = trim((string) ($input['reviewNotes'] ?? ''));
        if (mb_strlen($reviewNotes) > 5000) {
            $errors['reviewNotes'] = 'Review notes must be 5000 characters or fewer.';
        }
        $retrospective = trim((string) ($input['retrospective'] ?? ''));
        if (mb_strlen($retrospective) > 5000) {
            $errors['retrospective'] = 'Retrospective notes must be 5000 characters or fewer.';
        }
        $carryoverSprintId = trim((string) ($input['carryoverSprintId'] ?? ''));
        $carryoverSprintId = $carryoverSprintId !== '' ? $carryoverSprintId : null;
        if ($carryoverSprintId !== null) {
            $target = $this->sprints->find($ctx->tenant->id, $carryoverSprintId);
            if ($target === null || $target->projectId !== $project->id || $target->status !== 'planned' || $target->archived) {
                $errors['carryoverSprintId'] = 'Select a planned sprint in this project for carry-over items.';
            } elseif ($target->id === $sprint->id) {
                $errors['carryoverSprintId'] = 'Carry-over items must move to a different sprint.';
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $now = Dates::now();
        $pointsToHours = (float) $this->catalog->costForecast()['pointsToHours'];
        $completionMetrics = [
            'itemCount' => 0,
            'completedItemCount' => 0,
            'committedPoints' => 0.0,
            'completedPoints' => 0.0,
            'committedHours' => 0.0,
            'completedHours' => 0.0,
            'blockedItemCount' => 0,
            'capacityPoints' => $sprint->capacityPoints,
        ];
        foreach ($this->items->forProject($ctx->tenant->id, $project->id) as $row) {
            if ($row->sprintId !== $sprint->id || $row->archived) {
                continue;
            }
            $completionMetrics['itemCount']++;
            $points = (float) ($row->storyPoints ?? 0);
            $hours = $row->estimateHours !== null ? (float) $row->estimateHours : $points * $pointsToHours;
            $completionMetrics['committedPoints'] += $points;
            $completionMetrics['committedHours'] += $hours;
            if ($this->catalog->isDoneStatus($row->status)) {
                $completionMetrics['completedItemCount']++;
                $completionMetrics['completedPoints'] += $points;
                $completionMetrics['completedHours'] += $hours;
            }
            foreach ($row->labels as $label) {
                $text = strtolower(trim((string) $label));
                if ($text === 'blocked' || $text === 'impediment' || str_starts_with($text, 'blocked:') || str_starts_with($text, 'blocked-')) {
                    $completionMetrics['blockedItemCount']++;
                    break;
                }
            }
        }
        $carried = 0;
        $returnedToBacklog = 0;
        foreach ($this->items->forProject($ctx->tenant->id, $project->id) as $item) {
            if ($item->sprintId !== $sprint->id || $item->archived) {
                continue;
            }
            if ($this->catalog->isDoneStatus($item->status)) {
                continue;
            }
            if ($carryoverSprintId !== null) {
                $item->sprintId = $carryoverSprintId;
                $carried++;
                $message = sprintf('Carried over to the next sprint when %s completed.', $sprint->name);
            } else {
                $item->sprintId = null;
                $returnedToBacklog++;
                $message = sprintf('Returned to the backlog when %s completed.', $sprint->name);
            }
            $item->updatedAt = $now;
            $item->events[] = new TimelineEventDTO(Ids::new('evt'), 'sprint_carryover', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL, $message, []);
            $this->items->save($item);
        }

        $sprint->status = 'completed';
        $sprint->reviewChecklist = $checklist;
        $sprint->reviewNotes = $reviewNotes;
        $sprint->retrospective = $retrospective;
        $sprint->completedAt = $now;
        $sprint->updatedAt = $now;
        $this->sprints->save($sprint);
        $this->insights?->recordSprintCompleted($ctx, $sprint, $completionMetrics);
        return $sprint;
    }

    /** @return array<string, mixed> */
    public function review(AuthContextDTO $ctx, string $id): array
    {
        $sprint = $this->findOrFail($ctx, $id);
        $project = $this->projectOrFail($ctx, $sprint->projectId);
        $this->access->requireView($ctx, $project->id);
        $items = $this->workItems->list($ctx, ['projectId' => $project->id, 'sprintId' => $sprint->id])['rows'];
        $done = 0;
        $committed = 0;
        $completed = 0;
        foreach ($items as $row) {
            $points = (int) ($row['storyPoints'] ?? 0);
            $committed += $points;
            if (!empty($row['isDone'])) {
                $done++;
                $completed += $points;
            }
        }
        $definitions = [];
        foreach ($this->catalog->sprintReviewChecklist() as $item) {
            $itemId = (string) ($item['id'] ?? '');
            $state = $sprint->reviewChecklist[$itemId] ?? ['checked' => false, 'notes' => ''];
            $definitions[] = [
                'id' => $itemId,
                'label' => (string) ($item['label'] ?? $itemId),
                'description' => (string) ($item['description'] ?? ''),
                'checked' => (bool) ($state['checked'] ?? false),
                'notes' => (string) ($state['notes'] ?? ''),
            ];
        }
        $checked = count(array_filter($definitions, static fn (array $i): bool => $i['checked']));
        $out = $this->transform($sprint, $project->key, $ctx, $project);
        $out['items'] = $items;
        $out['metrics'] = [
            'itemCount' => count($items),
            'doneCount' => $done,
            'committedPoints' => $committed,
            'completedPoints' => $completed,
            'completionPercent' => $committed > 0 ? (int) round(($completed / $committed) * 100) : (count($items) > 0 ? (int) round(($done / count($items)) * 100) : 0),
            'capacityPoints' => $sprint->capacityPoints,
        ];
        $out['checklist'] = $definitions;
        $out['checkedCount'] = $checked;
        $out['checklistTotal'] = count($definitions);
        $out['retrospectivePrompts'] = $this->catalog->retrospectivePrompts();
        $out['project'] = $this->projectHeader($project);
        $out['project']['access'] = $this->access->projectAccessMap($ctx, $project);
        $carryover = [];
        foreach ($this->sprints->forProject($ctx->tenant->id, $project->id) as $candidate) {
            if ($candidate->id !== $sprint->id && $candidate->status === 'planned' && !$candidate->archived) {
                $carryover[] = ['id' => $candidate->id, 'name' => $candidate->name, 'startDate' => $candidate->startDate, 'endDate' => $candidate->endDate];
            }
        }
        $out['availableCarryoverSprints'] = $carryover;
        $sprintAccess = $this->access->sprintAccessMap($ctx, $sprint, $project);
        $out['access'] = $sprintAccess;
        $out['permissions'] = [
            'canManage' => (bool) ($sprintAccess['manage'] ?? false),
        ];
        $records = [];
        if ($this->ceremonySessions !== null) {
            foreach ($this->ceremonySessions->forProject($ctx->tenant->id, $project->id) as $ceremony) {
                if ($ceremony->status !== 'completed') {
                    continue;
                }
                if ($ceremony->sprintId !== $sprint->id && $ceremony->contextId !== $sprint->id) {
                    continue;
                }
                $def = $ceremony->definitionSnapshot !== [] ? $ceremony->definitionSnapshot : ($this->catalog->ceremonyDefinition($ceremony->ceremonyId) ?? []);
                $records[] = [
                    'id' => $ceremony->id,
                    'ceremonyId' => $ceremony->ceremonyId,
                    'completedAt' => $ceremony->completedAt,
                    'summary' => $ceremony->summary,
                    'actionCount' => count($ceremony->actionItems),
                    'decisionCount' => count($ceremony->decisionLog),
                ];
            }
        }
        usort($records, static fn (array $a, array $b): int => strcmp((string) ($b['completedAt'] ?? ''), (string) ($a['completedAt'] ?? '')));
        $out['ceremonyRecords'] = $records;
        return $out;
    }

    public function delete(AuthContextDTO $ctx, string $id): void
    {
        $sprint = $this->findOrFail($ctx, $id);
        $this->access->requireCeremony($ctx, $sprint->projectId);
        if ($sprint->status === 'active') {
            throw HttpException::conflict('Complete the active sprint before deleting it.', 'sprint_active');
        }
        foreach ($this->items->forProject($ctx->tenant->id, $sprint->projectId) as $item) {
            if ($item->sprintId === $sprint->id) {
                throw HttpException::conflict('Move or remove work items assigned to this sprint before deleting it.', 'sprint_has_items');
            }
        }
        $this->sprints->delete($ctx->tenant->id, $sprint->id);
    }

    private function requireScrum(ProjectDTO $project): void
    {
        if (!$this->catalog->supports($project->type, 'sprints')) {
            throw HttpException::conflict('Sprints are only available for Scrum projects.', 'sprints_not_supported');
        }
    }

    private function projectOrFail(AuthContextDTO $ctx, string $projectId): ProjectDTO
    {
        $project = $this->projects->find($ctx->tenant->id, $projectId);
        if ($project === null) {
            throw HttpException::notFound('Project not found.', 'project_not_found');
        }
        return $project;
    }

    private function findOrFail(AuthContextDTO $ctx, string $id): SprintDTO
    {
        $sprint = $this->sprints->find($ctx->tenant->id, $id);
        if ($sprint === null) {
            throw HttpException::notFound('Sprint not found.', 'sprint_not_found');
        }
        return $sprint;
    }

    /**
     * @param array<string, mixed> $raw
     * @return array{name:string, goal:string, startDate:string, endDate:string, capacityPoints:?int}
     */
    private function validate(array $raw, array &$errors): array
    {
        $name = trim((string) ($raw['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['name'] = 'Sprint name must be between 2 and 100 characters.';
        }
        $goal = trim((string) ($raw['goal'] ?? ''));
        if (mb_strlen($goal) > 1000) {
            $errors['goal'] = 'Sprint goal must be 1000 characters or fewer.';
        }
        $startDate = $this->dateOrNull($raw['startDate'] ?? null);
        if ($startDate === null) {
            $errors['startDate'] = 'Enter a valid start date.';
        }
        $endDate = $this->dateOrNull($raw['endDate'] ?? null);
        if ($endDate === null) {
            $errors['endDate'] = 'Enter a valid end date.';
        }
        if ($startDate !== null && $endDate !== null && $endDate < $startDate) {
            $errors['endDate'] = 'End date cannot be before the start date.';
        }
        $capacityPoints = null;
        if (array_key_exists('capacityPoints', $raw) && $raw['capacityPoints'] !== null && $raw['capacityPoints'] !== '') {
            $capacityPoints = Input::int($raw['capacityPoints'], null);
            if ($capacityPoints === null || $capacityPoints < 0 || $capacityPoints > 10000) {
                $errors['capacityPoints'] = 'Capacity must be a whole number between 0 and 10000.';
                $capacityPoints = null;
            }
        }
        return [
            'name' => $name,
            'goal' => $goal,
            'startDate' => $startDate ?? '',
            'endDate' => $endDate ?? '',
            'capacityPoints' => $capacityPoints,
        ];
    }

    private function dateOrNull(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));
        if ($text === '' || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) !== 1) {
            return null;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $text : null;
    }

    /** @return array<string, mixed> */
    private function transform(SprintDTO $sprint, string $projectKey, ?AuthContextDTO $ctx = null, ?ProjectDTO $project = null): array
    {
        $statusDef = $this->catalog->sprintStatus($sprint->status) ?? [];
        $items = array_values(array_filter(
            $this->items->forProject($sprint->tenantId, $sprint->projectId),
            static fn (WorkItemDTO $i): bool => !$i->archived && $i->sprintId === $sprint->id
        ));
        $points = 0;
        $donePoints = 0;
        $doneCount = 0;
        foreach ($items as $item) {
            if ($item->storyPoints !== null) {
                $points += $item->storyPoints;
            }
            if ($this->catalog->isDoneStatus($item->status)) {
                $doneCount++;
                if ($item->storyPoints !== null) {
                    $donePoints += $item->storyPoints;
                }
            }
        }
        $checklist = $sprint->reviewChecklist;
        $defs = $this->catalog->sprintReviewChecklist();
        $checkedCount = 0;
        foreach ($defs as $def) {
            if (!empty($checklist[(string) ($def['id'] ?? '')]['checked'])) {
                $checkedCount++;
            }
        }
        $row = [
            'id' => $sprint->id,
            'projectId' => $sprint->projectId,
            'name' => $sprint->name,
            'goal' => $sprint->goal,
            'status' => $sprint->status,
            'startDate' => $sprint->startDate,
            'endDate' => $sprint->endDate,
            'capacityPoints' => $sprint->capacityPoints,
            'committedPoints' => $points,
            'completedPoints' => $donePoints,
            'itemCount' => count($items),
            'doneCount' => $doneCount,
            'reviewNotes' => $sprint->reviewNotes,
            'retrospective' => $sprint->retrospective,
            'checklistChecked' => $checkedCount,
            'checklistTotal' => count($defs),
            'startedAt' => $sprint->startedAt,
            'completedAt' => $sprint->completedAt,
            'createdAt' => $sprint->createdAt,
            'updatedAt' => $sprint->updatedAt,
        ];
        if ($ctx !== null) {
            $row['access'] = $this->access->sprintAccessMap($ctx, $sprint, $project);
        }
        return $row;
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
            'archived' => $project->archived,
        ];
    }
}
