<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use DateTimeImmutable;
use DateTimeZone;
use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\ChangeRepositoryInterface;
use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\ImprovementActionRepositoryInterface;
use TinyTickets\Contracts\PirRepositoryInterface;
use TinyTickets\Contracts\ReleaseRepositoryInterface;
use TinyTickets\Contracts\SequenceRepositoryInterface;
use TinyTickets\Contracts\TicketRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ChangeCalendarWindowDTO;
use TinyTickets\Dto\ChangeDTO;
use TinyTickets\Dto\GroupDTO;
use TinyTickets\Dto\ImprovementActionDTO;
use TinyTickets\Dto\PirDTO;
use TinyTickets\Dto\ReleaseDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\TableQuery;

/**
 * Lightweight ITIL release and deployment management on top of changes.
 *
 * Workflow: planned -> ready -> deploying -> deployed | rolled_back
 *           planned | ready -> cancelled
 *
 * Readiness requires at least one linked change, every linked change approved,
 * and every go/no-go item complete. Starting re-checks those conditions plus
 * freeze conflicts across the whole release window and change collisions, then
 * starts each linked change through ChangeService. Recording a deployed outcome
 * auto-completes linked in-progress changes; rolled-back/failed outcomes mark
 * linked in-progress changes failed. Permissions reuse changes.viewAll/manage
 * with the same scoped CI/queue rules as changes.
 */
final class ReleaseService
{
    private const EDITABLE_STATUSES = ['planned', 'ready'];
    private const CANCELABLE_STATUSES = ['planned', 'ready'];
    private const OUTCOMES = ['deployed', 'rolled_back', 'failed'];
    private const VERIFICATION_RESULTS = ['verified', 'failed', 'not_verified'];

    public function __construct(
        private readonly ReleaseRepositoryInterface $releases,
        private readonly SequenceRepositoryInterface $sequences,
        private readonly ChangeRepositoryInterface $changesRepo,
        private readonly ChangeService $changeService,
        private readonly AssetRepositoryInterface $assets,
        private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly ChangeCalendarWindowService $calendarWindows,
        private readonly TicketRepositoryInterface $tickets,
        private readonly PirRepositoryInterface $pirs,
        private readonly ImprovementActionRepositoryInterface $improvementActions,
        private readonly ItsmConfig $config,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?AppEventService $events = null,
    ) {
    }

    private function allows(AuthContextDTO $ctx, string $permission): bool
    {
        return $this->authorization !== null ? $this->authorization->allowsCapability($ctx, $permission) : $ctx->can($permission);
    }

    /** @param string[] $permissions */
    private function allowsAny(AuthContextDTO $ctx, array $permissions): bool
    {
        return $this->authorization !== null ? $this->authorization->allowsAnyCapability($ctx, $permissions) : $ctx->canAny($permissions);
    }

    /** @param array<string, mixed> $refs */
    private function releaseCan(AuthContextDTO $ctx, string $operation, ReleaseDTO $release, array $refs): bool
    {
        if ($this->authorization === null) {
            return false;
        }
        return $this->authorization->can($ctx, 'release', $operation, ChangePolicies::releaseObject($release, $refs['changesById'], $refs['assetsById']));
    }

    /** @param string[] $assetIds @param array<string, AssetDTO>|null $assetsById */
    private function releaseScopeCan(AuthContextDTO $ctx, string $operation, string $tenantId, array $assetIds, ?string $supportGroupId, ?array $assetsById = null): bool
    {
        if ($this->authorization === null) {
            return false;
        }
        $assetsById ??= $this->assetMap($tenantId);
        $groups = [];
        foreach ($assetIds as $assetId) {
            $groups[$assetId] = $assetsById[$assetId]?->supportGroupId;
        }
        return $this->authorization->can($ctx, 'release', $operation, [
            'assetIds' => array_values($assetIds),
            'assetSupportGroups' => $groups,
            'supportGroupId' => $supportGroupId,
        ]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array{items: array<int, array<string, mixed>>, counts: array<string, int>, summary: array<string, mixed>}
     */
    public function overview(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $status = trim((string) ($params['status'] ?? ''));
        $refs = $this->refs($ctx->tenant->id);
        $items = [];
        $counts = ['total' => 0, 'planned' => 0, 'ready' => 0, 'deploying' => 0, 'deployed' => 0, 'rolledBack' => 0, 'failed' => 0, 'cancelled' => 0];
        foreach ($this->releases->forTenant($ctx->tenant->id) as $release) {
            if ($status !== '' && $release->status !== $status) {
                continue;
            }
            $assetIds = $this->releaseAssetIds($release, $refs['changesById']);
            if (!$this->canViewRelease($ctx, $release, $assetIds, $refs)) {
                continue;
            }
            $row = $this->toSummary($release, $refs);
            $items[] = $row;
            $counts['total']++;
            if ($release->status === 'planned') {
                $counts['planned']++;
            } elseif ($release->status === 'ready') {
                $counts['ready']++;
            } elseif ($release->status === 'deploying') {
                $counts['deploying']++;
            } elseif ($release->status === 'deployed') {
                $counts['deployed']++;
            } elseif ($release->status === 'rolled_back') {
                $counts['rolledBack']++;
                if ($release->outcome === 'failed') {
                    $counts['failed']++;
                }
            } elseif ($release->status === 'cancelled') {
                $counts['cancelled']++;
            }
        }
        $completed = $counts['deployed'] + $counts['rolledBack'];
        $summary = [
            'total' => $counts['total'],
            'active' => $counts['planned'] + $counts['ready'] + $counts['deploying'],
            'successRatePercent' => $completed > 0 ? round($counts['deployed'] / $completed * 100, 1) : null,
        ];
        if (TableQuery::isTableRequest($params)) {
            $tab = trim((string) ($params['tab'] ?? $params['bucket'] ?? 'all'));
            if (!in_array($tab, ['all', 'active', 'past'], true)) {
                $tab = 'all';
            }
            $tableRows = array_values(array_filter($items, static function (array $row) use ($tab): bool {
                $status = (string) ($row['status'] ?? '');
                if ($tab === 'active') {
                    return in_array($status, ['planned', 'ready', 'deploying'], true);
                }
                if ($tab === 'past') {
                    return in_array($status, ['deployed', 'rolled_back', 'cancelled'], true);
                }
                return true;
            }));
            $page = TableQuery::apply(
                $tableRows,
                $params,
                ['reference', 'name', 'description', 'ownerName', 'supportGroupName', 'status', 'version', 'outcome'],
                ['reference', 'name', 'status', 'plannedStart', 'updatedAt', 'createdAt', 'version'],
                'updatedAt',
                'desc'
            );
            return [
                'counts' => $counts,
                'summary' => $summary,
                'tab' => $tab,
                'total' => $page['total'],
                'rows' => $page['rows'],
            ];
        }
        return [
            'items' => $items,
            'counts' => $counts,
            'summary' => $summary,
        ];
    }

    /** @return array<string, mixed> */
    public function show(AuthContextDTO $ctx, string $id): array
    {
        $this->requireView($ctx);
        $release = $this->findOrFail($ctx, $id);
        $refs = $this->refs($ctx->tenant->id);
        $assetIds = $this->releaseAssetIds($release, $refs['changesById']);
        if (!$this->canViewRelease($ctx, $release, $assetIds, $refs)) {
            throw HttpException::notFound('Release not found.', 'release_not_found');
        }
        return $this->toApi($ctx, $release, $refs);
    }

    /** @param array<string, mixed> $input */
    public function create(AuthContextDTO $ctx, array $input): ReleaseDTO
    {
        $this->requireView($ctx);
        $errors = [];
        $clean = $this->validate($ctx, $input, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $changeIds = $clean['changeIds'];
        $assetIds = $this->assetIdsForChangeIds($ctx->tenant->id, $changeIds);
        $this->requireManage($ctx, null, $assetIds, $clean['supportGroupId']);
        $now = Dates::now();
        $release = new ReleaseDTO(
            id: Ids::new('rel'),
            tenantId: $ctx->tenant->id,
            reference: $this->sequences->nextReleaseNumber($ctx->tenant->id),
            name: $clean['name'],
            description: $clean['description'],
            version: $clean['version'],
            ownerId: $clean['ownerId'],
            supportGroupId: $clean['supportGroupId'],
            status: 'planned',
            plannedStart: $clean['plannedStart'],
            plannedEnd: $clean['plannedEnd'],
            maintenanceWindowId: $clean['maintenanceWindowId'],
            changeIds: $changeIds,
            goNoGo: $clean['goNoGo'],
            actualStart: null,
            actualEnd: null,
            outcome: null,
            outcomeNotes: '',
            rollbackReason: null,
            verificationResult: null,
            incidentIds: [],
            createdById: $ctx->user->id,
            cancelledAt: null,
            cancelledById: null,
            cancelReason: null,
            events: [],
            createdAt: $now,
            updatedAt: $now,
        );
        $this->addEvent(
            $release,
            'release_created',
            $ctx,
            sprintf('Release planned with %d linked change%s.', count($changeIds), count($changeIds) === 1 ? '' : 's'),
            ['changeIds' => $changeIds],
            $now
        );
        $this->releases->save($release);
        $this->events?->emit($ctx, 'tiny_tickets', 'release.created', [
            'releaseId' => $release->id,
            'reference' => $release->reference,
            'status' => $release->status,
            'changeIds' => $release->changeIds,
        ], 'release.created:' . $release->id);
        return $release;
    }

    /** @param array<string, mixed> $input */
    public function update(AuthContextDTO $ctx, string $id, array $input): ReleaseDTO
    {
        $this->requireView($ctx);
        $existing = $this->findOrFail($ctx, $id);
        $this->requireManage($ctx, $existing);
        if (!in_array($existing->status, self::EDITABLE_STATUSES, true)) {
            throw HttpException::conflict(
                'Only planned or ready releases can be edited. Deploying, deployed, rolled-back and cancelled releases are read-only.',
                'release_not_editable'
            );
        }
        if ($input === []) {
            return $existing;
        }
        $raw = array_merge($existing->toArray(), $input);
        $errors = [];
        $clean = $this->validate($ctx, $raw, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $assetIds = $this->assetIdsForChangeIds($ctx->tenant->id, $clean['changeIds']);
        $this->requireManage($ctx, null, $assetIds, $clean['supportGroupId']);
        $now = Dates::now();
        $release = new ReleaseDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            reference: $existing->reference,
            name: $clean['name'],
            description: $clean['description'],
            version: $clean['version'],
            ownerId: $clean['ownerId'],
            supportGroupId: $clean['supportGroupId'],
            status: $existing->status,
            plannedStart: $clean['plannedStart'],
            plannedEnd: $clean['plannedEnd'],
            maintenanceWindowId: $clean['maintenanceWindowId'],
            changeIds: $clean['changeIds'],
            goNoGo: $clean['goNoGo'],
            actualStart: $existing->actualStart,
            actualEnd: $existing->actualEnd,
            outcome: $existing->outcome,
            outcomeNotes: $existing->outcomeNotes,
            rollbackReason: $existing->rollbackReason,
            verificationResult: $existing->verificationResult,
            incidentIds: $existing->incidentIds,
            createdById: $existing->createdById,
            cancelledAt: $existing->cancelledAt,
            cancelledById: $existing->cancelledById,
            cancelReason: $existing->cancelReason,
            events: $existing->events,
            createdAt: $existing->createdAt,
            updatedAt: $now,
            archived: $existing->archived,
        );
        $this->addEvent($release, 'release_updated', $ctx, 'Release details updated.', [], $now);
        $this->releases->save($release);
        $this->events?->emit($ctx, 'tiny_tickets', 'release.updated', [
            'releaseId' => $release->id,
            'reference' => $release->reference,
            'status' => $release->status,
            'changeIds' => $release->changeIds,
        ], 'release.updated:' . $release->id . ':' . $release->updatedAt);
        return $release;
    }

    public function markReady(AuthContextDTO $ctx, string $id): ReleaseDTO
    {
        $this->requireView($ctx);
        $release = $this->findOrFail($ctx, $id);
        $this->requireManage($ctx, $release);
        if ($release->status !== 'planned') {
            throw HttpException::conflict('Only planned releases can be marked ready for deployment.', 'release_not_planned');
        }
        $refs = $this->refs($ctx->tenant->id);
        $linked = $this->linkedChanges($release, $refs['changesById']);
        if ($release->changeIds === [] || $linked === []) {
            throw HttpException::conflict('Link at least one approved change before marking the release ready.', 'release_no_changes');
        }
        $unapproved = $this->unapprovedChanges($release, $refs['changesById']);
        if ($unapproved !== []) {
            throw HttpException::conflict(
                'Every linked change must be approved before the release can be marked ready.',
                'release_changes_not_approved',
                ['changes' => $unapproved]
            );
        }
        $incomplete = array_values(array_filter($release->goNoGo, static fn (array $item): bool => !$item['done']));
        if ($incomplete !== []) {
            throw HttpException::conflict(
                sprintf('Complete all go/no-go checks before marking the release ready (%d remaining).', count($incomplete)),
                'release_go_no_go_incomplete',
                ['remaining' => array_map(static fn (array $item): array => ['id' => $item['id'], 'label' => $item['label']], $incomplete)]
            );
        }
        $now = Dates::now();
        $release->status = 'ready';
        $release->updatedAt = $now;
        $this->addEvent($release, 'release_ready', $ctx, 'Release marked ready for deployment; all go/no-go checks complete and linked changes approved.', ['changeIds' => $release->changeIds], $now);
        $this->releases->save($release);
        $this->events?->emit($ctx, 'tiny_tickets', 'release.ready', [
            'releaseId' => $release->id,
            'reference' => $release->reference,
            'status' => $release->status,
            'changeIds' => $release->changeIds,
        ], 'release.ready:' . $release->id . ':' . $release->updatedAt);
        return $release;
    }

    public function start(AuthContextDTO $ctx, string $id): ReleaseDTO
    {
        $this->requireView($ctx);
        $release = $this->findOrFail($ctx, $id);
        $this->requireManage($ctx, $release);
        if ($release->status !== 'ready') {
            throw HttpException::conflict('Only ready releases can start deployment.', 'release_not_ready');
        }
        $refs = $this->refs($ctx->tenant->id);
        $this->assertDeployable($release, $refs);
        $now = Dates::now();
        $originals = [];
        try {
            foreach ($release->changeIds as $changeId) {
                $change = $refs['changesById'][$changeId] ?? null;
                if ($change === null) {
                    continue;
                }
                $originals[$change->id] = clone $change;
                $this->changeService->start($ctx, $change->id);
            }
        } catch (\Throwable $e) {
            foreach ($originals as $original) {
                $this->changesRepo->save($original);
            }
            throw $e;
        }
        $release->status = 'deploying';
        $release->actualStart = $now;
        $release->updatedAt = $now;
        $this->addEvent($release, 'release_started', $ctx, 'Release deployment started; linked changes moved to in progress.', ['changeIds' => $release->changeIds], $now);
        $this->releases->save($release);
        $this->events?->emit($ctx, 'tiny_tickets', 'release.started', [
            'releaseId' => $release->id,
            'reference' => $release->reference,
            'status' => $release->status,
            'changeIds' => $release->changeIds,
        ], 'release.started:' . $release->id . ':' . $release->updatedAt);
        return $release;
    }

    /** @param array<string, mixed> $input */
    public function recordOutcome(AuthContextDTO $ctx, string $id, array $input): ReleaseDTO
    {
        $this->requireView($ctx);
        $release = $this->findOrFail($ctx, $id);
        $this->requireManage($ctx, $release);
        if ($release->status !== 'deploying') {
            throw HttpException::conflict('Only a deploying release can record a deployment outcome.', 'release_not_deploying');
        }
        $errors = [];
        $outcome = strtolower(trim((string) (Input::str($input, 'outcome', '') ?? '')));
        $outcome = match ($outcome) {
            'completed', 'complete', 'success', 'successful', 'released' => 'deployed',
            'rollback', 'rolled-back', 'rollback_failed' => 'rolled_back',
            'failure', 'failed' => 'failed',
            default => $outcome,
        };
        if (!in_array($outcome, self::OUTCOMES, true)) {
            $errors['outcome'] = 'Select deployed, rolled back or failed as the deployment outcome.';
        }

        $outcomeNotes = Input::str($input, 'outcomeNotes', null);
        if ($outcomeNotes === null) {
            $outcomeNotes = Input::str($input, 'deploymentNotes', Input::str($input, 'implementationNotes', '') ?? '');
        }
        $outcomeNotes = trim((string) $outcomeNotes);
        if (mb_strlen($outcomeNotes) > 5000) {
            $errors['outcomeNotes'] = 'Outcome notes must be 5000 characters or fewer.';
        }

        $rollbackReason = Input::str($input, 'rollbackReason', null);
        if ($rollbackReason === null) {
            $rollbackReason = Input::str($input, 'rollbackNotes', '') ?? '';
        }
        $rollbackReason = trim((string) $rollbackReason);
        if (in_array($outcome, ['rolled_back', 'failed'], true) && mb_strlen($rollbackReason) < 3) {
            $errors['rollbackReason'] = 'Enter a rollback/failure reason between 3 and 2000 characters.';
        }
        if (mb_strlen($rollbackReason) > 2000) {
            $errors['rollbackReason'] = 'Rollback reason must be 2000 characters or fewer.';
        }

        $verificationRaw = strtolower(trim((string) (Input::str($input, 'verificationResult', '') ?? '')));
        $verification = match ($verificationRaw) {
            '', 'none' => null,
            'passed', 'pass', 'verified' => 'verified',
            'failed', 'fail' => 'failed',
            'not_verified', 'not-verified', 'pending', 'unverified' => 'not_verified',
            default => $verificationRaw,
        };
        if ($verification !== null && !in_array($verification, self::VERIFICATION_RESULTS, true)) {
            $errors['verificationResult'] = 'Select verified, failed or not verified as the verification result.';
        }

        $incidentRaw = array_key_exists('incidentIds', $input)
            ? $input['incidentIds']
            : (array_key_exists('linkedIncidentIds', $input) ? $input['linkedIncidentIds'] : $release->incidentIds);
        $incidentIds = Input::stringList($incidentRaw);
        $scopeRefs = null;
        foreach ($incidentIds as $incidentId) {
            $ticket = $this->tickets->find($ctx->tenant->id, $incidentId);
            if ($ticket === null) {
                $errors['incidentIds'] = 'One or more linked incidents do not exist in this tenant.';
                break;
            }
            $scopeRefs ??= $this->refs($ctx->tenant->id);
            if (!$this->releaseScopeCan($ctx, 'record_outcome', $ctx->tenant->id, $ticket->assetIds, null, $scopeRefs['assetsById'])) {
                $errors['incidentIds'] = 'One or more linked incidents are outside your change scope.';
                break;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $now = Dates::now();
        $refs = $this->refs($ctx->tenant->id);
        $linkedChanges = $this->linkedChanges($release, $refs['changesById']);
        $originals = [];
        try {
            foreach ($linkedChanges as $change) {
                if ($change->status !== 'in_progress') {
                    continue;
                }
                $originals[$change->id] = clone $change;
                $suffix = $outcome === 'deployed'
                    ? sprintf('Release %s deployed.%s', $release->reference, $outcomeNotes !== '' ? ' ' . $outcomeNotes : '')
                    : sprintf('Release %s rolled back (%s). Reason: %s', $release->reference, $outcome === 'failed' ? 'failed' : 'rolled back', $rollbackReason);
                $notes = mb_substr($suffix, 0, 2000);
                $this->changeService->complete($ctx, $change->id, [
                    'outcome' => $outcome === 'deployed' ? 'completed' : 'failed',
                    'implementationNotes' => $notes,
                ]);
            }
        } catch (\Throwable $e) {
            foreach ($originals as $original) {
                $this->changesRepo->save($original);
            }
            throw $e;
        }

        $release->status = $outcome === 'deployed' ? 'deployed' : 'rolled_back';
        $release->outcome = $outcome;
        $release->actualEnd = $now;
        $release->outcomeNotes = $outcomeNotes;
        $release->rollbackReason = $rollbackReason !== '' ? $rollbackReason : null;
        $release->verificationResult = $verification;
        $release->incidentIds = $incidentIds;
        $release->updatedAt = $now;
        $label = $outcome === 'deployed' ? 'deployed successfully' : ($outcome === 'failed' ? 'failed and rolled back' : 'rolled back');
        $message = sprintf('Release %s %s.', $release->reference, $label);
        if ($verification !== null) {
            $message .= ' Verification: ' . $this->verificationLabel($verification) . '.';
        }
        if ($rollbackReason !== '') {
            $message .= ' Rollback reason: ' . $rollbackReason;
        }
        if ($incidentIds !== []) {
            $message .= sprintf(' Linked %d incident%s.', count($incidentIds), count($incidentIds) === 1 ? '' : 's');
        }
        $this->addEvent($release, 'release_outcome_recorded', $ctx, $message, [
            'outcome' => $outcome,
            'verificationResult' => $verification,
            'rollbackReason' => $release->rollbackReason,
            'incidentIds' => $incidentIds,
            'changeIds' => $release->changeIds,
        ], $now);
        $this->releases->save($release);
        $eventType = match ($outcome) {
            'deployed' => 'release.deployed',
            'rolled_back' => 'release.rolled_back',
            default => 'release.failed',
        };
        $this->events?->emit($ctx, 'tiny_tickets', $eventType, [
            'releaseId' => $release->id,
            'reference' => $release->reference,
            'status' => $release->status,
            'outcome' => $outcome,
            'verificationResult' => $verification,
            'changeIds' => $release->changeIds,
            'incidentIds' => $incidentIds,
        ], $eventType . ':' . $release->id . ':' . $release->updatedAt);
        return $release;
    }

    /** @param array<string, mixed> $input */
    public function cancel(AuthContextDTO $ctx, string $id, array $input): ReleaseDTO
    {
        $this->requireView($ctx);
        $release = $this->findOrFail($ctx, $id);
        $this->requireManage($ctx, $release);
        if (!in_array($release->status, self::CANCELABLE_STATUSES, true)) {
            throw HttpException::conflict('Only planned or ready releases can be cancelled.', 'release_not_cancellable');
        }
        $reason = trim((string) (Input::str($input, 'reason', '') ?? ''));
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw HttpException::validation(['reason' => 'Enter a cancellation reason between 3 and 500 characters.']);
        }
        $now = Dates::now();
        $release->status = 'cancelled';
        $release->cancelledAt = $now;
        $release->cancelledById = $ctx->user->id;
        $release->cancelReason = $reason;
        $release->updatedAt = $now;
        $this->addEvent($release, 'release_cancelled', $ctx, 'Release cancelled. Reason: ' . $reason, ['reason' => $reason], $now);
        $this->releases->save($release);
        $this->events?->emit($ctx, 'tiny_tickets', 'release.cancelled', [
            'releaseId' => $release->id,
            'reference' => $release->reference,
            'status' => $release->status,
            'changeIds' => $release->changeIds,
        ], 'release.cancelled:' . $release->id . ':' . $release->updatedAt);
        return $release;
    }

    /**
     * Active freeze conflicts for a release window (used by the service API
     * and detail projection).
     *
     * @param string[] $assetIds
     * @param array<string,AssetDTO> $assetsById
     * @return array<int, array<string, mixed>>
     */
    public function freezeConflicts(ReleaseDTO $release, array $assetIds, array $assetsById): array
    {
        return $this->calendarWindows->freezeConflictsForWindow(
            $release->tenantId,
            $release->plannedStart,
            $release->plannedEnd,
            $assetIds,
            $assetsById
        );
    }

    // ---------------------------------------------------------------------
    // Projections
    // ---------------------------------------------------------------------

    /**
     * @param array<string, mixed> $refs
     * @return array<string, mixed>
     */
    private function toSummary(ReleaseDTO $release, array $refs): array
    {
        $linked = $this->linkedChanges($release, $refs['changesById']);
        $assetIds = $this->releaseAssetIds($release, $refs['changesById']);
        $collisions = [];
        foreach ($linked as $change) {
            if (in_array($change->status, ['draft', 'submitted', 'approved', 'in_progress'], true)) {
                foreach ($this->changeService->collisions($change, $refs['assetsById']) as $collision) {
                    $collisions[] = $collision + ['linkedChangeId' => $change->id, 'linkedChangeReference' => $change->reference];
                }
            }
        }
        $freezes = $this->freezeConflicts($release, $assetIds, $refs['assetsById']);
        $done = count(array_filter($release->goNoGo, static fn (array $item): bool => $item['done']));
        $owner = $release->ownerId !== null ? ($refs['usersById'][$release->ownerId] ?? null) : null;
        $group = $release->supportGroupId !== null ? ($refs['groupsById'][$release->supportGroupId] ?? null) : null;
        return [
            'id' => $release->id,
            'tenantId' => $release->tenantId,
            'reference' => $release->reference,
            'name' => $release->name,
            'description' => $release->description,
            'version' => $release->version,
            'status' => $release->status,
            'plannedStart' => $release->plannedStart,
            'plannedEnd' => $release->plannedEnd,
            'ownerId' => $release->ownerId,
            'ownerName' => $owner?->name,
            'supportGroupId' => $release->supportGroupId,
            'supportGroupName' => $group?->name,
            'changeIds' => array_values($release->changeIds),
            'changeCount' => count($release->changeIds),
            'linkedChangeCount' => count($linked),
            'linkedChanges' => array_map(fn (ChangeDTO $change): array => $this->changeSummary($change, $refs), $linked),
            'goNoGoTotal' => count($release->goNoGo),
            'goNoGoCompleted' => $done,
            'goNoGoAllDone' => $release->goNoGo !== [] && $done === count($release->goNoGo),
            'hasCollisions' => $collisions !== [],
            'collisionCount' => count($collisions),
            'hasFreezeConflict' => $freezes !== [],
            'freezeCount' => count($freezes),
            'actualStart' => $release->actualStart,
            'actualEnd' => $release->actualEnd,
            'outcome' => $release->outcome,
            'verificationResult' => $release->verificationResult,
            'incidentCount' => count($release->incidentIds),
            'createdAt' => $release->createdAt,
            'updatedAt' => $release->updatedAt,
        ];
    }

    /**
     * @param array<string, mixed> $refs
     * @return array<string, mixed>
     */
    private function toApi(AuthContextDTO $ctx, ReleaseDTO $release, array $refs): array
    {
        $data = $this->toSummary($release, $refs);
        $linked = $this->linkedChanges($release, $refs['changesById']);
        $assetIds = $this->releaseAssetIds($release, $refs['changesById']);
        $collisions = [];
        foreach ($linked as $change) {
            if (in_array($change->status, ['draft', 'submitted', 'approved', 'in_progress'], true)) {
                foreach ($this->changeService->collisions($change, $refs['assetsById']) as $collision) {
                    $collisions[] = $collision + ['linkedChangeId' => $change->id, 'linkedChangeReference' => $change->reference];
                }
            }
        }
        $freezes = $this->freezeConflicts($release, $assetIds, $refs['assetsById']);
        $unapproved = $this->unapprovedChanges($release, $refs['changesById']);
        $incomplete = array_values(array_filter($release->goNoGo, static fn (array $item): bool => !$item['done']));
        $window = $this->maintenanceWindow($release, $refs['assetsById']);
        $assets = [];
        foreach ($assetIds as $assetId) {
            $asset = $refs['assetsById'][$assetId] ?? null;
            if ($asset !== null) {
                $assets[] = [
                    'id' => $asset->id,
                    'ciNumber' => $asset->ciNumber,
                    'name' => $asset->name,
                    'type' => $asset->type,
                    'supportGroupId' => $asset->supportGroupId,
                ];
            }
        }
        $incidents = [];
        foreach ($release->incidentIds as $incidentId) {
            $ticket = $this->tickets->find($ctx->tenant->id, $incidentId);
            if ($ticket !== null) {
                $incidents[] = [
                    'id' => $ticket->id,
                    'number' => $ticket->number,
                    'title' => $ticket->title,
                    'status' => $ticket->status,
                    'majorIncident' => $ticket->majorIncident,
                ];
            }
        }
        $linkedPirs = [];
        foreach ($this->pirs->forTenant($ctx->tenant->id) as $pir) {
            if ($pir->releaseId === $release->id
                || ($pir->changeId !== null && in_array($pir->changeId, $release->changeIds, true))
                || ($pir->ticketId !== null && in_array($pir->ticketId, $release->incidentIds, true))) {
                $row = $pir->toArray();
                $linkedPirs[] = $row;
            }
        }
        $actions = [];
        foreach ($this->improvementActions->forTenant($ctx->tenant->id) as $action) {
            $isReleaseLink = $action->sourceType === 'release_failure' && $action->sourceId === $release->id;
            $isChangeLink = $action->sourceType === 'change_failure' && $action->sourceId !== null && in_array($action->sourceId, $release->changeIds, true);
            if ($isReleaseLink || $isChangeLink) {
                $row = $action->toArray();
                $row['ownerName'] = $action->ownerId !== null ? ($refs['usersById'][$action->ownerId] ?? null)?->name : null;
                $actions[] = $row;
            }
        }
        $canManage = $this->canManageRelease($ctx, $release, $release->supportGroupId, $refs);
        $canEdit = $canManage && in_array($release->status, self::EDITABLE_STATUSES, true);
        return $data + [
            'description' => $release->description,
            'ownerId' => $release->ownerId,
            'ownerName' => $data['ownerName'],
            'supportGroupId' => $release->supportGroupId,
            'supportGroupName' => $data['supportGroupName'],
            'maintenanceWindowId' => $release->maintenanceWindowId,
            'maintenanceWindow' => $window,
            'goNoGo' => array_values($release->goNoGo),
            'actualStart' => $release->actualStart,
            'actualEnd' => $release->actualEnd,
            'outcome' => $release->outcome,
            'outcomeNotes' => $release->outcomeNotes,
            'rollbackReason' => $release->rollbackReason,
            'verificationResult' => $release->verificationResult,
            'incidentIds' => array_values($release->incidentIds),
            'incidents' => $incidents,
            'assets' => $assets,
            'collisions' => array_values($collisions),
            'freezeConflicts' => array_values($freezes),
            'linkedPirs' => $linkedPirs,
            'improvementActions' => $actions,
            'events' => array_map(static fn (TimelineEventDTO $event): array => $event->toArray(), $release->events),
            'cancelledAt' => $release->cancelledAt,
            'cancelledById' => $release->cancelledById,
            'cancelReason' => $release->cancelReason,
            'readiness' => [
                'hasChanges' => $release->changeIds !== [] && $linked !== [],
                'unapprovedChangeCount' => count($unapproved),
                'unapprovedChanges' => $unapproved,
                'goNoGoComplete' => $incomplete === [],
                'goNoGoRemaining' => count($incomplete),
                'collisionCount' => count($collisions),
                'freezeConflictCount' => count($freezes),
                'canDeploy' => $release->status === 'ready'
                    && $release->changeIds !== [] && $linked !== []
                    && $unapproved === []
                    && $incomplete === []
                    && $collisions === []
                    && $freezes === [],
            ],
            'permissions' => [
                'canEdit' => $canEdit,
                'canMarkReady' => $canManage && $release->status === 'planned',
                'canStart' => $canManage && $release->status === 'ready',
                'canRecordOutcome' => $canManage && $release->status === 'deploying',
                'canCancel' => $canManage && in_array($release->status, self::CANCELABLE_STATUSES, true),
                'canManage' => $canManage,
                'canLinkPir' => $canManage && in_array($release->outcome, ['rolled_back', 'failed'], true),
                'canLinkImprovement' => $canManage,
            ],
            'access' => [
                'read' => true,
                'manage' => $canManage,
                'update' => $canEdit,
                'mark_ready' => $canManage && $release->status === 'planned',
                'start' => $canManage && $release->status === 'ready',
                'record_outcome' => $canManage && $release->status === 'deploying',
                'cancel' => $canManage && in_array($release->status, self::CANCELABLE_STATUSES, true),
                'link_pir' => $canManage && in_array($release->outcome, ['rolled_back', 'failed'], true),
                'link_improvement' => $canManage,
            ],
        ];
    }

    /** @param array<string, mixed> $refs @return array<string, mixed> */
    private function changeSummary(ChangeDTO $change, array $refs): array
    {
        $assets = [];
        foreach ($change->assetIds as $assetId) {
            $asset = $refs['assetsById'][$assetId] ?? null;
            if ($asset !== null) {
                $assets[] = ['id' => $asset->id, 'ciNumber' => $asset->ciNumber, 'name' => $asset->name];
            }
        }
        return [
            'id' => $change->id,
            'reference' => $change->reference,
            'title' => $change->title,
            'type' => $change->type,
            'status' => $change->status,
            'plannedStart' => $change->plannedStart,
            'plannedEnd' => $change->plannedEnd,
            'assetIds' => array_values($change->assetIds),
            'assets' => $assets,
            'outcome' => $change->outcome,
        ];
    }

    // ---------------------------------------------------------------------
    // Validation and helpers
    // ---------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function validate(AuthContextDTO $ctx, array $input, ?ReleaseDTO $existing, array &$errors): array
    {
        $name = Input::str($input, 'name', '') ?? '';
        if (mb_strlen($name) < 3 || mb_strlen($name) > 160) {
            $errors['name'] = 'Release name must be between 3 and 160 characters.';
        }
        $description = Input::str($input, 'description', $existing?->description ?? '') ?? '';
        if (mb_strlen($description) > 5000) {
            $errors['description'] = 'Description must be 5000 characters or fewer.';
        }
        $version = Input::str($input, 'version', $existing?->version ?? '1.0') ?? '';
        if ($version === '') {
            $version = '1.0';
        }
        if (mb_strlen($version) > 60) {
            $errors['version'] = 'Version must be 60 characters or fewer.';
        }
        $ownerId = Input::str($input, 'ownerId', $existing?->ownerId ?? '') ?? '';
        if ($ownerId === '') {
            $ownerId = $ctx->user->id;
        }
        $owner = $this->users->findById($ownerId);
        if ($owner === null || $owner->tenantId !== $ctx->tenant->id) {
            $errors['ownerId'] = 'Select an owner from this tenant.';
        }
        $supportGroupId = Input::str($input, 'supportGroupId', $existing?->supportGroupId ?? '') ?? '';
        if ($supportGroupId !== '') {
            $group = $this->groups->find($ctx->tenant->id, $supportGroupId);
            if ($group === null) {
                $errors['supportGroupId'] = 'Select a support group from this tenant.';
            }
        }
        $plannedStart = $this->normalizeDateTime($input['plannedStart'] ?? null);
        if ($plannedStart === null) {
            $errors['plannedStart'] = 'Enter a valid planned start date and time (UTC).';
        }
        $plannedEnd = $this->normalizeDateTime($input['plannedEnd'] ?? null);
        if ($plannedEnd === null) {
            $errors['plannedEnd'] = 'Enter a valid planned end date and time (UTC).';
        }
        if ($plannedStart !== null && $plannedEnd !== null && !isset($errors['plannedStart']) && !isset($errors['plannedEnd']) && $plannedEnd <= $plannedStart) {
            $errors['plannedEnd'] = 'Planned end must be after planned start.';
        }
        $maintenanceWindowId = Input::str($input, 'maintenanceWindowId', $existing?->maintenanceWindowId ?? '') ?? '';
        if ($maintenanceWindowId !== '') {
            $window = null;
            foreach ($this->calendarWindows->allForTenant($ctx->tenant->id) as $candidate) {
                if ($candidate->id === $maintenanceWindowId) {
                    $window = $candidate;
                    break;
                }
            }
            if ($window === null) {
                $errors['maintenanceWindowId'] = 'Select a maintenance window in this tenant.';
            } elseif ($window->type !== ChangeCalendarWindowService::TYPE_MAINTENANCE) {
                $errors['maintenanceWindowId'] = 'Select a maintenance window (freeze windows cannot be linked as the deployment window).';
            }
        }
        $changeIds = Input::stringList($input['changeIds'] ?? []);
        $existingChangeIds = $existing?->changeIds ?? [];
        foreach ($changeIds as $changeId) {
            $change = $this->changesRepo->find($ctx->tenant->id, $changeId);
            if ($change === null) {
                $errors['changeIds'] = 'One or more linked changes do not exist in this tenant.';
                break;
            }
            if (in_array($change->status, ['cancelled'], true) && !in_array($changeId, $existingChangeIds, true)) {
                $errors['changeIds'] = 'Cancelled changes cannot be added to a release.';
                break;
            }
        }
        $goNoGoInput = $input['goNoGo'] ?? ($existing?->goNoGo ?? []);
        $goNoGo = $this->normalizeGoNoGo($goNoGoInput, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return [
            'name' => trim($name),
            'description' => trim($description),
            'version' => trim($version),
            'ownerId' => $ownerId,
            'supportGroupId' => $supportGroupId !== '' ? $supportGroupId : null,
            'plannedStart' => $plannedStart,
            'plannedEnd' => $plannedEnd,
            'maintenanceWindowId' => $maintenanceWindowId !== '' ? $maintenanceWindowId : null,
            'changeIds' => $changeIds,
            'goNoGo' => $goNoGo,
        ];
    }

    /** @return array<int, array{id:string,label:string,done:bool,notes:string}> */
    private function normalizeGoNoGo(mixed $raw, array &$errors): array
    {
        if (!is_array($raw)) {
            $errors['goNoGo'] = 'Go/no-go checks must be a list of checklist items.';
            return [];
        }
        if (count($raw) > 40) {
            $errors['goNoGo'] = 'A release can have at most 40 go/no-go checks.';
            return [];
        }
        $out = [];
        foreach (array_values($raw) as $index => $item) {
            if (is_string($item)) {
                $label = trim($item);
                $done = false;
                $notes = '';
                $id = '';
            } elseif (is_array($item)) {
                $label = trim((string) ($item['label'] ?? $item['title'] ?? $item['name'] ?? ''));
                $done = Input::bool($item['done'] ?? false, false);
                $notes = trim((string) ($item['notes'] ?? ''));
                $id = trim((string) ($item['id'] ?? ''));
            } else {
                continue;
            }
            if ($label === '') {
                $errors['goNoGo'] = 'Every go/no-go check needs a label.';
                return [];
            }
            if (mb_strlen($label) < 2 || mb_strlen($label) > 200) {
                $errors['goNoGo'] = 'Go/no-go labels must be between 2 and 200 characters.';
                return [];
            }
            if (mb_strlen($notes) > 1000) {
                $errors['goNoGo'] = 'Go/no-go notes must be 1000 characters or fewer.';
                return [];
            }
            $out[] = [
                'id' => $id !== '' ? $id : Ids::new('gng'),
                'label' => $label,
                'done' => $done,
                'notes' => $notes,
            ];
        }
        return $out;
    }

    /** @param array<string, mixed> $refs */
    private function assertDeployable(ReleaseDTO $release, array $refs): void
    {
        $linked = $this->linkedChanges($release, $refs['changesById']);
        if ($release->changeIds === [] || $linked === []) {
            throw HttpException::conflict('Link at least one approved change before starting deployment.', 'release_no_changes');
        }
        $unapproved = $this->unapprovedChanges($release, $refs['changesById']);
        if ($unapproved !== []) {
            throw HttpException::conflict(
                'Every linked change must be approved before the release can start deployment.',
                'release_changes_not_approved',
                ['changes' => $unapproved]
            );
        }
        $incomplete = array_values(array_filter($release->goNoGo, static fn (array $item): bool => !$item['done']));
        if ($incomplete !== []) {
            throw HttpException::conflict(
                sprintf('Complete all go/no-go checks before starting deployment (%d remaining).', count($incomplete)),
                'release_go_no_go_incomplete',
                ['remaining' => array_map(static fn (array $item): array => ['id' => $item['id'], 'label' => $item['label']], $incomplete)]
            );
        }
        $assetIds = $this->releaseAssetIds($release, $refs['changesById']);
        $freezes = $this->freezeConflicts($release, $assetIds, $refs['assetsById']);
        foreach ($linked as $change) {
            foreach ($this->calendarWindows->freezeConflicts($change, $refs['assetsById']) as $freeze) {
                $freezes[$freeze['id']] = $freeze;
            }
        }
        $freezes = array_values($freezes);
        if ($freezes !== []) {
            throw HttpException::conflict(
                sprintf(
                    'The release window conflicts with a change freeze: %s (%s to %s UTC). Move the release outside the freeze before deploying.',
                    $freezes[0]['name'],
                    $freezes[0]['start'],
                    $freezes[0]['end']
                ),
                'release_freeze',
                ['freezes' => $freezes]
            );
        }
        $collisions = [];
        foreach ($linked as $change) {
            foreach ($this->changeService->collisions($change, $refs['assetsById']) as $collision) {
                $collisions[] = $collision + ['linkedChangeId' => $change->id, 'linkedChangeReference' => $change->reference];
            }
        }
        if ($collisions !== []) {
            throw HttpException::conflict(
                sprintf(
                    'The release cannot deploy because linked changes collide with %d other scheduled change%s on shared configuration items.',
                    count($collisions),
                    count($collisions) === 1 ? '' : 's'
                ),
                'release_collision',
                ['collisions' => $collisions]
            );
        }
    }

    /** @param array<string, ChangeDTO> $changesById @return array<int, array{id:string,reference:string,title:string,status:string}> */
    private function unapprovedChanges(ReleaseDTO $release, array $changesById): array
    {
        $out = [];
        foreach ($release->changeIds as $changeId) {
            $change = $changesById[$changeId] ?? null;
            if ($change === null) {
                $out[] = ['id' => $changeId, 'reference' => $changeId, 'title' => 'Missing change', 'status' => 'missing'];
                continue;
            }
            if ($change->status !== 'approved') {
                $out[] = [
                    'id' => $change->id,
                    'reference' => $change->reference,
                    'title' => $change->title,
                    'status' => $change->status,
                ];
            }
        }
        return $out;
    }

    /** @param array<string, ChangeDTO> $changesById @return ChangeDTO[] */
    private function linkedChanges(ReleaseDTO $release, array $changesById): array
    {
        $out = [];
        foreach ($release->changeIds as $changeId) {
            if (isset($changesById[$changeId])) {
                $out[] = $changesById[$changeId];
            }
        }
        return $out;
    }

    /** @param array<string, ChangeDTO> $changesById @return string[] */
    private function releaseAssetIds(ReleaseDTO $release, array $changesById): array
    {
        $out = [];
        foreach ($this->linkedChanges($release, $changesById) as $change) {
            foreach ($change->assetIds as $assetId) {
                if (!in_array($assetId, $out, true)) {
                    $out[] = $assetId;
                }
            }
        }
        return $out;
    }

    /** @return string[] */
    private function assetIdsForChangeIds(string $tenantId, array $changeIds): array
    {
        $out = [];
        foreach ($changeIds as $changeId) {
            $change = $this->changesRepo->find($tenantId, $changeId);
            if ($change === null) {
                continue;
            }
            foreach ($change->assetIds as $assetId) {
                if (!in_array($assetId, $out, true)) {
                    $out[] = $assetId;
                }
            }
        }
        return $out;
    }

    /** @param array<string, AssetDTO> $assetsById */
    private function maintenanceWindow(ReleaseDTO $release, array $assetsById): ?array
    {
        if ($release->maintenanceWindowId === null) {
            return null;
        }
        foreach ($this->calendarWindows->allForTenant($release->tenantId) as $window) {
            if ($window->id === $release->maintenanceWindowId) {
                return $this->calendarWindows->toApi($window, $assetsById);
            }
        }
        return null;
    }

    private function findOrFail(AuthContextDTO $ctx, string $id): ReleaseDTO
    {
        $release = $this->releases->find($ctx->tenant->id, $id);
        if ($release === null) {
            throw HttpException::notFound('Release not found.', 'release_not_found');
        }
        return $release;
    }

    private function requireView(AuthContextDTO $ctx): void
    {
        if (!$this->allowsAny($ctx, ['app:tiny_tickets:changes.viewAll', 'app:tiny_tickets:changes.manage'])) {
            throw HttpException::forbidden('You do not have permission to view releases.');
        }
    }

    /** @param string[] $assetIds */
    private function requireManage(AuthContextDTO $ctx, ?ReleaseDTO $release = null, ?array $assetIds = null, ?string $supportGroupId = null): void
    {
        if (!$this->allows($ctx, 'app:tiny_tickets:changes.manage')) {
            throw HttpException::forbidden('You do not have permission to manage releases.');
        }
        if ($release !== null && $release->archived) {
            throw HttpException::conflict('Archived releases are read-only.', 'record_archived');
        }
        $refs = null;
        if ($release !== null && $assetIds === null) {
            $refs = $this->refs($ctx->tenant->id);
            $assetIds = $this->releaseAssetIds($release, $refs['changesById']);
            $supportGroupId = $supportGroupId ?? $release->supportGroupId;
        }
        if ($release !== null) {
            $refs ??= $this->refs($ctx->tenant->id);
            $allowed = $this->releaseCan($ctx, 'manage', $release, $refs);
        } else {
            $allowed = $this->releaseScopeCan($ctx, 'manage', $ctx->tenant->id, $assetIds ?? [], $supportGroupId);
        }
        if ($allowed) {
            return;
        }
        throw HttpException::forbidden('You do not have permission to manage releases in this scope.');
    }

    /** @param array<string, mixed>|null $refs @param string[]|null $assetIds */
    private function canManageRelease(AuthContextDTO $ctx, ?ReleaseDTO $release, ?string $supportGroupId, ?array $refs, ?array $assetIds = null): bool
    {
        if ($release === null) {
            return false;
        }
        $refs ??= $this->refs($ctx->tenant->id);
        return $this->releaseCan($ctx, 'manage', $release, $refs);
    }

    /** @param string[] $assetIds @param array<string, mixed> $refs */
    private function canViewRelease(AuthContextDTO $ctx, ReleaseDTO $release, array $assetIds, array $refs): bool
    {
        return $this->releaseCan($ctx, 'read', $release, $refs);
    }

    /** @return array<string, AssetDTO> */
    private function assetMap(string $tenantId): array
    {
        $map = [];
        foreach ($this->assets->forTenant($tenantId) as $asset) {
            $map[$asset->id] = $asset;
        }
        return $map;
    }

    /**
     * @return array{usersById:array<string,UserDTO>,assetsById:array<string,AssetDTO>,groupsById:array<string,GroupDTO>,changesById:array<string,ChangeDTO>}
     */
    private function refs(string $tenantId): array
    {
        $usersById = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $usersById[$user->id] = $user;
        }
        $assetsById = $this->assetMap($tenantId);
        $groupsById = [];
        foreach ($this->groups->forTenant($tenantId) as $group) {
            $groupsById[$group->id] = $group;
        }
        $changesById = [];
        foreach ($this->changesRepo->forTenant($tenantId) as $change) {
            $changesById[$change->id] = $change;
        }
        return [
            'usersById' => $usersById,
            'assetsById' => $assetsById,
            'groupsById' => $groupsById,
            'changesById' => $changesById,
        ];
    }

    private function addEvent(ReleaseDTO $release, string $type, AuthContextDTO $ctx, string $message, array $meta = [], ?string $at = null): void
    {
        $release->events[] = new TimelineEventDTO(
            Ids::new('evt'),
            $type,
            $at ?? Dates::now(),
            $ctx->user->id,
            $ctx->user->name,
            TimelineEventDTO::VISIBILITY_INTERNAL,
            $message,
            $meta
        );
    }

    private function verificationLabel(?string $result): ?string
    {
        return match ($result) {
            'verified' => 'Verified',
            'failed' => 'Verification failed',
            'not_verified' => 'Not verified',
            default => null,
        };
    }

    private function normalizeDateTime(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value) === 1) {
            $value .= ':00Z';
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:?\d{2})$/', $value) !== 1) {
            return null;
        }
        try {
            $date = new DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
