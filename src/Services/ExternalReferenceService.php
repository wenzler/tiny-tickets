<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\ProjectReferenceContractInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\TinyTicketsContractInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\ExternalReferenceDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\ProviderApiContract;

/**
 * Tenant-scoped external references from a local object to an opaque object on
 * another installation. Remote ids are never resolved against local
 * repositories; only the local owner is validated through owning-app
 * contracts. Links are natural-key idempotent, audited and keep a safe cached
 * projection when remote records disappear or become unreachable.
 */
final class ExternalReferenceService
{
    public const FILE = 'federation_external_references.json';
    public const DEFAULT_DOC = ['version' => 1, 'references' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly ?AuthorizationService $authorization = null,
        private readonly ?AppGrantService $grants = null,
        private readonly ?TinyTicketsContractInterface $tickets = null,
        private readonly ?ProjectReferenceContractInterface $projects = null,
        private readonly ?ItsmConfig $itsm = null,
        private readonly ?FederationPeerService $peers = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function config(): array
    {
        return ProviderApiContract::fromConfig($this->itsm?->get('federation', []) ?? []);
    }

    /** @return array{items:array<int,array<string,mixed>>,total:int} */
    public function listReferences(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requirePermission($ctx, 'read');
        $ownerType = trim((string) ($filters['ownerType'] ?? ''));
        $ownerId = trim((string) ($filters['ownerId'] ?? ''));
        $installId = trim((string) ($filters['installId'] ?? ''));
        $objectType = trim((string) ($filters['objectType'] ?? ''));
        $objectId = trim((string) ($filters['objectId'] ?? ''));
        $items = [];
        foreach ($this->rows($ctx->tenant->id) as $ref) {
            if ($ownerType !== '' && $ref->ownerType !== $ownerType) {
                continue;
            }
            if ($ownerId !== '' && $ref->ownerId !== $ownerId) {
                continue;
            }
            if ($installId !== '' && $ref->installId !== $installId) {
                continue;
            }
            if ($objectType !== '' && $ref->objectType !== $objectType) {
                continue;
            }
            if ($objectId !== '' && $ref->objectId !== $objectId) {
                continue;
            }
            $items[] = $this->publicRow($ref);
        }
        usort($items, static fn (array $a, array $b): int => strcmp((string) ($b['updatedAt'] ?? ''), (string) ($a['updatedAt'] ?? '')));
        return ['items' => $items, 'total' => count($items)];
    }

    /** @return array<string,mixed> */
    public function showReference(AuthContextDTO $ctx, string $id): array
    {
        $this->requirePermission($ctx, 'read');
        return $this->publicRow($this->findOrFail($ctx->tenant->id, $id));
    }

    /** @return array<int, array<string,mixed>> */
    public function forOwner(string $tenantId, string $ownerType, string $ownerId, ?string $installId = null): array
    {
        $out = [];
        foreach ($this->rows($tenantId) as $ref) {
            if ($ref->ownerType !== $ownerType || $ref->ownerId !== $ownerId) {
                continue;
            }
            if ($installId !== null && $installId !== '' && $ref->installId !== $installId) {
                continue;
            }
            $out[] = $this->publicRow($ref);
        }
        return $out;
    }

    /**
     * Direct tenant administration link (requires core:federation.manage).
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function link(AuthContextDTO $ctx, string $ownerType, string $ownerId, array $input): array
    {
        $this->requirePermission($ctx, 'link');
        $this->assertWritable();
        $remote = $this->validateRemote($input, $ctx, null);
        $this->assertLocalOwner($ctx->tenant->id, $ownerType, $ownerId);
        return $this->persistLink($ctx, $ownerType, $ownerId, $remote, (string) ($input['idempotencyKey'] ?? ''), null, 'local');
    }

    /**
     * Provider-operation link where the calling provider API already enforced
     * app grants, peer trust and local owner visibility.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function linkFromProvider(AuthContextDTO $ctx, string $ownerType, string $ownerId, array $input, ?string $idempotencyKey = null, ?string $peerId = null): array
    {
        $this->assertWritable();
        $remote = $this->validateRemote($input, $ctx, $peerId);
        $this->assertLocalOwner($ctx->tenant->id, $ownerType, $ownerId);
        $key = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? trim($idempotencyKey)
            : trim((string) ($input['idempotencyKey'] ?? ''));
        if ($key !== '' && (strlen($key) > 200 || preg_match('/[\x00-\x1F\x7F]/', $key) === 1)) {
            throw HttpException::validation(['idempotencyKey' => 'Idempotency key must be a single line of 200 characters or fewer.']);
        }
        return $this->persistLink($ctx, $ownerType, $ownerId, $remote, $key, $peerId, 'provider');
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function unlink(AuthContextDTO $ctx, string $ownerType, string $ownerId, array $input): array
    {
        $this->requirePermission($ctx, 'unlink');
        $this->assertWritable();
        return $this->removeLink($ctx, $ownerType, $ownerId, $input, null);
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function unlinkFromProvider(AuthContextDTO $ctx, string $ownerType, string $ownerId, array $input, ?string $peerId = null): array
    {
        $this->assertWritable();
        return $this->removeLink($ctx, $ownerType, $ownerId, $input, $peerId);
    }

    /**
     * Re-read the remote object through an active outbound peer and refresh the
     * cached projection. On remote failure the cached reference stays intact
     * and a stable error is thrown.
     *
     * @return array<string,mixed>
     */
    public function refreshReference(AuthContextDTO $ctx, string $id, ?\TinyTickets\Contracts\HttpTransportInterface $transport = null): array
    {
        $this->requirePermission($ctx, 'refresh');
        $this->assertWritable();
        if ($this->peers === null) {
            throw new HttpException(500, 'server_error', 'Federation peer service is not configured.');
        }
        $ref = $this->findOrFail($ctx->tenant->id, $id);
        $peer = $this->peers->findOutboundPeerByInstallId($ctx->tenant->id, $ref->installId);
        if ($peer === null) {
            throw new HttpException(404, 'external_reference_peer_not_found', 'No outbound peer is configured for this external reference.', [
                'referenceId' => $ref->id,
                'installId' => $ref->installId,
            ]);
        }
        if (!$peer->active) {
            throw HttpException::forbidden('This connected installation peer is disabled.', 'peer_disabled');
        }
        $operation = null;
        $params = [];
        if (in_array($ref->objectType, ['incident', 'ticket'], true) && $this->peers->operationExists($peer->providerApp, 'incidents.read')) {
            $operation = 'incidents.read';
            $params = ['incidentId' => $ref->objectId];
        } elseif ($ref->objectType === 'project' && $this->peers->operationExists($peer->providerApp, 'projects.show')) {
            $operation = 'projects.show';
            $params = ['projectId' => $ref->objectId];
        } elseif ($ref->objectType === 'work_item' && $this->peers->operationExists($peer->providerApp, 'work_items.list')) {
            $operation = 'work_items.list';
            $params = ['id' => $ref->objectId];
        }
        if ($operation === null) {
            throw new HttpException(409, 'external_reference_refresh_unsupported', 'This remote object type cannot be refreshed through a provider operation.', [
                'referenceId' => $ref->id,
                'objectType' => $ref->objectType,
            ]);
        }
        try {
            $remote = $this->peers->callPeer($ctx, $peer->id, $operation, $params, $transport);
            if ($operation === 'work_items.list') {
                $rows = is_array($remote['rows'] ?? null) ? $remote['rows'] : (is_array($remote['items'] ?? null) ? $remote['items'] : []);
                $remote = null;
                foreach ($rows as $row) {
                    if (is_array($row) && (($row['id'] ?? '') === $ref->objectId)) {
                        $remote = $row;
                        break;
                    }
                }
                if ($remote === null) {
                    throw HttpException::notFound('The remote object no longer exists or is not accessible.', 'ticket_not_found');
                }
            }
        } catch (HttpException $e) {
            $this->recordRefreshError($ctx->tenant->id, $ref->id, $e->errorCode);
            if ($e->status === 404) {
                throw new HttpException(404, 'external_reference_remote_not_found', 'The remote object no longer exists or is not accessible.', [
                    'referenceId' => $ref->id,
                    'objectType' => $ref->objectType,
                    'objectId' => $ref->objectId,
                    'remoteCode' => $e->errorCode,
                ]);
            }
            throw $e;
        }
        $projection = $this->sanitizeStoredProjection(is_array($remote) ? $remote : []);
        $now = Dates::now();
        $updated = null;
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, function (array &$doc) use ($ref, $projection, $now, &$updated): void {
            $rows = is_array($doc['references'] ?? null) ? array_values($doc['references']) : [];
            foreach ($rows as $index => $row) {
                if (!is_array($row) || ($row['id'] ?? '') !== $ref->id) {
                    continue;
                }
                $row['projection'] = $projection;
                $row['lastVerifiedAt'] = $now;
                $row['lastRefreshAt'] = $now;
                $row['lastRefreshError'] = null;
                $row['updatedAt'] = $now;
                $rows[$index] = $row;
                $updated = ExternalReferenceDTO::fromArray($row);
                break;
            }
            $doc['version'] = 1;
            $doc['references'] = $rows;
            $doc['updatedAt'] = $now;
        }, self::DEFAULT_DOC);
        if ($updated === null) {
            throw HttpException::notFound('External reference not found.', 'external_reference_not_found');
        }
        $this->audit($ctx, 'refreshed', $updated);
        return ['reference' => $this->publicRow($updated), 'remote' => $updated->projection, 'stale' => false];
    }

    /**
     * Full-export section for references. Peer configuration/credentials are
     * deliberately not exported.
     *
     * @return array<int,array<string,mixed>>
     */
    public function exportForTransfer(string $tenantId): array
    {
        return array_map(static fn (ExternalReferenceDTO $ref): array => $ref->toArray(), $this->rows($tenantId));
    }

    /**
     * Clone/import references after local owners have been re-keyed. Remote ids
     * stay opaque and unchanged; local owner ids are remapped by caller.
     *
     * @param array<int,mixed> $rows
     * @param callable(string,string):?string $mapOwner
     * @return array{count:int,warnings:array<int,string>}
     */
    public function importForTransfer(string $targetTenantId, array $rows, callable $mapOwner, string $importedById, bool $dryRun = false): array
    {
        $warnings = [];
        $prepared = [];
        $limit = $this->config()['limits']['maxReferencesPerTenant'];
        foreach ($rows as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $ownerType = strtolower(trim((string) ($raw['ownerType'] ?? '')));
            $oldOwnerId = trim((string) ($raw['ownerId'] ?? ''));
            $newOwnerId = $oldOwnerId !== '' ? $mapOwner($ownerType, $oldOwnerId) : null;
            if ($newOwnerId === null || $newOwnerId === '') {
                $warnings[] = sprintf('Skipped external reference to %s %s: the local owner was not imported.', $ownerType, $oldOwnerId);
                continue;
            }
            try {
                $internal = $this->normalizeImportedRemote($raw);
            } catch (\Throwable $e) {
                $warnings[] = 'Skipped an invalid external reference: ' . $e->getMessage();
                continue;
            }
            if (count($prepared) >= $limit) {
                $warnings[] = 'External reference import stopped at the tenant limit.';
                break;
            }
            $now = Dates::now();
            $prepared[] = (new ExternalReferenceDTO(
                id: Ids::new('xref'),
                tenantId: $targetTenantId,
                ownerType: $ownerType,
                ownerId: $newOwnerId,
                installId: $internal['installId'],
                remoteTenant: $internal['remoteTenant'],
                remoteTenantId: $internal['remoteTenantId'],
                objectType: $internal['objectType'],
                objectId: $internal['objectId'],
                url: $internal['url'],
                label: $internal['label'],
                projection: $internal['projection'],
                peerId: null,
                source: (string) ($raw['source'] ?? 'local') === 'provider' ? 'provider' : 'local',
                linkedById: $importedById !== '' ? $importedById : null,
                linkedByName: null,
                idempotencyKey: null,
                createdAt: is_string($raw['createdAt'] ?? null) && $raw['createdAt'] !== '' ? $raw['createdAt'] : $now,
                updatedAt: $now,
                lastVerifiedAt: is_string($raw['lastVerifiedAt'] ?? null) && $raw['lastVerifiedAt'] !== '' ? $raw['lastVerifiedAt'] : null,
                lastRefreshAt: is_string($raw['lastRefreshAt'] ?? null) && $raw['lastRefreshAt'] !== '' ? $raw['lastRefreshAt'] : null,
                lastRefreshError: null,
            ))->toArray();
        }
        if (!$dryRun && $prepared !== []) {
            $this->store->mutateTenant($targetTenantId, self::FILE, static function (array &$doc) use ($prepared): void {
                $existing = is_array($doc['references'] ?? null) ? array_values($doc['references']) : [];
                foreach ($prepared as $row) {
                    $natural = self::naturalKey($row);
                    $duplicate = false;
                    foreach ($existing as $current) {
                        if (is_array($current) && self::naturalKey($current) === $natural) {
                            $duplicate = true;
                            break;
                        }
                    }
                    if (!$duplicate) {
                        $existing[] = $row;
                    }
                }
                $doc['version'] = 1;
                $doc['references'] = $existing;
                $doc['updatedAt'] = Dates::now();
            }, self::DEFAULT_DOC);
        }
        return ['count' => count($prepared), 'warnings' => $warnings];
    }

    /** @return array<string,mixed> */
    public function publicRow(ExternalReferenceDTO $ref): array
    {
        return [
            'id' => $ref->id,
            'ownerType' => $ref->ownerType,
            'ownerId' => $ref->ownerId,
            'installId' => $ref->installId,
            'remoteTenant' => $ref->remoteTenant,
            'remoteTenantId' => $ref->remoteTenantId,
            'objectType' => $ref->objectType,
            'objectId' => $ref->objectId,
            'url' => $ref->url,
            'label' => $ref->label,
            'projection' => $ref->projection,
            'peerId' => $ref->peerId,
            'source' => $ref->source,
            'linkedById' => $ref->linkedById,
            'linkedByName' => $ref->linkedByName,
            'idempotencyKey' => $ref->idempotencyKey,
            'createdAt' => $ref->createdAt,
            'updatedAt' => $ref->updatedAt,
            'lastVerifiedAt' => $ref->lastVerifiedAt,
            'lastRefreshAt' => $ref->lastRefreshAt,
            'lastRefreshError' => $ref->lastRefreshError,
            'stale' => $this->isStale($ref),
        ];
    }

    /**
     * @param array<string,mixed> $remote
     * @return array<string,mixed>
     */
    private function persistLink(
        AuthContextDTO $ctx,
        string $ownerType,
        string $ownerId,
        array $remote,
        string $idempotencyKey,
        ?string $peerId,
        string $source,
    ): array {
        $tenantId = $ctx->tenant->id;
        $now = Dates::now();
        $created = false;
        $idempotent = false;
        $stored = null;
        $limit = $this->config()['limits']['maxReferencesPerTenant'];
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use (
            $ctx,
            $tenantId,
            $ownerType,
            $ownerId,
            $remote,
            $idempotencyKey,
            $peerId,
            $source,
            $now,
            $limit,
            &$created,
            &$idempotent,
            &$stored
        ): void {
            $rows = is_array($doc['references'] ?? null) ? array_values($doc['references']) : [];
            $natural = implode('|', [$tenantId, $ownerType, $ownerId, $remote['installId'], $remote['remoteTenant'], $remote['objectType'], $remote['objectId']]);
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                if (self::naturalKey($row) === $natural) {
                    $stored = $row;
                    $created = false;
                    $idempotent = true;
                    return;
                }
            }
            if ($idempotencyKey !== '') {
                foreach ($rows as $row) {
                    if (is_array($row) && ($row['idempotencyKey'] ?? null) === $idempotencyKey) {
                        throw new HttpException(409, 'idempotency_conflict', 'This idempotency key was already used for a different external reference.', [
                            'idempotencyKey' => $idempotencyKey,
                            'referenceId' => (string) ($row['id'] ?? ''),
                        ]);
                    }
                }
            }
            if (count($rows) >= $limit) {
                throw new HttpException(409, 'external_reference_limit_reached', 'The tenant external-reference limit has been reached.', ['limit' => $limit]);
            }
            $row = (new ExternalReferenceDTO(
                id: Ids::new('xref'),
                tenantId: $tenantId,
                ownerType: $ownerType,
                ownerId: $ownerId,
                installId: $remote['installId'],
                remoteTenant: $remote['remoteTenant'],
                remoteTenantId: $remote['remoteTenantId'],
                objectType: $remote['objectType'],
                objectId: $remote['objectId'],
                url: $remote['url'],
                label: $remote['label'],
                projection: $remote['projection'],
                peerId: $peerId,
                source: $source,
                linkedById: $ctx->actorId(),
                linkedByName: $ctx->actorName(),
                idempotencyKey: $idempotencyKey !== '' ? $idempotencyKey : null,
                createdAt: $now,
                updatedAt: $now,
                lastVerifiedAt: $now,
                lastRefreshAt: null,
                lastRefreshError: null,
            ))->toArray();
            $rows[] = $row;
            $doc['version'] = 1;
            $doc['references'] = $rows;
            $doc['updatedAt'] = $now;
            $stored = $row;
            $created = true;
        }, self::DEFAULT_DOC);
        if ($stored === null) {
            throw new HttpException(500, 'server_error', 'External reference could not be stored.');
        }
        $dto = ExternalReferenceDTO::fromArray($stored);
        if ($created) {
            $this->audit($ctx, 'linked', $dto);
        }
        return [
            'reference' => $this->publicRow($dto),
            'created' => $created,
            'idempotent' => $idempotent,
        ];
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    private function removeLink(AuthContextDTO $ctx, string $ownerType, string $ownerId, array $input, ?string $peerId): array
    {
        $tenantId = $ctx->tenant->id;
        $referenceId = trim((string) ($input['referenceId'] ?? $input['id'] ?? ''));
        $installId = trim((string) ($input['installId'] ?? ''));
        $remoteTenant = trim((string) ($input['remoteTenant'] ?? ''));
        $objectType = trim((string) ($input['objectType'] ?? ''));
        $objectId = trim((string) ($input['objectId'] ?? ''));
        $peerInstallId = $ctx->peerInstallId;
        if ($ctx->isActorless() && $peerInstallId !== null && $peerInstallId !== '') {
            if ($installId !== '' && $installId !== $peerInstallId) {
                throw HttpException::forbidden('The remote installation identity does not match this trusted peer.', 'peer_identity_mismatch');
            }
            $installId = $peerInstallId;
        }
        $removed = null;
        $already = false;
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use (
            $tenantId,
            $ownerType,
            $ownerId,
            $referenceId,
            $installId,
            $remoteTenant,
            $objectType,
            $objectId,
            $peerInstallId,
            &$removed,
            &$already
        ): void {
            $rows = is_array($doc['references'] ?? null) ? array_values($doc['references']) : [];
            $kept = [];
            $matched = false;
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $isOwner = ($row['ownerType'] ?? '') === $ownerType && ($row['ownerId'] ?? '') === $ownerId;
                $isScope = $peerInstallId === null || $peerInstallId === '' || ($row['installId'] ?? '') === $peerInstallId;
                $matches = $isOwner && $isScope;
                if ($referenceId !== '') {
                    $matches = $matches && ($row['id'] ?? '') === $referenceId;
                } else {
                    $matches = $matches
                        && ($installId === '' || ($row['installId'] ?? '') === $installId)
                        && ($remoteTenant === '' || ($row['remoteTenant'] ?? '') === $remoteTenant)
                        && ($objectType === '' || ($row['objectType'] ?? '') === $objectType)
                        && ($objectId === '' || ($row['objectId'] ?? '') === $objectId);
                }
                if ($matches && !$matched) {
                    $matched = true;
                    $removed = $row;
                    continue;
                }
                $kept[] = $row;
            }
            if (!$matched) {
                if ($referenceId === '') {
                    $already = true;
                    return;
                }
                throw HttpException::notFound('External reference not found.', 'external_reference_not_found');
            }
            $doc['version'] = 1;
            $doc['references'] = $kept;
            $doc['updatedAt'] = Dates::now();
        }, self::DEFAULT_DOC);
        if ($removed !== null) {
            $dto = ExternalReferenceDTO::fromArray($removed);
            $this->audit($ctx, 'unlinked', $dto);
            return ['unlinked' => true, 'alreadyUnlinked' => false, 'reference' => $this->publicRow($dto)];
        }
        return ['unlinked' => false, 'alreadyUnlinked' => true, 'reference' => null];
    }

    /**
     * @param array<string,mixed> $input
     * @param array<string,mixed> $settings
     * @return array<string,mixed>
     */
    private function validateRemote(array $input, AuthContextDTO $ctx, ?string $peerId): array
    {
        $settings = $this->config();
        $errors = [];
        $installId = trim((string) ($input['installId'] ?? ''));
        $peerInstallId = $ctx->peerInstallId;
        if ($peerInstallId !== null && $peerInstallId !== '') {
            if ($installId !== '' && $installId !== $peerInstallId) {
                throw HttpException::forbidden('The remote installation identity does not match this trusted peer.', 'peer_identity_mismatch');
            }
            $installId = $peerInstallId;
        }
        if ($installId === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{1,120}$/', $installId) !== 1) {
            $errors['installId'] = 'Enter a valid remote installation identifier.';
        }
        $remoteTenant = trim((string) ($input['remoteTenant'] ?? $input['remoteTenantSlug'] ?? $input['remoteTenantId'] ?? ''));
        $remoteTenantId = trim((string) ($input['remoteTenantId'] ?? ''));
        if ($remoteTenant === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,119}$/', $remoteTenant) !== 1) {
            $errors['remoteTenant'] = 'Enter the remote tenant id or slug.';
        }
        if ($remoteTenantId !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,119}$/', $remoteTenantId) !== 1) {
            $errors['remoteTenantId'] = 'Remote tenant id contains unsupported characters.';
        }
        $objectType = strtolower(trim((string) ($input['objectType'] ?? '')));
        if ($objectType === '' || !in_array($objectType, $settings['remoteObjectTypes'], true)) {
            $errors['objectType'] = 'Select a supported remote object type.';
        }
        $objectId = trim((string) ($input['objectId'] ?? ''));
        if ($objectId === '' || strlen($objectId) > 160 || preg_match('/[\x00-\x1F\x7F]/', $objectId) === 1) {
            $errors['objectId'] = 'Remote object id must be a single-line identifier of 160 characters or fewer.';
        }
        $url = trim((string) ($input['url'] ?? ''));
        if ($url !== '') {
            $parts = @parse_url($url);
            if (
                strlen($url) > 2048
                || !is_array($parts)
                || !isset($parts['scheme'], $parts['host'])
                || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)
                || isset($parts['user'])
                || isset($parts['pass'])
                || preg_match('/[\x00-\x1F\x7F]/', $url) === 1
            ) {
                $errors['url'] = 'Enter a valid http(s) URL without embedded credentials.';
            }
        }
        $label = trim((string) ($input['label'] ?? ''));
        if ($label !== '' && (mb_strlen($label) > 200 || preg_match('/[\x00-\x1F\x7F]/', $label) === 1)) {
            $errors['label'] = 'Label must be 200 characters or fewer.';
        }
        $projection = [];
        if (array_key_exists('projection', $input) && $input['projection'] !== null) {
            if (!is_array($input['projection'])) {
                $errors['projection'] = 'Projection metadata must be an object.';
            } else {
                try {
                    $projection = $this->sanitizeProjection($input['projection'], true);
                } catch (\Throwable $e) {
                    $errors['projection'] = $e->getMessage();
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return [
            'installId' => $installId,
            'remoteTenant' => $remoteTenant,
            'remoteTenantId' => $remoteTenantId !== '' ? $remoteTenantId : null,
            'objectType' => $objectType,
            'objectId' => $objectId,
            'url' => $url !== '' ? $url : null,
            'label' => $label !== '' ? $label : null,
            'projection' => $projection,
        ];
    }

    private function assertLocalOwner(string $tenantId, string $ownerType, string $ownerId): void
    {
        $settings = $this->config();
        $ownerType = strtolower(trim($ownerType));
        if ($ownerType === '' || !in_array($ownerType, $settings['localOwnerTypes'], true)) {
            throw HttpException::validation(['ownerType' => 'Select a supported local owner type.']);
        }
        if ($ownerId === '' || strlen($ownerId) > 160 || preg_match('/[\x00-\x1F\x7F]/', $ownerId) === 1) {
            throw HttpException::validation(['ownerId' => 'Enter a valid local owner identifier.']);
        }
        $exists = match ($ownerType) {
            'incident', 'ticket' => $this->tickets === null ? true : $this->tickets->findTicket($tenantId, $ownerId) !== null,
            'project' => $this->projects === null ? true : $this->projects->projectExists($tenantId, $ownerId),
            'work_item' => $this->projects === null ? true : $this->projects->workItemProjectId($tenantId, $ownerId) !== null,
            default => true,
        };
        if (!$exists) {
            throw HttpException::notFound('The local owner object was not found.', 'external_reference_owner_not_found');
        }
    }

    /** @param array<string,mixed> $row @return array<string,mixed> */
    private function normalizeImportedRemote(array $row): array
    {
        $settings = $this->config();
        $installId = trim((string) ($row['installId'] ?? ''));
        if ($installId === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{1,120}$/', $installId) !== 1) {
            throw new \RuntimeException('invalid install id');
        }
        $remoteTenant = trim((string) ($row['remoteTenant'] ?? ''));
        if ($remoteTenant === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,119}$/', $remoteTenant) !== 1) {
            throw new \RuntimeException('invalid remote tenant');
        }
        $objectType = strtolower(trim((string) ($row['objectType'] ?? '')));
        if (!in_array($objectType, $settings['remoteObjectTypes'], true)) {
            throw new \RuntimeException('invalid object type');
        }
        $objectId = trim((string) ($row['objectId'] ?? ''));
        if ($objectId === '' || strlen($objectId) > 160 || preg_match('/[\x00-\x1F\x7F]/', $objectId) === 1) {
            throw new \RuntimeException('invalid object id');
        }
        $projection = is_array($row['projection'] ?? null) ? $this->sanitizeProjection($row['projection'], true) : [];
        $url = isset($row['url']) && is_string($row['url']) && trim($row['url']) !== '' ? trim($row['url']) : null;
        if ($url !== null) {
            $parts = @parse_url($url);
            if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
                throw new \RuntimeException('invalid reference URL');
            }
        }
        $label = isset($row['label']) && is_string($row['label']) && trim($row['label']) !== '' ? mb_substr(trim($row['label']), 0, 200) : null;
        return [
            'installId' => $installId,
            'remoteTenant' => $remoteTenant,
            'remoteTenantId' => isset($row['remoteTenantId']) && is_string($row['remoteTenantId']) && trim($row['remoteTenantId']) !== '' ? trim($row['remoteTenantId']) : null,
            'objectType' => $objectType,
            'objectId' => $objectId,
            'url' => $url,
            'label' => $label,
            'projection' => $projection,
        ];
    }

    /**
     * @param mixed $value
     * @return array<string,mixed>
     */
    private function sanitizeProjection(mixed $value, bool $rejectSensitive): array
    {
        if (!is_array($value)) {
            throw new \InvalidArgumentException('Projection metadata must be an object.');
        }
        $settings = $this->config()['limits'];
        $keys = 0;
        $walk = static function (mixed $node, int $depth) use (&$walk, &$keys, $settings, $rejectSensitive): mixed {
            if ($depth > $settings['maxProjectionDepth']) {
                throw new \InvalidArgumentException('Projection metadata is nested too deeply.');
            }
            if (is_array($node)) {
                $out = [];
                foreach ($node as $key => $item) {
                    if (is_string($key)) {
                        if (strlen($key) > 64 || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
                            throw new \InvalidArgumentException('Projection metadata contains an invalid key.');
                        }
                        if (preg_match('/(secret|token|password|passwd|credential|authorization|api[_-]?key|private[_-]?key|session|cookie)/i', $key) === 1) {
                            if ($rejectSensitive) {
                                throw new \InvalidArgumentException('Projection metadata must not contain secret or credential fields.');
                            }
                            continue;
                        }
                    }
                    $keys++;
                    if ($keys > $settings['maxProjectionKeys']) {
                        throw new \InvalidArgumentException('Projection metadata contains too many fields.');
                    }
                    $out[$key] = $walk($item, $depth + 1);
                }
                return $out;
            }
            if (is_string($node)) {
                if (strlen($node) > $settings['maxStringLength'] || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $node) === 1) {
                    throw new \InvalidArgumentException('Projection metadata string is too long or contains control characters.');
                }
                if (stripos($node, '-----BEGIN ') !== false) {
                    if ($rejectSensitive) {
                        throw new \InvalidArgumentException('Projection metadata must not contain private key material.');
                    }
                    return '[redacted]';
                }
                return $node;
            }
            if (is_int($node) || is_float($node) || is_bool($node) || $node === null) {
                return $node;
            }
            throw new \InvalidArgumentException('Projection metadata contains an unsupported value.');
        };
        $clean = $walk($value, 0);
        $encoded = json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($encoded) || strlen($encoded) > $settings['maxProjectionBytes']) {
            throw new \InvalidArgumentException('Projection metadata exceeds the size limit.');
        }
        return $clean;
    }

    /** @param array<string,mixed> $value @return array<string,mixed> */
    private function sanitizeStoredProjection(array $value): array
    {
        if ($value === []) {
            return [];
        }
        try {
            $clean = $this->sanitizeProjection($value, false);
            // Always keep the cached projection object-shaped.
            return array_is_list($clean) ? ['items' => $clean] : $clean;
        } catch (\Throwable) {
            return [];
        }
    }

    private function recordRefreshError(string $tenantId, string $referenceId, string $errorCode): void
    {
        $now = Dates::now();
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($referenceId, $errorCode, $now): void {
            $rows = is_array($doc['references'] ?? null) ? array_values($doc['references']) : [];
            foreach ($rows as $index => $row) {
                if (!is_array($row) || ($row['id'] ?? '') !== $referenceId) {
                    continue;
                }
                $row['lastRefreshAt'] = $now;
                $row['lastRefreshError'] = substr($errorCode, 0, 100);
                $rows[$index] = $row;
                break;
            }
            $doc['version'] = 1;
            $doc['references'] = $rows;
            $doc['updatedAt'] = $now;
        }, self::DEFAULT_DOC);
    }

    private function findOrFail(string $tenantId, string $id): ExternalReferenceDTO
    {
        foreach ($this->rows($tenantId) as $ref) {
            if ($ref->id === $id) {
                return $ref;
            }
        }
        throw HttpException::notFound('External reference not found.', 'external_reference_not_found');
    }

    /** @return ExternalReferenceDTO[] */
    private function rows(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        $out = [];
        foreach (($doc['references'] ?? []) as $raw) {
            if (is_array($raw)) {
                $out[] = ExternalReferenceDTO::fromArray($raw);
            }
        }
        return $out;
    }

    private function isStale(ExternalReferenceDTO $ref): bool
    {
        if (is_string($ref->lastRefreshError) && $ref->lastRefreshError !== '') {
            return true;
        }
        if ($ref->lastVerifiedAt === null || $ref->lastVerifiedAt === '') {
            return true;
        }
        $verified = strtotime($ref->lastVerifiedAt);
        return $verified === false || (time() - $verified) > 300;
    }

    /** @param array<string,mixed> $row */
    private static function naturalKey(array $row): string
    {
        return implode('|', [
            (string) ($row['tenantId'] ?? ''),
            (string) ($row['ownerType'] ?? ''),
            (string) ($row['ownerId'] ?? ''),
            (string) ($row['installId'] ?? ''),
            (string) ($row['remoteTenant'] ?? ''),
            (string) ($row['objectType'] ?? ''),
            (string) ($row['objectId'] ?? ''),
        ]);
    }

    private function audit(AuthContextDTO $ctx, string $outcome, ExternalReferenceDTO $ref): void
    {
        if ($this->grants === null) {
            return;
        }
        $entry = [
            'type' => 'external_reference',
            'outcome' => $outcome,
            'referenceId' => $ref->id,
            'ownerType' => $ref->ownerType,
            'ownerId' => $ref->ownerId,
            'installId' => $ref->installId,
            'remoteTenant' => $ref->remoteTenant,
            'objectType' => $ref->objectType,
            'objectId' => $ref->objectId,
            'source' => $ref->source,
            'at' => Dates::now(),
        ];
        if ($ctx->peerId !== null) {
            $entry['peerId'] = $ctx->peerId;
            $entry['peerInstallId'] = $ctx->peerInstallId;
        }
        if ($ctx->isActorless()) {
            $entry['actorType'] = 'app';
            $entry['actorless'] = true;
            $entry['actorName'] = $ctx->actorName();
            $entry['credentialId'] = $ctx->credentialId;
        } else {
            $entry['actorId'] = $ctx->actorId();
            $entry['actorName'] = $ctx->actorName();
            $entry['actorType'] = $ctx->actorKind();
            $entry['credentialId'] = $ctx->credentialId;
        }
        $this->grants->recordAudit($ctx->tenant->id, $entry);
    }

    private function requirePermission(AuthContextDTO $ctx, string $operation): void
    {
        if ($this->authorization !== null) {
            if ($ctx->isMasterAdmin() || $this->authorization->can($ctx, 'core_federation_reference', $operation, CorePolicies::tenantObject($ctx->tenant->id))) {
                return;
            }
        } elseif ($ctx->isMasterAdmin() || $ctx->can('core:federation.manage')) {
            return;
        }
        throw HttpException::forbidden('Only tenant administrators with federation management authority may manage external references.');
    }

    private function assertWritable(): void
    {
        if ($this->store->isReadOnly()) {
            throw HttpException::forbidden('This deployment is read-only. External reference metadata cannot be changed.', 'read_only');
        }
    }
}
