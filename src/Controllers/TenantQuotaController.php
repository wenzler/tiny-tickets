<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\TenantQuotaService;

final class TenantQuotaController
{
    public function __construct(
        private readonly TenantQuotaService $quotas,
        private readonly TenantRepositoryInterface $tenants,
        private readonly AuthService $auth,
    ) {
    }

    public function show(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $tenantId = (string) ($params['id'] ?? '');
        if ($this->tenants->find($tenantId) === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        return Response::json(['data' => $this->quotas->getConfig($ctx, $tenantId)]);
    }

    public function save(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $tenantId = (string) ($params['id'] ?? '');
        if ($this->tenants->find($tenantId) === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        return Response::json(['data' => $this->quotas->saveConfig($ctx, $tenantId, $request->json())]);
    }
}
