<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Contracts\DataAdminContributorInterface;
use TinyTickets\Controllers\GroupController;
use TinyTickets\Controllers\MailAgentController;
use TinyTickets\Controllers\MailAgentSetupController;
use TinyTickets\Controllers\MailQueueController;
use TinyTickets\Controllers\NotificationController;
use TinyTickets\Controllers\TenantController;
use TinyTickets\Controllers\TenantTransferController;
use TinyTickets\Controllers\TenantDirectoryController;
use TinyTickets\Controllers\TenantQuotaController;
use TinyTickets\Controllers\UserController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Transformers\GroupTransformer;
use TinyTickets\Transformers\OutboxTransformer;
use TinyTickets\Transformers\TenantTransformer;
use TinyTickets\Transformers\UserTransformer;

/** Shared kernel administration: users, groups, tenants, directory, notifications, mail queues/outbox and agents. Routing rules are owned by tiny_tickets (RoutingRuleModule). */
final class AdminModule implements ModuleInterface, DataAdminContributorInterface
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
        $tenantTransformer = new TenantTransformer();
        $outboxTransformer = new OutboxTransformer();

        $groupController = new GroupController($app->groupService, $app->usersRepo, $groupTransformer, $app->auth, $app->groupsRepo);
        $userController = new UserController($app->userService, $app->groupsRepo, $userTransformer, $app->auth, $app->authSecurity, $app->fieldAccess);
        $tenantController = new TenantController($app->tenantService, $tenantTransformer, $app->auth, $app->demoSeeder);
        $transferController = new TenantTransferController($app->tenantTransferService, $app->auth);
        $notificationController = new NotificationController($app->outboxRepo, $app->notifications, $outboxTransformer, $app->auth, $app->authorization);
        $mailQueueController = new MailQueueController($app->mailQueueService, $app->auth);
        $mailAgentController = new MailAgentController($app->mailAgentService, $app->auth);
        $mailAgentSetupController = new MailAgentSetupController($app->mailAgentSetupService, $app->auth);
        $tenantDirectoryController = new TenantDirectoryController($app->directoryService, $app->userDirectories, $app->tenantsRepo, $app->auth, $app->directoryProvisioning, $app->authSecurity);
        $tenantQuotaController = new TenantQuotaController($app->tenantQuotas, $app->tenantsRepo, $app->auth);

        $router->get('/api/groups', fn (Request $r, array $p = []) => $groupController->index($r));
        $router->post('/api/groups', fn (Request $r, array $p = []) => $groupController->create($r));
        $router->patch('/api/groups/{id}', fn (Request $r, array $p) => $groupController->update($r, $p));
        $router->delete('/api/groups/{id}', fn (Request $r, array $p) => $groupController->deactivate($r, $p));

        $router->get('/api/users', fn (Request $r, array $p = []) => $userController->index($r));
        $router->get('/api/users/lookup', fn (Request $r, array $p = []) => $userController->lookup($r));
        $router->get('/api/users/{id}/contact', fn (Request $r, array $p) => $userController->contact($r, $p));
        $router->post('/api/users', fn (Request $r, array $p = []) => $userController->create($r));
        $router->post('/api/users/{id}/invite', fn (Request $r, array $p) => $userController->invite($r, $p));
        $router->patch('/api/users/{id}', fn (Request $r, array $p) => $userController->update($r, $p));
        $router->delete('/api/users/{id}', fn (Request $r, array $p) => $userController->deactivate($r, $p));
        $router->get('/api/users/{id}/tokens', fn (Request $r, array $p) => $userController->tokens($r, $p));
        $router->post('/api/users/{id}/tokens', fn (Request $r, array $p) => $userController->createToken($r, $p));
        $router->delete('/api/users/{id}/tokens/{tokenId}', fn (Request $r, array $p) => $userController->revokeToken($r, $p));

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
        $router->get('/api/mail-queues/export', fn (Request $r, array $p = []) => $mailQueueController->export($r));
        $router->post('/api/mail-queues/import', fn (Request $r, array $p = []) => $mailQueueController->import($r));
        $router->patch('/api/mail-queues/{id}', fn (Request $r, array $p) => $mailQueueController->update($r, $p));
        // Preferred "mail account" aliases; legacy /api/mail-queues paths remain supported.
        $router->get('/api/mail-accounts', fn (Request $r, array $p = []) => $mailQueueController->index($r));
        $router->get('/api/mail-accounts/export', fn (Request $r, array $p = []) => $mailQueueController->export($r));
        $router->post('/api/mail-accounts/import', fn (Request $r, array $p = []) => $mailQueueController->import($r));
        $router->post('/api/mail-accounts', fn (Request $r, array $p = []) => $mailQueueController->create($r));
        $router->patch('/api/mail-accounts/{id}', fn (Request $r, array $p) => $mailQueueController->update($r, $p));
        $router->get('/api/mail-agents', fn (Request $r, array $p = []) => $mailAgentController->agents($r));
        $router->get('/api/mail-agent/setup', fn (Request $r, array $p = []) => $mailAgentSetupController->show($r));

        $router->get('/api/tenants/{id}/quotas', fn (Request $r, array $p) => $tenantQuotaController->show($r, $p));
        $router->put('/api/tenants/{id}/quotas', fn (Request $r, array $p) => $tenantQuotaController->save($r, $p));
        $router->get('/api/tenants/{id}/auth-config', fn (Request $r, array $p) => $tenantDirectoryController->authConfig($r, $p));
        $router->put('/api/tenants/{id}/auth-config', fn (Request $r, array $p) => $tenantDirectoryController->saveAuthConfig($r, $p));
        $router->get('/api/tenants/{id}/directory', fn (Request $r, array $p) => $tenantDirectoryController->show($r, $p));
        $router->put('/api/tenants/{id}/directory', fn (Request $r, array $p) => $tenantDirectoryController->save($r, $p));
        $router->put('/api/tenants/{id}/directory/role-mappings', fn (Request $r, array $p) => $tenantDirectoryController->roleMappings($r, $p));
        $router->post('/api/tenants/{id}/directory/backend', fn (Request $r, array $p) => $tenantDirectoryController->backend($r, $p));
        $router->post('/api/tenants/{id}/directory/test', fn (Request $r, array $p) => $tenantDirectoryController->test($r, $p));
        $router->post('/api/tenants/{id}/directory/sync-groups', fn (Request $r, array $p) => $tenantDirectoryController->syncGroups($r, $p));
        $router->get('/api/directory/users', fn (Request $r, array $p = []) => $tenantDirectoryController->lookup($r));

        $router->get('/api/agent/mail/queues', fn (Request $r, array $p = []) => $mailAgentController->queues($r));
        $router->post('/api/agent/mail/lease', fn (Request $r, array $p = []) => $mailAgentController->lease($r));
        $router->post('/api/agent/mail/messages/{id}/ack', fn (Request $r, array $p) => $mailAgentController->ack($r, $p));
        $router->post('/api/agent/mail/messages/{id}/fail', fn (Request $r, array $p) => $mailAgentController->fail($r, $p));
        $router->post('/api/agent/mail/bounce', fn (Request $r, array $p = []) => $mailAgentController->bounce($r));
        $router->post('/api/agent/mail/heartbeat', fn (Request $r, array $p = []) => $mailAgentController->heartbeat($r));
        $router->post('/api/agent/mail/inbound', fn (Request $r, array $p = []) => $mailAgentController->inbound($r));
    }

    public function contributeDataAdmin(App $app): array
    {
        return [
            'resources' => [[
                'id' => 'groups',
                'label' => 'Teams/groups',
                'description' => 'Support groups and teams used for routing, assignment and notifications.',
                'group' => 'Core',
                'area' => 'groups',
                'actions' => [
                    'list' => ['method' => 'GET', 'path' => '/api/groups'],
                    'create' => ['method' => 'POST', 'path' => '/api/groups'],
                    'update' => ['method' => 'PATCH', 'path' => '/api/groups/{id}'],
                    'deactivate' => ['method' => 'DELETE', 'path' => '/api/groups/{id}'],
                ],
                'route' => '/data/groups',
                'approval' => true,
            ]],
        ];
    }
}
