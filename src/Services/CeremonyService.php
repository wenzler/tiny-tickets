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
 * Methodology-driven ceremony facilitation: single-facilitator / shared-screen
 * sessions with configurable steps, persisted notes/checklists/votes and
 * work-item refinement during planning.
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
        $definitions = $this->catalog->ceremoniesFor($project->type);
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
        $session = $this->sessions->findByContext($ctx->tenant->id, $project->id, $ceremonyId, $contextId);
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
        $canFacilitate = $this->access->canWork($ctx, $project->id) && !$project->archived;
        return [
            'project' => $this->projectHeader($project),
            'ceremonyId' => $ceremonyId,
            'definition' => $definition,
            'definitions' => array_map(static fn (array $d): array => [
                'id' => (string) ($d['id'] ?? ''),
                'label' => (string) ($d['label'] ?? ''),
                'description' => (string) ($d['description'] ?? ''),
                'stepCount' => is_array($d['steps'] ?? null) ? count($d['steps']) : 0,
                'defaultMinutes' => (int) ($d['defaultMinutes'] ?? 30),
            ], $definitions),
            'contextId' => $contextId,
            'sprintId' => $sprintId !== '' ? $sprintId : null,
            'session' => $this->transformSession($session, $definition, $contextId),
            'items' => $items,
            'sprints' => $sprints,
            'permissions' => [
                'canFacilitate' => $canFacilitate,
                'canRefineItems' => $this->access->canWork($ctx, $project->id) && !$project->archived,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function action(AuthContextDTO $ctx, string $projectId, string $ceremonyId, array $input): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireView($ctx, $project->id);
        $definition = $this->catalog->ceremonyFor($project->type, $ceremonyId);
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
        $session = $this->sessions->findByContext($ctx->tenant->id, $project->id, $ceremonyId, $contextId);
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
            );
        }
        if (array_key_exists('timerSeconds', $input)) {
            $seconds = Input::int($input['timerSeconds'], null);
            if ($seconds === null || $seconds < 15 || $seconds > 14400) {
                throw HttpException::validation(['timerSeconds' => 'Timer must be between 15 and 14400 seconds.']);
            }
            $session->timerSeconds = $seconds;
        }
        $rawAction = trim((string) ($input['action'] ?? ''));
        $actionAliases = ['savestate' => 'saveState', 'goto' => 'goTo', 'adddecision' => 'addDecision', 'commititem' => 'commitItem', 'savesummary' => 'saveSummary'];
        $action = $actionAliases[strtolower($rawAction)] ?? strtolower($rawAction);
        $stepCount = max(1, count($steps));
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

    /** @return array<string, mixed> */
    private function transformSession(?CeremonySessionDTO $session, array $definition, string $contextId): array
    {
        $steps = is_array($definition['steps'] ?? null) ? array_values($definition['steps']) : [];
        $index = $session?->currentStepIndex ?? 0;
        $currentStep = $steps[$index] ?? null;
        return [
            'id' => $session?->id,
            'projectId' => $session?->projectId,
            'ceremonyId' => (string) ($definition['id'] ?? ''),
            'contextId' => $session?->contextId ?? $contextId,
            'status' => $session?->status ?? 'planned',
            'currentStepIndex' => $index,
            'currentStepId' => $currentStep !== null ? (string) ($currentStep['id'] ?? '') : null,
            'stepStates' => $session?->stepStates ?? [],
            'decisionLog' => $session?->decisionLog ?? [],
            'summary' => $session?->summary ?? '',
            'facilitatorId' => $session?->facilitatorId,
            'timerSeconds' => $session?->timerSeconds ?? 300,
            'startedAt' => $session?->startedAt,
            'completedAt' => $session?->completedAt,
            'updatedAt' => $session?->updatedAt,
        ];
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
        $type = $this->catalog->projectType($project->type) ?? [];
        return [
            'id' => $project->id,
            'key' => $project->key,
            'name' => $project->name,
            'type' => $project->type,
            'typeLabel' => (string) ($type['label'] ?? $project->type),
            'typeIcon' => (string) ($type['icon'] ?? 'bi-kanban'),
            'archived' => $project->archived,
            'capabilities' => $this->catalog->capabilities($project->type),
        ];
    }
}
