<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\Contracts\AppModuleInterface;
use TinyTickets\App;
use TinyTickets\Controllers\ProjectController;
use TinyTickets\Controllers\Prince2Controller;
use TinyTickets\Contracts\AuthorizationPolicyContributorInterface;
use TinyTickets\Core\Request;
use TinyTickets\Core\Router;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\ProjectPolicies;
use TinyTickets\Support\ProjectCatalog;

/**
 * Scope Crepe product delivery: projects (Scrum, Kanban, Waterfall), work
 * items (epics, stories, tasks, bugs, sub-tasks), sprints, planning, review,
 * standups and roadmap.
 */
final class ProjectModule implements ModuleInterface, AuthorizationPolicyContributorInterface, AppModuleInterface
{
    use AppModuleContractTrait;

    public function id(): string
    {
        return 'projects';
    }

    public function registerRoutes(Router $router, App $app): void
    {
        $controller = new ProjectController(
            $app->projectService,
            $app->workItemService,
            $app->sprintService,
            $app->standupService,
            $app->auth,
            $app->workspacePlugins,
            $app->ceremonyService,
            $app->projectInsights,
            $app->projectAccess
        );

        $prince2 = new Prince2Controller($app->prince2Service, $app->auth, $app->workspacePlugins);

        // Projects
        $router->get('/api/projects', fn (Request $r, array $p = []) => $controller->index($r));
        $router->post('/api/projects', fn (Request $r, array $p = []) => $controller->create($r));
        $router->get('/api/projects/roadmap', fn (Request $r, array $p = []) => $controller->roadmap($r));
        $router->get('/api/projects/report', fn (Request $r, array $p = []) => $controller->portfolioReport($r));
        $router->get('/api/projects/{id}', fn (Request $r, array $p) => $controller->show($r, $p));
        $router->patch('/api/projects/{id}', fn (Request $r, array $p) => $controller->update($r, $p));
        $router->get('/api/projects/{id}/access', fn (Request $r, array $p) => $controller->projectAccess($r, $p));
        $router->patch('/api/projects/{id}/access', fn (Request $r, array $p) => $controller->updateProjectAccess($r, $p));
        $router->post('/api/projects/{id}/archive', fn (Request $r, array $p) => $controller->archive($r, $p));
        $router->post('/api/projects/{id}/restore', fn (Request $r, array $p) => $controller->restore($r, $p));
        $router->get('/api/projects/{id}/forecast', fn (Request $r, array $p) => $controller->forecast($r, $p));
        $router->get('/api/projects/{id}/forecast-series', fn (Request $r, array $p) => $controller->forecastSeries($r, $p));
        $router->get('/api/projects/{id}/board', fn (Request $r, array $p) => $controller->board($r, $p));
        $router->get('/api/projects/{id}/backlog', fn (Request $r, array $p) => $controller->backlog($r, $p));

        // PRINCE2 v7 governance overlay
        $router->get('/api/projects/{id}/prince2', fn (Request $r, array $p) => $prince2->workspace($r, $p));
        $router->patch('/api/projects/{id}/prince2', fn (Request $r, array $p) => $prince2->updateSettings($r, $p));
        $router->post('/api/projects/{id}/prince2/products', fn (Request $r, array $p) => $prince2->createProduct($r, $p));
        $router->patch('/api/projects/{id}/prince2/products/{productId}', fn (Request $r, array $p) => $prince2->updateProduct($r, $p));
        $router->delete('/api/projects/{id}/prince2/products/{productId}', fn (Request $r, array $p) => $prince2->deleteProduct($r, $p));
        $router->post('/api/projects/{id}/prince2/registers', fn (Request $r, array $p) => $prince2->createRegisterEntry($r, $p));
        $router->patch('/api/projects/{id}/prince2/registers/{registerId}', fn (Request $r, array $p) => $prince2->updateRegisterEntry($r, $p));
        $router->delete('/api/projects/{id}/prince2/registers/{registerId}', fn (Request $r, array $p) => $prince2->deleteRegisterEntry($r, $p));
        $router->post('/api/projects/{id}/prince2/decisions', fn (Request $r, array $p) => $prince2->createDecision($r, $p));
        $router->post('/api/projects/{id}/prince2/decisions/{decisionId}/decide', fn (Request $r, array $p) => $prince2->decideDecision($r, $p));

        // Work items
        $router->get('/api/work-items', fn (Request $r, array $p = []) => $controller->listItems($r));
        $router->post('/api/projects/{id}/work-items', fn (Request $r, array $p) => $controller->createItem($r, $p));
        $router->get('/api/work-items/{id}', fn (Request $r, array $p) => $controller->showItem($r, $p));
        $router->patch('/api/work-items/{id}', fn (Request $r, array $p) => $controller->updateItem($r, $p));
        $router->post('/api/work-items/{id}/move', fn (Request $r, array $p) => $controller->moveItem($r, $p));
        $router->post('/api/work-items/{id}/comments', fn (Request $r, array $p) => $controller->addComment($r, $p));
        $router->delete('/api/work-items/{id}', fn (Request $r, array $p) => $controller->deleteItem($r, $p));

        // Sprints
        $router->get('/api/projects/{id}/sprints', fn (Request $r, array $p) => $controller->sprints($r, $p));
        $router->get('/api/projects/{id}/planning', fn (Request $r, array $p) => $controller->planning($r, $p));
        $router->post('/api/projects/{id}/sprints', fn (Request $r, array $p) => $controller->createSprint($r, $p));
        $router->patch('/api/sprints/{id}', fn (Request $r, array $p) => $controller->updateSprint($r, $p));
        $router->post('/api/sprints/{id}/start', fn (Request $r, array $p) => $controller->startSprint($r, $p));
        $router->post('/api/sprints/{id}/complete', fn (Request $r, array $p) => $controller->completeSprint($r, $p));
        $router->get('/api/sprints/{id}/review', fn (Request $r, array $p) => $controller->reviewSprint($r, $p));
        $router->get('/api/sprints/{id}/burndown', fn (Request $r, array $p) => $controller->sprintBurndown($r, $p));
        $router->delete('/api/sprints/{id}', fn (Request $r, array $p) => $controller->deleteSprint($r, $p));

        // Daily standup: private prep notes plus live session order/turn control
        $router->get('/api/projects/{id}/standup', fn (Request $r, array $p) => $controller->standup($r, $p));
        $router->post('/api/projects/{id}/standup', fn (Request $r, array $p) => $controller->saveStandup($r, $p));
        $router->post('/api/projects/{id}/standup/order', fn (Request $r, array $p) => $controller->setStandupOrder($r, $p));
        $router->post('/api/projects/{id}/standup/session', fn (Request $r, array $p) => $controller->standupSession($r, $p));

        // Methodology-driven ceremony facilitation and immutable records
        $router->get('/api/projects/{id}/ceremonies', fn (Request $r, array $p) => $controller->ceremonies($r, $p));
        $router->get('/api/projects/{id}/ceremonies/records', fn (Request $r, array $p) => $controller->ceremonyRecords($r, $p));
        $router->get('/api/projects/{id}/ceremonies/records/{recordId}', fn (Request $r, array $p) => $controller->ceremonyRecord($r, $p));
        $router->post('/api/projects/{id}/ceremonies/{ceremonyId}', fn (Request $r, array $p) => $controller->ceremonyAction($r, $p));
    }

    /**
     * Expose the project-management catalogs and the option lists used by the
     * project, work-item, sprint and standup forms.
     */
    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        if (!$app->workspacePlugins->isEnabled($ctx->tenant->id, \TinyTickets\Services\WorkspacePluginService::PROJECTS)) {
            return $meta;
        }
        if (!$app->projectAccess->canViewAny($ctx)) {
            return $meta;
        }
        $catalog = new ProjectCatalog($app->itsm);
        $meta['projectTypes'] = $catalog->projectTypes();
        $meta['projectStatuses'] = $catalog->projectStatuses();
        $meta['workItemTypes'] = $catalog->workItemTypes();
        $meta['workItemStatuses'] = $catalog->workItemStatuses();
        $meta['waterfallPhases'] = $catalog->waterfallPhases();
        $meta['sprintStatuses'] = $catalog->sprintStatuses();
        $meta['planningTechniques'] = $catalog->planningTechniques();
        $meta['sprintReviewChecklist'] = $catalog->sprintReviewChecklist();
        $meta['retrospectivePrompts'] = $catalog->retrospectivePrompts();
        $meta['standupChecklist'] = $catalog->standupChecklist();
        $meta['definitionOfDone'] = $catalog->definitionOfDone();
        $meta['costForecast'] = $catalog->costForecast();
        $meta['projectCurrencies'] = $catalog->currencies();
        $meta['projectDefaultCurrency'] = $catalog->costForecast()['currency'];
        $meta['prince2'] = $catalog->prince2Config();

        $tenantId = $ctx->tenant->id;
        $projects = [];
        $canManageAnyProject = false;
        foreach ($app->projectsRepo->forTenant($tenantId) as $project) {
            if (!$project->archived && $app->projectAccess->canView($ctx, $project->id)) {
                $projects[$project->id] = $project;
                if ($app->projectAccess->canManage($ctx, $project->id)) {
                    $canManageAnyProject = true;
                }
            }
        }

        // User picker options are scoped to project work/management. Project
        // creators/managers get all active users for lead/member selection;
        // project members only see users attached to their accessible projects.
        $activeUsers = [];
        foreach ($app->usersRepo->forTenant($tenantId) as $user) {
            if ($user->active) {
                $activeUsers[$user->id] = $user;
            }
        }
        $userIds = [];
        if ($app->projectAccess->canCreate($ctx) || $canManageAnyProject) {
            $userIds = array_keys($activeUsers);
        } else {
            $userIds[$ctx->user->id] = $ctx->user->id;
            foreach ($projects as $project) {
                foreach (array_merge([$project->leadId], $project->memberIds) as $id) {
                    if (is_string($id) && $id !== '') {
                        $userIds[$id] = $id;
                    }
                }
                foreach ($app->projectAccess->aclEntriesForProject($tenantId, $project->id) as $entry) {
                    $type = (string) ($entry['principalType'] ?? '');
                    $principalId = (string) ($entry['principalId'] ?? '');
                    if ($principalId === '') {
                        continue;
                    }
                    if ($type === 'user') {
                        $userIds[$principalId] = $principalId;
                    } elseif ($type === 'group') {
                        foreach ($activeUsers as $userId => $user) {
                            if (in_array($principalId, $user->groupIds, true)) {
                                $userIds[$userId] = $userId;
                            }
                        }
                    } elseif ($type === 'directory_group') {
                        foreach ($activeUsers as $userId => $user) {
                            if ($app->projectAccess->directoryGroupMatches($user->directoryGroups, $principalId)) {
                                $userIds[$userId] = $userId;
                            }
                        }
                    }
                }
            }
        }
        $users = [];
        foreach ($userIds as $id) {
            $user = $activeUsers[$id] ?? null;
            if ($user !== null) {
                $users[] = ['id' => $user->id, 'label' => $user->name, 'name' => $user->name, 'active' => $user->active];
            }
        }
        usort($users, static fn (array $a, array $b): int => strnatcasecmp($a['label'], $b['label']));
        $meta['projectUsers'] = $users;
        $epics = [];
        $parents = [];
        $sprints = [];
        $workItemOptions = [];
        foreach ($app->workItemsRepo->forTenant($tenantId) as $item) {
            if ($item->archived || !isset($projects[$item->projectId])) {
                continue;
            }
            $workItemOptions[] = [
                'id' => $item->id,
                'label' => $item->reference . ' - ' . $item->title,
                'projectId' => $item->projectId,
                'projectName' => $projects[$item->projectId]->name,
                'active' => true,
            ];
            if ($item->type === 'epic') {
                $epics[] = [
                    'id' => $item->id,
                    'label' => $item->reference . ' - ' . $item->title,
                    'projectId' => $item->projectId,
                    'active' => true,
                ];
            } elseif (in_array($item->type, ['story', 'task', 'bug'], true)) {
                $parents[] = [
                    'id' => $item->id,
                    'label' => $item->reference . ' - ' . $item->title,
                    'projectId' => $item->projectId,
                    'active' => true,
                ];
            }
        }
        foreach ($app->sprintsRepo->forTenant($tenantId) as $sprint) {
            if ($sprint->archived || $sprint->status === 'completed' || !isset($projects[$sprint->projectId])) {
                continue;
            }
            $sprints[] = [
                'id' => $sprint->id,
                'label' => sprintf('%s - %s (%s)', $projects[$sprint->projectId]->key, $sprint->name, $sprint->status),
                'projectId' => $sprint->projectId,
                'active' => true,
            ];
        }
        $meta['projectEpics'] = $epics;
        $meta['parentItems'] = $parents;
        $meta['projectSprints'] = $sprints;
        $meta['projects'] = array_values(array_map(static fn ($p): array => [
            'id' => $p->id,
            'label' => $p->key . ' - ' . $p->name,
            'key' => $p->key,
            'name' => $p->name,
            'access' => $app->projectAccess->projectAccessMap($ctx, $p),
        ], $projects));
        $meta['projectWorkItems'] = $workItemOptions;
        $meta['projectCeremonyDefinitions'] = $catalog->ceremonyDefinitions();
        $canCreateProject = $app->projectAccess->canCreate($ctx);
        $meta['projectPermissions'] = [
            'canCreate' => $canCreateProject,
            'accessMap' => ['create' => $canCreateProject],
        ];
        if ($canManageAnyProject || $canCreateProject) {
            $meta['projectRoles'] = array_map(static fn (array $role): array => [
                'id' => $role['value'],
                'value' => $role['value'],
                'label' => $role['label'],
                'operations' => $role['operations'],
            ], $app->projectAccess->roleOptions());
        }

        return $meta;
    }

    public function authorizationPolicy(): array
    {
        return ProjectPolicies::projectPolicy();
    }
}
