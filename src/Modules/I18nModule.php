<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\I18nController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Services\I18nCatalogService;

/** Installation-wide browser translation catalog editor. */
final class I18nModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'i18n';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new I18nController(new I18nCatalogService(null, $app->authorization), $app->auth);
        $router->get('/api/admin/i18n', fn (Request $r, array $p = []) => $controller->index($r));
        $router->patch('/api/admin/i18n/{locale}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->put('/api/admin/i18n/{locale}', fn (Request $r, array $p) => $controller->update($r, $p));
    }
}
