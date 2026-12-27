<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SkywriterRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SkywriterCredentialIdentityDTO;
use TinyTickets\Dto\SkywriterOperationDTO;
use TinyTickets\Dto\SkywriterSecretRefDTO;
use TinyTickets\Dto\SkywriterSiteEnrollmentDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;

/**
 * Platform-scoped enrollment/join-token and identity credential metadata
 * lifecycle. Core stores only one-time join-token hashes and certificate/key
 * metadata references; external PKI/vault/identity providers perform actual
 * issuance, rotation and revocation.
 */
final class SkywriterIdentityService
{
    public function __construct(
        private readonly SkywriterRepositoryInterface $repo,
        private readonly SkywriterService $skywriter,
        private readonly ItsmConfig $config,
        private readonly WorkspacePluginService $plugins,
        private readonly AuthorizationService $authorization,
        private readonly DomainEventPipeline $domainEvents,
        private readonly AppSettingsService $appSettings,
        private readonly bool $readOnly = false,
    ) {
    }

    /** @return array<string, mixed> */
    private function config(): array
    {
        $raw = $this->config->get('skywriter', []);
        return is_array($raw) ? $raw : [];
    }

    /** @return string[] */
    private function configIds(string $key, array $fallback = []): array
    {
        $out = [];
        foreach (($this->config()[$key] ?? []) as $row) {
            $id = is_array($row) ? (string) ($row['id'] ?? '') : (is_string($row) ? $row : '');
            if ($id !== '' && !in_array($id, $out, true)) $out[] = $id;
        }
        return $out === [] ? $fallback : $out;
    }

    private function labelFor(string $key, string $id): string
    {
        foreach (($this->config()[$key] ?? []) as $row) {
            if (is_array($row) && (string) ($row['id'] ?? '') === $id) return (string) ($row['label'] ?? $id);
        }
        return ucfirst(str_replace('_', ' ', $id));
    }

    /** @return array<string, mixed> */
    private function limits(): array
    {
        $raw = $this->config()['enrollment'] ?? [];
        return is_array($raw) ? $raw : [];
    }

    private function requireEnabled(AuthContextDTO $ctx): void
    {
        $this->plugins->requireEnabled($ctx, 'skywriter');
    }

    private function assertWritable(): void
    {
        if ($this->readOnly) throw HttpException::forbidden('This deployment is read-only. Skywriter identity metadata cannot be changed.', 'read_only');
    }

    private function assertControlPlane(AuthContextDTO $ctx): void
    {
        $this->skywriter->assertControlPlaneAvailable($ctx);
    }

    /** @param array<string, mixed> $object */
    private function assertCan(AuthContextDTO $ctx, string $objectType, string $operation, array $object): void
    {
        if (!$this->authorization->can($ctx, $objectType, $operation, $object)) {
            throw HttpException::forbidden('You do not have permission to ' . $operation . ' this Skywriter identity resource.');
        }
    }

    /** @param array<string, mixed> $object @return array<string, mixed> */
    private function access(AuthContextDTO $ctx, string $objectType, array $object): array
    {
        return $this->authorization->accessMap($ctx, $objectType, $object);
    }

    private function publish(AuthContextDTO $ctx, string $type, array $payload, string $idempotencyKey): void
    {
        try {
            $this->domainEvents->publish($ctx, 'skywriter', $type, $payload, $idempotencyKey);
        } catch (\Throwable) {
        }
    }

    /** @param array<string, mixed> $object */
    private function enrollmentObject(array $object): array
    {
        return ['id' => (string) ($object['id'] ?? 'enrollments'), 'scope' => 'platform'];
    }

    /** @param array<string, mixed> $object */
    private function credentialObject(array $object): array
    {
        return ['id' => (string) ($object['id'] ?? 'credentials'), 'scope' => 'platform'];
    }

    /** @param array<string, mixed> $object */
    private function consoleKeyObject(array $object): array
    {
        return ['id' => (string) ($object['id'] ?? 'console-signing-key'), 'scope' => 'platform'];
    }

    /** @param array<string, mixed> $value */
    private function rejectSecretFields(array $value, array $allowedKeys = []): array
    {
        $allowed = ['secretRefId' => true, 'encryptionKeyRef' => true, 'keyRef' => true];
        foreach ($allowedKeys as $key) $allowed[(string) $key] = true;
        foreach ($value as $key => $item) {
            $keyName = (string) $key;
            $lower = strtolower($keyName);
            if (!isset($allowed[$keyName]) && preg_match('/(secretvalue|secretkey|password|passwd|privatekey|private_key|passphrase|credential|apikey|api_key)/', $lower) === 1) {
                throw HttpException::validation(['secretValue' => 'Secret values are not accepted; provide metadata references only.']);
            }
            if (is_array($item)) {
                $this->rejectSecretFields($item, $allowedKeys);
            } elseif (is_string($item) && preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $item) === 1) {
                throw HttpException::validation(['secretValue' => 'Secret values are not accepted; provide metadata references only.']);
            }
        }
        return $value;
    }

    /** @return array<string, mixed> */
    private function enrollmentView(AuthContextDTO $ctx, SkywriterSiteEnrollmentDTO $enrollment): array
    {
        $raw = $enrollment->toArray();
        unset($raw['tokenHash']);
        $raw['statusLabel'] = $this->labelFor('enrollmentStatuses', $enrollment->status);
        $raw['targetTypeLabel'] = $this->labelFor('enrollmentTargetTypes', $enrollment->targetType);
        $raw['siteName'] = $this->repo->findSite($enrollment->siteId)?->name ?? $enrollment->siteId;
        $raw['targetName'] = match ($enrollment->targetType) {
            'site_cell' => $this->repo->findSiteCell($enrollment->targetId)?->name ?? $enrollment->targetId,
            'host_agent' => $this->repo->findHost($enrollment->targetId)?->name ?? $enrollment->targetId,
            default => $enrollment->targetId,
        };
        $raw['expired'] = $enrollment->status === 'expired' || ($enrollment->expiresAt !== '' && strtotime($enrollment->expiresAt) !== false && strtotime($enrollment->expiresAt) <= time());
        $raw['access'] = $this->access($ctx, 'skywriter_enrollment', $this->enrollmentObject($raw));
        if (!$this->isPlatformIdentityManager($ctx)) {
            unset($raw['secretRefId'], $raw['certificateMetadata'], $raw['createdBy'], $raw['updatedBy']);
            $raw['redactedFields'] = ['secretRefId', 'certificateMetadata', 'createdBy', 'updatedBy'];
        }
        return $raw;
    }

    /** @return array<string, mixed> */
    private function credentialView(AuthContextDTO $ctx, SkywriterCredentialIdentityDTO $credential): array
    {
        $raw = $credential->toArray();
        $raw['statusLabel'] = $this->labelFor('credentialStatuses', $credential->status);
        $raw['targetTypeLabel'] = $this->labelFor('credentialTargetTypes', $credential->targetType);
        $raw['targetName'] = match ($credential->targetType) {
            'site_cell' => $this->repo->findSiteCell($credential->targetId)?->name ?? $credential->targetId,
            'host_agent' => $this->repo->findHost($credential->targetId)?->name ?? $credential->targetId,
            'console_gateway' => 'Console gateway',
            default => $credential->targetId,
        };
        $raw['siteName'] = $credential->siteId !== '' ? ($this->repo->findSite($credential->siteId)?->name ?? $credential->siteId) : '';
        $raw['expired'] = $credential->status === 'expired' || ($credential->expiresAt !== '' && strtotime($credential->expiresAt) !== false && strtotime($credential->expiresAt) <= time());
        $raw['access'] = $this->access($ctx, 'skywriter_identity_credential', $this->credentialObject($raw));
        if (!$this->isPlatformIdentityManager($ctx)) {
            unset($raw['secretRefId'], $raw['keyRef'], $raw['createdBy'], $raw['updatedBy'], $raw['metadata']);
            $raw['redactedFields'] = ['secretRefId', 'keyRef', 'createdBy', 'updatedBy', 'metadata'];
        }
        return $raw;
    }

    private function isPlatformIdentityManager(AuthContextDTO $ctx): bool
    {
        return SkywriterPolicies::platformPermission($ctx, 'app:skywriter:enrollment.manage')
            || ($ctx->isPlatformAdmin() && $ctx->tokenAllows('app:skywriter:enrollment.manage'));
    }

    // ---------------------------------------------------------------- enrollments

    /** @return array<string, mixed> */
    public function listEnrollments(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCan($ctx, 'skywriter_enrollment', 'read', $this->enrollmentObject([]));
        $status = trim((string) ($filters['status'] ?? ''));
        $targetType = trim((string) ($filters['targetType'] ?? ''));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $rows = [];
        foreach ($this->repo->enrollments() as $enrollment) {
            $this->normalizeEnrollmentExpiration($enrollment);
            if ($status !== '' && $enrollment->status !== $status) continue;
            if ($targetType !== '' && $enrollment->targetType !== $targetType) continue;
            if ($siteId !== '' && $enrollment->siteId !== $siteId) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$enrollment->id, $enrollment->siteId, $enrollment->targetType, $enrollment->targetId, $enrollment->status, $enrollment->description])), $search)) continue;
            $rows[] = $this->enrollmentView($ctx, $enrollment);
        }
        $obj = ['id' => 'enrollments', 'scope' => 'platform'];
        return ['items' => $rows, 'total' => count($rows), 'filters' => ['status' => $status, 'targetType' => $targetType, 'siteId' => $siteId, 'search' => $search], 'permissions' => [
            'canIssue' => $this->authorization->can($ctx, 'skywriter_enrollment', 'issue', $obj),
            'canClaim' => $this->authorization->can($ctx, 'skywriter_enrollment', 'claim', $obj),
            'canRotate' => $this->authorization->can($ctx, 'skywriter_enrollment', 'rotate', $obj),
            'canRevoke' => $this->authorization->can($ctx, 'skywriter_enrollment', 'revoke', $obj),
            'canDelete' => $this->authorization->can($ctx, 'skywriter_enrollment', 'delete', $obj),
        ]];
    }

    /** @return array<string, mixed> */
    public function showEnrollment(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $enrollment = $this->findEnrollmentOrFail($id);
        $this->assertCan($ctx, 'skywriter_enrollment', 'read', $this->enrollmentObject($enrollment->toArray()));
        $this->normalizeEnrollmentExpiration($enrollment);
        return $this->enrollmentView($ctx, $enrollment);
    }

    /** @return array<string, mixed> */
    public function issueEnrollment(AuthContextDTO $ctx, array $input): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $this->rejectSecretFields($input);
        $this->assertCan($ctx, 'skywriter_enrollment', 'issue', $this->enrollmentObject([]));
        $errors = [];
        $siteId = trim((string) ($input['siteId'] ?? ''));
        $site = $siteId !== '' ? $this->repo->findSite($siteId) : null;
        if ($site === null) $errors['siteId'] = 'Choose an existing Skywriter site.';
        $targetType = trim((string) ($input['targetType'] ?? 'site_cell'));
        if (!in_array($targetType, $this->configIds('enrollmentTargetTypes', SkywriterSiteEnrollmentDTO::TARGET_TYPES), true)) $errors['targetType'] = 'Select a valid enrollment target type.';
        $targetId = trim((string) ($input['targetId'] ?? ''));
        if ($targetId === '') {
            $errors['targetId'] = 'Choose or enter the target identifier.';
        } elseif ($site !== null) {
            if ($targetType === 'site_cell') {
                $cell = $this->repo->findSiteCell($targetId);
                if ($cell === null || $cell->siteId !== $site->id) $errors['targetId'] = 'Choose an existing site cell belonging to the site.';
                elseif ($cell->status === 'revoked') throw HttpException::conflict('Revoked Skywriter site cells cannot be enrolled.', 'site_cell_revoked', ['cellId' => $cell->id]);
            } elseif ($targetType === 'host_agent') {
                $host = $this->repo->findHost($targetId);
                if ($host === null || $host->siteId !== $site->id) $errors['targetId'] = 'Choose an existing host belonging to the site.';
                elseif ($host->fenced) throw HttpException::conflict('Fenced Skywriter hosts cannot be enrolled.', 'host_fenced', ['hostId' => $host->id, 'fencingEpoch' => $host->fencingEpoch]);
            }
        }
        $secretRefId = trim((string) ($input['secretRefId'] ?? ''));
        if ($secretRefId !== '' && $this->repo->findSecretRef($ctx->tenant->id, $secretRefId) === null) $errors['secretRefId'] = 'Choose an existing Skywriter secret reference.';
        $description = trim((string) ($input['description'] ?? ''));
        if (mb_strlen($description) > 500) $errors['description'] = 'Description must be 500 characters or fewer.';
        $limits = $this->limits();
        $minTtl = max(60, (int) ($limits['minTtlSeconds'] ?? 60));
        $maxTtl = max($minTtl, (int) ($limits['maxTtlSeconds'] ?? 604800));
        $ttlRaw = $input['ttlSeconds'] ?? ($limits['defaultTtlSeconds'] ?? 3600);
        if (!is_numeric($ttlRaw) || (int) $ttlRaw != $ttlRaw || (int) $ttlRaw < $minTtl || (int) $ttlRaw > $maxTtl) $errors['ttlSeconds'] = 'Enrollment TTL must be between ' . $minTtl . ' and ' . $maxTtl . ' seconds.';
        if ($errors !== []) throw HttpException::validation($errors);
        $siteActive = array_filter($this->repo->enrollments(), static fn (SkywriterSiteEnrollmentDTO $row): bool => $row->siteId === $siteId && in_array($row->status, ['pending', 'issued'], true));
        $maxActive = max(1, min(100, (int) ($limits['maxActivePerSite'] ?? 20)));
        if (count($siteActive) >= $maxActive) throw HttpException::conflict('This site has reached the maximum number of active enrollment tokens.', 'enrollment_limit_exceeded');
        $maxPerTenant = max(1, min(1000, (int) ($limits['maxPerTenant'] ?? 200)));
        if (count($this->repo->enrollments()) >= $maxPerTenant) throw HttpException::conflict('The Skywriter enrollment limit has been reached.', 'enrollment_limit_exceeded');
        $now = Dates::now();
        $enrollmentId = Ids::new('swenr');
        $token = 'swjoin_' . bin2hex(random_bytes(24));
        $expiresAt = Dates::addSeconds($now, (int) $ttlRaw);
        $operation = $this->skywriter->createInternalOperation($ctx, [
            'type' => 'identity.issue', 'resourceType' => 'identity', 'resourceId' => $enrollmentId,
            'siteId' => $siteId, 'desiredGeneration' => max(1, $site->desiredGeneration),
            'input' => ['targetType' => $targetType, 'targetId' => $targetId, 'siteId' => $siteId, 'enrollmentId' => $enrollmentId, 'secretRefId' => $secretRefId, 'rotationSerial' => 1],
        ]);
        $opStatus = (string) ($operation['status'] ?? 'failed');
        $identity = is_array($operation['result']['identity'] ?? null) ? $this->validateProviderCertificateResult($operation['result']['identity']) : [];
        $status = $opStatus === 'succeeded' ? 'issued' : 'pending';
        $enrollment = new SkywriterSiteEnrollmentDTO(
            id: $enrollmentId, siteId: $siteId, targetType: $targetType, targetId: $targetId,
            tokenHash: hash('sha256', $token), tokenPrefix: 'swjoin_', maxUses: 1, uses: 0,
            expiresAt: $expiresAt, status: $status, certificateMetadata: $this->certificateFromResult($identity),
            secretRefId: $secretRefId, operationId: (string) ($operation['id'] ?? ''),
            lastError: $opStatus === 'succeeded' ? '' : (string) ($operation['error'] ?? 'Identity issue failed.'),
            description: $description, createdBy: $ctx->actorId() ?? $ctx->actorName(), updatedBy: $ctx->actorId() ?? $ctx->actorName(),
            createdAt: $now, updatedAt: $now,
        );
        $this->repo->saveEnrollment($enrollment);
        $this->publish($ctx, 'enrollment.created', $this->enrollmentEventPayload($enrollment), 'enrollment-created-' . $enrollment->id);
        if ($status !== 'issued') {
            throw new HttpException(502, 'identity_issue_failed', 'The Skywriter identity provider failed to issue enrollment metadata.', ['enrollmentId' => $enrollment->id, 'operationId' => $enrollment->operationId]);
        }
        return ['enrollment' => $this->enrollmentView($ctx, $enrollment), 'token' => $token, 'tokenReturnedOnce' => true];
    }

    /** @return array<string, mixed> */
    public function claimEnrollment(AuthContextDTO $ctx, array $input, string $expectedId = ''): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $this->rejectSecretFields($input, ['token']);
        $this->assertCan($ctx, 'skywriter_enrollment', 'claim', $this->enrollmentObject([]));
        $errors = [];
        $token = trim((string) ($input['token'] ?? ''));
        if ($token === '' || strlen($token) > 200 || !str_starts_with($token, 'swjoin_')) $errors['token'] = 'Enter a valid enrollment token.';
        if ($errors !== []) throw HttpException::validation($errors);
        $enrollment = $this->repo->findEnrollmentByTokenHash(hash('sha256', $token));
        if ($enrollment === null) throw HttpException::conflict('The enrollment token is invalid.', 'enrollment_token_invalid');
        if ($expectedId !== '' && $enrollment->id !== trim($expectedId)) {
            throw HttpException::conflict('The enrollment token belongs to a different enrollment.', 'enrollment_token_mismatch', ['enrollmentId' => $enrollment->id]);
        }
        $now = Dates::now();
        $this->normalizeEnrollmentExpiration($enrollment);
        if ($enrollment->status === 'revoked') throw HttpException::conflict('This enrollment token has been revoked.', 'enrollment_token_revoked', ['enrollmentId' => $enrollment->id]);
        if ($enrollment->status === 'claimed' || $enrollment->uses >= $enrollment->maxUses) throw HttpException::conflict('This enrollment token has already been used.', 'enrollment_token_used', ['enrollmentId' => $enrollment->id]);
        if ($enrollment->status === 'pending') throw HttpException::conflict('This enrollment token is not ready to claim.', 'enrollment_not_issued', ['enrollmentId' => $enrollment->id]);
        if ($enrollment->status === 'expired') {
            throw HttpException::conflict('This enrollment token has expired.', 'enrollment_token_expired', ['enrollmentId' => $enrollment->id]);
        }
        $inputSiteId = trim((string) ($input['siteId'] ?? ''));
        if ($inputSiteId !== '' && $inputSiteId !== $enrollment->siteId) throw HttpException::conflict('The enrollment token belongs to a different site.', 'enrollment_site_mismatch', ['enrollmentId' => $enrollment->id]);
        $inputTargetType = trim((string) ($input['targetType'] ?? ''));
        if ($inputTargetType !== '' && $inputTargetType !== $enrollment->targetType) throw HttpException::conflict('The enrollment token belongs to a different target type.', 'enrollment_target_mismatch', ['enrollmentId' => $enrollment->id]);
        $inputTargetId = trim((string) ($input['targetId'] ?? ''));
        if ($inputTargetId !== '' && $inputTargetId !== $enrollment->targetId) throw HttpException::conflict('The enrollment token belongs to a different target.', 'enrollment_target_mismatch', ['enrollmentId' => $enrollment->id]);
        if ($enrollment->targetType === 'site_cell') {
            $cell = $this->repo->findSiteCell($enrollment->targetId);
            if ($cell === null) throw HttpException::notFound('Skywriter site cell not found.', 'skywriter_site_cell_not_found');
            if ($cell->status === 'revoked') throw HttpException::conflict('Revoked Skywriter site cells cannot be enrolled.', 'site_cell_revoked', ['cellId' => $cell->id]);
        } elseif ($enrollment->targetType === 'host_agent') {
            $host = $this->repo->findHost($enrollment->targetId);
            if ($host === null) throw HttpException::notFound('Skywriter host not found.', 'skywriter_host_not_found');
            if ($host->fenced) throw HttpException::conflict('Fenced Skywriter hosts cannot be enrolled.', 'host_fenced', ['hostId' => $host->id, 'fencingEpoch' => $host->fencingEpoch]);
        }
        $certInput = is_array($input['certificate'] ?? null) ? $input['certificate'] : [];
        $certErrors = [];
        $cert = $this->validateCertificateInput($certInput, $certErrors);
        if (isset($cert['secretRefId']) && $this->repo->findSecretRef($ctx->tenant->id, (string) $cert['secretRefId']) === null) $certErrors['certificate.secretRefId'] = 'Choose an existing Skywriter secret reference in the active tenant.';
        if ($certErrors !== []) throw HttpException::validation($certErrors);
        $operation = $this->skywriter->createInternalOperation($ctx, [
            'type' => 'identity.claim', 'resourceType' => 'identity', 'resourceId' => $enrollment->id,
            'siteId' => $enrollment->siteId, 'desiredGeneration' => 1,
            'input' => ['enrollmentId' => $enrollment->id, 'targetType' => $enrollment->targetType, 'targetId' => $enrollment->targetId, 'siteId' => $enrollment->siteId, 'secretRefId' => $enrollment->secretRefId, 'rotationSerial' => max(1, (int) ($enrollment->certificateMetadata['rotationSerial'] ?? 1)), 'certificate' => $cert],
        ]);
        if ((string) ($operation['status'] ?? '') !== 'succeeded') {
            throw new HttpException(502, 'identity_claim_failed', 'The Skywriter identity provider failed to issue credentials for this enrollment.', ['enrollmentId' => $enrollment->id, 'operationId' => (string) ($operation['id'] ?? '')]);
        }
        $resultIdentity = is_array($operation['result']['identity'] ?? null) ? $this->validateProviderCertificateResult($operation['result']['identity']) : [];
        $certificate = array_filter(array_merge($resultIdentity, array_filter($cert, static fn ($v): bool => $v !== '' && $v !== null)), static fn ($v): bool => $v !== '' && $v !== null);
        if (($certificate['fingerprintSha256'] ?? '') === '' || preg_match('/^[a-f0-9]{64}$/', strtolower((string) $certificate['fingerprintSha256'])) !== 1) {
            throw new HttpException(502, 'identity_invalid_response', 'The Skywriter identity provider returned invalid certificate metadata.');
        }
        $enrollment->status = 'claimed'; $enrollment->uses = min($enrollment->maxUses, $enrollment->uses + 1);
        $enrollment->claimedAt = $now; $enrollment->usedAt = $now; $enrollment->certificateMetadata = $certificate;
        $enrollment->operationId = (string) ($operation['id'] ?? $enrollment->operationId);
        $enrollment->lastError = ''; $enrollment->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $enrollment->updatedAt = $now;
        $this->repo->saveEnrollment($enrollment);
        $credential = $this->upsertCredential($ctx, $enrollment->targetType, $enrollment->targetId, $enrollment->siteId, $certificate, $enrollment->secretRefId, $enrollment->id, 'active', $now, (string) ($operation['id'] ?? ''));
        if ($enrollment->targetType === 'site_cell' && $enrollment->secretRefId !== '') {
            $cell = $this->repo->findSiteCell($enrollment->targetId);
            if ($cell !== null && !in_array($enrollment->secretRefId, $cell->secretRefIds, true)) {
                $cell->secretRefIds[] = $enrollment->secretRefId; $cell->updatedAt = $now; $this->repo->saveSiteCell($cell);
            }
        }
        $this->publish($ctx, 'enrollment.claimed', $this->enrollmentEventPayload($enrollment) + ['enrollmentId' => $enrollment->id], 'enrollment-claimed-' . $enrollment->id);
        $this->publish($ctx, 'identity.credential_issued', $this->credentialEventPayload($credential), 'identity-credential-issued-' . $credential->id . '-' . $credential->rotationSerial);
        return ['enrollment' => $this->enrollmentView($ctx, $enrollment), 'credential' => $this->credentialView($ctx, $credential)];
    }

    /** @return array<string, mixed> */
    public function rotateEnrollment(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $this->rejectSecretFields($input);
        $enrollment = $this->findEnrollmentOrFail($id);
        $this->assertCan($ctx, 'skywriter_enrollment', 'rotate', $this->enrollmentObject($enrollment->toArray()));
        if ($enrollment->status === 'revoked') throw HttpException::conflict('Revoked enrollments cannot be rotated.', 'enrollment_revoked');
        $limits = $this->limits();
        $minTtl = max(60, (int) ($limits['minTtlSeconds'] ?? 60));
        $maxTtl = max($minTtl, (int) ($limits['maxTtlSeconds'] ?? 604800));
        $ttlRaw = $input['ttlSeconds'] ?? ($limits['defaultTtlSeconds'] ?? 3600);
        if (!is_numeric($ttlRaw) || (int) $ttlRaw != $ttlRaw || (int) $ttlRaw < $minTtl || (int) $ttlRaw > $maxTtl) throw HttpException::validation(['ttlSeconds' => 'Enrollment TTL must be between ' . $minTtl . ' and ' . $maxTtl . ' seconds.']);
        $now = Dates::now();
        $token = 'swjoin_' . bin2hex(random_bytes(24));
        $rotationSerial = max(1, (int) ($enrollment->certificateMetadata['rotationSerial'] ?? 1) + 1);
        $operation = $this->skywriter->createInternalOperation($ctx, [
            'type' => 'identity.rotate', 'resourceType' => 'identity', 'resourceId' => $enrollment->id,
            'siteId' => $enrollment->siteId, 'desiredGeneration' => 1,
            'input' => ['enrollmentId' => $enrollment->id, 'targetType' => $enrollment->targetType, 'targetId' => $enrollment->targetId, 'siteId' => $enrollment->siteId, 'secretRefId' => $enrollment->secretRefId, 'rotationSerial' => $rotationSerial],
        ]);
        if ((string) ($operation['status'] ?? '') !== 'succeeded') throw new HttpException(502, 'identity_rotate_failed', 'The Skywriter identity provider failed to rotate enrollment metadata.');
        $identity = is_array($operation['result']['identity'] ?? null) ? $this->validateProviderCertificateResult($operation['result']['identity']) : [];
        $enrollment->tokenHash = hash('sha256', $token); $enrollment->tokenPrefix = 'swjoin_';
        $enrollment->expiresAt = Dates::addSeconds($now, (int) $ttlRaw); $enrollment->status = 'issued'; $enrollment->uses = 0;
        $enrollment->claimedAt = ''; $enrollment->usedAt = ''; $enrollment->revokedAt = ''; $enrollment->revokedBy = ''; $enrollment->revocationReason = '';
        $enrollment->certificateMetadata = array_merge($enrollment->certificateMetadata, $identity);
        $enrollment->operationId = (string) ($operation['id'] ?? ''); $enrollment->lastError = '';
        $enrollment->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $enrollment->updatedAt = $now;
        $this->repo->saveEnrollment($enrollment);
        $this->publish($ctx, 'enrollment.rotated', $this->enrollmentEventPayload($enrollment), 'enrollment-rotated-' . $enrollment->id . '-' . $now);
        return ['enrollment' => $this->enrollmentView($ctx, $enrollment), 'token' => $token, 'tokenReturnedOnce' => true];
    }

    /** @return array<string, mixed> */
    public function revokeEnrollment(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $this->rejectSecretFields($input);
        $enrollment = $this->findEnrollmentOrFail($id);
        $this->assertCan($ctx, 'skywriter_enrollment', 'revoke', $this->enrollmentObject($enrollment->toArray()));
        if ($enrollment->status === 'revoked') return $this->enrollmentView($ctx, $enrollment) + ['idempotentReplay' => true];
        $now = Dates::now();
        $reason = mb_substr(trim((string) ($input['reason'] ?? 'revoked_by_operator')) ?: 'revoked_by_operator', 0, 200);
        $operation = $this->skywriter->createInternalOperation($ctx, [
            'type' => 'identity.revoke', 'resourceType' => 'identity', 'resourceId' => $enrollment->id,
            'siteId' => $enrollment->siteId, 'desiredGeneration' => 1,
            'input' => ['enrollmentId' => $enrollment->id, 'targetType' => $enrollment->targetType, 'targetId' => $enrollment->targetId, 'siteId' => $enrollment->siteId, 'reason' => $reason],
        ]);
        $enrollment->status = 'revoked'; $enrollment->revokedAt = $now; $enrollment->revokedBy = $ctx->actorId() ?? $ctx->actorName();
        $enrollment->revocationReason = $reason; $enrollment->operationId = (string) ($operation['id'] ?? '');
        $enrollment->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $enrollment->updatedAt = $now;
        $this->repo->saveEnrollment($enrollment);
        $this->publish($ctx, 'enrollment.revoked', $this->enrollmentEventPayload($enrollment) + ['revocationReason' => $reason], 'enrollment-revoked-' . $enrollment->id . '-' . $now);
        return $this->enrollmentView($ctx, $enrollment);
    }

    /** @return array<string, mixed> */
    public function deleteEnrollment(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $enrollment = $this->findEnrollmentOrFail($id);
        $this->assertCan($ctx, 'skywriter_enrollment', 'delete', $this->enrollmentObject($enrollment->toArray()));
        if (in_array($enrollment->status, ['issued', 'pending'], true)) throw HttpException::conflict('Revoke or expire an active enrollment before deleting it.', 'enrollment_active');
        $this->repo->deleteEnrollment($enrollment->id);
        return ['id' => $enrollment->id, 'deleted' => true];
    }

    // ---------------------------------------------------------------- identity credentials

    /** @return array<string, mixed> */
    public function listIdentityCredentials(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requireEnabled($ctx);
        $this->assertCan($ctx, 'skywriter_identity_credential', 'read', $this->credentialObject([]));
        $targetType = trim((string) ($filters['targetType'] ?? ''));
        $status = trim((string) ($filters['status'] ?? ''));
        $siteId = trim((string) ($filters['siteId'] ?? ''));
        $search = strtolower(trim((string) ($filters['search'] ?? $filters['q'] ?? '')));
        $rows = [];
        foreach ($this->repo->identityCredentials() as $credential) {
            if ($targetType !== '' && $credential->targetType !== $targetType) continue;
            if ($status !== '' && $credential->status !== $status) continue;
            if ($siteId !== '' && $credential->siteId !== $siteId) continue;
            if ($search !== '' && !str_contains(strtolower(implode(' ', [$credential->id, $credential->targetType, $credential->targetId, $credential->certificateSerial, $credential->fingerprintSha256, $credential->subject, $credential->issuer, $credential->status])), $search)) continue;
            $rows[] = $this->credentialView($ctx, $credential);
        }
        $obj = ['id' => 'credentials', 'scope' => 'platform'];
        return ['items' => $rows, 'total' => count($rows), 'filters' => ['targetType' => $targetType, 'status' => $status, 'siteId' => $siteId, 'search' => $search], 'permissions' => [
            'canRotate' => $this->authorization->can($ctx, 'skywriter_identity_credential', 'rotate', $obj),
            'canRevoke' => $this->authorization->can($ctx, 'skywriter_identity_credential', 'revoke', $obj),
        ]];
    }

    /** @return array<string, mixed> */
    public function showIdentityCredential(AuthContextDTO $ctx, string $id): array
    {
        $this->requireEnabled($ctx);
        $credential = $this->repo->findIdentityCredential($id);
        if ($credential === null) throw HttpException::notFound('Skywriter identity credential not found.', 'skywriter_identity_credential_not_found');
        $this->assertCan($ctx, 'skywriter_identity_credential', 'read', $this->credentialObject($credential->toArray()));
        return $this->credentialView($ctx, $credential);
    }

    /** @return array<string, mixed> */
    public function rotateSiteCellCredential(AuthContextDTO $ctx, string $cellId, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $this->rejectSecretFields($input);
        $cell = $this->repo->findSiteCell(trim($cellId));
        if ($cell === null) throw HttpException::notFound('Skywriter site cell not found.', 'skywriter_site_cell_not_found');
        $this->assertCan($ctx, 'skywriter_identity_credential', 'rotate', ['id' => $cell->id, 'scope' => 'platform']);
        if ($cell->status === 'revoked') throw HttpException::conflict('Revoked site cells cannot rotate credentials.', 'site_cell_revoked');
        return $this->rotateTargetCredentialInternal($ctx, 'site_cell', $cell->id, $cell->siteId, $input, $cell->secretRefIds, max(1, $cell->rotationSerial));
    }

    /** @return array<string, mixed> */
    public function rotateHostCredential(AuthContextDTO $ctx, string $hostId, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $this->rejectSecretFields($input);
        $host = $this->repo->findHost(trim($hostId));
        if ($host === null) throw HttpException::notFound('Skywriter host not found.', 'skywriter_host_not_found');
        $this->assertCan($ctx, 'skywriter_identity_credential', 'rotate', ['id' => $host->id, 'scope' => 'platform']);
        if ($host->fenced) throw HttpException::conflict('Fenced hosts cannot rotate credentials.', 'host_fenced', ['hostId' => $host->id, 'fencingEpoch' => $host->fencingEpoch]);
        return $this->rotateTargetCredentialInternal($ctx, 'host_agent', $host->id, $host->siteId, $input, [], max(1, $host->hostEpoch));
    }

    /** @param array<int, string> $fallbackSecretRefs @param array<string, mixed> $input @return array<string, mixed> */
    private function rotateTargetCredentialInternal(AuthContextDTO $ctx, string $targetType, string $targetId, string $siteId, array $input, array $fallbackSecretRefs, int $baseSerial): array
    {
        $existing = $this->repo->findIdentityCredentialByTarget($targetType, $targetId);
        $secretRefId = trim((string) ($input['secretRefId'] ?? ''));
        if ($secretRefId === '') $secretRefId = $existing?->secretRefId ?? ($fallbackSecretRefs[0] ?? '');
        if ($secretRefId !== '') $this->validateSecretRef($ctx, $secretRefId, $targetType, ['secretRefId']);
        $rotationSerial = max($baseSerial, $existing?->rotationSerial ?? 0) + 1;
        $keyRef = trim((string) ($input['keyRef'] ?? ($existing?->keyRef ?? '')));
        $operation = $this->skywriter->createInternalOperation($ctx, [
            'type' => 'identity.rotate', 'resourceType' => 'identity', 'resourceId' => $targetId,
            'siteId' => $siteId, 'desiredGeneration' => 1,
            'input' => ['targetType' => $targetType, 'targetId' => $targetId, 'siteId' => $siteId, 'secretRefId' => $secretRefId, 'keyRef' => $keyRef, 'rotationSerial' => $rotationSerial],
        ]);
        if ((string) ($operation['status'] ?? '') !== 'succeeded') throw new HttpException(502, 'identity_rotate_failed', 'The Skywriter identity provider failed to rotate credentials.');
        $identity = is_array($operation['result']['identity'] ?? null) ? $this->validateProviderCertificateResult($operation['result']['identity']) : [];
        $now = Dates::now();
        $credential = $this->upsertCredential($ctx, $targetType, $targetId, $siteId, $identity, $secretRefId, $existing?->enrollmentId ?? '', 'active', $now, (string) ($operation['id'] ?? ''), $keyRef, $rotationSerial);
        if ($secretRefId !== '') $this->rotateSecretRefMetadata($ctx, $secretRefId, $now);
        if ($targetType === 'site_cell') {
            $cell = $this->repo->findSiteCell($targetId);
            if ($cell !== null) {
                $cell->rotationSerial = max($cell->rotationSerial, $rotationSerial);
                $cell->rotatedAt = $now; $cell->lastError = null; $cell->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $cell->updatedAt = $now;
                if ($secretRefId !== '' && !in_array($secretRefId, $cell->secretRefIds, true)) $cell->secretRefIds[] = $secretRefId;
                $this->repo->saveSiteCell($cell);
            }
        } else {
            $host = $this->repo->findHost($targetId);
            if ($host !== null) { $host->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $host->updatedAt = $now; $this->repo->saveHost($host); }
        }
        $this->publish($ctx, 'identity.credential_rotated', $this->credentialEventPayload($credential), 'identity-credential-rotated-' . $credential->id . '-' . $credential->rotationSerial);
        return ['credential' => $this->credentialView($ctx, $credential), 'operationId' => (string) ($operation['id'] ?? '')];
    }

    /** @return array<string, mixed> */
    public function revokeSiteCellCredential(AuthContextDTO $ctx, string $cellId, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $this->rejectSecretFields($input);
        $cell = $this->repo->findSiteCell(trim($cellId));
        if ($cell === null) throw HttpException::notFound('Skywriter site cell not found.', 'skywriter_site_cell_not_found');
        $this->assertCan($ctx, 'skywriter_identity_credential', 'revoke', ['id' => $cell->id, 'scope' => 'platform']);
        $now = Dates::now();
        $reason = mb_substr(trim((string) ($input['reason'] ?? 'site_cell_credential_revoked')) ?: 'site_cell_credential_revoked', 0, 200);
        $operation = $this->skywriter->createInternalOperation($ctx, [
            'type' => 'identity.revoke', 'resourceType' => 'identity', 'resourceId' => $cell->id,
            'siteId' => $cell->siteId, 'desiredGeneration' => 1,
            'input' => ['targetType' => 'site_cell', 'targetId' => $cell->id, 'siteId' => $cell->siteId, 'reason' => $reason],
        ]);
        $cell->status = 'revoked'; $cell->revokedAt = $now; $cell->lastError = $reason;
        $cell->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $cell->updatedAt = $now;
        $this->repo->saveSiteCell($cell);
        $credential = $this->markCredentialRevoked($ctx, 'site_cell', $cell->id, $reason, $now, (string) ($operation['id'] ?? ''));
        $this->revokeEnrollmentsForTarget($ctx, 'site_cell', $cell->id, $reason, $now);
        $this->publish($ctx, 'site_cell.revoked', ['cellId' => $cell->id, 'cellName' => $cell->name, 'siteId' => $cell->siteId, 'status' => 'revoked', 'revokedAt' => $now, 'reason' => $reason], 'site-cell-revoked-' . $cell->id . '-' . $now);
        if ($credential !== null) $this->publish($ctx, 'identity.credential_revoked', $this->credentialEventPayload($credential), 'identity-credential-revoked-' . $credential->id . '-' . $now);
        return ['cell' => $cell->toArray(), 'credential' => $credential !== null ? $this->credentialView($ctx, $credential) : null, 'operationId' => (string) ($operation['id'] ?? '')];
    }

    /** @return array<string, mixed> */
    public function revokeHostCredential(AuthContextDTO $ctx, string $hostId, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $this->rejectSecretFields($input);
        $host = $this->repo->findHost(trim($hostId));
        if ($host === null) throw HttpException::notFound('Skywriter host not found.', 'skywriter_host_not_found');
        $this->assertCan($ctx, 'skywriter_identity_credential', 'revoke', ['id' => $host->id, 'scope' => 'platform']);
        $now = Dates::now();
        $reason = mb_substr(trim((string) ($input['reason'] ?? 'host_agent_credential_revoked')) ?: 'host_agent_credential_revoked', 0, 200);
        $fenceInput = ['reason' => 'security_incident'];
        $fenced = $this->skywriter->fenceHost($ctx, $host->id, $fenceInput);
        $operation = $this->skywriter->createInternalOperation($ctx, [
            'type' => 'identity.revoke', 'resourceType' => 'identity', 'resourceId' => $host->id,
            'siteId' => $host->siteId, 'desiredGeneration' => max(1, $host->desiredGeneration),
            'input' => ['targetType' => 'host_agent', 'targetId' => $host->id, 'siteId' => $host->siteId, 'reason' => $reason],
        ]);
        $credential = $this->markCredentialRevoked($ctx, 'host_agent', $host->id, $reason, $now, (string) ($operation['id'] ?? ''));
        $this->revokeEnrollmentsForTarget($ctx, 'host_agent', $host->id, $reason, $now);
        if ($credential !== null) $this->publish($ctx, 'identity.credential_revoked', $this->credentialEventPayload($credential), 'identity-credential-revoked-' . $credential->id . '-' . $now);
        return ['host' => $fenced, 'credential' => $credential !== null ? $this->credentialView($ctx, $credential) : null, 'operationId' => (string) ($operation['id'] ?? '')];
    }

    public function syncTargetRevoked(AuthContextDTO $ctx, string $targetType, string $targetId, string $reason): void
    {
        $now = Dates::now();
        $credential = $this->markCredentialRevoked($ctx, $targetType, $targetId, $reason, $now, '');
        $this->revokeEnrollmentsForTarget($ctx, $targetType, $targetId, $reason, $now);
        if ($credential !== null) $this->publish($ctx, 'identity.credential_revoked', $this->credentialEventPayload($credential), 'identity-credential-revoked-' . $credential->id . '-' . $now);
    }

    public function syncSiteCellCertificateIssued(AuthContextDTO $ctx, string $cellId, array $certificate, string $operationId = ''): void
    {
        $cell = $this->repo->findSiteCell(trim($cellId));
        if ($cell === null || $cell->status === 'revoked') return;
        try {
            $clean = $this->validateProviderCertificateResult($certificate);
        } catch (\Throwable) {
            return;
        }
        if ($clean === []) return;
        $existing = $this->repo->findIdentityCredentialByTarget('site_cell', $cell->id);
        $secretRefId = $existing?->secretRefId ?: '';
        $rotationSerial = max(1, $cell->rotationSerial, (int) ($clean['rotationSerial'] ?? 0));
        $now = Dates::now();
        $credential = $this->upsertCredential($ctx, 'site_cell', $cell->id, $cell->siteId, $clean, $secretRefId, $existing?->enrollmentId ?? '', 'active', $now, $operationId, (string) ($clean['keyRef'] ?? ($existing?->keyRef ?? '')), $rotationSerial);
        if ($secretRefId !== '') $this->rotateSecretRefMetadata($ctx, $secretRefId, $now);
        $this->publish($ctx, 'identity.credential_rotated', $this->credentialEventPayload($credential), 'identity-credential-rotated-' . $credential->id . '-' . $credential->rotationSerial);
    }

    public function assertOperationNotRevoked(SkywriterOperationDTO $operation): void
    {
        if (!in_array($operation->resourceType, ['identity', 'console_gateway'], true)) return;
        if ($operation->type === 'identity.revoke') return;
        $input = $operation->input;
        $targetType = trim((string) ($input['targetType'] ?? ''));
        $targetId = trim((string) ($input['targetId'] ?? ''));
        if ($operation->resourceType === 'identity') {
            $enrollmentId = trim((string) ($input['enrollmentId'] ?? $operation->resourceId));
            $enrollment = $enrollmentId !== '' ? $this->repo->findEnrollment($enrollmentId) : null;
            if ($enrollment !== null) {
                if ($enrollment->status === 'revoked') {
                    throw HttpException::conflict('This Skywriter enrollment token has been revoked.', 'enrollment_revoked', ['enrollmentId' => $enrollment->id]);
                }
                if ($targetType === '') $targetType = $enrollment->targetType;
                if ($targetId === '') $targetId = $enrollment->targetId;
            }
        } elseif ($operation->resourceType === 'console_gateway') {
            $targetType = 'console_gateway';
            $targetId = 'console_gateway';
        }
        if ($targetType === '' || $targetId === '') return;
        $credential = $this->repo->findIdentityCredentialByTarget($targetType, $targetId);
        if ($credential !== null && in_array($credential->status, ['revoked', 'expired'], true)) {
            $newerThanRevocation = $credential->revokedAt !== '' && $operation->createdAt !== '' && strtotime($operation->createdAt) > strtotime($credential->revokedAt);
            if (!($targetType === 'console_gateway' && $newerThanRevocation)) {
                $code = $targetType === 'console_gateway' ? 'console_signing_key_revoked' : 'identity_revoked';
                throw HttpException::conflict('The target Skywriter identity credential is revoked or expired.', $code, [
                    'credentialId' => $credential->id, 'targetType' => $targetType, 'targetId' => $targetId, 'status' => $credential->status,
                ]);
            }
        }
        if ($targetType === 'site_cell') {
            $cell = $this->repo->findSiteCell($targetId);
            if ($cell !== null && $cell->status === 'revoked') {
                throw HttpException::conflict('The Skywriter site cell has been revoked.', 'site_cell_revoked', ['cellId' => $cell->id]);
            }
        } elseif ($targetType === 'host_agent') {
            $host = $this->repo->findHost($targetId);
            if ($host !== null && $host->fenced) {
                throw HttpException::conflict('The Skywriter host has been fenced or its identity revoked.', 'host_fenced', ['hostId' => $host->id, 'fencingEpoch' => $host->fencingEpoch]);
            }
        }
    }

    /** @param array<string, mixed> $payload */
    public function applyProviderOperationCallback(AuthContextDTO $ctx, SkywriterOperationDTO $operation, array $payload, string $status): void
    {
        if (!in_array($operation->resourceType, ['identity', 'console_gateway'], true)) return;
        $now = Dates::now();
        $result = is_array($payload['result'] ?? null) ? $payload['result'] : [];
        if ($status === 'succeeded' && $operation->resourceType === 'identity' && in_array($operation->type, ['identity.issue', 'identity.claim', 'identity.rotate'], true)) {
            $identityRaw = is_array($result['identity'] ?? null) ? $result['identity'] : (is_array($payload['identity'] ?? null) ? $payload['identity'] : []);
            if ($identityRaw === []) return;
            $clean = $this->validateProviderCertificateResult($identityRaw);
            $input = $operation->input;
            $enrollmentId = trim((string) ($input['enrollmentId'] ?? $operation->resourceId));
            $enrollment = $enrollmentId !== '' ? $this->repo->findEnrollment($enrollmentId) : null;
            if ($enrollment !== null) {
                if ($enrollment->status === 'revoked') throw HttpException::conflict('This Skywriter enrollment token has been revoked.', 'enrollment_revoked', ['enrollmentId' => $enrollment->id]);
                if ($operation->type === 'identity.claim' && $enrollment->status !== 'claimed') {
                    $enrollment->status = 'claimed';
                    $enrollment->uses = min($enrollment->maxUses, $enrollment->uses + 1);
                    $enrollment->claimedAt = $now;
                    $enrollment->usedAt = $now;
                }
                $enrollment->certificateMetadata = array_merge($enrollment->certificateMetadata, $clean);
                $enrollment->operationId = $operation->id;
                $enrollment->lastError = '';
                $enrollment->updatedBy = $ctx->actorId() ?? $ctx->actorName();
                $enrollment->updatedAt = $now;
                $this->repo->saveEnrollment($enrollment);
                if ($operation->type === 'identity.claim') {
                    $this->publish($ctx, 'enrollment.claimed', $this->enrollmentEventPayload($enrollment) + ['enrollmentId' => $enrollment->id], 'enrollment-claimed-' . $enrollment->id);
                }
            }
            $targetType = trim((string) ($clean['targetType'] ?? ($input['targetType'] ?? ($enrollment?->targetType ?? ''))));
            $targetId = trim((string) ($clean['targetId'] ?? ($input['targetId'] ?? ($enrollment?->targetId ?? ''))));
            if ($targetType === '' || $targetId === '') return;
            $siteId = trim((string) ($input['siteId'] ?? ($enrollment?->siteId ?? '')));
            $existingCredential = $this->repo->findIdentityCredentialByTarget($targetType, $targetId);
            $secretRefId = trim((string) ($enrollment?->secretRefId ?? ($input['secretRefId'] ?? ($existingCredential?->secretRefId ?? ''))));
            $credential = $this->upsertCredential($ctx, $targetType, $targetId, $siteId, $clean, $secretRefId, $enrollment?->id ?? '', 'active', $now, $operation->id, (string) ($clean['keyRef'] ?? ''), (int) ($clean['rotationSerial'] ?? 0));
            if ($secretRefId !== '') $this->rotateSecretRefMetadata($ctx, $secretRefId, $now);
            if ($targetType === 'site_cell') {
                $cell = $this->repo->findSiteCell($targetId);
                if ($cell !== null && $cell->status !== 'revoked') {
                    $cell->rotationSerial = max($cell->rotationSerial, $credential->rotationSerial);
                    $cell->rotatedAt = $now; $cell->lastError = null; $cell->updatedAt = $now;
                    $this->repo->saveSiteCell($cell);
                }
            } elseif ($targetType === 'host_agent') {
                $host = $this->repo->findHost($targetId);
                if ($host !== null) { $host->updatedAt = $now; $this->repo->saveHost($host); }
            }
            $this->publish($ctx, $operation->type === 'identity.rotate' ? 'identity.credential_rotated' : 'identity.credential_issued', $this->credentialEventPayload($credential), 'identity-credential-' . ($operation->type === 'identity.rotate' ? 'rotated' : 'issued') . '-' . $credential->id . '-' . $credential->rotationSerial);
            return;
        }
        if ($status === 'succeeded' && $operation->resourceType === 'console_gateway' && $operation->type === 'console.key.rotate') {
            $keyRaw = is_array($result['consoleSigningKey'] ?? null) ? $result['consoleSigningKey'] : (is_array($payload['consoleSigningKey'] ?? null) ? $payload['consoleSigningKey'] : []);
            if ($keyRaw === []) return;
            $clean = $this->validateConsoleKeyResult($keyRaw);
            $existing = $this->repo->findIdentityCredentialByTarget('console_gateway', 'console_gateway');
            $input = $operation->input;
            $secretRefId = trim((string) ($input['secretRefId'] ?? ($existing?->secretRefId ?? '')));
            if ($secretRefId !== '') $this->validateSecretRef($ctx, $secretRefId, 'console_gateway', ['secretRefId'], true);
            $keyVersion = max(1, (int) ($clean['keyVersion'] ?? ($input['keyVersion'] ?? (($existing?->keyVersion ?? 0) + 1))));
            $keyId = trim((string) ($clean['keyId'] ?? ($existing?->keyId ?? '')));
            if ($keyId === '') throw HttpException::validation(['result.consoleSigningKey.keyId' => 'Provider callback must include a signing key identifier.']);
            $fingerprint = trim((string) ($clean['fingerprintSha256'] ?? ($existing?->fingerprintSha256 ?? '')));
            if ($fingerprint === '') throw HttpException::validation(['result.consoleSigningKey.fingerprintSha256' => 'Provider callback must include a signing key fingerprint.']);
            $credential = new SkywriterCredentialIdentityDTO(
                id: $existing?->id ?? Ids::new('swcred'), targetType: 'console_gateway', targetId: 'console_gateway', siteId: '',
                status: 'active', enrollmentId: '', certificateSerial: '', fingerprintSha256: $fingerprint,
                subject: $existing?->subject ?: 'CN=skywriter-console-gateway', issuer: $existing?->issuer ?: 'CN=Skywriter Provider',
                notBefore: $existing?->notBefore ?: $now, notAfter: $existing?->notAfter ?: Dates::addSeconds($now, 90 * 86400),
                secretRefId: $secretRefId, keyRef: (string) ($input['keyRef'] ?? ($existing?->keyRef ?? '')),
                keyId: $keyId, keyVersion: $keyVersion, rotationSerial: max(1, (int) ($input['rotationSerial'] ?? (($existing?->rotationSerial ?? 0) + 1))),
                lastRotatedAt: $now, expiresAt: Dates::addSeconds($now, 90 * 86400), revokedAt: '', revokeReason: '',
                operationId: $operation->id, metadata: ['fingerprintSha256' => $fingerprint],
                createdBy: $existing?->createdBy ?: ($ctx->actorId() ?? $ctx->actorName()), updatedBy: $ctx->actorId() ?? $ctx->actorName(),
                createdAt: $existing?->createdAt ?: $now, updatedAt: $now,
            );
            $this->repo->saveIdentityCredential($credential);
            if ($secretRefId !== '') $this->rotateSecretRefMetadata($ctx, $secretRefId, $now);
            $this->publish($ctx, 'console_signing_key.rotated', $this->credentialEventPayload($credential) + ['keyId' => $keyId, 'keyVersion' => $keyVersion], 'console-signing-key-rotated-' . $keyId . '-' . $keyVersion);
            return;
        }
        if ($status === 'failed' && $operation->resourceType === 'identity') {
            $enrollmentId = trim((string) ($operation->input['enrollmentId'] ?? $operation->resourceId));
            $enrollment = $enrollmentId !== '' ? $this->repo->findEnrollment($enrollmentId) : null;
            if ($enrollment !== null && in_array($enrollment->status, ['pending', 'issued'], true)) {
                $enrollment->lastError = mb_substr((string) ($payload['error'] ?? 'Provider identity operation failed.'), 0, 500);
                $enrollment->updatedAt = $now;
                $this->repo->saveEnrollment($enrollment);
            }
        }
    }

    // ---------------------------------------------------------------- console signing key

    /** @return array<string, mixed> */
    public function consoleSigningKey(AuthContextDTO $ctx): array
    {
        $this->requireEnabled($ctx);
        $this->assertCan($ctx, 'skywriter_console_signing_key', 'read', $this->consoleKeyObject([]));
        $credential = $this->repo->findIdentityCredentialByTarget('console_gateway', 'console_gateway');
        return [
            'active' => $credential !== null && $credential->status === 'active' && $credential->keyId !== '',
            'credential' => $credential !== null ? $this->credentialView($ctx, $credential) : null,
            'permissions' => [
                'canRotate' => $this->authorization->can($ctx, 'skywriter_console_signing_key', 'rotate', ['id' => 'console-signing-key', 'scope' => 'platform']),
                'canRevoke' => $this->authorization->can($ctx, 'skywriter_console_signing_key', 'revoke', ['id' => 'console-signing-key', 'scope' => 'platform']),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public function rotateConsoleSigningKey(AuthContextDTO $ctx, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $this->rejectSecretFields($input);
        $this->assertCan($ctx, 'skywriter_console_signing_key', 'rotate', $this->consoleKeyObject([]));
        $existing = $this->repo->findIdentityCredentialByTarget('console_gateway', 'console_gateway');
        $secretRefId = trim((string) ($input['secretRefId'] ?? ''));
        if ($secretRefId === '') $secretRefId = $existing?->secretRefId ?? '';
        if ($secretRefId === '') throw HttpException::validation(['secretRefId' => 'Choose an active console_signing secret reference for the signing key.']);
        $this->validateSecretRef($ctx, $secretRefId, 'console_gateway', ['secretRefId'], true);
        $keyVersion = max(1, ($existing?->keyVersion ?? 0) + 1);
        $rotationSerial = max(1, ($existing?->rotationSerial ?? 0) + 1);
        $operation = $this->skywriter->createInternalOperation($ctx, [
            'type' => 'console.key.rotate', 'resourceType' => 'console_gateway', 'resourceId' => 'console_gateway',
            'desiredGeneration' => 1,
            'input' => ['keyVersion' => $keyVersion, 'rotationSerial' => $rotationSerial, 'secretRefId' => $secretRefId],
        ]);
        if ((string) ($operation['status'] ?? '') !== 'succeeded') throw new HttpException(502, 'console_signing_key_rotate_failed', 'The Skywriter provider failed to rotate the console signing key.');
        $keyResult = is_array($operation['result']['consoleSigningKey'] ?? null) ? $this->validateConsoleKeyResult($operation['result']['consoleSigningKey']) : [];
        $now = Dates::now();
        $keyId = trim((string) ($keyResult['keyId'] ?? '')) ?: 'csk_' . substr(hash('sha256', 'key|' . $keyVersion . '|' . $now), 0, 16);
        $fingerprint = trim((string) ($keyResult['fingerprintSha256'] ?? '')) ?: hash('sha256', 'fp:' . $keyId . '|' . $keyVersion);
        $credential = new SkywriterCredentialIdentityDTO(
            id: $existing?->id ?? Ids::new('swcred'), targetType: 'console_gateway', targetId: 'console_gateway', siteId: '',
            status: 'active', enrollmentId: '', certificateSerial: '', fingerprintSha256: $fingerprint,
            subject: 'CN=skywriter-console-gateway', issuer: 'CN=Skywriter Provider', notBefore: $now,
            notAfter: Dates::addSeconds($now, 90 * 86400), secretRefId: $secretRefId, keyRef: trim((string) ($input['keyRef'] ?? ($existing?->keyRef ?? ''))),
            keyId: $keyId, keyVersion: $keyVersion, rotationSerial: $rotationSerial, lastRotatedAt: $now,
            expiresAt: Dates::addSeconds($now, 90 * 86400), revokedAt: '', revokeReason: '', operationId: (string) ($operation['id'] ?? ''),
            metadata: ['fingerprintSha256' => $fingerprint],
            createdBy: $existing?->createdBy ?: ($ctx->actorId() ?? $ctx->actorName()), updatedBy: $ctx->actorId() ?? $ctx->actorName(),
            createdAt: $existing?->createdAt ?: $now, updatedAt: $now,
        );
        $this->repo->saveIdentityCredential($credential);
        if ($secretRefId !== '') $this->rotateSecretRefMetadata($ctx, $secretRefId, $now);
        $this->publish($ctx, 'console_signing_key.rotated', $this->credentialEventPayload($credential) + ['keyId' => $keyId, 'keyVersion' => $keyVersion], 'console-signing-key-rotated-' . $keyId . '-' . $keyVersion);
        return $this->consoleSigningKey($ctx);
    }

    /** @return array<string, mixed> */
    public function revokeConsoleSigningKey(AuthContextDTO $ctx, array $input = []): array
    {
        $this->requireEnabled($ctx); $this->assertWritable(); $this->assertControlPlane($ctx);
        $this->rejectSecretFields($input);
        $this->assertCan($ctx, 'skywriter_console_signing_key', 'revoke', $this->consoleKeyObject([]));
        $existing = $this->repo->findIdentityCredentialByTarget('console_gateway', 'console_gateway');
        if ($existing === null) throw HttpException::conflict('No console signing key metadata exists to revoke.', 'console_signing_key_missing');
        if ($existing->status === 'revoked') return $this->consoleSigningKey($ctx) + ['idempotentReplay' => true];
        $now = Dates::now();
        $reason = mb_substr(trim((string) ($input['reason'] ?? 'console_signing_key_revoked')) ?: 'console_signing_key_revoked', 0, 200);
        $operation = $this->skywriter->createInternalOperation($ctx, [
            'type' => 'identity.revoke', 'resourceType' => 'console_gateway', 'resourceId' => 'console_gateway',
            'desiredGeneration' => 1,
            'input' => ['targetType' => 'console_gateway', 'targetId' => 'console_gateway', 'reason' => $reason],
        ]);
        $existing->status = 'revoked'; $existing->revokedAt = $now; $existing->revokeReason = $reason;
        $existing->operationId = (string) ($operation['id'] ?? ''); $existing->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $existing->updatedAt = $now;
        $this->repo->saveIdentityCredential($existing);
        if ($existing->secretRefId !== '') $this->revokeSecretRefMetadata($ctx, $existing->secretRefId, $now);
        $this->publish($ctx, 'console_signing_key.revoked', $this->credentialEventPayload($existing) + ['reason' => $reason], 'console-signing-key-revoked-' . $existing->id . '-' . $now);
        return $this->consoleSigningKey($ctx);
    }

    // ---------------------------------------------------------------- production readiness

    /** @param array<string, mixed>|null $settingsOverride @return array<string, mixed> */
    public function productionReadiness(AuthContextDTO $ctx, ?array $settingsOverride = null): array
    {
        $this->requireEnabled($ctx);
        $this->assertCan($ctx, 'skywriter_production_readiness', 'read', ['id' => 'production-readiness', 'tenantId' => $ctx->tenant->id]);
        $settings = $this->appSettings->read($ctx->tenant->id, SkywriterService::SETTINGS_ID);
        if ($settingsOverride !== null) $settings = array_merge($settings, $settingsOverride);
        $mode = trim((string) ($settings['deploymentMode'] ?? 'development'));
        if (!in_array($mode, $this->configIds('deploymentModes', ['development', 'production']), true)) $mode = 'development';
        $checks = [];
        $add = function (string $id, bool $ok, string $message) use (&$checks): void {
            $checks[] = ['id' => $id, 'label' => $this->labelFor('productionReadinessChecks', $id), 'status' => $ok ? 'ok' : 'failed', 'ok' => $ok, 'message' => $message];
        };
        $providerMode = trim((string) ($settings['providerMode'] ?? 'local'));
        $add('provider_mode', $providerMode === 'http', $providerMode === 'http' ? 'Provider mode is remote HTTP.' : 'Provider mode must be http; local mock is not allowed in production.');
        $baseUrl = trim((string) ($settings['baseUrl'] ?? ''));
        $allowedHosts = is_array($settings['allowedHosts'] ?? null) ? array_values(array_filter(array_map(static fn ($v): string => strtolower(trim((string) $v)), $settings['allowedHosts']), static fn (string $v): bool => $v !== '')) : [];
        $httpsOk = false;
        if ($baseUrl !== '' && $allowedHosts !== []) {
            $parts = @parse_url($baseUrl);
            if (is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https' && !empty($parts['host']) && !isset($parts['user'], $parts['pass']) && !isset($parts['query']) && !isset($parts['fragment'])) {
                $host = strtolower(rtrim((string) $parts['host'], '.'));
                foreach ($allowedHosts as $pattern) {
                    $pattern = rtrim($pattern, '.');
                    if ($pattern === $host || (str_starts_with($pattern, '*.') && str_ends_with($host, substr($pattern, 1)) && $host !== substr($pattern, 2))) { $httpsOk = true; break; }
                }
            }
        }
        $add('provider_https', $httpsOk, $httpsOk ? 'Provider endpoint uses HTTPS and an allowlisted host.' : 'Set an HTTPS provider base URL whose host is in allowedHosts.');
        $certPath = trim((string) ($settings['mtlsCertPath'] ?? ''));
        $keyPath = trim((string) ($settings['mtlsKeyPath'] ?? ''));
        $pathOk = static fn (string $path): bool => $path !== '' && preg_match('#^/[A-Za-z0-9._/-]{1,250}$#', $path) === 1 && !str_contains($path, '..');
        $mtlsOk = $pathOk($certPath) && $pathOk($keyPath);
        $providerSecretOk = false;
        $allRefs = $this->repo->secretRefsForTenant($ctx->tenant->id);
        foreach ($allRefs as $ref) {
            if ($ref->active && $ref->provider !== 'dev_file' && in_array($ref->purpose, ['provider_api', 'mtls_client'], true)) {
                $providerSecretOk = true;
                break;
            }
        }
        $credOk = $mtlsOk || $providerSecretOk;
        $add('provider_credentials', $credOk, $credOk ? 'Provider mTLS paths or an active provider credential secret reference are configured (metadata only).' : 'Configure mounted mTLS certificate/key paths or an active non-dev provider_api/mtls_client secret reference.');
        $devRefs = array_filter($allRefs, static fn (SkywriterSecretRefDTO $ref): bool => $ref->active && $ref->provider === 'dev_file');
        $add('no_dev_secrets', $devRefs === [], $devRefs === [] ? 'No active dev_file secret references exist.' : count($devRefs) . ' active dev_file secret reference(s) must be replaced or deactivated before production.');
        $sites = array_values(array_filter($this->repo->sites(), static fn ($site): bool => $site->status !== 'retired'));
        $missingSites = [];
        foreach ($sites as $site) {
            $hasSiteCell = $this->hasActiveEnrollmentOrCredential('site_cell', '', $site->id);
            if (!$hasSiteCell) $missingSites[] = $site->name;
        }
        $siteOk = $sites !== [] && $missingSites === [];
        $add('site_credentials', $siteOk, $siteOk ? 'All active sites have active site-cell credentials or claimed enrollment.' : ($sites === [] ? 'Create a site and enroll/issue an active site-cell credential.' : 'Sites missing active credentials: ' . implode(', ', array_slice($missingSites, 0, 10))));
        $hosts = array_values(array_filter($this->repo->hosts(), static fn ($host): bool => $host->state !== 'retired'));
        $missingHosts = [];
        foreach ($hosts as $host) {
            if (!$this->hasActiveEnrollmentOrCredential('host_agent', $host->id, '')) $missingHosts[] = $host->name;
        }
        $hostOk = $hosts !== [] && $missingHosts === [];
        $add('host_credentials', $hostOk, $hostOk ? 'All active hosts have active host-agent credentials or claimed enrollment.' : ($hosts === [] ? 'Create a host and enroll/issue an active host-agent credential.' : 'Hosts missing active credentials: ' . implode(', ', array_slice($missingHosts, 0, 10))));
        $consoleKey = $this->repo->findIdentityCredentialByTarget('console_gateway', 'console_gateway');
        $consoleRef = $consoleKey !== null && $consoleKey->secretRefId !== '' ? $this->repo->findSecretRef($ctx->tenant->id, $consoleKey->secretRefId) : null;
        $consoleOk = $consoleKey !== null && $consoleKey->status === 'active' && $consoleKey->keyId !== '' && $consoleRef !== null && $consoleRef->active && $consoleRef->purpose === 'console_signing' && $consoleRef->provider !== 'dev_file';
        $add('console_signing_key', $consoleOk, $consoleOk ? 'Console signing key metadata is active with an active console_signing secret reference.' : 'Rotate/configure an active console signing key referencing an active console_signing SecretRef (not dev_file).');
        $ack = ($settings['productionAckAuthHardening'] ?? false) === true && ($settings['productionAckProviderHardening'] ?? false) === true;
        $add('operator_acknowledgement', $ack, $ack ? 'Auth hardening #13 and provider hardening #69 are acknowledged.' : 'Set both production acknowledgement flags after verifying #13 and #69 deployments.');
        $failed = array_values(array_map(static fn (array $c): string => $c['id'], array_filter($checks, static fn (array $c): bool => !$c['ok'])));
        return [
            'mode' => $mode,
            'production' => $mode === 'production',
            'enforced' => $mode === 'production',
            'ready' => $failed === [],
            'checks' => $checks,
            'failed' => $failed,
            'generatedAt' => Dates::now(),
            'boundary' => 'Metadata/presence checks only; external PKI, vault, provider TLS and host-agent deployment must still be verified independently.',
        ];
    }

    private function hasActiveEnrollmentOrCredential(string $targetType, string $targetId, string $siteId): bool
    {
        foreach ($this->repo->identityCredentials() as $credential) {
            if ($credential->status !== 'active' || $credential->targetType !== $targetType) continue;
            if ($targetId !== '' && $credential->targetId === $targetId) return true;
            if ($siteId !== '' && $credential->siteId === $siteId && $credential->targetType === 'site_cell') return true;
        }
        foreach ($this->repo->enrollments() as $enrollment) {
            if ($enrollment->status !== 'claimed' || $enrollment->targetType !== $targetType) continue;
            if ($targetId !== '' && $enrollment->targetId === $targetId) return true;
            if ($siteId !== '' && $enrollment->siteId === $siteId && $enrollment->targetType === 'site_cell') return true;
        }
        return false;
    }

    // ---------------------------------------------------------------- helpers

    private function findEnrollmentOrFail(string $id): SkywriterSiteEnrollmentDTO
    {
        $enrollment = $this->repo->findEnrollment(trim($id));
        if ($enrollment === null) throw HttpException::notFound('Skywriter enrollment not found.', 'skywriter_enrollment_not_found');
        return $enrollment;
    }

    private function normalizeEnrollmentExpiration(SkywriterSiteEnrollmentDTO $enrollment): void
    {
        if (!in_array($enrollment->status, ['pending', 'issued'], true)) return;
        if ($enrollment->expiresAt === '' || strtotime($enrollment->expiresAt) === false || strtotime($enrollment->expiresAt) > time()) return;
        $enrollment->status = 'expired';
        $enrollment->updatedAt = Dates::now();
        if (!$this->readOnly) $this->repo->saveEnrollment($enrollment);
    }

    /** @return array<string, mixed> */
    private function validateProviderCertificateResult(array $identity): array
    {
        $this->rejectSecretFields($identity);
        $errors = [];
        $validated = $this->validateCertificateInput($identity, $errors, 'result.identity.');
        if ($errors !== []) throw HttpException::validation($errors);
        return $validated;
    }

    /** @return array<string, mixed> */
    private function validateConsoleKeyResult(array $result): array
    {
        $this->rejectSecretFields($result);
        $errors = [];
        $out = [];
        $keyId = trim((string) ($result['keyId'] ?? ''));
        if ($keyId !== '' && preg_match('/^[A-Za-z0-9_.:-]{1,120}$/', $keyId) !== 1) $errors['result.consoleSigningKey.keyId'] = 'Enter a safe signing key identifier.';
        if ($keyId !== '') $out['keyId'] = $keyId;
        if (array_key_exists('fingerprintSha256', $result) && trim((string) $result['fingerprintSha256']) !== '') {
            $fp = strtolower(trim((string) $result['fingerprintSha256']));
            if (preg_match('/^[a-f0-9]{64}$/', $fp) !== 1) $errors['result.consoleSigningKey.fingerprintSha256'] = 'Fingerprint must be a 64-character SHA-256 hex value.';
            else $out['fingerprintSha256'] = $fp;
        }
        if (array_key_exists('keyVersion', $result)) {
            if (!is_numeric($result['keyVersion']) || (int) $result['keyVersion'] < 1) $errors['result.consoleSigningKey.keyVersion'] = 'Key version must be a positive integer.';
            else $out['keyVersion'] = (int) $result['keyVersion'];
        }
        if ($errors !== []) throw HttpException::validation($errors);
        return $out;
    }

    /** @return array<string, mixed> */
    private function validateCertificateInput(array $input, array &$errors, string $prefix = 'certificate.'): array
    {
        $out = [];
        $allowed = ['serial', 'fingerprintSha256', 'subject', 'issuer', 'notBefore', 'notAfter', 'secretRefId', 'keyRef', 'rotationSerial', 'status', 'targetType', 'targetId'];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $input)) continue;
            if (!is_scalar($input[$key])) {
                if (in_array($key, ['rotationSerial', 'status', 'targetType', 'targetId'], true)) continue;
                $errors[$prefix . $key] = 'Certificate metadata field must be a string.';
                continue;
            }
            $value = trim((string) $input[$key]);
            if ($value === '') continue;
            if (preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $value) === 1) {
                $errors[$prefix . $key] = 'Private key material is not accepted; provide certificate metadata references only.';
                continue;
            }
            if (mb_strlen($value) > 300 && !in_array($key, ['rotationSerial'], true)) { $errors[$prefix . $key] = 'Certificate metadata field is too long.'; continue; }
            if (in_array($key, ['notBefore', 'notAfter'], true)) {
                if (strtotime($value) === false) { $errors[$prefix . $key] = 'Enter a valid ISO date/time.'; continue; }
                $value = Dates::normalize($value);
            }
            if ($key === 'serial' && preg_match('/^[A-Fa-f0-9:._-]{1,160}$/', $value) !== 1) { $errors[$prefix . $key] = 'Enter a safe hexadecimal certificate serial.'; continue; }
            if ($key === 'fingerprintSha256') {
                $value = strtolower($value);
                if (preg_match('/^[a-f0-9]{64}$/', $value) !== 1) { $errors[$prefix . $key] = 'Fingerprint must be a 64-character SHA-256 hex value.'; continue; }
            }
            if (in_array($key, ['subject', 'issuer'], true) && preg_match('/[\x00-\x1F\x7F]/', $value) === 1) { $errors[$prefix . $key] = 'Certificate subject/issuer must be single-line text.'; continue; }
            if ($key === 'rotationSerial' && (!is_numeric($value) || (int) $value < 1)) { $errors[$prefix . $key] = 'Rotation serial must be a positive integer.'; continue; }
            if ($key === 'rotationSerial') $value = (int) $value;
            if ($key === 'status' && !in_array($value, SkywriterCredentialIdentityDTO::STATUSES, true)) { $errors[$prefix . $key] = 'Select a valid credential status.'; continue; }
            if ($key === 'targetType' && !in_array($value, SkywriterCredentialIdentityDTO::TARGET_TYPES, true)) { $errors[$prefix . $key] = 'Select a valid credential target type.'; continue; }
            if ($key === 'targetId' && preg_match('/^[A-Za-z0-9_.:-]{1,160}$/', $value) !== 1) { $errors[$prefix . $key] = 'Enter a safe target identifier.'; continue; }
            $out[$key] = $value;
        }
        if (isset($out['notBefore'], $out['notAfter']) && strtotime((string) $out['notAfter']) <= strtotime((string) $out['notBefore'])) {
            $errors[$prefix . 'notAfter'] = 'Certificate expiry must be after its start time.';
        }
        return $out;
    }

    /** @param array<string, mixed> $identity @return array<string, mixed> */
    private function certificateFromResult(array $identity): array
    {
        $allowed = ['targetType', 'targetId', 'serial', 'fingerprintSha256', 'subject', 'issuer', 'notBefore', 'notAfter', 'secretRefId', 'keyRef', 'rotationSerial', 'status'];
        $out = [];
        foreach ($allowed as $key) {
            if (isset($identity[$key]) && (is_scalar($identity[$key]) || is_int($identity[$key]))) {
                $value = $identity[$key];
                if (is_string($value)) $value = mb_substr(trim($value), 0, 300);
                if ($key === 'fingerprintSha256' && $value !== '' && preg_match('/^[a-f0-9]{64}$/i', (string) $value) !== 1) continue;
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $identity */
    private function upsertCredential(AuthContextDTO $ctx, string $targetType, string $targetId, string $siteId, array $identity, string $secretRefId, string $enrollmentId, string $status, string $now, string $operationId, string $keyRef = '', int $rotationSerial = 0): SkywriterCredentialIdentityDTO
    {
        $existing = $this->repo->findIdentityCredentialByTarget($targetType, $targetId);
        $serial = trim((string) ($identity['serial'] ?? ($existing?->certificateSerial ?? '')));
        $fingerprint = trim((string) ($identity['fingerprintSha256'] ?? ($existing?->fingerprintSha256 ?? '')));
        $subject = trim((string) ($identity['subject'] ?? ($existing?->subject ?? ('CN=' . $targetId))));
        $issuer = trim((string) ($identity['issuer'] ?? ($existing?->issuer ?? 'CN=Skywriter Provider')));
        $notBefore = trim((string) ($identity['notBefore'] ?? ($existing?->notBefore ?? $now)));
        $notAfter = trim((string) ($identity['notAfter'] ?? ($existing?->notAfter ?? Dates::addSeconds($now, 90 * 86400))));
        $rotation = max($rotationSerial, (int) ($identity['rotationSerial'] ?? 0), ($existing?->rotationSerial ?? 0));
        $id = $existing?->id ?? Ids::new('swcred');
        $credential = new SkywriterCredentialIdentityDTO(
            id: $id, targetType: $targetType, targetId: $targetId, siteId: $siteId, status: $status,
            enrollmentId: $enrollmentId !== '' ? $enrollmentId : ($existing?->enrollmentId ?? ''),
            certificateSerial: $serial, fingerprintSha256: $fingerprint, subject: $subject, issuer: $issuer,
            notBefore: $notBefore, notAfter: $notAfter, secretRefId: $secretRefId !== '' ? $secretRefId : ($existing?->secretRefId ?? ''),
            keyRef: $keyRef !== '' ? $keyRef : ($existing?->keyRef ?? ''), keyId: $existing?->keyId ?? '',
            keyVersion: $existing?->keyVersion ?? 0, rotationSerial: $rotation, lastRotatedAt: $now,
            expiresAt: $notAfter, revokedAt: '', revokeReason: '', operationId: $operationId,
            metadata: array_filter(['fingerprintSha256' => $fingerprint, 'enrollmentId' => $enrollmentId], static fn ($v): bool => $v !== ''),
            createdBy: $existing?->createdBy ?: ($ctx->actorId() ?? $ctx->actorName()), updatedBy: $ctx->actorId() ?? $ctx->actorName(),
            createdAt: $existing?->createdAt ?: $now, updatedAt: $now,
        );
        $this->repo->saveIdentityCredential($credential);
        return $credential;
    }

    private function markCredentialRevoked(AuthContextDTO $ctx, string $targetType, string $targetId, string $reason, string $now, string $operationId): ?SkywriterCredentialIdentityDTO
    {
        $credential = $this->repo->findIdentityCredentialByTarget($targetType, $targetId);
        if ($credential === null) return null;
        $credential->status = 'revoked'; $credential->revokedAt = $now; $credential->revokeReason = mb_substr($reason, 0, 200);
        $credential->operationId = $operationId; $credential->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $credential->updatedAt = $now;
        $this->repo->saveIdentityCredential($credential);
        if ($credential->secretRefId !== '') $this->revokeSecretRefMetadata($ctx, $credential->secretRefId, $now);
        return $credential;
    }

    private function revokeEnrollmentsForTarget(AuthContextDTO $ctx, string $targetType, string $targetId, string $reason, string $now): void
    {
        foreach ($this->repo->enrollments() as $enrollment) {
            if ($enrollment->targetType === $targetType && $enrollment->targetId === $targetId && in_array($enrollment->status, ['pending', 'issued'], true)) {
                $enrollment->status = 'revoked'; $enrollment->revokedAt = $now; $enrollment->revokedBy = $ctx->actorId() ?? $ctx->actorName();
                $enrollment->revocationReason = mb_substr($reason, 0, 200); $enrollment->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $enrollment->updatedAt = $now;
                $this->repo->saveEnrollment($enrollment);
                $this->publish($ctx, 'enrollment.revoked', $this->enrollmentEventPayload($enrollment) + ['revocationReason' => $enrollment->revocationReason], 'enrollment-revoked-' . $enrollment->id . '-' . $now);
            }
        }
    }

    /** @param string[] $field */
    private function validateSecretRef(AuthContextDTO $ctx, string $secretRefId, string $targetType, array $errorKeys, bool $requireConsolePurpose = false): SkywriterSecretRefDTO
    {
        $ref = $this->repo->findSecretRef($ctx->tenant->id, $secretRefId);
        if ($ref === null) throw HttpException::validation([$errorKeys[0] => 'Choose an existing Skywriter secret reference in the active tenant.']);
        if (!$ref->active) throw HttpException::validation([$errorKeys[0] => 'Choose an active Skywriter secret reference.']);
        if ($ref->provider === 'dev_file') throw HttpException::validation([$errorKeys[0] => 'dev_file secret references are not allowed for production identity credentials.']);
        if ($requireConsolePurpose && $ref->purpose !== 'console_signing') throw HttpException::validation([$errorKeys[0] => 'Console signing keys require a secret reference with purpose console_signing.']);
        return $ref;
    }

    private function rotateSecretRefMetadata(AuthContextDTO $ctx, string $secretRefId, string $now): void
    {
        $ref = $this->repo->findSecretRef($ctx->tenant->id, $secretRefId);
        if ($ref === null) return;
        $ref->version = is_numeric($ref->version) && $ref->version !== '' ? (string) ((int) $ref->version + 1) : ($ref->version !== '' ? $ref->version . '.1' : '1');
        $ref->lastRotatedAt = $now;
        if ($ref->rotationPolicyDays > 0) $ref->expiresAt = Dates::addSeconds($now, $ref->rotationPolicyDays * 86400);
        $ref->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $ref->updatedAt = $now;
        $this->repo->saveSecretRef($ref);
        $this->publish($ctx, 'secret_ref.updated', ['secretRefId' => $ref->id, 'secretRefName' => $ref->name, 'provider' => $ref->provider, 'purpose' => $ref->purpose, 'scope' => $ref->scope, 'active' => $ref->active, 'rotationPolicyDays' => $ref->rotationPolicyDays, 'expiresAt' => $ref->expiresAt], 'secret-ref-rotated-' . $ref->id . '-' . $now);
    }

    private function revokeSecretRefMetadata(AuthContextDTO $ctx, string $secretRefId, string $now): void
    {
        $ref = $this->repo->findSecretRef($ctx->tenant->id, $secretRefId);
        if ($ref === null) return;
        $ref->active = false; $ref->updatedBy = $ctx->actorId() ?? $ctx->actorName(); $ref->updatedAt = $now;
        $this->repo->saveSecretRef($ref);
        $this->publish($ctx, 'secret_ref.deactivated', ['secretRefId' => $ref->id, 'secretRefName' => $ref->name, 'provider' => $ref->provider, 'purpose' => $ref->purpose, 'scope' => $ref->scope, 'active' => false], 'secret-ref-deactivated-' . $ref->id . '-' . $now);
    }

    /** @return array<string, mixed> */
    private function enrollmentEventPayload(SkywriterSiteEnrollmentDTO $enrollment): array
    {
        return ['enrollmentId' => $enrollment->id, 'siteId' => $enrollment->siteId, 'targetType' => $enrollment->targetType, 'targetId' => $enrollment->targetId, 'status' => $enrollment->status, 'tokenPrefix' => $enrollment->tokenPrefix, 'expiresAt' => $enrollment->expiresAt, 'uses' => $enrollment->uses, 'maxUses' => $enrollment->maxUses, 'description' => $enrollment->description];
    }

    /** @return array<string, mixed> */
    private function credentialEventPayload(SkywriterCredentialIdentityDTO $credential): array
    {
        return ['credentialId' => $credential->id, 'targetType' => $credential->targetType, 'targetId' => $credential->targetId, 'siteId' => $credential->siteId, 'status' => $credential->status, 'certificateSerial' => $credential->certificateSerial, 'fingerprintSha256' => $credential->fingerprintSha256, 'subject' => $credential->subject, 'issuer' => $credential->issuer, 'notBefore' => $credential->notBefore, 'notAfter' => $credential->notAfter, 'secretRefId' => $credential->secretRefId, 'keyRef' => $credential->keyRef, 'keyId' => $credential->keyId, 'keyVersion' => $credential->keyVersion, 'rotationSerial' => $credential->rotationSerial, 'lastRotatedAt' => $credential->lastRotatedAt, 'expiresAt' => $credential->expiresAt, 'revokeReason' => $credential->revokeReason];
    }
}
