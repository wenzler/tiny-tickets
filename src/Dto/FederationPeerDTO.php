<?php

declare(strict_types=1);

namespace TinyTickets\Dto;

/**
 * Connected remote Tiny Tickets installation (peer) record.
 *
 * `credentialsEncrypted` is write-only persistence material and must never be
 * returned by API/summary projections. Public responses expose only the opaque
 * credential reference and a hasCredentials flag.
 */
final class FederationPeerDTO
{
    /**
     * @param string[] $supportedApiVersions
     * @param string[] $allowedScopes
     * @param string[] $allowedHosts
     * @param array<string,mixed> $lastHealth
     * @param array<string,mixed> $lastCall
     */
    public function __construct(
        public string $id,
        public string $tenantId,
        public string $installId,
        public string $name,
        public string $baseUrl,
        public ?string $remoteTenantId,
        public ?string $remoteTenantSlug,
        public string $callingApp,
        public string $providerApp,
        public string $apiVersion,
        public array $supportedApiVersions,
        public array $allowedScopes,
        public string $authMode,
        public string $direction,
        public ?string $credentialRef,
        public bool $active,
        public ?string $credentialsEncrypted,
        public array $allowedHosts,
        public bool $requireHttps,
        public bool $allowInsecureHttp,
        public bool $verifyTls,
        public bool $allowPrivateHosts,
        public int $timeoutSeconds,
        public int $maxResponseBytes,
        public int $maxRetries,
        public int $retryBackoffMs,
        public array $lastHealth,
        public array $lastCall,
        public ?string $createdAt,
        public ?string $createdBy,
        public ?string $updatedAt,
        public ?string $updatedBy,
        public ?string $disabledAt,
        public ?string $disabledBy,
        public ?string $rotatedAt,
        public ?string $rotatedBy,
        public ?string $revokedAt,
        public ?string $revokedBy,
    ) {
    }

    public static function fromArray(array $data): self
    {
        $supported = [];
        foreach (($data['supportedApiVersions'] ?? []) as $version) {
            if (is_string($version) && trim($version) !== '') {
                $supported[] = trim($version);
            }
        }
        $scopes = [];
        foreach (($data['allowedScopes'] ?? []) as $scope) {
            if (is_string($scope) && trim($scope) !== '') {
                $scopes[] = trim($scope);
            }
        }
        $hosts = [];
        foreach (($data['allowedHosts'] ?? []) as $host) {
            if (is_string($host) && trim($host) !== '') {
                $hosts[] = trim($host);
            }
        }
        return new self(
            id: (string) ($data['id'] ?? ''),
            tenantId: (string) ($data['tenantId'] ?? ''),
            installId: (string) ($data['installId'] ?? ''),
            name: (string) ($data['name'] ?? ''),
            baseUrl: (string) ($data['baseUrl'] ?? ''),
            remoteTenantId: isset($data['remoteTenantId']) && $data['remoteTenantId'] !== '' ? (string) $data['remoteTenantId'] : null,
            remoteTenantSlug: isset($data['remoteTenantSlug']) && $data['remoteTenantSlug'] !== '' ? (string) $data['remoteTenantSlug'] : null,
            callingApp: (string) ($data['callingApp'] ?? ''),
            providerApp: (string) ($data['providerApp'] ?? ''),
            apiVersion: (string) ($data['apiVersion'] ?? 'v1'),
            supportedApiVersions: $supported !== [] ? array_values(array_unique($supported)) : ['v1'],
            allowedScopes: array_values(array_unique($scopes)),
            authMode: (string) ($data['authMode'] ?? 'client_credentials'),
            direction: (string) ($data['direction'] ?? 'outbound'),
            credentialRef: isset($data['credentialRef']) && $data['credentialRef'] !== '' ? (string) $data['credentialRef'] : null,
            active: ($data['active'] ?? true) === true,
            credentialsEncrypted: isset($data['credentialsEncrypted']) && is_string($data['credentialsEncrypted']) && $data['credentialsEncrypted'] !== ''
                ? $data['credentialsEncrypted']
                : null,
            allowedHosts: $hosts,
            requireHttps: ($data['requireHttps'] ?? true) === true,
            allowInsecureHttp: ($data['allowInsecureHttp'] ?? false) === true,
            verifyTls: ($data['verifyTls'] ?? true) === true,
            allowPrivateHosts: ($data['allowPrivateHosts'] ?? false) === true,
            timeoutSeconds: (int) ($data['timeoutSeconds'] ?? 10),
            maxResponseBytes: (int) ($data['maxResponseBytes'] ?? 1_048_576),
            maxRetries: (int) ($data['maxRetries'] ?? 2),
            retryBackoffMs: (int) ($data['retryBackoffMs'] ?? 100),
            lastHealth: is_array($data['lastHealth'] ?? null) ? $data['lastHealth'] : [],
            lastCall: is_array($data['lastCall'] ?? null) ? $data['lastCall'] : [],
            createdAt: isset($data['createdAt']) && $data['createdAt'] !== '' ? (string) $data['createdAt'] : null,
            createdBy: isset($data['createdBy']) && $data['createdBy'] !== '' ? (string) $data['createdBy'] : null,
            updatedAt: isset($data['updatedAt']) && $data['updatedAt'] !== '' ? (string) $data['updatedAt'] : null,
            updatedBy: isset($data['updatedBy']) && $data['updatedBy'] !== '' ? (string) $data['updatedBy'] : null,
            disabledAt: isset($data['disabledAt']) && $data['disabledAt'] !== '' ? (string) $data['disabledAt'] : null,
            disabledBy: isset($data['disabledBy']) && $data['disabledBy'] !== '' ? (string) $data['disabledBy'] : null,
            rotatedAt: isset($data['rotatedAt']) && $data['rotatedAt'] !== '' ? (string) $data['rotatedAt'] : null,
            rotatedBy: isset($data['rotatedBy']) && $data['rotatedBy'] !== '' ? (string) $data['rotatedBy'] : null,
            revokedAt: isset($data['revokedAt']) && $data['revokedAt'] !== '' ? (string) $data['revokedAt'] : null,
            revokedBy: isset($data['revokedBy']) && $data['revokedBy'] !== '' ? (string) $data['revokedBy'] : null,
        );
    }

    /** Storage form including encrypted write-only credentials. */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'tenantId' => $this->tenantId,
            'installId' => $this->installId,
            'name' => $this->name,
            'baseUrl' => $this->baseUrl,
            'remoteTenantId' => $this->remoteTenantId,
            'remoteTenantSlug' => $this->remoteTenantSlug,
            'callingApp' => $this->callingApp,
            'providerApp' => $this->providerApp,
            'apiVersion' => $this->apiVersion,
            'supportedApiVersions' => array_values($this->supportedApiVersions),
            'allowedScopes' => array_values($this->allowedScopes),
            'authMode' => $this->authMode,
            'direction' => $this->direction,
            'credentialRef' => $this->credentialRef,
            'active' => $this->active,
            'credentialsEncrypted' => $this->credentialsEncrypted,
            'allowedHosts' => array_values($this->allowedHosts),
            'requireHttps' => $this->requireHttps,
            'allowInsecureHttp' => $this->allowInsecureHttp,
            'verifyTls' => $this->verifyTls,
            'allowPrivateHosts' => $this->allowPrivateHosts,
            'timeoutSeconds' => $this->timeoutSeconds,
            'maxResponseBytes' => $this->maxResponseBytes,
            'maxRetries' => $this->maxRetries,
            'retryBackoffMs' => $this->retryBackoffMs,
            'lastHealth' => $this->lastHealth,
            'lastCall' => $this->lastCall,
            'createdAt' => $this->createdAt,
            'createdBy' => $this->createdBy,
            'updatedAt' => $this->updatedAt,
            'updatedBy' => $this->updatedBy,
            'disabledAt' => $this->disabledAt,
            'disabledBy' => $this->disabledBy,
            'rotatedAt' => $this->rotatedAt,
            'rotatedBy' => $this->rotatedBy,
            'revokedAt' => $this->revokedAt,
            'revokedBy' => $this->revokedBy,
        ];
    }

    public function hasOutboundCredentials(): bool
    {
        return is_string($this->credentialsEncrypted) && $this->credentialsEncrypted !== '';
    }

    public function trustBound(): bool
    {
        return $this->direction === 'inbound' && is_string($this->credentialRef) && $this->credentialRef !== '';
    }
}
