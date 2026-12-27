<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Services\IdentityFederationService;
use TinyTickets\Services\TenantResolver;

/** Public trusted-identity-provider discovery and user-delegated assertion exchange. */
final class IdentityFederationController
{
    public function __construct(
        private readonly IdentityFederationService $federation,
        private readonly ?TenantResolver $tenantResolver = null,
    ) {
    }

    public function providers(Request $request): Response
    {
        $tenant = $this->requireTenant($request);
        return Response::json(['data' => $this->federation->publicProviders($tenant)]);
    }

    public function exchange(Request $request): Response
    {
        // Token exchange only accepts a trusted IdP assertion, never an
        // existing Tiny Tickets bearer/app token (no chaining/escalation).
        if (trim((string) ($request->header('authorization') ?? '')) !== '') {
            throw new HttpException(403, 'identity_token_exchange_forbidden', 'Identity federation exchange accepts only a trusted IdP assertion, not an existing Tiny Tickets bearer or app token.');
        }
        $tenant = $this->requireTenant($request);
        return Response::json(['data' => $this->federation->exchange($tenant, $request->json(), $request->ip)]);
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
            throw HttpException::validation(['tenant' => 'Select a tenant workspace for identity federation.']);
        }
        return $tenant;
    }
}
