<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\SprintRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Contracts\WorkItemRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\CommentDTO;
use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\SprintDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Dto\WorkItemDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\ProjectCatalog;

final class WorkItemService
{
    public function __construct(
        private readonly WorkItemRepositoryInterface $items,
        private readonly ProjectRepositoryInterface $projects,
        private readonly SprintRepositoryInterface $sprints,
        private readonly UserRepositoryInterface $users,
        private readonly ProjectCatalog $catalog,
        private readonly ItsmConfig $config,
        private readonly ProjectAccessService $access,
        private readonly ?ProjectInsightsService $insights = null,
        private readonly ?AppEventService $events = null,
    ) {
    }

    /** @return array{rows: array<int, array<string, mixed>>, total: int} */
    public function list(AuthContextDTO $ctx, array $params = []): array
    {
        $this->access->requireViewAny($ctx);
        $tenantId = $ctx->tenant->id;
        $projectId = trim((string) ($params['projectId'] ?? ''));
        if ($projectId !== '') {
            $this->access->requireView($ctx, $projectId);
        }
        $accessibleIds = $this->access->accessibleProjectIds($ctx, 'app:scope_crepe:projects.view');
        $type = trim((string) ($params['type'] ?? ''));
        $status = trim((string) ($params['status'] ?? ''));
        $sprintId = trim((string) ($params['sprintId'] ?? ''));
        $epicId = trim((string) ($params['epicId'] ?? ''));
        $assigneeId = trim((string) ($params['assigneeId'] ?? ''));
        $search = mb_strtolower(trim((string) ($params['search'] ?? '')));

        $all = $this->items->forTenant($tenantId);
        $refs = $this->refs($tenantId, $all);
        $rows = [];
        foreach ($all as $item) {
            if ($item->archived) {
                continue;
            }
            if ($projectId !== '' && $item->projectId !== $projectId) {
                continue;
            }
            if ($accessibleIds !== null && !in_array($item->projectId, $accessibleIds, true)) {
                continue;
            }
            if ($type !== '' && $item->type !== $type) {
                continue;
            }
            if ($status !== '' && $item->status !== $status) {
                continue;
            }
            if ($sprintId === 'none' && $item->sprintId !== null) {
                continue;
            }
            if ($sprintId !== '' && $sprintId !== 'none' && $item->sprintId !== $sprintId) {
                continue;
            }
            if ($epicId !== '' && $item->epicId !== $epicId) {
                continue;
            }
            if ($assigneeId !== '' && $item->assigneeId !== $assigneeId) {
                continue;
            }
            if ($search !== '' && !str_contains(mb_strtolower($item->reference . ' ' . $item->title . ' ' . $item->description), $search)) {
                continue;
            }
            $rows[] = $this->transform($item, $refs, false, $ctx);
        }
        usort($rows, static function (array $a, array $b): int {
            return strnatcasecmp($a['projectKey'], $b['projectKey'])
                ?: ($a['rank'] <=> $b['rank'])
                ?: ($a['number'] <=> $b['number']);
        });
        return ['rows' => $rows, 'total' => count($rows)];
    }

    public function board(AuthContextDTO $ctx, string $projectId): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireView($ctx, $project->id);
        $tenantId = $ctx->tenant->id;
        $all = $this->items->forProject($tenantId, $projectId);
        $sprints = $this->sprints->forProject($tenantId, $projectId);
        $activeSprint = null;
        foreach ($sprints as $sprint) {
            if ($sprint->status === 'active' && !$sprint->archived) {
                $activeSprint = $sprint;
                break;
            }
        }
        $supportsSprints = $this->catalog->supports($project->type, 'sprints');
        $refs = $this->refs($tenantId, $all);
        $boardItems = [];
        foreach ($all as $item) {
            if ($item->archived) {
                continue;
            }
            if ($supportsSprints && ($activeSprint === null || $item->sprintId !== $activeSprint->id)) {
                continue;
            }
            $boardItems[] = $item;
        }
        $statusDefs = $this->catalog->boardStatuses($project->type);
        $columns = [];
        foreach ($statusDefs as $status) {
            $statusId = (string) $status['id'];
            $items = array_values(array_filter($boardItems, static fn (WorkItemDTO $i): bool => $i->status === $statusId));
            usort($items, static fn (WorkItemDTO $a, WorkItemDTO $b): int => ($a->rank <=> $b->rank) ?: ($a->number <=> $b->number));
            $wipLimit = $this->catalog->supports($project->type, 'wipLimits') ? ($project->wipLimits[$statusId] ?? null) : null;
            $rows = array_map(fn (WorkItemDTO $item): array => $this->transform($item, $refs, false, $ctx), $items);
            $columns[] = [
                'id' => $statusId,
                'label' => (string) ($status['label'] ?? $statusId),
                'color' => (string) ($status['color'] ?? 'secondary'),
                'icon' => (string) ($status['icon'] ?? 'bi-circle'),
                'description' => (string) ($status['description'] ?? ''),
                'items' => $rows,
                'count' => count($rows),
                'points' => array_sum(array_map(static fn (array $r): int => (int) ($r['storyPoints'] ?? 0), $rows)),
                'wipLimit' => $wipLimit !== null && $wipLimit > 0 ? (int) $wipLimit : null,
                'overLimit' => $wipLimit !== null && $wipLimit > 0 && count($rows) > $wipLimit,
            ];
        }
        $columnIds = array_column($statusDefs, 'id');
        $unboarded = count(array_filter($boardItems, static fn (WorkItemDTO $i): bool => !in_array($i->status, $columnIds, true)));
        return [
            'project' => $this->projectHeader($project) + ['access' => $this->access->projectAccessMap($ctx, $project)],
            'capabilities' => $this->catalog->capabilities($project->type),
            'activeSprint' => $activeSprint !== null ? $this->sprintSummary($activeSprint) : null,
            'columns' => $columns,
            'unboarded' => $unboarded,
            'total' => count($boardItems),
            'statuses' => $this->catalog->workItemStatuses(),
            'workItemTypes' => $this->catalog->workItemTypes(),
            'permissions' => ['canWork' => $this->access->canWork($ctx, $project->id) && !$project->archived],
            'access' => $this->access->projectAccessMap($ctx, $project),
        ];
    }

    public function backlog(AuthContextDTO $ctx, string $projectId): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireView($ctx, $project->id);
        $tenantId = $ctx->tenant->id;
        $all = $this->items->forProject($tenantId, $projectId);
        $sprints = $this->sprints->forProject($tenantId, $projectId);
        $refs = $this->refs($tenantId, $all);
        $epics = [];
        $rows = [];
        foreach ($all as $item) {
            if ($item->archived) {
                continue;
            }
            $row = $this->transform($item, $refs, false, $ctx);
            $rows[] = $row;
            if ($item->type === 'epic') {
                $epics[] = $row;
            }
        }
        usort($rows, static fn (array $a, array $b): int => (strcmp((string) ($a['epicId'] ?? ''), (string) ($b['epicId'] ?? ''))) ?: ($a['rank'] <=> $b['rank']) ?: ($a['number'] <=> $b['number']));
        usort($epics, static fn (array $a, array $b): int => ($a['rank'] <=> $b['rank']) ?: strnatcasecmp($a['reference'], $b['reference']));
        $sprintRows = array_map(fn (SprintDTO $s): array => $this->sprintSummary($s) + ['itemCount' => count(array_filter($all, static fn (WorkItemDTO $i): bool => !$i->archived && $i->sprintId === $s->id))], $sprints);
        usort($sprintRows, static fn (array $a, array $b): int => strcmp($b['startDate'], $a['startDate']));
        return [
            'project' => $this->projectHeader($project) + ['access' => $this->access->projectAccessMap($ctx, $project)],
            'epics' => $epics,
            'items' => $rows,
            'sprints' => $sprintRows,
            'capabilities' => $this->catalog->capabilities($project->type),
            'total' => count($rows),
            'permissions' => ['canWork' => $this->access->canWork($ctx, $project->id) && !$project->archived],
            'access' => $this->access->projectAccessMap($ctx, $project),
        ];
    }

    public function roadmap(AuthContextDTO $ctx, array $params = []): array
    {
        $this->access->requireViewAny($ctx);
        $tenantId = $ctx->tenant->id;
        $projectId = trim((string) ($params['projectId'] ?? ''));
        if ($projectId !== '') {
            $this->access->requireView($ctx, $projectId);
        }
        $methodology = trim((string) ($params['type'] ?? ''));
        $projectStatus = trim((string) ($params['projectStatus'] ?? ''));
        $epicStatus = trim((string) ($params['status'] ?? ''));
        $errors = [];
        if ($methodology !== '' && $this->catalog->projectType($methodology) === null) {
            $errors['type'] = 'Select a valid project methodology.';
        }
        if ($projectStatus !== '' && $this->catalog->projectStatus($projectStatus) === null) {
            $errors['projectStatus'] = 'Select a valid project status.';
        }
        if ($epicStatus !== '' && $this->catalog->workItemStatus($epicStatus) === null) {
            $errors['status'] = 'Select a valid work item status.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $accessibleIds = $this->access->accessibleProjectIds($ctx, 'app:scope_crepe:projects.view');
        $allProjects = [];
        $filteredProjects = [];
        foreach ($this->projects->forTenant($tenantId) as $project) {
            if ($accessibleIds !== null && !in_array($project->id, $accessibleIds, true)) {
                continue;
            }
            if ($project->archived) {
                continue;
            }
            $allProjects[$project->id] = $project;
            if ($projectId !== '' && $project->id !== $projectId) {
                continue;
            }
            if ($methodology !== '' && $project->type !== $methodology) {
                continue;
            }
            if ($projectStatus !== '' && $project->status !== $projectStatus) {
                continue;
            }
            $filteredProjects[$project->id] = $project;
        }
        $all = $this->items->forTenant($tenantId);
        $refs = $this->refs($tenantId, $all);
        $allItemsById = [];
        foreach ($all as $candidate) {
            if (!$candidate->archived) {
                $allItemsById[$candidate->id] = $candidate;
            }
        }
        $depRow = function (WorkItemDTO $dep) use ($refs): array {
            $project = $refs['projects'][$dep->projectId] ?? null;
            $statusDef = $this->catalog->workItemStatus($dep->status) ?? [];
            return [
                'id' => $dep->id,
                'reference' => $dep->reference,
                'title' => $dep->title,
                'type' => $dep->type,
                'status' => $dep->status,
                'isDone' => $this->catalog->isDoneStatus($dep->status),
                'projectId' => $dep->projectId,
                'projectKey' => $project?->key ?? '',
                'projectName' => $project?->name ?? '',
            ];
        };
        $depsFor = function (WorkItemDTO $item) use ($allItemsById, $allProjects, $depRow): array {
            $out = [];
            foreach ($item->dependsOnIds as $depId) {
                $dep = $allItemsById[$depId] ?? null;
                if ($dep === null || !isset($allProjects[$dep->projectId])) {
                    continue;
                }
                $out[] = $depRow($dep);
            }
            return $out;
        };
        $projects = [];
        foreach ($filteredProjects as $project) {
            $projects[] = $this->projectHeader($project) + [
                'capabilities' => $this->catalog->capabilities($project->type),
                'permissions' => ['canWork' => $this->access->canWork($ctx, $project->id) && !$project->archived],
                'access' => $this->access->projectAccessMap($ctx, $project),
            ];
        }
        usort($projects, static fn (array $a, array $b): int => strnatcasecmp($a['key'], $b['key']));
        $availableProjects = [];
        foreach ($allProjects as $project) {
            $availableProjects[] = $this->projectHeader($project) + [
                'status' => $project->status,
                'access' => $this->access->projectAccessMap($ctx, $project),
            ];
        }
        usort($availableProjects, static fn (array $a, array $b): int => strnatcasecmp($a['key'], $b['key']));
        $epics = [];
        $edges = [];
        $min = null;
        $max = null;
        foreach ($all as $item) {
            if ($item->archived || !isset($filteredProjects[$item->projectId])) {
                continue;
            }
            $deps = $depsFor($item);
            if ($deps !== []) {
                $from = $depRow($item);
                foreach ($deps as $to) {
                    $edges[] = [
                        'from' => $from,
                        'to' => $to,
                        'crossProject' => $from['projectId'] !== $to['projectId'],
                        'blocked' => !$to['isDone'],
                    ];
                }
            }
            if ($item->type !== 'epic') {
                continue;
            }
            if ($epicStatus !== '' && $item->status !== $epicStatus) {
                continue;
            }
            $children = array_values(array_filter($all, static fn (WorkItemDTO $i): bool => !$i->archived && $i->epicId === $item->id && $i->id !== $item->id));
            $doneChildren = count(array_filter($children, fn (WorkItemDTO $i): bool => $this->catalog->isDoneStatus($i->status)));
            $points = array_sum(array_map(static fn (WorkItemDTO $i): int => (int) ($i->storyPoints ?? 0), $children));
            $donePoints = 0;
            foreach ($children as $child) {
                if ($this->catalog->isDoneStatus($child->status)) {
                    $donePoints += (int) ($child->storyPoints ?? 0);
                }
            }
            $row = $this->transform($item, $refs, false, $ctx);
            $row['progress'] = count($children) > 0 ? (int) round(($doneChildren / count($children)) * 100) : ($this->catalog->isDoneStatus($item->status) ? 100 : 0);
            $row['childCount'] = count($children);
            $row['doneChildren'] = $doneChildren;
            $row['childPoints'] = $points;
            $row['donePoints'] = $donePoints;
            $row['projectName'] = $filteredProjects[$item->projectId]->name;
            $row['dependsOn'] = $deps;
            $row['dependsOnIds'] = array_column($deps, 'id');
            $row['dependencyBlocked'] = !$this->catalog->isDoneStatus($item->status) && count(array_filter($deps, static fn (array $d): bool => !$d['isDone'])) > 0;
            $row['dependentCount'] = count(array_filter($all, static fn (WorkItemDTO $i): bool => !$i->archived && isset($allProjects[$i->projectId]) && in_array($item->id, $i->dependsOnIds, true)));
            $epics[] = $row;
            if ($item->startDate !== null && ($min === null || $item->startDate < $min)) {
                $min = $item->startDate;
            }
            $due = $item->dueDate;
            if ($due !== null && ($max === null || $due > $max)) {
                $max = $due;
            }
        }
        usort($epics, static function (array $a, array $b): int {
            $aStart = $a['startDate'] ?? '9999-12-31';
            $bStart = $b['startDate'] ?? '9999-12-31';
            return strcmp($aStart, $bStart) ?: strnatcasecmp($a['reference'], $b['reference']);
        });
        usort($edges, static function (array $a, array $b): int {
            return strnatcasecmp($a['from']['reference'], $b['from']['reference'])
                ?: strnatcasecmp($a['to']['reference'], $b['to']['reference']);
        });
        return [
            'epics' => $epics,
            'projects' => $projects,
            'availableProjects' => $availableProjects,
            'dependencies' => $edges,
            'range' => ['from' => $min, 'to' => $max],
            'total' => count($epics),
            'filters' => [
                'projectId' => $projectId,
                'type' => $methodology,
                'projectStatus' => $projectStatus,
                'status' => $epicStatus,
            ],
            'access' => $this->access->portfolioAccessMap($ctx, 'portfolio_roadmap'),
        ];
    }

    public function show(AuthContextDTO $ctx, string $id): array
    {
        $item = $this->findOrFail($ctx, $id);
        $this->access->requireView($ctx, $item->projectId);
        $all = $this->items->forTenant($ctx->tenant->id);
        $refs = $this->refs($ctx->tenant->id, $all);
        return $this->transform($item, $refs, true, $ctx);
    }

    public function create(AuthContextDTO $ctx, string $projectId, array $input): WorkItemDTO
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireWork($ctx, $project->id);
        if ($project->archived) {
            throw HttpException::conflict('Archived projects are read-only.', 'project_archived');
        }
        $errors = [];
        $clean = $this->validate($ctx, $input, $project, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $existing = $this->items->forProject($ctx->tenant->id, $project->id);
        $number = 1;
        $rank = 1;
        foreach ($existing as $row) {
            $number = max($number, $row->number + 1);
            $rank = max($rank, $row->rank + 1);
        }
        $completedAt = $this->catalog->isDoneStatus($clean['status']) ? $now : null;
        $item = new WorkItemDTO(
            Ids::new('wi'),
            $ctx->tenant->id,
            $project->id,
            $number,
            $project->key . '-' . $number,
            $clean['type'],
            $clean['title'],
            $clean['description'],
            $clean['status'],
            $clean['priority'],
            $clean['assigneeId'],
            $ctx->user->id,
            $clean['epicId'],
            $clean['parentId'],
            $clean['sprintId'],
            $clean['storyPoints'],
            $clean['estimateHours'],
            $clean['remainingHours'],
            $clean['startDate'],
            $clean['dueDate'],
            $clean['labels'],
            $clean['acceptanceCriteria'],
            $clean['phase'],
            $rank,
            $completedAt,
            [],
            [],
            $now,
            $now,
            false,
            $clean['dependsOnIds'],
        );
        $this->event($item, 'work_item_created', $ctx, 'Work item created.', $now);
        $this->items->save($item);
        $this->insights?->recordWorkItemEvent($ctx, $item, 'work_item_created', null);
        $this->emitCompletedEvent($ctx, $item, null);
        return $item;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): WorkItemDTO
    {
        $item = $this->findOrFail($ctx, $id);
        $project = $this->projectOrFail($ctx, $item->projectId);
        $this->access->requireWork($ctx, $project->id);
        if ($item->archived || $project->archived) {
            throw HttpException::conflict('Archived work items are read-only.', 'work_item_archived');
        }
        $previous = WorkItemDTO::fromArray($item->toArray());
        if (array_key_exists('dependsOnIds', $input)) {
            $inputDeps = $this->dependencyInput($input['dependsOnIds']);
            $hidden = [];
            foreach ($item->dependsOnIds as $depId) {
                if (in_array($depId, $inputDeps, true)) {
                    continue;
                }
                $dep = $this->items->find($ctx->tenant->id, $depId);
                if ($dep !== null && !$this->access->canView($ctx, $dep->projectId)) {
                    $hidden[] = $depId;
                }
            }
            if ($hidden !== []) {
                $input['dependsOnIds'] = array_values(array_unique(array_merge($inputDeps, $hidden)));
            }
        }
        $raw = array_merge($item->toArray(), $input);
        $errors = [];
        $clean = $this->validate($ctx, $raw, $project, $item, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $previousStatus = $item->status;
        $statusChanged = $clean['status'] !== $item->status;
        $item->type = $clean['type'];
        $item->title = $clean['title'];
        $item->description = $clean['description'];
        $item->status = $clean['status'];
        $item->priority = $clean['priority'];
        $item->assigneeId = $clean['assigneeId'];
        $item->epicId = $clean['epicId'];
        $item->parentId = $clean['parentId'];
        $item->sprintId = $clean['sprintId'];
        $item->storyPoints = $clean['storyPoints'];
        $item->estimateHours = $clean['estimateHours'];
        $item->remainingHours = $clean['remainingHours'];
        $item->startDate = $clean['startDate'];
        $item->dueDate = $clean['dueDate'];
        $item->labels = $clean['labels'];
        $item->acceptanceCriteria = $clean['acceptanceCriteria'];
        $item->phase = $clean['phase'];
        $item->dependsOnIds = $clean['dependsOnIds'];
        if ($this->catalog->isDoneStatus($item->status)) {
            $item->completedAt = $item->completedAt ?? Dates::now();
        } else {
            $item->completedAt = null;
        }
        $now = Dates::now();
        $item->updatedAt = $now;
        $this->event($item, 'work_item_updated', $ctx, $statusChanged ? sprintf('Status changed to %s.', $this->catalog->workItemStatus($item->status)['label'] ?? $item->status) : 'Work item updated.', $now);
        $this->items->save($item);
        $this->insights?->recordWorkItemEvent($ctx, $item, 'work_item_updated', $previous);
        $this->emitCompletedEvent($ctx, $item, $previousStatus);
        return $item;
    }

    public function move(AuthContextDTO $ctx, string $id, array $input): WorkItemDTO
    {
        $item = $this->findOrFail($ctx, $id);
        $project = $this->projectOrFail($ctx, $item->projectId);
        $this->access->requireWork($ctx, $project->id);
        if ($item->archived || $project->archived) {
            throw HttpException::conflict('Archived work items are read-only.', 'work_item_archived');
        }
        $status = trim((string) ($input['status'] ?? ''));
        $allowed = $this->catalog->statusesFor($project->type);
        if ($this->catalog->workItemStatus($status) === null || !in_array($status, $allowed, true)) {
            throw HttpException::validation(['status' => 'Select a valid status for this project type.']);
        }
        $previousItem = WorkItemDTO::fromArray($item->toArray());
        $previous = $item->status;
        $now = Dates::now();
        $item->status = $status;
        if ($this->catalog->isDoneStatus($status)) {
            $item->completedAt = $item->completedAt ?? $now;
        } else {
            $item->completedAt = null;
        }
        if (array_key_exists('rank', $input) && Input::int($input['rank'], null) !== null) {
            $item->rank = max(0, (int) Input::int($input['rank'], 0));
        }
        $item->updatedAt = $now;
        if ($previous !== $status) {
            $label = (string) ($this->catalog->workItemStatus($status)['label'] ?? $status);
            $this->event($item, 'work_item_moved', $ctx, sprintf('Moved from %s to %s.', $this->catalog->workItemStatus($previous)['label'] ?? $previous, $label), $now);
        }
        $this->items->save($item);
        $this->insights?->recordWorkItemEvent($ctx, $item, 'work_item_moved', $previousItem);
        $this->emitCompletedEvent($ctx, $item, $previous);
        return $item;
    }

    public function addComment(AuthContextDTO $ctx, string $id, array $input): WorkItemDTO
    {
        $item = $this->findOrFail($ctx, $id);
        $this->access->requireWork($ctx, $item->projectId);
        if ($item->archived) {
            throw HttpException::conflict('Archived work items are read-only.', 'work_item_archived');
        }
        $body = trim((string) ($input['body'] ?? ''));
        $errors = [];
        if ($body === '' || mb_strlen($body) > 4000) {
            $errors['body'] = 'Enter a comment between 1 and 4000 characters.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $item->comments[] = new CommentDTO(
            Ids::new('cmt'),
            $ctx->user->id,
            $ctx->user->name,
            $ctx->user->primaryRole(),
            $body,
            CommentDTO::VISIBILITY_PUBLIC,
            $now,
            false,
        );
        $item->updatedAt = $now;
        $this->event($item, 'work_item_commented', $ctx, 'Comment added.', $now);
        $this->items->save($item);
        return $item;
    }

    public function delete(AuthContextDTO $ctx, string $id): int
    {
        $item = $this->findOrFail($ctx, $id);
        $this->access->requireWork($ctx, $item->projectId);
        $tenantId = $ctx->tenant->id;
        $deletedIds = [$item->id => true];
        // Remove nested sub-tasks first.
        $all = $this->items->forProject($tenantId, $item->projectId);
        $tenantAll = $this->items->forTenant($tenantId);
        foreach ($all as $row) {
            if ($row->parentId === $item->id) {
                $deletedIds[$row->id] = true;
            }
        }
        // Include sub-tasks of nested sub-tasks in the deletion set.
        $changedNested = true;
        while ($changedNested) {
            $changedNested = false;
            foreach ($all as $row) {
                if (!isset($deletedIds[$row->id]) && $row->parentId !== null && isset($deletedIds[$row->parentId])) {
                    $deletedIds[$row->id] = true;
                    $changedNested = true;
                }
            }
        }
        $deletedItems = [];
        foreach ($all as $row) {
            if (isset($deletedIds[$row->id])) {
                $deletedItems[] = $row;
            }
        }
        foreach (array_keys($deletedIds) as $deletedId) {
            $this->items->delete($tenantId, (string) $deletedId);
        }
        // Clear references so no item points at a deleted epic, parent or dependency.
        foreach ($tenantAll as $row) {
            if (isset($deletedIds[$row->id])) {
                continue;
            }
            $changed = false;
            if ($row->projectId === $item->projectId) {
                if ($item->type === 'epic' && $row->epicId === $item->id) {
                    $row->epicId = null;
                    $changed = true;
                }
                if ($row->parentId !== null && isset($deletedIds[$row->parentId])) {
                    $row->parentId = null;
                    $changed = true;
                }
            }
            $remaining = array_values(array_filter($row->dependsOnIds, static fn (string $depId): bool => !isset($deletedIds[$depId])));
            if (count($remaining) !== count($row->dependsOnIds)) {
                $row->dependsOnIds = $remaining;
                $changed = true;
            }
            if ($changed) {
                $row->updatedAt = Dates::now();
                $this->items->save($row);
            }
        }
        $this->insights?->recordWorkItemsDeleted($ctx, $item->projectId, $deletedItems);
        return count($deletedIds);
    }

    private function projectOrFail(AuthContextDTO $ctx, string $projectId): ProjectDTO
    {
        $project = $this->projects->find($ctx->tenant->id, $projectId);
        if ($project === null) {
            throw HttpException::notFound('Project not found.', 'project_not_found');
        }
        return $project;
    }

    private function findOrFail(AuthContextDTO $ctx, string $id): WorkItemDTO
    {
        $item = $this->items->find($ctx->tenant->id, $id);
        if ($item === null) {
            throw HttpException::notFound('Work item not found.', 'work_item_not_found');
        }
        return $item;
    }

    /**
     * @param WorkItemDTO[] $allItems
     * @return array{projects: array<string, ProjectDTO>, items: array<string, WorkItemDTO>, sprints: array<string, SprintDTO>, users: array<string, string>}
     */
    private function refs(string $tenantId, array $allItems): array
    {
        $projects = [];
        foreach ($this->projects->forTenant($tenantId) as $project) {
            $projects[$project->id] = $project;
        }
        $items = [];
        foreach ($allItems as $item) {
            $items[$item->id] = $item;
        }
        $sprints = [];
        foreach ($this->sprints->forTenant($tenantId) as $sprint) {
            $sprints[$sprint->id] = $sprint;
        }
        $users = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $users[$user->id] = $user->name;
        }
        return ['projects' => $projects, 'items' => $items, 'sprints' => $sprints, 'users' => $users];
    }

    /** @param array{projects: array<string, ProjectDTO>, items: array<string, WorkItemDTO>, sprints: array<string, SprintDTO>, users: array<string, string>} $refs */
    private function transform(WorkItemDTO $item, array $refs, bool $detail = false, ?AuthContextDTO $ctx = null): array
    {
        $project = $refs['projects'][$item->projectId] ?? null;
        $typeDef = $this->catalog->workItemType($item->type) ?? [];
        $statusDef = $this->catalog->workItemStatus($item->status) ?? [];
        $priority = $this->config->priority($item->priority);
        $epic = $item->epicId !== null ? ($refs['items'][$item->epicId] ?? null) : null;
        $parent = $item->parentId !== null ? ($refs['items'][$item->parentId] ?? null) : null;
        $sprint = $item->sprintId !== null ? ($refs['sprints'][$item->sprintId] ?? null) : null;
        $accessibleIds = $ctx !== null ? $this->access->accessibleProjectIds($ctx, 'app:scope_crepe:projects.view') : null;
        $dependencies = [];
        foreach ($item->dependsOnIds as $depId) {
            $dep = $refs['items'][$depId] ?? null;
            if ($dep === null || $dep->archived) {
                continue;
            }
            if ($accessibleIds !== null && !in_array($dep->projectId, $accessibleIds, true)) {
                continue;
            }
            $depProject = $refs['projects'][$dep->projectId] ?? null;
            $depStatusDef = $this->catalog->workItemStatus($dep->status) ?? [];
            $dependencies[] = [
                'id' => $dep->id,
                'reference' => $dep->reference,
                'title' => $dep->title,
                'type' => $dep->type,
                'status' => $dep->status,
                'isDone' => $this->catalog->isDoneStatus($dep->status),
                'projectId' => $dep->projectId,
                'projectKey' => $depProject?->key ?? '',
                'projectName' => $depProject?->name ?? '',
            ];
        }
        $data = [
            'id' => $item->id,
            'projectId' => $item->projectId,
            'projectKey' => $project?->key ?? '',
            'projectName' => $project?->name ?? '',
            'number' => $item->number,
            'reference' => $item->reference,
            'type' => $item->type,
            'isEpic' => $item->type === 'epic',
            'title' => $item->title,
            'description' => $item->description,
            'status' => $item->status,
            'statusCategory' => (string) ($statusDef['category'] ?? 'todo'),
            'isDone' => $this->catalog->isDoneStatus($item->status),
            'priority' => $item->priority,
            'priorityRank' => (int) ($priority['rank'] ?? 99),
            'assigneeId' => $item->assigneeId,
            'assigneeName' => $item->assigneeId !== null ? ($refs['users'][$item->assigneeId] ?? null) : null,
            'reporterId' => $item->reporterId,
            'reporterName' => $refs['users'][$item->reporterId] ?? null,
            'epicId' => $item->epicId,
            'epicReference' => $epic?->reference,
            'epicTitle' => $epic?->title,
            'parentId' => $item->parentId,
            'parentReference' => $parent?->reference,
            'parentTitle' => $parent?->title,
            'sprintId' => $item->sprintId,
            'sprintName' => $sprint?->name,
            'storyPoints' => $item->storyPoints,
            'estimateHours' => $item->estimateHours,
            'remainingHours' => $item->remainingHours,
            'startDate' => $item->startDate,
            'dueDate' => $item->dueDate,
            'labels' => $item->labels,
            'dependsOnIds' => array_column($dependencies, 'id'),
            'dependsOn' => $dependencies,
            'dependencyBlocked' => !$this->catalog->isDoneStatus($item->status) && count(array_filter($dependencies, static fn (array $d): bool => !$d['isDone'])) > 0,
            'acceptanceCriteria' => $item->acceptanceCriteria,
            'phase' => $item->phase,
            'rank' => $item->rank,
            'completedAt' => $item->completedAt,
            'commentCount' => count($item->comments),
            'createdAt' => $item->createdAt,
            'updatedAt' => $item->updatedAt,
            'archived' => $item->archived,
        ];
        $itemAccess = $ctx !== null ? $this->access->workItemAccessMap($ctx, $item, $project) : null;
        if ($itemAccess !== null) {
            $data['access'] = $itemAccess;
        }
        if ($detail) {
            $children = [];
            foreach ($refs['items'] as $candidate) {
                if ($candidate->parentId === $item->id && !$candidate->archived) {
                    $children[] = [
                        'id' => $candidate->id,
                        'reference' => $candidate->reference,
                        'title' => $candidate->title,
                        'status' => $candidate->status,
                        'type' => $candidate->type,
                    ];
                }
            }
            $dependents = [];
            foreach ($refs['items'] as $candidate) {
                if ($candidate->archived || $candidate->id === $item->id || !in_array($item->id, $candidate->dependsOnIds, true)) {
                    continue;
                }
                if ($accessibleIds !== null && !in_array($candidate->projectId, $accessibleIds, true)) {
                    continue;
                }
                $candidateProject = $refs['projects'][$candidate->projectId] ?? null;
                $candidateStatusDef = $this->catalog->workItemStatus($candidate->status) ?? [];
                $dependents[] = [
                    'id' => $candidate->id,
                    'reference' => $candidate->reference,
                    'title' => $candidate->title,
                    'type' => $candidate->type,
                    'status' => $candidate->status,
                    'isDone' => $this->catalog->isDoneStatus($candidate->status),
                    'projectId' => $candidate->projectId,
                    'projectKey' => $candidateProject?->key ?? '',
                    'projectName' => $candidateProject?->name ?? '',
                ];
            }
            $data['dependents'] = $dependents;
            $data['epic'] = $epic !== null ? ['id' => $epic->id, 'reference' => $epic->reference, 'title' => $epic->title, 'status' => $epic->status] : null;
            $data['parent'] = $parent !== null ? ['id' => $parent->id, 'reference' => $parent->reference, 'title' => $parent->title, 'type' => $parent->type] : null;
            $data['children'] = $children;
            $data['comments'] = array_map(static fn (CommentDTO $c): array => $c->toArray(), $item->comments);
            $data['events'] = array_map(static fn (TimelineEventDTO $e): array => $e->toArray(), $item->events);
            $data['project'] = $project !== null ? $this->projectHeader($project) : null;
            $data['sprint'] = $sprint !== null ? $this->sprintSummary($sprint) : null;
            $canEdit = (bool) ($itemAccess['update'] ?? false);
            $canDelete = (bool) ($itemAccess['delete'] ?? false);
            $canComment = (bool) ($itemAccess['comment'] ?? false);
            $data['permissions'] = ['canEdit' => $canEdit, 'canDelete' => $canDelete, 'canComment' => $canComment];
        }
        return $data;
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
            'status' => $project->status,
            'archived' => $project->archived,
        ];
    }

    /** @return array<string, mixed> */
    private function sprintSummary(SprintDTO $sprint): array
    {
        return [
            'id' => $sprint->id,
            'projectId' => $sprint->projectId,
            'name' => $sprint->name,
            'goal' => $sprint->goal,
            'status' => $sprint->status,
            'startDate' => $sprint->startDate,
            'endDate' => $sprint->endDate,
            'capacityPoints' => $sprint->capacityPoints,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function validate(AuthContextDTO $ctx, array $raw, ProjectDTO $project, ?WorkItemDTO $existing, array &$errors): array
    {
        $tenantId = $ctx->tenant->id;
        $title = trim((string) ($raw['title'] ?? ''));
        if (mb_strlen($title) < 3 || mb_strlen($title) > 200) {
            $errors['title'] = 'Title must be between 3 and 200 characters.';
        }
        $description = trim((string) ($raw['description'] ?? ''));
        if (mb_strlen($description) > 10000) {
            $errors['description'] = 'Description must be 10000 characters or fewer.';
        }
        $acceptance = trim((string) ($raw['acceptanceCriteria'] ?? ''));
        if (mb_strlen($acceptance) > 5000) {
            $errors['acceptanceCriteria'] = 'Acceptance criteria must be 5000 characters or fewer.';
        }

        $type = trim((string) ($raw['type'] ?? 'task'));
        $typeDef = $this->catalog->workItemType($type);
        if ($typeDef === null) {
            $errors['type'] = 'Select a valid work item type.';
        }
        $allowedStatuses = $this->catalog->statusesFor($project->type);
        $status = trim((string) ($raw['status'] ?? ($existing?->status ?? ($allowedStatuses[0] ?? 'backlog'))));
        if ($this->catalog->workItemStatus($status) === null || !in_array($status, $allowedStatuses, true)) {
            $errors['status'] = 'Select a valid status for this project type.';
        }
        $priority = trim((string) ($raw['priority'] ?? 'medium'));
        if ($this->config->priority($priority) === null) {
            $errors['priority'] = 'Select a valid priority.';
        }

        $tenantUserIds = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $tenantUserIds[$user->id] = true;
        }
        $assigneeId = trim((string) ($raw['assigneeId'] ?? ''));
        $assigneeId = $assigneeId !== '' ? $assigneeId : null;
        if ($assigneeId !== null && !isset($tenantUserIds[$assigneeId])) {
            $errors['assigneeId'] = 'Select an assignee from this tenant.';
        }

        $projectItems = [];
        foreach ($this->items->forProject($tenantId, $project->id) as $row) {
            if (!$row->archived) {
                $projectItems[$row->id] = $row;
            }
        }
        $tenantItems = [];
        foreach ($this->items->forTenant($tenantId) as $row) {
            $tenantItems[$row->id] = $row;
        }

        $parentId = trim((string) ($raw['parentId'] ?? ''));
        $parentId = $parentId !== '' ? $parentId : null;
        $epicId = trim((string) ($raw['epicId'] ?? ''));
        $epicId = $epicId !== '' ? $epicId : null;
        if ($type === 'epic') {
            if ($parentId !== null) {
                $errors['parentId'] = 'Epics cannot have a parent item.';
            }
            if ($epicId !== null) {
                $errors['epicId'] = 'An epic cannot belong to another epic.';
            }
            $parentId = null;
            $epicId = null;
        } elseif ($type === 'subtask') {
            if ($parentId === null) {
                $errors['parentId'] = 'Select a parent story, task or bug for this sub-task.';
            } else {
                if ($existing !== null && $parentId === $existing->id) {
                    $errors['parentId'] = 'A work item cannot be its own parent.';
                }
                $parent = $projectItems[$parentId] ?? null;
                if ($parent === null) {
                    $errors['parentId'] = 'Select a parent item from this project.';
                } elseif ($typeDef !== null && !in_array($parent->type, $typeDef['allowedParentTypes'] ?? [], true)) {
                    $errors['parentId'] = 'Sub-tasks can belong to a story, task or bug only.';
                } elseif ($epicId === null && $parent->epicId !== null) {
                    $epicId = $parent->epicId;
                }
            }
        } elseif ($parentId !== null) {
            $errors['parentId'] = 'Only sub-tasks can have a parent item.';
        }
        if ($epicId !== null) {
            if ($existing !== null && $epicId === $existing->id) {
                $errors['epicId'] = 'An item cannot belong to itself.';
            }
            $epic = $projectItems[$epicId] ?? null;
            if ($epic === null || $epic->type !== 'epic') {
                $errors['epicId'] = 'Select an epic from this project.';
            }
        }

        $sprintId = trim((string) ($raw['sprintId'] ?? ''));
        $sprintId = $sprintId !== '' ? $sprintId : null;
        if ($sprintId !== null) {
            if (!$this->catalog->supports($project->type, 'sprints')) {
                $errors['sprintId'] = 'This project methodology does not use sprints.';
            } else {
                $sprint = $this->sprints->find($tenantId, $sprintId);
                if ($sprint === null || $sprint->projectId !== $project->id || $sprint->archived) {
                    $errors['sprintId'] = 'Select a sprint from this project.';
                } elseif ($sprint->status === 'completed' && ($existing === null || $existing->sprintId !== $sprintId)) {
                    $errors['sprintId'] = 'Completed sprints cannot receive new work.';
                }
            }
        }

        $storyPoints = $this->nullableInt($raw['storyPoints'] ?? null, $errors, 'storyPoints', 0, 100, 'Story points must be a whole number between 0 and 100.');
        $estimateHours = $this->nullableFloat($raw['estimateHours'] ?? null, $errors, 'estimateHours', 0, 10000, 'Estimate hours must be between 0 and 10000.');
        $remainingHours = $this->nullableFloat($raw['remainingHours'] ?? null, $errors, 'remainingHours', 0, 10000, 'Remaining hours must be between 0 and 10000.');
        if ($this->catalog->workItemType($type) !== null && $type === 'epic' && $storyPoints !== null) {
            // Epics may still carry a sizing value; accepted for parity with other items.
        }

        $startDate = $this->dateOrNull($raw['startDate'] ?? null);
        if ($this->rawDate($raw['startDate'] ?? null) !== null && $startDate === null) {
            $errors['startDate'] = 'Enter a valid start date.';
        }
        $dueDate = $this->dateOrNull($raw['dueDate'] ?? null);
        if ($this->rawDate($raw['dueDate'] ?? null) !== null && $dueDate === null) {
            $errors['dueDate'] = 'Enter a valid due date.';
        }
        if ($startDate !== null && $dueDate !== null && $dueDate < $startDate) {
            $errors['dueDate'] = 'Due date cannot be before the start date.';
        }

        $labels = [];
        $rawLabels = $raw['labels'] ?? [];
        if (is_string($rawLabels)) {
            $rawLabels = explode(',', $rawLabels);
        }
        if (is_array($rawLabels)) {
            foreach ($rawLabels as $label) {
                if (!is_string($label) && !is_int($label)) {
                    continue;
                }
                $label = trim((string) $label);
                if ($label === '') {
                    continue;
                }
                if (mb_strlen($label) > 40) {
                    $errors['labels'] = 'Each label must be 40 characters or fewer.';
                    break;
                }
                if (!in_array($label, $labels, true)) {
                    $labels[] = $label;
                }
            }
        }
        if (count($labels) > 20) {
            $errors['labels'] = 'Enter no more than 20 labels.';
            $labels = array_slice($labels, 0, 20);
        }

        $dependsOnIds = [];
        foreach ($this->dependencyInput($raw['dependsOnIds'] ?? []) as $depId) {
            if ($existing !== null && $depId === $existing->id) {
                $errors['dependsOnIds'] = 'A work item cannot depend on itself.';
                continue;
            }
            $dep = $tenantItems[$depId] ?? null;
            $existingDependency = $existing !== null && in_array($depId, $existing->dependsOnIds, true);
            if ($dep === null || $dep->archived || (!$existingDependency && !$this->access->canView($ctx, $dep->projectId))) {
                $errors['dependsOnIds'] = 'Select dependency targets from accessible, non-archived work items.';
                continue;
            }
            if (!in_array($depId, $dependsOnIds, true)) {
                $dependsOnIds[] = $depId;
            }
        }
        if (count($dependsOnIds) > 20) {
            $errors['dependsOnIds'] = 'A work item can depend on at most 20 items.';
            $dependsOnIds = array_slice($dependsOnIds, 0, 20);
        }
        if (!isset($errors['dependsOnIds']) && $existing !== null && $dependsOnIds !== []) {
            $graph = [];
            foreach ($tenantItems as $row) {
                if (!$row->archived) {
                    $graph[$row->id] = $row->dependsOnIds;
                }
            }
            $graph[$existing->id] = $dependsOnIds;
            if ($this->wouldCreateDependencyCycle($graph, $existing->id, $dependsOnIds)) {
                $errors['dependsOnIds'] = 'Dependency links cannot form a cycle.';
            }
        }

        $phase = trim((string) ($raw['phase'] ?? ''));
        $phase = $phase !== '' ? $phase : null;
        if ($phase !== null) {
            if (!$this->catalog->supports($project->type, 'phases')) {
                $phase = null;
            } elseif ($this->catalog->waterfallPhase($phase) === null) {
                $errors['phase'] = 'Select a valid waterfall phase.';
            }
        }

        return [
            'title' => $title,
            'description' => $description,
            'type' => $type,
            'status' => $status,
            'priority' => $priority,
            'assigneeId' => $assigneeId,
            'epicId' => $epicId,
            'parentId' => $parentId,
            'sprintId' => $sprintId,
            'storyPoints' => $storyPoints,
            'estimateHours' => $estimateHours,
            'remainingHours' => $remainingHours,
            'startDate' => $startDate,
            'dueDate' => $dueDate,
            'labels' => $labels,
            'dependsOnIds' => $dependsOnIds,
            'acceptanceCriteria' => $acceptance,
            'phase' => $phase,
        ];
    }

    private function nullableInt(mixed $value, array &$errors, string $field, int $min, int $max, string $message): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value)) {
            $int = $value;
        } elseif (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            $int = (int) trim($value);
        } elseif (is_float($value) && floor($value) === $value) {
            $int = (int) $value;
        } else {
            $errors[$field] = $message;
            return null;
        }
        if ($int < $min || $int > $max) {
            $errors[$field] = $message;
            return null;
        }
        return $int;
    }

    private function nullableFloat(mixed $value, array &$errors, string $field, float $min, float $max, string $message): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (!is_numeric($value)) {
            $errors[$field] = $message;
            return null;
        }
        $float = (float) $value;
        if ($float < $min || $float > $max) {
            $errors[$field] = $message;
            return null;
        }
        return round($float, 2);
    }

    /** @return string[] */
    private function dependencyInput(mixed $rawDeps): array
    {
        if (is_string($rawDeps)) {
            $decoded = json_decode($rawDeps, true);
            $rawDeps = is_array($decoded) ? $decoded : explode(',', $rawDeps);
        }
        if (!is_array($rawDeps)) {
            return [];
        }
        $out = [];
        foreach ($rawDeps as $depId) {
            if (!is_string($depId) && !is_int($depId)) {
                continue;
            }
            $depId = trim((string) $depId);
            if ($depId !== '' && !in_array($depId, $out, true)) {
                $out[] = $depId;
            }
        }
        return $out;
    }

    /** @param array<string, string[]> $graph */
    private function wouldCreateDependencyCycle(array $graph, string $itemId, array $dependsOnIds): bool
    {
        foreach ($dependsOnIds as $depId) {
            $stack = [$depId];
            $seen = [];
            while ($stack !== []) {
                $current = array_pop($stack);
                if (!is_string($current)) {
                    continue;
                }
                if ($current === $itemId) {
                    return true;
                }
                if (isset($seen[$current])) {
                    continue;
                }
                $seen[$current] = true;
                foreach (($graph[$current] ?? []) as $next) {
                    if (is_string($next)) {
                        $stack[] = $next;
                    }
                }
            }
        }
        return false;
    }

    private function rawDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $text = trim((string) $value);
        return $text === '' ? null : $text;
    }

    private function dateOrNull(mixed $value): ?string
    {
        $text = $this->rawDate($value);
        if ($text === null) {
            return null;
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) !== 1) {
            return null;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $text : null;
    }

    private function event(WorkItemDTO $item, string $type, AuthContextDTO $ctx, string $msg, string $at): void
    {
        $item->events[] = new TimelineEventDTO(Ids::new('evt'), $type, $at, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL, $msg, []);
    }

    private function emitCompletedEvent(AuthContextDTO $ctx, WorkItemDTO $item, ?string $previousStatus): void
    {
        if ($this->events === null || !$this->catalog->isDoneStatus($item->status)) {
            return;
        }
        if ($previousStatus !== null && $this->catalog->isDoneStatus($previousStatus)) {
            return;
        }
        $stamp = $item->completedAt ?? $item->updatedAt;
        $this->events->emit($ctx, 'scope_crepe', 'work_item.completed', [
            'workItemId' => $item->id,
            'reference' => $item->reference,
            'projectId' => $item->projectId,
            'status' => $item->status,
            'storyPoints' => $item->storyPoints,
        ], 'work_item.completed:' . $item->id . ':' . $stamp);
    }
}
