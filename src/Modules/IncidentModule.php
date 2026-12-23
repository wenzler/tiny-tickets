<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Controllers\MajorIncidentController;
use TinyTickets\Controllers\TicketController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;

/** Incident management (tickets, comments, dashboard and major-incident command). */
final class IncidentModule implements ModuleInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    public function id(): string
    {
        return 'incidents';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new TicketController($app->ticketService, $app->auth);
        $major = new MajorIncidentController($app->majorIncidentService, $app->auth);
        $router->get('/api/tickets', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/tickets', fn (Request $r, array $p = []) => $controller->create($r));
        $router->get('/api/tickets/dashboard', fn (Request $r, array $p = []) => $controller->dashboard($r));
        $router->get('/api/tickets/{id}', fn (Request $r, array $p) => $controller->show($r, $p));
        $router->patch('/api/tickets/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->post('/api/tickets/{id}/comments', fn (Request $r, array $p) => $controller->addComment($r, $p));
        $router->get('/api/tickets/{id}/major-incident', fn (Request $r, array $p) => $major->panel($r, $p));
        $router->post('/api/tickets/{id}/major-incident/declare', fn (Request $r, array $p) => $major->declare($r, $p));
        $router->post('/api/tickets/{id}/major-incident/undeclare', fn (Request $r, array $p) => $major->undeclare($r, $p));
        $router->patch('/api/tickets/{id}/major-incident', fn (Request $r, array $p) => $major->update($r, $p));
        $router->post('/api/tickets/{id}/major-incident/updates', fn (Request $r, array $p) => $major->addUpdate($r, $p));
        $router->post('/api/tickets/{id}/major-incident/children', fn (Request $r, array $p) => $major->linkChild($r, $p));
        $router->delete('/api/tickets/{id}/major-incident/children/{childId}', fn (Request $r, array $p) => $major->unlinkChild($r, $p));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        if ($ctx->can('app:tiny_tickets:major_incidents.manage')) {
            $users = [];
            foreach ($app->usersRepo->forTenant($ctx->tenant->id) as $user) {
                if (!$user->active) {
                    continue;
                }
                $users[] = ['id' => $user->id, 'label' => $user->name, 'name' => $user->name, 'email' => $user->email, 'active' => true];
            }
            usort($users, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
            $meta['majorIncidentUsers'] = $users;
        }
        return $meta;
    }

    public function authorizationPolicy(): array
    {
        return \TinyTickets\Services\IncidentPolicies::incidentPolicy();
    }

}
