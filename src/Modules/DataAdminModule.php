<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Contracts\DataAdminContributorInterface;
use TinyTickets\Controllers\DataAdminController;
use TinyTickets\Controllers\DataChangeController;
use TinyTickets\Controllers\DataListController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;

/**
 * Shared core data-administration module: option lists, maker-checker changes,
 * change log and the contributed resource catalogue. Not owned by Tiny Tickets
 * so built-in apps/plugins can contribute editable lists/resources even when
 * Tiny Tickets is disabled.
 */
final class DataAdminModule implements ModuleInterface, DataAdminContributorInterface
{
    public function id(): string
    {
        return 'data_admin';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $catalog = new DataAdminController($app->dataAdminRegistry, $app->auth, $app->pluginCatalog);
        $router->get('/api/data-admin/catalog', fn (Request $r, array $p = []) => $catalog->catalog($r));

        $lists = new DataListController($app->dataListService, $app->auth);
        $router->get('/api/lists', fn (Request $r, array $p = []) => $lists->index($r));
        $router->post('/api/lists', fn (Request $r, array $p = []) => $lists->create($r));
        $router->patch('/api/lists/{listKey}/{id}', fn (Request $r, array $p) => $lists->update($r, $p));
        $router->delete('/api/lists/{listKey}/{id}', fn (Request $r, array $p) => $lists->deactivate($r, $p));

        $changes = new DataChangeController($app->dataChangeService, $app->auth, $app);
        $router->get('/api/data-changes', fn (Request $r, array $p = []) => $changes->index($r));
        $router->get('/api/data-management-log', fn (Request $r, array $p = []) => $changes->log($r));
        $router->post('/api/data-changes/{id}/approve', fn (Request $r, array $p) => $changes->approve($r, $p));
        $router->post('/api/data-changes/{id}/reject', fn (Request $r, array $p) => $changes->reject($r, $p));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $catalog = $app->dataAdminRegistry->catalogForContext($ctx);
        $meta['dataAdmin'] = $catalog;
        $meta['dataAdminResources'] = $catalog['resources'];
        $appDataAdmin = [];
        foreach ($app->dataAdminRegistry->appIdsWithContributions($ctx->tenant->id) as $appId) {
            $appCatalog = $app->dataAdminRegistry->catalogForContext($ctx, $appId, false);
            if ($appCatalog['resources'] === [] && $appCatalog['optionLists'] === []) {
                continue;
            }
            $manifest = $app->pluginCatalog->find($appId);
            $appDataAdmin[$appId] = [
                'app' => $appId,
                'label' => (string) ($manifest['label'] ?? ucfirst(str_replace('_', ' ', $appId))),
                'brand' => (string) ($manifest['brand'] ?? $manifest['label'] ?? ucfirst(str_replace('_', ' ', $appId))),
                'catalog' => $appCatalog,
            ];
        }
        $meta['appDataAdmin'] = $appDataAdmin;
        return $meta;
    }

    public function contributeDataAdmin(App $app): array
    {
        return [
            'resources' => [[
                'id' => 'lists',
                'label' => 'Option lists',
                'description' => 'Shared tenant option lists and controlled vocabularies used by forms across built-in apps and plugins.',
                'kind' => 'option_lists',
                'group' => 'Core',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/lists'],
                    'create' => ['method' => 'POST', 'path' => '/api/lists'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/lists/{listKey}/{id}'],
                    'deactivate' => ['method' => 'DELETE', 'path' => '/api/lists/{listKey}/{id}'],
                ],
                'route' => '/data?tab=lists',
                'approval' => true,
            ]],
        ];
    }
}
