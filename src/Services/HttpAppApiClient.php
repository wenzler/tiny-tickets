<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AppApiClientInterface;
use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\ProviderHttpExecutor;
use TinyTickets\Support\ProviderHttpPolicy;
use RuntimeException;

/** Remote app API adapter (split app-server deployment shape). */
final class HttpAppApiClient implements AppApiClientInterface
{
    /** @var array<string,mixed> */
    private readonly array $options;
    /** @var string[] */
    private readonly array $staticHeaders;

    /**
     * @param array<string,mixed> $options remote execution/security policy options
     * @param string[] $staticHeaders additional raw header lines (for example provider API key)
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly HttpTransportInterface $transport,
        private readonly \Closure $tokenProvider,
        private readonly string $callingApp,
        private readonly string $providerApp,
        array $options = [],
        array $staticHeaders = [],
    ) {
        $this->options = ProviderHttpPolicy::normaliseOptions($options);
        $this->staticHeaders = array_values($staticHeaders);
    }

    public function appId(): string
    {
        return $this->callingApp;
    }

    public function providerApp(): string
    {
        return $this->providerApp;
    }

    public function call(AuthContextDTO $ctx, string $operation, array $params = []): array
    {
        $tokenResult = ($this->tokenProvider)($ctx, $this->callingApp, $this->providerApp);
        $token = is_array($tokenResult) ? (string) ($tokenResult['token'] ?? '') : (string) $tokenResult;
        if ($token === '') {
            throw new RuntimeException('The app token provider did not return a token.');
        }
        $base = rtrim($this->baseUrl, '/');
        if ($base === '') {
            throw new RuntimeException('The provider app base URL is not configured.');
        }
        $url = $base . '/api/apps/' . rawurlencode($this->providerApp) . '/' . ltrim($operation, '/');
        $headers = array_merge([
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
            'X-Calling-App: ' . $this->callingApp,
        ], $this->staticHeaders);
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
        $method = 'GET';
        $body = null;
        $query = [];
        $methodInput = isset($params['_method']) && is_string($params['_method']) ? strtoupper($params['_method']) : null;
        if ($methodInput !== null && in_array($methodInput, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            $method = $methodInput;
        }
        if ($method === 'GET' || $method === 'DELETE') {
            foreach ($params as $key => $value) {
                if (str_starts_with((string) $key, '_')) {
                    continue;
                }
                $query[(string) $key] = $value;
            }
            if ($query !== []) {
                $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            }
        } else {
            $payload = [];
            foreach ($params as $key => $value) {
                if (str_starts_with((string) $key, '_')) {
                    continue;
                }
                $payload[(string) $key] = $value;
            }
            $headers = ProviderHttpExecutor::withHeader($headers, 'Content-Type', 'application/json');
            $body = json_encode($payload === [] ? new \stdClass() : $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (!isset($options['idempotencyKey']) || !is_string($options['idempotencyKey'])) {
                $options['idempotencyKey'] = 'idem_' . bin2hex(random_bytes(8));
            }
        }
        $response = ProviderHttpExecutor::request($this->transport, $method, $url, $headers, $body, $options);
        $decoded = json_decode((string) ($response['body'] ?? ''), true);
        if (!is_array($decoded)) {
            throw new HttpException(502, 'provider_invalid_response', 'The provider app returned an invalid JSON response.', [
                'correlationId' => $response['correlationId'] ?? null,
            ]);
        }
        if (($response['status'] ?? 500) >= 400) {
            $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
            throw new HttpException(
                (int) ($response['status'] ?? 500),
                (string) ($error['code'] ?? 'app_provider_error'),
                (string) ($error['message'] ?? 'The provider app request failed.'),
                array_merge(is_array($error['details'] ?? null) ? $error['details'] : [], [
                    'correlationId' => $response['correlationId'] ?? null,
                ])
            );
        }
        $data = $decoded['data'] ?? $decoded;
        return is_array($data) ? $data : [];
    }
}
