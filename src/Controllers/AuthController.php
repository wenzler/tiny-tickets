<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Core\Session;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\StorageCapabilitiesDTO;
use TinyTickets\Dto\TenantDTO;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\AuthorizationService;
use TinyTickets\Services\MetaService;
use TinyTickets\Services\PluginCatalog;
use TinyTickets\Services\SetupService;
use TinyTickets\Services\TenantService;
use TinyTickets\Services\WorkspacePluginService;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Input;
use TinyTickets\Transformers\TenantTransformer;
use TinyTickets\Transformers\UserTransformer;

final class AuthController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly SetupService $setup,
        private readonly TenantService $tenantService,
        private readonly MetaService $meta,
        private readonly UserTransformer $userTransformer,
        private readonly TenantTransformer $tenantTransformer,
        private readonly Session $session,
        private readonly ?StorageCapabilitiesDTO $storage = null,
        private readonly ?WorkspacePluginService $workspacePlugins = null,
        private readonly ?PluginCatalog $pluginCatalog = null,
        private readonly ?AuthorizationService $authorization = null,
    ) {
    }

    public function session(Request $request): Response
    {
        try {
            $ctx = $this->auth->currentContext();
        } catch (HttpException $e) {
            // A rejected Basic credential must not prevent the SPA from
            // loading the login/setup page (which would cause an auth prompt loop).
            if ($e->status === 401) {
                $ctx = null;
            } else {
                throw $e;
            }
        }
        return Response::json([
            'data' => [
                'initialized' => $this->setup->isInitialized(),
                'authenticated' => $ctx !== null,
                'csrfToken' => $this->session->get('csrf_token'),
                'loginContext' => $this->setup->isInitialized() ? $this->loginContext() : null,
            ],
        ]);
    }

    /** @return array{companyName:string,modules:array<int,array{id:string,label:string,description:string,icon:string}>} */
    private function loginContext(): array
    {
        $tenants = $this->tenantService->all();
        usort($tenants, static fn (TenantDTO $a, TenantDTO $b): int => [($a->createdAt !== '' ? $a->createdAt : '9999'), $a->id] <=> [($b->createdAt !== '' ? $b->createdAt : '9999'), $b->id]);
        $tenant = $tenants[0] ?? null;
        $companyName = trim($tenant?->name ?? '');
        if ($companyName === '') {
            $companyName = trim($this->setup->appName());
        }
        if ($companyName === '') {
            $companyName = 'ITSM';
        }
        $modules = [];
        $catalog = $this->pluginCatalog?->all() ?? [];
        $enabled = $tenant !== null ? ($this->workspacePlugins?->enabledIds($tenant->id) ?? []) : [];
        $neutral = [
            'tiny_tickets' => ['label' => 'IT service management', 'description' => 'Incidents, changes, problems, service requests and knowledge.', 'icon' => 'bi-diagram-3'],
            'scope_crepe' => ['label' => 'Project delivery', 'description' => 'Projects, backlogs, sprints, boards and ceremonies.', 'icon' => 'bi-kanban'],
            'doc_drawer' => ['label' => 'Documentation', 'description' => 'Drawers, Markdown pages, versioned files and approvals.', 'icon' => 'bi-journal-richtext'],
        ];
        foreach ($catalog as $app) {
            $id = (string) ($app['id'] ?? '');
            if ($id === '' || !in_array($id, $enabled, true)) {
                continue;
            }
            $copy = $neutral[$id] ?? null;
            $modules[] = [
                'id' => $id,
                'label' => $copy['label'] ?? (string) ($app['label'] ?? $id),
                'description' => $copy['description'] ?? (string) ($app['description'] ?? ''),
                'icon' => $copy['icon'] ?? (string) ($app['railIcon'] ?? 'bi-grid'),
            ];
        }
        return ['companyName' => $companyName, 'modules' => $modules];
    }

    public function login(Request $request): Response
    {
        $input = $request->json();
        $email = Input::str($input, 'email', '') ?? '';
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        $ctx = $this->auth->login($email, $password, $request->ip);
        return Response::json(['data' => $this->contextData($ctx)]);
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout();
        return Response::json(['data' => ['authenticated' => false]]);
    }

    public function context(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->contextData($ctx)]);
    }

    public function access(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->authorization === null) {
            throw new HttpException(500, 'server_error', 'Authorization catalog is not available.');
        }
        return Response::json(['data' => $this->authorization->catalog($ctx)]);
    }

    public function switchTenant(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $tenantId = Input::str($request->json(), 'tenantId', '') ?? '';
        if ($tenantId === '') {
            throw HttpException::validation(['tenantId' => 'Select a tenant.']);
        }
        $next = $this->auth->switchTenant($ctx, $tenantId);
        return Response::json(['data' => $this->contextData($next)]);
    }

    /** @return array<string, mixed> */
    private function contextData(AuthContextDTO $ctx): array
    {
        $tenants = [];
        if ($ctx->isMasterAdmin()) {
            foreach ($this->tenantService->all() as $tenant) {
                $tenants[] = $this->tenantTransformer->toApi($tenant, $tenant->id === $ctx->tenant->id);
            }
        }

        $data = [
            'user' => $this->userTransformer->toApi($ctx->user),
            'tenant' => $this->tenantTransformer->toApi($ctx->tenant, true),
            'tenants' => $tenants,
            'permissions' => $ctx->permissions,
            'meta' => $this->meta->build($ctx),
            'serverTime' => Dates::now(),
            'csrfToken' => $this->session->get('csrf_token'),
            'storage' => $this->storage?->toArray(),
        ];
        if ($this->authorization !== null) {
            $data['access'] = $this->authorization->catalog($ctx);
        }
        return $data;
    }
}
