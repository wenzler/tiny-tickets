<?php
declare(strict_types=1);
namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Controllers\NotificationSettingsController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Tiny Tickets app-level notification bindings (default/per-queue mail account). */
final class NotificationSettingsModule implements ModuleInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    use NullMetaTrait;

    public function id(): string
    {
        return 'notification_settings';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new NotificationSettingsController($app->notificationSettingsService, $app->auth);
        $router->get('/api/notifications/settings', fn (Request $r, array $p = []) => $controller->show($r));
        $router->patch('/api/notifications/settings', fn (Request $r, array $p = []) => $controller->update($r));
    }
}
