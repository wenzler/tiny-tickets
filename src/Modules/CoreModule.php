<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Controllers\AccessGrantController;
use TinyTickets\Controllers\AuthController;
use TinyTickets\Controllers\MetaController;
use TinyTickets\Controllers\SetupController;
use TinyTickets\Controllers\WorkspacePluginController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Core\Router;
use TinyTickets\Services\CorePolicies;
use TinyTickets\Support\Dates;
use TinyTickets\Transformers\TenantTransformer;
use TinyTickets\Transformers\UserTransformer;

/** Installation, auth session, metadata/forms and public session endpoints. */
final class CoreModule implements ModuleInterface, AuthorizationPolicyContributorInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'core';
    }

    public function authorizationPolicy(): array
    {
        return CorePolicies::policy();
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $userTransformer = new UserTransformer($app->itsm);
        $tenantTransformer = new TenantTransformer();
        $setupController = new SetupController($app->setup, $app->auth, $app->session, $userTransformer, $tenantTransformer, $app->demoSeeder);
        $authController = new AuthController($app->auth, $app->setup, $app->tenantService, $app->metaService, $userTransformer, $tenantTransformer, $app->session, $app->storageCapabilities, $app->workspacePlugins, $app->pluginCatalog, $app->authorization, $app->tenantResolver, $app->store, $app->authSecurity, $app->oidc, $app->standaloneAuth, $app->effectiveAccess);
        $metaController = new MetaController($app->auth, $app->setup, $app->forms);
        $pluginController = new WorkspacePluginController($app->workspacePlugins, $app->auth);
        $providerOperations = $app->providerOperationController;
        $router->get('/api/provider/{version}/{provider}/handshake', fn (Request $r, array $p = []) => $providerOperations->handshake($r, $p));
        $router->get('/api/provider/{version}/{provider}/{operation}', fn (Request $r, array $p = []) => $providerOperations->dispatchVersioned($r, $p));
        $router->post('/api/provider/{version}/{provider}/{operation}', fn (Request $r, array $p = []) => $providerOperations->dispatchVersioned($r, $p));
        $router->put('/api/provider/{version}/{provider}/{operation}', fn (Request $r, array $p = []) => $providerOperations->dispatchVersioned($r, $p));
        $router->patch('/api/provider/{version}/{provider}/{operation}', fn (Request $r, array $p = []) => $providerOperations->dispatchVersioned($r, $p));
        $router->delete('/api/provider/{version}/{provider}/{operation}', fn (Request $r, array $p = []) => $providerOperations->dispatchVersioned($r, $p));
        $router->get('/api/apps/{provider}/{operation}', fn (Request $r, array $p = []) => $providerOperations->dispatch($r, $p));
        $router->post('/api/apps/{provider}/{operation}', fn (Request $r, array $p = []) => $providerOperations->dispatch($r, $p));
        $router->put('/api/apps/{provider}/{operation}', fn (Request $r, array $p = []) => $providerOperations->dispatch($r, $p));
        $router->patch('/api/apps/{provider}/{operation}', fn (Request $r, array $p = []) => $providerOperations->dispatch($r, $p));
        $router->delete('/api/apps/{provider}/{operation}', fn (Request $r, array $p = []) => $providerOperations->dispatch($r, $p));

        $router->get('/api/health', fn (Request $r, array $p = []) => Response::json([
            'data' => [
                'status' => 'ok',
                'app' => $app->itsm->appName(),
                'version' => $app->itsm->appVersion(),
                'time' => Dates::now(),
                'storage' => $app->storageCapabilities->toArray(),
                'ha' => $app->haRuntime->healthSummary(),
            ],
        ]));
        $router->get('/api/health/live', fn (Request $r, array $p = []) => Response::json(['data' => $app->haRuntime->liveness()]));
        $router->get('/api/health/ready', function (Request $r, array $p = []) use ($app): Response {
            $readiness = $app->haRuntime->readiness();
            return Response::json(['data' => $readiness], !empty($readiness['ready']) ? 200 : 503);
        });
        $router->get('/api/setup/status', fn (Request $r, array $p = []) => $setupController->status($r));
        $router->post('/api/setup/complete', fn (Request $r, array $p = []) => $setupController->complete($r));
        $router->get('/api/auth/session', fn (Request $r, array $p = []) => $authController->session($r));
        $router->get('/api/auth/tenants', fn (Request $r, array $p = []) => $authController->publicTenants($r));
        $router->post('/api/auth/login', fn (Request $r, array $p = []) => $authController->login($r));
        $router->post('/api/auth/logout', fn (Request $r, array $p = []) => $authController->logout($r));
        $router->post('/api/auth/password/forgot', fn (Request $r, array $p = []) => $authController->forgotPassword($r));
        $router->post('/api/auth/password/reset', fn (Request $r, array $p = []) => $authController->resetPassword($r));
        $router->post('/api/auth/invite/accept', fn (Request $r, array $p = []) => $authController->resetPassword($r));
        $router->post('/api/auth/mfa/verify', fn (Request $r, array $p = []) => $authController->mfaVerify($r));
        $router->get('/api/auth/mfa/status', fn (Request $r, array $p = []) => $authController->mfaStatus($r));
        $router->post('/api/auth/mfa/begin', fn (Request $r, array $p = []) => $authController->mfaBegin($r));
        $router->post('/api/auth/mfa/confirm', fn (Request $r, array $p = []) => $authController->mfaConfirm($r));
        $router->post('/api/auth/mfa/disable', fn (Request $r, array $p = []) => $authController->mfaDisable($r));
        $router->get('/api/auth/sessions', fn (Request $r, array $p = []) => $authController->sessions($r));
        $router->delete('/api/auth/sessions/{id}', fn (Request $r, array $p) => $authController->revokeSession($r, $p));
        $router->post('/api/auth/sessions/revoke-others', fn (Request $r, array $p = []) => $authController->revokeOtherSessions($r));
        $router->get('/api/auth/events', fn (Request $r, array $p = []) => $authController->events($r));
        $router->get('/api/auth/oidc/start', fn (Request $r, array $p = []) => $authController->oidcStart($r));
        $router->get('/api/auth/oidc/callback', fn (Request $r, array $p = []) => $authController->oidcCallback($r));
        $router->get('/api/auth/context', fn (Request $r, array $p = []) => $authController->context($r));
        $router->get('/api/auth/access', fn (Request $r, array $p = []) => $authController->access($r));
        $router->get('/api/auth/effective-access', fn (Request $r, array $p = []) => $authController->effectiveAccess($r));
        $grantController = new AccessGrantController($app->accessGrants, $app->auth);
        $router->get('/api/access-grants', fn (Request $r, array $p = []) => $grantController->index($r));
        $router->post('/api/access-grants', fn (Request $r, array $p = []) => $grantController->create($r));
        $router->get('/api/access-grants/{id}', fn (Request $r, array $p) => $grantController->show($r, $p));
        $router->patch('/api/access-grants/{id}', fn (Request $r, array $p) => $grantController->update($r, $p));
        $router->delete('/api/access-grants/{id}', fn (Request $r, array $p) => $grantController->delete($r, $p));
        $router->post('/api/auth/switch-tenant', fn (Request $r, array $p = []) => $authController->switchTenant($r));
        $router->get('/api/meta/forms/{name}', fn (Request $r, array $p) => $metaController->form($r, $p));
        $router->get('/api/workspace/plugins', fn (Request $r, array $p = []) => $pluginController->index($r));
        $router->patch('/api/workspace/plugins/{id}', fn (Request $r, array $p) => $pluginController->update($r, $p));
    }
}
