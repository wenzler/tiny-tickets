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
        $router->post('/api/governance/lifecycle/stage2/{id}/restore', fn (Request $r, array $p) => $controller->restoreStage2($r, $p));
        $router->post('/api/governance/lifecycle/holds', fn (Request $r, array $p = []) => $controller->createHold($r));
        $router->post('/api/governance/lifecycle/holds/{id}/release', fn (Request $r, array $p) => $controller->releaseHold($r, $p));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $meta['governance'] = [
            'permissions' => [
                'canView' => $app->dataLifecycleService->canView($ctx),
                'canManage' => $app->dataLifecycleService->canManage($ctx),
            ],
        ];
        $meta['governanceStage1NextActions'] = [
            ['id' => 'stage2', 'label' => 'Move to long-term stage 2'],
            ['id' => 'expire', 'label' => 'Expire after stage-1 retention'],
            ['id' => 'retain', 'label' => 'Retain indefinitely in stage 1'],
        ];
        $meta['governanceStage2NextActions'] = [
            ['id' => 'retain', 'label' => 'Retain in long-term storage'],
            ['id' => 'expire', 'label' => 'Expire after stage-2 retention'],
        ];
        $meta['governanceHoldObjectTypes'] = [
            ['id' => 'all', 'label' => 'All record types'],
            ['id' => 'tickets', 'label' => 'Incidents'],
            ['id' => 'changes', 'label' => 'Changes'],
            ['id' => 'problems', 'label' => 'Problems'],
            ['id' => 'service_requests', 'label' => 'Service requests'],
            ['id' => 'drawers', 'label' => 'Doc Drawer spaces'],
        ];
        $meta['governanceExpireModes'] = [
            ['id' => 'purge', 'label' => 'Purge package and leave ledger entry'],
            ['id' => 'tombstone', 'label' => 'Tombstone (purge payload, keep minimal audit record)'],
        ];
        return $meta;
    }
}
