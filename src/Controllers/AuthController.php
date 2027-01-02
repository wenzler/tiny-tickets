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
use TinyTickets\Data\Tenant\TenantStorageRouter;
use TinyTickets\Services\TenantResolver;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\AuthSecurityService;
use TinyTickets\Services\OidcService;
use TinyTickets\Services\AuthorizationService;
use TinyTickets\Services\MetaService;
use TinyTickets\Services\PluginCatalog;
use TinyTickets\Services\SetupService;
use TinyTickets\Services\StandaloneAuthService;
use TinyTickets\Services\EffectiveAccessService;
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
        private readonly ?TenantResolver $tenantResolver = null,
        private readonly ?TenantStorageRouter $tenantStorage = null,
        private readonly ?AuthSecurityService $security = null,
        private readonly ?OidcService $oidc = null,
        private readonly ?StandaloneAuthService $standaloneAuth = null,
        private readonly ?EffectiveAccessService $effectiveAccess = null,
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
        $tenant = $this->resolveTenant($request);
        return Response::json([
            'data' => [
                'initialized' => $this->setup->isInitialized(),
                'authenticated' => $ctx !== null,
                'csrfToken' => $this->session->get('csrf_token'),
                'loginContext' => $this->setup->isInitialized() ? $this->loginContext($tenant) : null,
            ],
        ]);
    }

    public function publicTenants(Request $request): Response
    {
        $rows = [];
        foreach ($this->tenantService->all() as $tenant) {
            if (($tenant->storage['state'] ?? 'active') !== 'active') {
                continue;
            }
            $rows[] = [
                'slug' => $tenant->slug,
                'name' => $tenant->name,
                'brandColor' => $tenant->brandColor,
                'logoUrl' => $tenant->logoUrl,
                'domains' => array_values($tenant->domains),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcasecmp($a['name'], $b['name']));
        return Response::json(['data' => ['tenants' => $rows]]);
    }

    /** @return array{companyName:string,modules:array<int,array{id:string,label:string,description:string,icon:string}>,tenant:?array<string,mixed>,tenants:array<int,array<string,mixed>>} */
    private function loginContext(?TenantDTO $resolvedTenant = null): array
    {
        $tenants = $this->tenantService->all();
        usort($tenants, static fn (TenantDTO $a, TenantDTO $b): int => [($a->createdAt !== '' ? $a->createdAt : '9999'), $a->id] <=> [($b->createdAt !== '' ? $b->createdAt : '9999'), $b->id]);
        $tenant = $resolvedTenant;
        if ($tenant === null && count($tenants) === 1) {
            $tenant = $tenants[0];
        }
        $companyName = trim($tenant?->name ?? $this->setup->appName());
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
        $publicTenant = $tenant === null ? null : [
            'slug' => $tenant->slug,
            'name' => $tenant->name,
            'brandColor' => $tenant->brandColor,
            'logoUrl' => $tenant->logoUrl,
            'loginMessage' => $tenant->loginMessage,
            'domains' => array_values($tenant->domains),
            'oidc' => $this->security !== null ? $this->security->publicOidc($tenant->id) : ['enabled' => false, 'displayName' => 'Single sign-on'],
        ];
        $tenantList = array_map(static fn (TenantDTO $t): array => [
            'slug' => $t->slug,
            'name' => $t->name,
            'brandColor' => $t->brandColor,
        ], $tenants);
        return [
            'companyName' => $companyName,
            'modules' => $modules,
            'tenant' => $publicTenant,
            'tenants' => $resolvedTenant === null ? $tenantList : [],
        ];
    }

    private function resolveTenant(Request $request, ?string $explicitSlug = null): ?TenantDTO
    {
        return $this->tenantResolver?->resolve($request, $explicitSlug);
    }

    public function login(Request $request): Response
    {
        $input = $request->json();
        $email = Input::str($input, 'email', '') ?? '';
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        $explicit = Input::str($input, 'tenant', null) ?? Input::str($input, 'tenantSlug', null);
        if ($explicit !== null && trim($explicit) !== '' && $this->resolveTenant($request, trim($explicit)) === null) {
            throw HttpException::validation(['tenant' => 'Select a valid tenant workspace.']);
        }
        $tenant = $this->resolveTenant($request, $explicit !== null ? trim($explicit) : null);
        $ctx = $this->auth->login($email, $password, $request->ip, $tenant?->id);
        return Response::json(['data' => $this->contextData($ctx)]);
    }

    public function logout(Request $request): Response
    {
        $this->auth->logout();
        return Response::json(['data' => ['authenticated' => false]]);
    }

    public function forgotPassword(Request $request): Response
    {
        $input = $request->json();
        $email = Input::normalizeEmail((string) ($input['email'] ?? ''));
        if (!Input::isEmail($email)) {
            throw HttpException::validation(['email' => 'Enter a valid email address.']);
        }
        $explicit = Input::str($input, 'tenant', null) ?? Input::str($input, 'tenantSlug', null);
        $tenant = $this->resolveTenant($request, $explicit !== null ? trim($explicit) : null);
        $this->security?->requestPasswordReset($tenant?->id, $email, $request->ip);
        return Response::json(['data' => ['sent' => true, 'message' => 'If an active local account matches this address, a reset link has been queued.']], 202);
    }

    public function resetPassword(Request $request): Response
    {
        if ($this->security === null) {
            throw new HttpException(500, 'server_error', 'Authentication service is not configured.');
        }
        $input = $request->json();
        $token = is_string($input['token'] ?? null) ? $input['token'] : '';
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        $confirm = is_string($input['passwordConfirm'] ?? null) ? $input['passwordConfirm'] : null;
        $tenantSlug = Input::str($input, 'tenant', null) ?? Input::str($input, 'tenantSlug', null) ?? $request->queryString('tenant');
        $result = $this->security->consumePasswordToken($token, $password, $confirm, $tenantSlug);
        return Response::json(['data' => $result]);
    }

    public function mfaVerify(Request $request): Response
    {
        $input = $request->json();
        $challengeId = is_string($input['challengeId'] ?? null) ? $input['challengeId'] : '';
        $code = is_string($input['code'] ?? null) ? $input['code'] : '';
        if ($challengeId === '' || trim($code) === '') {
            throw HttpException::validation([
                'challengeId' => $challengeId === '' ? 'The MFA challenge is missing.' : '',
                'code' => trim($code) === '' ? 'Enter an authenticator or recovery code.' : '',
            ]);
        }
        $ctx = $this->auth->completeMfaLogin($challengeId, $code, $request->ip);
        return Response::json(['data' => $this->contextData($ctx)]);
    }

    public function mfaStatus(Request $request): Response
    {
        if ($this->security === null) {
            throw new HttpException(500, 'server_error', 'MFA service is not configured.');
        }
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->security->mfaStatus($ctx)]);
    }

    public function mfaBegin(Request $request): Response
    {
        if ($this->security === null) {
            throw new HttpException(500, 'server_error', 'MFA service is not configured.');
        }
        return Response::json(['data' => $this->security->beginMfa($this->auth->requireContext())]);
    }

    public function mfaConfirm(Request $request): Response
    {
        if ($this->security === null) {
            throw new HttpException(500, 'server_error', 'MFA service is not configured.');
        }
        $code = is_string($request->json()['code'] ?? null) ? (string) $request->json()['code'] : '';
        return Response::json(['data' => $this->security->confirmMfa($this->auth->requireContext(), $code)]);
    }

    public function mfaDisable(Request $request): Response
    {
        if ($this->security === null) {
            throw new HttpException(500, 'server_error', 'MFA service is not configured.');
        }
        $input = $request->json();
        return Response::json(['data' => $this->security->disableMfa(
            $this->auth->requireContext(),
            is_string($input['code'] ?? null) ? (string) $input['code'] : '',
            is_string($input['password'] ?? null) ? (string) $input['password'] : null
        )]);
    }

    public function sessions(Request $request): Response
    {
        if ($this->security === null) {
            throw new HttpException(500, 'server_error', 'Session service is not configured.');
        }
        $ctx = $this->auth->requireContext();
        $rows = $this->security->listSessions($ctx);
        return Response::json(['data' => ['items' => $rows, 'total' => count($rows)]]);
    }

    public function revokeSession(Request $request, array $params): Response
    {
        if ($this->security === null) {
            throw new HttpException(500, 'server_error', 'Session service is not configured.');
        }
        $ctx = $this->auth->requireContext();
        $result = $this->security->revokeSession($ctx, (string) ($params['id'] ?? ''));
        if (!empty($result['current'])) {
            $this->auth->logout();
        }
        return Response::json(['data' => $result]);
    }

    public function revokeOtherSessions(Request $request): Response
    {
        if ($this->security === null) {
            throw new HttpException(500, 'server_error', 'Session service is not configured.');
        }
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => ['revoked' => $this->security->revokeOtherSessions($ctx)]]);
    }

    public function events(Request $request): Response
    {
        if ($this->security === null) {
            throw new HttpException(500, 'server_error', 'Authentication audit service is not configured.');
        }
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->security->listEvents($ctx, $request->query)]);
    }

    public function oidcStart(Request $request): Response
    {
        if ($this->oidc === null) {
            throw new HttpException(500, 'server_error', 'OIDC service is not configured.');
        }
        $explicit = $request->queryString('tenant') ?? $request->queryString('tenantSlug');
        $tenant = $this->resolveTenant($request, $explicit !== null ? trim($explicit) : null);
        if ($tenant === null) {
            throw HttpException::validation(['tenant' => 'Select a tenant workspace for single sign-on.']);
        }
        $returnTo = $request->queryString('returnTo') ?? '';
        return Response::json(['data' => $this->oidc->start($tenant, $returnTo, $request->ip)]);
    }

    public function oidcCallback(Request $request): Response
    {
        if ($this->oidc === null) {
            throw new HttpException(500, 'server_error', 'OIDC service is not configured.');
        }
        $result = $this->oidc->callback($request->queryString('code') ?? '', $request->queryString('state') ?? '', $request->ip);
        if (($result['flow'] ?? '') === 'standalone') {
            if ($this->standaloneAuth === null) {
                throw new HttpException(500, 'server_error', 'Standalone authentication is not configured.');
            }
            $standalone = $this->standaloneAuth->completeOidcLogin($result, $request->ip);
            return new Response(302, ['Location' => $standalone['redirectUrl']], null);
        }
        $ctx = $this->auth->establishSession($result['user'], $result['tenantId'], 'oidc', $result['user']->email, $request->ip);
        $this->security?->recordEvent($result['tenantId'], $result['user']->id, 'login', 'success', ['provider' => 'oidc'], $result['user']->email, $request->ip);
        $target = '/#' . ($result['returnTo'] !== '/' ? $result['returnTo'] : '/');
        return new Response(302, ['Location' => $target], null);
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

    public function effectiveAccess(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->effectiveAccess === null) {
            throw new HttpException(500, 'server_error', 'Effective access projection is not available.');
        }
        $input = [];
        foreach ([
            'view' => ['view', 'projection'],
            'app' => ['app', 'appId'],
            'workspaceId' => ['workspace', 'workspaceId'],
            'workspaceType' => ['workspaceType', 'workspace_type'],
            'objectType' => ['object', 'objectType'],
            'objectId' => ['objectId', 'object_id'],
            'screen' => ['screen', 'screenId'],
            'operation' => ['operation'],
            'activeTeamId' => ['activeTeamId', 'active_team_id'],
            'scopeType' => ['scopeType', 'scope_type'],
            'scopeId' => ['scopeId', 'scope_id'],
            'query' => ['query'],
            'input' => ['input'],
        ] as $target => $keys) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $request->query)) {
                    $input[$target] = $request->query[$key];
                    break;
                }
            }
        }
        $projection = $this->effectiveAccess->project($ctx, $input);
        $etag = '"' . (string) ($projection['etag'] ?? '') . '"';
        $headers = [
            'ETag' => $etag,
            'Cache-Control' => 'private, no-cache',
            'Vary' => 'Authorization, Cookie',
            'X-Effective-Access-Fingerprint' => (string) ($projection['contextFingerprint'] ?? ''),
        ];
        $ifNone = trim((string) ($request->header('if-none-match') ?? ''));
        if ($ifNone !== '' && ($ifNone === $etag || trim($ifNone, '"') === (string) ($projection['etag'] ?? ''))) {
            return new Response(304, $headers, null);
        }
        return Response::json(['data' => $projection], 200, $headers);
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
        if ($ctx->isPlatformAdmin()) {
            foreach ($this->tenantService->all() as $tenant) {
                if (!$ctx->hasRole(\TinyTickets\Support\Roles::MASTER) && !$ctx->hasTenantAdminGrant($tenant->id)) {
                    continue;
                }
                $tenants[] = $this->tenantTransformer->toApi($tenant, $tenant->id === $ctx->tenant->id);
            }
        }

        $data = [
            'user' => $this->userTransformer->toApi($ctx->user),
            'tenant' => $this->tenantTransformer->toApi($ctx->tenant, true),
            'tenants' => $tenants,
            'isPlatformAdmin' => $ctx->isPlatformAdmin(),
            'isMasterAdmin' => $ctx->isMasterAdmin(),
            'permissions' => $ctx->permissions,
            'meta' => $this->meta->build($ctx),
            'serverTime' => Dates::now(),
            'csrfToken' => $this->session->get('csrf_token'),
            'mfaEnrollmentRequired' => $this->auth->mfaEnrollmentRequired(),
            'storage' => ($this->tenantStorage !== null ? $this->tenantStorage->capabilitiesForTenant($ctx->tenant->id) : $this->storage)?->toArray(),
        ];
        if ($this->authorization !== null) {
            $data['access'] = $this->accessCatalog($ctx);
        }
        return $data;
    }

    /** @return array<string, mixed> */
    private function accessCatalog(AuthContextDTO $ctx): array
    {
        return $this->authorization->catalog($ctx);
    }
}
