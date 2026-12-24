<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\UserNotificationController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Per-user in-app notification inbox under /api/me/notifications. */
final class UserNotificationModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'user_notifications';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new UserNotificationController($app->userNotificationService, $app->auth);
        $router->get('/api/me/notifications', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/me/notifications/read-all', fn (Request $r, array $p = []) => $controller->markAllRead($r));
        $router->post('/api/me/notifications/{id}/read', fn (Request $r, array $p) => $controller->markRead($r, $p));
    }
}
