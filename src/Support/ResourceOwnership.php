<?php

declare(strict_types=1);

namespace TinyTickets\Support;

/**
 * Universal ownership/share metadata convention for canonical resource
 * records: ownerId, ownerTeamId and sharedWith consumption grants with optional
 * capability ceilings. Parsing is pure so resolvers and query helpers share one
 * contract.
 */
final class ResourceOwnership
{
    public const OWNER_FIELD = 'ownerId';
    public const OWNER_TEAM_FIELD = 'ownerTeamId';
    public const SHARED_WITH_FIELD = 'sharedWith';

    /** @param array<string,mixed> $resource */
    public static function ownerId(array $resource): ?string
    {
        foreach (['ownerId', 'owner_id'] as $key) {
            if (isset($resource[$key]) && is_scalar($resource[$key]) && trim((string) $resource[$key]) !== '') {
                return trim((string) $resource[$key]);
            }
        }
        return null;
    }

    /** @param array<string,mixed> $resource */
    public static function ownerTeamId(array $resource): ?string
    {
        foreach (['ownerTeamId', 'owner_team_id'] as $key) {
            if (isset($resource[$key]) && is_scalar($resource[$key]) && trim((string) $resource[$key]) !== '') {
                return trim((string) $resource[$key]);
            }
        }
        return null;
    }

    /**
     * Shared/consuming team ids on a resource; filters by capability ceiling
     * only when a capability is supplied.
     *
     * @param array<string,mixed> $resource
     * @return string[]
     */
    public static function sharedTeams(array $resource, ?string $capability = null): array
    {
        $entries = self::shareEntries($resource);
        $out = [];
        foreach ($entries as $entry) {
            if ($capability !== null && $capability !== '' && !self::ceilingAllows($entry['capabilities'], $capability)) {
                continue;
            }
            if (!in_array($entry['teamId'], $out, true)) {
                $out[] = $entry['teamId'];
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    /** @param array<string,mixed> $resource */
    public static function shareAllows(array $resource, string $teamId, ?string $capability = null): bool
    {
        if ($teamId === '') {
            return false;
        }
        $entries = self::shareEntries($resource);
        foreach ($entries as $entry) {
            if ($entry['teamId'] !== $teamId) {
                continue;
            }
            if ($capability === null || $capability === '' || self::ceilingAllows($entry['capabilities'], $capability)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Normalize share metadata from sharedWith/sharedWithTeams/consumingTeamIds.
     * Supports plain team ids and objects with teamId/id/groupId plus
     * capabilities/allowedCapabilities/actions capability ceilings.
     *
     * @param array<string,mixed> $resource
     * @return array<int,array{teamId:string,capabilities:string[]}>
     */
    public static function shareEntries(array $resource): array
    {
        $entries = [];
        foreach (['sharedWith', 'sharedWithTeams', 'sharedWithTeamIds', 'shared_team_ids', 'consumingTeamIds', 'consumingTeams'] as $key) {
            if (!array_key_exists($key, $resource) || !is_array($resource[$key])) {
                continue;
            }
            self::collectEntries($resource[$key], $entries);
        }
        return $entries;
    }

    /** @param array<mixed> $raw @param array<int,array{teamId:string,capabilities:string[]}> $entries */
    private static function collectEntries(array $raw, array &$entries): void
    {
        foreach ($raw as $item) {
            if (is_string($item) || is_int($item)) {
                $id = trim((string) $item);
                if ($id !== '') {
                    $entries[] = ['teamId' => $id, 'capabilities' => []];
                }
                continue;
            }
            if (!is_array($item)) {
                continue;
            }
            $teamId = '';
            foreach (['teamId', 'id', 'groupId', 'team'] as $key) {
                if (isset($item[$key]) && is_scalar($item[$key]) && trim((string) $item[$key]) !== '') {
                    $teamId = trim((string) $item[$key]);
                    break;
                }
            }
            if ($teamId !== '') {
                $caps = [];
                foreach (['capabilities', 'allowedCapabilities', 'actions', 'capabilityCeilings'] as $capKey) {
                    if (!isset($item[$capKey])) {
                        continue;
                    }
                    $values = is_array($item[$capKey]) ? $item[$capKey] : [$item[$capKey]];
                    foreach ($values as $cap) {
                        if (is_scalar($cap) && trim((string) $cap) !== '') {
                            $caps[] = trim((string) $cap);
                        }
                    }
                }
                $entries[] = ['teamId' => $teamId, 'capabilities' => array_values(array_unique($caps))];
                continue;
            }
            self::collectEntries($item, $entries);
        }
    }

    /** @param string[] $ceiling */
    private static function ceilingAllows(array $ceiling, string $capability): bool
    {
        if ($ceiling === []) {
            return true;
        }
        return in_array('*', $ceiling, true) || in_array($capability, $ceiling, true);
    }
}
