<?php

declare(strict_types=1);

namespace TinyTickets\Apps;

use TinyTickets\App;
use TinyTickets\Archive\ScopeCrepeArchiveProvider;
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

/** Scope Crepe project delivery app runtime ownership. */
final class ScopeCrepeAppProvider extends AbstractAppRuntimeProvider
{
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
        return [new \TinyTickets\Modules\ProjectModule()];
    }

    public function registerRepositories(App $app): void
    {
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
        $app->projectAccess = new ProjectAccessService($app->projectsRepo, $app->store, $app->usersRepo, $app->groupsRepo, $app->authorization, $app->readOnly);
    }

    public function registerServices(App $app): void
    {
        $projectCatalog = new ProjectCatalog($app->itsm);
        $app->projectInsights = new ProjectInsightsService($app->projectsRepo, $app->sprintsRepo, $app->workItemsRepo, $app->projectHistoryRepo, $projectCatalog, $app->projectAccess);
        $app->prince2Service = new Prince2Service($app->store, $app->projectsRepo, $app->workItemsRepo, $app->sprintsRepo, $app->appContracts->require('tiny_tickets.references', \TinyTickets\Contracts\TinyTicketsContractInterface::class), $app->usersRepo, $app->projectInsights, $app->projectAccess, $projectCatalog);
        $app->projectService = new ProjectService($app->projectsRepo, $app->workItemsRepo, $app->sprintsRepo, $app->usersRepo, $projectCatalog, $app->projectAccess, $app->appContracts->require('tiny_tickets.references', \TinyTickets\Contracts\TinyTicketsContractInterface::class), $app->ceremonySessionsRepo, $app->prince2Service, $app->appEvents);
        $app->workItemService = new WorkItemService($app->workItemsRepo, $app->projectsRepo, $app->sprintsRepo, $app->usersRepo, $projectCatalog, $app->itsm, $app->projectAccess, $app->projectInsights, $app->appEvents);
        $app->sprintService = new SprintService($app->sprintsRepo, $app->projectsRepo, $app->workItemsRepo, $app->workItemService, $projectCatalog, $app->projectAccess, $app->ceremonySessionsRepo, $app->projectInsights);
        $app->standupService = new StandupService($app->standupsRepo, $app->standupSessionsRepo, $app->projectsRepo, $app->usersRepo, $projectCatalog, $app->projectAccess);
        $app->ceremonyService = new CeremonyService($app->ceremonySessionsRepo, $app->projectsRepo, $app->sprintsRepo, $app->usersRepo, $app->workItemService, $projectCatalog, $app->projectAccess);
        $app->scopeCrepeProviderApi = new \TinyTickets\Services\ScopeCrepeProviderApi($app->projectService, $app->workItemService, $app->appGrants, $app->authorization);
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

}
