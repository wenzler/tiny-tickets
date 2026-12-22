<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\AccessGrantDTO;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\UserDTO;

/**
 * Shared principal normalization and matching for object ACL grants and
 * legacy adapter calls. Supports direct user ids, support-group membership and
 * synchronized LDAP/AD directory groups compared by full DN or CN,
 * case-insensitively.
 */
final class AccessPrincipalMatcher
{
    public function matches(AuthContextDTO $ctx, AccessGrantDTO|array $grant): bool
    {
        return $this->matchesUser($ctx->user, $grant);
    }

    public function matchesUser(UserDTO $user, AccessGrantDTO|array $grant): bool
    {
        [$type, $principalId] = $this->principal($grant);
        if ($type === '' || $principalId === '') {
            return false;
        }
        return match ($type) {
            AccessGrantDTO::PRINCIPAL_USER => $principalId === $user->id,
            AccessGrantDTO::PRINCIPAL_GROUP => in_array($principalId, $user->groupIds, true),
            AccessGrantDTO::PRINCIPAL_DIRECTORY_GROUP => $this->directoryGroupMatches($user->directoryGroups, $principalId),
            default => false,
        };
    }

    public function matchesPrincipal(string $principalType, string $principalId, AccessGrantDTO|array $target): bool
    {
        [$targetType, $targetId] = $this->principal($target);
        $principalType = strtolower(trim($principalType));
        $principalId = trim($principalId);
        if ($principalType === '' || $principalId === '' || $targetType === '' || $targetId === '') {
            return false;
        }
        if ($principalType !== $targetType) {
            return false;
        }
        if ($principalType === AccessGrantDTO::PRINCIPAL_DIRECTORY_GROUP) {
            return $this->directoryGroupMatches([$principalId], $targetId);
        }
        return mb_strtolower($principalId) === mb_strtolower($targetId);
    }

    /** @param string[] $userGroups */
    public function directoryGroupMatches(array $userGroups, string $principalId): bool
    {
        $target = mb_strtolower(trim($principalId));
        if ($target === '') {
            return false;
        }
        $targetCn = $this->commonName($principalId);
        foreach ($userGroups as $group) {
            $candidate = mb_strtolower(trim((string) $group));
            if ($candidate === '') {
                continue;
            }
            if ($candidate === $target) {
                return true;
            }
            $candidateCn = $this->commonName((string) $group);
            if ($targetCn !== '' && ($candidateCn === $targetCn || $candidate === $targetCn || $target === $candidateCn)) {
                return true;
            }
        }
        return false;
    }

    public function commonName(string $value): string
    {
        $value = trim($value);
        if (preg_match('/^\s*cn\s*=\s*([^,]+)/i', $value, $matches) === 1) {
            return mb_strtolower(trim(stripslashes(trim($matches[1]))));
        }
        return mb_strtolower($value);
    }

    /**
     * Normalize principal entries from array rows or DTOs, dropping invalid
     * types/blank principals/roles and duplicate principal+role pairs.
     *
     * @param iterable<AccessGrantDTO|array<string,mixed>> $entries
     * @return array<int, array{principalType:string,principalId:string,role:string}>
     */
    public function normalizeEntries(iterable $entries): array
    {
        $out = [];
        $seen = [];
        foreach ($entries as $entry) {
            $row = $entry instanceof AccessGrantDTO ? [
                'principalType' => $entry->principalType,
                'principalId' => $entry->principalId,
                'role' => $entry->role,
            ] : (is_array($entry) ? $entry : []);
            $type = strtolower(trim((string) ($row['principalType'] ?? '')));
            $principalId = trim((string) ($row['principalId'] ?? ''));
            $role = trim((string) ($row['role'] ?? ''));
            if (!in_array($type, AccessGrantDTO::PRINCIPAL_TYPES, true) || $principalId === '' || $role === '') {
                continue;
            }
            $key = $type . '|' . mb_strtolower($principalId) . '|' . $role;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = [
                'principalType' => $type,
                'principalId' => $principalId,
                'role' => $role,
            ];
        }
        return $out;
    }

    /** @return array{0:string,1:string} */
    private function principal(AccessGrantDTO|array $grant): array
    {
        if ($grant instanceof AccessGrantDTO) {
            return [$grant->principalType, $grant->principalId];
        }
        return [
            strtolower(trim((string) ($grant['principalType'] ?? ''))),
            trim((string) ($grant['principalId'] ?? '')),
        ];
    }
}
