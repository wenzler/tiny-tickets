<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\CategoryController;
use TinyTickets\Controllers\DataListController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;

/** Tenant category administration and the merged category option metadata. */
final class CategoryModule implements ModuleInterface
{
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

        $lists = new DataListController($app->dataListService, $app->auth);
        $router->get('/api/lists', fn (Request $r, array $p = []) => $lists->index($r));
        $router->post('/api/lists', fn (Request $r, array $p = []) => $lists->create($r));
        $router->patch('/api/lists/{listKey}/{id}', fn (Request $r, array $p) => $lists->update($r, $p));
        $router->delete('/api/lists/{listKey}/{id}', fn (Request $r, array $p) => $lists->deactivate($r, $p));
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
        ];
        foreach ($metaKeys as $listKey => $metaKey) {
            $meta[$metaKey] = $listOptions[$listKey] ?? [];
        }
        $meta['dataListKeys'] = array_map(
            static fn (array $d): array => ['id' => $d['key'], 'label' => $d['label']],
            array_values($app->dataListService->descriptors())
        );
        return $meta;
    }
}
