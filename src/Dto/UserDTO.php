<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * A user record from secrets.json. `passwordHash` is part of the persistence
 * DTO and must never be passed to UserTransformer::toApi() or logged.
 */
final class UserDTO
{
    /**
     * @param string[] $roles
     * @param string[] $groupIds
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $name,
        public string $email,
        public string $title,
        public string $passwordHash,
        public array $roles,
        public array $groupIds,
        public bool $active,
        public string $createdAt,
        public string $updatedAt,
        public ?string $lastLoginAt = null,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $roles = [];
        if (isset($data['roles']) && is_array($data['roles'])) {
            foreach ($data['roles'] as $role) {
                if (is_string($role) && $role !== '' && !in_array($role, $roles, true)) {
                    $roles[] = $role;
                }
            }
        } elseif (isset($data['role']) && is_string($data['role']) && $data['role'] !== '') {
            $roles[] = $data['role'];
        }
        $groupIds = [];
        foreach (($data['groupIds'] ?? []) as $groupId) {
            if (is_string($groupId) && $groupId !== '' && !in_array($groupId, $groupIds, true)) {
                $groupIds[] = $groupId;
            }
        }

        return new self(
            (string) ($data['id'] ?? ''),
            (string) ($data['tenantId'] ?? ''),
            (string) ($data['name'] ?? ''),
            strtolower((string) ($data['email'] ?? '')),
            (string) ($data['title'] ?? ''),
            (string) ($data['passwordHash'] ?? ''),
            $roles,
            $groupIds,
            (bool) ($data['active'] ?? true),
            (string) ($data['createdAt'] ?? ''),
            (string) ($data['updatedAt'] ?? ''),
            isset($data['lastLoginAt']) && $data['lastLoginAt'] !== '' ? (string) $data['lastLoginAt'] : null,
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'name' => $this->name,
            'email' => $this->email,
            'title' => $this->title,
            'passwordHash' => $this->passwordHash,
            'roles' => array_values($this->roles),
            'groupIds' => array_values($this->groupIds),
            'active' => $this->active,
            'createdAt' => $this->createdAt,
            'updatedAt' => $this->updatedAt,
            'lastLoginAt' => $this->lastLoginAt,
        ];
    }

    public function hasRole(string $role): bool
    {
        return in_array($role, $this->roles, true);
    }

    public function primaryRole(): string
    {
        return $this->roles[0] ?? 'requester';
    }

    public function isMemberOf(string $groupId): bool
    {
        return in_array($groupId, $this->groupIds, true);
    }
}
