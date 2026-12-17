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
        'ownerId', 'supportGroupId', 'location', 'country', 'serviceHours', 'availabilityTarget',
        'vendor', 'version', 'licenseType', 'licenseExpiry',
        'hostname', 'ipAddress', 'operatingSystem', 'model', 'serialNumber', 'assetTag',
        'goLiveDate', 'endOfSupportDate', 'reviewDate', 'notes',
        'category', 'refreshDate', 'vendorSupportEndDate', 'complianceStatus',
        'complianceExpiry', 'lastVerifiedAt', 'roomId', 'rackId', 'networkId',
        'customerOrganisationId', 'siteId', 'contractId',
    ];
    private const INT_KEYS = ['rackCapacity', 'rackCapacityU', 'heightU', 'rackPositionU', 'powerDrawWatts', 'portCount'];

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
        foreach (self::INT_KEYS as $key) {
            $raw[$key] = array_key_exists($key, $input) ? $input[$key] : null;
        }
        $raw['dependsOnIds'] = self::normalizeList($input['dependsOnIds'] ?? []);
        $raw['networkInterfaces'] = self::normalizeJsonArray($input['networkInterfaces'] ?? []);
        $raw['customFields'] = self::normalizeJsonObject($input['customFields'] ?? []);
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
        foreach (array_merge(['licenseCount'], self::INT_KEYS) as $key) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            if ($value === null || (is_string($value) && trim($value) === '')) {
                $changes[$key] = null;
            } elseif (is_int($value)) {
                $changes[$key] = $value;
            } elseif (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
                $changes[$key] = (int) trim($value);
            } else {
                $changes[$key] = $value; // Invalid; reported by validation.
            }
        }
        if (array_key_exists('dependsOnIds', $input)) {
            $changes['dependsOnIds'] = self::normalizeList($input['dependsOnIds']);
        }
        if (array_key_exists('networkInterfaces', $input)) {
            $changes['networkInterfaces'] = self::normalizeJsonArray($input['networkInterfaces']);
        }
        if (array_key_exists('customFields', $input)) {
            $changes['customFields'] = self::normalizeJsonObject($input['customFields']);
        }
        return $changes;
    }

    /** @return string[] */
    private static function normalizeList(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $raw = $decoded;
            } else {
                $raw = preg_split('/[\s,]+/', trim($raw)) ?: [];
            }
        }
        $out = [];
        if (is_array($raw)) {
            foreach ($raw as $value) {
                if (is_string($value) && trim($value) !== '' && !in_array(trim($value), $out, true)) {
                    $out[] = trim($value);
                }
            }
        }
        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private static function normalizeJsonArray(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        return is_array($raw) ? array_values(array_filter($raw, 'is_array')) : [];
    }

    /** @return array<string, mixed> */
    private static function normalizeJsonObject(mixed $raw): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        return is_array($raw) ? $raw : [];
    }
}
