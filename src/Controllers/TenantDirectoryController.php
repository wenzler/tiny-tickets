<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Contracts\TenantRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Auth\UserDirectoryManager;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\AuthSecurityService;
use TinyTickets\Services\DirectoryProvisioningService;
use TinyTickets\Services\DirectoryService;

final class TenantDirectoryController
{
    public function __construct(
        private readonly DirectoryService $directories,
        private readonly UserDirectoryManager $userDirectories,
        private readonly TenantRepositoryInterface $tenants,
        private readonly AuthService $auth,
        private readonly ?DirectoryProvisioningService $provisioning = null,
        private readonly ?AuthSecurityService $security = null,
    ) {
    }

    public function authConfig(Request $request, array $params): Response
    {
        if ($this->security === null) {
            throw new HttpException(500, 'server_error', 'Authentication security service is not configured.');
        }
        $ctx = $this->auth->requireContext();
        $tenantId = (string) ($params['id'] ?? '');
        if ($this->tenants->find($tenantId) === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        return Response::json(['data' => $this->security->getConfig($ctx, $tenantId)]);
    }

    public function saveAuthConfig(Request $request, array $params): Response
    {
        if ($this->security === null) {
            throw new HttpException(500, 'server_error', 'Authentication security service is not configured.');
        }
        $ctx = $this->auth->requireContext();
        $tenantId = (string) ($params['id'] ?? '');
        if ($this->tenants->find($tenantId) === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        return Response::json(['data' => $this->security->saveConfig($ctx, $tenantId, $request->json())]);
    }

    public function show(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $tenantId = (string) ($params['id'] ?? '');
        if ($this->tenants->find($tenantId) === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        $config = $this->directories->apiConfig($ctx, $tenantId);
        if ($config !== null && $this->provisioning !== null) {
            $config['groupSync'] = $this->provisioning->groupSyncStatus($tenantId);
        }
        return Response::json(['data' => $config]);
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

    public function syncGroups(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $tenantId = (string) ($params['id'] ?? '');
        if ($this->tenants->find($tenantId) === null) {
            throw HttpException::notFound('Tenant not found.', 'tenant_not_found');
        }
        if ($this->provisioning === null) {
            throw new HttpException(500, 'server_error', 'Directory provisioning service unavailable.');
        }
        return Response::json(['data' => $this->provisioning->syncTenantGroups($ctx, $tenantId)]);
    }

    public function lookup(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $query = $request->queryString('search', '') ?? '';
        $rows = $this->userDirectories->lookup($ctx, $query);
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }
}
