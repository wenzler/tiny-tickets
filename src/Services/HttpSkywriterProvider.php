<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Contracts\SkywriterProviderInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Support\ProviderHttpExecutor;
use TinyTickets\Support\ProviderHttpPolicy;

/**
 * Hardened HTTP adapter skeleton for the external Skywriter control plane.
 * Every call goes through the shared remote-provider policy: HTTPS default,
 * host allowlist, SSRF/TLS checks, bounded timeout/response size, no
 * redirects, correlation and idempotency headers, bounded retries for
 * idempotent methods and structured provider_* error mapping.
 */
final class HttpSkywriterProvider implements SkywriterProviderInterface
{
    /** @var array<string, mixed> */
    private array $options;
    /** @var string[] */
    private array $failoverEndpoints = [];
    /** @var array<string, mixed> */
    private array $defaultContext = [];

    /**
     * @param array<string, mixed> $options ProviderHttpPolicy overrides
     * @param (\Closure(): string)|null $tokenProvider optional bearer token supplier; tokens are never stored in settings
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly HttpTransportInterface $transport,
        array $options = [],
        private readonly ?\Closure $tokenProvider = null,
    ) {
        $endpoints = [];
        foreach ((is_array($options['failoverEndpoints'] ?? null) ? $options['failoverEndpoints'] : []) as $endpoint) {
            if (is_string($endpoint) && trim($endpoint) !== '') {
                $endpoints[] = rtrim(trim($endpoint), '/');
            }
        }
        $this->failoverEndpoints = array_values(array_unique($endpoints));
        $this->options = ProviderHttpPolicy::normaliseOptions($options);
    }

    /** @param array<string, mixed> $context */
    public function setDefaultContext(array $context): void
    {
        $this->defaultContext = $context;
    }

    /**
     * Build provider options from typed `skywriter_settings` values.
     *
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    public static function optionsFromSettings(array $settings): array
    {
        return [
            'requireHttps' => true,
            'allowInsecureHttp' => false,
            'verifyTls' => (bool) ($settings['verifyTls'] ?? true),
            'clientCertPath' => trim((string) ($settings['mtlsCertPath'] ?? '')),
            'clientKeyPath' => trim((string) ($settings['mtlsKeyPath'] ?? '')),
            'caFile' => trim((string) ($settings['caCertPath'] ?? '')),
            'allowedHosts' => is_array($settings['allowedHosts'] ?? null) ? array_values($settings['allowedHosts']) : [],
            'allowPrivateHosts' => (bool) ($settings['allowPrivateHosts'] ?? false),
            'timeoutSeconds' => max(1, min(30, (int) ($settings['timeoutSeconds'] ?? 10))),
            'maxResponseBytes' => max(1024, min(1_048_576, (int) ($settings['maxResponseBytes'] ?? 1_048_576))),
            'maxRetries' => max(0, min(5, (int) ($settings['retryCount'] ?? 2))),
            'failoverEndpoints' => is_array($settings['failoverEndpoints'] ?? null) ? array_values($settings['failoverEndpoints']) : [],
        ];
    }

    public function capabilities(): array
    {
        return SkywriterProviderContract::assertCompatible($this->request('GET', '/api/v1/capabilities'));
    }

    public function health(): array
    {
        return $this->request('GET', '/api/v1/healthz');
    }

    public function syncDesired(array $snapshot): array
    {
        return $this->request('POST', '/api/v1/desired', [], $snapshot, ['idempotent' => true]);
    }

    public function getObserved(array $scope): array
    {
        $query = [];
        foreach (['tenantId', 'siteId', 'resourceType', 'resourceId', 'operationId', 'providerOperationId'] as $key) {
            if (isset($scope[$key]) && is_scalar($scope[$key]) && trim((string) $scope[$key]) !== '') {
                $query[$key] = trim((string) $scope[$key]);
            }
        }
        $options = SkywriterProviderContract::headerOptions($scope);
        $data = $this->request('GET', '/api/v1/observed', $query, null, $options);
        if (isset($data['items']) && is_array($data['items'])) {
            return $data;
        }
        if (array_is_list($data)) {
            return ['items' => $data];
        }
        return ['items' => []];
    }

    public function createOperation(array $request): array
    {
        $options = ['idempotent' => true];
        foreach (SkywriterProviderContract::headerOptions($this->requestContext($request)) as $key => $value) {
            $options[$key] = $value;
        }
        return $this->request('POST', '/api/v1/operations', [], $request, $options);
    }

    public function getOperation(string $operationId): array
    {
        return $this->request('GET', '/api/v1/operations/' . rawurlencode($operationId));
    }

    public function cancelOperation(string $operationId): array
    {
        return $this->request('POST', '/api/v1/operations/' . rawurlencode($operationId) . '/cancel', [], [], ['idempotent' => true]);
    }

    public function enrollSiteCell(array $request): array
    {
        $options = ['idempotent' => true];
        foreach (SkywriterProviderContract::headerOptions($this->requestContext($request)) as $key => $value) {
            $options[$key] = $value;
        }
        return $this->request('POST', '/api/v1/site-cells/enroll', [], $request, $options);
    }

    public function getSiteCellStatus(array $scope): array
    {
        $query = [];
        foreach (['cellId', 'siteId'] as $key) {
            if (isset($scope[$key]) && is_scalar($scope[$key]) && trim((string) $scope[$key]) !== '') {
                $query[$key] = trim((string) $scope[$key]);
            }
        }
        return $this->request('GET', '/api/v1/site-cells/status', $query, null, SkywriterProviderContract::headerOptions($scope));
    }

    public function getDesiredSnapshot(array $scope): array
    {
        $options = ['idempotent' => true];
        foreach (SkywriterProviderContract::headerOptions($this->requestContext($scope)) as $key => $value) {
            $options[$key] = $value;
        }
        return $this->request('POST', '/api/v1/site-cells/desired-snapshot', [], $scope, $options);
    }

    public function acknowledgeRelay(array $request): array
    {
        $options = ['idempotent' => true];
        foreach (SkywriterProviderContract::headerOptions($this->requestContext($request)) as $key => $value) {
            $options[$key] = $value;
        }
        return $this->request('POST', '/api/v1/site-cells/relay-ack', [], $request, $options);
    }

    public function controlPlaneStatus(array $scope = []): array
    {
        $query = [];
        foreach (['clusterId', 'haMode', 'simulate', 'replicaStalenessSeconds'] as $key) {
            if (isset($scope[$key]) && is_scalar($scope[$key]) && trim((string) $scope[$key]) !== '') {
                $query[$key] = trim((string) $scope[$key]);
            }
        }
        return $this->request('GET', '/api/v1/control-plane/status', $query, null, SkywriterProviderContract::headerOptions($scope));
    }

    public function failoverControlPlane(array $request = []): array
    {
        $options = ['idempotent' => true];
        foreach (SkywriterProviderContract::headerOptions($this->requestContext($request)) as $key => $value) {
            $options[$key] = $value;
        }
        return $this->request('POST', '/api/v1/control-plane/failover', [], $request, $options);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $body
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, array $query = [], ?array $body = null, array $options = []): array
    {
        $bases = [];
        foreach (array_merge([$this->baseUrl], $this->failoverEndpoints) as $candidate) {
            $base = rtrim(trim((string) $candidate), '/');
            if ($base !== '' && !in_array($base, $bases, true)) {
                $bases[] = $base;
            }
        }
        if ($bases === []) {
            throw new HttpException(502, 'provider_not_configured', 'The Skywriter provider base URL is not configured.');
        }
        $context = $this->requestContext($body ?? [], $options);
        if (trim((string) ($context['correlationId'] ?? '')) === '') {
            $context['correlationId'] = 'corr_' . bin2hex(random_bytes(8));
        }
        $headers = ['Accept: application/json'];
        $token = $this->tokenProvider !== null ? trim((string) ($this->tokenProvider)()) : '';
        if ($token !== '') {
            $headers[] = 'Authorization: Bearer ' . $token;
        }
        $headers = array_merge($headers, SkywriterProviderContract::headers($context));
        $requestOptions = array_replace($options, SkywriterProviderContract::headerOptions($context));
        $payload = null;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $retryCount = max(0, min(5, (int) ($this->options['maxRetries'] ?? 0)));
        $attempts = min(8, max(1, count($bases) + $retryCount));
        $transportOptions = array_replace($this->options, $requestOptions);
        $transportOptions['maxRetries'] = 0;
        $lastException = null;
        for ($attempt = 0; $attempt < $attempts; $attempt++) {
            $base = $bases[$attempt % count($bases)];
            $url = $base . '/' . ltrim($path, '/');
            if ($query !== []) {
                $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            }
            try {
                $response = ProviderHttpExecutor::request(
                    $this->transport,
                    strtoupper($method),
                    $url,
                    $headers,
                    $payload,
                    $transportOptions
                );
            } catch (HttpException $e) {
                $lastException = $e;
                if ($e->errorCode === 'provider_transport_error' && $attempt < $attempts - 1) {
                    $this->backoff($attempt);
                    continue;
                }
                throw $e;
            }
            $status = (int) $response['status'];
            $raw = (string) $response['body'];
            try {
                $decoded = $raw === '' ? [] : json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                throw new HttpException(502, 'provider_invalid_response', 'The Skywriter provider returned invalid JSON.', [
                    'correlationId' => $response['correlationId'] ?? null,
                    'status' => $status,
                ]);
            }
            if (!is_array($decoded)) {
                throw new HttpException(502, 'provider_invalid_response', 'The Skywriter provider returned an invalid payload.', [
                    'correlationId' => $response['correlationId'] ?? null,
                    'status' => $status,
                ]);
            }
            if (in_array($status, [429, 502, 503, 504], true) && $attempt < $attempts - 1) {
                $this->backoff($attempt);
                continue;
            }
            if ($status >= 400) {
                $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
                $details = is_array($error['details'] ?? null) ? $error['details'] : [];
                $details['correlationId'] = $response['correlationId'] ?? null;
                throw new HttpException(
                    $status >= 500 ? 502 : $status,
                    (string) ($error['code'] ?? 'provider_api_error'),
                    (string) ($error['message'] ?? 'The Skywriter provider request failed.'),
                    $details
                );
            }
            if ($status < 200 || $status >= 300) {
                throw new HttpException(502, 'provider_invalid_response', 'The Skywriter provider returned an unexpected response.', [
                    'correlationId' => $response['correlationId'] ?? null,
                    'status' => $status,
                ]);
            }
            $data = array_key_exists('data', $decoded) ? $decoded['data'] : $decoded;
            if (!is_array($data)) {
                throw new HttpException(502, 'provider_invalid_response', 'The Skywriter provider returned a non-array data payload.', [
                    'correlationId' => $response['correlationId'] ?? null,
                    'status' => $status,
                ]);
            }
            return $data;
        }
        throw $lastException ?? new HttpException(502, 'provider_transport_error', 'The remote provider could not be reached.', [
            'correlationId' => $context['correlationId'] ?? null,
            'attempts' => $attempts,
        ]);
    }

    private function backoff(int $attempt): void
    {
        $delayMs = min(5000, max(0, (int) ($this->options['retryBackoffMs'] ?? 0)) * (2 ** $attempt));
        if ($delayMs > 0) {
            usleep($delayMs * 1000);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function requestContext(array $payload, array $options = []): array
    {
        $meta = is_array($payload['meta'] ?? null) ? $payload['meta'] : [];
        $context = [];
        foreach (['correlationId', 'idempotencyKey', 'leaderEpoch', 'fencingToken'] as $key) {
            if (array_key_exists($key, $this->defaultContext)) {
                $context[$key] = $this->defaultContext[$key];
            }
            if (array_key_exists($key, $options)) {
                $context[$key] = $options[$key];
            }
            if (array_key_exists($key, $meta)) {
                $context[$key] = $meta[$key];
            }
            if (array_key_exists($key, $payload)) {
                $context[$key] = $payload[$key];
            }
        }
        return $context;
    }
}
