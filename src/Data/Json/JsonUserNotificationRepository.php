<?php

declare(strict_types=1);

namespace TinyTickets\Data\Json;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\UserNotificationRepositoryInterface;
use TinyTickets\Dto\UserNotificationDTO;

final class JsonUserNotificationRepository implements UserNotificationRepositoryInterface
{
    private const FILE = 'user_notifications.json';
    private const DEFAULT_DOC = ['version' => 1, 'items' => []];

    public function __construct(private readonly StorageInterface $store)
    {
    }

    public function forTenant(string $tenantId): array
    {
        $out = [];
        foreach (($this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC)['items'] ?? []) as $item) {
            if (is_array($item) && ($item['tenantId'] ?? null) === $tenantId) {
                $out[] = UserNotificationDTO::fromArray($item);
            }
        }
        return $out;
    }

    public function forUser(string $tenantId, string $userId): array
    {
        $out = array_values(array_filter(
            $this->forTenant($tenantId),
            static fn (UserNotificationDTO $entry): bool => $entry->userId === $userId
        ));
        usort($out, static fn (UserNotificationDTO $a, UserNotificationDTO $b): int => strcmp($b->createdAt, $a->createdAt) ?: strcmp($b->id, $a->id));
        return $out;
    }

    public function find(string $tenantId, string $userId, string $id): ?UserNotificationDTO
    {
        foreach ($this->forUser($tenantId, $userId) as $entry) {
            if ($entry->id === $id) {
                return $entry;
            }
        }
        return null;
    }

    public function saveIfNew(UserNotificationDTO $notification, int $cap = 200): ?UserNotificationDTO
    {
        $cap = max(1, $cap);
        return $this->store->mutateTenant($notification->tenantId, self::FILE, static function (array &$doc) use ($notification, $cap): ?UserNotificationDTO {
            $items = is_array($doc['items'] ?? null) ? array_values($doc['items']) : [];
            if ($notification->dedupeKey !== null && $notification->dedupeKey !== '') {
                foreach ($items as $item) {
                    if (is_array($item)
                        && ($item['tenantId'] ?? null) === $notification->tenantId
                        && ($item['userId'] ?? null) === $notification->userId
                        && ($item['dedupeKey'] ?? null) === $notification->dedupeKey) {
                        return null;
                    }
                }
            }
            $items[] = $notification->toArray();
            $others = [];
            $mine = [];
            foreach ($items as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (($item['tenantId'] ?? null) === $notification->tenantId && ($item['userId'] ?? null) === $notification->userId) {
                    $mine[] = $item;
                } else {
                    $others[] = $item;
                }
            }
            usort($mine, static function (array $a, array $b) use ($notification): int {
                if (($a['id'] ?? '') === $notification->id && ($b['id'] ?? '') !== $notification->id) {
                    return -1;
                }
                if (($b['id'] ?? '') === $notification->id && ($a['id'] ?? '') !== $notification->id) {
                    return 1;
                }
                return strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')) ?: strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? ''));
            });
            $doc['items'] = array_merge($others, array_slice($mine, 0, $cap));
            return $notification;
        }, self::DEFAULT_DOC);
    }

    public function markRead(string $tenantId, string $userId, string $id, string $readAt): ?UserNotificationDTO
    {
        return $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $userId, $id, $readAt): ?UserNotificationDTO {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            foreach ($items as $index => $item) {
                if (!is_array($item) || ($item['tenantId'] ?? null) !== $tenantId || ($item['userId'] ?? null) !== $userId || ($item['id'] ?? null) !== $id) {
                    continue;
                }
                if (($item['readAt'] ?? null) === null || $item['readAt'] === '') {
                    $items[$index]['readAt'] = $readAt;
                    $doc['items'] = array_values($items);
                }
                return UserNotificationDTO::fromArray($items[$index]);
            }
            return null;
        }, self::DEFAULT_DOC);
    }

    public function markAllRead(string $tenantId, string $userId, string $readAt): int
    {
        return (int) $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($tenantId, $userId, $readAt): int {
            $items = is_array($doc['items'] ?? null) ? $doc['items'] : [];
            $changed = 0;
            foreach ($items as $index => $item) {
                if (!is_array($item) || ($item['tenantId'] ?? null) !== $tenantId || ($item['userId'] ?? null) !== $userId) {
                    continue;
                }
                if (($item['readAt'] ?? null) === null || $item['readAt'] === '') {
                    $items[$index]['readAt'] = $readAt;
                    $changed++;
                }
            }
            if ($changed > 0) {
                $doc['items'] = array_values($items);
            }
            return $changed;
        }, self::DEFAULT_DOC);
    }
}
