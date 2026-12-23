<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\TenantService;
use TinyTickets\Services\TenantStorageService;
use TinyTickets\Services\TenantBackupService;
use TinyTickets\Transformers\TenantTransformer;

/** Platform control-plane tenant provisioning and tenant storage profile APIs. */
final class ControlController
{
    public function __construct(
        private readonly TenantService $tenants,
        private readonly TenantStorageService $storage,
        private readonly TenantTransformer $transformer,
        private readonly AuthService $auth,
        private readonly ?TenantBackupService $backups = null,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->requireMaster();
        $rows = array_map(fn ($tenant): array => $this->transformer->toApi($tenant, $tenant->id === $ctx->tenant->id), $this->tenants->all());
        return Response::json(['total' => count($rows), 'rows' => $rows]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->requireMaster();
        $tenant = $this->tenants->create($ctx, $request->json());
        return Response::json(['data' => $this->transformer->toApi($tenant, false)], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->requireMaster();
        $tenant = $this->tenants->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->transformer->toApi($tenant, $tenant->id === $ctx->tenant->id)]);
    }

    public function delete(Request $request, array $params): Response
    {
        $ctx = $this->requireMaster();
        $summary = $this->tenants->delete($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $summary]);
    }

    public function storage(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $summary = $this->storage->summary($ctx, (string) $params['id']);
        return Response::json(['data' => $summary]);
    }

    public function configureStorage(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $summary = $this->storage->configure($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $summary]);
    }

    public function testStorage(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $result = $this->storage->test($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $result], $result['ok'] ? 200 : 422);
    }

    public function backup(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->backups === null) {
            throw new HttpException(500, 'backup_unavailable', 'Tenant backup is not configured.');
        }
        return Response::json(['data' => $this->backups->backup($ctx, (string) $params['id'])]);
    }

    public function restore(Request $request): Response
    {
        $ctx = $this->requireMaster();
        if ($this->backups === null) {
            throw new HttpException(500, 'backup_unavailable', 'Tenant restore is not configured.');
        }
        $body = $request->json();
        $package = $body['package'] ?? $body;
        if (!is_array($package)) {
            throw HttpException::validation(['package' => 'Upload or paste a tenant backup package.']);
        }
        $options = is_array($body['options'] ?? null) ? $body['options'] : [];
        foreach (['name', 'slug', 'storage', 'admin', 'domains'] as $key) {
            if (array_key_exists($key, $body) && !array_key_exists($key, $options)) {
                $options[$key] = $body[$key];
            }
        }
        return Response::json(['data' => $this->backups->restore($ctx, $package, $options)], 201);
    }

    private function requireMaster(): \TinyTickets\Dto\AuthContextDTO
    {
        $ctx = $this->auth->requireContext();
        if (!$ctx->isPlatformAdmin()) {
            throw HttpException::forbidden('Only platform administrators can manage tenants.');
        }
        return $ctx;
    }
}
