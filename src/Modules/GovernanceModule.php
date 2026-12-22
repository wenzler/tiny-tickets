<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\GovernanceController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;

/** Built-in Governance app: cross-app records lifecycle, policies and archive operations. */
final class GovernanceModule implements ModuleInterface
{
    public function id(): string
    {
        return 'governance';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new GovernanceController($app->dataLifecycleService, $app->auth);
        $router->get('/api/governance/lifecycle', fn (Request $r, array $p = []) => $controller->lifecycle($r));
        $router->patch('/api/governance/lifecycle/policies/{objectType}', fn (Request $r, array $p) => $controller->updatePolicy($r, $p));
        $router->post('/api/governance/lifecycle/run', fn (Request $r, array $p = []) => $controller->runLifecycle($r));
        $router->post('/api/governance/lifecycle/drawers/{id}/restore', fn (Request $r, array $p) => $controller->restoreDrawer($r, $p));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $meta['governance'] = [
            'permissions' => [
                'canView' => $app->dataLifecycleService->canView($ctx),
                'canManage' => $app->dataLifecycleService->canManage($ctx),
            ],
        ];
        return $meta;
    }
}
