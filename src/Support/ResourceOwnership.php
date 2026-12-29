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
        if (isset($resource['ownerId']) && is_scalar($resource['ownerId']) && trim((string) $resource['ownerId']) !== '') {
            return trim((string) $resource['ownerId']);
        }
        return null;
    }

    /** @param array<string,mixed> $resource */
    public static function ownerTeamId(array $resource): ?string
    {
        if (isset($resource['ownerTeamId']) && is_scalar($resource['ownerTeamId']) && trim((string) $resource['ownerTeamId']) !== '') {
            return trim((string) $resource['ownerTeamId']);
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
     * Normalize canonical sharedWith team consumption grants. Supports plain
     * team ids and objects with teamId plus capabilities ceilings.
     *
     * @param array<string,mixed> $resource
     * @return array<int,array{teamId:string,capabilities:string[]}>
     */
    public static function shareEntries(array $resource): array
    {
        if (!array_key_exists('sharedWith', $resource) || !is_array($resource['sharedWith'])) {
            return [];
        }
        $entries = [];
        self::collectEntries($resource['sharedWith'], $entries);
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
            $teamId = isset($item['teamId']) && is_scalar($item['teamId']) && trim((string) $item['teamId']) !== ''
                ? trim((string) $item['teamId'])
                : '';
            if ($teamId !== '') {
                $caps = [];
                foreach (is_array($item['capabilities'] ?? null) ? $item['capabilities'] : [] as $cap) {
                    if (is_scalar($cap) && trim((string) $cap) !== '') {
                        $caps[] = trim((string) $cap);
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
