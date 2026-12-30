<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Archive\ScopeCrepeArchiveProvider;
use TinyTickets\Contracts\AppMetaContributorInterface;
use TinyTickets\Contracts\CapabilityAssignmentContributorInterface;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Model\EvaluationContext;
use TinyTickets\Model\PolicyDecisionResult;
use TinyTickets\Services\Context\ScopeCrepeContextProvider;
use TinyTickets\Data\Json\JsonCeremonySessionRepository;
use TinyTickets\Data\Json\JsonProjectHistoryRepository;
use TinyTickets\Data\Json\JsonProjectRepository;
use TinyTickets\Data\Json\JsonSprintRepository;
use TinyTickets\Data\Json\JsonStandupRepository;
use TinyTickets\Data\Json\JsonStandupSessionRepository;
use TinyTickets\Data\Json\JsonWorkItemRepository;
use TinyTickets\Privacy\ScopeCrepePrivacyProvider;
use TinyTickets\Services\CeremonyService;
use TinyTickets\Services\Prince2Service;
use TinyTickets\Services\ProjectAccessService;
use TinyTickets\Services\ProjectInsightsService;
use TinyTickets\Services\ProjectService;
use TinyTickets\Services\SprintService;
use TinyTickets\Services\StandupService;
use TinyTickets\Services\WorkItemService;
use TinyTickets\Support\ProjectCatalog;

/** Scope Crepe project delivery app runtime ownership and AppModel bindings. */
final class ScopeCrepeAppProvider extends AbstractAppRuntimeProvider implements \TinyTickets\Contracts\AppModelContributorInterface, AppMetaContributorInterface, CapabilityAssignmentContributorInterface
{
    private ?App $app = null;
    private ?ScopeCrepeContextProvider $contextProvider = null;

    public function appId(): string
    {
        return 'scope_crepe';
    }

    public function documents(): array
    {
        return [
            'projects.json' => $this->doc('projects.json', ['table' => 'projects', 'archiveType' => 'projects', 'columns' => ['key' => 'key', 'name' => 'name', 'type' => 'type']]),
            'work_items.json' => $this->doc('work_items.json', ['table' => 'work_items', 'archiveType' => 'work_items', 'columns' => ['reference' => 'reference', 'project_id' => 'projectId', 'type' => 'type', 'priority' => 'priority', 'assignee_id' => 'assigneeId']]),
            'sprints.json' => $this->doc('sprints.json', ['table' => 'sprints', 'archiveType' => 'sprints', 'columns' => ['project_id' => 'projectId', 'name' => 'name']]),
            'standups.json' => $this->doc('standups.json', ['table' => 'standups', 'archiveType' => 'standups', 'columns' => ['project_id' => 'projectId', 'user_id' => 'userId', 'date' => 'date']]),
            'standup_sessions.json' => $this->doc('standup_sessions.json', ['table' => 'standup_sessions', 'archiveType' => 'standup_sessions', 'columns' => ['project_id' => 'projectId', 'date' => 'date']]),
            'ceremony_sessions.json' => $this->doc('ceremony_sessions.json', ['table' => 'ceremony_sessions', 'archiveType' => 'ceremony_sessions', 'columns' => ['project_id' => 'projectId', 'ceremony_id' => 'ceremonyId']]),
            'project_history.json' => $this->doc('project_history.json'),
            'project_access.json' => $this->doc('project_access.json'),
            'prince2_governance.json' => $this->doc('prince2_governance.json', ['archiveType' => 'prince2_governance']),
        ];
    }
    public function operations(): array
    {
        return [
            new \TinyTickets\Apps\AppProviderOperation(
                provider: 'scope_crepe',
                name: 'projects.show',
                handler: static function (\TinyTickets\App $app, \TinyTickets\Dto\AuthContextDTO $ctx, string $calling, array $params): array {
                    return $app->scopeCrepeProviderApi->projectShow($ctx, $calling, (string) ($params['projectId'] ?? $params['id'] ?? ''));
                },
                scopes: ['projects:read'],
                description: 'Read one Scope Crepe project through the provider boundary.',
                response: ['shape' => 'project'],
            ),
            new \TinyTickets\Apps\AppProviderOperation(
                provider: 'scope_crepe',
                name: 'work_items.list',
                handler: static function (\TinyTickets\App $app, \TinyTickets\Dto\AuthContextDTO $ctx, string $calling, array $params): array {
                    $input = is_array($params['params'] ?? null) ? $params['params'] : $params;
                    unset($input['callingApp'], $input['_correlationId'], $input['_idempotencyKey']);
                    return $app->scopeCrepeProviderApi->workItemList($ctx, $calling, $input);
                },
                scopes: ['work_items:read'],
                description: 'List accessible Scope Crepe work items through the provider boundary.',
                response: ['shape' => 'work_items_page'],
            ),
        ];
    }

    public function modules(): array
    {
        return [];
    }

    public function contextProviders(): array
    {
        return $this->contextProvider !== null ? [$this->contextProvider] : [];
    }

    public function appModel(): array
    {
        return ScopeCrepeAppModel::definition(
            fn (string $objectId, string $operation, string $kind): mixed => $this->methodBinding($objectId, $operation, $kind)
        );
    }

    public function capabilityAssignments(EvaluationContext $context): array
    {
        if ($this->app === null || $context->actorKind() !== 'user') {
            return [];
        }
        $user = $this->app->usersRepo->findById($context->actorId());
        if ($user === null) {
            return [];
        }
        $out = [];
        foreach ($this->app->projectAccess->capabilityAssignmentsForUser($context->tenantId, $user) as $row) {
            $roleId = (string) $row['roleId'];
            $row['rolePackVersion'] = $this->app->rolePackRegistry->versionForRole($roleId);
            $out[] = $row;
        }
        return $out;
    }

    public function registerRepositories(App $app): void
    {
        $this->app = $app;
        $app->projectsRepo = new JsonProjectRepository($app->store);
        $app->workItemsRepo = new JsonWorkItemRepository($app->store);
        $app->sprintsRepo = new JsonSprintRepository($app->store);
        $app->projectHistoryRepo = new JsonProjectHistoryRepository($app->store);
        $app->standupsRepo = new JsonStandupRepository($app->store);
        $app->standupSessionsRepo = new JsonStandupSessionRepository($app->store);
        $app->ceremonySessionsRepo = new JsonCeremonySessionRepository($app->store);
        $app->appContracts->register('scope_crepe.references', new \TinyTickets\Services\ProjectReferenceAdapter($app->projectsRepo, $app->workItemsRepo));
    }

    public function registerSupportServices(App $app): void
    {
        $this->app = $app;
        $app->projectAccess = new ProjectAccessService($app->projectsRepo, $app->store, $app->usersRepo, $app->groupsRepo, $app->authorization, $app->readOnly);
    }

    public function registerServices(App $app): void
    {
        $this->app = $app;
        $projectCatalog = new ProjectCatalog($app->itsm);
        $app->projectInsights = new ProjectInsightsService($app->projectsRepo, $app->sprintsRepo, $app->workItemsRepo, $app->projectHistoryRepo, $projectCatalog, $app->projectAccess);
        $app->prince2Service = new Prince2Service($app->store, $app->projectsRepo, $app->workItemsRepo, $app->sprintsRepo, $app->appContracts->require('tiny_tickets.references', \TinyTickets\Contracts\TinyTicketsContractInterface::class), $app->usersRepo, $app->projectInsights, $app->projectAccess, $projectCatalog);
        $app->projectService = new ProjectService($app->projectsRepo, $app->workItemsRepo, $app->sprintsRepo, $app->usersRepo, $projectCatalog, $app->projectAccess, $app->appContracts->require('tiny_tickets.references', \TinyTickets\Contracts\TinyTicketsContractInterface::class), $app->ceremonySessionsRepo, $app->prince2Service, $app->appEvents);
        $app->workItemService = new WorkItemService($app->workItemsRepo, $app->projectsRepo, $app->sprintsRepo, $app->usersRepo, $projectCatalog, $app->itsm, $app->projectAccess, $app->projectInsights, $app->appEvents);
        $app->sprintService = new SprintService($app->sprintsRepo, $app->projectsRepo, $app->workItemsRepo, $app->workItemService, $projectCatalog, $app->projectAccess, $app->ceremonySessionsRepo, $app->projectInsights);
        $app->standupService = new StandupService($app->standupsRepo, $app->standupSessionsRepo, $app->projectsRepo, $app->usersRepo, $projectCatalog, $app->projectAccess);
        $app->ceremonyService = new CeremonyService($app->ceremonySessionsRepo, $app->projectsRepo, $app->sprintsRepo, $app->usersRepo, $app->workItemService, $projectCatalog, $app->projectAccess);
        $app->scopeCrepeProviderApi = new \TinyTickets\Services\ScopeCrepeProviderApi($app->projectService, $app->workItemService, $app->appGrants, $app->authorization);
        $this->contextProvider = new ScopeCrepeContextProvider($app->projectAccess, $app->projectsRepo, $app->workItemsRepo, $app->sprintsRepo, $app->ceremonySessionsRepo, $app->prince2Service, $app->teamHierarchy);
    }

    private function methodBinding(string $objectId, string $operation, string $kind): mixed
    {
        if ($this->app === null) {
            return 'scope_crepe.method.' . $kind;
        }
        return function (array $params, Request $request, EvaluationContext $context, PolicyDecisionResult $decision) use ($objectId, $operation, $kind): Response {
            $model = $this->app->appModels->get('scope_crepe');
            $object = $model?->objects[$objectId] ?? null;
            $method = $object?->methods[$operation] ?? null;
            if ($object !== null && $method !== null && $method->query !== null) {
                $this->app->appModelQueryCompiler->compileQuery($object, $method, $context, $request->query);
            }
            $ctx = $this->app->auth->requireContext();
            return $this->dispatchMethodKind($kind, $ctx, $request, $params);
        };
    }

    private function dispatchMethodKind(string $kind, AuthContextDTO $ctx, Request $request, array $params): Response
    {
        $app = $this->app;
        $id = (string) ($params['id'] ?? '');
        $input = $request->json();
        $query = $request->query;
        $data = static fn (mixed $value, int $status = 200): Response => Response::json(['data' => $value], $status);
        return match ($kind) {
            'project.overview' => $data($app->projectService->overview($ctx, $query)),
            'project.create' => $data($app->projectService->show($ctx, $app->projectService->create($ctx, $input)->id), 201),
            'project.show' => $data($app->projectService->show($ctx, $id)),
            'project.update' => $data($app->projectService->show($ctx, $app->projectService->update($ctx, $id, $input)->id)),
            'project.access' => $data($app->projectAccess->listAccess($ctx, $id)),
            'project.update_access' => $data($app->projectAccess->updateAccess($ctx, $id, $input)),
            'project.archive' => $data($app->projectService->show($ctx, $app->projectService->archive($ctx, $id)->id)),
            'project.restore' => $data($app->projectService->show($ctx, $app->projectService->restore($ctx, $id)->id)),
            'project.forecast' => $data($app->projectService->forecast($ctx, $id)),
            'project.forecast_series' => $data($app->projectInsights->forecastSeries($ctx, $id, $query)),
            'project.board' => $data($app->workItemService->board($ctx, $id)),
            'project.backlog' => $data($app->workItemService->backlog($ctx, $id)),
            'roadmap.list' => $data($app->workItemService->roadmap($ctx, $query)),
            'report.list' => $data($app->projectService->portfolioReport($ctx, $query)),
            'work_item.list' => $data($app->workItemService->list($ctx, $query)),
            'work_item.create' => $data($app->workItemService->show($ctx, $app->workItemService->create($ctx, $id, $input)->id), 201),
            'work_item.show' => $data($app->workItemService->show($ctx, $id)),
            'work_item.update' => $data($app->workItemService->show($ctx, $app->workItemService->update($ctx, $id, $input)->id)),
            'work_item.move' => $data($app->workItemService->show($ctx, $app->workItemService->move($ctx, $id, $input)->id)),
            'work_item.comment' => $data($app->workItemService->show($ctx, $app->workItemService->addComment($ctx, $id, $input)->id), 201),
            'work_item.delete' => $data(['deleted' => $app->workItemService->delete($ctx, $id)]),
            'sprint.list' => $data($app->sprintService->listForProject($ctx, $id)),
            'sprint.planning' => $data($app->sprintService->planning($ctx, $id)),
            'sprint.create' => $data($app->sprintService->review($ctx, $app->sprintService->create($ctx, $id, $input)->id), 201),
            'sprint.review' => $data($app->sprintService->review($ctx, $id)),
            'sprint.update' => $data($app->sprintService->review($ctx, $app->sprintService->update($ctx, $id, $input)->id)),
            'sprint.start' => $data($app->sprintService->review($ctx, $app->sprintService->start($ctx, $id)->id)),
            'sprint.complete' => $data($app->sprintService->review($ctx, $app->sprintService->complete($ctx, $id, $input)->id)),
            'sprint.burndown' => $data($app->projectInsights->sprintBurndown($ctx, $id, $query)),
            'sprint.delete' => (static function () use ($app, $ctx, $id, $data): Response { $app->sprintService->delete($ctx, $id); return $data(['deleted' => true]); })(),
            'standup.read' => $data($app->standupService->board($ctx, $id, $query)),
            'standup.save' => (static function () use ($app, $ctx, $id, $input, $data): Response {
                $row = $app->standupService->save($ctx, $id, $input);
                return $data(['id' => $row->id, 'date' => $row->date, 'userId' => $row->userId, 'updatedAt' => $row->updatedAt], 201);
            })(),
            'standup.set_order' => $data($app->standupService->setOrder($ctx, $id, $input)),
            'standup.session' => $data($app->standupService->sessionAction($ctx, $id, $input)),
            'ceremony.read' => $data($app->ceremonyService->overview($ctx, $id, $query)),
            'ceremony.action' => $data($app->ceremonyService->action($ctx, $id, (string) ($params['ceremonyId'] ?? ''), $input)),
            'ceremony_record.list' => $data($app->ceremonyService->records($ctx, $id, $query)),
            'ceremony_record.read' => $data($app->ceremonyService->record($ctx, $id, (string) ($params['recordId'] ?? ''))),
            'prince2.read' => $data($app->prince2Service->workspace($ctx, $id)),
            'prince2.update' => $data($app->prince2Service->updateSettings($ctx, $id, $input)),
            'prince2_product.create' => $data($app->prince2Service->createProduct($ctx, $id, $input), 201),
            'prince2_product.update' => $data($app->prince2Service->updateProduct($ctx, $id, (string) ($params['productId'] ?? ''), $input)),
            'prince2_product.delete' => $data($app->prince2Service->deleteProduct($ctx, $id, (string) ($params['productId'] ?? ''))),
            'prince2_register.create' => $data($app->prince2Service->createRegisterEntry($ctx, $id, $input), 201),
            'prince2_register.update' => $data($app->prince2Service->updateRegisterEntry($ctx, $id, (string) ($params['registerId'] ?? ''), $input)),
            'prince2_register.delete' => $data($app->prince2Service->deleteRegisterEntry($ctx, $id, (string) ($params['registerId'] ?? ''))),
            'prince2_decision.create' => $data($app->prince2Service->createDecision($ctx, $id, $input), 201),
            'prince2_decision.decide' => $data($app->prince2Service->decideDecision($ctx, $id, (string) ($params['decisionId'] ?? ''), $input)),
            default => throw new \RuntimeException('Unknown Scope Crepe AppModel handler: ' . $kind),
        };
    }

    public function archiveProviders(App $app): array
    {
        return [
            new ScopeCrepeArchiveProvider(
                $app->projectsRepo,
                $app->workItemsRepo,
                $app->sprintsRepo,
                $app->standupsRepo,
                $app->standupSessionsRepo,
                $app->ceremonySessionsRepo,
                $app->projectHistoryRepo,
                $app->store
            ),
        ];
    }

    public function privacyProviders(App $app): array
    {
        return [
            new ScopeCrepePrivacyProvider(
                $app->projectsRepo,
                $app->workItemsRepo,
                $app->sprintsRepo,
                $app->standupsRepo,
                $app->ceremonySessionsRepo,
                $app->projectHistoryRepo
            ),
        ];
    }

    public function exportTransferBlueprint(App $app, string $tenantId): \TinyTickets\Services\AppTransferExport
    {
        return new \TinyTickets\Services\AppTransferExport([
            'projects' => array_map(static fn ($p): array => $p->toArray(), $app->projectsRepo->forTenant($tenantId)),
            'sprints' => array_map(static fn ($s): array => $s->toArray(), $app->sprintsRepo->forTenant($tenantId)),
            'workItems' => array_map(static fn ($w): array => $w->toArray(), $app->workItemsRepo->forTenant($tenantId)),
            'projectHistory' => [
                'events' => array_map(static fn (\TinyTickets\Dto\DeliveryHistoryEventDTO $e): array => $e->toArray(), $app->projectHistoryRepo->eventsForTenant($tenantId)),
                'snapshots' => array_map(static fn (\TinyTickets\Dto\DeliverySnapshotDTO $s): array => $s->toArray(), $app->projectHistoryRepo->snapshotsForTenant($tenantId)),
            ],
            'projectAccess' => $app->projectAccess->exportAccessForTenant($tenantId),
            'prince2Governance' => $app->prince2Service->exportForTenant($tenantId),
        ], []);
    }

    public function exportTransferFull(App $app, string $tenantId, bool $includeAttachments): \TinyTickets\Services\AppTransferExport
    {
        return new \TinyTickets\Services\AppTransferExport([
            'standups' => array_map(static fn (\TinyTickets\Dto\StandupDTO $s): array => $s->toArray(), $app->standupsRepo->forTenant($tenantId)),
            'standupSessions' => array_map(static fn (\TinyTickets\Dto\StandupSessionDTO $s): array => $s->toArray(), $app->standupSessionsRepo->forTenant($tenantId)),
            'ceremonySessions' => array_map(static fn (\TinyTickets\Dto\CeremonySessionDTO $s): array => $s->toArray(), $app->ceremonySessionsRepo->forTenant($tenantId)),
        ], []);
    }


    public function planTransferImport(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        $maps = &$ctx->maps;
        $rows = &$ctx->rows;
        $realTarget = $ctx->realTenant();
        $isDryPlaceholder = $ctx->isDryPlaceholder();
        $existingProjectsByKey = [];
        if (!$isDryPlaceholder) {
            foreach ($app->projectsRepo->forTenant($realTarget) as $p) {
                $existingProjectsByKey[strtoupper($p->key)] = $p;
            }
        }
        $projectMap = [];
        $projectRows = [];
        foreach (($sections['projects'] ?? []) as $raw) {
            if (!is_array($raw) || !is_string($raw['id'] ?? null)) {
                continue;
            }
            $oldId = (string) $raw['id'];
            $key = strtoupper(trim((string) ($raw['key'] ?? '')));
            $existing = $key !== '' ? ($existingProjectsByKey[$key] ?? null) : null;
            $newId = $existing?->id ?? \TinyTickets\Support\Ids::new('prj');
            $projectMap[$oldId] = $newId;
            $projectRows[] = ['oldId' => $oldId, 'newId' => $newId, 'existing' => $existing, 'raw' => $raw];
        }
        $maps['project'] = $projectMap;
        $rows['project'] = $projectRows;
    }

    public function importTransferBlueprint(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        $maps = &$ctx->maps;
        $counts = &$ctx->counts;
        $realTarget = $ctx->realTenant();
        $dry = $ctx->dryRun;
        $ctxAuth = $ctx->auth;
        $userMap = &$maps['user'];
        $groupMap = &$maps['group'];
        $projectMap = &$maps['project'];

        $counts['projects'] = 0;
        foreach ($ctx->rows['project'] as $entry) {
            $raw = $entry['raw'];
            $existing = $entry['existing'];
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['leadId'] = $this->mapId($raw['leadId'] ?? null, $userMap);
            $raw['memberIds'] = $this->mapList($raw['memberIds'] ?? [], $userMap);
            if ($existing !== null) {
                $raw['key'] = $existing->key;
                $raw['createdAt'] = $existing->createdAt;
            }
            $raw['updatedAt'] = \TinyTickets\Support\Dates::now();
            $counts['projects']++;
            if (!$dry) {
                $app->projectsRepo->save(\TinyTickets\Dto\ProjectDTO::fromArray($raw));
            }
        }
        $sprintMap = [];
        $counts['sprints'] = 0;
        foreach (($sections['sprints'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $oldId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
            $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
            if ($mappedProject === null) {
                continue;
            }
            $newId = \TinyTickets\Support\Ids::new('spr');
            if ($oldId !== null) {
                $sprintMap[$oldId] = $newId;
            }
            $raw['id'] = $newId;
            $raw['tenantId'] = $realTarget;
            $raw['projectId'] = $mappedProject;
            $raw['archived'] = false;
            $counts['sprints']++;
            if (!$dry) {
                $app->sprintsRepo->save(\TinyTickets\Dto\SprintDTO::fromArray($raw));
            }
        }
        $maps['sprint'] = $sprintMap;
        $workItemMap = [];
        $counts['workItems'] = 0;
        $preparedWorkItems = [];
        foreach (($sections['workItems'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
            if ($mappedProject === null) {
                continue;
            }
            $oldId = is_string($raw['id'] ?? null) ? $raw['id'] : null;
            $newId = \TinyTickets\Support\Ids::new('wi');
            if ($oldId !== null) {
                $workItemMap[$oldId] = $newId;
            }
            $preparedWorkItems[] = ['raw' => $raw, 'newId' => $newId, 'projectId' => $mappedProject];
        }
        foreach ($preparedWorkItems as $entry) {
            $raw = $entry['raw'];
            $raw['id'] = $entry['newId'];
            $raw['tenantId'] = $realTarget;
            $raw['projectId'] = $entry['projectId'];
            $raw['reporterId'] = $this->mapId($raw['reporterId'] ?? null, $userMap) ?? $ctxAuth->user->id;
            $raw['assigneeId'] = $this->mapId($raw['assigneeId'] ?? null, $userMap);
            $raw['epicId'] = $this->mapId($raw['epicId'] ?? null, $workItemMap);
            $raw['parentId'] = $this->mapId($raw['parentId'] ?? null, $workItemMap);
            $raw['sprintId'] = $this->mapId($raw['sprintId'] ?? null, $sprintMap);
            $remappedDependencies = [];
            $rawDeps = $raw['dependsOnIds'] ?? [];
            if (is_array($rawDeps)) {
                foreach ($rawDeps as $oldDependencyId) {
                    if (!is_string($oldDependencyId)) {
                        continue;
                    }
                    $mappedDependency = $workItemMap[$oldDependencyId] ?? null;
                    if ($mappedDependency !== null && !in_array($mappedDependency, $remappedDependencies, true)) {
                        $remappedDependencies[] = $mappedDependency;
                    }
                }
            }
            $raw['dependsOnIds'] = $remappedDependencies;
            $comments = [];
            foreach (($raw['comments'] ?? []) as $comment) {
                if (!is_array($comment)) {
                    continue;
                }
                $comment['id'] = \TinyTickets\Support\Ids::new('cmt');
                $comment['authorId'] = $this->mapId($comment['authorId'] ?? null, $userMap) ?? $ctxAuth->user->id;
                $comments[] = $comment;
            }
            $raw['comments'] = $comments;
            $raw['events'] = $this->mapEvents($raw['events'] ?? [], $userMap);
            $raw['archived'] = false;
            $counts['workItems']++;
            if (!$dry) {
                $app->workItemsRepo->save(\TinyTickets\Dto\WorkItemDTO::fromArray($raw));
            }
        }
        $maps['workItem'] = $workItemMap;
        $counts['projectHistoryEvents'] = 0;
        $counts['projectHistorySnapshots'] = 0;
        if (is_array($sections['projectHistory'] ?? null)) {
            foreach (($sections['projectHistory']['events'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
                if ($mappedProject === null) {
                    continue;
                }
                $raw['id'] = \TinyTickets\Support\Ids::new('phe');
                $raw['tenantId'] = $realTarget;
                $raw['projectId'] = $mappedProject;
                $raw['sprintId'] = $this->mapId($raw['sprintId'] ?? null, $sprintMap);
                $raw['fromSprintId'] = $this->mapId($raw['fromSprintId'] ?? null, $sprintMap);
                $raw['toSprintId'] = $this->mapId($raw['toSprintId'] ?? null, $sprintMap);
                $raw['workItemId'] = $this->mapId($raw['workItemId'] ?? null, $workItemMap);
                $raw['actorId'] = $this->mapId($raw['actorId'] ?? null, $userMap);
                $counts['projectHistoryEvents']++;
                if (!$dry) {
                    $app->projectHistoryRepo->saveEvent(\TinyTickets\Dto\DeliveryHistoryEventDTO::fromArray($raw));
                }
            }
            foreach (($sections['projectHistory']['snapshots'] ?? []) as $raw) {
                if (!is_array($raw)) {
                    continue;
                }
                $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
                if ($mappedProject === null) {
                    continue;
                }
                $raw['id'] = \TinyTickets\Support\Ids::new('phs');
                $raw['tenantId'] = $realTarget;
                $raw['projectId'] = $mappedProject;
                $raw['sprintId'] = $this->mapId($raw['sprintId'] ?? null, $sprintMap);
                if (!isset($raw['scope']) || $raw['scope'] === '') {
                    $raw['scope'] = $raw['sprintId'] !== null ? 'sprint' : 'project';
                }
                $counts['projectHistorySnapshots']++;
                if (!$dry) {
                    $app->projectHistoryRepo->saveSnapshot(\TinyTickets\Dto\DeliverySnapshotDTO::fromArray($raw));
                }
            }
        }
        $counts['projectAccess'] = 0;
        if (is_array($sections['projectAccess'] ?? null) && $sections['projectAccess'] !== []) {
            $counts['projectAccess'] = $app->projectAccess->importAccessForTenant(
                array_values(array_filter($sections['projectAccess'], 'is_array')),
                $realTarget,
                $projectMap,
                $userMap,
                $groupMap,
                $dry
            );
        }
    }

    public function importTransferTransactions(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        if (!($ctx->full && $ctx->includeTransactions)) {
            return;
        }
        $maps = &$ctx->maps;
        $counts = &$ctx->counts;
        $realTarget = $ctx->realTenant();
        $dry = $ctx->dryRun;
        $userMap = &$maps['user'];
        $projectMap = &$maps['project'];
        $sprintMap = &$maps['sprint'];
        $workItemMap = &$maps['workItem'];

        $counts['standups'] = 0;
        foreach (($sections['standups'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
            $mappedUser = $this->mapId($raw['userId'] ?? null, $userMap);
            if ($mappedProject === null || $mappedUser === null) {
                continue;
            }
            $raw['id'] = \TinyTickets\Support\Ids::new('std');
            $raw['tenantId'] = $realTarget;
            $raw['projectId'] = $mappedProject;
            $raw['userId'] = $mappedUser;
            $counts['standups']++;
            if (!$dry) {
                $app->standupsRepo->save(\TinyTickets\Dto\StandupDTO::fromArray($raw));
            }
        }
        $counts['standupSessions'] = 0;
        foreach (($sections['standupSessions'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
            if ($mappedProject === null) {
                continue;
            }
            $raw['id'] = \TinyTickets\Support\Ids::new('stds');
            $raw['tenantId'] = $realTarget;
            $raw['projectId'] = $mappedProject;
            $raw['speakingOrder'] = $this->mapList($raw['speakingOrder'] ?? [], $userMap);
            $raw['spokenUserIds'] = $this->mapList($raw['spokenUserIds'] ?? [], $userMap);
            $raw['currentSpeakerId'] = $this->mapId($raw['currentSpeakerId'] ?? null, $userMap);
            $counts['standupSessions']++;
            if (!$dry) {
                $app->standupSessionsRepo->save(\TinyTickets\Dto\StandupSessionDTO::fromArray($raw));
            }
        }
        $counts['ceremonySessions'] = 0;
        foreach (($sections['ceremonySessions'] ?? []) as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $mappedProject = $this->mapId($raw['projectId'] ?? null, $projectMap);
            if ($mappedProject === null) {
                continue;
            }
            $raw['id'] = \TinyTickets\Support\Ids::new('cer');
            $raw['tenantId'] = $realTarget;
            $raw['projectId'] = $mappedProject;
            $raw['facilitatorId'] = $this->mapId($raw['facilitatorId'] ?? null, $userMap);
            if (isset($raw['contextId']) && isset($sprintMap[(string) $raw['contextId']])) {
                $raw['contextId'] = $sprintMap[(string) $raw['contextId']];
            }
            $raw['sprintId'] = $this->mapId($raw['sprintId'] ?? null, $sprintMap);
            $stepStates = [];
            foreach (($raw['stepStates'] ?? []) as $stepKey => $state) {
                if (!is_string($stepKey) || !is_array($state)) {
                    continue;
                }
                if (is_array($state['estimates'] ?? null)) {
                    $mappedEstimates = [];
                    foreach ($state['estimates'] as $oldItemId => $value) {
                        if (isset($workItemMap[(string) $oldItemId])) {
                            $mappedEstimates[$workItemMap[(string) $oldItemId]] = $value;
                        }
                    }
                    $state['estimates'] = $mappedEstimates;
                }
                $stepStates[$stepKey] = $state;
            }
            $raw['stepStates'] = $stepStates;
            $decisions = [];
            foreach (($raw['decisionLog'] ?? []) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $entry['id'] = \TinyTickets\Support\Ids::new('dec');
                $entry['byId'] = $this->mapId($entry['byId'] ?? null, $userMap);
                if (($entry['type'] ?? '') === 'item_refined') {
                    $entry['itemId'] = $this->mapId($entry['itemId'] ?? null, $workItemMap);
                    $entry['sprintId'] = $this->mapId($entry['sprintId'] ?? null, $sprintMap);
                }
                $decisions[] = $entry;
            }
            $raw['decisionLog'] = $decisions;
            $actionItems = [];
            foreach (($raw['actionItems'] ?? []) as $action) {
                if (!is_array($action)) {
                    continue;
                }
                $action['id'] = \TinyTickets\Support\Ids::new('act');
                $action['ownerId'] = $this->mapId($action['ownerId'] ?? null, $userMap);
                $action['workItemId'] = $this->mapId($action['workItemId'] ?? null, $workItemMap);
                $action['createdById'] = $this->mapId($action['createdById'] ?? null, $userMap);
                $actionItems[] = $action;
            }
            $raw['actionItems'] = $actionItems;
            $counts['ceremonySessions']++;
            if (!$dry) {
                $app->ceremonySessionsRepo->save(\TinyTickets\Dto\CeremonySessionDTO::fromArray($raw));
            }
        }
    }

    public function importTransferDeferred(App $app, \TinyTickets\Services\AppTransferContext $ctx, array $sections): void
    {
        $maps = &$ctx->maps;
        $counts = &$ctx->counts;
        $realTarget = $ctx->realTenant();
        $dry = $ctx->dryRun;
        $counts['prince2Governance'] = 0;
        if (is_array($sections['prince2Governance'] ?? null) && $sections['prince2Governance'] !== []) {
            $counts['prince2Governance'] = $app->prince2Service->importForTenant(
                array_values(array_filter($sections['prince2Governance'], 'is_array')),
                $realTarget,
                $maps['project'],
                $maps['user'],
                $maps['workItem'],
                $maps['sprint'],
                $maps['ticket'],
                $maps['change'],
                $maps['release']
            );
        }
    }

    public function transferObjectMaps(\TinyTickets\Services\AppTransferContext $ctx): array
    {
        $maps = $ctx->maps;
        return [
            'scope_crepe:project' => $maps['project'] ?? [],
            'projects:project' => $maps['project'] ?? [],
            'project' => $maps['project'] ?? [],
            'scope_crepe:work_item' => $maps['workItem'] ?? [],
            'work_item' => $maps['workItem'] ?? [],
            'scope_crepe:sprint' => $maps['sprint'] ?? [],
            'sprint' => $maps['sprint'] ?? [],
        ];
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

}
