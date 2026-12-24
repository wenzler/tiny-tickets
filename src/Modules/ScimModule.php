<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\ScimController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;

/** SCIM 2.0 user/group provisioning endpoints (bearer token with core:scim.provision). */
final class ScimModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'scim';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new ScimController($app->scimService, $app->auth);
        $router->get('/api/scim/v2/Users', fn (Request $r, array $p = []) => $controller->listUsers($r));
        $router->post('/api/scim/v2/Users', fn (Request $r, array $p = []) => $controller->createUser($r));
        $router->get('/api/scim/v2/Users/{id}', fn (Request $r, array $p) => $controller->getUser($r, $p));
        $router->put('/api/scim/v2/Users/{id}', fn (Request $r, array $p) => $controller->replaceUser($r, $p));
        $router->patch('/api/scim/v2/Users/{id}', fn (Request $r, array $p) => $controller->patchUser($r, $p));
        $router->delete('/api/scim/v2/Users/{id}', fn (Request $r, array $p) => $controller->deleteUser($r, $p));
        $router->get('/api/scim/v2/Groups', fn (Request $r, array $p = []) => $controller->listGroups($r));
        $router->post('/api/scim/v2/Groups', fn (Request $r, array $p = []) => $controller->createGroup($r));
        $router->get('/api/scim/v2/Groups/{id}', fn (Request $r, array $p) => $controller->getGroup($r, $p));
        $router->put('/api/scim/v2/Groups/{id}', fn (Request $r, array $p) => $controller->replaceGroup($r, $p));
        $router->patch('/api/scim/v2/Groups/{id}', fn (Request $r, array $p) => $controller->patchGroup($r, $p));
        $router->delete('/api/scim/v2/Groups/{id}', fn (Request $r, array $p) => $controller->deleteGroup($r, $p));
    }
}
