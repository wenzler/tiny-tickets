<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\UserNotificationDTO;

interface UserNotificationRepositoryInterface
{
    /** @return UserNotificationDTO[] */
    public function forTenant(string $tenantId): array;

    /** @return UserNotificationDTO[] */
    public function forUser(string $tenantId, string $userId): array;

    public function find(string $tenantId, string $userId, string $id): ?UserNotificationDTO;

    /**
     * Persist a notification unless the same tenant/user/dedupeKey already
     * exists, then trim that user's history to $cap newest entries.
     */
    public function saveIfNew(UserNotificationDTO $notification, int $cap = 200): ?UserNotificationDTO;

    public function markRead(string $tenantId, string $userId, string $id, string $readAt): ?UserNotificationDTO;

    public function markAllRead(string $tenantId, string $userId, string $readAt): int;
}
