<?php
declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\ProjectRepositoryInterface;
use TinyTickets\Contracts\StandupRepositoryInterface;
use TinyTickets\Contracts\StandupSessionRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ProjectDTO;
use TinyTickets\Dto\StandupDTO;
use TinyTickets\Dto\StandupSessionDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ProjectCatalog;

/**
 * Live standup preparation and shared-screen facilitation.
 *
 * Team members keep private preparation notes for a dated standup. Notes are
 * never exposed to other participants on the board; only the current speaker's
 * notes are shown in the focused shared-screen view when their turn starts.
 */
final class StandupService
{
    public function __construct(
        private readonly StandupRepositoryInterface $standups,
        private readonly StandupSessionRepositoryInterface $sessions,
        private readonly ProjectRepositoryInterface $projects,
        private readonly UserRepositoryInterface $users,
        private readonly ProjectCatalog $catalog,
        private readonly ProjectAccessService $access,
    ) {
    }

    /** @return array<string, mixed> */
    public function board(AuthContextDTO $ctx, string $projectId, array $params = []): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireView($ctx, $project->id);
        $tenantId = $ctx->tenant->id;
        $date = $this->dateOrNull($params['date'] ?? null) ?? substr(Dates::now(), 0, 10);
        $users = [];
        $activeUsers = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $users[$user->id] = $user->name;
            if ($user->active) {
                $activeUsers[$user->id] = $user->name;
            }
        }
        $dayNotes = [];
        $own = null;
        $recent = [];
        foreach ($this->standups->forProject($tenantId, $project->id) as $standup) {
            $row = $this->transform($standup, $users);
            if ($standup->date === $date) {
                $dayNotes[$standup->userId] = $standup;
                if ($standup->userId === $ctx->user->id) {
                    $own = $row;
                }
            }
            if ($standup->userId === $ctx->user->id) {
                $recent[] = $row;
            }
        }
        usort($recent, static fn (array $a, array $b): int => strcmp($b['date'], $a['date']) ?: strcmp($b['updatedAt'], $a['updatedAt']));
        $session = $this->sessions->findByDate($tenantId, $project->id, $date);
        $sessionView = $this->transformSession($ctx, $session, $date, $users, $activeUsers, $dayNotes, $project);
        $currentNotes = null;
        $currentId = $session?->currentSpeakerId;
        if ($currentId !== null && isset($dayNotes[$currentId])) {
            $currentNotes = $this->transform($dayNotes[$currentId], $users);
        }
        $standupAccess = $this->access->standupAccessMap($ctx, $project);
        $sessionAccess = $this->access->standupSessionAccessMap($ctx, $project);
        $sessionView['access'] = $sessionAccess;
        $projectHeader = $this->projectHeader($project);
        $projectHeader['access'] = $this->access->projectAccessMap($ctx, $project);
        return [
            'project' => $projectHeader,
            'date' => $date,
            'checklist' => $this->catalog->standupChecklist(),
            'own' => $own,
            'currentNotes' => $currentNotes,
            'session' => $sessionView,
            'team' => $sessionView['team'],
            'totalPrepared' => $sessionView['preparedCount'],
            'recent' => array_slice($recent, 0, 10),
            'permissions' => [
                'canPrepare' => (bool) ($standupAccess['prepare'] ?? false),
                'canModerate' => (bool) ($standupAccess['moderate'] ?? false),
                'canSetOrder' => (bool) ($standupAccess['set_order'] ?? false),
            ],
            'access' => $standupAccess,
        ];
    }

    /** Save the signed-in user's private preparation notes for a dated standup. */
    public function save(AuthContextDTO $ctx, string $projectId, array $input): StandupDTO
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireWork($ctx, $project->id);
        if ($project->archived) {
            throw HttpException::conflict('Archived projects are read-only.', 'project_archived');
        }
        $errors = [];
        $date = trim((string) ($input['date'] ?? ''));
        if ($date === '') {
            $date = substr(Dates::now(), 0, 10);
        }
        $date = $this->dateOrNull($date);
        if ($date === null) {
            $errors['date'] = 'Enter a valid standup date.';
        }
        $yesterday = trim((string) ($input['yesterday'] ?? ''));
        if (mb_strlen($yesterday) > 2000) {
            $errors['yesterday'] = 'Yesterday must be 2000 characters or fewer.';
        }
        $today = trim((string) ($input['today'] ?? ''));
        if (mb_strlen($today) > 2000) {
            $errors['today'] = 'Today must be 2000 characters or fewer.';
        }
        if ($today === '' && $yesterday === '' && trim((string) ($input['blockers'] ?? '')) === '') {
            $errors['today'] = 'Add at least one preparation note (yesterday, today or blockers).';
        }
        $blockers = trim((string) ($input['blockers'] ?? ''));
        if (mb_strlen($blockers) > 2000) {
            $errors['blockers'] = 'Blockers must be 2000 characters or fewer.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $tenantId = $ctx->tenant->id;
        $now = Dates::now();
        $existing = $this->standups->findByDateAndUser($tenantId, $project->id, (string) $date, $ctx->user->id);
        if ($existing !== null) {
            $existing->yesterday = $yesterday;
            $existing->today = $today;
            $existing->blockers = $blockers;
            $existing->updatedAt = $now;
            $this->standups->save($existing);
            return $existing;
        }
        $standup = new StandupDTO(
            Ids::new('std'),
            $tenantId,
            $project->id,
            (string) $date,
            $ctx->user->id,
            $yesterday,
            $today,
            $blockers,
            $now,
            $now,
        );
        $this->standups->save($standup);
        return $standup;
    }

    /** Set or reorder the team-decided speaking order for a dated standup. */
    public function setOrder(AuthContextDTO $ctx, string $projectId, array $input): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireWork($ctx, $project->id);
        $date = $this->requireDate($input['date'] ?? null);
        $tenantId = $ctx->tenant->id;
        $order = Input::stringList($input['speakingOrder'] ?? []);
        $validUsers = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if ($user->active) {
                $validUsers[$user->id] = true;
            }
        }
        $clean = [];
        foreach ($order as $userId) {
            if (!isset($validUsers[$userId])) {
                throw HttpException::validation(['speakingOrder' => 'Select active users from this tenant as speakers.']);
            }
            if (!in_array($userId, $clean, true)) {
                $clean[] = $userId;
            }
        }
        if ($clean === []) {
            throw HttpException::validation(['speakingOrder' => 'Add at least one speaker to the standup order.']);
        }
        $now = Dates::now();
        $session = $this->sessions->findByDate($tenantId, $project->id, $date);
        if ($session === null) {
            $session = new StandupSessionDTO(Ids::new('stds'), $tenantId, $project->id, $date, $clean, [], null, 120, 'planned', null, null, $now, $now);
        }
        $session->speakingOrder = $clean;
        if (array_key_exists('timerSeconds', $input)) {
            $session->timerSeconds = $this->cleanTimer($input['timerSeconds']);
        }
        if ($session->currentSpeakerId !== null && !in_array($session->currentSpeakerId, $clean, true)) {
            $session->currentSpeakerId = null;
        }
        $session->spokenUserIds = array_values(array_intersect($session->spokenUserIds, $clean));
        $session->updatedAt = $now;
        $this->sessions->save($session);
        return $this->board($ctx, $project->id, ['date' => $date]);
    }

    /**
     * Shared-screen session controls: start, advance/next, previous, select a
     * speaker, update timer/settings, or close the session.
     *
     * @return array<string, mixed>
     */
    public function sessionAction(AuthContextDTO $ctx, string $projectId, array $input): array
    {
        $project = $this->projectOrFail($ctx, $projectId);
        $this->access->requireWork($ctx, $project->id);
        if ($project->archived) {
            throw HttpException::conflict('Archived projects are read-only.', 'project_archived');
        }
        $action = strtolower(trim((string) ($input['action'] ?? '')));
        $date = $this->requireDate($input['date'] ?? null);
        $tenantId = $ctx->tenant->id;
        $now = Dates::now();
        $session = $this->sessions->findByDate($tenantId, $project->id, $date);
        if ($session === null) {
            $session = new StandupSessionDTO(Ids::new('stds'), $tenantId, $project->id, $date, [], [], null, 120, 'planned', null, null, $now, $now);
        }
        if (array_key_exists('timerSeconds', $input)) {
            $session->timerSeconds = $this->cleanTimer($input['timerSeconds']);
        }
        $notes = [];
        foreach ($this->standups->forProject($tenantId, $project->id) as $standup) {
            if ($standup->date === $date) {
                $notes[$standup->userId] = true;
            }
        }
        switch ($action) {
            case 'start':
                if ($session->speakingOrder === []) {
                    $session->speakingOrder = $this->defaultOrder($project, array_keys($notes));
                }
                if ($session->speakingOrder === []) {
                    throw HttpException::validation(['speakingOrder' => 'Set a speaking order before starting the standup.']);
                }
                $requested = trim((string) ($input['userId'] ?? ''));
                if ($requested !== '' && in_array($requested, $session->speakingOrder, true)) {
                    $session->currentSpeakerId = $requested;
                    $idx = array_search($requested, $session->speakingOrder, true);
                    $session->spokenUserIds = array_slice($session->speakingOrder, 0, is_int($idx) ? $idx : 0);
                } else {
                    $session->currentSpeakerId = $session->speakingOrder[0];
                    $session->spokenUserIds = [];
                }
                $session->status = 'active';
                $session->startedAt = $now;
                $session->completedAt = null;
                break;
            case 'advance':
            case 'next':
                if ($session->speakingOrder === []) {
                    throw HttpException::validation(['speakingOrder' => 'Set a speaking order before advancing the standup.']);
                }
                $current = $session->currentSpeakerId ?? $session->speakingOrder[0];
                if (!in_array($current, $session->spokenUserIds, true)) {
                    $session->spokenUserIds[] = $current;
                }
                $index = array_search($current, $session->speakingOrder, true);
                $next = is_int($index) ? ($session->speakingOrder[$index + 1] ?? null) : null;
                if ($next !== null) {
                    $session->currentSpeakerId = $next;
                    $session->status = 'active';
                } else {
                    $session->currentSpeakerId = null;
                    $session->status = 'completed';
                    $session->completedAt = $now;
                }
                break;
            case 'back':
            case 'previous':
                if ($session->speakingOrder === []) {
                    break;
                }
                $index = $session->currentSpeakerId !== null ? array_search($session->currentSpeakerId, $session->speakingOrder, true) : count($session->speakingOrder);
                $prevIndex = max(0, (is_int($index) ? $index : count($session->speakingOrder)) - 1);
                $session->currentSpeakerId = $session->speakingOrder[$prevIndex];
                $session->spokenUserIds = array_values(array_diff($session->spokenUserIds, [$session->currentSpeakerId]));
                $session->status = 'active';
                $session->completedAt = null;
                break;
            case 'select':
                $userId = trim((string) ($input['userId'] ?? ''));
                if ($userId === '' || !in_array($userId, $session->speakingOrder, true)) {
                    throw HttpException::validation(['userId' => 'Select a speaker from the speaking order.']);
                }
                $session->currentSpeakerId = $userId;
                $session->status = 'active';
                $session->completedAt = null;
                $idx = array_search($userId, $session->speakingOrder, true);
                $session->spokenUserIds = array_slice($session->speakingOrder, 0, is_int($idx) ? $idx : 0);
                break;
            case 'close':
                $session->status = 'closed';
                $session->currentSpeakerId = null;
                $session->completedAt = $now;
                break;
            case 'settings':
                break;
            default:
                throw HttpException::validation(['action' => 'Select a valid standup session action.']);
        }
        $session->updatedAt = $now;
        $this->sessions->save($session);
        return $this->board($ctx, $project->id, ['date' => $date]);
    }

    private function transformSession(
        AuthContextDTO $ctx,
        ?StandupSessionDTO $session,
        string $date,
        array $users,
        array $activeUsers,
        array $dayNotes,
        ProjectDTO $project,
    ): array {
        $order = $session?->speakingOrder ?? [];
        $spoken = $session?->spokenUserIds ?? [];
        $currentId = $session?->currentSpeakerId;
        $team = [];
        foreach ($activeUsers as $userId => $name) {
            $team[] = [
                'id' => $userId,
                'name' => $name,
                'prepared' => isset($dayNotes[$userId]),
                'isMember' => $project->leadId === $userId || in_array($userId, $project->memberIds, true),
                'isCurrent' => $currentId === $userId,
                'isSpoken' => in_array($userId, $spoken, true),
            ];
        }
        usort($team, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        $orderRows = [];
        foreach ($order as $index => $userId) {
            $orderRows[] = [
                'userId' => $userId,
                'name' => $users[$userId] ?? 'Unknown user',
                'prepared' => isset($dayNotes[$userId]),
                'isCurrent' => $currentId === $userId,
                'isSpoken' => in_array($userId, $spoken, true),
                'position' => $index + 1,
            ];
        }
        $suggested = $this->defaultOrder($project, array_keys($dayNotes));
        return [
            'id' => $session?->id,
            'projectId' => $project->id,
            'date' => $date,
            'speakingOrder' => $orderRows,
            'suggestedOrder' => $suggested,
            'spokenUserIds' => $spoken,
            'currentSpeakerId' => $currentId,
            'currentSpeakerName' => $currentId !== null ? ($users[$currentId] ?? 'Unknown user') : null,
            'timerSeconds' => $session?->timerSeconds ?? 120,
            'status' => $session?->status ?? 'planned',
            'startedAt' => $session?->startedAt,
            'completedAt' => $session?->completedAt,
            'preparedCount' => count($dayNotes),
            'team' => $team,
        ];
    }

    /** @param string[] $noteUserIds @return string[] */
    private function defaultOrder(ProjectDTO $project, array $noteUserIds): array
    {
        $order = [];
        if ($project->leadId !== null) {
            $order[] = $project->leadId;
        }
        foreach ($project->memberIds as $memberId) {
            if (!in_array($memberId, $order, true)) {
                $order[] = $memberId;
            }
        }
        foreach ($noteUserIds as $userId) {
            if (!in_array($userId, $order, true)) {
                $order[] = $userId;
            }
        }
        return $order;
    }

    private function cleanTimer(mixed $value): int
    {
        $seconds = Input::int($value, 120) ?? 120;
        if ($seconds < 15 || $seconds > 3600) {
            throw HttpException::validation(['timerSeconds' => 'Timer must be between 15 and 3600 seconds.']);
        }
        return $seconds;
    }

    private function requireDate(mixed $value): string
    {
        $date = trim((string) ($value ?? ''));
        if ($date === '') {
            $date = substr(Dates::now(), 0, 10);
        }
        $clean = $this->dateOrNull($date);
        if ($clean === null) {
            throw HttpException::validation(['date' => 'Enter a valid standup date.']);
        }
        return $clean;
    }

    private function projectOrFail(AuthContextDTO $ctx, string $projectId): ProjectDTO
    {
        $project = $this->projects->find($ctx->tenant->id, $projectId);
        if ($project === null) {
            throw HttpException::notFound('Project not found.', 'project_not_found');
        }
        return $project;
    }

    private function dateOrNull(mixed $value): ?string
    {
        $text = trim((string) ($value ?? ''));
        if ($text === '' || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $text, $m) !== 1) {
            return null;
        }
        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $text : null;
    }

    /**
     * @param array<string, string> $users
     * @return array<string, mixed>
     */
    private function transform(StandupDTO $standup, array $users): array
    {
        return [
            'id' => $standup->id,
            'projectId' => $standup->projectId,
            'date' => $standup->date,
            'userId' => $standup->userId,
            'userName' => $users[$standup->userId] ?? 'Unknown user',
            'yesterday' => $standup->yesterday,
            'today' => $standup->today,
            'blockers' => $standup->blockers,
            'hasBlockers' => $standup->blockers !== '',
            'createdAt' => $standup->createdAt,
            'updatedAt' => $standup->updatedAt,
        ];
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
            'capabilities' => $this->catalog->capabilities($project->type),
        ];
    }
}
