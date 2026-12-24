<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Contracts\StorageInterface;
use TinyTickets\Contracts\UserRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\Crypto;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\ProviderHttpPolicy;
use TinyTickets\Support\StreamHttpTransport;

/**
 * Tenant-scoped remote app/provider endpoint configuration.
 *
 * Stores HTTPS base URLs, explicit host allowlists, TLS/SSRF/timeout/response/
 * retry limits and optional write-only provider credentials encrypted with the
 * installation app secret. API/overview responses expose sanitized metadata
 * only; resolved options are used internally by HTTP app clients.
 */
final class RemoteProviderEndpointService
{
    public const FILE = 'app_provider_endpoints.json';
    private const DEFAULT_DOC = ['version' => 1, 'endpoints' => []];
    private const CREDENTIAL_KEYS = ['token', 'username', 'password', 'apiKey', 'apiKeyHeader'];

    public function __construct(
        private readonly StorageInterface $store,
        private readonly PluginCatalog $catalog,
        private readonly UserRepositoryInterface $users,
        private readonly AppGrantService $grants,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    /** @return array<int, array<string, mixed>> public metadata only */
    public function endpointsForTenant(string $tenantId, ?string $appId = null): array
    {
        $out = [];
        foreach ($this->rows($tenantId) as $row) {
            if ($appId !== null && ($row['app'] ?? '') !== $appId) {
                continue;
            }
            $out[] = $this->publicRow($row);
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function publicRow(array $row): array
    {
        return [
            'id' => (string) ($row['id'] ?? ''),
            'app' => (string) ($row['app'] ?? ''),
            'provider' => (string) ($row['provider'] ?? ''),
            'baseUrl' => (string) ($row['baseUrl'] ?? ''),
            'allowedHosts' => array_values(array_map('strval', is_array($row['allowedHosts'] ?? null) ? $row['allowedHosts'] : [])),
            'requireHttps' => ($row['requireHttps'] ?? true) === true,
            'allowInsecureHttp' => ($row['allowInsecureHttp'] ?? false) === true,
            'verifyTls' => ($row['verifyTls'] ?? true) === true,
            'allowPrivateHosts' => ($row['allowPrivateHosts'] ?? false) === true,
            'timeoutSeconds' => (int) ($row['timeoutSeconds'] ?? 10),
            'maxResponseBytes' => (int) ($row['maxResponseBytes'] ?? 1_048_576),
            'maxRetries' => (int) ($row['maxRetries'] ?? 2),
            'retryBackoffMs' => (int) ($row['retryBackoffMs'] ?? 100),
            'hasCredentials' => is_string($row['credentialsEncrypted'] ?? null) && $row['credentialsEncrypted'] !== '',
            'active' => ($row['active'] ?? true) === true,
            'createdAt' => $row['createdAt'] ?? null,
            'createdBy' => $row['createdBy'] ?? null,
            'updatedAt' => $row['updatedAt'] ?? null,
            'updatedBy' => $row['updatedBy'] ?? null,
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function create(AuthContextDTO $ctx, string $appId, array $input): array
    {
        $this->requireAdmin($ctx);
        $row = $this->validatedRow($ctx, $appId, $input, null);
        foreach ($this->rows($ctx->tenant->id) as $existing) {
            if (($existing['app'] ?? '') === $appId && ($existing['provider'] ?? '') === $row['provider'] && ($existing['active'] ?? true) === true) {
                throw new HttpException(409, 'provider_endpoint_exists', 'An active remote endpoint is already configured for this app and provider.');
            }
        }
        $now = Dates::now();
        $row['id'] = Ids::new('pendpoint');
        $row['createdAt'] = $now;
        $row['createdBy'] = $ctx->actorId();
        $row['updatedAt'] = $now;
        $row['updatedBy'] = $ctx->actorId();
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use ($row): void {
            $doc['version'] = 1;
            $rows = is_array($doc['endpoints'] ?? null) ? array_values($doc['endpoints']) : [];
            $rows[] = $row;
            $doc['endpoints'] = $rows;
            $doc['updatedAt'] = Dates::now();
        }, self::DEFAULT_DOC);
        $this->audit($ctx, 'created', $row);
        return $this->publicRow($row);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function update(AuthContextDTO $ctx, string $appId, string $endpointId, array $input): array
    {
        $this->requireAdmin($ctx);
        $now = Dates::now();
        $updated = null;
        $existingRows = $this->rows($ctx->tenant->id);
        $existing = null;
        foreach ($existingRows as $row) {
            if (($row['id'] ?? '') === $endpointId && ($row['app'] ?? '') === $appId) {
                $existing = $row;
                break;
            }
        }
        if ($existing === null) {
            throw HttpException::notFound('Provider endpoint not found.', 'provider_endpoint_not_found');
        }
        $merged = array_replace($existing, $input);
        if (($input['clearCredentials'] ?? false) === true) {
            $merged['credentialsEncrypted'] = null;
        }
        $validated = $this->validatedRow($ctx, $appId, $merged, $existing);
        $validated['id'] = $endpointId;
        $validated['createdAt'] = $existing['createdAt'] ?? $now;
        $validated['createdBy'] = $existing['createdBy'] ?? $ctx->actorId();
        $validated['updatedAt'] = $now;
        $validated['updatedBy'] = $ctx->actorId();
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use ($validated, $endpointId): void {
            $rows = is_array($doc['endpoints'] ?? null) ? array_values($doc['endpoints']) : [];
            foreach ($rows as $index => $row) {
                if (is_array($row) && ($row['id'] ?? '') === $endpointId) {
                    $rows[$index] = $validated;
                    $doc['version'] = 1;
                    $doc['endpoints'] = $rows;
                    $doc['updatedAt'] = Dates::now();
                    return;
                }
            }
            throw HttpException::notFound('Provider endpoint not found.', 'provider_endpoint_not_found');
        }, self::DEFAULT_DOC);
        $updated = $validated;
        $this->audit($ctx, 'updated', $updated);
        return $this->publicRow($updated);
    }

    /** @return array<string, mixed> */
    public function delete(AuthContextDTO $ctx, string $appId, string $endpointId): array
    {
        $this->requireAdmin($ctx);
        $found = null;
        $this->store->mutateTenant($ctx->tenant->id, self::FILE, static function (array &$doc) use ($appId, $endpointId, &$found): void {
            $rows = is_array($doc['endpoints'] ?? null) ? array_values($doc['endpoints']) : [];
            $kept = [];
            foreach ($rows as $row) {
                if (is_array($row) && ($row['id'] ?? '') === $endpointId && ($row['app'] ?? '') === $appId) {
                    $found = $row;
                    continue;
                }
                $kept[] = $row;
            }
            if ($found !== null) {
                $doc['version'] = 1;
                $doc['endpoints'] = $kept;
                $doc['updatedAt'] = Dates::now();
            }
        }, self::DEFAULT_DOC);
        if ($found === null) {
            throw HttpException::notFound('Provider endpoint not found.', 'provider_endpoint_not_found');
        }
        $this->audit($ctx, 'deleted', $found);
        return ['deleted' => true, 'id' => $endpointId, 'endpoint' => $this->publicRow($found)];
    }

    /**
     * Resolve decrypted remote endpoint settings for internal HTTP client use.
     *
     * @return array<string,mixed>|null
     */
    public function resolveForTenant(string $tenantId, string $callingApp, string $providerApp): ?array
    {
        $selected = null;
        foreach ($this->rows($tenantId) as $row) {
            if (($row['app'] ?? '') === $callingApp && ($row['provider'] ?? '') === $providerApp && ($row['active'] ?? true) === true) {
                $selected = $row;
                break;
            }
        }
        if ($selected === null) {
            return null;
        }
        $credentials = [];
        $encrypted = (string) ($selected['credentialsEncrypted'] ?? '');
        if ($encrypted !== '') {
            $plain = Crypto::decrypt($encrypted, $this->users->appSecret());
            $decoded = $plain !== '' ? json_decode($plain, true) : null;
            if (is_array($decoded)) {
                $credentials = $decoded;
            }
        }
        $options = [
            'allowedHosts' => array_values(array_map('strval', is_array($selected['allowedHosts'] ?? null) ? $selected['allowedHosts'] : [])),
            'requireHttps' => ($selected['requireHttps'] ?? true) === true,
            'allowInsecureHttp' => ($selected['allowInsecureHttp'] ?? false) === true,
            'verifyTls' => ($selected['verifyTls'] ?? true) === true,
            'allowPrivateHosts' => ($selected['allowPrivateHosts'] ?? false) === true,
            'timeoutSeconds' => (int) ($selected['timeoutSeconds'] ?? 10),
            'maxResponseBytes' => (int) ($selected['maxResponseBytes'] ?? 1_048_576),
            'maxRetries' => (int) ($selected['maxRetries'] ?? 2),
            'retryBackoffMs' => (int) ($selected['retryBackoffMs'] ?? 100),
        ];
        $headers = [];
        if (isset($credentials['apiKey']) && is_string($credentials['apiKey']) && $credentials['apiKey'] !== '') {
            $headerName = isset($credentials['apiKeyHeader']) && is_string($credentials['apiKeyHeader']) && preg_match('/^[A-Za-z0-9-]{1,64}$/', $credentials['apiKeyHeader']) === 1
                ? $credentials['apiKeyHeader']
                : 'X-API-Key';
            $headers[] = $headerName . ': ' . $credentials['apiKey'];
        }
        return [
            'endpoint' => $this->publicRow($selected),
            'baseUrl' => (string) ($selected['baseUrl'] ?? ''),
            'options' => $options,
            'headers' => $headers,
        ];
    }

    /** @param array<string,mixed> $options */
    public function createHttpAppClient(
        string $tenantId,
        string $callingApp,
        string $providerApp,
        \Closure $tokenProvider,
        ?HttpTransportInterface $transport = null,
        array $options = [],
    ): ?HttpAppApiClient {
        $resolved = $this->resolveForTenant($tenantId, $callingApp, $providerApp);
        if ($resolved === null) {
            return null;
        }
        $clientOptions = array_replace($resolved['options'], $options);
        $transport ??= new StreamHttpTransport((int) $clientOptions['timeoutSeconds'], (int) $clientOptions['maxResponseBytes'], $clientOptions);
        return new HttpAppApiClient(
            $resolved['baseUrl'],
            $transport,
            $tokenProvider,
            $callingApp,
            $providerApp,
            $clientOptions,
            $resolved['headers']
        );
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    private function validatedRow(AuthContextDTO $ctx, string $appId, array $input, ?array $existing): array
    {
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
        $baseUrl = trim((string) ($input['baseUrl'] ?? ''));
        $requireHttps = array_key_exists('requireHttps', $input) ? (bool) $input['requireHttps'] : true;
        $allowInsecure = (bool) ($input['allowInsecureHttp'] ?? false);
        $allowPrivate = (bool) ($input['allowPrivateHosts'] ?? false);
        $verifyTls = array_key_exists('verifyTls', $input) ? (bool) $input['verifyTls'] : true;
        if ($baseUrl === '' || strlen($baseUrl) > 2048) {
            $errors['baseUrl'] = 'Enter a remote provider base URL.';
        }
        $allowedHostsInput = $input['allowedHosts'] ?? [];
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
        if ($errors === []) {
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
        $timeout = (int) ($input['timeoutSeconds'] ?? 10);
        if ($timeout < 1 || $timeout > 30) {
            $errors['timeoutSeconds'] = 'Timeout must be between 1 and 30 seconds.';
        }
        $maxBytes = (int) ($input['maxResponseBytes'] ?? 1_048_576);
        if ($maxBytes < 1024 || $maxBytes > 1_048_576) {
            $errors['maxResponseBytes'] = 'Response size limit must be between 1024 and 1048576 bytes.';
        }
        $maxRetries = (int) ($input['maxRetries'] ?? 2);
        if ($maxRetries < 0 || $maxRetries > 5) {
            $errors['maxRetries'] = 'Retry count must be between 0 and 5.';
        }
        $backoff = (int) ($input['retryBackoffMs'] ?? 100);
        if ($backoff < 0 || $backoff > 5000) {
            $errors['retryBackoffMs'] = 'Retry backoff must be between 0 and 5000 ms.';
        }
        $credentialsEncrypted = $existing['credentialsEncrypted'] ?? null;
        $rawCredentials = is_array($input['credentials'] ?? null) ? $input['credentials'] : null;
        if ($rawCredentials !== null) {
            $clean = [];
            foreach ($rawCredentials as $key => $value) {
                if (!in_array((string) $key, self::CREDENTIAL_KEYS, true)) {
                    $errors['credentials'] = 'Credentials may only contain token, username, password, apiKey or apiKeyHeader.';
                    break;
                }
                if ($value !== null && $value !== '' && (!is_scalar($value) || preg_match('/[\r\n\x00]/', (string) $value) === 1 || strlen((string) $value) > 4000)) {
                    $errors['credentials'] = 'Credential values must be single-line strings up to 4000 characters.';
                    break;
                }
                if (is_scalar($value) && trim((string) $value) !== '') {
                    if ((string) $key === 'apiKeyHeader' && preg_match('/^[A-Za-z0-9-]{1,64}$/', trim((string) $value)) !== 1) {
                        $errors['credentials'] = 'API key header must be a valid HTTP header name.';
                        break;
                    }
                    $clean[(string) $key] = (string) $value;
                }
            }
            if (!isset($errors['credentials'])) {
                if ($clean === []) {
                    $errors['credentials'] = 'Enter at least one credential value or use clearCredentials.';
                } else {
                    $credentialsEncrypted = Crypto::encrypt(
                        (string) json_encode($clean, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                        $this->users->appSecret()
                    );
                }
            }
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        return [
            'app' => $appId,
            'provider' => $provider,
            'baseUrl' => rtrim($baseUrl, '/'),
            'allowedHosts' => $allowedHosts,
            'requireHttps' => $requireHttps,
            'allowInsecureHttp' => $allowInsecure,
            'verifyTls' => $verifyTls,
            'allowPrivateHosts' => $allowPrivate,
            'timeoutSeconds' => $timeout,
            'maxResponseBytes' => $maxBytes,
            'maxRetries' => $maxRetries,
            'retryBackoffMs' => $backoff,
            'credentialsEncrypted' => $credentialsEncrypted,
            'active' => array_key_exists('active', $input) ? (bool) $input['active'] : (($existing['active'] ?? true) === true),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(string $tenantId): array
    {
        $doc = $this->store->readTenant($tenantId, self::FILE, self::DEFAULT_DOC);
        return is_array($doc['endpoints'] ?? null) ? array_values(array_filter($doc['endpoints'], 'is_array')) : [];
    }

    /** @param array<string, mixed> $row */
    private function audit(AuthContextDTO $ctx, string $outcome, array $row): void
    {
        $this->grants->recordAudit($ctx->tenant->id, [
            'type' => 'app_provider_endpoint',
            'outcome' => $outcome,
            'app' => (string) ($row['app'] ?? ''),
            'provider' => (string) ($row['provider'] ?? ''),
            'endpointId' => (string) ($row['id'] ?? ''),
            'actorId' => $ctx->actorId(),
            'actorName' => $ctx->actorName(),
            'at' => Dates::now(),
        ]);
    }

    private function requireAdmin(AuthContextDTO $ctx): void
    {
        if ($this->authorization !== null) {
            if ($this->authorization->can($ctx, 'core_platform', 'manage_endpoints', CorePolicies::tenantObject($ctx->tenant->id))
                || $this->authorization->can($ctx, 'core_platform', 'manage_credentials', CorePolicies::tenantObject($ctx->tenant->id))) {
                return;
            }
            throw HttpException::forbidden('Only master administrators or tenant administrators can manage provider endpoints.');
        }
        if (!$ctx->isMasterAdmin() && !$ctx->can('core:admin.tenant')) {
            throw HttpException::forbidden('Only master administrators or tenant administrators can manage provider endpoints.');
        }
    }
}
