<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\TenantService;
use TinyTickets\Transformers\TenantTransformer;

final class TenantController
{
    public function __construct(
        private readonly TenantService $tenants,
        private readonly TenantTransformer $transformer,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        if (!$ctx->isMasterAdmin() && !$ctx->can('admin.tenant')) {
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
}
