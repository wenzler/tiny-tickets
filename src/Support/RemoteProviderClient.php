<?php

declare(strict_types=1);

namespace TinyTickets\Support;

use RuntimeException;
use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;

/**
 * Shared remote provider HTTP client implementation: token-provider lookup,
 * URL construction, correlation/idempotency propagation, hardened transport
 * execution, JSON envelope decoding and structured provider_* error mapping.
 */
final class RemoteProviderClient
{
    /** @var array<string,mixed> */
    private readonly array $options;
    /** @var string[] */
    private readonly array $staticHeaders;

    /**
     * @param array<string,mixed> $options
     * @param string[] $staticHeaders
     * @param array<string,mixed> $defaultOptions applied before explicit options
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly HttpTransportInterface $transport,
        private readonly \Closure $tokenProvider,
        private readonly string $callingApp,
        private readonly string $providerApp,
        array $options = [],
        array $staticHeaders = [],
        array $defaultOptions = [],
        private readonly string $tokenError = 'The app token provider did not return a token.',
    ) {
        $this->options = ProviderHttpPolicy::normaliseOptions(array_replace($defaultOptions, $options));
        $this->staticHeaders = array_values($staticHeaders);
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public function callOperation(AuthContextDTO $ctx, string $operation, array $params = []): array
    {
        $method = 'GET';
        $methodInput = isset($params['_method']) && is_string($params['_method']) ? strtoupper($params['_method']) : null;
        if ($methodInput !== null && in_array($methodInput, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $method = $methodInput;
        }
        $payload = [];
        foreach ($params as $key => $value) {
            if (str_starts_with((string) $key, '_')) {
                continue;
            }
            $payload[(string) $key] = $value;
        }
        $options = $this->options;
        if (isset($params['_correlationId']) && is_string($params['_correlationId']) && $params['_correlationId'] !== '') {
            $options['correlationId'] = $params['_correlationId'];
        }
        if (isset($params['_idempotencyKey']) && is_string($params['_idempotencyKey']) && $params['_idempotencyKey'] !== '') {
            $options['idempotencyKey'] = $params['_idempotencyKey'];
        }
        if (isset($params['_idempotent']) && $params['_idempotent'] === true) {
            $options['idempotent'] = true;
        }
        $path = '/api/apps/' . rawurlencode($this->providerApp) . '/' . ltrim($operation, '/');
        $query = in_array($method, ['GET', 'DELETE'], true) ? $payload : [];
        $body = in_array($method, ['GET', 'DELETE'], true) ? null : $payload;
        $result = $this->request($ctx, $method, $path, $query, $body, $options);
        $data = $result['data'];
        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed>|null $body
     * @param array<string,mixed> $options
     * @return array<string,mixed>
     */
    public function requestArray(AuthContextDTO $ctx, string $method, string $path, array $query = [], ?array $body = null, array $options = []): array
    {
        $result = $this->request($ctx, strtoupper($method), $path, $query, $body, $options);
        if (!is_array($result['data'])) {
            throw new HttpException(502, 'provider_invalid_response', 'The provider app returned a non-array data payload.', [
                'correlationId' => $result['correlationId'] ?? null,
            ]);
        }
        return $result['data'];
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed>|null $body
     * @param array<string,mixed> $options
     * @return array{data:mixed,status:int,correlationId:string}
     */
    private function request(AuthContextDTO $ctx, string $method, string $path, array $query, ?array $body, array $options): array
    {
        $tokenResult = ($this->tokenProvider)($ctx, $this->callingApp, $this->providerApp);
        $token = is_array($tokenResult) ? (string) ($tokenResult['token'] ?? '') : (string) $tokenResult;
        if ($token === '') {
            throw new RuntimeException($this->tokenError);
        }
        $base = rtrim($this->baseUrl, '/');
        if ($base === '') {
            throw new RuntimeException('The provider app base URL is not configured.');
        }
        $url = $base . '/' . ltrim($path, '/');
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ];
        if ($this->callingApp !== '') {
            $headers[] = 'X-Calling-App: ' . $this->callingApp;
        }
        $headers = array_merge($headers, $this->staticHeaders);
        $payload = null;
        $options = array_replace($this->options, $options);
        if ($body !== null) {
            $headers = ProviderHttpExecutor::withHeader($headers, 'Content-Type', 'application/json');
            $payload = json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        if (!in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true)
            && (!isset($options['idempotencyKey']) || !is_string($options['idempotencyKey']) || $options['idempotencyKey'] === '')) {
            $options['idempotencyKey'] = 'idem_' . bin2hex(random_bytes(8));
        }
        $response = ProviderHttpExecutor::request($this->transport, strtoupper($method), $url, $headers, $payload, $options);
        $status = (int) ($response['status'] ?? 0);
        $raw = (string) ($response['body'] ?? '');
        try {
            $decoded = $raw === '' ? [] : json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new HttpException(502, 'provider_invalid_response', 'The provider app returned an invalid JSON response.', [
                'correlationId' => $response['correlationId'] ?? null,
                'status' => $status,
            ]);
        }
        if (!is_array($decoded)) {
            throw new HttpException(502, 'provider_invalid_response', 'The provider app returned an invalid response payload.', [
                'correlationId' => $response['correlationId'] ?? null,
                'status' => $status,
            ]);
        }
        if ($status >= 400) {
            $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
            $details = is_array($error['details'] ?? null) ? $error['details'] : [];
            $details['correlationId'] = $response['correlationId'] ?? null;
            throw new HttpException(
                $status,
                (string) ($error['code'] ?? 'provider_api_error'),
                (string) ($error['message'] ?? 'The provider app request failed.'),
                $details
            );
        }
        if ($status < 200 || $status >= 300 || !array_key_exists('data', $decoded)) {
            throw new HttpException(502, 'provider_invalid_response', 'The provider app returned an unexpected response.', [
                'correlationId' => $response['correlationId'] ?? null,
                'status' => $status,
            ]);
        }
        return [
            'data' => $decoded['data'],
            'status' => $status,
            'correlationId' => (string) ($response['correlationId'] ?? ''),
        ];
    }
}
