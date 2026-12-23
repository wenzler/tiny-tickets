<?php
declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\CeremonySessionRepositoryInterface;
use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\SprintRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\CeremonySessionDTO;
use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\SprintDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ProjectCatalog;

/**
 * Methodology-driven ceremony facilitation and read-only ceremony records.
 *
 * In-progress sessions are single-facilitator / shared-screen panels with
 * configurable steps. Completing a session freezes it into an immutable
 * ceremony record (artifact) with a definition snapshot, notes, checklists,
 * votes, decisions, action items and refined work items; starting another
 * session in the same context creates a new record instead of overwriting it.
 */
final class CeremonyService
{
    public function __construct(
        private readonly CeremonySessionRepositoryInterface $sessions,
        private readonly ProjectRepositoryInterface $projects,
        private readonly SprintRepositoryInterface $sprints,
        private readonly UserRepositoryInterface $users,
        private readonly WorkItemService $workItems,
        private readonly ProjectCatalog $catalog,
        private readonly ProjectAccessService $access,
    ) {
    }

    /** @return array<string, mixed> */
    public function overview(AuthContextDTO $ctx, string $projectId, array $params = []): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireView($ctx, $project->id);
        $definitions = $this->catalog->ceremoniesFor($project->type, $project->governanceFramework);
        $ceremonyId = trim((string) ($params['ceremonyId'] ?? ''));
        if ($ceremonyId === '') {
            $ceremonyId = (string) ($definitions[0]['id'] ?? '');
        }
        $definition = null;
        foreach ($definitions as $candidate) {
            if ((string) ($candidate['id'] ?? '') === $ceremonyId) {
                $definition = $candidate;
                break;
            }
        }
        if ($definition === null) {
            throw HttpException::validation(['ceremonyId' => 'Select a ceremony configured for this project methodology.']);
        }
        $contextId = $this->contextId($params);
        $sprintId = trim((string) ($params['sprintId'] ?? ''));
        $session = $this->sessions->findLatestByContext($ctx->tenant->id, $project->id, $ceremonyId, $contextId);
        $items = $this->itemsFor($ctx, $project, $sprintId);
        $sprints = [];
        foreach ($this->sprints->forProject($ctx->tenant->id, $project->id) as $sprint) {
            if ($sprint->archived) {
                continue;
            }
            $sprints[] = [
                'id' => $sprint->id,
                'name' => $sprint->name,
                'goal' => $sprint->goal,
                'status' => $sprint->status,
                'startDate' => $sprint->startDate,
                'endDate' => $sprint->endDate,
            ];
        }
        usort($sprints, static fn (array $a, array $b): int => strcmp($b['startDate'], $a['startDate']));
        $users = [];
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            if ($user->active) {
                $users[] = ['id' => $user->id, 'name' => $user->name];
            }
        }
        usort($users, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        $sessionDef = $this->definitionForSession($project, $session);
        $recordCount = count(array_filter($this->sessions->forProject($ctx->tenant->id, $project->id), static fn (CeremonySessionDTO $s): bool => $s->status === 'completed'));
        $isRecord = $session !== null && $session->status === 'completed';
        $ceremonyAccess = $this->access->ceremonyAccessMap($ctx, $project, $ceremonyId, $isRecord);
        $canFacilitate = (bool) ($ceremonyAccess['facilitate'] ?? false);
        $projectHeader = $this->projectHeader($project);
        $projectHeader['access'] = $this->access->projectAccessMap($ctx, $project);
        return [
            'project' => $projectHeader,
            'ceremonyId' => $ceremonyId,
            'definition' => $sessionDef ?? $definition,
            'definitions' => array_map(static fn (array $d): array => [
                'id' => (string) ($d['id'] ?? ''),
                'label' => (string) ($d['label'] ?? ''),
                'description' => (string) ($d['description'] ?? ''),
                'stepCount' => is_array($d['steps'] ?? null) ? count($d['steps']) : 0,
                'defaultMinutes' => (int) ($d['defaultMinutes'] ?? 30),
            ], $definitions),
            'contextId' => $contextId,
            'sprintId' => $sprintId !== '' ? $sprintId : ($session?->sprintId),
            'session' => $this->transformSession($session, $sessionDef ?? $definition, $contextId, $users),
            'items' => $items,
            'sprints' => $sprints,
            'users' => $users,
            'recordCount' => $recordCount,
            'permissions' => [
                'canFacilitate' => $canFacilitate,
                'canEdit' => (bool) ($ceremonyAccess['edit'] ?? false),
                'canRefineItems' => (bool) ($ceremonyAccess['refine_items'] ?? false),
                'canStartNew' => (bool) ($ceremonyAccess['start_new'] ?? false),
            ],
            'access' => $ceremonyAccess,
        ];
    }

    /** @return array<string, mixed> */
    public function action(AuthContextDTO $ctx, string $projectId, string $ceremonyId, array $input): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireView($ctx, $project->id);
        $definition = $this->catalog->ceremonyFor($project->type, $ceremonyId, $project->governanceFramework);
        if ($definition === null) {
            throw HttpException::notFound('Ceremony not configured for this project methodology.', 'ceremony_not_found');
        }
        $this->access->requireWork($ctx, $project->id);
        if ($project->archived) {
            throw HttpException::conflict('Archived projects are read-only.', 'project_archived');
        }
        $contextId = $this->contextId($input);
        $steps = is_array($definition['steps'] ?? null) ? array_values($definition['steps']) : [];
        $now = Dates::now();
        $rawAction = trim((string) ($input['action'] ?? ''));
        $actionAliases = ['savestate' => 'saveState', 'goto' => 'goTo', 'adddecision' => 'addDecision', 'commititem' => 'commitItem', 'savesummary' => 'saveSummary', 'addactionitem' => 'addActionItem', 'promoteactionitem' => 'promoteActionItem'];
        $action = $actionAliases[strtolower($rawAction)] ?? strtolower($rawAction);
        $latest = $this->sessions->findLatestByContext($ctx->tenant->id, $project->id, $ceremonyId, $contextId);
        $open = $this->sessions->findOpenByContext($ctx->tenant->id, $project->id, $ceremonyId, $contextId);
        if ($open === null && $latest !== null && $latest->status === 'completed' && $action !== 'start') {
            throw HttpException::conflict('Completed ceremony records are read-only. Start a new session instead.', 'ceremony_record_locked');
        }
        $session = $open;
        if ($session === null) {
            $session = new CeremonySessionDTO(
                Ids::new('cer'),
                $ctx->tenant->id,
                $project->id,
                $ceremonyId,
                $contextId,
                'planned',
                0,
                [],
                [],
                '',
                null,
                max(15, (int) ($definition['defaultMinutes'] ?? 5) * 60),
                null,
                null,
                $now,
                $now,
                [],
                trim((string) ($input['sprintId'] ?? '')) !== '' ? trim((string) ($input['sprintId'] ?? '')) : null,
                $definition,
            );
        }
        if ($session->definitionSnapshot === []) {
            $session->definitionSnapshot = $definition;
        }
        if ($session->sprintId === null && trim((string) ($input['sprintId'] ?? '')) !== '') {
            $session->sprintId = trim((string) ($input['sprintId'] ?? ''));
        }
        if (array_key_exists('timerSeconds', $input)) {
            $seconds = Input::int($input['timerSeconds'], null);
            if ($seconds === null || $seconds < 15 || $seconds > 14400) {
                throw HttpException::validation(['timerSeconds' => 'Timer must be between 15 and 14400 seconds.']);
            }
            $session->timerSeconds = $seconds;
        }
        $stepCount = max(1, count($steps));
        $tenantUsers = [];
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            $tenantUsers[$user->id] = $user;
        }
        switch ($action) {
            case 'start':
                $session->status = 'active';
                $session->currentStepIndex = min($session->currentStepIndex, $stepCount - 1);
                $session->facilitatorId = $ctx->user->id;
                $session->startedAt = $session->startedAt ?? $now;
                $session->completedAt = null;
                break;
            case 'reset':
                $session->status = 'planned';
                $session->currentStepIndex = 0;
                $session->stepStates = [];
                $session->decisionLog = [];
                $session->actionItems = [];
                $session->summary = '';
                $session->facilitatorId = $ctx->user->id;
                $session->startedAt = null;
                $session->completedAt = null;
                break;
            case 'goTo':
                $index = Input::int($input['index'] ?? null, null);
                if ($index === null || $index < 0 || $index >= $stepCount) {
                    throw HttpException::validation(['index' => 'Select a valid ceremony step.']);
                }
                $session->currentStepIndex = $index;
                if ($session->status === 'planned') {
                    $session->status = 'active';
                    $session->facilitatorId = $ctx->user->id;
                    $session->startedAt = $session->startedAt ?? $now;
                }
                break;
            case 'next':
                if ($session->currentStepIndex < $stepCount - 1) {
                    $session->currentStepIndex++;
                    $session->status = 'active';
                    $session->facilitatorId = $ctx->user->id;
                    $session->startedAt = $session->startedAt ?? $now;
                } else {
                    $session->status = 'completed';
                    $session->facilitatorId = $ctx->user->id;
                    $session->startedAt = $session->startedAt ?? $now;
                    $session->completedAt = $now;
                }
                break;
            case 'previous':
                $session->currentStepIndex = max(0, $session->currentStepIndex - 1);
                if ($session->status === 'completed') {
                    $session->status = 'active';
                    $session->completedAt = null;
                }
                break;
            case 'saveState':
                $stepId = trim((string) ($input['stepId'] ?? ''));
                $stepDef = $this->stepDefinition($steps, $stepId);
                if ($stepDef === null) {
                    throw HttpException::validation(['stepId' => 'Select a valid ceremony step.']);
                }
                $state = is_array($input['state'] ?? null) ? $input['state'] : [];
                $clean = $this->sanitizeState($stepDef, $state);
                $session->stepStates[$stepId] = array_merge($session->stepStates[$stepId] ?? [], $clean);
                $session->status = $session->status === 'planned' ? 'active' : $session->status;
                $session->facilitatorId = $session->facilitatorId ?? $ctx->user->id;
                $session->startedAt = $session->startedAt ?? $now;
                break;
            case 'addDecision':
                $text = trim((string) ($input['text'] ?? ''));
                if ($text === '' || mb_strlen($text) > 2000) {
                    throw HttpException::validation(['text' => 'Enter a decision between 1 and 2000 characters.']);
                }
                $session->decisionLog[] = [
                    'id' => Ids::new('dec'),
                    'type' => 'decision',
                    'text' => $text,
                    'at' => $now,
                    'byId' => $ctx->user->id,
                    'byName' => $ctx->user->name,
                ];
                break;
            case 'commitItem':
                $itemId = trim((string) ($input['itemId'] ?? ''));
                if ($itemId === '') {
                    throw HttpException::validation(['itemId' => 'Select a work item to refine.']);
                }
                $fields = [];
                foreach (['title', 'description', 'acceptanceCriteria', 'storyPoints', 'estimateHours', 'status', 'sprintId'] as $key) {
                    if (array_key_exists($key, $input)) {
                        $fields[$key] = $input[$key];
                    }
                }
                if ($fields === []) {
                    throw HttpException::validation(['itemId' => 'Provide at least one refined work item field.']);
                }
                $existingItem = $this->workItems->show($ctx, $itemId);
                if (($existingItem['projectId'] ?? null) !== $project->id) {
                    throw HttpException::validation(['itemId' => 'Select a work item from this project.']);
                }
                $updated = $this->workItems->update($ctx, $itemId, $fields);
                $session->decisionLog[] = [
                    'id' => Ids::new('dec'),
                    'type' => 'item_refined',
                    'itemId' => $updated->id,
                    'reference' => $updated->reference,
                    'title' => $updated->title,
                    'storyPoints' => $updated->storyPoints,
                    'sprintId' => $updated->sprintId,
                    'at' => $now,
                    'byId' => $ctx->user->id,
                    'byName' => $ctx->user->name,
                ];
                $stepId = trim((string) ($input['stepId'] ?? ''));
                if ($stepId !== '' && $this->stepDefinition($steps, $stepId) !== null) {
                    $existing = $session->stepStates[$stepId] ?? [];
                    $estimates = is_array($existing['estimates'] ?? null) ? $existing['estimates'] : [];
                    $estimates[$updated->id] = $updated->storyPoints;
                    $existing['estimates'] = $estimates;
                    $session->stepStates[$stepId] = $existing;
                }
                break;
            case 'addActionItem':
                $text = trim((string) ($input['text'] ?? ''));
                if (mb_strlen($text) < 3 || mb_strlen($text) > 1000) {
                    throw HttpException::validation(['text' => 'Enter an action between 3 and 1000 characters.']);
                }
                $ownerId = trim((string) ($input['ownerId'] ?? ''));
                $ownerId = $ownerId !== '' ? $ownerId : null;
                if ($ownerId !== null && !isset($tenantUsers[$ownerId])) {
                    throw HttpException::validation(['ownerId' => 'Select an owner from this tenant.']);
                }
                $dueDate = trim((string) ($input['dueDate'] ?? ''));
                $dueDate = $dueDate !== '' ? $this->dateOrNull($dueDate) : null;
                if (trim((string) ($input['dueDate'] ?? '')) !== '' && $dueDate === null) {
                    throw HttpException::validation(['dueDate' => 'Enter a valid due date.']);
                }
                $session->actionItems[] = [
                    'id' => Ids::new('act'),
                    'text' => $text,
                    'ownerId' => $ownerId,
                    'ownerName' => $ownerId !== null ? ($tenantUsers[$ownerId]->name ?? null) : null,
                    'dueDate' => $dueDate,
                    'status' => 'open',
                    'workItemId' => null,
                    'reference' => null,
                    'createdAt' => $now,
                    'createdById' => $ctx->user->id,
                    'createdByName' => $ctx->user->name,
                ];
                break;
            case 'promoteActionItem':
                $actionItemId = trim((string) ($input['actionItemId'] ?? ''));
                $targetIndex = null;
                foreach ($session->actionItems as $index => $item) {
                    if (($item['id'] ?? null) === $actionItemId) {
                        $targetIndex = $index;
                        break;
                    }
                }
                if ($targetIndex === null) {
                    throw HttpException::notFound('Ceremony action item not found.', 'action_item_not_found');
                }
                if (!empty($session->actionItems[$targetIndex]['workItemId'])) {
                    throw HttpException::conflict('This action item is already linked to a work item.', 'action_item_linked');
                }
                $actionItem = $session->actionItems[$targetIndex];
                $title = trim((string) ($actionItem['text'] ?? 'Ceremony action'));
                if (mb_strlen($title) < 3) {
                    $title = 'Ceremony action: ' . $title;
                }
                $title = mb_substr($title, 0, 200);
                $createInput = [
                    'title' => $title,
                    'description' => 'Created from a ' . (string) ($definition['label'] ?? $ceremonyId) . ' action item: ' . (string) ($actionItem['text'] ?? ''),
                    'type' => 'task',
                    'status' => 'backlog',
                    'priority' => 'medium',
                ];
                $ownerId = is_string($actionItem['ownerId'] ?? null) ? $actionItem['ownerId'] : '';
                if ($ownerId !== '' && isset($tenantUsers[$ownerId])) {
                    $createInput['assigneeId'] = $ownerId;
                }
                if (is_string($actionItem['dueDate'] ?? null) && $actionItem['dueDate'] !== '') {
                    $createInput['dueDate'] = $actionItem['dueDate'];
                }
                $created = $this->workItems->create($ctx, $project->id, $createInput);
                $session->actionItems[$targetIndex]['workItemId'] = $created->id;
                $session->actionItems[$targetIndex]['reference'] = $created->reference;
                $session->actionItems[$targetIndex]['status'] = 'promoted';
                $session->decisionLog[] = [
                    'id' => Ids::new('dec'),
                    'type' => 'action_promoted',
                    'actionItemId' => $actionItemId,
                    'itemId' => $created->id,
                    'reference' => $created->reference,
                    'title' => $created->title,
                    'at' => $now,
                    'byId' => $ctx->user->id,
                    'byName' => $ctx->user->name,
                ];
                break;
            case 'saveSummary':
                $summary = trim((string) ($input['summary'] ?? ''));
                if (mb_strlen($summary) > 10000) {
                    throw HttpException::validation(['summary' => 'Summary must be 10000 characters or fewer.']);
                }
                $session->summary = $summary;
                break;
            case 'complete':
                if (array_key_exists('summary', $input)) {
                    $summary = trim((string) $input['summary']);
                    if (mb_strlen($summary) > 10000) {
                        throw HttpException::validation(['summary' => 'Summary must be 10000 characters or fewer.']);
                    }
                    $session->summary = $summary;
                }
                $session->status = 'completed';
                $session->facilitatorId = $session->facilitatorId ?? $ctx->user->id;
                $session->startedAt = $session->startedAt ?? $now;
                $session->completedAt = $now;
                if ($session->definitionSnapshot === []) {
                    $session->definitionSnapshot = $definition;
                }
                break;
            case 'settings':
                break;
            default:
                throw HttpException::validation(['action' => 'Select a valid ceremony action.']);
        }
        $session->updatedAt = $now;
        $this->sessions->save($session);
        return $this->overview($ctx, $project->id, [
            'ceremonyId' => $ceremonyId,
            'contextId' => $contextId,
            'sprintId' => trim((string) ($input['sprintId'] ?? '')),
        ]);
    }

    /** @return array<string, mixed> */
    public function records(AuthContextDTO $ctx, string $projectId, array $params = []): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireView($ctx, $project->id);
        $tenantId = $ctx->tenant->id;
        $usersById = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $usersById[$user->id] = $user;
        }
        $sprintsById = [];
        foreach ($this->sprints->forProject($tenantId, $project->id) as $sprint) {
            $sprintsById[$sprint->id] = $sprint;
        }
        $ceremonyFilter = trim((string) ($params['ceremonyId'] ?? ''));
        $sprintFilter = trim((string) ($params['sprintId'] ?? ''));
        $dateFilter = trim((string) ($params['date'] ?? ''));
        $records = [];
        foreach ($this->sessions->forProject($tenantId, $project->id) as $session) {
            if ($session->status !== 'completed') {
                continue;
            }
            if ($ceremonyFilter !== '' && $session->ceremonyId !== $ceremonyFilter) {
                continue;
            }
            $sessionSprintId = $session->sprintId ?? (isset($sprintsById[$session->contextId]) ? $session->contextId : null);
            if ($sprintFilter !== '' && $sessionSprintId !== $sprintFilter) {
                continue;
            }
            if ($dateFilter !== '' && !str_starts_with($session->contextId, $dateFilter) && !str_starts_with((string) $session->completedAt, $dateFilter)) {
                continue;
            }
            $definition = $this->definitionForSession($project, $session) ?? [];
            $records[] = $this->artifactFrom($ctx, $project, $session, $definition, $sprintsById, $usersById);
        }
        usort($records, static function (array $a, array $b): int {
            return strcmp((string) ($b['completedAt'] ?? ''), (string) ($a['completedAt'] ?? '')) ?: strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
        });
        $counts = [];
        foreach ($records as $record) {
            $id = (string) ($record['ceremonyId'] ?? '');
            $counts[$id] = ($counts[$id] ?? 0) + 1;
        }
        $recordAccess = $this->access->ceremonyRecordAccessMap($ctx, $project, 'records');
        $ceremonyAccess = $this->access->ceremonyAccessMap($ctx, $project);
        $canFacilitate = (bool) ($ceremonyAccess['facilitate'] ?? false);
        $projectHeader = $this->projectHeader($project);
        $projectHeader['access'] = $this->access->projectAccessMap($ctx, $project);
        return [
            'project' => $projectHeader,
            'records' => $records,
            'total' => count($records),
            'counts' => $counts,
            'selectedId' => trim((string) ($params['recordId'] ?? '')) ?: null,
            'sprints' => array_map(static fn (SprintDTO $s): array => [
                'id' => $s->id, 'name' => $s->name, 'status' => $s->status,
            ], array_values($sprintsById)),
            'permissions' => ['canFacilitate' => $canFacilitate],
            'access' => $recordAccess,
        ];
    }

    /** @return array<string, mixed> */
    public function record(AuthContextDTO $ctx, string $projectId, string $recordId): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireView($ctx, $project->id);
        $session = $this->sessions->find($ctx->tenant->id, $recordId);
        if ($session === null || $session->projectId !== $project->id || $session->status !== 'completed') {
            throw HttpException::notFound('Ceremony record not found.', 'ceremony_record_not_found');
        }
        $usersById = [];
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            $usersById[$user->id] = $user;
        }
        $sprintsById = [];
        foreach ($this->sprints->forProject($ctx->tenant->id, $project->id) as $sprint) {
            $sprintsById[$sprint->id] = $sprint;
        }
        $definition = $this->definitionForSession($project, $session) ?? [];
        $projectHeader = $this->projectHeader($project);
        $projectHeader['access'] = $this->access->projectAccessMap($ctx, $project);
        return [
            'project' => $projectHeader,
            'record' => $this->artifactFrom($ctx, $project, $session, $definition, $sprintsById, $usersById),
            'access' => $this->access->ceremonyRecordAccessMap($ctx, $project, $session->id),
        ];
    }

    private function contextId(array $params): string
    {
        $contextId = trim((string) ($params['contextId'] ?? ''));
        if ($contextId !== '') {
            return $contextId;
        }
        $sprintId = trim((string) ($params['sprintId'] ?? ''));
        if ($sprintId !== '') {
            return $sprintId;
        }
        $date = trim((string) ($params['date'] ?? ''));
        return $date !== '' ? $date : substr(Dates::now(), 0, 10);
    }

    private function itemsFor(AuthContextDTO $ctx, ProjectDTO $project, string $sprintId): array
    {
        $params = ['projectId' => $project->id];
        if ($sprintId !== '') {
            $params['sprintId'] = $sprintId;
        }
        $rows = $this->workItems->list($ctx, $params)['rows'];
        return array_slice($rows, 0, 200);
    }

    private function definitionForSession(ProjectDTO $project, ?CeremonySessionDTO $session): ?array
    {
        if ($session !== null && $session->definitionSnapshot !== []) {
            return $session->definitionSnapshot;
        }
        if ($session !== null) {
            return $this->catalog->ceremonyFor($project->type, $session->ceremonyId, $project->governanceFramework) ?? $this->catalog->ceremonyDefinition($session->ceremonyId);
        }
        return null;
    }

    /** @param array<int, array<string, mixed>> $steps */
    private function stepDefinition(array $steps, string $stepId): ?array
    {
        foreach ($steps as $step) {
            if ((string) ($step['id'] ?? '') === $stepId) {
                return $step;
            }
        }
        return null;
    }

    /** @param array<string, mixed> $step @param array<string, mixed> $state @return array<string, mixed> */
    private function sanitizeState(array $step, array $state): array
    {
        $clean = [];
        if (array_key_exists('notes', $state)) {
            $clean['notes'] = mb_substr(trim((string) $state['notes']), 0, 5000);
        }
        if (array_key_exists('decision', $state)) {
            $clean['decision'] = mb_substr(trim((string) $state['decision']), 0, 2000);
        }
        if (array_key_exists('parkingLot', $state)) {
            $clean['parkingLot'] = mb_substr(trim((string) $state['parkingLot']), 0, 2000);
        }
        if (array_key_exists('vote', $state)) {
            $vote = $state['vote'];
            if (is_array($vote)) {
                $tally = [];
                foreach ($vote as $key => $value) {
                    $tally[mb_substr((string) $key, 0, 40)] = is_numeric($value) ? (int) $value : mb_substr(trim((string) $value), 0, 200);
                }
                $clean['vote'] = $tally;
            } elseif (is_numeric($vote)) {
                $clean['vote'] = (int) $vote;
            } else {
                $clean['vote'] = mb_substr(trim((string) $vote), 0, 200);
            }
        }
        if (array_key_exists('checklist', $state) && is_array($state['checklist'])) {
            $items = [];
            foreach ($state['checklist'] as $key => $value) {
                if (!is_string($key) || $key === '') {
                    continue;
                }
                if (is_array($value)) {
                    $items[$key] = [
                        'checked' => (bool) ($value['checked'] ?? false),
                        'notes' => mb_substr(trim((string) ($value['notes'] ?? '')), 0, 1000),
                    ];
                } else {
                    $items[$key] = (bool) $value;
                }
            }
            $clean['checklist'] = $items;
        }
        return $clean;
    }

    /** @param array<int, array{id:string,name:string}> $users */
    private function transformSession(?CeremonySessionDTO $session, array $definition, string $contextId, array $users = []): array
    {
        $steps = is_array($definition['steps'] ?? null) ? array_values($definition['steps']) : [];
        $index = $session?->currentStepIndex ?? 0;
        $currentStep = $steps[$index] ?? null;
        $userNames = [];
        foreach ($users as $user) {
            $userNames[$user['id']] = $user['name'];
        }
        $actionItems = [];
        foreach (($session?->actionItems ?? []) as $item) {
            $actionItems[] = $item + ['ownerName' => $item['ownerName'] ?? ($item['ownerId'] !== null ? ($userNames[$item['ownerId']] ?? null) : null)];
        }
        return [
            'id' => $session?->id,
            'projectId' => $session?->projectId,
            'ceremonyId' => (string) ($definition['id'] ?? $session?->ceremonyId ?? ''),
            'contextId' => $session?->contextId ?? $contextId,
            'sprintId' => $session?->sprintId,
            'status' => $session?->status ?? 'planned',
            'isRecord' => $session !== null && $session->status === 'completed',
            'currentStepIndex' => $index,
            'currentStepId' => $currentStep !== null ? (string) ($currentStep['id'] ?? '') : null,
            'stepStates' => $session?->stepStates ?? [],
            'decisionLog' => $session?->decisionLog ?? [],
            'actionItems' => $actionItems,
            'summary' => $session?->summary ?? '',
            'facilitatorId' => $session?->facilitatorId,
            'timerSeconds' => $session?->timerSeconds ?? 300,
            'startedAt' => $session?->startedAt,
            'completedAt' => $session?->completedAt,
            'createdAt' => $session?->createdAt,
            'updatedAt' => $session?->updatedAt,
        ];
    }

    /** @param array<string, mixed> $definition @param array<string, SprintDTO> $sprintsById @param array<string, \TinyTickets\Dto\UserDTO> $usersById @return array<string, mixed> */
    private function artifactFrom(AuthContextDTO $ctx, ProjectDTO $project, CeremonySessionDTO $session, array $definition, array $sprintsById, array $usersById): array
    {
        $steps = array_values(is_array($definition['steps'] ?? null) ? $definition['steps'] : []);
        $stepViews = [];
        foreach ($steps as $step) {
            $stepId = (string) ($step['id'] ?? '');
            $state = $session->stepStates[$stepId] ?? [];
            $checklist = [];
            $stepChecklist = is_array($step['checklistItems'] ?? null) ? $step['checklistItems'] : [];
            $stateChecklist = is_array($state['checklist'] ?? null) ? $state['checklist'] : [];
            foreach ($stepChecklist as $checkItem) {
                $checkId = (string) ($checkItem['id'] ?? '');
                $raw = $stateChecklist[$checkId] ?? false;
                $checklist[] = [
                    'id' => $checkId,
                    'label' => (string) ($checkItem['label'] ?? $checkId),
                    'checked' => is_array($raw) ? (bool) ($raw['checked'] ?? false) : (bool) $raw,
                    'notes' => is_array($raw) ? (string) ($raw['notes'] ?? '') : '',
                ];
            }
            $estimates = [];
            if (is_array($state['estimates'] ?? null)) {
                foreach ($state['estimates'] as $itemId => $points) {
                    $estimates[] = ['itemId' => (string) $itemId, 'storyPoints' => $points];
                }
            }
            $hasContent = ((string) ($state['notes'] ?? '') !== '')
                || ((string) ($state['decision'] ?? '') !== '')
                || ((string) ($state['parkingLot'] ?? '') !== '')
                || (array_key_exists('vote', $state) && $state['vote'] !== '' && $state['vote'] !== null)
                || array_filter($checklist, static fn (array $c): bool => $c['checked'] || $c['notes'] !== '') !== []
                || $estimates !== [];
            $stepViews[] = [
                'id' => $stepId,
                'label' => (string) ($step['label'] ?? $stepId),
                'kind' => (string) ($step['kind'] ?? 'discussion'),
                'prompt' => (string) ($step['prompt'] ?? ''),
                'notes' => (string) ($state['notes'] ?? ''),
                'checklist' => $checklist,
                'vote' => $state['vote'] ?? null,
                'decision' => (string) ($state['decision'] ?? ''),
                'parkingLot' => (string) ($state['parkingLot'] ?? ''),
                'estimates' => $estimates,
                'hasContent' => $hasContent,
            ];
        }
        $sprintId = $session->sprintId ?? (isset($sprintsById[$session->contextId]) ? $session->contextId : null);
        $sprint = $sprintId !== null ? ($sprintsById[$sprintId] ?? null) : null;
        $actionItems = [];
        foreach ($session->actionItems as $item) {
            $ownerId = is_string($item['ownerId'] ?? null) ? $item['ownerId'] : null;
            $actionItems[] = [
                'id' => (string) ($item['id'] ?? ''),
                'text' => (string) ($item['text'] ?? ''),
                'ownerId' => $ownerId,
                'ownerName' => $item['ownerName'] ?? ($ownerId !== null ? ($usersById[$ownerId]->name ?? null) : null),
                'dueDate' => $item['dueDate'] ?? null,
                'status' => (string) ($item['status'] ?? 'open'),
                'workItemId' => $item['workItemId'] ?? null,
                'reference' => $item['reference'] ?? null,
                'createdAt' => $item['createdAt'] ?? null,
                'createdByName' => $item['createdByName'] ?? null,
            ];
        }
        $refinedItems = [];
        foreach ($session->decisionLog as $entry) {
            if (($entry['type'] ?? '') === 'item_refined') {
                $refinedItems[] = [
                    'itemId' => $entry['itemId'] ?? null,
                    'reference' => $entry['reference'] ?? null,
                    'title' => $entry['title'] ?? null,
                    'storyPoints' => $entry['storyPoints'] ?? null,
                    'at' => $entry['at'] ?? null,
                    'byName' => $entry['byName'] ?? null,
                ];
            }
        }
        $facilitator = $session->facilitatorId !== null ? ($usersById[$session->facilitatorId] ?? null) : null;
        return [
            'id' => $session->id,
            'projectId' => $session->projectId,
            'ceremonyId' => $session->ceremonyId,
            'ceremonyDescription' => (string) ($definition['description'] ?? ''),
            'status' => 'completed',
            'contextId' => $session->contextId,
            'sprintId' => $sprintId,
            'sprintName' => $sprint?->name,
            'facilitatorId' => $session->facilitatorId,
            'facilitatorName' => $facilitator?->name,
            'startedAt' => $session->startedAt,
            'completedAt' => $session->completedAt,
            'createdAt' => $session->createdAt,
            'updatedAt' => $session->updatedAt,
            'summary' => $session->summary,
            'steps' => $stepViews,
            'stepStates' => $session->stepStates,
            'decisionLog' => $session->decisionLog,
            'actionItems' => $actionItems,
            'refinedItems' => $refinedItems,
            'definition' => [
                'id' => (string) ($definition['id'] ?? $session->ceremonyId),
                'label' => (string) ($definition['label'] ?? ucfirst(str_replace('_', ' ', $session->ceremonyId))),
                'description' => (string) ($definition['description'] ?? ''),
                'defaultMinutes' => (int) ($definition['defaultMinutes'] ?? 30),
                'steps' => $steps,
            ],
            'permissions' => ['canView' => true, 'canEdit' => false],
            'access' => $this->access->ceremonyRecordAccessMap($ctx, $project, $session->id),
        ];
    }

    private function dateOrNull(string $value): ?string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) !== 1) {
            return null;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : null;
    }

    private function projectOrFail(AuthContextDTO $ctx, string $projectId): ProjectDTO
    {
        $project = $this->projects->find($ctx->tenant->id, $projectId);
        if ($project === null) {
            throw HttpException::notFound('Project not found.', 'project_not_found');
        }
        return $project;
    }

    /** @return array<string, mixed> */
    private function projectHeader(ProjectDTO $project): array
    {
        return [
            'id' => $project->id,
            'key' => $project->key,
            'name' => $project->name,
            'type' => $project->type,
            'archived' => $project->archived,
            'capabilities' => $this->catalog->capabilities($project->type),
        ];
    }
}
