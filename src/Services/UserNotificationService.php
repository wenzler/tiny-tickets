<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\UserNotificationRepositoryInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\ApprovalDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\UserNotificationDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/**
 * Tenant-scoped per-user in-app notification inbox.
 *
 * Notifications carry stable event codes + safe scalar parameters only. They
 * never grant access: the target route re-checks normal domain authorization.
 */
final class UserNotificationService
{
    public const MAX_PER_USER = 200;
    public const DEFAULT_LIMIT = 10;
    public const MAX_LIMIT = 50;

    public function __construct(
        private readonly UserNotificationRepositoryInterface $repository,
        private readonly UserRepositoryInterface $users,
        private readonly bool $readOnly = false,
    ) {
    }

    /** @return array{items:array<int,array<string,mixed>>,total:int,unreadCount:int} */
    public function listFor(AuthContextDTO $ctx, int $limit = self::DEFAULT_LIMIT): array
    {
        $limit = max(1, min(self::MAX_LIMIT, $limit > 0 ? $limit : self::DEFAULT_LIMIT));
        $all = $this->repository->forUser($ctx->tenant->id, $ctx->user->id);
        $unread = count(array_filter($all, static fn (UserNotificationDTO $n): bool => $n->readAt === null || $n->readAt === ''));
        return [
            'items' => array_map(static fn (UserNotificationDTO $n): array => $n->toArray(), array_slice($all, 0, $limit)),
            'total' => count($all),
            'unreadCount' => $unread,
        ];
    }

    /** @return array{notification:array<string,mixed>,unreadCount:int} */
    public function markRead(AuthContextDTO $ctx, string $id): array
    {
        if ($this->readOnly) {
            throw HttpException::forbidden('This deployment is read-only. Notifications cannot be changed.', 'read_only');
        }
        $id = trim($id);
        if ($id === '' || str_contains($id, '/') || str_contains($id, '..')) {
            throw HttpException::notFound('Notification not found.', 'user_notification_not_found');
        }
        $read = $this->repository->markRead($ctx->tenant->id, $ctx->user->id, $id, Dates::now());
        if ($read === null) {
            throw HttpException::notFound('Notification not found.', 'user_notification_not_found');
        }
        return [
            'notification' => $read->toArray(),
            'unreadCount' => $this->unreadCount($ctx->tenant->id, $ctx->user->id),
        ];
    }

    /** @return array{updated:int,unreadCount:int} */
    public function markAllRead(AuthContextDTO $ctx): array
    {
        if ($this->readOnly) {
            throw HttpException::forbidden('This deployment is read-only. Notifications cannot be changed.', 'read_only');
        }
        $updated = $this->repository->markAllRead($ctx->tenant->id, $ctx->user->id, Dates::now());
        return ['updated' => $updated, 'unreadCount' => $this->unreadCount($ctx->tenant->id, $ctx->user->id)];
    }

    private function unreadCount(string $tenantId, string $userId): int
    {
        return count(array_filter(
            $this->repository->forUser($tenantId, $userId),
            static fn (UserNotificationDTO $n): bool => $n->readAt === null || $n->readAt === ''
        ));
    }

    /**
     * @param string[] $userIds
     * @param array<string, mixed> $payload
     */
    public function notifyMany(string $tenantId, array $userIds, array $payload, int $cap = self::MAX_PER_USER): int
    {
        if ($this->readOnly) {
            return 0;
        }
        $count = 0;
        $seen = [];
        foreach ($userIds as $userId) {
            $userId = trim((string) $userId);
            if ($userId === '' || isset($seen[$userId])) {
                continue;
            }
            $seen[$userId] = true;
            if ($this->deliver($tenantId, $userId, $payload, $cap) !== null) {
                $count++;
            }
        }
        return $count;
    }

    /** @param array<string, mixed> $payload */
    public function notifyUser(string $tenantId, string $userId, array $payload, int $cap = self::MAX_PER_USER): ?UserNotificationDTO
    {
        if ($this->readOnly) {
            return null;
        }
        return $this->deliver($tenantId, trim($userId), $payload, $cap);
    }

    /** @param array<string, mixed> $payload */
    private function deliver(string $tenantId, string $userId, array $payload, int $cap): ?UserNotificationDTO
    {
        if ($userId === '') {
            return null;
        }
        $type = self::truncate(trim((string) ($payload['type'] ?? '')), 100);
        if ($type === '') {
            return null;
        }
        $actorId = self::nullable(isset($payload['actorId']) ? (string) $payload['actorId'] : null, 120);
        if ($actorId !== null && $actorId === $userId) {
            return null;
        }
        $user = $this->users->findById($userId);
        if (!$user instanceof UserDTO || !$user->active || $user->apiOnly || $user->tenantId !== $tenantId) {
            return null;
        }
        $appId = self::truncate(trim((string) ($payload['appId'] ?? 'tiny_tickets')), 60) ?: 'tiny_tickets';
        $notification = new UserNotificationDTO(
            id: Ids::new('ntf'),
            tenantId: $tenantId,
            userId: $userId,
            appId: $appId,
            type: $type,
            entityType: self::truncate(trim((string) ($payload['entityType'] ?? '')), 60),
            entityId: self::truncate(trim((string) ($payload['entityId'] ?? '')), 120),
            reference: self::truncate(trim((string) ($payload['reference'] ?? '')), 200),
            params: $this->safeParams(is_array($payload['params'] ?? null) ? $payload['params'] : []),
            actionHref: self::safeActionHref((string) ($payload['actionHref'] ?? '')),
            actorId: $actorId,
            actorName: self::nullable(isset($payload['actorName']) ? (string) $payload['actorName'] : null, 160),
            createdAt: Dates::now(),
            readAt: null,
            dedupeKey: self::nullable(isset($payload['dedupeKey']) ? (string) $payload['dedupeKey'] : null, 255),
        );
        return $this->repository->saveIfNew($notification, $cap);
    }

    /** @return string[] */
    public function resolveApprovalStepRecipients(string $tenantId, array $step): array
    {
        $type = (string) ($step['approverType'] ?? 'user');
        $id = trim((string) ($step['approverId'] ?? ''));
        if ($id === '') {
            return [];
        }
        if ($type === 'user') {
            $user = $this->users->findById($id);
            if ($user !== null && $user->tenantId === $tenantId && $user->active && !$user->apiOnly) {
                return [$user->id];
            }
            return [];
        }
        $out = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if (!$user->active || $user->apiOnly) {
                continue;
            }
            $match = $type === 'group'
                ? in_array($id, $user->groupIds, true)
                : ($type === 'role' && $user->hasRole($id));
            if ($match) {
                $out[] = $user->id;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Steps that can currently be decided by an approver. Ordered chains only
     * expose the lowest pending order; all/any/single chains expose all pending
     * steps.
     *
     * @return array<int,array<string,mixed>>
     */
    public function actionableApprovalSteps(ApprovalDTO $approval): array
    {
        $pending = [];
        foreach ($approval->steps as $step) {
            if (($step['status'] ?? '') === 'pending' && trim((string) ($step['approverId'] ?? '')) !== '') {
                $pending[] = $step;
            }
        }
        if ($pending === [] || $approval->mode !== 'ordered') {
            return $pending;
        }
        $minOrder = min(array_map(static fn (array $step): int => (int) ($step['order'] ?? 0), $pending));
        return array_values(array_filter($pending, static fn (array $step): bool => (int) ($step['order'] ?? 0) === $minOrder));
    }

    public function notifyApprovalPending(
        string $tenantId,
        ApprovalDTO $approval,
        string $reference,
        string $actionHref,
        ?string $actorId = null,
        ?string $actorName = null,
        string $appId = 'tiny_tickets',
        array $params = [],
        string $type = 'approval_requested',
        string $dedupeSuffix = 'pending',
    ): int {
        if ($approval->status !== 'pending') {
            return 0;
        }
        return $this->notifyApprovalSteps(
            $tenantId,
            $approval,
            $this->actionableApprovalSteps($approval),
            $type,
            $reference,
            $actionHref,
            $actorId,
            $actorName,
            $appId,
            $params,
            $dedupeSuffix
        );
    }

    /**
     * @param array<int,array<string,mixed>> $steps
     * @param array<string, mixed> $params
     */
    public function notifyApprovalSteps(
        string $tenantId,
        ApprovalDTO $approval,
        array $steps,
        string $type,
        string $reference,
        string $actionHref,
        ?string $actorId = null,
        ?string $actorName = null,
        string $appId = 'tiny_tickets',
        array $params = [],
        string $dedupeSuffix = 'pending',
    ): int {
        $total = 0;
        foreach ($steps as $step) {
            $recipients = $this->resolveApprovalStepRecipients($tenantId, $step);
            if ($recipients === []) {
                continue;
            }
            $stepId = (string) ($step['id'] ?? '');
            $total += $this->notifyMany($tenantId, $recipients, [
                'appId' => $appId,
                'type' => $type,
                'entityType' => $approval->parentType,
                'entityId' => $approval->parentId,
                'reference' => $reference,
                'actionHref' => $actionHref,
                'actorId' => $actorId,
                'actorName' => $actorName,
                'params' => array_merge([
                    'approvalId' => $approval->id,
                    'approvalTitle' => $approval->title,
                    'chainName' => $approval->chainName,
                    'parentType' => $approval->parentType,
                    'stepName' => (string) ($step['name'] ?? ''),
                ], $params),
                'dedupeKey' => 'approval:' . $approval->id . ':step:' . $stepId . ':' . $dedupeSuffix,
            ]);
        }
        return $total;
    }

    public static function actionHrefFor(string $entityType, string $entityId, bool $approvalInbox = false): string
    {
        $id = rawurlencode(trim($entityId));
        return match ($entityType) {
            'ticket', 'incident' => $id !== '' ? '#/tickets/' . $id : '#/tickets',
            'change' => $id !== '' ? '#/changes/' . $id : '#/changes',
            'problem' => $id !== '' ? '#/problems/' . $id : '#/problems',
            'service_request' => $approvalInbox ? '#/plaza/approvals' : '#/plaza/requests',
            'governance_assessment', 'governance_finding' => '#/governance/compliance',
            'pir' => '#/improvement',
            'sale_sail_offer' => '#/sale-sail/approvals',
            'skywriter_operation' => $approvalInbox ? '#/skywriter/approvals' : ($id !== '' ? '#/skywriter/operations/' . $id : '#/skywriter/operations'),
            'skywriter_plan' => $approvalInbox ? '#/skywriter/approvals' : ($id !== '' ? '#/skywriter/plans/' . $id : '#/skywriter/plans'),
            'skywriter_rate_card', 'skywriter_invoice_draft' => '#/skywriter/billing',
            'task' => '#/dashboard',
            default => '#/dashboard',
        };
    }

    /** @param array<string, mixed> $params */
    private function safeParams(array $params, int $depth = 0): array
    {
        if ($depth > 3) {
            return [];
        }
        $out = [];
        foreach ($params as $key => $value) {
            if (!is_string($key) || preg_match('/password|secret|token|hash|body|content|attachment|bytes|internal/i', $key) === 1) {
                continue;
            }
            if (is_string($value)) {
                $out[$key] = self::truncate($value, 500);
            } elseif (is_int($value) || is_float($value) || is_bool($value) || $value === null) {
                $out[$key] = $value;
            } elseif (is_array($value)) {
                $out[$key] = $this->safeParams($value, $depth + 1);
            }
        }
        return $out;
    }

    private static function safeActionHref(string $href): string
    {
        $href = trim($href);
        if ($href === '') {
            return '';
        }
        return preg_match('#^\#/[A-Za-z0-9_\-./?=&%]*$#', $href) === 1 ? $href : '';
    }

    private static function truncate(string $value, int $max): string
    {
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }

    private static function nullable(?string $value, int $max): ?string
    {
        $value = $value === null ? '' : trim($value);
        if ($value === '') {
            return null;
        }
        return self::truncate($value, $max);
    }
}
