<?php

declare(strict_types=1);

namespace TinyTickets\Transformers;

use TinyTickets\Support\Input;

/**
 * Whitelists and lightly normalises untrusted asset payloads. Business
 * validation (enums, dates, uniqueness, ownership rules) happens in
 * AssetService so that create and update share exactly the same checks.
 */
final class AssetInputTransformer
{
    private const STRING_KEYS = [
        'name', 'type', 'description', 'lifecycleStatus', 'criticality', 'environment',
        'ownerId', 'supportGroupId', 'location', 'serviceHours', 'availabilityTarget',
        'vendor', 'version', 'licenseType', 'licenseExpiry',
        'hostname', 'ipAddress', 'operatingSystem', 'model', 'serialNumber', 'assetTag',
        'goLiveDate', 'endOfSupportDate', 'reviewDate', 'notes',
    ];

    public function createRaw(array $input): array
    {
        $raw = [];
        foreach (self::STRING_KEYS as $key) {
            $raw[$key] = Input::str($input, $key, '') ?? '';
        }
        $raw['type'] = ($raw['type'] !== '') ? $raw['type'] : 'service';
        $raw['lifecycleStatus'] = ($raw['lifecycleStatus'] !== '') ? $raw['lifecycleStatus'] : 'active';
        $raw['criticality'] = ($raw['criticality'] !== '') ? $raw['criticality'] : 'medium';
        $raw['environment'] = ($raw['environment'] !== '') ? $raw['environment'] : 'production';
        $raw['licenseCount'] = array_key_exists('licenseCount', $input) ? $input['licenseCount'] : null;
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
                $changes[$key] = $value; // Invalid type; AssetService reports it.
            }
        }
        if (array_key_exists('licenseCount', $input)) {
            $value = $input['licenseCount'];
            if ($value === null || (is_string($value) && trim($value) === '')) {
                $changes['licenseCount'] = null;
            } elseif (is_int($value)) {
                $changes['licenseCount'] = $value;
            } elseif (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
                $changes['licenseCount'] = (int) trim($value);
            } else {
                $changes['licenseCount'] = $value; // Invalid; reported by validation.
            }
        }
        return $changes;
    }
}
