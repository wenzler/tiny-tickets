<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Auth\UserDirectoryManager;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\DirectoryService;

final class TenantDirectoryController
{
    public function __construct(
        private readonly DirectoryService $directories,
        private readonly UserDirectoryManager $userDirectories,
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
        return Response::json(['data' => $this->directories->apiConfig($ctx, $tenantId)]);
    }

    public function save(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $tenantId = (string) ($params['id'] ?? '');
        if ($this->tenants->find($tenantId) === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        $directory = $this->directories->save($ctx, $tenantId, $request->json());
        return Response::json(['data' => $this->directories->sanitize($directory)]);
    }

    public function backend(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $tenantId = (string) ($params['id'] ?? '');
        if ($this->tenants->find($tenantId) === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        return Response::json(['data' => $this->directories->switchBackend($ctx, $tenantId, $request->json())]);
    }

    public function roleMappings(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $tenantId = (string) ($params['id'] ?? '');
        if ($this->tenants->find($tenantId) === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        $directory = $this->directories->saveRoleMappings($ctx, $tenantId, $request->json());
        return Response::json(['data' => $this->directories->sanitize($directory)]);
    }

    public function test(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $tenantId = (string) ($params['id'] ?? '');
        if ($this->tenants->find($tenantId) === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        $body = $request->json();
        $result = $this->directories->test($ctx, $tenantId, $body === [] ? null : $body);
        return Response::json(['data' => $result]);
    }

    public function lookup(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $query = $request->queryString('search', '') ?? '';
        $rows = $this->userDirectories->lookup($ctx, $query);
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }
}
