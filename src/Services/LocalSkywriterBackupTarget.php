<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterBackupTargetInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Support\Dates;

/**
 * Deterministic in-memory backup/object-store adapter for tests and local
 * demos. It performs no network, filesystem or cloud calls and stores only
 * safe restore-point metadata; real multi-cloud adapters live in external
 * Skywriter services and own credentials/transport/immutability enforcement.
 */
final class LocalSkywriterBackupTarget implements SkywriterBackupTargetInterface
{
    /** @var array<string, array<string, mixed>> externalId => internal metadata */
    private array $restorePoints = [];

    private const ALLOWED_KEYS = [
        'secretRefId' => true,
        'encryptionKeyRef' => true,
    ];

    public function providerId(): string
    {
        return 'local_mock';
    }

    public function capabilities(): array
    {
        return [
            'provider' => 'local_mock',
            'apiVersion' => SkywriterProviderContract::API_VERSION,
            'providerApiVersion' => SkywriterProviderContract::PROVIDER_API_VERSION,
            'protocolVersion' => 1,
            'targetKinds' => ['object_store', 's3_compatible', 'backup', 'tape', 'offsite'],
            'operations' => ['create_restore_point', 'describe_restore_point', 'verify_restore_point', 'delete_restore_point', 'restore_to_staging', 'export_restore_point'],
            'immutable' => true,
            'retention' => true,
            'offsite' => true,
            'stagingRestore' => true,
            'metadataOnly' => true,
            'secretFree' => true,
            'deterministic' => true,
            'externalDependency' => false,
            'provenance' => [
                'contract' => 'SkywriterBackupTargetInterface',
                'purpose' => 'External backup/object-store adapter contract; never called by core request paths.',
            ],
            'limits' => [
                'maxRetentionDays' => 3650,
                'maxMetadataBytes' => 16384,
                'maxResourceTypes' => 16,
            ],
        ];
    }

    public function health(): array
    {
        return [
            'status' => 'ok',
            'provider' => 'local_mock',
            'providerApiVersion' => SkywriterProviderContract::PROVIDER_API_VERSION,
            'checkedAt' => Dates::now(),
            'message' => 'Deterministic local backup target is ready.',
        ];
    }

    public function createRestorePoint(array $request): array
    {
        $this->rejectSecretInput($request);
        $errors = [];
        $tenantId = $this->safeId($request['tenantId'] ?? '', 'tenantId', $errors, true);
        $siteId = $this->safeId($request['siteId'] ?? '', 'siteId', $errors, true);
        $backupPolicyId = $this->safeId($request['backupPolicyId'] ?? '', 'backupPolicyId', $errors, false);
        $destinationProvider = $this->safeId($request['destinationProvider'] ?? 'local_mock', 'destinationProvider', $errors, false);
        $destinationRef = $this->safeLocator($request['destinationRef'] ?? '', 'destinationRef', $errors);
        $secretRefId = $this->safeId($request['secretRefId'] ?? '', 'secretRefId', $errors, true);
        $encryptionKeyRef = $this->safeId($request['encryptionKeyRef'] ?? '', 'encryptionKeyRef', $errors, true);
        $retentionDays = $request['retentionDays'] ?? 14;
        if (!is_int($retentionDays) && !(is_string($retentionDays) && preg_match('/^\d+$/', $retentionDays) === 1)) {
            $errors['retentionDays'] = 'Retention days must be a whole number between 1 and 3650.';
            $retentionDays = 14;
        }
        $retentionDays = (int) $retentionDays;
        if ($retentionDays < 1 || $retentionDays > 3650) {
            $errors['retentionDays'] = 'Retention days must be a whole number between 1 and 3650.';
        }
        $desiredGeneration = $request['desiredGeneration'] ?? 1;
        if (!is_int($desiredGeneration) && !(is_string($desiredGeneration) && preg_match('/^\d+$/', $desiredGeneration) === 1)) {
            $errors['desiredGeneration'] = 'Desired generation must be a positive whole number.';
            $desiredGeneration = 1;
        }
        $desiredGeneration = (int) $desiredGeneration;
        if ($desiredGeneration < 1) {
            $errors['desiredGeneration'] = 'Desired generation must be a positive whole number.';
        }
        $rawTypes = $request['resourceTypes'] ?? [];
        $resourceTypes = [];
        if (!is_array($rawTypes) || $rawTypes === []) {
            $errors['resourceTypes'] = 'Choose at least one backup resource type.';
        } else {
            foreach ($rawTypes as $type) {
                if (!is_string($type) || preg_match('/^[a-z][a-z0-9_]{1,39}$/', $type) !== 1) {
                    $errors['resourceTypes'] = 'Resource types must use valid lowercase identifiers.';
                    break;
                }
                if (!in_array($type, $resourceTypes, true)) {
                    $resourceTypes[] = $type;
                }
            }
            if (count($resourceTypes) > 16) {
                $errors['resourceTypes'] = 'At most 16 backup resource types are supported.';
            }
        }
        $immutable = array_key_exists('immutable', $request) ? $this->boolValue($request['immutable'], true) : true;
        $offsite = array_key_exists('offsite', $request) ? $this->boolValue($request['offsite'], false) : false;
        $simulate = strtolower(trim((string) ($request['simulate'] ?? '')));
        if ($simulate !== '' && !in_array($simulate, ['restore_corrupt', 'restore_missing'], true)) {
            $errors['simulate'] = 'Select a supported backup target simulation mode.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $base = [
            'tenantId' => $tenantId,
            'siteId' => $siteId,
            'backupPolicyId' => $backupPolicyId,
            'resourceTypes' => array_values($resourceTypes),
            'desiredGeneration' => $desiredGeneration,
            'retentionDays' => $retentionDays,
            'destinationProvider' => $destinationProvider,
            'destinationRef' => $destinationRef,
            'secretRefId' => $secretRefId,
            'encryptionKeyRef' => $encryptionKeyRef,
            'immutable' => $immutable,
            'offsite' => $offsite,
        ];
        $baseCanonical = SkywriterProviderContract::canonicalJson($base);
        $checksum = hash('sha256', $baseCanonical);
        $externalId = 'swrp_mock_' . substr($checksum, 0, 20);
        if ($simulate === 'restore_missing') {
            return [
                'targetProvider' => $this->providerId(),
                'externalId' => '',
                'manifestChecksum' => '',
                'sizeBytes' => 0,
                'manifest' => [],
                'status' => 'failed',
                'verificationStatus' => 'missing',
                'verifiedAt' => '',
                'generatedAt' => $now,
                'expiresAt' => Dates::addSeconds($now, $retentionDays * 86400),
                'immutable' => $immutable,
                'offsite' => $offsite,
                'retentionDays' => $retentionDays,
                'destinationProvider' => $destinationProvider,
                'destinationRef' => $destinationRef,
                'secretRefId' => $secretRefId,
                'encryptionKeyRef' => $encryptionKeyRef,
                'error' => 'The backup target reported the restore point metadata as missing.',
            ];
        }
        if ($simulate === 'restore_corrupt') {
            return [
                'targetProvider' => $this->providerId(),
                'externalId' => $externalId,
                'manifestChecksum' => hash('sha256', 'corrupt:' . $checksum),
                'sizeBytes' => 1048576,
                'manifest' => $this->manifestFor($externalId, $tenantId, $siteId, $backupPolicyId, $resourceTypes, $retentionDays, $immutable, $offsite, $destinationProvider, $destinationRef, $now),
                'status' => 'failed',
                'verificationStatus' => 'corrupt',
                'verifiedAt' => '',
                'generatedAt' => $now,
                'expiresAt' => Dates::addSeconds($now, $retentionDays * 86400),
                'immutable' => $immutable,
                'offsite' => $offsite,
                'retentionDays' => $retentionDays,
                'destinationProvider' => $destinationProvider,
                'destinationRef' => $destinationRef,
                'secretRefId' => $secretRefId,
                'encryptionKeyRef' => $encryptionKeyRef,
                'error' => 'The backup target reported a corrupt restore-point checksum.',
            ];
        }
        $manifest = $this->manifestFor($externalId, $tenantId, $siteId, $backupPolicyId, $resourceTypes, $retentionDays, $immutable, $offsite, $destinationProvider, $destinationRef, $now);
        $record = [
            'targetProvider' => $this->providerId(),
            'externalId' => $externalId,
            'manifestChecksum' => $checksum,
            'sizeBytes' => 1048576,
            'manifest' => $manifest,
            'status' => 'succeeded',
            'verificationStatus' => 'unverified',
            'verifiedAt' => '',
            'generatedAt' => $now,
            'expiresAt' => Dates::addSeconds($now, $retentionDays * 86400),
            'immutable' => $immutable,
            'offsite' => $offsite,
            'retentionDays' => $retentionDays,
            'destinationProvider' => $destinationProvider,
            'destinationRef' => $destinationRef,
            'secretRefId' => $secretRefId,
            'encryptionKeyRef' => $encryptionKeyRef,
            'error' => '',
            '_checksumBase' => $baseCanonical,
        ];
        $this->restorePoints[$externalId] = $record;
        return $this->view($record);
    }

    public function describeRestorePoint(array $request): array
    {
        $this->rejectSecretInput($request);
        $errors = [];
        $externalId = $this->safeId($request['externalId'] ?? '', 'externalId', $errors, false);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if (!isset($this->restorePoints[$externalId])) {
            return $this->missingView($externalId);
        }
        $record = $this->restorePoints[$externalId];
        if (strtotime((string) $record['expiresAt']) !== false && strtotime((string) $record['expiresAt']) <= time()) {
            $view = $this->view($record);
            $view['status'] = 'expired';
            $view['verificationStatus'] = 'expired';
            return $view;
        }
        return $this->view($record);
    }

    public function verifyRestorePoint(array $request): array
    {
        $this->rejectSecretInput($request);
        $errors = [];
        $externalId = $this->safeId($request['externalId'] ?? '', 'externalId', $errors, false);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if (!isset($this->restorePoints[$externalId])) {
            return [
                'targetProvider' => $this->providerId(),
                'externalId' => $externalId,
                'found' => false,
                'verified' => false,
                'checksumMatches' => false,
                'verificationStatus' => 'missing',
                'checks' => ['metadata'],
                'verifiedAt' => '',
                'manifestChecksum' => '',
                'error' => 'The restore point metadata was not found.',
            ];
        }
        $record = $this->restorePoints[$externalId];
        $now = Dates::now();
        $expected = hash('sha256', (string) $record['_checksumBase']);
        $tampered = (string) $record['manifestChecksum'] !== $expected;
        $simulate = strtolower(trim((string) ($request['simulate'] ?? '')));
        if ($simulate !== '' && !in_array($simulate, ['restore_corrupt'], true)) {
            throw HttpException::validation(['simulate' => 'Select a supported backup target verification simulation.']);
        }
        if ($tampered || $simulate === 'restore_corrupt') {
            $record['status'] = 'failed';
            $record['verificationStatus'] = 'corrupt';
            $record['verifiedAt'] = '';
            $record['error'] = 'Restore-point checksum verification failed.';
            $this->restorePoints[$externalId] = $record;
            return [
                'targetProvider' => $this->providerId(),
                'externalId' => $externalId,
                'found' => true,
                'verified' => false,
                'checksumMatches' => false,
                'verificationStatus' => 'corrupt',
                'checks' => ['checksum', 'manifest'],
                'verifiedAt' => '',
                'manifestChecksum' => (string) $record['manifestChecksum'],
                'error' => 'Restore-point checksum verification failed.',
            ];
        }
        $record['status'] = 'succeeded';
        $record['verificationStatus'] = 'verified';
        $record['verifiedAt'] = $now;
        $record['error'] = '';
        $this->restorePoints[$externalId] = $record;
        return [
            'targetProvider' => $this->providerId(),
            'externalId' => $externalId,
            'found' => true,
            'verified' => true,
            'checksumMatches' => true,
            'verificationStatus' => 'verified',
            'checks' => ['checksum', 'manifest'],
            'verifiedAt' => $now,
            'manifestChecksum' => (string) $record['manifestChecksum'],
            'error' => '',
        ];
    }

    public function deleteRestorePoint(array $request): array
    {
        $this->rejectSecretInput($request);
        $errors = [];
        $externalId = $this->safeId($request['externalId'] ?? '', 'externalId', $errors, false);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if (!isset($this->restorePoints[$externalId])) {
            return ['targetProvider' => $this->providerId(), 'externalId' => $externalId, 'found' => false, 'deleted' => false, 'immutabilityOverride' => false, 'error' => 'Restore point metadata was not found.'];
        }
        $record = $this->restorePoints[$externalId];
        $expired = strtotime((string) $record['expiresAt']) !== false && strtotime((string) $record['expiresAt']) <= time();
        $force = array_key_exists('force', $request) ? $this->boolValue($request['force'], false) : false;
        if (($record['immutable'] ?? true) === true && !$expired && !$force) {
            throw HttpException::conflict('Immutable restore point metadata cannot be deleted before expiry without force.', 'restore_point_immutable', [
                'externalId' => $externalId,
                'expiresAt' => (string) ($record['expiresAt'] ?? ''),
            ]);
        }
        unset($this->restorePoints[$externalId]);
        return [
            'targetProvider' => $this->providerId(),
            'externalId' => $externalId,
            'found' => true,
            'deleted' => true,
            'immutabilityOverride' => ($record['immutable'] ?? true) === true && $force,
            'error' => '',
        ];
    }

    public function restoreToStaging(array $request): array
    {
        $this->rejectSecretInput($request);
        $errors = [];
        $externalId = $this->safeId($request['externalId'] ?? '', 'externalId', $errors, false);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if (!isset($this->restorePoints[$externalId])) {
            throw HttpException::conflict('The restore point metadata was not found.', 'restore_point_missing', ['externalId' => $externalId]);
        }
        $record = $this->restorePoints[$externalId];
        if (($record['verificationStatus'] ?? 'unverified') !== 'verified') {
            throw HttpException::conflict('Verify the restore point before staging a restore.', 'restore_point_unverified', [
                'externalId' => $externalId,
                'verificationStatus' => (string) ($record['verificationStatus'] ?? 'unverified'),
            ]);
        }
        $now = Dates::now();
        return [
            'targetProvider' => $this->providerId(),
            'externalId' => $externalId,
            'staged' => true,
            'stagingRef' => 'mock-stage-' . substr(hash('sha256', $externalId . '|' . $now), 0, 16),
            'manifestChecksum' => (string) $record['manifestChecksum'],
            'checks' => ['checksum', 'manifest'],
            'checksPassed' => true,
            'stagedAt' => $now,
            'stagingExpiresAt' => Dates::addSeconds($now, 3600),
            'exportedManifest' => [
                'schemaVersion' => 1,
                'externalId' => $externalId,
                'manifestChecksum' => (string) $record['manifestChecksum'],
                'manifest' => $record['manifest'],
                'metadataOnly' => true,
                'payloadIncluded' => false,
            ],
            'error' => '',
        ];
    }

    public function exportRestorePoint(array $request): array
    {
        $this->rejectSecretInput($request);
        $errors = [];
        $externalId = $this->safeId($request['externalId'] ?? '', 'externalId', $errors, false);
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        if (!isset($this->restorePoints[$externalId])) {
            throw HttpException::conflict('The restore point metadata was not found.', 'restore_point_missing', ['externalId' => $externalId]);
        }
        $record = $this->restorePoints[$externalId];
        return [
            'targetProvider' => $this->providerId(),
            'externalId' => $externalId,
            'manifestChecksum' => (string) $record['manifestChecksum'],
            'manifest' => $record['manifest'],
            'sizeBytes' => (int) $record['sizeBytes'],
            'status' => (string) $record['status'],
            'verificationStatus' => (string) $record['verificationStatus'],
            'generatedAt' => (string) $record['generatedAt'],
            'expiresAt' => (string) $record['expiresAt'],
            'immutable' => (bool) $record['immutable'],
            'offsite' => (bool) $record['offsite'],
            'retentionDays' => (int) $record['retentionDays'],
            'destinationProvider' => (string) $record['destinationProvider'],
            'destinationRef' => (string) $record['destinationRef'],
            'secretRefId' => (string) $record['secretRefId'],
            'encryptionKeyRef' => (string) $record['encryptionKeyRef'],
            'metadataOnly' => true,
            'payloadIncluded' => false,
        ];
    }

    /** @param array<string, mixed> $record @return array<string, mixed> */
    private function view(array $record): array
    {
        unset($record['_checksumBase']);
        return ['found' => true] + $record;
    }

    /** @return array<string, mixed> */
    private function missingView(string $externalId): array
    {
        return [
            'targetProvider' => $this->providerId(),
            'externalId' => $externalId,
            'found' => false,
            'manifestChecksum' => '',
            'sizeBytes' => 0,
            'manifest' => [],
            'status' => 'missing',
            'verificationStatus' => 'missing',
            'verifiedAt' => '',
            'generatedAt' => '',
            'expiresAt' => '',
            'immutable' => true,
            'offsite' => false,
            'retentionDays' => 0,
            'destinationProvider' => '',
            'destinationRef' => '',
            'secretRefId' => '',
            'encryptionKeyRef' => '',
            'error' => 'The restore point metadata was not found.',
        ];
    }

    /** @param string[] $resourceTypes @return array<string, mixed> */
    private function manifestFor(
        string $externalId,
        string $tenantId,
        string $siteId,
        string $backupPolicyId,
        array $resourceTypes,
        int $retentionDays,
        bool $immutable,
        bool $offsite,
        string $destinationProvider,
        string $destinationRef,
        string $generatedAt,
    ): array {
        return [
            'schemaVersion' => 1,
            'externalId' => $externalId,
            'tenantId' => $tenantId,
            'siteId' => $siteId,
            'backupPolicyId' => $backupPolicyId,
            'resourceTypes' => array_values($resourceTypes),
            'objectKeyPrefix' => 'mock/' . substr($externalId, 9, 12),
            'destinationProvider' => $destinationProvider,
            'destinationRef' => $destinationRef,
            'retentionDays' => $retentionDays,
            'immutable' => $immutable,
            'offsite' => $offsite,
            'generatedAt' => $generatedAt,
        ];
    }

    /** @param array<string, mixed> $errors */
    private function safeId(mixed $raw, string $field, array &$errors, bool $optional): string
    {
        if (!is_scalar($raw)) {
            $errors[$field] = 'Use a safe metadata identifier.';
            return '';
        }
        $value = trim((string) $raw);
        if ($value === '') {
            if (!$optional) {
                $errors[$field] = 'Enter a safe metadata identifier.';
            }
            return '';
        }
        if (strlen($value) > 160 || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]*$/', $value) !== 1) {
            $errors[$field] = 'Use 1 to 160 safe identifier characters (letters, numbers, ., _, :, / or -).';
            return '';
        }
        return $value;
    }

    /** @param array<string, mixed> $errors */
    private function safeLocator(mixed $raw, string $field, array &$errors): string
    {
        if ($raw === null || $raw === '') {
            return '';
        }
        if (!is_scalar($raw)) {
            $errors[$field] = 'Use a safe metadata locator without credentials or query secrets.';
            return '';
        }
        $value = trim((string) $raw);
        if ($value === '') {
            return '';
        }
        if (strlen($value) > 300 || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:\/-]*$/', $value) !== 1) {
            $errors[$field] = 'Use a safe metadata locator (letters, numbers, ., _, :, / or -) of 300 characters or fewer without userinfo.';
        }
        if (str_contains($value, '-----BEGIN') || preg_match('/(?:secret|token|password|passwd|credential|private[_-]?key|api[_-]?key)/i', $value) === 1) {
            $errors['secretValue'] = 'Secret values are not accepted; provide metadata references only.';
        }
        return $value;
    }

    private function boolValue(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value)) {
            return $value !== 0;
        }
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            if (in_array($lower, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($lower, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }
        return $default;
    }

    /** @param array<array-key, mixed> $value */
    private function rejectSecretInput(array $value, int $depth = 0): void
    {
        if ($depth > 6) {
            throw HttpException::validation(['metadata' => 'Backup target metadata is too deeply nested.']);
        }
        foreach ($value as $key => $entry) {
            $name = (string) $key;
            $lower = strtolower($name);
            if (!isset(self::ALLOWED_KEYS[$name]) && preg_match('/(secretvalue|secretkey|password|passwd|privatekey|private_key|passphrase|credential|api_?key|access_?key|session_?token|auth_?token)/', $lower) === 1) {
                throw HttpException::validation(['secretValue' => 'Secret values are not accepted; provide metadata references only.']);
            }
            if (is_array($entry)) {
                $this->rejectSecretInput($entry, $depth + 1);
            } elseif (is_string($entry) && preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $entry) === 1) {
                throw HttpException::validation(['secretValue' => 'Secret values are not accepted; provide metadata references only.']);
            }
        }
    }
}
