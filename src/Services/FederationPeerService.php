<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\FederationPeerDTO;
use TinyTickets\Support\Crypto;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ItsmConfig;
use TinyTickets\Support\ProviderApiContract;
use TinyTickets\Support\ProviderHttpExecutor;
use TinyTickets\Support\ProviderHttpPolicy;
use TinyTickets\Support\StreamHttpTransport;

/**
 * Explicit connected-installation peer registry, trust bootstrap/lifecycle and
 * versioned provider API v1 client.
 *
 * Peer records are tenant-scoped. Outbound peers store the remote install
 * identity, URL, provider/scopes and encrypted client credentials; inbound
 * peers bind a trusted remote install to a local app credential (or bootstrap
 * an actorless credential once). Credentials are never returned by listings,
 * audits, events or exports.
 */
final class FederationPeerService
{
    public const FILE = 'federation_peers.json';
    public const DEFAULT_DOC = ['version' => 1, 'peers' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly PluginCatalog $catalog,
        private readonly UserRepositoryInterface $users,
        private readonly AppGrantService $grants,
        private readonly AppCredentialService $credentials,
        private readonly WorkspacePluginService $plugins,
        private readonly AuthorizationService $authorization,
        private readonly ItsmConfig $itsm,
        private readonly ProviderOperationRegistry $operations,
        private readonly string $baseUrl = '',
        private readonly ?HttpTransportInterface $transport = null,
    ) {
    }

    /** @return array<string,mixed> */
    public function config(): array
    {
        return ProviderApiContract::fromConfig($this->itsm->get('federation', []) ?? []);
    }

    /** @return array{id:string,name:string,version:string,baseUrl:string} */
    public function localIdentity(): array
    {
        try {
            $material = $this->users->credentialHashSecret();
        } catch (\Throwable) {
            $material = 'uninitialized';
        }
        return [
            'id' => 'inst_' . substr(hash('sha256', 'tiny-tickets-install|' . $material), 0, 20),
            'name' => $this->itsm->appName(),
            'version' => $this->itsm->appVersion(),
            'baseUrl' => rtrim($this->baseUrl, '/'),
        ];
    }

    /** @return array{items:array<int,array<string,mixed>>,total:int} */
    public function listPeers(AuthContextDTO $ctx, array $filters = []): array
    {
        $this->requirePermission($ctx, 'read');
        $items = [];
        $direction = trim((string) ($filters['direction'] ?? ''));
        $active = array_key_exists('active', $filters) ? (bool) $filters['active'] : null;
        $installId = trim((string) ($filters['installId'] ?? ''));
        $providerApp = trim((string) ($filters['providerApp'] ?? ''));
        foreach ($this->rows($ctx->tenant->id) as $peer) {
            if ($direction !== '' && $peer->direction !== $direction) {
                continue;
            }
            if ($active !== null && $peer->active !== $active) {
                continue;
            }
            if ($installId !== '' && !str_contains(strtolower($peer->installId), strtolower($installId))) {
                continue;
            }
            if ($providerApp !== '' && $peer->providerApp !== $providerApp) {
                continue;
            }
            $items[] = $this->publicRow($ctx, $peer);
        }
        usort($items, static fn (array $a, array $b): int => strnatcasecmp((string) ($a['name'] ?? $a['installId']), (string) ($b['name'] ?? $b['installId'])));
        return ['items' => $items, 'total' => count($items)];
    }

    /** @return array<int, array<string,mixed>> sanitized metadata for administrators */
    public function peersForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->rows($tenantId) as $peer) {
            $out[] = $this->publicRow(null, $peer);
        }
        return $out;
    }

    /** @return array<string,mixed> */
    public function showPeer(AuthContextDTO $ctx, string $id): array
    {
        $this->requirePermission($ctx, 'read');
        return $this->publicRow($ctx, $this->findOrFail($ctx->tenant->id, $id));
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function createPeer(AuthContextDTO $ctx, array $input): array
    {
        $this->requirePermission($ctx, 'create');
        $this->assertWritable();
        $tenantId = $ctx->tenant->id;
        $existingRows = $this->rows($tenantId);
        $limit = $this->config()['limits']['maxPeersPerTenant'];
        if (count($existingRows) >= $limit) {
            throw new HttpException(409, 'peer_limit_reached', 'The tenant peer limit has been reached.', ['limit' => $limit]);
        }
        $validated = $this->validatedPeer($ctx, $input, null);
        foreach ($existingRows as $existing) {
            if (
                $existing->installId === $validated['installId']
                && $existing->direction === $validated['direction']
                && $existing->callingApp === $validated['callingApp']
                && $existing->providerApp === $validated['providerApp']
            ) {
                throw new HttpException(409, 'peer_exists', 'A peer relationship for this installation and provider already exists.');
            }
            if (
                $validated['direction'] === 'inbound'
                && $validated['credentialRef'] !== null
                && $existing->credentialRef === $validated['credentialRef']
            ) {
                throw new HttpException(409, 'peer_credential_already_bound', 'This app credential is already bound to another inbound peer.');
            }
        }
        $bootstrapCredential = null;
        if ($validated['direction'] === 'inbound') {
            $bootstrap = (bool) ($input['bootstrap'] ?? $input['bootstrapCredential'] ?? false);
            $credentialRef = trim((string) ($input['credentialRef'] ?? ''));
            if ($bootstrap && $credentialRef === '') {
                $created = $this->credentials->create($ctx, $validated['callingApp'], [
                    'providerApp' => $validated['providerApp'],
                    'name' => 'Federation peer ' . $validated['name'],
                    'actorless' => true,
                    'scopes' => $validated['allowedScopes'],
                ]);
                $validated['credentialRef'] = (string) ($created['clientId'] ?? '');
                $bootstrapCredential = [
                    'clientId' => (string) ($created['clientId'] ?? ''),
                    'clientSecret' => (string) ($created['clientSecret'] ?? ''),
                    'credential' => $created['credential'] ?? null,
                ];
            } elseif ($credentialRef !== '') {
                $this->assertInboundCredential($tenantId, $credentialRef, $validated);
            } else {
                throw HttpException::validation([
                    'credentialRef' => 'Bind an app credential reference or enable bootstrap credential exchange for an inbound peer.',
                ]);
            }
        }
        $now = Dates::now();
        $dto = new FederationPeerDTO(
            id: Ids::new('peer'),
            tenantId: $tenantId,
            installId: $validated['installId'],
            name: $validated['name'],
            baseUrl: $validated['baseUrl'],
            remoteTenantId: $validated['remoteTenantId'],
            remoteTenantSlug: $validated['remoteTenantSlug'],
            callingApp: $validated['callingApp'],
            providerApp: $validated['providerApp'],
            apiVersion: $validated['apiVersion'],
            supportedApiVersions: $validated['supportedApiVersions'],
            allowedScopes: $validated['allowedScopes'],
            authMode: $validated['authMode'],
            direction: $validated['direction'],
            credentialRef: $validated['credentialRef'],
            active: $validated['active'],
            credentialsEncrypted: $validated['credentialsEncrypted'],
            allowedHosts: $validated['allowedHosts'],
            requireHttps: $validated['requireHttps'],
            allowInsecureHttp: $validated['allowInsecureHttp'],
            verifyTls: $validated['verifyTls'],
            allowPrivateHosts: $validated['allowPrivateHosts'],
            timeoutSeconds: $validated['timeoutSeconds'],
            maxResponseBytes: $validated['maxResponseBytes'],
            maxRetries: $validated['maxRetries'],
            retryBackoffMs: $validated['retryBackoffMs'],
            lastHealth: [],
            lastCall: [],
            createdAt: $now,
            createdBy: $ctx->actorId(),
            updatedAt: $now,
            updatedBy: $ctx->actorId(),
            disabledAt: $validated['active'] ? null : $now,
            disabledBy: $validated['active'] ? null : $ctx->actorId(),
            rotatedAt: null,
            rotatedBy: null,
            revokedAt: null,
            revokedBy: null,
        );
        $row = $dto->toArray();
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($row): void {
            $doc['version'] = 1;
            $rows = is_array($doc['peers'] ?? null) ? array_values($doc['peers']) : [];
            $rows[] = $row;
            $doc['peers'] = $rows;
            $doc['updatedAt'] = Dates::now();
        }, self::DEFAULT_DOC);
        $this->audit($ctx, $dto, 'created');
        $result = [
            'peer' => $this->publicRow($ctx, $dto),
            'peers' => $this->peersForTenant($tenantId),
        ];
        if ($bootstrapCredential !== null) {
            $result['bootstrapCredential'] = $bootstrapCredential;
        }
        return $result;
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function updatePeer(AuthContextDTO $ctx, string $id, array $input): array
    {
        $this->requirePermission($ctx, 'update');
        $this->assertWritable();
        $existing = $this->findOrFail($ctx->tenant->id, $id);
        $merged = $existing->toArray();
        foreach (['name', 'baseUrl', 'remoteTenantId', 'remoteTenantSlug', 'allowedScopes', 'apiVersion', 'authMode', 'active', 'allowedHosts', 'requireHttps', 'allowInsecureHttp', 'verifyTls', 'allowPrivateHosts', 'timeoutSeconds', 'maxResponseBytes', 'maxRetries', 'retryBackoffMs'] as $key) {
            if (array_key_exists($key, $input)) {
                $merged[$key] = $input[$key];
            }
        }
        if (array_key_exists('credentialRef', $input) && $existing->direction === 'inbound') {
            $merged['credentialRef'] = trim((string) $input['credentialRef']);
        }
        if (array_key_exists('credentials', $input) && $existing->direction === 'outbound') {
            $merged['credentials'] = $input['credentials'];
        }
        if (($input['clearCredentials'] ?? false) === true && $existing->direction === 'outbound') {
            $merged['credentialsEncrypted'] = null;
            $merged['credentialRef'] = null;
        }
        $validated = $this->validatedPeer($ctx, $merged, $existing);
        if ($existing->direction === 'inbound' && !empty($validated['credentialRef']) && (
            $validated['credentialRef'] !== $existing->credentialRef
            || array_key_exists('allowedScopes', $input)
            || array_key_exists('scopes', $input)
        )) {
            $this->assertInboundCredential($ctx->tenant->id, (string) ($validated['credentialRef'] ?? ''), $validated, $existing->id);
        }
        $now = Dates::now();
        $active = $validated['active'];
        $disabledAt = $active ? null : ($existing->active ? $now : $existing->disabledAt);
        $disabledBy = $active ? null : ($existing->active ? $ctx->actorId() : $existing->disabledBy);
        $updated = new FederationPeerDTO(
            id: $existing->id,
            tenantId: $existing->tenantId,
            installId: $existing->installId,
            name: $validated['name'],
            baseUrl: $validated['baseUrl'],
            remoteTenantId: $validated['remoteTenantId'],
            remoteTenantSlug: $validated['remoteTenantSlug'],
            callingApp: $existing->callingApp,
            providerApp: $existing->providerApp,
            apiVersion: $validated['apiVersion'],
            supportedApiVersions: $validated['supportedApiVersions'],
            allowedScopes: $validated['allowedScopes'],
            authMode: $validated['authMode'],
            direction: $existing->direction,
            credentialRef: $validated['credentialRef'],
            active: $active,
            credentialsEncrypted: $validated['credentialsEncrypted'],
            allowedHosts: $validated['allowedHosts'],
            requireHttps: $validated['requireHttps'],
            allowInsecureHttp: $validated['allowInsecureHttp'],
            verifyTls: $validated['verifyTls'],
            allowPrivateHosts: $validated['allowPrivateHosts'],
            timeoutSeconds: $validated['timeoutSeconds'],
            maxResponseBytes: $validated['maxResponseBytes'],
            maxRetries: $validated['maxRetries'],
            retryBackoffMs: $validated['retryBackoffMs'],
            lastHealth: $existing->lastHealth,
            lastCall: $existing->lastCall,
            createdAt: $existing->createdAt,
            createdBy: $existing->createdBy,
            updatedAt: $now,
            updatedBy: $ctx->actorId(),
            disabledAt: $disabledAt,
            disabledBy: $disabledBy,
            rotatedAt: $existing->rotatedAt,
            rotatedBy: $existing->rotatedBy,
            revokedAt: $existing->revokedAt,
            revokedBy: $existing->revokedBy,
        );
        $row = $updated->toArray();
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use ($row, $id): void {
            $rows = is_array($doc['peers'] ?? null) ? array_values($doc['peers']) : [];
            foreach ($rows as $index => $current) {
                if (is_array($current) && ($current['id'] ?? '') === $id) {
                    $rows[$index] = $row;
                    $doc['version'] = 1;
                    $doc['peers'] = $rows;
                    $doc['updatedAt'] = Dates::now();
                    return;
                }
            }
            throw HttpException::notFound('Federation peer not found.', 'peer_not_found');
        }, self::DEFAULT_DOC);
        $outcome = !$active && $existing->active ? 'disabled' : ($active && !$existing->active ? 'enabled' : 'updated');
        $this->audit($ctx, $updated, $outcome);
        return ['peer' => $this->publicRow($ctx, $updated), 'peers' => $this->peersForTenant($ctx->tenant->id)];
    }

    /** @return array<string,mixed> */
    public function deletePeer(AuthContextDTO $ctx, string $id): array
    {
        $this->requirePermission($ctx, 'delete');
        $this->assertWritable();
        $peer = $this->findOrFail($ctx->tenant->id, $id);
        $found = null;
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use ($id, &$found): void {
            $rows = is_array($doc['peers'] ?? null) ? array_values($doc['peers']) : [];
            $kept = [];
            foreach ($rows as $row) {
                if (is_array($row) && ($row['id'] ?? '') === $id) {
                    $found = $row;
                    continue;
                }
                $kept[] = $row;
            }
            if ($found !== null) {
                $doc['version'] = 1;
                $doc['peers'] = $kept;
                $doc['updatedAt'] = Dates::now();
            }
        }, self::DEFAULT_DOC);
        if ($found === null) {
            throw HttpException::notFound('Federation peer not found.', 'peer_not_found');
        }
        if ($peer->direction === 'inbound' && $peer->credentialRef !== null) {
            try {
                $this->credentials->revoke($ctx, $peer->callingApp, $peer->credentialRef);
            } catch (HttpException $e) {
                if ($e->errorCode !== 'app_credential_not_found') {
                    throw $e;
                }
            }
        }
        $this->audit($ctx, $peer, 'deleted');
        return ['deleted' => true, 'id' => $id, 'peer' => $this->publicRow($ctx, $peer), 'peers' => $this->peersForTenant($ctx->tenant->id)];
    }

    /**
     * Rotate outbound remote credentials supplied by an administrator, or
     * rotate the locally bound inbound app credential and return its new
     * secret once.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function rotateCredential(AuthContextDTO $ctx, string $id, array $input = []): array
    {
        $this->requirePermission($ctx, 'rotate');
        $this->assertWritable();
        $existing = $this->findOrFail($ctx->tenant->id, $id);
        if (!$existing->active) {
            throw new HttpException(409, 'peer_disabled', 'Enable the peer before rotating its credential.');
        }
        $now = Dates::now();
        $bootstrapCredential = null;
        if ($existing->direction === 'inbound') {
            if ($existing->credentialRef === null || $existing->credentialRef === '') {
                throw new HttpException(409, 'peer_credential_not_bound', 'This inbound peer has no bound app credential to rotate.');
            }
            $rotated = $this->credentials->rotate($ctx, $existing->callingApp, $existing->credentialRef);
            $bootstrapCredential = [
                'clientId' => (string) ($rotated['clientId'] ?? $existing->credentialRef),
                'clientSecret' => (string) ($rotated['clientSecret'] ?? ''),
                'credential' => $rotated['credential'] ?? null,
            ];
            $encrypted = $existing->credentialsEncrypted;
            $credentialRef = $existing->credentialRef;
        } else {
            $raw = $input['credentials'] ?? null;
            if (!is_array($raw)) {
                throw HttpException::validation(['credentials' => 'Provide clientId and clientSecret for the outbound peer credential.']);
            }
            $clean = $this->validateCredentialInput($raw);
            $encrypted = Crypto::encrypt((string) json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $this->users->appSecret());
            $credentialRef = trim((string) ($input['credentialRef'] ?? $clean['clientId']));
            if ($credentialRef === '' || strlen($credentialRef) > 160 || preg_match('/[\x00-\x1F\x7F]/', $credentialRef) === 1) {
                throw HttpException::validation(['credentialRef' => 'Credential reference must be a single line of 160 characters or fewer.']);
            }
        }
        $updatedRow = null;
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use (
            $id,
            $now,
            $ctx,
            $encrypted,
            $credentialRef,
            &$updatedRow
        ): void {
            $rows = is_array($doc['peers'] ?? null) ? array_values($doc['peers']) : [];
            foreach ($rows as $index => $row) {
                if (!is_array($row) || ($row['id'] ?? '') !== $id) {
                    continue;
                }
                $row['credentialsEncrypted'] = $encrypted;
                $row['credentialRef'] = $credentialRef;
                $row['rotatedAt'] = $now;
                $row['rotatedBy'] = $ctx->actorId();
                $row['revokedAt'] = null;
                $row['revokedBy'] = null;
                $row['updatedAt'] = $now;
                $row['updatedBy'] = $ctx->actorId();
                $rows[$index] = $row;
                $updatedRow = $row;
                break;
            }
            if ($updatedRow === null) {
                throw HttpException::notFound('Federation peer not found.', 'peer_not_found');
            }
            $doc['version'] = 1;
            $doc['peers'] = $rows;
            $doc['updatedAt'] = $now;
        }, self::DEFAULT_DOC);
        $updated = FederationPeerDTO::fromArray($updatedRow ?? []);
        $this->audit($ctx, $updated, 'rotated');
        $result = ['peer' => $this->publicRow($ctx, $updated), 'peers' => $this->peersForTenant($ctx->tenant->id)];
        if ($bootstrapCredential !== null) {
            $result['bootstrapCredential'] = $bootstrapCredential;
        }
        return $result;
    }

    /** @return array<string,mixed> */
    public function revokeCredential(AuthContextDTO $ctx, string $id): array
    {
        $this->requirePermission($ctx, 'revoke');
        $this->assertWritable();
        $existing = $this->findOrFail($ctx->tenant->id, $id);
        $now = Dates::now();
        if ($existing->direction === 'inbound' && $existing->credentialRef !== null) {
            try {
                $this->credentials->revoke($ctx, $existing->callingApp, $existing->credentialRef);
            } catch (HttpException $e) {
                if ($e->errorCode !== 'app_credential_not_found') {
                    throw $e;
                }
            }
        }
        $updatedRow = null;
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use ($id, $now, $ctx, &$updatedRow): void {
            $rows = is_array($doc['peers'] ?? null) ? array_values($doc['peers']) : [];
            foreach ($rows as $index => $row) {
                if (!is_array($row) || ($row['id'] ?? '') !== $id) {
                    continue;
                }
                $row['credentialsEncrypted'] = null;
                if (($row['direction'] ?? 'outbound') === 'outbound') {
                    $row['credentialRef'] = null;
                }
                $row['active'] = false;
                $row['disabledAt'] = $now;
                $row['disabledBy'] = $ctx->actorId();
                $row['revokedAt'] = $now;
                $row['revokedBy'] = $ctx->actorId();
                $row['updatedAt'] = $now;
                $row['updatedBy'] = $ctx->actorId();
                $rows[$index] = $row;
                $updatedRow = $row;
                break;
            }
            if ($updatedRow === null) {
                throw HttpException::notFound('Federation peer not found.', 'peer_not_found');
            }
            $doc['version'] = 1;
            $doc['peers'] = $rows;
            $doc['updatedAt'] = $now;
        }, self::DEFAULT_DOC);
        $updated = FederationPeerDTO::fromArray($updatedRow ?? []);
        $this->audit($ctx, $updated, 'revoked');
        return ['peer' => $this->publicRow($ctx, $updated), 'peers' => $this->peersForTenant($ctx->tenant->id)];
    }

    /**
     * Version/compatibility handshake against a connected installation.
     *
     * @return array<string,mixed>
     */
    public function handshakePeer(AuthContextDTO $ctx, string $peerId, ?HttpTransportInterface $transport = null): array
    {
        $this->requirePermission($ctx, 'handshake');
        $peer = $this->findOrFail($ctx->tenant->id, $peerId);
        $this->assertOutboundUsable($ctx, $peer);
        $started = microtime(true);
        try {
            $token = $this->exchangeToken($ctx, $peer, $transport);
            $headers = $this->baseHeaders($ctx, $peer, $token['token']);
            $response = ProviderHttpExecutor::request(
                $this->transportFor($peer, $transport),
                'GET',
                rtrim($peer->baseUrl, '/') . '/api/provider/' . rawurlencode($peer->apiVersion) . '/' . rawurlencode($peer->providerApp) . '/handshake',
                $headers,
                null,
                $this->httpOptions($peer)
            );
            $status = (int) $response['status'];
            $correlationId = (string) ($response['correlationId'] ?? '');
            $body = $this->decodeJson($response['body'], $status, $correlationId);
            if ($status < 200 || $status >= 300) {
                $this->throwRemoteError($status, $body, $correlationId);
            }
            $data = is_array($body['data'] ?? null) ? $body['data'] : null;
            if ($data === null) {
                throw new HttpException(502, 'peer_invalid_handshake', 'The remote installation returned an invalid handshake payload.', ['correlationId' => $correlationId]);
            }
            $remoteVersion = (string) ($data['apiVersion'] ?? '');
            $supported = is_array($data['supportedVersions'] ?? null) ? array_values(array_map('strval', $data['supportedVersions'])) : [];
            if ($remoteVersion === '' || !in_array($remoteVersion, $this->config()['supportedVersions'], true) || !in_array($peer->apiVersion, $supported, true) || $remoteVersion !== $peer->apiVersion) {
                throw new HttpException(406, 'provider_api_version_unsupported', 'The remote installation does not support the configured provider API version.', [
                    'localVersion' => $peer->apiVersion,
                    'remoteVersion' => $remoteVersion,
                    'remoteSupportedVersions' => $supported,
                    'correlationId' => $correlationId,
                ]);
            }
            if (($data['provider'] ?? '') !== $peer->providerApp) {
                throw new HttpException(409, 'peer_identity_mismatch', 'The remote provider identity does not match this peer configuration.', [
                    'expectedProvider' => $peer->providerApp,
                    'remoteProvider' => (string) ($data['provider'] ?? ''),
                    'correlationId' => $correlationId,
                ]);
            }
            $remoteInstall = is_array($data['install'] ?? null) ? $data['install'] : [];
            $remoteInstallId = (string) ($remoteInstall['id'] ?? '');
            if ($remoteInstallId === '' || $remoteInstallId !== $peer->installId) {
                throw new HttpException(409, 'peer_identity_mismatch', 'The remote installation identity does not match this peer configuration.', [
                    'expectedInstallId' => $peer->installId,
                    'remoteInstallId' => $remoteInstallId,
                    'correlationId' => $correlationId,
                ]);
            }
            $serverTime = (string) ($data['serverTime'] ?? '');
            $timestamp = strtotime($serverTime);
            $skew = $timestamp === false ? null : time() - $timestamp;
            $maxSkew = $this->config()['limits']['clockSkewSeconds'];
            if ($skew === null || abs($skew) > $maxSkew) {
                throw new HttpException(409, 'peer_clock_skew', 'The remote installation clock differs from this installation beyond the allowed skew.', [
                    'skewSeconds' => $skew,
                    'maxSkewSeconds' => $maxSkew,
                    'correlationId' => $correlationId,
                ]);
            }
            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $health = [
                'status' => 'ok',
                'at' => Dates::now(),
                'apiVersion' => $remoteVersion,
                'remoteInstallId' => $remoteInstallId,
                'remoteName' => substr((string) ($remoteInstall['name'] ?? ''), 0, 120),
                'remoteVersion' => substr((string) ($remoteInstall['version'] ?? ''), 0, 60),
                'clockSkewSeconds' => $skew,
                'latencyMs' => $durationMs,
                'correlationId' => $correlationId,
                'errorCode' => null,
            ];
            $call = [
                'at' => Dates::now(),
                'operation' => 'handshake',
                'status' => $status,
                'outcome' => 'ok',
                'correlationId' => $correlationId,
                'durationMs' => $durationMs,
                'errorCode' => null,
            ];
            $updated = $this->updateMetadata($ctx, $peer, $health, $call, array_values(array_intersect($supported, $this->config()['supportedVersions'])));
            $this->auditCall($ctx, $peer, 'handshake', 'allowed', $status, $correlationId, null);
            return ['peer' => $this->publicRow($ctx, $updated), 'handshake' => $data, 'compatible' => true];
        } catch (HttpException $e) {
            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $correlationId = isset($e->details['correlationId']) && is_string($e->details['correlationId']) ? $e->details['correlationId'] : null;
            $health = [
                'status' => 'error',
                'at' => Dates::now(),
                'latencyMs' => $durationMs,
                'correlationId' => $correlationId,
                'errorCode' => $e->errorCode,
            ];
            $call = [
                'at' => Dates::now(),
                'operation' => 'handshake',
                'status' => $e->status,
                'outcome' => 'error',
                'correlationId' => $correlationId,
                'durationMs' => $durationMs,
                'errorCode' => $e->errorCode,
            ];
            $this->recordFailure($ctx, $peer, $health, $call, $e->status, $e->errorCode, $correlationId);
            throw $e;
        }
    }

    /**
     * Call a declared provider operation on a connected installation using
     * versioned /api/provider/v1 routes and short-lived scoped credentials.
     *
     * @param array<string,mixed> $params
     * @return array<string,mixed>
     */
    public function callPeer(
        AuthContextDTO $ctx,
        string $peerId,
        string $operation,
        array $params = [],
        ?HttpTransportInterface $transport = null,
    ): array {
        $this->requirePermission($ctx, 'call');
        $peer = $this->findOrFail($ctx->tenant->id, $peerId);
        $this->assertOutboundUsable($ctx, $peer);
        $descriptor = $this->operations->get($peer->providerApp, $operation);
        if ($descriptor === null) {
            throw new HttpException(404, 'provider_operation_not_found', 'Unknown provider operation: ' . $peer->providerApp . '/' . $operation, [
                'provider' => $peer->providerApp,
                'operation' => $operation,
            ]);
        }
        if ($descriptor->apiVersion !== $peer->apiVersion) {
            throw new HttpException(406, 'provider_api_version_unsupported', 'This operation is not available on the negotiated provider API version.', [
                'operationVersion' => $descriptor->apiVersion,
                'peerVersion' => $peer->apiVersion,
            ]);
        }
        $missing = array_values(array_diff($descriptor->scopes, $peer->allowedScopes));
        if ($missing !== []) {
            throw new HttpException(403, 'peer_scope_missing', 'The peer relationship does not allow the scopes required by this operation.', [
                'provider' => $peer->providerApp,
                'operation' => $operation,
                'missingScopes' => $missing,
            ]);
        }
        $started = microtime(true);
        try {
            $token = $this->exchangeToken($ctx, $peer, $transport);
            $method = $descriptor->method();
            $payload = [];
            $correlationIdInput = null;
            $idempotencyKey = null;
            $ifMatch = null;
            foreach ($params as $key => $value) {
                if ((string) $key === '_correlationId' && is_string($value)) {
                    $correlationIdInput = $value;
                } elseif ((string) $key === '_idempotencyKey' && is_string($value)) {
                    $idempotencyKey = $value;
                } elseif ((string) $key === '_ifMatch' && is_string($value)) {
                    $ifMatch = $value;
                }
                if (str_starts_with((string) $key, '_')) {
                    continue;
                }
                $payload[(string) $key] = $value;
            }
            $query = in_array($method, ['GET', 'DELETE'], true) ? $payload : [];
            $body = in_array($method, ['GET', 'DELETE'], true) ? null : $payload;
            $headers = $this->baseHeaders($ctx, $peer, $token['token']);
            if ($ifMatch !== null && trim($ifMatch) !== '') {
                $headers[] = 'If-Match: ' . trim($ifMatch);
            }
            $options = $this->httpOptions($peer);
            if ($correlationIdInput !== null && trim($correlationIdInput) !== '') {
                $options['correlationId'] = trim($correlationIdInput);
            }
            if ($idempotencyKey !== null && trim($idempotencyKey) !== '') {
                $options['idempotencyKey'] = trim($idempotencyKey);
            } elseif (!in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
                $idempotencyKey = 'idem_' . bin2hex(random_bytes(8));
                $options['idempotencyKey'] = $idempotencyKey;
            }
            $options['idempotent'] = $descriptor->isIdempotent();
            $url = rtrim($peer->baseUrl, '/') . '/api/provider/' . rawurlencode($peer->apiVersion) . '/' . rawurlencode($peer->providerApp) . '/' . ltrim($operation, '/');
            if ($query !== []) {
                $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            }
            $rawBody = null;
            if ($body !== null) {
                $headers = ProviderHttpExecutor::withHeader($headers, 'Content-Type', 'application/json');
                $rawBody = json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
            $response = ProviderHttpExecutor::request($this->transportFor($peer, $transport), $method, $url, $headers, $rawBody, $options);
            $status = (int) ($response['status'] ?? 0);
            $correlationId = (string) ($response['correlationId'] ?? '');
            $decoded = $this->decodeJson((string) ($response['body'] ?? ''), $status, $correlationId);
            if ($status >= 400) {
                $this->throwRemoteError($status, $decoded, $correlationId);
            }
            if ($status < 200 || $status >= 300 || !array_key_exists('data', $decoded) || !is_array($decoded['data'])) {
                throw new HttpException(502, 'provider_invalid_response', 'The remote provider app returned an unexpected response payload.', [
                    'correlationId' => $correlationId,
                    'status' => $status,
                ]);
            }
            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $call = [
                'at' => Dates::now(),
                'operation' => $operation,
                'status' => $status,
                'outcome' => 'ok',
                'correlationId' => $correlationId,
                'durationMs' => $durationMs,
                'errorCode' => null,
            ];
            $this->updateCallMetadata($ctx, $peer, $call);
            $this->auditCall($ctx, $peer, $operation, 'allowed', $status, $correlationId, null);
            return $decoded['data'];
        } catch (HttpException $e) {
            $durationMs = (int) round((microtime(true) - $started) * 1000);
            $correlationId = isset($e->details['correlationId']) && is_string($e->details['correlationId']) ? $e->details['correlationId'] : null;
            $mapped = $e;
            if ($e->errorCode === 'provider_transport_error') {
                $mapped = new HttpException(502, 'peer_unreachable', 'The remote installation could not be reached.', [
                    'peerId' => $peer->id,
                    'correlationId' => $correlationId,
                    'attempts' => $e->details['attempts'] ?? null,
                ]);
            }
            $call = [
                'at' => Dates::now(),
                'operation' => $operation,
                'status' => $mapped->status,
                'outcome' => 'error',
                'correlationId' => $correlationId,
                'durationMs' => $durationMs,
                'errorCode' => $mapped->errorCode,
            ];
            $this->recordFailure($ctx, $peer, null, $call, $mapped->status, $mapped->errorCode, $correlationId);
            throw $mapped;
        }
    }

    public function operationExists(string $provider, string $operation): bool
    {
        return $this->operations->has($provider, $operation);
    }

    /** @return array<string,mixed>|null */
    public function inboundPeerForCredential(string $tenantId, string $credentialId): ?FederationPeerDTO
    {
        foreach ($this->rows($tenantId) as $peer) {
            if ($peer->direction === 'inbound' && $peer->credentialRef === $credentialId) {
                return $peer;
            }
        }
        return null;
    }

    public function inboundPeerById(string $tenantId, string $peerId): ?FederationPeerDTO
    {
        foreach ($this->rows($tenantId) as $peer) {
            if ($peer->id === $peerId && $peer->direction === 'inbound') {
                return $peer;
            }
        }
        return null;
    }

    public function inboundPeerByInstallId(string $tenantId, string $installId): ?FederationPeerDTO
    {
        foreach ($this->rows($tenantId) as $peer) {
            if ($peer->direction === 'inbound' && $peer->installId === $installId) {
                return $peer;
            }
        }
        return null;
    }

    public function findOutboundPeerByInstallId(string $tenantId, string $installId): ?FederationPeerDTO
    {
        $fallback = null;
        foreach ($this->rows($tenantId) as $peer) {
            if ($peer->direction !== 'outbound' || $peer->installId !== $installId) {
                continue;
            }
            if ($peer->active) {
                return $peer;
            }
            $fallback ??= $peer;
        }
        return $fallback;
    }

    /**
     * Handshake payload returned by /api/provider/v1/{provider}/handshake.
     *
     * @return array<string,mixed>
     */
    public function handshakePayload(AuthContextDTO $ctx, string $provider): array
    {
        $app = $this->catalog->find($provider);
        if ($app === null) {
            throw HttpException::notFound('Unknown provider app.', 'provider_not_found');
        }
        $settings = $this->config();
        $operations = [];
        foreach ($this->operations->forProvider($provider) as $operation) {
            $operations[] = [
                'name' => $operation->name,
                'scopes' => array_values($operation->scopes),
                'actorless' => $operation->actorless,
                'mutating' => $operation->mutating,
                'idempotent' => $operation->isIdempotent(),
                'httpMethod' => $operation->method(),
                'apiVersion' => $operation->apiVersion,
                'deprecated' => $operation->deprecated,
            ];
        }
        $identity = $this->localIdentity();
        return [
            'apiVersion' => $settings['apiVersion'],
            'supportedVersions' => $settings['supportedVersions'],
            'mediaType' => $settings['mediaType'],
            'provider' => $provider,
            'providerLabel' => (string) ($app['brand'] ?? $app['label'] ?? $provider),
            'install' => $identity,
            'tenant' => ['id' => $ctx->tenant->id, 'slug' => $ctx->tenant->slug],
            'serverTime' => Dates::now(),
            'compatibility' => [
                'preferred' => $settings['apiVersion'],
                'minimum' => $settings['supportedVersions'][0] ?? 'v1',
                'supported' => $settings['supportedVersions'],
                'deprecated' => [],
                'legacyPaths' => $settings['legacyPaths'],
                'deprecationPolicy' => $settings['deprecationPolicy'],
            ],
            'operations' => $operations,
        ];
    }

    /** @param array<string,mixed> $input @param array<string,mixed> $payload @return array<string,mixed> */
    private function validatedPeer(AuthContextDTO $ctx, array $input, ?FederationPeerDTO $existing): array
    {
        $settings = $this->config();
        $errors = [];
        $direction = strtolower(trim((string) ($input['direction'] ?? $existing?->direction ?? 'outbound')));
        if (!in_array($direction, $settings['directions'], true)) {
            $errors['direction'] = 'Select outbound or inbound peer direction.';
        }
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 120) {
            $errors['name'] = 'Peer name must be between 2 and 120 characters.';
        }
        $installId = trim((string) ($input['installId'] ?? $existing?->installId ?? ''));
        if ($installId === '' || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{1,120}$/', $installId) !== 1) {
            $errors['installId'] = 'Enter a valid remote installation identifier.';
        }
        if ($installId !== '' && $installId === $this->localIdentity()['id']) {
            $errors['installId'] = 'A peer cannot point at this installation itself.';
        }
        $callingApp = trim((string) ($input['callingApp'] ?? $input['app'] ?? $existing?->callingApp ?? ''));
        $providerApp = trim((string) ($input['providerApp'] ?? $input['provider'] ?? $existing?->providerApp ?? ''));
        if ($callingApp === '' || $this->catalog->find($callingApp) === null) {
            $errors['callingApp'] = 'Select a valid calling app.';
        }
        if ($providerApp === '' || $this->catalog->find($providerApp) === null) {
            $errors['providerApp'] = 'Select a valid provider app.';
        }
        $authMode = strtolower(trim((string) ($input['authMode'] ?? $existing?->authMode ?? 'client_credentials')));
        if (!in_array($authMode, $settings['authModes'], true)) {
            $errors['authMode'] = 'Select a supported peer authentication mode.';
        }
        $apiVersion = strtolower(trim((string) ($input['apiVersion'] ?? $existing?->apiVersion ?? $settings['apiVersion'])));
        if (!in_array($apiVersion, $settings['supportedVersions'], true)) {
            $errors['apiVersion'] = 'Select a supported provider API version: ' . implode(', ', $settings['supportedVersions']) . '.';
        }
        $rawScopes = $input['allowedScopes'] ?? $input['scopes'] ?? [];
        if (is_string($rawScopes)) {
            $rawScopes = array_values(array_filter(array_map('trim', explode(',', $rawScopes)), static fn (string $s): bool => $s !== ''));
        }
        $allowedScopes = [];
        if (!is_array($rawScopes)) {
            $errors['allowedScopes'] = 'Allowed scopes must be a list.';
        } else {
            foreach ($rawScopes as $scope) {
                if (!is_string($scope) || trim($scope) === '') {
                    $errors['allowedScopes'] = 'Scopes must be non-empty strings.';
                    continue;
                }
                $scope = trim($scope);
                if (!in_array($scope, $allowedScopes, true)) {
                    $allowedScopes[] = $scope;
                }
            }
            if ($allowedScopes === []) {
                $errors['allowedScopes'] = 'Select at least one allowed provider scope.';
            }
            if (count($allowedScopes) > $settings['limits']['maxAllowedScopes']) {
                $errors['allowedScopes'] = 'Too many allowed scopes.';
            }
        }
        if (!isset($errors['callingApp']) && !isset($errors['providerApp']) && $allowedScopes !== []) {
            $exposed = $this->grants->exposedScopes($providerApp);
            $requested = $this->grants->requestedScopes($callingApp, $providerApp);
            $pool = $requested !== [] ? array_values(array_intersect($requested, $exposed)) : $exposed;
            $unknown = array_values(array_diff($allowedScopes, $pool));
            if ($unknown !== []) {
                $errors['allowedScopes'] = 'Scope(s) not declared/requested for this app pair: ' . implode(', ', $unknown) . '.';
            }
        }
        $remoteTenantId = trim((string) ($input['remoteTenantId'] ?? $existing?->remoteTenantId ?? ''));
        $remoteTenantSlug = strtolower(trim((string) ($input['remoteTenantSlug'] ?? $existing?->remoteTenantSlug ?? '')));
        if ($remoteTenantId !== '' && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,119}$/', $remoteTenantId) !== 1) {
            $errors['remoteTenantId'] = 'Remote tenant id contains unsupported characters.';
        }
        if ($remoteTenantSlug !== '' && preg_match('/^[a-z0-9][a-z0-9-]{1,63}$/', $remoteTenantSlug) !== 1) {
            $errors['remoteTenantSlug'] = 'Remote tenant slug must use lowercase letters, numbers and hyphens.';
        }
        $baseUrl = trim((string) ($input['baseUrl'] ?? $existing?->baseUrl ?? ''));
        $requireHttps = array_key_exists('requireHttps', $input) ? (bool) $input['requireHttps'] : ($existing?->requireHttps ?? true);
        $allowInsecure = array_key_exists('allowInsecureHttp', $input) ? (bool) $input['allowInsecureHttp'] : ($existing?->allowInsecureHttp ?? false);
        $verifyTls = array_key_exists('verifyTls', $input) ? (bool) $input['verifyTls'] : ($existing?->verifyTls ?? true);
        $allowPrivate = array_key_exists('allowPrivateHosts', $input) ? (bool) $input['allowPrivateHosts'] : ($existing?->allowPrivateHosts ?? false);
        if ($baseUrl === '' || strlen($baseUrl) > 2048) {
            $errors['baseUrl'] = 'Enter a remote installation base URL.';
        }
        $allowedHostsInput = $input['allowedHosts'] ?? ($existing?->allowedHosts ?? []);
        if (is_string($allowedHostsInput)) {
            $allowedHostsInput = array_values(array_filter(array_map('trim', explode(',', $allowedHostsInput)), static fn (string $h): bool => $h !== ''));
        }
        $allowedHosts = [];
        if (is_array($allowedHostsInput)) {
            foreach ($allowedHostsInput as $host) {
                if (!is_string($host)) {
                    continue;
                }
                $host = strtolower(rtrim(trim($host), '.'));
                if ($host !== '' && preg_match('/^(\*\.)?[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host) === 1) {
                    $allowedHosts[] = $host;
                }
            }
        }
        $allowedHosts = array_values(array_unique($allowedHosts));
        if ($allowedHosts === [] && $baseUrl !== '') {
            try {
                $allowedHosts = [ProviderHttpPolicy::hostFromUrl($baseUrl)];
            } catch (\Throwable) {
                // reported in URL validation below
            }
        }
        if (!isset($errors['baseUrl']) && $errors === []) {
            try {
                ProviderHttpPolicy::assertUrlAllowed($baseUrl, [
                    'allowedHosts' => $allowedHosts,
                    'requireHttps' => $requireHttps,
                    'allowInsecureHttp' => $allowInsecure,
                    'allowPrivateHosts' => $allowPrivate,
                ]);
            } catch (\Throwable $e) {
                $errors['baseUrl'] = str_contains($e->getMessage(), 'host is not in the configured allowlist')
                    ? 'The base URL host must match one of the allowed hosts.'
                    : 'The base URL must be a valid HTTPS endpoint allowed by outbound security policy.';
            }
        }
        $timeout = (int) ($input['timeoutSeconds'] ?? $existing?->timeoutSeconds ?? 10);
        if ($timeout < 1 || $timeout > 30) {
            $errors['timeoutSeconds'] = 'Timeout must be between 1 and 30 seconds.';
        }
        $maxBytes = (int) ($input['maxResponseBytes'] ?? $existing?->maxResponseBytes ?? 1_048_576);
        if ($maxBytes < 1024 || $maxBytes > 1_048_576) {
            $errors['maxResponseBytes'] = 'Response size limit must be between 1024 and 1048576 bytes.';
        }
        $maxRetries = (int) ($input['maxRetries'] ?? $existing?->maxRetries ?? 2);
        if ($maxRetries < 0 || $maxRetries > 5) {
            $errors['maxRetries'] = 'Retry count must be between 0 and 5.';
        }
        $backoff = (int) ($input['retryBackoffMs'] ?? $existing?->retryBackoffMs ?? 100);
        if ($backoff < 0 || $backoff > 5000) {
            $errors['retryBackoffMs'] = 'Retry backoff must be between 0 and 5000 ms.';
        }
        $credentialsEncrypted = array_key_exists('credentialsEncrypted', $input)
            ? (is_string($input['credentialsEncrypted']) && $input['credentialsEncrypted'] !== '' ? $input['credentialsEncrypted'] : null)
            : $existing?->credentialsEncrypted;
        $credentialRef = array_key_exists('credentialRef', $input)
            ? (is_string($input['credentialRef']) && trim((string) $input['credentialRef']) !== '' ? trim((string) $input['credentialRef']) : null)
            : $existing?->credentialRef;
        if ($credentialRef !== null && (strlen($credentialRef) > 160 || preg_match('/[\x00-\x1F\x7F]/', $credentialRef) === 1)) {
            $errors['credentialRef'] = 'Credential reference must be a single line of 160 characters or fewer.';
        }
        if ($direction === 'outbound') {
            $rawCredentials = $input['credentials'] ?? null;
            if (is_array($rawCredentials)) {
                try {
                    $clean = $this->validateCredentialInput($rawCredentials);
                    $credentialsEncrypted = Crypto::encrypt((string) json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $this->users->appSecret());
                    if (!array_key_exists('credentialRef', $input) || !is_string($input['credentialRef']) || trim((string) $input['credentialRef']) === '') {
                        $credentialRef = $clean['clientId'];
                    }
                } catch (HttpException $e) {
                    foreach (($e->details['fields'] ?? []) as $field => $message) {
                        $errors[(string) $field] = (string) $message;
                    }
                }
            }
        } elseif (array_key_exists('credentials', $input) && $input['credentials'] !== null && $input['credentials'] !== []) {
            $errors['credentials'] = 'Inbound peer trust uses a bound credential reference or bootstrap exchange, not outbound credentials.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return [
            'direction' => $direction,
            'name' => $name,
            'installId' => $installId,
            'baseUrl' => rtrim($baseUrl, '/'),
            'remoteTenantId' => $remoteTenantId !== '' ? $remoteTenantId : null,
            'remoteTenantSlug' => $remoteTenantSlug !== '' ? $remoteTenantSlug : null,
            'callingApp' => $callingApp,
            'providerApp' => $providerApp,
            'apiVersion' => $apiVersion,
            'supportedApiVersions' => $settings['supportedVersions'],
            'allowedScopes' => $allowedScopes,
            'authMode' => $authMode,
            'credentialRef' => $credentialRef !== null && $credentialRef !== '' ? $credentialRef : null,
            'active' => array_key_exists('active', $input) ? (bool) $input['active'] : ($existing?->active ?? true),
            'credentialsEncrypted' => $credentialsEncrypted,
            'allowedHosts' => $allowedHosts,
            'requireHttps' => $requireHttps,
            'allowInsecureHttp' => $allowInsecure,
            'verifyTls' => $verifyTls,
            'allowPrivateHosts' => $allowPrivate,
            'timeoutSeconds' => $timeout,
            'maxResponseBytes' => $maxBytes,
            'maxRetries' => $maxRetries,
            'retryBackoffMs' => $backoff,
        ];
    }

    /** @param array<string,mixed> $raw @return array{clientId:string,clientSecret:string} */
    private function validateCredentialInput(array $raw): array
    {
        $errors = [];
        foreach (array_keys($raw) as $key) {
            if (!in_array((string) $key, ['clientId', 'clientSecret'], true)) {
                $errors['credentials'] = 'Outbound peer credentials may only contain clientId and clientSecret.';
                break;
            }
        }
        $clientId = trim((string) ($raw['clientId'] ?? ''));
        $clientSecret = trim((string) ($raw['clientSecret'] ?? ''));
        if ($clientId === '' || strlen($clientId) > 4000 || preg_match('/[\r\n\x00]/', $clientId) === 1) {
            $errors['clientId'] = 'Enter the remote client ID.';
        }
        if ($clientSecret === '' || strlen($clientSecret) > 4000 || preg_match('/[\r\n\x00]/', $clientSecret) === 1) {
            $errors['clientSecret'] = 'Enter the remote client secret.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return ['clientId' => $clientId, 'clientSecret' => $clientSecret];
    }

    /** @param array<string,mixed> $validated */
    private function assertInboundCredential(string $tenantId, string $credentialId, array $validated, ?string $ignorePeerId = null): void
    {
        $credential = $this->credentials->findForTenant($tenantId, $credentialId);
        if ($credential === null) {
            throw HttpException::validation(['credentialRef' => 'Select an existing app credential in this tenant.']);
        }
        if (($credential['active'] ?? false) !== true) {
            throw HttpException::validation(['credentialRef' => 'Select an active app credential.']);
        }
        if (($credential['app'] ?? '') !== $validated['callingApp'] || ($credential['provider'] ?? '') !== $validated['providerApp']) {
            throw HttpException::validation(['credentialRef' => 'The bound credential must belong to the selected calling and provider apps.']);
        }
        $credentialScopes = array_values(array_map('strval', is_array($credential['scopes'] ?? null) ? $credential['scopes'] : []));
        $outside = array_values(array_diff($validated['allowedScopes'], $credentialScopes));
        if ($outside !== []) {
            throw HttpException::validation(['allowedScopes' => 'Allowed scopes exceed the bound credential scopes: ' . implode(', ', $outside) . '.']);
        }
        foreach ($this->rows($tenantId) as $peer) {
            if ($peer->id !== $ignorePeerId && $peer->direction === 'inbound' && $peer->credentialRef === $credentialId) {
                throw new HttpException(409, 'peer_credential_already_bound', 'This app credential is already bound to another inbound peer.');
            }
        }
    }

    /** @return array<string,mixed> */
    private function decryptCredentials(FederationPeerDTO $peer): array
    {
        if (!$peer->hasOutboundCredentials()) {
            if ($peer->revokedAt !== null) {
                throw new HttpException(403, 'peer_credentials_revoked', 'This peer credential has been revoked.');
            }
            throw new HttpException(403, 'peer_credentials_missing', 'This peer has no outbound credentials configured.');
        }
        $plain = Crypto::decrypt((string) $peer->credentialsEncrypted, $this->users->appSecret());
        $decoded = $plain !== '' ? json_decode($plain, true) : null;
        if (!is_array($decoded) || !is_string($decoded['clientId'] ?? null) || !is_string($decoded['clientSecret'] ?? null) || $decoded['clientId'] === '' || $decoded['clientSecret'] === '') {
            throw new HttpException(500, 'server_error', 'The outbound peer credential cannot be decrypted.');
        }
        return $decoded;
    }

    private function assertOutboundUsable(AuthContextDTO $ctx, FederationPeerDTO $peer): void
    {
        if ($peer->direction !== 'outbound') {
            throw new HttpException(403, 'peer_not_outbound', 'This peer record describes an inbound trust relationship and cannot be used for outbound calls.');
        }
        if ($peer->revokedAt !== null && !$peer->hasOutboundCredentials()) {
            throw new HttpException(403, 'peer_credentials_revoked', 'This peer credential has been revoked.');
        }
        if (!$peer->active) {
            throw HttpException::forbidden('This connected installation peer is disabled.', 'peer_disabled');
        }
        if ($peer->authMode !== 'client_credentials') {
            throw new HttpException(409, 'peer_auth_mode_unsupported', 'The selected peer authentication mode is not supported by this version.');
        }
        if (!$peer->hasOutboundCredentials()) {
            throw new HttpException(403, 'peer_credentials_missing', 'This peer has no outbound credentials configured.');
        }
        foreach ([$peer->callingApp, $peer->providerApp] as $appId) {
            if (!$this->plugins->isEnabled($ctx->tenant->id, $appId)) {
                $label = (string) ($this->catalog->find($appId)['brand'] ?? $appId);
                throw new HttpException(403, 'plugin_disabled', $label . ' is disabled for this tenant.');
            }
        }
    }

    /** @return array{token:string,expiresAt:?string,scopes:array<int,string>} */
    private function exchangeToken(AuthContextDTO $ctx, FederationPeerDTO $peer, ?HttpTransportInterface $transport): array
    {
        $credentials = $this->decryptCredentials($peer);
        $options = $this->httpOptions($peer);
        $url = rtrim($peer->baseUrl, '/') . '/api/platform/app-tokens/client-credentials';
        $identity = $this->localIdentity();
        $headers = [
            'Accept: application/json',
            'Content-Type: application/json',
            'X-Federation-Install-Id: ' . $identity['id'],
            'X-Federation-Peer-Id: ' . $peer->id,
        ];
        $body = json_encode([
            'clientId' => $credentials['clientId'],
            'clientSecret' => $credentials['clientSecret'],
            'scopes' => $peer->allowedScopes,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        try {
            $response = ProviderHttpExecutor::request($this->transportFor($peer, $transport), 'POST', $url, $headers, $body, $options);
        } catch (HttpException $e) {
            if ($e->errorCode === 'provider_transport_error') {
                throw new HttpException(502, 'peer_unreachable', 'The remote installation could not be reached.', [
                    'peerId' => $peer->id,
                    'correlationId' => $e->details['correlationId'] ?? null,
                    'attempts' => $e->details['attempts'] ?? null,
                ]);
            }
            throw $e;
        }
        $status = (int) ($response['status'] ?? 0);
        $correlationId = (string) ($response['correlationId'] ?? '');
        $decoded = $this->decodeJson((string) ($response['body'] ?? ''), $status, $correlationId);
        if ($status >= 400) {
            $this->throwRemoteError($status, $decoded, $correlationId, true);
        }
        $token = is_string($decoded['data']['token'] ?? null) ? $decoded['data']['token'] : '';
        if ($token === '' || $status < 200 || $status >= 300) {
            throw new HttpException(502, 'peer_invalid_token_response', 'The remote installation did not issue a delegated peer token.', [
                'correlationId' => $correlationId,
                'status' => $status,
            ]);
        }
        return [
            'token' => $token,
            'expiresAt' => is_string($decoded['data']['expiresAt'] ?? null) ? $decoded['data']['expiresAt'] : null,
            'scopes' => array_values(array_map('strval', is_array($decoded['data']['scopes'] ?? null) ? $decoded['data']['scopes'] : [])),
        ];
    }

    /** @return string[] */
    private function baseHeaders(AuthContextDTO $ctx, FederationPeerDTO $peer, string $token): array
    {
        $settings = $this->config();
        $headers = [
            'Accept: ' . $settings['mediaType'] . ', application/json',
            'Authorization: Bearer ' . $token,
            'X-Calling-App: ' . $peer->callingApp,
            $settings['apiVersionHeader'] . ': ' . $peer->apiVersion,
            'X-Federation-Install-Id: ' . $this->localIdentity()['id'],
            'X-Federation-Peer-Id: ' . $peer->id,
        ];
        return $headers;
    }

    /** @return array<string,mixed> */
    private function httpOptions(FederationPeerDTO $peer): array
    {
        return [
            'allowedHosts' => $peer->allowedHosts,
            'requireHttps' => $peer->requireHttps,
            'allowInsecureHttp' => $peer->allowInsecureHttp,
            'verifyTls' => $peer->verifyTls,
            'allowPrivateHosts' => $peer->allowPrivateHosts,
            'timeoutSeconds' => $peer->timeoutSeconds,
            'maxResponseBytes' => $peer->maxResponseBytes,
            'maxRetries' => $peer->maxRetries,
            'retryBackoffMs' => $peer->retryBackoffMs,
        ];
    }

    private function transportFor(FederationPeerDTO $peer, ?HttpTransportInterface $override): HttpTransportInterface
    {
        if ($override !== null) {
            return $override;
        }
        if ($this->transport !== null) {
            return $this->transport;
        }
        return new StreamHttpTransport($peer->timeoutSeconds, $peer->maxResponseBytes, $this->httpOptions($peer));
    }

    /** @return array<string,mixed> */
    private function decodeJson(string $raw, int $status, string $correlationId): array
    {
        try {
            $decoded = $raw === '' ? [] : json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new HttpException(502, 'provider_invalid_response', 'The remote provider app returned an invalid JSON response.', [
                'correlationId' => $correlationId,
                'status' => $status,
            ]);
        }
        if (!is_array($decoded)) {
            throw new HttpException(502, 'provider_invalid_response', 'The remote provider app returned an invalid response payload.', [
                'correlationId' => $correlationId,
                'status' => $status,
            ]);
        }
        return $decoded;
    }

    /** @param array<string,mixed> $decoded */
    private function throwRemoteError(int $status, array $decoded, string $correlationId, bool $tokenExchange = false): never
    {
        $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
        $code = (string) ($error['code'] ?? 'provider_api_error');
        $message = (string) ($error['message'] ?? 'The remote provider request failed.');
        $details = is_array($error['details'] ?? null) ? $error['details'] : [];
        $details['correlationId'] = $correlationId !== '' ? $correlationId : null;
        $details['remoteStatus'] = $status;
        $details['remoteCode'] = $code;
        if ($tokenExchange && $status === 401) {
            throw new HttpException(401, 'peer_credentials_invalid', 'The remote installation rejected this peer credential.', $details);
        }
        throw new HttpException($status, $code, $message, $details);
    }

    /** @param array<string,mixed>|null $health @param array<string,mixed> $call @param string[]|null $supportedVersions */
    private function updateMetadata(AuthContextDTO $ctx, FederationPeerDTO $peer, ?array $health, array $call, ?array $supportedVersions = null): FederationPeerDTO
    {
        if ($this->store->isReadOnly()) {
            return $peer;
        }
        $updated = null;
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use ($peer, $health, $call, $supportedVersions, &$updated): void {
            $rows = is_array($doc['peers'] ?? null) ? array_values($doc['peers']) : [];
            foreach ($rows as $index => $row) {
                if (!is_array($row) || ($row['id'] ?? '') !== $peer->id) {
                    continue;
                }
                if ($health !== null) {
                    $row['lastHealth'] = $health;
                }
                $row['lastCall'] = $call;
                if ($supportedVersions !== null && $supportedVersions !== []) {
                    $row['supportedApiVersions'] = $supportedVersions;
                }
                $rows[$index] = $row;
                $updated = $row;
                break;
            }
            if ($updated !== null) {
                $doc['version'] = 1;
                $doc['peers'] = $rows;
            }
        }, self::DEFAULT_DOC);
        return $updated !== null ? FederationPeerDTO::fromArray($updated) : $peer;
    }

    /** @param array<string,mixed> $call */
    private function updateCallMetadata(AuthContextDTO $ctx, FederationPeerDTO $peer, array $call): void
    {
        $this->updateMetadata($ctx, $peer, null, $call);
    }

    /** @param array<string,mixed>|null $health @param array<string,mixed> $call */
    private function recordFailure(AuthContextDTO $ctx, FederationPeerDTO $peer, ?array $health, array $call, int $status, string $errorCode, ?string $correlationId): void
    {
        $this->updateMetadata($ctx, $peer, $health, $call);
        $this->auditCall($ctx, $peer, (string) ($call['operation'] ?? 'call'), 'error', $status, $correlationId, $errorCode);
    }

    private function auditCall(AuthContextDTO $ctx, FederationPeerDTO $peer, string $operation, string $outcome, int $status, ?string $correlationId, ?string $errorCode): void
    {
        $this->grants->recordAudit($ctx->tenant->id, [
            'type' => 'federation_peer_call',
            'outcome' => $outcome,
            'direction' => 'outbound',
            'peerId' => $peer->id,
            'installId' => $peer->installId,
            'callingApp' => $peer->callingApp,
            'providerApp' => $peer->providerApp,
            'operation' => $operation,
            'status' => $status,
            'errorCode' => $errorCode,
            'correlationId' => $correlationId,
            'actorId' => $ctx->actorId(),
            'actorName' => $ctx->actorName(),
            'at' => Dates::now(),
        ]);
    }

    private function audit(AuthContextDTO $ctx, FederationPeerDTO $peer, string $outcome): void
    {
        $this->grants->recordAudit($ctx->tenant->id, [
            'type' => 'federation_peer',
            'outcome' => $outcome,
            'peerId' => $peer->id,
            'installId' => $peer->installId,
            'name' => $peer->name,
            'direction' => $peer->direction,
            'callingApp' => $peer->callingApp,
            'providerApp' => $peer->providerApp,
            'apiVersion' => $peer->apiVersion,
            'authMode' => $peer->authMode,
            'allowedScopes' => $peer->allowedScopes,
            'active' => $peer->active,
            'actorId' => $ctx->actorId(),
            'actorName' => $ctx->actorName(),
            'at' => Dates::now(),
        ]);
    }

    /** @return array<string,mixed> */
    private function publicRow(?AuthContextDTO $ctx, FederationPeerDTO $peer): array
    {
        $row = [
            'id' => $peer->id,
            'installId' => $peer->installId,
            'name' => $peer->name,
            'baseUrl' => $peer->baseUrl,
            'remoteTenantId' => $peer->remoteTenantId,
            'remoteTenantSlug' => $peer->remoteTenantSlug,
            'callingApp' => $peer->callingApp,
            'providerApp' => $peer->providerApp,
            'apiVersion' => $peer->apiVersion,
            'supportedApiVersions' => $peer->supportedApiVersions,
            'allowedScopes' => $peer->allowedScopes,
            'authMode' => $peer->authMode,
            'direction' => $peer->direction,
            'credentialRef' => $peer->credentialRef,
            'active' => $peer->active,
            'hasCredentials' => $peer->hasOutboundCredentials(),
            'trustBound' => $peer->trustBound(),
            'allowedHosts' => $peer->allowedHosts,
            'requireHttps' => $peer->requireHttps,
            'allowInsecureHttp' => $peer->allowInsecureHttp,
            'verifyTls' => $peer->verifyTls,
            'allowPrivateHosts' => $peer->allowPrivateHosts,
            'timeoutSeconds' => $peer->timeoutSeconds,
            'maxResponseBytes' => $peer->maxResponseBytes,
            'maxRetries' => $peer->maxRetries,
            'retryBackoffMs' => $peer->retryBackoffMs,
            'lastHealth' => $peer->lastHealth,
            'lastCall' => $peer->lastCall,
            'createdAt' => $peer->createdAt,
            'createdBy' => $peer->createdBy,
            'updatedAt' => $peer->updatedAt,
            'updatedBy' => $peer->updatedBy,
            'disabledAt' => $peer->disabledAt,
            'disabledBy' => $peer->disabledBy,
            'rotatedAt' => $peer->rotatedAt,
            'rotatedBy' => $peer->rotatedBy,
            'revokedAt' => $peer->revokedAt,
            'revokedBy' => $peer->revokedBy,
        ];
        if ($ctx !== null) {
            $object = CorePolicies::tenantObject($ctx->tenant->id, $peer->id);
            $row['access'] = [
                'read' => $this->authorization->can($ctx, 'core_federation_peer', 'read', $object),
                'update' => $this->authorization->can($ctx, 'core_federation_peer', 'update', $object),
                'delete' => $this->authorization->can($ctx, 'core_federation_peer', 'delete', $object),
                'handshake' => $this->authorization->can($ctx, 'core_federation_peer', 'handshake', $object),
                'rotate' => $this->authorization->can($ctx, 'core_federation_peer', 'rotate', $object),
                'revoke' => $this->authorization->can($ctx, 'core_federation_peer', 'revoke', $object),
                'call' => $this->authorization->can($ctx, 'core_federation_peer', 'call', $object),
            ];
        }
        return $row;
    }

    private function findOrFail(string $tenantId, string $id): FederationPeerDTO
    {
        foreach ($this->rows($tenantId) as $peer) {
            if ($peer->id === $id) {
                return $peer;
            }
        }
        throw HttpException::notFound('Federation peer not found.', 'peer_not_found');
    }

    /** @return FederationPeerDTO[] */
    private function rows(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        $out = [];
        foreach (($doc['peers'] ?? []) as $raw) {
            if (is_array($raw)) {
                $out[] = FederationPeerDTO::fromArray($raw);
            }
        }
        return $out;
    }

    private function requirePermission(AuthContextDTO $ctx, string $operation): void
    {
        $object = CorePolicies::tenantObject($ctx->tenant->id);
        if ($ctx->isMasterAdmin() || $this->authorization->can($ctx, 'core_federation_peer', $operation, $object)) {
            return;
        }
        throw HttpException::forbidden('Only tenant administrators with federation management authority may manage or call connected installations.');
    }

    private function assertWritable(): void
    {
        if ($this->store->isReadOnly()) {
            throw HttpException::forbidden('This deployment is read-only. Peer configuration cannot be changed.', 'read_only');
        }
    }
}
