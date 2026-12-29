<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Contracts\DataAdminContributorInterface;
use TinyTickets\Controllers\CategoryController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;

/** Tenant category administration and the merged category option metadata. */
final class CategoryModule implements ModuleInterface, DataAdminContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    public function id(): string
    {
        return 'categories';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new CategoryController($app->categoryService, $app->auth);
        $router->get('/api/categories', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/categories', fn (Request $r, array $p = []) => $controller->create($r));
        $router->patch('/api/categories/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->delete('/api/categories/{id}', fn (Request $r, array $p) => $controller->deactivate($r, $p));

    }

    public function contributeDataAdmin(App $app): array
    {
        $optionLists = [];
        $configured = $app->itsm->get('optionLists', []);
        if (is_array($configured)) {
            foreach ($configured as $key => $definition) {
                if (is_array($definition)) {
                    $optionLists[(string) $key] = $definition;
                }
            }
        }
        $optionLists['environments'] = [
            'label' => 'Environments',
            'description' => 'Deployment environments offered for configuration items and the SLA level matrix.',
            'base' => array_map(static fn (array $e): array => [
                'id' => (string) $e['id'],
                'label' => (string) $e['label'],
                'description' => 'Deployment environment',
            ], $app->itsm->environments()),
            'group' => 'Tiny Tickets',
        ];
        $optionLists['service_catalog'] = [
            'label' => 'Service catalogue items',
            'description' => 'Items offered on the service request form and catalogue.',
            'base' => array_map(static fn (array $c): array => [
                'id' => (string) $c['id'],
                'label' => (string) $c['label'],
                'description' => (string) ($c['description'] ?? ''),
            ], $app->itsm->get('serviceCatalog', [])),
            'group' => 'Tiny Tickets',
        ];
        return [
            'optionLists' => $optionLists,
            'resources' => [[
                'id' => 'categories',
                'label' => 'Categories',
                'description' => 'Incident, change, problem, asset, service request and knowledge categories (base catalogue plus tenant entries).',
                'kind' => 'resource',
                'group' => 'Tiny Tickets',
                'area' => 'categories',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/categories'],
                    'create' => ['method' => 'POST', 'path' => '/api/categories'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/categories/{id}'],
                    'deactivate' => ['method' => 'DELETE', 'path' => '/api/categories/{id}'],
                ],
                'route' => '/data?tab=categories',
                'approval' => true,
            ]],
        ];
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $tenantId = $ctx->tenant->id;
        $categories = [];
        foreach (($meta['categories'] ?? []) as $cat) {
            $categories[] = $cat;
        }
        foreach ($app->categoryService->listFor($ctx, 'incident') as $cat) {
            if (!$cat['base']) {
                $categories[] = ['id' => $cat['id'], 'label' => $cat['label'], 'subcategories' => []];
            }
        }
        $meta['categories'] = $categories;
        $meta['changeCategories'] = $app->categoryService->optionsFor($tenantId, 'change');
        $meta['problemCategories'] = $app->categoryService->optionsFor($tenantId, 'problem');
        $meta['serviceRequestCategories'] = $app->categoryService->optionsFor($tenantId, 'service_request');
        $meta['knowledgeCategories'] = $app->categoryService->optionsFor($tenantId, 'knowledge');
        $meta['assetCategories'] = $app->categoryService->optionsFor($tenantId, 'asset');

        $listOptions = $app->dataListService->optionsAll($tenantId);
        $metaKeys = [
            'asset_locations' => 'assetLocations',
            'asset_countries' => 'assetCountries',
            'service_hours' => 'serviceHours',
            'availability_targets' => 'availabilityTargets',
            'asset_vendors' => 'assetVendors',
            'asset_operating_systems' => 'operatingSystems',
            'environments' => 'environments',
            'service_catalog' => 'serviceCatalog',
            'service_catalog_categories' => 'serviceCatalogCategories',
            'team_kinds' => 'teamKinds',
        ];
        foreach ($metaKeys as $listKey => $metaKey) {
            $meta[$metaKey] = $listOptions[$listKey] ?? [];
        }
        $meta['dataListKeys'] = array_map(
            static fn (array $d): array => [
                'id' => $d['key'],
                'key' => $d['key'],
                'label' => $d['label'],
                'actions' => $d['actions'] ?? [],
                'allowedActions' => $d['allowedActions'] ?? [],
            ],
            array_values($app->dataListService->descriptors($ctx))
        );
        return $meta;
    }
}
