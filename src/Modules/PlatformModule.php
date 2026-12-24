<?php
declare(strict_types=1);
namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\PlatformController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\CorePolicies;

/** Shared shell/platform endpoints: manifests, auth handler summary and main-app preference. */
final class PlatformModule implements ModuleInterface
{
    public function id(): string
    {
        return 'platform';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new PlatformController($app->platformService, $app->auth, $app->appTokens);
        $router->get('/api/platform/overview', fn (Request $r, array $p = []) => $controller->overview($r));
        $router->get('/api/platform/main-app', fn (Request $r, array $p = []) => $controller->mainApp($r));
        $router->patch('/api/platform/main-app', fn (Request $r, array $p = []) => $controller->updateMainApp($r));
        $router->patch('/api/platform/apps/{id}/grants', fn (Request $r, array $p) => $controller->updateAppGrants($r, $p));
        $router->post('/api/platform/app-tokens/exchange', fn (Request $r, array $p = []) => $controller->exchangeAppToken($r));
        $router->post('/api/platform/app-tokens/client-credentials', fn (Request $r, array $p = []) => $controller->clientCredentialsToken($r));
        $router->post('/api/platform/apps/{id}/credentials', fn (Request $r, array $p) => $controller->createAppCredential($r, $p));
        $router->post('/api/platform/apps/{id}/credentials/{credentialId}/rotate', fn (Request $r, array $p) => $controller->rotateAppCredential($r, $p));
        $router->post('/api/platform/apps/{id}/credentials/{credentialId}/revoke', fn (Request $r, array $p) => $controller->revokeAppCredential($r, $p));
        $router->post('/api/platform/apps/{id}/provider-endpoints', fn (Request $r, array $p) => $controller->createProviderEndpoint($r, $p));
        $router->patch('/api/platform/apps/{id}/provider-endpoints/{endpointId}', fn (Request $r, array $p) => $controller->updateProviderEndpoint($r, $p));
        $router->delete('/api/platform/apps/{id}/provider-endpoints/{endpointId}', fn (Request $r, array $p) => $controller->deleteProviderEndpoint($r, $p));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $meta['platform'] = [
            'mainApp' => $app->platformService->mainApp($ctx),
            'canAccessSetup' => $app->platformService->canAccessSetup($ctx),
            'setupRoute' => '/admin/overview',
            'adminSections' => $app->platformService->adminSectionsFor($ctx),
            'manifestCatalog' => 'config/plugins.json',
            'access' => $app->authorization->accessMap($ctx, 'core_platform', CorePolicies::tenantObject($ctx->tenant->id)),
        ];
        return $meta;
    }
}
