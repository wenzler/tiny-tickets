<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\GroupController;
use TinyTickets\Controllers\MailAgentController;
use TinyTickets\Controllers\MailQueueController;
use TinyTickets\Controllers\NotificationController;
use TinyTickets\Controllers\RoutingRuleController;
use TinyTickets\Controllers\TenantController;
use TinyTickets\Controllers\TenantTransferController;
use TinyTickets\Controllers\TenantDirectoryController;
use TinyTickets\Controllers\UserController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Transformers\GroupTransformer;
use TinyTickets\Transformers\OutboxTransformer;
use TinyTickets\Transformers\RoutingRuleTransformer;
use TinyTickets\Transformers\TenantTransformer;
use TinyTickets\Transformers\UserTransformer;

/** Administration modules: users, groups, routing, tenants, notifications, mail and directory. */
final class AdminModule implements ModuleInterface
{
    use NullMetaTrait;

    public function id(): string
    {
        return 'admin';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $userTransformer = new UserTransformer($app->itsm);
        $groupTransformer = new GroupTransformer($app->itsm);
        $ruleTransformer = new RoutingRuleTransformer($app->itsm);
        $tenantTransformer = new TenantTransformer();
        $outboxTransformer = new OutboxTransformer();

        $groupController = new GroupController($app->groupService, $app->usersRepo, $groupTransformer, $app->auth);
        $userController = new UserController($app->userService, $app->groupsRepo, $userTransformer, $app->auth);
        $ruleController = new RoutingRuleController($app->routingRuleService, $app->groupsRepo, $ruleTransformer, $app->auth);
        $tenantController = new TenantController($app->tenantService, $tenantTransformer, $app->auth, $app->demoSeeder);
        $transferController = new TenantTransferController($app->tenantTransferService, $app->auth);
        $notificationController = new NotificationController($app->outboxRepo, $app->notifications, $outboxTransformer, $app->auth);
        $mailQueueController = new MailQueueController($app->mailQueueService, $app->auth);
        $mailAgentController = new MailAgentController($app->mailAgentService, $app->auth);
        $tenantDirectoryController = new TenantDirectoryController($app->directoryService, $app->userDirectories, $app->tenantsRepo, $app->auth);

        $router->get('/api/groups', fn (Request $r, array $p = []) => $groupController->index($r));
        $router->post('/api/groups', fn (Request $r, array $p = []) => $groupController->create($r));
        $router->patch('/api/groups/{id}', fn (Request $r, array $p) => $groupController->update($r, $p));
        $router->delete('/api/groups/{id}', fn (Request $r, array $p) => $groupController->deactivate($r, $p));

        $router->get('/api/users', fn (Request $r, array $p = []) => $userController->index($r));
        $router->get('/api/users/lookup', fn (Request $r, array $p = []) => $userController->lookup($r));
        $router->get('/api/users/{id}/contact', fn (Request $r, array $p) => $userController->contact($r, $p));
        $router->post('/api/users', fn (Request $r, array $p = []) => $userController->create($r));
        $router->patch('/api/users/{id}', fn (Request $r, array $p) => $userController->update($r, $p));
        $router->delete('/api/users/{id}', fn (Request $r, array $p) => $userController->deactivate($r, $p));
        $router->get('/api/users/{id}/tokens', fn (Request $r, array $p) => $userController->tokens($r, $p));
        $router->post('/api/users/{id}/tokens', fn (Request $r, array $p) => $userController->createToken($r, $p));
        $router->delete('/api/users/{id}/tokens/{tokenId}', fn (Request $r, array $p) => $userController->revokeToken($r, $p));

        $router->get('/api/routing-rules', fn (Request $r, array $p = []) => $ruleController->index($r));
        $router->post('/api/routing-rules', fn (Request $r, array $p = []) => $ruleController->create($r));
        $router->post('/api/routing-rules/test', fn (Request $r, array $p = []) => $ruleController->test($r));
        $router->patch('/api/routing-rules/{id}', fn (Request $r, array $p) => $ruleController->update($r, $p));
        $router->delete('/api/routing-rules/{id}', fn (Request $r, array $p) => $ruleController->delete($r, $p));

        $router->get('/api/tenants', fn (Request $r, array $p = []) => $tenantController->index($r));
        $router->post('/api/tenants', fn (Request $r, array $p = []) => $tenantController->create($r));
        $router->post('/api/tenants/demo', fn (Request $r, array $p = []) => $tenantController->createDemo($r));
        $router->post('/api/tenants/clone', fn (Request $r, array $p = []) => $transferController->cloneTenant($r));
        $router->get('/api/tenants/{id}/export', fn (Request $r, array $p) => $transferController->export($r, $p));
        $router->post('/api/tenants/{id}/import', fn (Request $r, array $p) => $transferController->import($r, $p));
        $router->post('/api/tenants/{id}/delete', fn (Request $r, array $p) => $tenantController->delete($r, $p));
        $router->patch('/api/tenants/{id}', fn (Request $r, array $p) => $tenantController->update($r, $p));

        $router->get('/api/notifications', fn (Request $r, array $p = []) => $notificationController->index($r));
        $router->post('/api/notifications/{id}/retry', fn (Request $r, array $p) => $notificationController->retry($r, $p));

        $router->get('/api/mail-queues', fn (Request $r, array $p = []) => $mailQueueController->index($r));
        $router->post('/api/mail-queues', fn (Request $r, array $p = []) => $mailQueueController->create($r));
        $router->patch('/api/mail-queues/{id}', fn (Request $r, array $p) => $mailQueueController->update($r, $p));
        $router->get('/api/mail-agents', fn (Request $r, array $p = []) => $mailAgentController->agents($r));

        $router->get('/api/tenants/{id}/directory', fn (Request $r, array $p) => $tenantDirectoryController->show($r, $p));
        $router->put('/api/tenants/{id}/directory', fn (Request $r, array $p) => $tenantDirectoryController->save($r, $p));
        $router->put('/api/tenants/{id}/directory/role-mappings', fn (Request $r, array $p) => $tenantDirectoryController->roleMappings($r, $p));
        $router->post('/api/tenants/{id}/directory/test', fn (Request $r, array $p) => $tenantDirectoryController->test($r, $p));
        $router->get('/api/directory/users', fn (Request $r, array $p = []) => $tenantDirectoryController->lookup($r));

        $router->get('/api/agent/mail/queues', fn (Request $r, array $p = []) => $mailAgentController->queues($r));
        $router->post('/api/agent/mail/lease', fn (Request $r, array $p = []) => $mailAgentController->lease($r));
        $router->post('/api/agent/mail/messages/{id}/ack', fn (Request $r, array $p) => $mailAgentController->ack($r, $p));
        $router->post('/api/agent/mail/messages/{id}/fail', fn (Request $r, array $p) => $mailAgentController->fail($r, $p));
        $router->post('/api/agent/mail/bounce', fn (Request $r, array $p = []) => $mailAgentController->bounce($r));
        $router->post('/api/agent/mail/heartbeat', fn (Request $r, array $p = []) => $mailAgentController->heartbeat($r));
        $router->post('/api/agent/mail/inbound', fn (Request $r, array $p = []) => $mailAgentController->inbound($r));
    }
}
