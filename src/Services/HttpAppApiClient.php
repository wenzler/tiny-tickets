<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AppApiClientInterface;
use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use RuntimeException;

/** Remote app API adapter (split app-server deployment shape). */
final class HttpAppApiClient implements AppApiClientInterface
{
    public function __construct(
        private readonly string $baseUrl,
        private readonly HttpTransportInterface $transport,
        private readonly \Closure $tokenProvider,
        private readonly string $callingApp,
        private readonly string $providerApp,
    ) {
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
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
            'X-Calling-App: ' . $this->callingApp,
        ];
        if (isset($params['_correlationId']) && is_string($params['_correlationId']) && $params['_correlationId'] !== '') {
            $headers[] = 'X-Correlation-Id: ' . $params['_correlationId'];
        }
        if (isset($params['_idempotencyKey']) && is_string($params['_idempotencyKey']) && $params['_idempotencyKey'] !== '') {
            $headers[] = 'X-Idempotency-Key: ' . $params['_idempotencyKey'];
        }
        $body = null;
        $method = 'GET';
        $query = [];
        foreach ($params as $key => $value) {
            if (str_starts_with((string) $key, '_')) {
                continue;
            }
            if ($method === 'GET') {
                $query[(string) $key] = $value;
            }
        }
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $response = $this->transport->request($method, $url, $headers, $body);
        $decoded = json_decode((string) ($response['body'] ?? ''), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('The provider app returned an invalid JSON response.');
        }
        if (($response['status'] ?? 500) >= 400) {
            $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
            throw new HttpException(
                (int) ($response['status'] ?? 500),
                (string) ($error['code'] ?? 'app_provider_error'),
                (string) ($error['message'] ?? 'The provider app request failed.'),
                is_array($error['details'] ?? null) ? $error['details'] : []
            );
        }
        $data = $decoded['data'] ?? $decoded;
        return is_array($data) ? $data : [];
    }
}
