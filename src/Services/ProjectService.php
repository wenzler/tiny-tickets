<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\CeremonySessionRepositoryInterface;
use TinyTickets\Contracts\ProblemRepositoryInterface;
use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\SprintRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Contracts\WorkItemRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\SprintDTO;
use TinyTickets\Dto\WorkItemDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ProjectCatalog;

final class ProjectService
{
    public function __construct(
        private readonly ProjectRepositoryInterface $projects,
        private readonly WorkItemRepositoryInterface $workItems,
        private readonly SprintRepositoryInterface $sprints,
        private readonly UserRepositoryInterface $users,
        private readonly ProjectCatalog $catalog,
        private readonly ProjectAccessService $access,
        private readonly ?TicketRepositoryInterface $tickets = null,
        private readonly ?ProblemRepositoryInterface $problems = null,
        private readonly ?CeremonySessionRepositoryInterface $ceremonySessions = null,
    ) {
    }

    public function overview(AuthContextDTO $ctx, array $params = []): array
    {
        $this->access->requireViewAny($ctx);
        $tenantId = $ctx->tenant->id;
        $type = trim((string) ($params['type'] ?? ''));
        $status = trim((string) ($params['status'] ?? ''));
        $search = mb_strtolower(trim((string) ($params['search'] ?? '')));
        $includeArchived = Input::bool($params['includeArchived'] ?? false, false) || $status === 'archived';

        $rows = [];
        $userNames = $this->userNames($tenantId);
        foreach ($this->projects->forTenant($tenantId) as $project) {
            if (!$this->access->canView($ctx, $project->id)) {
                continue;
            }
            if (!$includeArchived && $project->archived) {
                continue;
            }
            if ($type !== '' && $project->type !== $type) {
                continue;
            }
            if ($status !== '' && $project->status !== $status) {
                continue;
            }
            if ($search !== '' && !str_contains(mb_strtolower($project->name . ' ' . $project->key . ' ' . $project->description), $search)) {
                continue;
            }
            $rows[] = $this->transform($project, $userNames, false, $ctx);
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp($a['key'], $b['key']));
        return [
            'projects' => $rows,
            'total' => count($rows),
            'counts' => [
                'all' => count($rows),
                'scrum' => count(array_filter($rows, static fn (array $r): bool => $r['type'] === 'scrum')),
                'kanban' => count(array_filter($rows, static fn (array $r): bool => $r['type'] === 'kanban')),
                'waterfall' => count(array_filter($rows, static fn (array $r): bool => $r['type'] === 'waterfall')),
            ],
        ];
    }

    public function show(AuthContextDTO $ctx, string $id): array
    {
        $project = $this->findOrFail($ctx, $id);
        $this->access->requireView($ctx, $project->id);
        $data = $this->transform($project, $this->userNames($ctx->tenant->id), true, $ctx);
        $data['linkedIncidents'] = $this->linkedIncidents($ctx, $project->id);
        $data['linkedProblems'] = $this->linkedProblems($ctx, $project->id);
        $data['recentCeremonyRecords'] = $this->recentCeremonyRecords($ctx, $project->id);
        $data['ceremonyRecordCount'] = $this->ceremonyRecordCount($ctx, $project->id);
        return $data;
    }

    public function create(AuthContextDTO $ctx, array $input): ProjectDTO
    {
        if (!$this->access->canCreate($ctx)) {
            throw HttpException::forbidden('You do not have permission to create projects.');
        }
        $errors = [];
        $clean = $this->validate($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $project = new ProjectDTO(
            Ids::new('prj'),
            $ctx->tenant->id,
            $clean['key'],
            $clean['name'],
            $clean['description'],
            $clean['type'],
            $clean['status'],
            $clean['leadId'],
            $clean['memberIds'],
            $clean['startDate'],
            $clean['targetDate'],
            $clean['currentPhase'],
            $clean['sprintLengthDays'],
            $clean['wipLimits'],
            $clean['hourlyRate'],
            $now,
            $now,
            $clean['status'] === 'archived',
            $clean['governanceFramework'],
            $clean['currency'],
        );
        $this->projects->save($project);
        return $project;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): ProjectDTO
    {
        $project = $this->findOrFail($ctx, $id);
        $this->access->requireManage($ctx, $project->id);
        if ($project->archived) {
            throw HttpException::conflict('Archived projects are read-only. Restore the project before editing it.', 'project_archived');
        }
        $raw = array_merge($project->toArray(), $input);
        $errors = [];
        $clean = $this->validate($ctx, $raw, $project, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $project->name = $clean['name'];
        $project->description = $clean['description'];
        $project->type = $clean['type'];
        $project->status = $clean['status'];
        if ($project->status === 'archived') {
            $project->archived = true;
        }
        $project->leadId = $clean['leadId'];
        $project->memberIds = $clean['memberIds'];
        $project->startDate = $clean['startDate'];
        $project->targetDate = $clean['targetDate'];
        $project->currentPhase = $clean['currentPhase'];
        $project->sprintLengthDays = $clean['sprintLengthDays'];
        $project->wipLimits = $clean['wipLimits'];
        $project->hourlyRate = $clean['hourlyRate'];
        $project->governanceFramework = $clean['governanceFramework'];
        $project->currency = $clean['currency'];
        $project->updatedAt = Dates::now();
        $this->projects->save($project);
        return $project;
    }

    public function archive(AuthContextDTO $ctx, string $id): ProjectDTO
    {
        $project = $this->findOrFail($ctx, $id);
        $this->access->requireManage($ctx, $project->id);
        $project->status = 'archived';
        $project->archived = true;
        $project->updatedAt = Dates::now();
        $this->projects->save($project);
        return $project;
    }

    public function restore(AuthContextDTO $ctx, string $id): ProjectDTO
    {
        $project = $this->findOrFail($ctx, $id);
        $this->access->requireManage($ctx, $project->id);
        $project->status = 'active';
        $project->archived = false;
        $project->updatedAt = Dates::now();
        $this->projects->save($project);
        return $project;
    }

    public function forecast(AuthContextDTO $ctx, string $id): array
    {
        $project = $this->findOrFail($ctx, $id);
        $this->access->requireView($ctx, $project->id);
        $items = $this->workItems->forProject($ctx->tenant->id, $project->id);
        return $this->forecastFor($items, $project->hourlyRate, $project->currency);
    }

    public function findOrFail(AuthContextDTO $ctx, string $id): ProjectDTO
    {
        $project = $this->projects->find($ctx->tenant->id, $id);
        if ($project === null) {
            throw HttpException::notFound('Project not found.', 'project_not_found');
        }
        return $project;
    }

    /** @return array<string, mixed> */
    private function transform(ProjectDTO $project, array $userNames, bool $detail, AuthContextDTO $ctx): array
    {
        $items = $this->workItems->forProject($project->tenantId, $project->id);
        $sprints = $this->sprints->forProject($project->tenantId, $project->id);
        $stats = $this->statsFrom($project, $items, $sprints);
        $type = $this->catalog->projectType($project->type) ?? [];
        $status = $this->catalog->projectStatus($project->status) ?? [];
        $leadName = $project->leadId !== null ? ($userNames[$project->leadId] ?? null) : null;
        $members = [];
        foreach ($project->memberIds as $memberId) {
            if (isset($userNames[$memberId])) {
                $members[] = ['id' => $memberId, 'name' => $userNames[$memberId]];
            }
        }
        $data = [
            'id' => $project->id,
            'key' => $project->key,
            'name' => $project->name,
            'description' => $project->description,
            'type' => $project->type,
            'typeLabel' => (string) ($type['label'] ?? $project->type),
            'typeIcon' => (string) ($type['icon'] ?? 'bi-kanban'),
            'typeColor' => (string) ($type['color'] ?? 'primary'),
            'status' => $project->status,
            'statusLabel' => (string) ($status['label'] ?? $project->status),
            'statusColor' => (string) ($status['color'] ?? 'secondary'),
            'statusIcon' => (string) ($status['icon'] ?? 'bi-circle'),
            'leadId' => $project->leadId,
            'leadName' => $leadName,
            'memberIds' => $project->memberIds,
            'members' => $members,
            'startDate' => $project->startDate,
            'targetDate' => $project->targetDate,
            'currentPhase' => $project->currentPhase,
            'currentPhaseLabel' => $project->currentPhase !== null ? (string) ($this->catalog->waterfallPhase($project->currentPhase)['label'] ?? $project->currentPhase) : null,
            'sprintLengthDays' => $project->sprintLengthDays,
            'wipLimits' => $project->wipLimits,
            'hourlyRate' => $project->hourlyRate,
            'currency' => $project->currency,
            'effectiveCurrency' => $project->currency ?? $this->catalog->costForecast()['currency'],
            'governanceFramework' => $project->governanceFramework,
            'prince2Governance' => $project->governanceFramework === 'prince2',
            'archived' => $project->archived,
            'stats' => $stats,
            'forecast' => $this->forecastFrom($items, $project->hourlyRate, $project->currency),
            'createdAt' => $project->createdAt,
            'updatedAt' => $project->updatedAt,
            'permissions' => [
                'canManage' => $this->access->canManage($ctx, $project->id) && !$project->archived,
                'canWork' => $this->access->canWork($ctx, $project->id) && !$project->archived,
                'canCeremonies' => $this->access->canCeremony($ctx, $project->id) && !$project->archived,
            ],
        ];
        if ($detail) {
            $capabilities = $this->catalog->capabilities($project->type);
            $data['capabilities'] = $capabilities;
            $data['ceremonies'] = array_values(array_map('strval', is_array($capabilities['ceremonies'] ?? null) ? $capabilities['ceremonies'] : []));
            $data['allowedStatuses'] = $this->catalog->statusesFor($project->type);
            $data['phases'] = $this->catalog->supports($project->type, 'phases') ? $this->catalog->waterfallPhases() : [];
            $data['methodology'] = [
                'projectType' => $type,
                'planningTechniques' => $this->catalog->planningTechniques(),
                'sprintReviewChecklist' => $this->catalog->sprintReviewChecklist(),
                'retrospectivePrompts' => $this->catalog->retrospectivePrompts(),
                'standupChecklist' => $this->catalog->standupChecklist(),
                'definitionOfDone' => $this->catalog->definitionOfDone(),
                'costForecast' => array_merge($this->catalog->costForecast(), [
                    'hourlyRate' => $project->hourlyRate ?? $this->catalog->costForecast()['hourlyRate'],
                    'currency' => $project->currency ?? $this->catalog->costForecast()['currency'],
                ]),
            ];
        }
        return $data;
    }

    /** @param WorkItemDTO[] $items @param SprintDTO[] $sprints */
    private function statsFrom(ProjectDTO $project, array $items, array $sprints): array
    {
        $done = 0;
        $doing = 0;
        $todo = 0;
        $pointsTotal = 0;
        $pointsDone = 0;
        foreach ($items as $item) {
            if ($item->archived) {
                continue;
            }
            if ($this->catalog->isDoneStatus($item->status)) {
                $done++;
            } elseif (($this->catalog->workItemStatus($item->status)['category'] ?? 'todo') === 'doing') {
                $doing++;
            } else {
                $todo++;
            }
            if ($item->storyPoints !== null) {
                $pointsTotal += $item->storyPoints;
                if ($this->catalog->isDoneStatus($item->status)) {
                    $pointsDone += $item->storyPoints;
                }
            }
        }
        $active = null;
        foreach ($sprints as $sprint) {
            if ($sprint->status === 'active' && !$sprint->archived) {
                $active = $sprint;
                break;
            }
        }
        $total = $done + $doing + $todo;
        $sprintItems = 0;
        $sprintPoints = 0;
        $sprintDonePoints = 0;
        if ($active !== null) {
            foreach ($items as $item) {
                if ($item->sprintId !== $active->id || $item->archived) {
                    continue;
                }
                $sprintItems++;
                if ($item->storyPoints !== null) {
                    $sprintPoints += $item->storyPoints;
                    if ($this->catalog->isDoneStatus($item->status)) {
                        $sprintDonePoints += $item->storyPoints;
                    }
                }
            }
        }
        return [
            'total' => $total,
            'todo' => $todo,
            'inProgress' => $doing,
            'done' => $done,
            'progress' => $total > 0 ? (int) round(($done / $total) * 100) : 0,
            'pointsTotal' => $pointsTotal,
            'pointsDone' => $pointsDone,
            'activeSprint' => $active !== null ? [
                'id' => $active->id,
                'name' => $active->name,
                'goal' => $active->goal,
                'startDate' => $active->startDate,
                'endDate' => $active->endDate,
                'capacityPoints' => $active->capacityPoints,
                'committedPoints' => $sprintPoints,
                'completedPoints' => $sprintDonePoints,
                'itemCount' => $sprintItems,
                'doneCount' => count(array_filter($items, fn (WorkItemDTO $i): bool => $i->sprintId === $active->id && !$i->archived && $this->catalog->isDoneStatus($i->status))),
            ] : null,
        ];
    }

    /** @param WorkItemDTO[] $items */
    private function forecastFor(array $items, ?float $hourlyRate = null, ?string $currency = null): array
    {
        return $this->forecastFrom($items, $hourlyRate, $currency);
    }

    /** @param WorkItemDTO[] $items */
    private function forecastFrom(array $items, ?float $hourlyRate = null, ?string $currency = null): array
    {
        $cfg = $this->catalog->costForecast();
        $rate = $hourlyRate ?? $cfg['hourlyRate'];
        $effectiveCurrency = $currency ?? $cfg['currency'];
        $pointsToHours = $cfg['pointsToHours'];
        $totalHours = 0.0;
        $doneHours = 0.0;
        $unestimated = 0;
        foreach ($items as $item) {
            if ($item->archived) {
                continue;
            }
            $hours = $item->estimateHours;
            if ($hours === null && $item->storyPoints !== null) {
                $hours = $item->storyPoints * $pointsToHours;
            }
            if ($hours === null) {
                $hours = 0.0;
                $unestimated++;
            }
            $totalHours += $hours;
            if ($this->catalog->isDoneStatus($item->status)) {
                $doneHours += $hours;
            }
        }
        $remainingHours = max(0.0, $totalHours - $doneHours);
        return [
            'currency' => $effectiveCurrency,
            'hourlyRate' => $rate,
            'pointsToHours' => $pointsToHours,
            'totalHours' => round($totalHours, 2),
            'completedHours' => round($doneHours, 2),
            'remainingHours' => round($remainingHours, 2),
            'forecastCost' => round($totalHours * $rate, 2),
            'completedCost' => round($doneHours * $rate, 2),
            'remainingCost' => round($remainingHours * $rate, 2),
            'unestimatedItems' => $unestimated,
            'note' => $cfg['note'],
        ];
    }

    /** @return array<int, array{id:string,name:string,roleLabel:string,active:bool}> */
    public function userOptions(string $tenantId): array
    {
        $rows = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $role = $user->primaryRole();
            $rows[] = [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $role,
                'roleLabel' => '',
                'active' => $user->active,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return $rows;
    }

    /** @return array<string, string> */
    private function userNames(string $tenantId): array
    {
        $names = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $names[$user->id] = $user->name;
        }
        return $names;
    }

    /** @return array<string, mixed> */
    private function validate(AuthContextDTO $ctx, array $raw, ?ProjectDTO $existing, array &$errors): array
    {
        $tenantId = $ctx->tenant->id;
        $name = trim((string) ($raw['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['name'] = 'Project name must be between 2 and 100 characters.';
        }
        $key = strtoupper(trim((string) ($raw['key'] ?? '')));
        if ($existing !== null) {
            if (isset($raw['key']) && strtoupper(trim((string) $raw['key'])) !== $existing->key) {
                $errors['key'] = 'Project key cannot be changed once the project is created.';
            }
            $key = $existing->key;
        } elseif (preg_match('/^[A-Z][A-Z0-9]{1,9}$/', $key) !== 1) {
            $errors['key'] = 'Project key must be 2-10 uppercase letters or digits and start with a letter.';
        } elseif ($this->projects->findByKey($tenantId, $key) !== null) {
            $errors['key'] = 'This project key is already used in the tenant.';
        }

        $description = trim((string) ($raw['description'] ?? ''));
        if (mb_strlen($description) > 4000) {
            $errors['description'] = 'Description must be 4000 characters or fewer.';
        }
        $type = trim((string) ($raw['type'] ?? 'scrum'));
        if ($this->catalog->projectType($type) === null) {
            $errors['type'] = 'Select a valid project methodology.';
        }
        $status = trim((string) ($raw['status'] ?? 'active'));
        if ($this->catalog->projectStatus($status) === null) {
            $errors['status'] = 'Select a valid project status.';
        }

        $leadId = trim((string) ($raw['leadId'] ?? ''));
        $leadId = $leadId !== '' ? $leadId : null;
        $tenantUserIds = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $tenantUserIds[$user->id] = true;
        }
        if ($leadId !== null && !isset($tenantUserIds[$leadId])) {
            $errors['leadId'] = 'Select a project lead from this tenant.';
        }
        $memberIds = Input::stringList($raw['memberIds'] ?? []);
        foreach ($memberIds as $memberId) {
            if (!isset($tenantUserIds[$memberId])) {
                $errors['memberIds'] = 'Select project members from this tenant.';
                break;
            }
        }
        if ($leadId !== null && !in_array($leadId, $memberIds, true)) {
            $memberIds[] = $leadId;
        }

        $startDate = $this->dateOrNull($raw['startDate'] ?? null);
        if ($this->rawDate($raw['startDate'] ?? null) !== null && $startDate === null) {
            $errors['startDate'] = 'Enter a valid start date.';
        }
        $targetDate = $this->dateOrNull($raw['targetDate'] ?? null);
        if ($this->rawDate($raw['targetDate'] ?? null) !== null && $targetDate === null) {
            $errors['targetDate'] = 'Enter a valid target date.';
        }
        if ($startDate !== null && $targetDate !== null && $targetDate < $startDate) {
            $errors['targetDate'] = 'Target date cannot be before the start date.';
        }

        $sprintLengthDays = Input::int($raw['sprintLengthDays'] ?? 10, 10) ?? 10;
        if ($sprintLengthDays < 1 || $sprintLengthDays > 60) {
            $errors['sprintLengthDays'] = 'Sprint length must be between 1 and 60 days.';
        }

        $hourlyRate = null;
        $rawHourlyRate = $raw['hourlyRate'] ?? null;
        if ($rawHourlyRate !== null && $rawHourlyRate !== '') {
            if (!is_numeric($rawHourlyRate) || (float) $rawHourlyRate < 0 || (float) $rawHourlyRate > 1000000) {
                $errors['hourlyRate'] = 'Hourly rate must be a number between 0 and 1,000,000.';
            } else {
                $hourlyRate = round((float) $rawHourlyRate, 2);
            }
        }

        $governanceFramework = trim((string) ($raw['governanceFramework'] ?? ($existing?->governanceFramework ?? 'standard')));
        if ($governanceFramework === '') {
            $governanceFramework = 'standard';
        }
        if (!in_array($governanceFramework, ['standard', 'prince2'], true)) {
            $errors['governanceFramework'] = 'Select a valid governance framework.';
        }

        $rawCurrency = trim((string) ($raw['currency'] ?? ''));
        $currency = null;
        if ($rawCurrency !== '') {
            $currency = $this->catalog->normalizeCurrency($rawCurrency);
            if ($currency === null) {
                $errors['currency'] = 'Select a valid 3-letter project currency (for example GBP, EUR, USD, CNY/RMB or JPY).';
            }
        }

        $phase = trim((string) ($raw['currentPhase'] ?? ''));
        $phase = $phase !== '' ? $phase : null;
        if ($type !== 'waterfall') {
            $phase = null;
        } elseif ($phase !== null && $this->catalog->waterfallPhase($phase) === null) {
            $errors['currentPhase'] = 'Select a valid waterfall phase.';
        }

        $wipLimits = [];
        if ($type === 'kanban' && is_array($raw['wipLimits'] ?? null)) {
            foreach ($raw['wipLimits'] as $statusId => $limit) {
                if (!is_string($statusId) || $statusId === '') {
                    continue;
                }
                if ($this->catalog->workItemStatus($statusId) === null) {
                    $errors['wipLimits'] = 'WIP limits must use known work item status identifiers.';
                    break;
                }
                $value = Input::int($limit, null);
                if ($value === null || $value < 0 || $value > 999) {
                    $errors['wipLimits'] = 'WIP limits must be whole numbers between 0 and 999.';
                    break;
                }
                if ($value > 0) {
                    $wipLimits[$statusId] = $value;
                }
            }
        }

        return [
            'key' => $key,
            'name' => $name,
            'description' => $description,
            'type' => $type,
            'status' => $status,
            'leadId' => $leadId,
            'memberIds' => array_values(array_unique($memberIds)),
            'startDate' => $startDate,
            'targetDate' => $targetDate,
            'currentPhase' => $phase,
            'sprintLengthDays' => $sprintLengthDays,
            'wipLimits' => $wipLimits,
            'hourlyRate' => $hourlyRate,
            'governanceFramework' => $governanceFramework,
            'currency' => $currency,
        ];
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


    /** @return array<int, array<string, mixed>> */
    private function recentCeremonyRecords(AuthContextDTO $ctx, string $projectId): array
    {
        return array_slice($this->completedCeremonyRecords($ctx, $projectId), 0, 5);
    }

    private function ceremonyRecordCount(AuthContextDTO $ctx, string $projectId): int
    {
        return count($this->completedCeremonyRecords($ctx, $projectId));
    }

    /** @return array<int, array<string, mixed>> */
    private function completedCeremonyRecords(AuthContextDTO $ctx, string $projectId): array
    {
        if ($this->ceremonySessions === null) {
            return [];
        }
        $rows = [];
        foreach ($this->ceremonySessions->forProject($ctx->tenant->id, $projectId) as $session) {
            if ($session->status !== 'completed') {
                continue;
            }
            $def = $this->catalog->ceremonyDefinition($session->ceremonyId) ?? [];
            $rows[] = [
                'id' => $session->id,
                'ceremonyId' => $session->ceremonyId,
                'ceremonyLabel' => (string) ($session->definitionSnapshot['label'] ?? $def['label'] ?? ucfirst(str_replace('_', ' ', $session->ceremonyId))),
                'sprintId' => $session->sprintId,
                'contextId' => $session->contextId,
                'completedAt' => $session->completedAt,
                'summary' => $session->summary,
                'actionCount' => count($session->actionItems),
                'decisionCount' => count($session->decisionLog),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp((string) ($b['completedAt'] ?? ''), (string) ($a['completedAt'] ?? '')));
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function linkedIncidents(AuthContextDTO $ctx, string $projectId): array
    {
        if ($this->tickets === null) {
            return [];
        }
        $rows = [];
        foreach ($this->tickets->forTenant($ctx->tenant->id) as $ticket) {
            if ($ticket->archived || $ticket->projectId !== $projectId) {
                continue;
            }
            $rows[] = [
                'id' => $ticket->id,
                'number' => $ticket->number,
                'title' => $ticket->title,
                'status' => $ticket->status,
                'priority' => $ticket->priority,
                'workItemId' => $ticket->workItemId,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($b['number'], $a['number']));
        return $rows;
    }

    /** @return array<int, array<string, mixed>> */
    private function linkedProblems(AuthContextDTO $ctx, string $projectId): array
    {
        if ($this->problems === null) {
            return [];
        }
        $rows = [];
        foreach ($this->problems->forTenant($ctx->tenant->id) as $problem) {
            if ($problem->archived || $problem->projectId !== $projectId) {
                continue;
            }
            $rows[] = [
                'id' => $problem->id,
                'reference' => $problem->reference,
                'title' => $problem->title,
                'status' => $problem->status,
                'priority' => $problem->priority,
                'workItemId' => $problem->workItemId,
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($b['reference'], $a['reference']));
        return $rows;
    }
}
