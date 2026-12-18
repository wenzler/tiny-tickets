<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\DemoSeeder;
use TinyTickets\Services\TenantService;
use TinyTickets\Transformers\TenantTransformer;

final class TenantController
{
    public function __construct(
        private readonly TenantService $tenants,
        private readonly TenantTransformer $transformer,
        private readonly AuthService $auth,
        private readonly ?DemoSeeder $demoSeeder = null,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        if (!$ctx->isMasterAdmin() && !$ctx->can('core:admin.tenant')) {
            throw HttpException::forbidden('You do not have access to tenant settings.');
        }
        $tenants = $ctx->isMasterAdmin() ? $this->tenants->all() : [$ctx->tenant];
        $rows = array_map(
            fn (TenantDTO $tenant): array => $this->transformer->toApi($tenant, $tenant->id === $ctx->tenant->id),
            $tenants
        );
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $tenant = $this->tenants->create($ctx, $request->json());
        return Response::json(['data' => $this->transformer->toApi($tenant, false)], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $tenant = $this->tenants->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->transformer->toApi($tenant, $tenant->id === $ctx->tenant->id)]);
    }

    public function createDemo(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->demoSeeder === null) {
            throw new HttpException(500, 'demo_unavailable', 'Demo tenant seeding is not configured.');
        }
        $summary = $this->demoSeeder->seedAdditionalTenant($ctx->user);
        $tenant = $this->tenants->find((string) $summary['tenantId']);
        return Response::json(['data' => [
            'demo' => $summary,
            'tenant' => $tenant !== null ? $this->transformer->toApi($tenant, false) : null,
        ]], 201);
    }

    public function delete(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $summary = $this->tenants->delete($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $summary]);
    }
}
