<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Services\StandaloneAuthService;
use TinyTickets\Services\StandaloneDeploymentService;
use TinyTickets\Services\TenantResolver;

/** Public standalone app deployment contract and sessionless OIDC/token endpoints. */
final class StandaloneController
{
    public function __construct(
        private readonly StandaloneDeploymentService $deployments,
        private readonly StandaloneAuthService $auth,
        private readonly ?TenantResolver $tenantResolver = null,
    ) {
    }

    public function bootstrap(Request $request, array $params): Response
    {
        $tenant = $this->requireTenant($request);
        return Response::json(['data' => $this->deployments->bootstrap($tenant, (string) ($params['appId'] ?? ''))]);
    }

    public function health(Request $request, array $params): Response
    {
        $tenant = $this->requireTenant($request);
        return Response::json(['data' => $this->deployments->health($tenant, (string) ($params['appId'] ?? ''))]);
    }

    public function authStart(Request $request): Response
    {
        $tenant = $this->requireTenant($request);
        $input = $request->query;
        foreach ($request->json() as $key => $value) {
            if (!array_key_exists((string) $key, $input)) {
                $input[(string) $key] = $value;
            }
        }
        return Response::json(['data' => $this->auth->start($tenant, $input, $request->ip)]);
    }

    public function authToken(Request $request): Response
    {
        return Response::json(['data' => $this->auth->exchange($request->json(), $request->ip)]);
    }

    public function authRefresh(Request $request): Response
    {
        return Response::json(['data' => $this->auth->refresh($request->json(), $request->ip)]);
    }

    public function authRevoke(Request $request): Response
    {
        return Response::json(['data' => $this->auth->revoke($request->json(), $request->ip)]);
    }

    private function requireTenant(Request $request): TenantDTO
    {
        $explicit = $request->queryString('tenant') ?? $request->queryString('tenantSlug');
        if ($explicit === null) {
            $body = $request->json();
            if (is_string($body['tenant'] ?? null)) {
                $explicit = trim($body['tenant']);
            } elseif (is_string($body['tenantSlug'] ?? null)) {
                $explicit = trim($body['tenantSlug']);
            }
        }
        $tenant = $this->tenantResolver?->resolve($request, $explicit !== null ? trim($explicit) : null);
        if ($tenant === null) {
            throw HttpException::validation(['tenant' => 'Select a tenant workspace for this standalone app.']);
        }
        return $tenant;
    }
}
