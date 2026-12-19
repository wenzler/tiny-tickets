<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\AuthController;
use TinyTickets\Controllers\MetaController;
use TinyTickets\Controllers\PrivacyController;
use TinyTickets\Controllers\SetupController;
use TinyTickets\Controllers\WorkspacePluginController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Core\Router;
use TinyTickets\Support\Dates;
use TinyTickets\Transformers\TenantTransformer;
use TinyTickets\Transformers\UserTransformer;

/** Installation, auth session, metadata/forms and public privacy endpoints. */
final class CoreModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'core';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $userTransformer = new UserTransformer($app->itsm);
        $tenantTransformer = new TenantTransformer();
        $setupController = new SetupController($app->setup, $app->auth, $app->session, $userTransformer, $tenantTransformer, $app->demoSeeder);
        $authController = new AuthController($app->auth, $app->setup, $app->tenantService, $app->metaService, $userTransformer, $tenantTransformer, $app->session, $app->storageCapabilities, $app->workspacePlugins, $app->pluginCatalog);
        $metaController = new MetaController($app->auth, $app->setup, $app->forms);
        $privacyController = new PrivacyController($app->privacy, $app->privacyRequests, $app->auth);
        $pluginController = new WorkspacePluginController($app->workspacePlugins, $app->auth);

        $router->get('/api/health', fn (Request $r, array $p = []) => Response::json([
            'data' => ['status' => 'ok', 'app' => $app->itsm->appName(), 'version' => $app->itsm->appVersion(), 'time' => Dates::now(), 'storage' => $app->storageCapabilities->toArray()],
        ]));
        $router->get('/api/setup/status', fn (Request $r, array $p = []) => $setupController->status($r));
        $router->post('/api/setup/complete', fn (Request $r, array $p = []) => $setupController->complete($r));
        $router->get('/api/auth/session', fn (Request $r, array $p = []) => $authController->session($r));
        $router->post('/api/auth/login', fn (Request $r, array $p = []) => $authController->login($r));
        $router->post('/api/auth/logout', fn (Request $r, array $p = []) => $authController->logout($r));
        $router->get('/api/auth/context', fn (Request $r, array $p = []) => $authController->context($r));
        $router->post('/api/auth/switch-tenant', fn (Request $r, array $p = []) => $authController->switchTenant($r));
        $router->get('/api/meta/forms/{name}', fn (Request $r, array $p) => $metaController->form($r, $p));
        $router->post('/api/privacy/unsubscribe', fn (Request $r, array $p = []) => $privacyController->unsubscribe($r));
        $router->get('/api/privacy/request-options', fn (Request $r, array $p = []) => $privacyController->requestOptions($r));
        $router->post('/api/privacy/requests', fn (Request $r, array $p = []) => $privacyController->submitRequest($r));
        $router->get('/api/privacy/requests/status', fn (Request $r, array $p = []) => $privacyController->requestStatus($r));
        $router->post('/api/privacy/requests/verify', fn (Request $r, array $p = []) => $privacyController->verifyRequest($r));
        $router->get('/api/privacy/requests/export', fn (Request $r, array $p = []) => $privacyController->downloadRequestExport($r));
        $router->get('/api/privacy/requests', fn (Request $r, array $p = []) => $privacyController->listRequests($r));
        $router->get('/api/privacy/requests/{id}/links', fn (Request $r, array $p) => $privacyController->linkPreview($r, $p));
        $router->post('/api/privacy/requests/{id}/verify', fn (Request $r, array $p) => $privacyController->verifyStaff($r, $p));
        $router->post('/api/privacy/requests/{id}/export', fn (Request $r, array $p) => $privacyController->prepareExport($r, $p));
        $router->get('/api/privacy/requests/{id}/export', fn (Request $r, array $p) => $privacyController->downloadStaffExport($r, $p));
        $router->post('/api/privacy/requests/{id}/erasure/preview', fn (Request $r, array $p) => $privacyController->erasurePreview($r, $p));
        $router->post('/api/privacy/requests/{id}/erasure/execute', fn (Request $r, array $p) => $privacyController->erasureExecute($r, $p));
        $router->patch('/api/privacy/requests/{id}', fn (Request $r, array $p) => $privacyController->updateRequest($r, $p));
        $router->get('/api/privacy/requests/{id}', fn (Request $r, array $p) => $privacyController->showRequest($r, $p));
        $router->get('/api/workspace/plugins', fn (Request $r, array $p = []) => $pluginController->index($r));
        $router->patch('/api/workspace/plugins/{id}', fn (Request $r, array $p) => $pluginController->update($r, $p));
    }
}
