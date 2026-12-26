<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\UserDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;

/**
 * Tenant-scoped app client credentials for background/service principals.
 *
 * Credentials are managed by tenant/master administrators per calling app and
 * provider. Each credential is bound to an active API-only tenant service
 * account (the actor used for permissions and audit) and a granted-scope
 * subset. The plaintext client secret is shown once at creation/rotation; only
 * a keyed hash is stored. Rotating/revoking bumps tokenVersion so previously
 * issued delegated tokens are rejected immediately.
 */
final class AppCredentialService
{
    public const FILE = 'app_credentials.json';
    public const DEFAULT_DOC = ['version' => 1, 'credentials' => []];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly PluginCatalog $catalog,
        private readonly UserRepositoryInterface $users,
        private readonly AppGrantService $grants,
        private readonly bool $readOnly = false,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /** @return array<int, array<string, mixed>> public metadata only (never secret hashes) */
    public function credentialsForTenant(string $tenantId, ?string $appId = null): array
    {
        $rows = $this->rows($tenantId);
        $out = [];
        foreach ($rows as $row) {
            if ($appId !== null && ($row['app'] ?? '') !== $appId) {
                continue;
            }
            $out[] = $this->publicRow($row);
        }
        usort($out, static fn (array $a, array $b): int => strcmp((string) ($b['createdAt'] ?? ''), (string) ($a['createdAt'] ?? '')));
        return $out;
    }

    /** @return array<int, array<string, mixed>> active API-only service accounts in the tenant */
    public function serviceAccountsForTenant(string $tenantId): array
    {
        $out = [];
        foreach ($this->users->forTenant($tenantId) as $user) {
            if (!$user->active || $user->accountType !== 'service' || !$user->apiOnly) {
                continue;
            }
            $out[] = [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'title' => $user->title,
                'roles' => array_values($user->roles),
            ];
        }
        usort($out, static fn (array $a, array $b): int => strnatcasecmp($a['name'], $b['name']));
        return $out;
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function create(AuthContextDTO $ctx, string $appId, array $input): array
    {
        $this->requireAdmin($ctx);
        $app = $this->catalog->find($appId);
        if ($app === null) {
            throw HttpException::validation(['appId' => 'Select a valid app.']);
        }
        $errors = [];
        $provider = trim((string) ($input['providerApp'] ?? $input['provider'] ?? ''));
        $requestedByProvider = $this->grants->requestedGrantsByProvider($appId);
        if ($provider === '' || !isset($requestedByProvider[$provider]) || $this->catalog->find($provider) === null) {
            $errors['providerApp'] = 'Select a provider app declared in this app manifest.';
        }
        $name = trim((string) ($input['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            $errors['name'] = 'Credential name must be between 2 and 100 characters.';
        }
        $actorless = (bool) ($input['actorless'] ?? false)
            || in_array(strtolower(trim((string) ($input['actorType'] ?? ''))), ['app', 'actorless', 'provider'], true);
        $serviceUser = null;
        $serviceUserId = '';
        if (!$actorless) {
            $serviceUserId = trim((string) ($input['serviceUserId'] ?? ''));
            $serviceUser = $serviceUserId !== '' ? $this->users->findById($serviceUserId) : null;
            if ($serviceUser === null || $serviceUser->tenantId !== $ctx->tenant->id || !$serviceUser->active || $serviceUser->accountType !== 'service' || !$serviceUser->apiOnly) {
                $errors['serviceUserId'] = 'Select an active API-only service account in this tenant.';
                $serviceUser = null;
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $effective = $this->grants->effectiveScopes($ctx->tenant->id, $appId, $provider);
        $rawScopes = array_key_exists('scopes', $input) && $input['scopes'] !== null ? $input['scopes'] : $effective;
        if (!is_array($rawScopes)) {
            $errors['scopes'] = 'Select at least one granted scope.';
            $scopes = [];
        } else {
            $clean = [];
            foreach ($rawScopes as $scope) {
                if (!is_string($scope) || trim($scope) === '') {
                    $errors['scopes'] = 'Scopes must be non-empty strings.';
                    continue;
                }
                $scope = trim($scope);
                if (!in_array($scope, $clean, true)) {
                    $clean[] = $scope;
                }
            }
            if ($clean === []) {
                $errors['scopes'] = 'Select at least one granted scope.';
            }
            $missing = array_values(array_diff($clean, $effective));
            if ($missing !== []) {
                $errors['scopes'] = 'Scope(s) not currently granted to this app: ' . implode(', ', $missing) . '.';
            }
            $scopes = array_values(array_intersect($requestedByProvider[$provider], $clean));
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $id = Ids::new('appcred');
        $secret = 'ttcred_' . bin2hex(random_bytes(24));
        $row = [
            'id' => $id,
            'app' => $appId,
            'provider' => $provider,
            'name' => $name,
            'secretHash' => $this->hashSecret($secret),
            'scopes' => $scopes,
            'actorType' => $actorless ? 'app' : 'service_principal',
            'actorless' => $actorless,
            'serviceUserId' => $actorless ? null : $serviceUser->id,
            'active' => true,
            'tokenVersion' => 1,
            'createdAt' => $now,
            'createdBy' => $ctx->user->id,
            'rotatedAt' => null,
            'rotatedBy' => null,
            'revokedAt' => null,
            'revokedBy' => null,
            'lastUsedAt' => null,
        ];
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use ($row): void {
            $doc['version'] = (int) ($doc['version'] ?? 1);
            $rows = is_array($doc['credentials'] ?? null) ? array_values($doc['credentials']) : [];
            $rows[] = $row;
            $doc['credentials'] = $rows;
            $doc['updatedAt'] = Dates::now();
        }, self::DEFAULT_DOC);
        $this->grants->recordAudit($ctx->tenant->id, [
            'type' => 'app_credential',
            'outcome' => 'created',
            'app' => $appId,
            'provider' => $provider,
            'actorId' => $ctx->user->id,
            'actorName' => $ctx->user->name,
            'credentialId' => $id,
            'clientId' => $id,
            'actorType' => $actorless ? 'app' : 'service_principal',
            'actorless' => $actorless,
            'serviceUserId' => $actorless ? null : $serviceUser->id,
            'serviceUserName' => $actorless ? null : $serviceUser->name,
            'scopes' => $scopes,
            'at' => $now,
        ]);
        return [
            'credential' => $this->publicRow($row),
            'clientId' => $id,
            'clientSecret' => $secret,
        ];
    }

    /** @return array<string, mixed> */
    public function rotate(AuthContextDTO $ctx, string $appId, string $credentialId): array
    {
        $this->requireAdmin($ctx);
        $now = Dates::now();
        $secret = 'ttcred_' . bin2hex(random_bytes(24));
        $updated = null;
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, function (array &$doc) use ($appId, $credentialId, $ctx, $now, $secret, &$updated): void {
            $doc['version'] = (int) ($doc['version'] ?? 1);
            $rows = is_array($doc['credentials'] ?? null) ? array_values($doc['credentials']) : [];
            foreach ($rows as $index => $row) {
                if (!is_array($row) || ($row['id'] ?? '') !== $credentialId || ($row['app'] ?? '') !== $appId) {
                    continue;
                }
                if (($row['active'] ?? false) !== true) {
                    throw HttpException::conflict('Revoked app credentials cannot be rotated; create a new credential instead.', 'app_credential_revoked');
                }
                $row['secretHash'] = $this->hashSecret($secret);
                $row['tokenVersion'] = (int) ($row['tokenVersion'] ?? 1) + 1;
                $row['rotatedAt'] = $now;
                $row['rotatedBy'] = $ctx->user->id;
                $rows[$index] = $row;
                $updated = $row;
                break;
            }
            if ($updated === null) {
                throw HttpException::notFound('App credential not found.', 'app_credential_not_found');
            }
            $doc['credentials'] = $rows;
            $doc['updatedAt'] = $now;
        }, self::DEFAULT_DOC);
        if ($updated === null) {
            throw HttpException::notFound('App credential not found.', 'app_credential_not_found');
        }
        $this->grants->recordAudit($ctx->tenant->id, [
            'type' => 'app_credential',
            'outcome' => 'rotated',
            'app' => $appId,
            'provider' => (string) ($updated['provider'] ?? ''),
            'actorId' => $ctx->user->id,
            'actorName' => $ctx->user->name,
            'credentialId' => $credentialId,
            'clientId' => $credentialId,
            'actorType' => ($updated['actorless'] ?? false) === true ? 'app' : 'service_principal',
            'actorless' => ($updated['actorless'] ?? false) === true,
            'scopes' => is_array($updated['scopes'] ?? null) ? array_values($updated['scopes']) : [],
            'at' => $now,
        ]);
        return [
            'credential' => $this->publicRow($updated),
            'clientId' => $credentialId,
            'clientSecret' => $secret,
        ];
    }

    /** @return array<string, mixed> */
    public function revoke(AuthContextDTO $ctx, string $appId, string $credentialId): array
    {
        $this->requireAdmin($ctx);
        $now = Dates::now();
        $updated = null;
        $changed = false;
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, function (array &$doc) use ($appId, $credentialId, $ctx, $now, &$updated, &$changed): void {
            $doc['version'] = (int) ($doc['version'] ?? 1);
            $rows = is_array($doc['credentials'] ?? null) ? array_values($doc['credentials']) : [];
            foreach ($rows as $index => $row) {
                if (!is_array($row) || ($row['id'] ?? '') !== $credentialId || ($row['app'] ?? '') !== $appId) {
                    continue;
                }
                if (($row['active'] ?? false) === true) {
                    $row['active'] = false;
                    $row['tokenVersion'] = (int) ($row['tokenVersion'] ?? 1) + 1;
                    $row['revokedAt'] = $now;
                    $row['revokedBy'] = $ctx->user->id;
                    $rows[$index] = $row;
                    $changed = true;
                }
                $updated = $row;
                break;
            }
            if ($updated === null) {
                throw HttpException::notFound('App credential not found.', 'app_credential_not_found');
            }
            $doc['credentials'] = $rows;
            $doc['updatedAt'] = $now;
        }, self::DEFAULT_DOC);
        if ($updated === null) {
            throw HttpException::notFound('App credential not found.', 'app_credential_not_found');
        }
        if ($changed) {
            $this->grants->recordAudit($ctx->tenant->id, [
                'type' => 'app_credential',
                'outcome' => 'revoked',
                'app' => $appId,
                'provider' => (string) ($updated['provider'] ?? ''),
                'actorId' => $ctx->user->id,
                'actorName' => $ctx->user->name,
                'credentialId' => $credentialId,
                'clientId' => $credentialId,
                'actorType' => ($updated['actorless'] ?? false) === true ? 'app' : 'service_principal',
                'actorless' => ($updated['actorless'] ?? false) === true,
                'scopes' => is_array($updated['scopes'] ?? null) ? array_values($updated['scopes']) : [],
                'at' => $now,
            ]);
        }
        return $this->publicRow($updated);
    }

    /**
     * Resolve a client credential by id/secret across tenant files for token
     * issuance. Wrong/revoked credentials return the same generic 401.
     *
     * @return array{tenantId:string,credential:array<string,mixed>,user:?UserDTO}
     */
    public function authenticate(string $clientId, string $clientSecret): array
    {
        $clientId = trim($clientId);
        $clientSecret = trim($clientSecret);
        if ($clientId === '' || $clientSecret === '') {
            throw new HttpException(401, 'invalid_client', 'Invalid app client credentials.');
        }
        foreach ($this->store->tenantIds() as $tenantId) {
            foreach ($this->rows($tenantId) as $row) {
                if (($row['id'] ?? '') !== $clientId) {
                    continue;
                }
                if (
                    ($row['active'] ?? false) !== true
                    || !is_string($row['secretHash'] ?? null)
                    || !hash_equals($row['secretHash'], $this->hashSecret($clientSecret))
                ) {
                    throw new HttpException(401, 'invalid_client', 'Invalid app client credentials.');
                }
                $actorless = $this->isActorlessRow($row);
                $user = null;
                if (!$actorless) {
                    $user = $this->users->findById((string) ($row['serviceUserId'] ?? ''));
                    if ($user === null || !$user->active || $user->tenantId !== $tenantId || $user->accountType !== 'service') {
                        throw new HttpException(401, 'invalid_client', 'Invalid app client credentials.');
                    }
                }
                return ['tenantId' => $tenantId, 'credential' => $row, 'user' => $user];
            }
        }
        throw new HttpException(401, 'invalid_client', 'Invalid app client credentials.');
    }

    /** @return array<string,mixed>|null sanitized metadata for one tenant credential */
    public function findForTenant(string $tenantId, string $credentialId): ?array
    {
        foreach ($this->rows($tenantId) as $row) {
            if (($row['id'] ?? '') === $credentialId) {
                return $this->publicRow($row);
            }
        }
        return null;
    }

    public function verifyToken(string $tenantId, string $credentialId, int $tokenVersion): bool
    {
        return $this->credentialForToken($tenantId, $credentialId, $tokenVersion) !== null;
    }

    /** @return array<string,mixed>|null */
    public function credentialForToken(string $tenantId, string $credentialId, int $tokenVersion): ?array
    {
        foreach ($this->rows($tenantId) as $row) {
            if (($row['id'] ?? '') !== $credentialId) {
                continue;
            }
            if (($row['active'] ?? false) !== true || (int) ($row['tokenVersion'] ?? 0) !== $tokenVersion) {
                return null;
            }
            return $row;
        }
        return null;
    }

    public static function isActorlessRow(array $row): bool
    {
        return ($row['actorless'] ?? false) === true || (string) ($row['actorType'] ?? '') === 'app';
    }

    public function markUsed(string $tenantId, string $credentialId): void
    {
        if ($this->readOnly) {
            return;
        }
        $now = time();
        $this->store->mutateTenant($tenantId, self::FILE, static function (array &$doc) use ($credentialId, $now): void {
            $doc['version'] = (int) ($doc['version'] ?? 1);
            $rows = is_array($doc['credentials'] ?? null) ? array_values($doc['credentials']) : [];
            foreach ($rows as $index => $row) {
                if (!is_array($row) || ($row['id'] ?? '') !== $credentialId) {
                    continue;
                }
                $last = isset($row['lastUsedAt']) && is_string($row['lastUsedAt']) ? strtotime($row['lastUsedAt']) : false;
                if ($last !== false && $last > $now - 60) {
                    return;
                }
                $row['lastUsedAt'] = gmdate('Y-m-d\TH:i:s\Z', $now);
                $rows[$index] = $row;
                $doc['credentials'] = $rows;
                return;
            }
        }, self::DEFAULT_DOC);
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        return is_array($doc['credentials'] ?? null) ? array_values(array_filter($doc['credentials'], 'is_array')) : [];
    }

    /** @param array<string, mixed> $row @return array<string, mixed> */
    private function publicRow(array $row): array
    {
        $actorless = self::isActorlessRow($row);
        $user = $actorless ? null : $this->users->findById((string) ($row['serviceUserId'] ?? ''));
        $provider = (string) ($row['provider'] ?? '');
        return [
            'id' => (string) ($row['id'] ?? ''),
            'clientId' => (string) ($row['id'] ?? ''),
            'app' => (string) ($row['app'] ?? ''),
            'provider' => $provider,
            'name' => (string) ($row['name'] ?? ''),
            'scopes' => array_values(array_map('strval', is_array($row['scopes'] ?? null) ? $row['scopes'] : [])),
            'actorType' => $actorless ? 'app' : 'service_principal',
            'actorless' => $actorless,
            'serviceUserId' => $actorless ? null : (string) ($row['serviceUserId'] ?? ''),
            'serviceUserName' => $actorless ? null : $user?->name,
            'serviceUserEmail' => $actorless ? null : $user?->email,
            'active' => ($row['active'] ?? false) === true,
            'hasSecret' => is_string($row['secretHash'] ?? null) && $row['secretHash'] !== '',
            'createdAt' => $row['createdAt'] ?? null,
            'createdBy' => $row['createdBy'] ?? null,
            'rotatedAt' => $row['rotatedAt'] ?? null,
            'rotatedBy' => $row['rotatedBy'] ?? null,
            'revokedAt' => $row['revokedAt'] ?? null,
            'revokedBy' => $row['revokedBy'] ?? null,
            'lastUsedAt' => $row['lastUsedAt'] ?? null,
        ];
    }

    private function hashSecret(string $secret): string
    {
        return hash_hmac('sha256', $secret, $this->users->credentialHashSecret());
    }

    private function requireAdmin(AuthContextDTO $ctx): void
    {
        if ($this->authorization !== null && !$this->authorization->can($ctx, 'core_app_credential', 'manage')) {
            throw HttpException::forbidden('Only master administrators or tenant administrators can manage app credentials.');
        } elseif ($this->authorization === null && !$ctx->isMasterAdmin() && !$ctx->can('core:admin.tenant')) {
            throw HttpException::forbidden('Only master administrators or tenant administrators can manage app credentials.');
        }
    }
}
