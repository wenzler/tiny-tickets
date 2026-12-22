<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\ImprovementActionRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ImprovementActionDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/** Continual improvement register: owned actions with source, due date and status. */
final class ImprovementActionService
{
    private const SOURCES = ['pir', 'problem', 'feedback', 'change_failure', 'release_failure', 'audit', 'other'];
    private const PRIORITIES = ['low', 'medium', 'high'];
    private const STATUSES = ['open', 'in_progress', 'done', 'cancelled'];

    public function __construct(
        private readonly ImprovementActionRepositoryInterface $repo,
        private readonly UserRepositoryInterface $users,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    private function allows(AuthContextDTO $ctx, string $operation, ?ImprovementActionDTO $action = null): bool
    {
        if ($this->authorization === null) {
            return match ($operation) {
                'read' => $ctx->can('app:tiny_tickets:improvement.view') || $ctx->can('app:tiny_tickets:tickets.viewAll'),
                'create', 'update', 'delete' => $ctx->can('app:tiny_tickets:improvement.manage') || $ctx->can('app:tiny_tickets:tickets.viewAll'),
                'create_from_governance' => $ctx->isMasterAdmin()
                    || $ctx->can('core:governance.manage')
                    || $ctx->can('core:governance.review')
                    || $ctx->can('app:tiny_tickets:improvement.manage'),
                default => false,
            };
        }
        return $this->authorization->can(
            $ctx,
            'improvement_action',
            $operation,
            $action !== null ? ImprovementPolicies::actionObject($action) : null
        );
    }

    /** @return array{items: array<int, array<string, mixed>>, summary: array<string, mixed>} */
    public function overview(AuthContextDTO $ctx, array $params = []): array
    {
        $this->requireView($ctx);
        $users = [];
        foreach ($this->users->forTenant($ctx->tenant->id) as $user) {
            $users[$user->id] = $user->name;
        }
        $all = $this->repo->forTenant($ctx->tenant->id);
        $source = trim((string) ($params['sourceType'] ?? ''));
        $status = trim((string) ($params['status'] ?? ''));
        $rows = [];
        foreach ($all as $action) {
            if ($source !== '' && $action->sourceType !== $source) {
                continue;
            }
            if ($status !== '' && $action->status !== $status) {
                continue;
            }
            $rows[] = $this->toApi($action, $users, $ctx);
        }
        $today = Dates::day(Dates::now());
        $summary = ['total' => count($all), 'open' => 0, 'inProgress' => 0, 'done' => 0, 'overdue' => 0, 'bySource' => []];
        foreach ($all as $action) {
            if ($action->status === 'open') {
                $summary['open']++;
            } elseif ($action->status === 'in_progress') {
                $summary['inProgress']++;
            } elseif ($action->status === 'done') {
                $summary['done']++;
            }
            if (!in_array($action->status, ['done', 'cancelled'], true) && $action->dueDate !== null && $action->dueDate < $today) {
                $summary['overdue']++;
            }
            $summary['bySource'][$action->sourceType] = ($summary['bySource'][$action->sourceType] ?? 0) + 1;
        }
        return ['items' => $rows, 'summary' => $summary];
    }

    public function create(AuthContextDTO $ctx, array $input): ImprovementActionDTO
    {
        $this->requireManage($ctx);
        $clean = $this->validate($ctx, $input, null);
        $now = Dates::now();
        $status = $clean['status'];
        $action = new ImprovementActionDTO(
            id: Ids::new('imp'),
            tenantId: $ctx->tenant->id,
            title: $clean['title'],
            description: $clean['description'],
            sourceType: $clean['sourceType'],
            sourceId: $clean['sourceId'],
            sourceLabel: $clean['sourceLabel'],
            priority: $clean['priority'],
            status: $status,
            ownerId: $clean['ownerId'],
            dueDate: $clean['dueDate'],
            benefit: $clean['benefit'],
            progressNotes: $clean['progressNotes'],
            completedAt: $status === 'done' ? $now : null,
            createdById: $ctx->user->id,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->save($action);
        return $action;
    }

    /**
     * Create a governance-sourced improvement action (for example from a
     * Governance finding). Governance managers/reviewers may promote findings
     * without requiring the Tiny Tickets improvement-management role.
     */
    public function createFromGovernance(AuthContextDTO $ctx, array $input): ImprovementActionDTO
    {
        if (!$this->allows($ctx, 'create_from_governance')) {
            throw HttpException::forbidden('You do not have permission to create an improvement action from governance.');
        }
        $clean = $this->validate($ctx, array_merge($input, ['sourceType' => 'audit']), null);
        $now = Dates::now();
        $status = $clean['status'];
        $action = new ImprovementActionDTO(
            id: Ids::new('imp'),
            tenantId: $ctx->tenant->id,
            title: $clean['title'],
            description: $clean['description'],
            sourceType: 'audit',
            sourceId: $clean['sourceId'],
            sourceLabel: $clean['sourceLabel'],
            priority: $clean['priority'],
            status: $status,
            ownerId: $clean['ownerId'],
            dueDate: $clean['dueDate'],
            benefit: $clean['benefit'],
            progressNotes: $clean['progressNotes'],
            completedAt: $status === 'done' ? $now : null,
            createdById: $ctx->user->id,
            createdAt: $now,
            updatedAt: $now,
        );
        $this->repo->save($action);
        return $action;
    }

    public function update(AuthContextDTO $ctx, string $id, array $input): ImprovementActionDTO
    {
        $this->requireManage($ctx);
        $existing = $this->repo->find($ctx->tenant->id, $id);
        if ($existing === null) {
            throw HttpException::notFound('Improvement action not found.', 'improvement_action_not_found');
        }
        $clean = $this->validate($ctx, array_merge($existing->toArray(), $input), $existing);
        $now = Dates::now();
        $action = new ImprovementActionDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            title: $clean['title'],
            description: $clean['description'],
            sourceType: $clean['sourceType'],
            sourceId: $clean['sourceId'],
            sourceLabel: $clean['sourceLabel'],
            priority: $clean['priority'],
            status: $clean['status'],
            ownerId: $clean['ownerId'],
            dueDate: $clean['dueDate'],
            benefit: $clean['benefit'],
            progressNotes: $clean['progressNotes'],
            completedAt: $clean['status'] === 'done' ? ($existing->status === 'done' ? ($existing->completedAt ?? $now) : $now) : null,
            createdById: $existing->createdById,
            createdAt: $existing->createdAt,
            updatedAt: $now,
        );
        $this->repo->save($action);
        return $action;
    }

    public function delete(AuthContextDTO $ctx, string $id): void
    {
        $this->requireManage($ctx);
        if ($this->repo->find($ctx->tenant->id, $id) === null) {
            throw HttpException::notFound('Improvement action not found.', 'improvement_action_not_found');
        }
        $this->repo->delete($ctx->tenant->id, $id);
    }

    /** @param array<string,string> $users */
    public function toApi(ImprovementActionDTO $action, array $users = [], ?AuthContextDTO $ctx = null): array
    {
        $data = $action->toArray();
        $data['ownerName'] = $action->ownerId !== null ? ($users[$action->ownerId] ?? null) : null;
        $data['overdue'] = !in_array($action->status, ['done', 'cancelled'], true)
            && $action->dueDate !== null
            && $action->dueDate < Dates::day(Dates::now());
        if ($ctx !== null) {
            $data['access'] = $this->authorization !== null
                ? $this->authorization->accessMap($ctx, 'improvement_action', ImprovementPolicies::actionObject($action), ImprovementPolicies::ACTION_ACCESS_OPERATIONS)
                : ['read' => true, 'create' => $this->allows($ctx, 'create'), 'create_from_governance' => $this->allows($ctx, 'create_from_governance'), 'update' => $this->allows($ctx, 'update'), 'delete' => $this->allows($ctx, 'delete')];
        }
        return $data;
    }

    private function requireView(AuthContextDTO $ctx): void
    {
        if (!$this->allows($ctx, 'read')) {
            throw HttpException::forbidden('You do not have permission to view the improvement register.');
        }
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$this->allows($ctx, 'create')) {
            throw HttpException::forbidden('You do not have permission to manage improvement actions.');
        }
    }

    /** @return array<string, mixed> */
    private function validate(AuthContextDTO $ctx, array $input, ?ImprovementActionDTO $existing): array
    {
        $errors = [];
        $title = Input::str($input, 'title', '') ?? '';
        if (mb_strlen($title) < 5 || mb_strlen($title) > 160) {
            $errors['title'] = 'Title must be between 5 and 160 characters.';
        }
        $description = Input::str($input, 'description', '') ?? '';
        if (mb_strlen($description) > 5000) {
            $errors['description'] = 'Description must be 5000 characters or fewer.';
        }
        $sourceType = Input::str($input, 'sourceType', $existing?->sourceType ?? 'other') ?? 'other';
        if (!in_array($sourceType, self::SOURCES, true)) {
            $errors['sourceType'] = 'Select a valid source.';
        }
        $priority = Input::str($input, 'priority', $existing?->priority ?? 'medium') ?? 'medium';
        if (!in_array($priority, self::PRIORITIES, true)) {
            $errors['priority'] = 'Select a valid priority.';
        }
        $status = Input::str($input, 'status', $existing?->status ?? 'open') ?? 'open';
        if (!in_array($status, self::STATUSES, true)) {
            $errors['status'] = 'Select a valid status.';
        }
        $ownerId = Input::str($input, 'ownerId', '') ?? '';
        if ($ownerId !== '') {
            $owner = $this->users->findById($ownerId);
            if ($owner === null || $owner->tenantId !== $ctx->tenant->id) {
                $errors['ownerId'] = 'Select an owner from this tenant.';
            }
        }
        $dueDate = Input::str($input, 'dueDate', '') ?? '';
        if ($dueDate !== '') {
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $dueDate);
            if ($parsed === false || $parsed->format('Y-m-d') !== $dueDate) {
                $errors['dueDate'] = 'Enter a valid due date (YYYY-MM-DD).';
            }
        }
        $sourceId = Input::str($input, 'sourceId', $existing?->sourceId ?? '') ?? '';
        $sourceLabel = Input::str($input, 'sourceLabel', $existing?->sourceLabel ?? '') ?? '';
        $benefit = Input::str($input, 'benefit', $existing?->benefit ?? '') ?? '';
        $progressNotes = Input::str($input, 'progressNotes', $existing?->progressNotes ?? '') ?? '';
        if (mb_strlen($sourceLabel) > 160) {
            $errors['sourceLabel'] = 'Source label must be 160 characters or fewer.';
        }
        if (mb_strlen($benefit) > 1000) {
            $errors['benefit'] = 'Benefit must be 1000 characters or fewer.';
        }
        if (mb_strlen($progressNotes) > 4000) {
            $errors['progressNotes'] = 'Progress notes must be 4000 characters or fewer.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return [
            'title' => trim($title),
            'description' => trim($description),
            'sourceType' => $sourceType,
            'sourceId' => $sourceId !== '' ? $sourceId : null,
            'sourceLabel' => trim($sourceLabel),
            'priority' => $priority,
            'status' => $status,
            'ownerId' => $ownerId !== '' ? $ownerId : null,
            'dueDate' => $dueDate !== '' ? $dueDate : null,
            'benefit' => trim($benefit),
            'progressNotes' => trim($progressNotes),
        ];
    }
}
