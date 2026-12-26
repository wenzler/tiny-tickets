<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Controllers\SkywriterController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\SkywriterPolicies;

/** Built-in Skywriter infrastructure control-plane app module. */
final class SkywriterModule implements ModuleInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    public function id(): string
    {
        return 'skywriter';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new SkywriterController($app->skywriterService, $app->auth);
        $router->get('/api/skywriter/overview', fn (Request $r, array $p = []) => $controller->overview($r));
        $router->get('/api/skywriter/sites', fn (Request $r, array $p = []) => $controller->sites($r));
        $router->post('/api/skywriter/sites', fn (Request $r, array $p = []) => $controller->createSite($r));
        $router->get('/api/skywriter/sites/{id}', fn (Request $r, array $p) => $controller->showSite($r, $p));
        $router->patch('/api/skywriter/sites/{id}', fn (Request $r, array $p) => $controller->updateSite($r, $p));
        $router->delete('/api/skywriter/sites/{id}', fn (Request $r, array $p) => $controller->deleteSite($r, $p));
        $router->get('/api/skywriter/operations', fn (Request $r, array $p = []) => $controller->operations($r));
        $router->post('/api/skywriter/operations', fn (Request $r, array $p = []) => $controller->createOperation($r));
        $router->get('/api/skywriter/operations/{id}', fn (Request $r, array $p) => $controller->showOperation($r, $p));
        $router->post('/api/skywriter/operations/{id}/cancel', fn (Request $r, array $p) => $controller->cancelOperation($r, $p));
        $router->post('/api/skywriter/operations/{id}/retry', fn (Request $r, array $p) => $controller->retryOperation($r, $p));
        $router->get('/api/skywriter/observations', fn (Request $r, array $p = []) => $controller->observations($r));
        $router->get('/api/skywriter/observations/{id}', fn (Request $r, array $p) => $controller->showObservation($r, $p));
        $router->get('/api/skywriter/audit-log', fn (Request $r, array $p = []) => $controller->auditLog($r));
        $router->get('/api/skywriter/provider/health', fn (Request $r, array $p = []) => $controller->providerHealth($r));
        $router->get('/api/skywriter/provider/capabilities', fn (Request $r, array $p = []) => $controller->providerCapabilities($r));
        $router->post('/api/skywriter/provider/observed', fn (Request $r, array $p = []) => $app->providerOperationController->dispatchAlias($r, 'skywriter', 'provider.observed'));
        $router->post('/api/skywriter/provider/operations', fn (Request $r, array $p = []) => $app->providerOperationController->dispatchAlias($r, 'skywriter', 'provider.operations'));
        $router->post('/api/skywriter/provider/usage', fn (Request $r, array $p = []) => $app->providerOperationController->dispatchAlias($r, 'skywriter', 'provider.usage'));
        $router->post('/api/skywriter/provider/heartbeat', fn (Request $r, array $p = []) => $app->providerOperationController->dispatchAlias($r, 'skywriter', 'provider.heartbeat'));
        $router->get('/api/skywriter/settings', fn (Request $r, array $p = []) => $controller->settings($r));
        $router->patch('/api/skywriter/settings', fn (Request $r, array $p = []) => $controller->saveSettings($r));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $meta['skywriter'] = $app->skywriterService->metadataOptions($ctx);
        $meta['skywriterProviderModes'] = $meta['skywriter']['providerModes'] ?? [];
        return $meta;
    }

    public function authorizationPolicy(): array
    {
        return SkywriterPolicies::policy();
    }
}
