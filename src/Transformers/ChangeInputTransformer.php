<?php

declare(strict_types=1);

namespace TinyTickets\Transformers;

use TinyTickets\Support\Input;

/**
 * Whitelists and lightly normalises untrusted change request payloads.
 * Business validation (enums, schedule order, CI existence, plans) happens in
 * ChangeService so create and update share the same checks.
 */
final class ChangeInputTransformer
{
    private const STRING_KEYS = [
        'title', 'description', 'reason', 'type', 'risk', 'impact', 'category',
        'plannedStart', 'plannedEnd', 'implementationPlan', 'rollbackPlan', 'testPlan',
        'customerOrganisationId', 'contractId',
    ];

    /** @return array<string, mixed> */
    public function createRaw(array $input): array
    {
        $raw = [];
        foreach (self::STRING_KEYS as $key) {
            $raw[$key] = Input::str($input, $key, '') ?? '';
        }
        $raw['type'] = $raw['type'] !== '' ? $raw['type'] : 'normal';
        $raw['risk'] = $raw['risk'] !== '' ? $raw['risk'] : 'medium';
        $raw['impact'] = $raw['impact'] !== '' ? $raw['impact'] : 'medium';
        $raw['category'] = $raw['category'] !== '' ? $raw['category'] : 'other';
        $raw['assetIds'] = Input::stringList($input['assetIds'] ?? []);
        return $raw;
    }

    /** @return array<string, mixed> */
    public function patchRaw(array $input): array
    {
        $changes = [];
        foreach (self::STRING_KEYS as $key) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            if ($value === null) {
                $changes[$key] = null;
            } elseif (is_string($value) || is_int($value) || is_float($value)) {
                $changes[$key] = trim((string) $value);
            } else {
                $changes[$key] = $value;
            }
        }
        if (array_key_exists('assetIds', $input)) {
            $changes['assetIds'] = Input::stringList($input['assetIds']);
        }
        return $changes;
    }
}
