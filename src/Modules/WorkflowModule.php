<?php
declare(strict_types=1);
namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Controllers\WorkflowController;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;

/** Shared tasks, checklists and approval chains for parent records. */
final class WorkflowModule implements ModuleInterface
{
    public function id(): string
    {
        return 'workflow';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new WorkflowController($app->taskService, $app->approvalService, $app->auth);
        $router->get('/api/tasks', fn (Request $r, array $p = []) => $controller->listTasks($r));
        $router->post('/api/tasks', fn (Request $r, array $p = []) => $controller->createTask($r));
        $router->get('/api/tasks/{id}', fn (Request $r, array $p) => $controller->showTask($r, $p));
        $router->patch('/api/tasks/{id}', fn (Request $r, array $p) => $controller->updateTask($r, $p));
        $router->post('/api/tasks/{id}/complete', fn (Request $r, array $p) => $controller->completeTask($r, $p));
        $router->delete('/api/tasks/{id}', fn (Request $r, array $p) => $controller->deleteTask($r, $p));
        $router->get('/api/approvals', fn (Request $r, array $p = []) => $controller->listApprovals($r));
        $router->post('/api/approvals', fn (Request $r, array $p = []) => $controller->createApproval($r));
        $router->get('/api/approvals/{id}', fn (Request $r, array $p) => $controller->showApproval($r, $p));
        $router->post('/api/approvals/{id}/decide', fn (Request $r, array $p) => $controller->decideApproval($r, $p));
        $router->post('/api/approvals/{id}/cancel', fn (Request $r, array $p) => $controller->cancelApproval($r, $p));
    }

    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        $meta['workflowParentTypes'] = [
            ['id' => 'ticket', 'label' => 'Incident'],
            ['id' => 'change', 'label' => 'Change'],
            ['id' => 'problem', 'label' => 'Problem'],
            ['id' => 'service_request', 'label' => 'Service request'],
            ['id' => 'pir', 'label' => 'Post-incident review'],
            ['id' => 'governance_finding', 'label' => 'Governance finding'],
        ];
        $meta['taskStatuses'] = [
            ['id' => 'todo', 'label' => 'To do'],
            ['id' => 'in_progress', 'label' => 'In progress'],
            ['id' => 'blocked', 'label' => 'Blocked'],
            ['id' => 'done', 'label' => 'Done'],
            ['id' => 'cancelled', 'label' => 'Cancelled'],
        ];
        $meta['approvalModes'] = [
            ['id' => 'single', 'label' => 'Single approver'],
            ['id' => 'all', 'label' => 'All approvers must approve'],
            ['id' => 'any', 'label' => 'Any one approver'],
            ['id' => 'ordered', 'label' => 'Ordered chain'],
        ];
        $meta['taskPermissions'] = [
            'view' => $ctx->canAny(['app:tiny_tickets:tasks.view', 'app:tiny_tickets:tasks.manage']),
            'manage' => $ctx->can('app:tiny_tickets:tasks.manage'),
        ];
        $meta['approvalPermissions'] = [
            'view' => $ctx->canAny(['app:tiny_tickets:approvals.view', 'app:tiny_tickets:approvals.request', 'app:tiny_tickets:approvals.decide', 'app:tiny_tickets:approvals.manage']),
            'request' => $ctx->can('app:tiny_tickets:approvals.request'),
            'decide' => $ctx->can('app:tiny_tickets:approvals.decide'),
            'manage' => $ctx->can('app:tiny_tickets:approvals.manage'),
        ];
        return $meta;
    }
}
