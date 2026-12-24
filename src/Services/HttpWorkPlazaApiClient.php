<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Contracts\WorkPlazaApiClientInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use RuntimeException;
use TinyTickets\Support\ProviderHttpExecutor;
use TinyTickets\Support\ProviderHttpPolicy;

/**
 * Standalone-ready Work Plaza API client.
 *
 * Calls the Tiny Tickets portal provider endpoints under
 * `/api/tiny-tickets/v1/portal/...` with a short-lived delegated app token
 * obtained from the supplied token provider (normally the platform app-token
 * exchange endpoint or a server-side credential broker). Implements the same
 * WorkPlazaApiClientInterface as LocalWorkPlazaApiClient, so the Work Plaza
 * facade, controller and frontend do not change when deployed separately.
 */
final class HttpWorkPlazaApiClient implements WorkPlazaApiClientInterface
{
    /** @var array<string,mixed> */
    private readonly array $options;
    /** @var string[] */
    private readonly array $staticHeaders;

    /**
     * @param array<string,mixed> $options optional remote endpoint/security policy
     * @param string[] $staticHeaders additional raw header lines
     */
    public function __construct(
        private readonly string $baseUrl,
        private readonly HttpTransportInterface $transport,
        private readonly \Closure $tokenProvider,
        array $options = [],
        array $staticHeaders = [],
    ) {
        $defaults = $options === [] ? ['requireHttps' => false, 'allowInsecureHttp' => true] : [];
        $this->options = ProviderHttpPolicy::normaliseOptions(array_replace($defaults, $options));
        $this->staticHeaders = array_values($staticHeaders);
    }

    public function overview(AuthContextDTO $ctx): array
    {
        return $this->asArray($this->request($ctx, 'GET', '/overview'));
    }

    public function catalogueList(AuthContextDTO $ctx, array $params = []): array
    {
        $query = [];
        foreach (['category', 'search', 'q', 'limit', 'offset'] as $key) {
            if (isset($params[$key]) && $params[$key] !== '') {
                $query[$key] = $params[$key];
            }
        }
        return $this->asArray($this->request($ctx, 'GET', '/catalogue', $query));
    }

    public function categories(AuthContextDTO $ctx): array
    {
        return $this->asArray($this->request($ctx, 'GET', '/categories'));
    }

    public function ciReferences(AuthContextDTO $ctx, array $params = []): array
    {
        $query = [];
        foreach (['search', 'q', 'type', 'limit', 'offset'] as $key) {
            if (isset($params[$key]) && $params[$key] !== '') {
                $query[$key] = $params[$key];
            }
        }
        return $this->asArray($this->request($ctx, 'GET', '/cis', $query));
    }

    public function catalogueShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->asArray($this->request($ctx, 'GET', '/catalogue/' . rawurlencode($id)));
    }

    public function submitRequest(AuthContextDTO $ctx, array $input): array
    {
        return $this->asArray($this->request($ctx, 'POST', '/requests', [], $input));
    }

    public function requestList(AuthContextDTO $ctx): array
    {
        return $this->asArray($this->request($ctx, 'GET', '/requests'));
    }

    public function requestShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->asArray($this->request($ctx, 'GET', '/requests/' . rawurlencode($id)));
    }

    public function requestAction(AuthContextDTO $ctx, string $id, array $input): array
    {
        return $this->asArray($this->request($ctx, 'POST', '/requests/' . rawurlencode($id) . '/action', [], $input));
    }

    public function requestMessage(AuthContextDTO $ctx, string $id, array $input): array
    {
        return $this->asArray($this->request($ctx, 'POST', '/requests/' . rawurlencode($id) . '/messages', [], $input));
    }

    public function incidentList(AuthContextDTO $ctx): array
    {
        return $this->asArray($this->request($ctx, 'GET', '/incidents'));
    }

    public function incidentShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->asArray($this->request($ctx, 'GET', '/incidents/' . rawurlencode($id)));
    }

    public function incidentReply(AuthContextDTO $ctx, string $id, array $input): array
    {
        return $this->asArray($this->request($ctx, 'POST', '/incidents/' . rawurlencode($id) . '/replies', [], $input));
    }

    public function feedbackList(AuthContextDTO $ctx): array
    {
        return $this->asArray($this->request($ctx, 'GET', '/feedback'));
    }

    public function approvalInbox(AuthContextDTO $ctx): array
    {
        return $this->asArray($this->request($ctx, 'GET', '/approvals'));
    }

    public function decideApproval(AuthContextDTO $ctx, string $approvalId, array $input): array
    {
        return $this->asArray($this->request($ctx, 'POST', '/approvals/' . rawurlencode($approvalId) . '/decision', [], $input));
    }

    public function helpList(AuthContextDTO $ctx, array $params = []): array
    {
        $query = [];
        $search = trim((string) ($params['search'] ?? ''));
        if ($search !== '') {
            $query['search'] = $search;
        }
        return $this->asArray($this->request($ctx, 'GET', '/help', $query));
    }

    public function helpShow(AuthContextDTO $ctx, string $id): array
    {
        return $this->asArray($this->request($ctx, 'GET', '/help/' . rawurlencode($id)));
    }

    /** @param array<string, mixed> $query @param array<string, mixed>|null $body */
    private function request(AuthContextDTO $ctx, string $method, string $path, array $query = [], ?array $body = null): mixed
    {
        $tokenResult = ($this->tokenProvider)($ctx);
        $token = is_array($tokenResult) ? (string) ($tokenResult['token'] ?? '') : (string) $tokenResult;
        if ($token === '') {
            throw new RuntimeException('The Work Plaza app token provider did not return a token.');
        }
        $base = rtrim($this->baseUrl, '/');
        if ($base === '') {
            throw new RuntimeException('The Tiny Tickets provider base URL is not configured.');
        }
        $url = $base . '/api/tiny-tickets/v1/portal' . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        $headers = array_merge([
            'Accept: application/json',
            'Authorization: Bearer ' . $token,
        ], $this->staticHeaders);
        $payload = null;
        $options = $this->options;
        if ($body !== null) {
            $headers[] = 'Content-Type: application/json';
            $payload = json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            if (!isset($options['idempotencyKey']) || !is_string($options['idempotencyKey'])) {
                $options['idempotencyKey'] = 'idem_' . bin2hex(random_bytes(8));
            }
        }
        $response = ProviderHttpExecutor::request($this->transport, strtoupper($method), $url, $headers, $payload, $options);
        $status = (int) ($response['status'] ?? 0);
        $raw = (string) ($response['body'] ?? '');
        try {
            $decoded = $raw === '' ? [] : json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new HttpException(502, 'provider_invalid_response', sprintf('Work Plaza provider API returned invalid JSON (HTTP %d).', $status), [
                'correlationId' => $response['correlationId'] ?? null,
            ]);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException(sprintf('Work Plaza provider API returned an invalid payload (HTTP %d).', $status));
        }
        if ($status >= 400) {
            $error = is_array($decoded['error'] ?? null) ? $decoded['error'] : [];
            throw new HttpException(
                $status,
                (string) ($error['code'] ?? 'provider_api_error'),
                (string) ($error['message'] ?? 'The provider API request failed.'),
                is_array($error['details'] ?? null) ? $error['details'] : []
            );
        }
        if ($status < 200 || $status >= 300 || !array_key_exists('data', $decoded)) {
            throw new HttpException(502, 'provider_invalid_response', sprintf('Work Plaza provider API returned an unexpected response (HTTP %d).', $status), ['correlationId' => $response['correlationId'] ?? null]);
        }
        return $decoded['data'];
    }

    private function asArray(mixed $value): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('Work Plaza provider API returned a non-array data payload.');
        }
        return $value;
    }
}
