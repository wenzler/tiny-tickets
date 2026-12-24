<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use DateTimeImmutable;
use DateTimeZone;
use TinyTickets\Contracts\AssetRepositoryInterface;
use TinyTickets\Contracts\ChangeRepositoryInterface;
use TinyTickets\Contracts\ReleaseRepositoryInterface;
use TinyTickets\Contracts\SequenceRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AssetDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ChangeDTO;
use TinyTickets\Dto\ReleaseDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\TableQuery;
use TinyTickets\Transformers\ChangeInputTransformer;
use TinyTickets\Transformers\ChangeTransformer;

/**
 * ITIL-style change management.
 *
 * Workflow:
 *   draft -> submitted -> approved -> in_progress -> completed | failed
 *                      \-> rejected (editable -> draft, resubmittable)
 *   draft | submitted | approved -> cancelled
 *
 * Approval is a four-eyes procedure: only a user with `app:tiny_tickets:changes.approve`
 * (app:tiny_tickets:change_manager or core:master_administrator) can approve or reject, and the creator of
 * a change can never approve or reject their own change.
 *
 * Collision handling: an approved or in-progress change blocks approval and
 * start of another change that shares an affected CI when the planned windows
 * overlap; an in-progress change blocks any other change on the same CI
 * regardless of its planned window. Drafts, submitted and approved changes
 * surface collisions so coordinators can adjust the plan before approval.
 *
 * Visibility:
 *   - app:tiny_tickets:changes.viewAll (app:tiny_tickets:change_coordinator, app:tiny_tickets:change_manager, core:master_administrator): full
 *     overview and full detail, including plans, approvals, audit events and
 *     collisions.
 *   - everyone else: basic information only for approved/in-progress/completed/
 *     failed changes that affect CIs they own, limited to their own CIs.
 */
final class ChangeService
{
    private const EDITABLE_STATUSES = ['draft', 'submitted', 'rejected'];
    private const OWNER_VISIBLE_STATUSES = ['approved', 'in_progress', 'completed', 'failed'];
    private const COLLIDING_STATUSES = ['approved', 'in_progress'];
    private const CANCELABLE_STATUSES = ['draft', 'submitted', 'approved'];
    private const ACTIVE_FOR_COLLISION_STATUSES = ['draft', 'submitted', 'approved', 'in_progress'];

    public function __construct(
        private readonly ChangeRepositoryInterface $changes,
        private readonly SequenceRepositoryInterface $sequences,
        private readonly AssetRepositoryInterface $assets,
        private readonly UserRepositoryInterface $users,
        private readonly ItsmConfig $config,
        private readonly ChangeInputTransformer $input,
        private readonly ChangeTransformer $transformer,
        private readonly ?CategoryService $categories = null,
        private readonly ?ChangeTemplateService $templates = null,
        private readonly ?ChangeCalendarWindowService $calendarWindows = null,
        private readonly ?CustomerService $customers = null,
        private readonly ?ReleaseRepositoryInterface $releases = null,
        private readonly ?SlaService $sla = null,
        private readonly ?ApprovalPolicyService $approvalPolicy = null,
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

    /** @return array<string, AssetDTO> */
    private function assetMap(string $tenantId): array
    {
        $map = [];
        foreach ($this->assets->forTenant($tenantId) as $asset) {
            $map[$asset->id] = $asset;
        }
        return $map;
    }

    /** @param array<string, AssetDTO>|null $assetsById */
    private function changeCan(AuthContextDTO $ctx, string $operation, ChangeDTO $change, ?array $assetsById = null): bool
    {
        if ($this->authorization === null) {
            return false;
        }
        $assetsById ??= $this->assetMap($ctx->tenant->id);
        return $this->authorization->can($ctx, 'change', $operation, ChangePolicies::changeObject($change, $assetsById));
    }

    /** @param string[] $assetIds @param array<string, AssetDTO>|null $assetsById */
    private function changeScopeCan(AuthContextDTO $ctx, string $operation, array $assetIds, ?array $assetsById = null): bool
    {
        if ($this->authorization === null) {
            return false;
        }
        $assetsById ??= $this->assetMap($ctx->tenant->id);
        return $this->authorization->can($ctx, 'change', $operation, ChangePolicies::changeScopeObject($assetIds, $assetsById));
    }

    /** @param array<string, mixed> $data @param array<string, AssetDTO> $assetsById @return array<string, mixed> */
    private function withChangeAccess(array $data, AuthContextDTO $ctx, ChangeDTO $change, array $assetsById): array
    {
        $manage = !$change->archived && $this->changeCan($ctx, 'manage', $change, $assetsById);
        $canDecide = $this->changeCan($ctx, 'approve', $change, $assetsById) || $this->changeCan($ctx, 'reject', $change, $assetsById);
        $verdict = $this->selfApprovalVerdict($ctx, $change);
        $approve = !$change->archived && $canDecide && $change->status === 'submitted' && !($verdict['self'] && $verdict['blocked']);
        $reject = !$change->archived && $canDecide && $change->status === 'submitted';
        $edit = $manage && in_array($change->status, self::EDITABLE_STATUSES, true);
        $submit = $manage && in_array($change->status, ['draft', 'rejected'], true);
        $start = $manage && $change->status === 'approved';
        $complete = $manage && $change->status === 'in_progress';
        $cancel = $manage && in_array($change->status, self::CANCELABLE_STATUSES, true);
        $data['permissions'] = [
            'canEdit' => $edit,
            'canSubmit' => $submit,
            'canApprove' => $approve,
            'canReject' => $reject,
            'canStart' => $start,
            'canComplete' => $complete,
            'canCancel' => $cancel,
        ];
        $data['access'] = [
            'read' => true,
            'read_basic' => false,
            'manage' => $manage,
            'update' => $edit,
            'submit' => $submit,
            'approve' => $approve,
            'reject' => $reject,
            'start' => $start,
            'complete' => $complete,
            'cancel' => $cancel,
        ];
        return $data;
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    private function withBasicChangeAccess(array $data, AuthContextDTO $ctx, ChangeDTO $change, array $assetsById): array
    {
        $data['access'] = [
            'read' => true,
            'read_basic' => $this->changeCan($ctx, 'read_basic', $change, $assetsById),
            'manage' => false,
            'update' => false,
            'submit' => false,
            'approve' => false,
            'reject' => false,
            'start' => false,
            'complete' => false,
            'cancel' => false,
        ];
        return $data;
    }

    /**
     * Grouped change overview (current / upcoming / past).
     *
     * @return array<string, mixed>
     */
    public function overview(AuthContextDTO $ctx, array $params = []): array
    {
        $tenantId = $ctx->tenant->id;
        $openedByMe = ($params['openedBy'] ?? '') === 'me';
        $refs = $this->refs($tenantId);
        $all = $this->changes->forTenant($tenantId);
        $buckets = ['current' => [], 'upcoming' => [], 'past' => []];
        $scope = 'basic';
        $ownedCiCount = 0;
        $activeCollisionCount = 0;

        if ($this->allows($ctx, 'app:tiny_tickets:changes.viewAll')) {
            $scope = 'full';
            foreach ($all as $change) {
                if ($openedByMe && $change->createdById !== $ctx->user->id) {
                    continue;
                }
                if (!$this->canViewChangeFull($ctx, $change, $refs['assetsById'])) {
                    continue;
                }
                $collisions = in_array($change->status, self::ACTIVE_FOR_COLLISION_STATUSES, true)
                    ? $this->collisions($change, $refs['assetsById'])
                    : [];
                $freezes = in_array($change->status, self::ACTIVE_FOR_COLLISION_STATUSES, true)
                    ? $this->freezeConflicts($change, $refs['assetsById'])
                    : [];
                if ($collisions !== []) {
                    $activeCollisionCount++;
                }
                $buckets[$this->config->changeStatusGroup($change->status)][] = [
                    'sort' => $change->plannedStart,
                    'item' => $this->transformer->toSummary($change, $refs, $collisions, $freezes),
                ];
            }
        } else {
            $ownedIds = [];
            foreach ($refs['assetsById'] as $asset) {
                if ($asset->ownerId === $ctx->user->id) {
                    $ownedIds[] = $asset->id;
                }
            }
            $ownedCiCount = count($ownedIds);
            foreach ($all as $change) {
                if ($openedByMe && $change->createdById !== $ctx->user->id) {
                    continue;
                }
                if (!$this->changeCan($ctx, 'read_basic', $change, $refs['assetsById'])) {
                    continue;
                }
                $buckets[$this->config->changeStatusGroup($change->status)][] = [
                    'sort' => $change->plannedStart,
                    'item' => $this->withBasicChangeAccess($this->transformer->toBasic($change, $ctx, $refs['assetsById']), $ctx, $change, $refs['assetsById']),
                ];
            }
        }

        $result = [];
        foreach (['current', 'upcoming', 'past'] as $bucket) {
            $rows = $buckets[$bucket];
            usort($rows, static function (array $a, array $b) use ($bucket): int {
                return $bucket === 'past'
                    ? [$b['sort'], $a['item']['id']] <=> [$a['sort'], $b['item']['id']]
                    : [$a['sort'], $a['item']['id']] <=> [$b['sort'], $b['item']['id']];
            });
            $result[$bucket] = array_map(static fn (array $row): array => $row['item'], $rows);
        }

        $counts = [
            'current' => count($result['current']),
            'upcoming' => count($result['upcoming']),
            'past' => count($result['past']),
        ];
        if (TableQuery::isTableRequest($params)) {
            $bucket = (string) ($params['bucket'] ?? $params['tab'] ?? '');
            if (in_array($bucket, ['current', 'upcoming', 'past'], true)) {
                $tableRows = $result[$bucket];
            } else {
                $bucket = 'all';
                $tableRows = array_merge($result['current'], $result['upcoming'], $result['past']);
            }
            $page = TableQuery::apply(
                $tableRows,
                $params,
                ['reference', 'title', 'description', 'type', 'status', 'risk', 'impact', 'createdByName', 'assets'],
                ['reference', 'title', 'status', 'plannedStart', 'updatedAt', 'createdAt', 'risk'],
                'updatedAt',
                'desc'
            );
            return [
                'scope' => $scope,
                'ownedCiCount' => $ownedCiCount,
                'counts' => $counts,
                'collisionCount' => $activeCollisionCount,
                'bucket' => $bucket,
                'total' => $page['total'],
                'rows' => $page['rows'],
            ];
        }
        return [
            'scope' => $scope,
            'ownedCiCount' => $ownedCiCount,
            'current' => $result['current'],
            'upcoming' => $result['upcoming'],
            'past' => $result['past'],
            'counts' => $counts,
            'collisionCount' => $activeCollisionCount,
        ];
    }

    /**
     * Full detail for change roles; basic detail for CI owners; 404 otherwise.
     *
     * @return array<string, mixed>
     */
    public function show(AuthContextDTO $ctx, string $id): array
    {
        $change = $this->findOrFail($ctx, $id);
        $refs = $this->refs($ctx->tenant->id);

        if ($this->allows($ctx, 'app:tiny_tickets:changes.viewAll') && $this->canViewChangeFull($ctx, $change, $refs['assetsById'])) {
            $collisions = in_array($change->status, self::ACTIVE_FOR_COLLISION_STATUSES, true)
                ? $this->collisions($change, $refs['assetsById'])
                : [];
            $freezes = in_array($change->status, self::ACTIVE_FOR_COLLISION_STATUSES, true)
                ? $this->freezeConflicts($change, $refs['assetsById'])
                : [];
            $data = $this->transformer->toApi($change, $ctx, $refs, $collisions, $freezes);
            $data['selfApproved'] = $change->decidedById !== null && $change->decidedById === $change->createdById;
            return $this->withChangeAccess($data, $ctx, $change, $refs['assetsById']);
        }

        if ($this->changeCan($ctx, 'read_basic', $change, $refs['assetsById'])) {
            return $this->withBasicChangeAccess($this->transformer->toBasic($change, $ctx, $refs['assetsById']), $ctx, $change, $refs['assetsById']);
        }

        throw HttpException::notFound('Change not found.', 'change_not_found');
    }

    /**
     * Calendar feed of changes overlapping a date range (UTC), used by the
     * change-creation day/week view to spot collision-free windows.
     *
     * @return array{from:string, to:string, changes:array<int, array<string, mixed>>}
     */
    public function calendar(AuthContextDTO $ctx, string $from, string $to): array
    {
        if (!$this->allows($ctx, 'app:tiny_tickets:changes.viewAll')) {
            throw HttpException::forbidden('You do not have permission to view the change calendar.');
        }
        $fromDate = $this->calendarDate($from);
        $toDate = $this->calendarDate($to);
        if ($fromDate === null || $toDate === null || $toDate <= $fromDate) {
            throw HttpException::validation(['from' => 'Provide a valid UTC date range (YYYY-MM-DD) with to after from.']);
        }
        $fromIso = $fromDate . 'T00:00:00.000Z';
        $toIso = $toDate . 'T23:59:59.999Z';
        $refs = $this->refs($ctx->tenant->id);
        $allChanges = $this->changes->forTenant($ctx->tenant->id);
        $changesById = [];
        $rows = [];
        foreach ($allChanges as $change) {
            $changesById[$change->id] = $change;
            if (!$this->canViewChangeFull($ctx, $change, $refs['assetsById'])) {
                continue;
            }
            if ($change->plannedStart >= $toIso || $change->plannedEnd <= $fromIso) {
                continue;
            }
            $collisions = in_array($change->status, self::ACTIVE_FOR_COLLISION_STATUSES, true)
                ? $this->collisions($change, $refs['assetsById'])
                : [];
            $freezes = in_array($change->status, self::ACTIVE_FOR_COLLISION_STATUSES, true)
                ? $this->freezeConflicts($change, $refs['assetsById'])
                : [];
            $rows[] = $this->transformer->toSummary($change, $refs, $collisions, $freezes);
        }
        usort($rows, static fn (array $a, array $b): int => [$a['plannedStart'], $a['id']] <=> [$b['plannedStart'], $b['id']]);
        $windows = $this->calendarWindows !== null
            ? $this->calendarWindows->rowsForRange($ctx->tenant->id, $fromIso, $toIso)
            : [];
        $releases = [];
        if ($this->releases !== null) {
            foreach ($this->releases->forTenant($ctx->tenant->id) as $release) {
                if ($release->plannedStart >= $toIso || $release->plannedEnd <= $fromIso) {
                    continue;
                }
                $linked = [];
                $assetIds = [];
                foreach ($release->changeIds as $changeId) {
                    $change = $changesById[$changeId] ?? null;
                    if ($change === null) {
                        continue;
                    }
                    $linked[] = $change;
                    foreach ($change->assetIds as $assetId) {
                        if (!in_array($assetId, $assetIds, true)) {
                            $assetIds[] = $assetId;
                        }
                    }
                }
                if (!$this->canViewReleaseFull($ctx, $release, $assetIds, $refs['assetsById'])) {
                    continue;
                }
                $collisionCount = 0;
                foreach ($linked as $change) {
                    if (in_array($change->status, self::ACTIVE_FOR_COLLISION_STATUSES, true)) {
                        $collisionCount += count($this->collisions($change, $refs['assetsById']));
                    }
                }
                $freezes = $this->freezeConflictsForRelease($release, $assetIds, $refs['assetsById']);
                $releases[] = [
                    'id' => $release->id,
                    'tenantId' => $release->tenantId,
                    'reference' => $release->reference,
                    'name' => $release->name,
                    'version' => $release->version,
                    'description' => $release->description,
                    'status' => $release->status,
                    'plannedStart' => $release->plannedStart,
                    'plannedEnd' => $release->plannedEnd,
                    'changeIds' => array_values($release->changeIds),
                    'changeCount' => count($release->changeIds),
                    'linkedChangeCount' => count($linked),
                    'hasCollisions' => $collisionCount > 0,
                    'collisionCount' => $collisionCount,
                    'hasFreezeConflict' => $freezes !== [],
                    'freezeCount' => count($freezes),
                    'outcome' => $release->outcome,
                ];
            }
            usort($releases, static fn (array $a, array $b): int => [$a['plannedStart'], $a['id']] <=> [$b['plannedStart'], $b['id']]);
        }
        return ['from' => $fromDate, 'to' => $toDate, 'changes' => $rows, 'windows' => $windows, 'releases' => $releases];
    }

    /**
     * Active freeze windows overlapping a release window for its affected CIs.
     *
     * @param string[] $assetIds
     * @param array<string,AssetDTO> $assetsById
     * @return array<int, array<string, mixed>>
     */
    private function freezeConflictsForRelease(ReleaseDTO $release, array $assetIds, array $assetsById): array
    {
        if ($this->calendarWindows === null) {
            return [];
        }
        return $this->calendarWindows->freezeConflictsForWindow(
            $release->tenantId,
            $release->plannedStart,
            $release->plannedEnd,
            $assetIds,
            $assetsById
        );
    }

    /**
     * Release visibility follows change visibility and scoped CI/queue rules.
     * A release is visible when its linked changes' CIs (or its own support
     * group) are inside the actor's change scope.
     *
     * @param string[] $assetIds
     * @param array<string,AssetDTO> $assetsById
     */
    private function canViewReleaseFull(AuthContextDTO $ctx, ReleaseDTO $release, array $assetIds, array $assetsById): bool
    {
        if ($this->authorization === null) {
            return false;
        }
        $groups = [];
        foreach ($assetIds as $assetId) {
            $groups[$assetId] = $assetsById[$assetId]?->supportGroupId;
        }
        return $this->authorization->can($ctx, 'release', 'read', [
            'id' => $release->id,
            'tenantId' => $release->tenantId,
            'assetIds' => array_values($assetIds),
            'assetSupportGroups' => $groups,
            'supportGroupId' => $release->supportGroupId,
        ]);
    }

    private function calendarDate(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    public function create(AuthContextDTO $ctx, array $input): ChangeDTO
    {
        $now = Dates::now();
        $template = null;
        $templateId = Input::str($input, 'templateId', '') ?? '';
        if ($templateId !== '' && $this->templates !== null) {
            $template = $this->templates->requireActive($ctx->tenant->id, $templateId);
            $input = $this->templates->prefill($template, $input);
            if ((trim((string) ($input['plannedStart'] ?? '')) === '' || trim((string) ($input['plannedEnd'] ?? '')) === '')) {
                $window = $this->templates->nextWindow($template, $now);
                if ($window !== null) {
                    $input['plannedStart'] = $input['plannedStart'] ?? $window['start'];
                    $input['plannedEnd'] = $input['plannedEnd'] ?? $window['end'];
                }
            }
        } elseif ($templateId !== '') {
            throw HttpException::validation(['templateId' => 'Select an active change template.']);
        }
        $errors = [];
        $clean = $this->cleanAndValidate($this->input->createRaw($input), $ctx->tenant->id, null, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $this->requireManage($ctx, null, $clean['assetIds']);

        $preApproved = $template !== null && $template->preApproved && $clean['type'] === 'standard';
        $sla = $this->sla?->initialChange($ctx->tenant->id, $clean['type'], $now, $clean['contractId'], $clean['assetIds']);
        $change = new ChangeDTO(
            id: Ids::new('chg'),
            tenantId: $ctx->tenant->id,
            reference: $this->sequences->nextChangeNumber($ctx->tenant->id),
            title: $clean['title'],
            description: $clean['description'],
            reason: $clean['reason'],
            type: $clean['type'],
            risk: $clean['risk'],
            impact: $clean['impact'],
            category: $clean['category'],
            plannedStart: $clean['plannedStart'],
            plannedEnd: $clean['plannedEnd'],
            assetIds: $clean['assetIds'],
            implementationPlan: $clean['implementationPlan'],
            rollbackPlan: $clean['rollbackPlan'],
            testPlan: $clean['testPlan'],
            status: 'draft',
            createdById: $ctx->user->id,
            submittedAt: null,
            submittedById: null,
            decidedAt: null,
            decidedById: null,
            decisionNote: null,
            startedAt: null,
            startedById: null,
            actualEndAt: null,
            outcome: null,
            implementationNotes: null,
            cancelledAt: null,
            cancelledById: null,
            cancelReason: null,
            events: [],
            createdAt: $now,
            updatedAt: $now,
            templateId: $template?->id,
            templateName: $template?->name,
            templateVersion: $template?->version,
            preApproved: $preApproved,
            customerOrganisationId: $clean['customerOrganisationId'],
            contractId: $clean['contractId'],
            sla: $sla,
        );
        $this->addEvent(
            $change,
            'change_created',
            $ctx,
            $template !== null
                ? sprintf('Change created from template "%s" v%d.', $template->name, $template->version)
                : 'Change created as draft.',
            $template !== null ? ['templateId' => $template->id, 'templateVersion' => $template->version] : [],
            $now
        );
        if ($preApproved) {
            $freezes = $this->freezeConflicts($change);
            if ($freezes === []) {
                $change->status = 'approved';
                $change->decidedAt = $now;
                $change->decidedById = null;
                $change->decisionNote = sprintf('Pre-approved standard change template: %s v%d.', $template->name, $template->version);
                $this->addEvent(
                    $change,
                    'change_preapproved',
                    $ctx,
                    'Standard change pre-approved by template: ' . $template->name . ' v' . $template->version . '.',
                    ['templateId' => $template->id, 'templateName' => $template->name, 'templateVersion' => $template->version],
                    $now
                );
            } else {
                $this->addEvent(
                    $change,
                    'change_preapproval_blocked',
                    $ctx,
                    'Standard change template is pre-approved, but the planned window falls inside a change freeze: ' . $freezes[0]['name'] . '.',
                    ['freezes' => $freezes, 'freezeName' => (string) ($freezes[0]['name'] ?? '')],
                    $now
                );
            }
        }
        $this->changes->save($change);
        $this->events?->emit($ctx, 'tiny_tickets', 'change.created', [
            'changeId' => $change->id,
            'reference' => $change->reference,
            'status' => $change->status,
            'type' => $change->type,
            'risk' => $change->risk,
            'impact' => $change->impact,
            'assetIds' => $change->assetIds,
        ], 'change.created:' . $change->id);
        if ($preApproved && $change->status === 'approved') {
            $this->events?->emit($ctx, 'tiny_tickets', 'change.approved', [
                'changeId' => $change->id,
                'reference' => $change->reference,
                'status' => $change->status,
                'selfApproved' => false,
                'preApproved' => true,
            ], 'change.approved:' . $change->id);
        }
        return $change;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): ChangeDTO
    {
        $existing = $this->findOrFail($ctx, $id);
        $this->requireManage($ctx, $existing);
        if (!in_array($existing->status, self::EDITABLE_STATUSES, true)) {
            throw HttpException::conflict(
                'Only draft, submitted or rejected changes can be edited. Approved, in-progress and past changes are read-only.',
                'change_not_editable'
            );
        }

        $changes = $this->input->patchRaw($input);
        if ($changes === []) {
            return $existing;
        }

        $errors = [];
        $raw = array_merge($existing->toArray(), $changes);
        $clean = $this->cleanAndValidate($raw, $ctx->tenant->id, $existing, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $this->requireManage($ctx, null, $clean['assetIds']);

        $now = Dates::now();
        $backToDraft = $existing->status === 'rejected';
        $sla = $existing->sla;
        if ($this->sla !== null) {
            if ($sla === null) {
                $sla = $this->sla->initialChange($ctx->tenant->id, $clean['type'], $existing->createdAt, $clean['contractId'], $clean['assetIds']);
            } else {
                $this->sla->recalculateChange($sla, $ctx->tenant->id, $clean['type'], $existing->createdAt, $now, $clean['contractId'], $clean['assetIds']);
            }
        }
        $change = new ChangeDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            reference: $existing->reference,
            title: $clean['title'],
            description: $clean['description'],
            reason: $clean['reason'],
            type: $clean['type'],
            risk: $clean['risk'],
            impact: $clean['impact'],
            category: $clean['category'],
            plannedStart: $clean['plannedStart'],
            plannedEnd: $clean['plannedEnd'],
            assetIds: $clean['assetIds'],
            implementationPlan: $clean['implementationPlan'],
            rollbackPlan: $clean['rollbackPlan'],
            testPlan: $clean['testPlan'],
            status: $backToDraft ? 'draft' : $existing->status,
            createdById: $existing->createdById,
            submittedAt: $backToDraft ? null : $existing->submittedAt,
            submittedById: $backToDraft ? null : $existing->submittedById,
            decidedAt: $backToDraft ? null : $existing->decidedAt,
            decidedById: $backToDraft ? null : $existing->decidedById,
            decisionNote: $backToDraft ? null : $existing->decisionNote,
            startedAt: $existing->startedAt,
            startedById: $existing->startedById,
            actualEndAt: $existing->actualEndAt,
            outcome: $existing->outcome,
            implementationNotes: $existing->implementationNotes,
            cancelledAt: $existing->cancelledAt,
            cancelledById: $existing->cancelledById,
            cancelReason: $existing->cancelReason,
            events: $existing->events,
            createdAt: $existing->createdAt,
            updatedAt: $now,
            templateId: $existing->templateId,
            templateName: $existing->templateName,
            templateVersion: $existing->templateVersion,
            preApproved: $existing->preApproved,
            customerOrganisationId: $clean['customerOrganisationId'],
            contractId: $clean['contractId'],
            sla: $sla,
        );
        if ($backToDraft) {
            $this->transitionClock($change, 'rejected', 'draft', $ctx, $now);
        }
        $this->addEvent(
            $change,
            'change_updated',
            $ctx,
            $backToDraft ? 'Change edited after rejection and returned to draft.' : 'Change details updated.',
            [],
            $now
        );
        $this->changes->save($change);
        return $change;
    }

    public function submit(AuthContextDTO $ctx, string $id): ChangeDTO
    {
        $change = $this->findOrFail($ctx, $id);
        $this->requireManage($ctx, $change);
        if (!in_array($change->status, ['draft', 'rejected'], true)) {
            throw HttpException::conflict('Only draft or rejected changes can be submitted for approval.', 'change_not_submittable');
        }
        $errors = [];
        $this->cleanAndValidate($change->toArray(), $ctx->tenant->id, $change, $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $this->assertNoFreezeConflict($change);

        $now = Dates::now();
        $fromStatus = $change->status;
        $change->status = 'submitted';
        $this->transitionClock($change, $fromStatus, 'submitted', $ctx, $now);
        $change->submittedAt = $now;
        $change->submittedById = $ctx->user->id;
        $change->decidedAt = null;
        $change->decidedById = null;
        $change->decisionNote = null;
        $change->updatedAt = $now;
        $this->addEvent($change, 'change_submitted', $ctx, 'Change submitted for approval.', [], $now);
        $this->changes->save($change);
        $this->events?->emit($ctx, 'tiny_tickets', 'change.submitted', [
            'changeId' => $change->id,
            'reference' => $change->reference,
            'status' => $change->status,
            'type' => $change->type,
            'risk' => $change->risk,
            'impact' => $change->impact,
        ], 'change.submitted:' . $change->id . ':' . $change->updatedAt);
        return $change;
    }

    public function approve(AuthContextDTO $ctx, string $id, array $input = []): ChangeDTO
    {
        $change = $this->findOrFail($ctx, $id);
        $this->requireApprove($ctx, $change);
        if ($change->status !== 'submitted') {
            throw HttpException::conflict('Only changes awaiting approval can be approved.', 'change_not_pending_approval');
        }
        $verdict = $this->selfApprovalVerdict($ctx, $change);
        if ($verdict['self'] && $verdict['blocked']) {
            throw HttpException::forbidden(
                $verdict['strict']
                    ? 'This workspace enforces strict four-eyes approvals; another change manager must review this change.'
                    : 'You cannot approve or reject your own change. Another change manager must review it.',
                'cannot_approve_own_change'
            );
        }
        $selfApproved = $verdict['self'] && $verdict['soleApprover'];

        $note = Input::str($input, 'note', '') ?? '';
        if (mb_strlen($note) > 500) {
            throw HttpException::validation(['note' => 'Approval note must be 500 characters or fewer.']);
        }

        $collisions = $this->collisions($change);
        if ($collisions !== []) {
            throw HttpException::conflict(
                sprintf(
                    'This change collides with %d other scheduled change%s affecting the same configuration item(s). Resolve the schedule or CI overlap before approval.',
                    count($collisions),
                    count($collisions) === 1 ? '' : 's'
                ),
                'change_collision',
                ['collisions' => $collisions]
            );
        }
        $this->assertNoFreezeConflict($change);

        $now = Dates::now();
        $fromStatus = $change->status;
        $change->status = 'approved';
        $this->transitionClock($change, $fromStatus, 'approved', $ctx, $now);
        $change->decidedAt = $now;
        $change->decidedById = $ctx->user->id;
        $change->decisionNote = $note !== '' ? $note : null;
        $change->updatedAt = $now;
        $this->addEvent(
            $change,
            'change_approved',
            $ctx,
            'Change approved.' . ($note !== '' ? ' Note: ' . $note : ''),
            ['note' => $note !== '' ? $note : null, 'selfApproved' => $selfApproved, 'soleApprover' => $selfApproved],
            $now
        );
        $this->changes->save($change);
        $this->events?->emit($ctx, 'tiny_tickets', 'change.approved', [
            'changeId' => $change->id,
            'reference' => $change->reference,
            'status' => $change->status,
            'selfApproved' => $selfApproved,
        ], 'change.approved:' . $change->id);
        return $change;
    }

    public function reject(AuthContextDTO $ctx, string $id, array $input): ChangeDTO
    {
        $change = $this->findOrFail($ctx, $id);
        $this->requireApprove($ctx, $change);
        if ($change->status !== 'submitted') {
            throw HttpException::conflict('Only changes awaiting approval can be rejected.', 'change_not_pending_approval');
        }

        $reason = Input::str($input, 'reason', '') ?? '';
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw HttpException::validation(['reason' => 'Enter a rejection reason between 3 and 500 characters.']);
        }

        $now = Dates::now();
        $fromStatus = $change->status;
        $change->status = 'rejected';
        $this->transitionClock($change, $fromStatus, 'rejected', $ctx, $now);
        $change->decidedAt = $now;
        $change->decidedById = $ctx->user->id;
        $change->decisionNote = $reason;
        $change->updatedAt = $now;
        $this->addEvent($change, 'change_rejected', $ctx, 'Change rejected. Reason: ' . $reason, ['reason' => $reason], $now);
        $this->changes->save($change);
        return $change;
    }

    public function start(AuthContextDTO $ctx, string $id): ChangeDTO
    {
        $change = $this->findOrFail($ctx, $id);
        $this->requireManage($ctx, $change);
        if ($change->status !== 'approved') {
            throw HttpException::conflict('Only approved changes can be started.', 'change_not_approved');
        }
        $collisions = $this->collisions($change);
        if ($collisions !== []) {
            throw HttpException::conflict(
                sprintf(
                    'This change cannot start because it collides with %d other scheduled or in-progress change%s on the same configuration item(s).',
                    count($collisions),
                    count($collisions) === 1 ? '' : 's'
                ),
                'change_collision',
                ['collisions' => $collisions]
            );
        }
        $this->assertNoFreezeConflict($change);

        $now = Dates::now();
        $fromStatus = $change->status;
        $change->status = 'in_progress';
        $this->transitionClock($change, $fromStatus, 'in_progress', $ctx, $now);
        $change->startedAt = $now;
        $change->startedById = $ctx->user->id;
        $change->updatedAt = $now;
        $this->addEvent($change, 'change_started', $ctx, 'Change implementation started.', [], $now);
        $this->changes->save($change);
        $this->events?->emit($ctx, 'tiny_tickets', 'change.in_progress', [
            'changeId' => $change->id,
            'reference' => $change->reference,
            'status' => $change->status,
            'type' => $change->type,
            'risk' => $change->risk,
            'impact' => $change->impact,
        ], 'change.in_progress:' . $change->id . ':' . $change->updatedAt);
        $this->events?->emit($ctx, 'tiny_tickets', 'change.updated', [
            'changeId' => $change->id,
            'reference' => $change->reference,
            'status' => $change->status,
        ], 'change.updated:' . $change->id . ':' . $change->updatedAt);
        return $change;
    }

    public function complete(AuthContextDTO $ctx, string $id, array $input): ChangeDTO
    {
        $change = $this->findOrFail($ctx, $id);
        $this->requireManage($ctx, $change);
        if ($change->status !== 'in_progress') {
            throw HttpException::conflict('Only changes in progress can be completed.', 'change_not_in_progress');
        }

        $errors = [];
        $outcome = Input::str($input, 'outcome', '') ?? '';
        if (!in_array($outcome, ['completed', 'failed'], true)) {
            $errors['outcome'] = 'Select whether the change was completed or failed / rolled back.';
        }
        $notes = Input::str($input, 'implementationNotes', '') ?? '';
        if (mb_strlen($notes) > 2000) {
            $errors['implementationNotes'] = 'Implementation notes must be 2000 characters or fewer.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }

        $now = Dates::now();
        $fromStatus = $change->status;
        $change->status = $outcome;
        $this->transitionClock($change, $fromStatus, $outcome, $ctx, $now);
        $change->outcome = $outcome;
        $change->actualEndAt = $now;
        $change->implementationNotes = $notes !== '' ? $notes : null;
        $change->updatedAt = $now;
        $this->addEvent(
            $change,
            $outcome === 'completed' ? 'change_completed' : 'change_failed',
            $ctx,
            $outcome === 'completed'
                ? 'Change implementation completed.' . ($notes !== '' ? ' Notes: ' . $notes : '')
                : 'Change implementation failed or was rolled back.' . ($notes !== '' ? ' Notes: ' . $notes : ''),
            ['outcome' => $outcome],
            $now
        );
        $this->changes->save($change);
        $this->events?->emit($ctx, 'tiny_tickets', $outcome === 'completed' ? 'change.completed' : 'change.failed', [
            'changeId' => $change->id,
            'reference' => $change->reference,
            'status' => $change->status,
            'outcome' => $outcome,
            'type' => $change->type,
            'risk' => $change->risk,
            'impact' => $change->impact,
        ], 'change.' . $outcome . ':' . $change->id . ':' . $change->updatedAt);
        return $change;
    }

    public function cancel(AuthContextDTO $ctx, string $id, array $input): ChangeDTO
    {
        $change = $this->findOrFail($ctx, $id);
        $this->requireManage($ctx, $change);
        if (!in_array($change->status, self::CANCELABLE_STATUSES, true)) {
            throw HttpException::conflict('This change can no longer be cancelled.', 'change_not_cancellable');
        }
        $reason = Input::str($input, 'reason', '') ?? '';
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 500) {
            throw HttpException::validation(['reason' => 'Enter a cancellation reason between 3 and 500 characters.']);
        }

        $now = Dates::now();
        $fromStatus = $change->status;
        $change->status = 'cancelled';
        $this->transitionClock($change, $fromStatus, 'cancelled', $ctx, $now);
        $change->cancelledAt = $now;
        $change->cancelledById = $ctx->user->id;
        $change->cancelReason = $reason;
        $change->updatedAt = $now;
        $this->addEvent($change, 'change_cancelled', $ctx, 'Change cancelled. Reason: ' . $reason, ['reason' => $reason], $now);
        $this->changes->save($change);
        $this->events?->emit($ctx, 'tiny_tickets', 'change.cancelled', [
            'changeId' => $change->id,
            'reference' => $change->reference,
            'status' => $change->status,
            'type' => $change->type,
            'risk' => $change->risk,
            'impact' => $change->impact,
        ], 'change.cancelled:' . $change->id . ':' . $change->updatedAt);
        return $change;
    }

    /**
     * Detect collisions for a candidate change against other approved or
     * in-progress changes in the same tenant. Drafts and submitted/approved
     * changes see pending collisions so coordinators can resolve them before
     * approval; approval and start are blocked while any collision remains.
     *
     * @param array<string,AssetDTO>|null $assetsById optional preloaded asset map
     * @return array<int, array<string, mixed>>
     */
    public function collisions(ChangeDTO $candidate, ?array $assetsById = null): array
    {
        $tenantId = $candidate->tenantId;
        if ($assetsById === null) {
            $assetsById = [];
            foreach ($this->assets->forTenant($tenantId) as $asset) {
                $assetsById[$asset->id] = $asset;
            }
        }

        $collisions = [];
        foreach ($this->changes->forTenant($tenantId) as $other) {
            if ($other->id === $candidate->id || !in_array($other->status, self::COLLIDING_STATUSES, true)) {
                continue;
            }
            $sharedIds = array_values(array_intersect($candidate->assetIds, $other->assetIds));
            if ($sharedIds === []) {
                continue;
            }

            $overlap = $candidate->plannedStart < $other->plannedEnd && $other->plannedStart < $candidate->plannedEnd;
            if ($other->status === 'in_progress') {
                $reason = 'in_progress';
            } elseif ($overlap) {
                $reason = 'overlap';
            } else {
                continue;
            }

            $sharedAssets = [];
            foreach ($sharedIds as $assetId) {
                $asset = $assetsById[$assetId] ?? null;
                if ($asset !== null) {
                    $sharedAssets[] = ['id' => $asset->id, 'ciNumber' => $asset->ciNumber, 'name' => $asset->name];
                }
            }

            $collisions[] = [
                'changeId' => $other->id,
                'reference' => $other->reference,
                'title' => $other->title,
                'status' => $other->status,
                'plannedStart' => $other->plannedStart,
                'plannedEnd' => $other->plannedEnd,
                'sharedAssetIds' => $sharedIds,
                'sharedAssets' => $sharedAssets,
                'reason' => $reason,
            ];
        }

        usort($collisions, static function (array $a, array $b): int {
            $aRank = $a['status'] === 'in_progress' ? 0 : 1;
            $bRank = $b['status'] === 'in_progress' ? 0 : 1;
            return [$aRank, $a['plannedStart'], $a['reference']] <=> [$bRank, $b['plannedStart'], $b['reference']];
        });
        return $collisions;
    }

    /**
     * Active change freeze windows overlapping this change.
     *
     * @param array<string,AssetDTO>|null $assetsById
     * @return array<int, array<string, mixed>>
     */
    public function freezeConflicts(ChangeDTO $candidate, ?array $assetsById = null): array
    {
        return $this->calendarWindows !== null
            ? $this->calendarWindows->freezeConflicts($candidate, $assetsById)
            : [];
    }

    private function assertNoFreezeConflict(ChangeDTO $change): void
    {
        $freezes = $this->freezeConflicts($change);
        if ($freezes !== []) {
            throw HttpException::conflict(
                sprintf(
                    'This change overlaps a change freeze: %s (%s to %s UTC). Move the planned window outside the freeze before continuing.',
                    $freezes[0]['name'],
                    $freezes[0]['start'],
                    $freezes[0]['end']
                ),
                'change_freeze',
                ['freezes' => $freezes]
            );
        }
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function transitionClock(ChangeDTO $change, string $from, string $to, AuthContextDTO $ctx, string $now): void
    {
        if ($this->sla === null || $change->sla === null || $from === $to) {
            return;
        }
        $result = $this->sla->onClockTransition($change->sla, $from, $to, $now, $this->sla->changeClockOptions($change->tenantId));
        if ($result['paused']) {
            $this->addEvent($change, 'sla_paused', $ctx, sprintf('SLA implementation clock paused (%s).', $this->config->changeStatusLabel($to)), ['status' => $to], $now);
        }
        if ($result['resumed']) {
            $this->addEvent($change, 'sla_resumed', $ctx, 'SLA implementation clock resumed; paused time added to the implementation due date.', ['pausedMs' => $result['pausedMs']], $now);
        }
    }

    private function findOrFail(AuthContextDTO $ctx, string $id): ChangeDTO
    {
        $change = $this->changes->find($ctx->tenant->id, $id);
        if ($change === null) {
            throw HttpException::notFound('Change not found.', 'change_not_found');
        }
        return $change;
    }

    private function requireManage(AuthContextDTO $ctx, ?ChangeDTO $change = null, ?array $assetIds = null): void
    {
        if (!$this->allows($ctx, 'app:tiny_tickets:changes.manage')) {
            throw HttpException::forbidden('You do not have permission to manage changes.');
        }
        if ($change !== null && $change->archived) {
            throw HttpException::conflict('Archived changes are read-only.', 'record_archived');
        }
        $scopeAssets = $assetIds ?? ($change?->assetIds ?? []);
        if ($scopeAssets !== [] && !($change !== null
            ? $this->changeCan($ctx, 'manage', $change)
            : $this->changeScopeCan($ctx, 'manage', $scopeAssets))) {
            throw HttpException::forbidden('You do not have permission to manage changes in this scope.');
        }
    }

    private function requireApprove(AuthContextDTO $ctx, ?ChangeDTO $change = null): void
    {
        if (!$this->allows($ctx, 'app:tiny_tickets:changes.approve')) {
            throw HttpException::forbidden('Only change managers can approve or reject changes.');
        }
        if ($change !== null && $change->archived) {
            throw HttpException::conflict('Archived changes are read-only.', 'record_archived');
        }
        if ($change !== null && !($this->changeCan($ctx, 'approve', $change) || $this->changeCan($ctx, 'reject', $change))) {
            throw HttpException::forbidden('You do not have permission to approve changes in this scope.');
        }
    }

    /** @param array<string,AssetDTO> $assetsById */
    private function canViewChangeFull(AuthContextDTO $ctx, ChangeDTO $change, array $assetsById): bool
    {
        return $this->changeCan($ctx, 'read_full', $change, $assetsById);
    }

    /** @param string[] $assetIds */
    private function canActOnScope(AuthContextDTO $ctx, string $permission, array $assetIds): bool
    {
        if ($permission === 'app:tiny_tickets:changes.approve') {
            return $this->changeScopeCan($ctx, 'approve', $assetIds) || $this->changeScopeCan($ctx, 'reject', $assetIds);
        }
        return $this->changeScopeCan($ctx, 'manage', $assetIds);
    }

    /** @return array{self:bool,allowed:bool,blocked:bool,soleApprover:bool,strict:bool,peerCount:int} */
    private function selfApprovalVerdict(AuthContextDTO $ctx, ChangeDTO $change): array
    {
        $isSelf = $change->createdById === $ctx->user->id;
        if ($this->approvalPolicy !== null) {
            return $this->approvalPolicy->verdict($ctx, $isSelf, 'app:tiny_tickets:changes.approve', $this->changeScopes($change));
        }
        $strict = (bool) ($ctx->tenant->strictFourEyes ?? false);
        return [
            'self' => $isSelf,
            'allowed' => !$isSelf,
            'blocked' => $isSelf,
            'soleApprover' => false,
            'strict' => $strict,
            'peerCount' => 0,
        ];
    }

    /** @return array<string, string[]> */
    private function changeScopes(ChangeDTO $change): array
    {
        $scopes = ['ci' => array_values($change->assetIds)];
        $queueIds = [];
        foreach ($change->assetIds as $assetId) {
            $asset = $this->assets->find($change->tenantId, $assetId);
            if ($asset !== null && $asset->supportGroupId !== null) {
                $queueIds[] = $asset->supportGroupId;
            }
        }
        if ($queueIds !== []) {
            $scopes['queue'] = array_values(array_unique($queueIds));
        }
        return $scopes;
    }

    /**
     * @return array{usersById:array<string,UserDTO>, assetsById:array<string,AssetDTO>}
     */
    private function refs(string $tenantId): array
    {
        $usersById = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            $usersById[$user->id] = $user;
        }
        $assetsById = [];
        foreach ($this->assets->forTenant($tenantId) as $asset) {
            $assetsById[$asset->id] = $asset;
        }
        return ['usersById' => $usersById, 'assetsById' => $assetsById];
    }

    /**
     * Validate a raw change payload and return clean typed values.
     *
     * @return array<string, mixed>
     */
    private function cleanAndValidate(array $raw, string $tenantId, ?ChangeDTO $existing, array &$errors): array
    {
        $string = function (string $key, string $label, int $min, int $max, ?string $requiredMessage = null) use (&$raw, &$errors): string {
            $value = $raw[$key] ?? null;
            if (!is_string($value)) {
                $errors[$key] = $requiredMessage ?? ($label . ' is required.');
                return '';
            }
            $value = trim($value);
            if ($value === '') {
                $errors[$key] = $requiredMessage ?? ($label . ' is required.');
            } elseif (mb_strlen($value) < $min) {
                $errors[$key] = sprintf('%s must be at least %d characters.', $label, $min);
            } elseif (mb_strlen($value) > $max) {
                $errors[$key] = sprintf('%s must be %d characters or fewer.', $label, $max);
            }
            return $value;
        };

        $title = $string('title', 'Title', 5, 160, 'Enter a change title.');
        $description = $string('description', 'Description', 10, 5000, 'Describe what is changing.');
        $reason = $string('reason', 'Reason for change', 5, 2000, 'Explain why this change is needed.');
        $implementationPlan = $string('implementationPlan', 'Implementation plan', 10, 5000, 'Enter the implementation plan.');
        $rollbackPlan = $string('rollbackPlan', 'Rollback plan', 10, 5000, 'Enter the rollback plan.');
        $testPlan = $string('testPlan', 'Test plan', 10, 5000, 'Enter the test plan.');

        $type = is_string($raw['type'] ?? null) ? trim($raw['type']) : '';
        if (!in_array($type, $this->config->changeTypeIds(), true)) {
            $errors['type'] = 'Select a valid change type.';
        }
        $risk = is_string($raw['risk'] ?? null) ? trim($raw['risk']) : '';
        if (!in_array($risk, $this->config->changeRiskIds(), true)) {
            $errors['risk'] = 'Select a valid risk level.';
        }
        $impact = is_string($raw['impact'] ?? null) ? trim($raw['impact']) : '';
        if (!in_array($impact, $this->config->changeImpactIds(), true)) {
            $errors['impact'] = 'Select a valid impact level.';
        }
        $category = is_string($raw['category'] ?? null) ? trim($raw['category']) : '';
        if (!($this->categories !== null ? $this->categories->isValid($tenantId, 'change', $category) : in_array($category, $this->config->changeCategoryIds(), true))) {
            $errors['category'] = 'Select a valid change category.';
        }

        $plannedStart = $this->normalizeDateTime($raw['plannedStart'] ?? null);
        if ($plannedStart === null) {
            $errors['plannedStart'] = 'Enter a valid planned start date and time.';
        }
        $plannedEnd = $this->normalizeDateTime($raw['plannedEnd'] ?? null);
        if ($plannedEnd === null) {
            $errors['plannedEnd'] = 'Enter a valid planned end date and time.';
        }
        if ($plannedStart !== null && $plannedEnd !== null && !isset($errors['plannedStart']) && !isset($errors['plannedEnd']) && $plannedEnd <= $plannedStart) {
            $errors['plannedEnd'] = 'Planned end must be after planned start.';
        }

        $assetIds = Input::stringList($raw['assetIds'] ?? []);
        if ($assetIds === []) {
            $errors['assetIds'] = 'Select at least one affected configuration item.';
        } else {
            $existingAssetIds = $existing?->assetIds ?? [];
            foreach ($assetIds as $assetId) {
                $asset = $this->assets->find($tenantId, $assetId);
                if ($asset === null) {
                    $errors['assetIds'] = 'One or more selected configuration items do not exist in this tenant.';
                    break;
                }
                if ($asset->isDecommissioned() && !in_array($assetId, $existingAssetIds, true)) {
                    $errors['assetIds'] = 'Decommissioned configuration items cannot be affected by a new change.';
                    break;
                }
            }
        }

        $customerOrganisationId = trim((string) (is_string($raw['customerOrganisationId'] ?? null) ? $raw['customerOrganisationId'] : ''));
        $customerOrganisationId = $customerOrganisationId !== '' ? $customerOrganisationId : null;
        $contractId = trim((string) (is_string($raw['contractId'] ?? null) ? $raw['contractId'] : ''));
        $contractId = $contractId !== '' ? $contractId : null;
        if ($this->customers !== null) {
            if ($customerOrganisationId !== null && $this->customers->findOrganisation($tenantId, $customerOrganisationId) === null) {
                $errors['customerOrganisationId'] = 'Select a customer organisation in this tenant.';
            }
            if ($contractId !== null) {
                $contract = $this->customers->findContract($tenantId, $contractId);
                if ($contract === null) {
                    $errors['contractId'] = 'Select a contract in this tenant.';
                } elseif ($customerOrganisationId !== null && $contract->organisationId !== $customerOrganisationId) {
                    $errors['contractId'] = 'The selected contract does not belong to the selected customer organisation.';
                } elseif ($customerOrganisationId === null) {
                    $customerOrganisationId = $contract->organisationId;
                }
            }
        } else {
            $customerOrganisationId = null;
            $contractId = null;
        }

        return [
            'title' => $title,
            'description' => $description,
            'reason' => $reason,
            'type' => $type,
            'risk' => $risk,
            'impact' => $impact,
            'category' => $category,
            'plannedStart' => $plannedStart ?? '',
            'plannedEnd' => $plannedEnd ?? '',
            'assetIds' => $assetIds,
            'implementationPlan' => $implementationPlan,
            'rollbackPlan' => $rollbackPlan,
            'testPlan' => $testPlan,
            'customerOrganisationId' => $customerOrganisationId,
            'contractId' => $contractId,
        ];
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
        // HTML datetime-local inputs submit without a zone; treat them as UTC.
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

    private function addEvent(
        ChangeDTO $change,
        string $type,
        AuthContextDTO $actor,
        string $message,
        array $meta = [],
        ?string $at = null,
    ): void {
        $change->events[] = new TimelineEventDTO(
            id: Ids::new('evt'),
            type: $type,
            at: $at ?? Dates::now(),
            actorId: $actor->user->id,
            actorName: $actor->user->name,
            visibility: TimelineEventDTO::VISIBILITY_INTERNAL,
            message: $message,
            meta: $meta,
        );
    }
}
