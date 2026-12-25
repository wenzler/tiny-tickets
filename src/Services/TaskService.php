<?php
declare(strict_types=1);
namespace TinyTickets\Services;

use TinyTickets\Contracts\GroupRepositoryInterface;
use TinyTickets\Contracts\TaskRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\TaskDTO;
use TinyTickets\Dto\TimelineEventDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;

/** Reusable checklist/task primitive attached to any supported parent record. */
final class TaskService
{
    public function __construct(
        private readonly TaskRepositoryInterface $tasks,
        private readonly WorkflowParentService $parents,
        private readonly UserRepositoryInterface $users,
        private readonly GroupRepositoryInterface $groups,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?UserNotificationService $userNotifications = null,
        private readonly ?DomainEventPipeline $domainEvents = null,
        private readonly ?ScopedResourceService $resources = null,
    ) {
    }

    private function allows(AuthContextDTO $ctx, string $permission): bool
    {
        return $this->authorization !== null
            ? $this->authorization->allowsCapability($ctx, $permission)
            : $ctx->can($permission);
    }

    /** @param string[] $permissions */
    private function allowsAny(AuthContextDTO $ctx, array $permissions): bool
    {
        return $this->authorization !== null
            ? $this->authorization->allowsAnyCapability($ctx, $permissions)
            : $ctx->canAny($permissions);
    }

    private function taskCan(AuthContextDTO $ctx, string $operation, TaskDTO $task): bool
    {
        if ($this->authorization === null) {
            return false;
        }
        return $this->authorization->can($ctx, 'task', $operation, IncidentPolicies::taskObject($task));
    }

    /** @return array<string, mixed> */
    public function list(AuthContextDTO $ctx, array $params): array
    {
        $this->requireView($ctx);
        $parent = $this->parents->assertView($ctx, (string) ($params['parentType'] ?? ''), (string) ($params['parentId'] ?? ''));
        $rows = array_values(array_filter($this->tasks->forParent($ctx->tenant->id, $parent['type'], $parent['id']), static fn (TaskDTO $t): bool => !$t->archived));
        $canManage = $this->canManageParent($ctx, $parent['type']);
        $transformed = array_map(fn (TaskDTO $t): array => $this->transform($ctx, $t), $rows);
        $total = count($transformed);
        if ($this->resources !== null && $this->resources->registry()->get('tasks') !== null) {
            $query = array_merge($params, ['parentType' => $parent['type'], 'parentId' => $parent['id']]);
            $result = $this->resources->list($this->resources->definition('tasks'), $ctx, $query, $transformed);
            $transformed = $result['items'];
            $total = $result['total'];
        }
        return [
            'parent' => $parent,
            'tasks' => $transformed,
            'total' => $total,
            'permissions' => ['canManage' => $canManage],
            'access' => ['read' => true, 'create' => $canManage, 'manage' => $canManage],
        ];
    }

    /** @return array<string, mixed> */
    public function show(AuthContextDTO $ctx, string $id): array
    {
        $this->requireView($ctx);
        $task = $this->findOrFail($ctx, $id);
        $parent = $this->parents->assertView($ctx, $task->parentType, $task->parentId);
        return ['parent' => $parent, 'task' => $this->transform($ctx, $task), 'permissions' => $this->permissions($ctx, $task)];
    }

    /** @return array<string, mixed> */
    public function create(AuthContextDTO $ctx, array $input): array
    {
        $parentType = (string) ($input['parentType'] ?? '');
        $this->requireManage($ctx, $parentType);
        $parent = $this->parents->assertView($ctx, $parentType, (string) ($input['parentId'] ?? ''));
        $errors = [];
        $title = trim((string) ($input['title'] ?? ''));
        if (mb_strlen($title) < 3 || mb_strlen($title) > 200) {
            $errors['title'] = 'Task title must be between 3 and 200 characters.';
        }
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 4000) {
            $errors['description'] = 'Description must be 4000 characters or fewer.';
        }
        $status = trim((string) ($input['status'] ?? 'todo'));
        if (!in_array($status, TaskDTO::STATUSES, true)) {
            $errors['status'] = 'Select a valid task status.';
        }
        $assigneeId = $this->nullableId($input['assigneeId'] ?? null);
        if ($assigneeId !== null) {
            $user = $this->users->findById($assigneeId);
            if ($user === null || $user->tenantId !== $ctx->tenant->id || !$user->active) {
                $errors['assigneeId'] = 'Select an active user from this tenant.';
            }
        }
        $groupId = $this->nullableId($input['groupId'] ?? null);
        if ($groupId !== null) {
            $group = $this->groups->find($ctx->tenant->id, $groupId);
            if ($group === null || !$group->active) {
                $errors['groupId'] = 'Select an active support group from this tenant.';
            }
        }
        $dueAt = $this->validateDue($input['dueAt'] ?? null, $errors);
        $checklist = $this->normalizeChecklist($input['checklist'] ?? [], $errors);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $maxOrder = 0;
        foreach ($this->tasks->forParent($ctx->tenant->id, $parent['type'], $parent['id']) as $existing) {
            $maxOrder = max($maxOrder, $existing->order);
        }
        $order = Input::int($input['order'] ?? null, null) ?? ($maxOrder + 1);
        $task = new TaskDTO(
            Ids::new('tsk'), $ctx->tenant->id, $parent['type'], $parent['id'], $title, $description,
            max(0, $order), $status, $assigneeId, $groupId, $dueAt,
            $status === 'done' ? $now : null, $status === 'done' ? $ctx->user->id : null,
            $checklist, $ctx->user->id, $now, $now,
            [new TimelineEventDTO(Ids::new('evt'), 'task_created', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL, 'Task created.', ['status' => $status])],
            false
        );
        $this->tasks->save($task);
        $this->publishTaskEvent($task, $ctx, 'task.created', 'task.created:' . $task->id);
        if ($task->assigneeId !== null) {
            $this->publishTaskEvent($task, $ctx, 'task.assigned', 'task.assigned:' . $task->id . ':' . $task->assigneeId);
            $this->notifyTaskUsers($task, $ctx, [$task->assigneeId], 'task_assigned', 'task:' . $task->id . ':assigned:' . $task->assigneeId);
        }
        return ['parent' => $parent, 'task' => $this->transform($ctx, $task), 'permissions' => $this->permissions($ctx, $task)];
    }

    /** @return array<string, mixed> */
    public function update(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requireView($ctx);
        $task = $this->findOrFail($ctx, $id);
        $parent = $this->parents->assertView($ctx, $task->parentType, $task->parentId);
        $canManage = $this->canManageTask($ctx, $task);
        $canUpdate = $this->taskCan($ctx, 'update', $task);
        if (!$canUpdate) {
            throw HttpException::forbidden('You do not have permission to update this task.');
        }
        $assigneeOnlyFields = ['status', 'checklist'];
        if (!$canManage) {
            foreach (array_keys($input) as $key) {
                if (!in_array((string) $key, $assigneeOnlyFields, true)) {
                    throw HttpException::forbidden('Only the task assignee can update status or checklist items.');
                }
            }
        }
        $errors = [];
        $events = [];
        $now = Dates::now();
        $oldStatus = $task->status;
        $oldAssigneeId = $task->assigneeId;
        $oldDueAt = $task->dueAt;
        if (array_key_exists('title', $input)) {
            $title = trim((string) $input['title']);
            if (mb_strlen($title) < 3 || mb_strlen($title) > 200) $errors['title'] = 'Task title must be between 3 and 200 characters.'; else $task->title = $title;
        }
        if (array_key_exists('description', $input)) {
            $description = trim((string) $input['description']);
            if (mb_strlen($description) > 4000) $errors['description'] = 'Description must be 4000 characters or fewer.'; else $task->description = $description;
        }
        if (array_key_exists('status', $input)) {
            $status = trim((string) $input['status']);
            if (!in_array($status, TaskDTO::STATUSES, true)) $errors['status'] = 'Select a valid task status.'; else $task->status = $status;
        }
        if (array_key_exists('assigneeId', $input)) {
            $assigneeId = $this->nullableId($input['assigneeId']);
            if ($assigneeId !== null) {
                $user = $this->users->findById($assigneeId);
                if ($user === null || $user->tenantId !== $ctx->tenant->id || !$user->active) $errors['assigneeId'] = 'Select an active user from this tenant.';
            }
            $task->assigneeId = $assigneeId;
        }
        if (array_key_exists('groupId', $input)) {
            $groupId = $this->nullableId($input['groupId']);
            if ($groupId !== null) {
                $group = $this->groups->find($ctx->tenant->id, $groupId);
                if ($group === null || !$group->active) $errors['groupId'] = 'Select an active support group from this tenant.';
            }
            $task->groupId = $groupId;
        }
        if (array_key_exists('dueAt', $input)) {
            $dueAt = $this->validateDue($input['dueAt'], $errors);
            $task->dueAt = $dueAt;
        }
        if (array_key_exists('checklist', $input)) {
            $task->checklist = $this->normalizeChecklist($input['checklist'], $errors, $task->checklist);
            $events[] = new TimelineEventDTO(Ids::new('evt'), 'task_checklist_updated', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL, 'Checklist updated.', []);
        }
        if (array_key_exists('order', $input)) {
            $task->order = max(0, Input::int($input['order'], $task->order) ?? $task->order);
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if ($task->status !== $oldStatus) {
            if ($task->status === 'done') {
                $task->completedAt = $now;
                $task->completedById = $ctx->user->id;
            } else {
                $task->completedAt = null;
                $task->completedById = null;
            }
            $events[] = new TimelineEventDTO(Ids::new('evt'), 'task_status_changed', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL, sprintf('Task status changed from %s to %s.', $oldStatus, $task->status), ['from' => $oldStatus, 'to' => $task->status]);
        }
        if ($events === []) {
            $events[] = new TimelineEventDTO(Ids::new('evt'), 'task_updated', $now, $ctx->user->id, $ctx->user->name, TimelineEventDTO::VISIBILITY_INTERNAL, 'Task updated.', []);
        }
        $task->events = array_merge($task->events, $events);
        $task->updatedAt = $now;
        $this->tasks->save($task);
        $this->publishTaskEvent($task, $ctx, 'task.updated', 'task.updated:' . $task->id . ':' . $task->updatedAt);
        if ($task->assigneeId !== null && $task->assigneeId !== $oldAssigneeId) {
            $this->publishTaskEvent($task, $ctx, 'task.assigned', 'task.assigned:' . $task->id . ':' . $task->updatedAt . ':' . $task->assigneeId);
            $this->notifyTaskUsers($task, $ctx, [$task->assigneeId], 'task_assigned', 'task:' . $task->id . ':assigned:' . $task->updatedAt . ':' . $task->assigneeId);
        } elseif ($task->assigneeId !== null && $task->assigneeId === $oldAssigneeId && $task->dueAt !== $oldDueAt && $task->dueAt !== null) {
            $this->publishTaskEvent($task, $ctx, 'task.due', 'task.due:' . $task->id . ':' . $task->updatedAt);
            $this->notifyTaskUsers($task, $ctx, [$task->assigneeId], 'task_due', 'task:' . $task->id . ':due:' . $task->updatedAt);
        }
        return ['parent' => $parent, 'task' => $this->transform($ctx, $task), 'permissions' => $this->permissions($ctx, $task)];
    }

    /** @return array<string, mixed> */
    public function complete(AuthContextDTO $ctx, string $id): array
    {
        return $this->update($ctx, $id, ['status' => 'done']);
    }

    /** @return array<string, mixed> */
    public function delete(AuthContextDTO $ctx, string $id): array
    {
        $this->requireView($ctx);
        $task = $this->findOrFail($ctx, $id);
        $this->parents->assertView($ctx, $task->parentType, $task->parentId);
        if (!$this->canManageTask($ctx, $task)) {
            throw HttpException::forbidden('You do not have permission to manage tasks.');
        }
        $this->tasks->delete($ctx->tenant->id, $id);
        return ['deleted' => true, 'id' => $id];
    }

    /** @return array<string, mixed> */
    private function transform(AuthContextDTO $ctx, TaskDTO $task): array
    {
        $assigneeName = null;
        if ($task->assigneeId !== null) {
            $u = $this->users->findById($task->assigneeId);
            $assigneeName = $u?->name;
        }
        $groupName = null;
        if ($task->groupId !== null) {
            $g = $this->groups->find($ctx->tenant->id, $task->groupId);
            $groupName = $g?->name;
        }
        $completedBy = null;
        if ($task->completedById !== null) {
            $completedBy = $this->users->findById($task->completedById)?->name;
        }
        $done = count(array_filter($task->checklist, static fn (array $i): bool => !empty($i['done'])));
        $permissions = $this->permissions($ctx, $task);
        return $task->toArray() + [
            'assigneeName' => $assigneeName,
            'groupName' => $groupName,
            'completedByName' => $completedBy,
            'checklistTotal' => count($task->checklist),
            'checklistDone' => $done,
            'permissions' => $permissions,
            'access' => [
                'read' => true,
                'manage' => $permissions['canManage'],
                'complete' => $permissions['canComplete'],
                'update' => $permissions['canComplete'],
            ],
        ];
    }

    /** @return array{canManage:bool,canComplete:bool} */
    private function permissions(AuthContextDTO $ctx, TaskDTO $task): array
    {
        $manage = $this->canManageTask($ctx, $task);
        $complete = $this->taskCan($ctx, 'complete', $task);
        return ['canManage' => $manage, 'canComplete' => $complete];
    }

    private function canGovernanceTasks(AuthContextDTO $ctx, bool $manage = false): bool
    {
        if ($this->authorization !== null) {
            $permissions = ['core:governance.manage', 'core:governance.risk.manage', 'core:governance.review'];
            if (!$manage) {
                $permissions[] = 'core:governance.approve';
                $permissions[] = 'core:governance.view';
            }
            return $this->allowsAny($ctx, $permissions);
        }
        $allowed = $ctx->isMasterAdmin()
            || $ctx->can('core:governance.manage')
            || $ctx->can('core:governance.risk.manage')
            || $ctx->can('core:governance.review');
        if (!$manage) {
            $allowed = $allowed || $ctx->can('core:governance.approve');
        }
        return $allowed;
    }

    private function canManageParent(AuthContextDTO $ctx, string $parentType): bool
    {
        if ($this->authorization !== null) {
            return $this->authorization->can($ctx, 'task', 'manage', ['parentType' => $parentType]);
        }
        if ($ctx->can('app:tiny_tickets:tasks.manage')) {
            return true;
        }
        return $parentType !== '' && in_array($parentType, ['governance_finding', 'governance_assessment'], true) && $this->canGovernanceTasks($ctx, true);
    }

    private function canManageTask(AuthContextDTO $ctx, TaskDTO $task): bool
    {
        return $this->canManageParent($ctx, $task->parentType);
    }

    private function requireView(AuthContextDTO $ctx): void
    {
        if (!$this->allowsAny($ctx, [
            'app:tiny_tickets:tasks.view', 'app:tiny_tickets:tasks.manage',
            'core:governance.view', 'core:governance.manage', 'core:governance.review',
            'core:governance.approve', 'core:governance.risk.manage',
        ])) {
            throw HttpException::forbidden('You do not have permission to view tasks.');
        }
    }

    private function requireManage(AuthContextDTO $ctx, string $parentType = ''): void
    {
        if (!$this->canManageParent($ctx, $parentType)) {
            throw HttpException::forbidden('You do not have permission to manage tasks.');
        }
    }

    private function findOrFail(AuthContextDTO $ctx, string $id): TaskDTO
    {
        if ($id === '' || str_contains($id, '/') || str_contains($id, '..')) {
            throw HttpException::notFound('Task not found.', 'task_not_found');
        }
        $task = $this->tasks->find($ctx->tenant->id, $id);
        if ($task === null || $task->tenantId !== $ctx->tenant->id) {
            throw HttpException::notFound('Task not found.', 'task_not_found');
        }
        return $task;
    }

    /** @param string[] $userIds @param array<string, mixed> $params */
    private function notifyTaskUsers(TaskDTO $task, AuthContextDTO $ctx, array $userIds, string $type, string $dedupeKey, array $params = []): void
    {
        if ($userIds === []) {
            return;
        }
        $appId = in_array($task->parentType, ['governance_assessment', 'governance_finding'], true) ? 'governance' : 'tiny_tickets';
        $notification = [
            'appId' => $appId,
            'type' => $type,
            'entityType' => 'task',
            'entityId' => $task->id,
            'reference' => $task->title,
            'actionHref' => UserNotificationService::actionHrefFor($task->parentType, $task->parentId),
            'params' => array_merge([
                'taskTitle' => $task->title,
                'parentType' => $task->parentType,
                'parentId' => $task->parentId,
                'dueAt' => $task->dueAt ?? '',
                'status' => $task->status,
            ], $params),
            'dedupeKey' => $dedupeKey,
        ];
        if ($this->domainEvents !== null) {
            $this->domainEvents->notify($ctx, $appId, $type, [
                'recipientIds' => $userIds,
                'entityType' => 'task',
                'entityId' => $task->id,
                'reference' => $task->title,
                'actionHref' => $notification['actionHref'],
                'params' => $notification['params'],
                'dedupeKey' => $dedupeKey,
            ]);
            return;
        }
        if ($this->userNotifications === null) {
            return;
        }
        $this->userNotifications->notifyMany($task->tenantId, $userIds, $notification + [
            'actorId' => $ctx->user->id,
            'actorName' => $ctx->user->name,
        ]);
    }

    private function publishTaskEvent(TaskDTO $task, AuthContextDTO $ctx, string $type, string $idempotencyKey): void
    {
        $payload = [
            'taskId' => $task->id,
            'title' => $task->title,
            'parentType' => $task->parentType,
            'parentId' => $task->parentId,
            'status' => $task->status,
            'assigneeId' => $task->assigneeId,
            'dueAt' => $task->dueAt,
        ];
        if ($this->domainEvents !== null) {
            $this->domainEvents->publish($ctx, 'tiny_tickets', $type, $payload, $idempotencyKey);
        }
    }

    private function nullableId(mixed $value): ?string
    {
        $id = trim((string) ($value ?? ''));
        return $id === '' ? null : $id;
    }

    private function validateDue(mixed $value, array &$errors): ?string
    {
        $due = trim((string) ($value ?? ''));
        if ($due === '') return null;
        if (strtotime($due) === false) {
            $errors['dueAt'] = 'Enter a valid due date or date-time.';
            return null;
        }
        return $due;
    }

    /** @param mixed $raw @param array<int, array{id:string,label:string,done:bool}> $existing @return array<int, array{id:string,label:string,done:bool}> */
    private function normalizeChecklist(mixed $raw, array &$errors, array $existing = []): array
    {
        if (is_string($raw)) {
            $lines = preg_split('/\r?\n/', trim($raw)) ?: [];
            $raw = array_values(array_filter(array_map('trim', $lines), static fn (string $l): bool => $l !== ''));
        }
        if (!is_array($raw)) {
            $errors['checklist'] = 'Checklist must be a list of items.';
            return [];
        }
        $existingById = [];
        foreach ($existing as $item) {
            if (isset($item['id'])) $existingById[$item['id']] = $item;
        }
        $out = [];
        foreach ($raw as $index => $item) {
            if (is_string($item) || is_numeric($item)) {
                $item = ['label' => (string) $item, 'done' => false];
            }
            if (!is_array($item)) {
                $errors['checklist'] = 'Checklist item ' . ($index + 1) . ' is invalid.';
                continue;
            }
            $label = trim((string) ($item['label'] ?? ''));
            if ($label === '' || mb_strlen($label) > 300) {
                $errors['checklist'] = 'Checklist items must have a label of 1 to 300 characters.';
                continue;
            }
            $id = trim((string) ($item['id'] ?? ''));
            if ($id === '') {
                $id = Ids::new('chk');
            }
            $done = array_key_exists('done', $item) ? (bool) $item['done'] : (bool) ($existingById[$id]['done'] ?? false);
            $out[] = ['id' => $id, 'label' => $label, 'done' => $done];
            if (count($out) >= 100) break;
        }
        return array_values($out);
    }
}
