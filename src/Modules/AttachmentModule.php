<?php
declare(strict_types=1);
namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\AttachmentController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** Shared attachments for incidents, changes, problems, requests, knowledge and CIs. */
final class AttachmentModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'attachments';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new AttachmentController($app->attachmentService, $app->auth, $app->attachmentAudit);
        $router->get('/api/attachments', fn (Request $r, array $p = []) => $controller->index($r));
        $router->get('/api/attachments/audit', fn (Request $r, array $p = []) => $controller->audit($r));
        $router->post('/api/attachments', fn (Request $r, array $p = []) => $controller->upload($r));
        $router->get('/api/attachments/{id}/download', fn (Request $r, array $p) => $controller->download($r, $p));
        $router->delete('/api/attachments/{id}', fn (Request $r, array $p) => $controller->delete($r, $p));
    }
}
