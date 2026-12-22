<?php

declare(strict_types=1);

namespace TinyTickets\Privacy;

/**
 * Immutable identity snapshot for one data-subject request at the moment a
 * privacy action starts. Providers receive this snapshot so account changes
 * made by another provider cannot hide remaining records.
 */
final class PrivacySubject
{
    /**
     * @param string[] $userIds local tenant user ids linked to the subject email
     */
    public function __construct(
        public readonly string $tenantId,
        public readonly string $email,
        public readonly string $name,
        public readonly array $userIds = [],
    ) {
    }

    public function hasUserId(string $id): bool
    {
        return $id !== '' && in_array($id, $this->userIds, true);
    }

    public function nameMatches(string $value): bool
    {
        return trim($this->name) !== '' && mb_strlen(trim($this->name)) >= 2
            && strcasecmp(trim($value), trim($this->name)) === 0;
    }
}
