<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Controllers\AssetController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Transformers\AssetTransformer;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;

/** CMDB and DCIM: configuration items, dependencies, rooms/racks/networks. */
final class AssetModule implements ModuleInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    public function id(): string
    {
        return 'assets';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new AssetController(
            $app->assetService,
            $app->ticketService,
            $app->usersRepo,
            $app->groupsRepo,
            new AssetTransformer($app->itsm, $app->dataListService, $app->authorization),
            $app->auth
        );
        $router->get('/api/assets', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/assets', fn (Request $r, array $p = []) => $controller->create($r));
        $router->get('/api/assets/{id}', fn (Request $r, array $p) => $controller->show($r, $p));
        $router->patch('/api/assets/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->post('/api/assets/{id}/decommission', fn (Request $r, array $p) => $controller->decommission($r, $p));
        $router->post('/api/assets/{id}/reactivate', fn (Request $r, array $p) => $controller->reactivate($r, $p));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $rows = $meta['assets'] ?? [];
        $pick = static function (array $types) use ($rows): array {
            return array_values(array_filter($rows, static fn (array $a): bool => in_array($a['type'] ?? '', $types, true)));
        };
        $meta['assetRooms'] = $pick(['room']);
        $meta['assetRacks'] = $pick(['rack']);
        $meta['assetNetworks'] = $pick(['network']);
        $meta['assetSwitches'] = $pick(['switch']);
        return $meta;
    }

    public function authorizationPolicy(): array
    {
        return \TinyTickets\Services\AssetPolicies::assetPolicy();
    }
}
