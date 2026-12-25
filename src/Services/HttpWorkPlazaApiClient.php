<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Contracts\WorkPlazaApiClientInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\RemoteProviderClient;

/**
 * Standalone-ready Work Plaza API client. Uses the shared remote provider
 * client for token-provider resolution, hardened transport policy, envelope
 * decoding and provider_* error mapping while preserving the legacy portal
 * paths as provider aliases.
 */
final class HttpWorkPlazaApiClient implements WorkPlazaApiClientInterface
{
    private readonly RemoteProviderClient $client;

    /**
     * @param array<string,mixed> $options optional remote endpoint/security policy
     * @param string[] $staticHeaders additional raw header lines
     */
    public function __construct(
        string $baseUrl,
        HttpTransportInterface $transport,
        \Closure $tokenProvider,
        array $options = [],
        array $staticHeaders = [],
    ) {
        $defaults = $options === [] ? ['requireHttps' => false, 'allowInsecureHttp' => true] : [];
        $this->client = new RemoteProviderClient(
            $baseUrl,
            $transport,
            $tokenProvider,
            AppGrantService::APP_WORK_PLAZA,
            AppGrantService::PROVIDER_TINY_TICKETS,
            $options,
            $staticHeaders,
            $defaults,
            'The Work Plaza app token provider did not return a token.'
        );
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
        return $this->client->requestArray($ctx, $method, '/api/tiny-tickets/v1/portal' . $path, $query, $body);
    }

    private function asArray(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
