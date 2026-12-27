<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Core\HttpException;
use TinyTickets\Support\Dates;

/**
 * Shared Skywriter provider contract helpers. The provider API is one evolving
 * v1 contract before an explicit end-user release: capabilities advertise a
 * single exact contract identifier and bounded feature set, with hard failure
 * on mismatch rather than compatibility routing or fallback.
 */
final class SkywriterProviderContract
{
    public const API_VERSION = 'v1';
    public const PROVIDER_API_VERSION = 'v1-2026.12';
    public const MAX_SUPPORTED_FEATURES = 32;

    public const FEATURE_PLANS = 'plans';
    public const FEATURE_SITE_CELLS = 'site_cells';
    public const FEATURE_FENCING = 'fencing';
    public const FEATURE_LIVE_MIGRATION = 'live_migration';
    public const FEATURE_SELF_HEALING = 'self_healing';
    public const FEATURE_ROLLING_UPGRADES = 'rolling_upgrades';
    public const FEATURE_BACKUP_DR = 'backup_dr';
    public const FEATURE_OBSERVABILITY = 'observability';
    public const FEATURE_BILLING_SHOWBACK = 'billing_showback';
    public const FEATURE_CMDB_CORRELATION = 'cmdb_correlation';
    public const FEATURE_GUEST_IMAGES = 'guest_images';

    /** @var string[] */
    public const FEATURES = [
        self::FEATURE_PLANS,
        self::FEATURE_SITE_CELLS,
        self::FEATURE_FENCING,
        self::FEATURE_LIVE_MIGRATION,
        self::FEATURE_SELF_HEALING,
        self::FEATURE_ROLLING_UPGRADES,
        self::FEATURE_BACKUP_DR,
        self::FEATURE_OBSERVABILITY,
        self::FEATURE_BILLING_SHOWBACK,
        self::FEATURE_CMDB_CORRELATION,
        self::FEATURE_GUEST_IMAGES,
    ];

    /** @var string[] */
    public const SIMULATION_MODES = ['fail', 'offline', 'stale_epoch', 'stale_generation', 'timeout', 'precheck_fail', 'capacity_shortage', 'health_fail', 'rollback_fail', 'replica_lag', 'restore_corrupt', 'restore_missing', 'drill_fail', 'failover_fencing_reject'];

    public const HEADER_CONTRACT_VERSION = 'X-Skywriter-Contract-Version';
    public const HEADER_CORRELATION_ID = 'X-Correlation-Id';
    public const HEADER_IDEMPOTENCY_KEY = 'X-Idempotency-Key';
    public const HEADER_LEADER_EPOCH = 'X-Skywriter-Leader-Epoch';
    public const HEADER_FENCING_TOKEN = 'X-Skywriter-Fencing-Token';

    /** Canonical JSON for signed site desired snapshots (sorted object keys, list order preserved). */
    public static function canonicalJson(mixed $value): string
    {
        return json_encode(self::canonicalize($value), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /** SHA-256 digest of a canonical site snapshot manifest. */
    public static function snapshotDigest(array $manifest): string
    {
        return hash('sha256', self::canonicalJson($manifest));
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return (is_bool($value) || is_int($value) || is_float($value) || is_string($value) || $value === null) ? $value : null;
        }
        if (array_is_list($value)) {
            return array_map(static fn (mixed $entry): mixed => self::canonicalize($entry), $value);
        }
        ksort($value, SORT_STRING);
        $out = [];
        foreach ($value as $key => $entry) {
            $out[(string) $key] = self::canonicalize($entry);
        }
        return $out;
    }

    /**
     * Validate a provider capabilities payload against the current contract.
     *
     * @param array<string, mixed> $capabilities
     * @return array<string, mixed>
     */
    public static function assertCompatible(array $capabilities): array
    {
        $received = is_string($capabilities['providerApiVersion'] ?? null)
            ? trim((string) $capabilities['providerApiVersion'])
            : '';
        $apiVersion = is_string($capabilities['apiVersion'] ?? null)
            ? trim((string) $capabilities['apiVersion'])
            : '';
        if ($received !== self::PROVIDER_API_VERSION || ($apiVersion !== '' && $apiVersion !== self::API_VERSION)) {
            throw new HttpException(
                502,
                'provider_version_incompatible',
                'The Skywriter provider contract is not compatible with this core.',
                [
                    'expected' => self::PROVIDER_API_VERSION,
                    'received' => $received,
                    'apiVersion' => $apiVersion,
                ]
            );
        }
        if (!array_key_exists('supportedFeatures', $capabilities)) {
            throw new HttpException(
                502,
                'provider_invalid_response',
                'The Skywriter provider capabilities response is missing supportedFeatures.',
                ['providerApiVersion' => $received]
            );
        }
        $rawFeatures = $capabilities['supportedFeatures'];
        if (!is_array($rawFeatures) || !array_is_list($rawFeatures)) {
            throw new HttpException(
                502,
                'provider_invalid_response',
                'The Skywriter provider returned an invalid supportedFeatures list.',
                ['providerApiVersion' => $received]
            );
        }
        $features = [];
        foreach ($rawFeatures as $feature) {
            if (!is_string($feature) || preg_match('/^[a-z][a-z0-9_]{0,63}$/', $feature) !== 1) {
                throw new HttpException(
                    502,
                    'provider_invalid_response',
                    'The Skywriter provider returned an invalid supported feature identifier.',
                    ['providerApiVersion' => $received]
                );
            }
            if (!in_array($feature, $features, true)) {
                $features[] = $feature;
            }
            if (count($features) > self::MAX_SUPPORTED_FEATURES) {
                throw new HttpException(
                    502,
                    'provider_invalid_response',
                    'The Skywriter provider supportedFeatures list exceeds the contract bound.',
                    ['maxFeatures' => self::MAX_SUPPORTED_FEATURES]
                );
            }
        }
        $capabilities['providerApiVersion'] = $received;
        $capabilities['apiVersion'] = self::API_VERSION;
        $capabilities['supportedFeatures'] = $features;
        return $capabilities;
    }

    /** @param array<string, mixed> $capabilities */
    public static function hasFeature(array $capabilities, string $feature): bool
    {
        $capabilities = self::assertCompatible($capabilities);
        return in_array($feature, $capabilities['supportedFeatures'], true);
    }

    /** @param array<string, mixed> $capabilities */
    public static function requireFeature(array $capabilities, string $feature): void
    {
        $capabilities = self::assertCompatible($capabilities);
        if (!in_array($feature, self::FEATURES, true)) {
            throw new HttpException(
                502,
                'provider_feature_unsupported',
                'The required Skywriter provider feature is not part of the current contract.',
                [
                    'feature' => $feature,
                    'supportedFeatures' => $capabilities['supportedFeatures'],
                    'providerApiVersion' => $capabilities['providerApiVersion'],
                ]
            );
        }
        if (!in_array($feature, $capabilities['supportedFeatures'], true)) {
            throw new HttpException(
                502,
                'provider_feature_unsupported',
                'The Skywriter provider does not support the required feature: ' . $feature,
                [
                    'feature' => $feature,
                    'supportedFeatures' => $capabilities['supportedFeatures'],
                    'providerApiVersion' => $capabilities['providerApiVersion'],
                ]
            );
        }
    }

    /**
     * Build a bounded M2 provider request envelope for later slices.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function requestEnvelope(array $payload, array $context = []): array
    {
        $envelope = [
            'contractVersion' => self::PROVIDER_API_VERSION,
            'requestId' => self::identifier($context['requestId'] ?? '', 'swreq_'),
            'correlationId' => self::identifier($context['correlationId'] ?? '', 'corr_'),
            'requestedAt' => Dates::now(),
        ];
        $idempotencyKey = trim((string) ($context['idempotencyKey'] ?? ''));
        if ($idempotencyKey !== '') {
            $envelope['idempotencyKey'] = mb_substr($idempotencyKey, 0, 200);
        }
        if (array_key_exists('leaderEpoch', $context) && $context['leaderEpoch'] !== null && $context['leaderEpoch'] !== '') {
            $envelope['leaderEpoch'] = self::normaliseLeaderEpoch($context['leaderEpoch']);
        }
        if (array_key_exists('fencingToken', $context) && trim((string) $context['fencingToken']) !== '') {
            $envelope['fencingToken'] = self::normaliseFencingToken($context['fencingToken']);
        }
        $envelope['payload'] = $payload;
        return $envelope;
    }

    /**
     * Build a bounded M2 provider response envelope for later slices.
     *
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function responseEnvelope(array $payload, array $context = []): array
    {
        $envelope = [
            'contractVersion' => self::PROVIDER_API_VERSION,
            'correlationId' => self::identifier($context['correlationId'] ?? '', 'corr_'),
            'receivedAt' => Dates::now(),
        ];
        $requestId = trim((string) ($context['requestId'] ?? ''));
        if ($requestId !== '') {
            $envelope['requestId'] = mb_substr($requestId, 0, 120);
        }
        $envelope['payload'] = $payload;
        return $envelope;
    }

    /**
     * Build request options for ProviderHttpExecutor from M2 metadata.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function headerOptions(array $context): array
    {
        $options = [];
        $correlationId = trim((string) ($context['correlationId'] ?? ''));
        if ($correlationId !== '') {
            $options['correlationId'] = mb_substr($correlationId, 0, 120);
        }
        $idempotencyKey = trim((string) ($context['idempotencyKey'] ?? ''));
        if ($idempotencyKey !== '') {
            $options['idempotencyKey'] = mb_substr($idempotencyKey, 0, 200);
        }
        if (array_key_exists('leaderEpoch', $context) && $context['leaderEpoch'] !== null && $context['leaderEpoch'] !== '') {
            $options['leaderEpoch'] = self::normaliseLeaderEpoch($context['leaderEpoch']);
        }
        if (array_key_exists('fencingToken', $context) && trim((string) $context['fencingToken']) !== '') {
            $options['fencingToken'] = self::normaliseFencingToken($context['fencingToken']);
        }
        return $options;
    }

    /**
     * Build explicit Skywriter headers for a request context.
     *
     * @param array<string, mixed> $context
     * @return string[]
     */
    public static function headers(array $context = []): array
    {
        $headers = [self::HEADER_CONTRACT_VERSION . ': ' . self::PROVIDER_API_VERSION];
        $correlationId = trim((string) ($context['correlationId'] ?? ''));
        if ($correlationId !== '') {
            $headers[] = self::HEADER_CORRELATION_ID . ': ' . mb_substr($correlationId, 0, 120);
        }
        $idempotencyKey = trim((string) ($context['idempotencyKey'] ?? ''));
        if ($idempotencyKey !== '') {
            $headers[] = self::HEADER_IDEMPOTENCY_KEY . ': ' . mb_substr($idempotencyKey, 0, 200);
        }
        if (array_key_exists('leaderEpoch', $context) && $context['leaderEpoch'] !== null && $context['leaderEpoch'] !== '') {
            $headers[] = self::HEADER_LEADER_EPOCH . ': ' . (string) self::normaliseLeaderEpoch($context['leaderEpoch']);
        }
        if (array_key_exists('fencingToken', $context) && trim((string) $context['fencingToken']) !== '') {
            $headers[] = self::HEADER_FENCING_TOKEN . ': ' . self::normaliseFencingToken($context['fencingToken']);
        }
        return $headers;
    }

    /** Deterministic opaque fencing token for a control-plane leader epoch. */
    public static function fencingTokenFor(int $leaderEpoch, string $clusterId = 'skywriter-control'): string
    {
        $cluster = strtolower(trim($clusterId)) ?: 'skywriter-control';
        return 'swf_' . substr(hash('sha256', $cluster . '|' . max(0, $leaderEpoch)), 0, 32);
    }

    public static function normaliseFencingToken(mixed $value): string
    {
        $token = is_scalar($value) ? trim((string) $value) : '';
        if ($token === '' || strlen($token) > 120 || preg_match('/^[A-Za-z0-9._:-]+$/', $token) !== 1) {
            throw HttpException::validation(['fencingToken' => 'Fencing token must be 1 to 120 safe characters.']);
        }
        return $token;
    }

    public static function normaliseLeaderEpoch(mixed $value): int
    {
        if (is_int($value) && $value >= 0) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\d{1,18}$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        throw HttpException::validation(['leaderEpoch' => 'Leader epoch must be a non-negative integer.']);
    }

    private static function identifier(mixed $value, string $prefix): string
    {
        $text = trim((string) (is_scalar($value) ? $value : ''));
        if ($text !== '' && preg_match('/^[A-Za-z0-9._:-]{1,120}$/', $text) === 1) {
            return $text;
        }
        return $prefix . bin2hex(random_bytes(8));
    }
}
