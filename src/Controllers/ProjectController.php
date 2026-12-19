<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\CeremonyService;
use TinyTickets\Services\ProjectAccessService;
use TinyTickets\Services\ProjectInsightsService;
use TinyTickets\Services\ProjectService;
use TinyTickets\Services\SprintService;
use TinyTickets\Services\StandupService;
use TinyTickets\Services\WorkItemService;
use TinyTickets\Services\WorkspacePluginService;

/**
 * Thin HTTP translation for Scope Crepe projects, work items, sprints,
 * standups and the planning/review helpers.
 */
final class ProjectController
{
    public function __construct(
        private readonly ProjectService $projects,
        private readonly WorkItemService $workItems,
        private readonly SprintService $sprints,
        private readonly StandupService $standups,
        private readonly AuthService $auth,
        private readonly ?WorkspacePluginService $plugins = null,
        private readonly ?CeremonyService $ceremonies = null,
        private readonly ?ProjectInsightsService $insights = null,
        private readonly ?ProjectAccessService $projectAccess = null,
    ) {
    }

    // --- Projects -----------------------------------------------------------

    public function index(Request $r): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->projects->overview($ctx, $r->query)]);
    }

    public function show(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->projects->show($ctx, (string) $p['id'])]);
    }

    public function create(Request $r): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $project = $this->projects->create($ctx, $r->json());
        return Response::json(['data' => $this->projects->show($ctx, $project->id)], 201);
    }

    public function update(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $project = $this->projects->update($ctx, (string) $p['id'], $r->json());
        return Response::json(['data' => $this->projects->show($ctx, $project->id)]);
    }

    public function projectAccess(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        if ($this->projectAccess === null) { throw new \TinyTickets\Core\HttpException(500, 'server_error', 'Project access service unavailable.'); }
        return Response::json(['data' => $this->projectAccess->listAccess($ctx, (string) $p['id'])]);
    }

    public function updateProjectAccess(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        if ($this->projectAccess === null) { throw new \TinyTickets\Core\HttpException(500, 'server_error', 'Project access service unavailable.'); }
        return Response::json(['data' => $this->projectAccess->updateAccess($ctx, (string) $p['id'], $r->json())]);
    }

    public function archive(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $project = $this->projects->archive($ctx, (string) $p['id']);
        return Response::json(['data' => $this->projects->show($ctx, $project->id)]);
    }

    public function restore(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $project = $this->projects->restore($ctx, (string) $p['id']);
        return Response::json(['data' => $this->projects->show($ctx, $project->id)]);
    }

    public function forecast(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->projects->forecast($ctx, (string) $p['id'])]);
    }

    public function forecastSeries(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        if ($this->insights === null) { throw new \TinyTickets\Core\HttpException(500, 'server_error', 'Project insights service unavailable.'); }
        return Response::json(['data' => $this->insights->forecastSeries($ctx, (string) $p['id'], $r->query)]);
    }

    public function roadmap(Request $r): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->workItems->roadmap($ctx, $r->query)]);
    }

    public function portfolioReport(Request $r): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->projectService->portfolioReport($ctx, $r->query)]);
    }

    // --- Work items ---------------------------------------------------------

    public function listItems(Request $r): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $result = $this->workItems->list($ctx, $r->query);
        return Response::json(['total' => $result['total'], 'rows' => $result['rows'], 'data' => $result]);
    }

    public function createItem(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $item = $this->workItems->create($ctx, (string) $p['id'], $r->json());
        return Response::json(['data' => $this->workItems->show($ctx, $item->id)], 201);
    }

    public function showItem(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->workItems->show($ctx, (string) $p['id'])]);
    }

    public function updateItem(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $item = $this->workItems->update($ctx, (string) $p['id'], $r->json());
        return Response::json(['data' => $this->workItems->show($ctx, $item->id)]);
    }

    public function moveItem(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $item = $this->workItems->move($ctx, (string) $p['id'], $r->json());
        return Response::json(['data' => $this->workItems->show($ctx, $item->id)]);
    }

    public function addComment(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $item = $this->workItems->addComment($ctx, (string) $p['id'], $r->json());
        return Response::json(['data' => $this->workItems->show($ctx, $item->id)], 201);
    }

    public function deleteItem(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $deleted = $this->workItems->delete($ctx, (string) $p['id']);
        return Response::json(['data' => ['deleted' => $deleted]]);
    }

    public function board(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->workItems->board($ctx, (string) $p['id'])]);
    }

    public function backlog(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->workItems->backlog($ctx, (string) $p['id'])]);
    }

    // --- Sprints and standups ----------------------------------------------

    public function sprints(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->sprints->listForProject($ctx, (string) $p['id'])]);
    }

    public function planning(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->sprints->planning($ctx, (string) $p['id'])]);
    }

    public function createSprint(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $sprint = $this->sprints->create($ctx, (string) $p['id'], $r->json());
        return Response::json(['data' => $this->sprints->review($ctx, $sprint->id)], 201);
    }

    public function updateSprint(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $sprint = $this->sprints->update($ctx, (string) $p['id'], $r->json());
        return Response::json(['data' => $this->sprints->review($ctx, $sprint->id)]);
    }

    public function startSprint(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $sprint = $this->sprints->start($ctx, (string) $p['id']);
        return Response::json(['data' => $this->sprints->review($ctx, $sprint->id)]);
    }

    public function completeSprint(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $sprint = $this->sprints->complete($ctx, (string) $p['id'], $r->json());
        return Response::json(['data' => $this->sprints->review($ctx, $sprint->id)]);
    }

    public function reviewSprint(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->sprints->review($ctx, (string) $p['id'])]);
    }

    public function sprintBurndown(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        if ($this->insights === null) { throw new \TinyTickets\Core\HttpException(500, 'server_error', 'Project insights service unavailable.'); }
        return Response::json(['data' => $this->insights->sprintBurndown($ctx, (string) $p['id'], $r->query)]);
    }

    public function deleteSprint(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $this->sprints->delete($ctx, (string) $p['id']);
        return Response::json(['data' => ['deleted' => true]]);
    }

    public function standup(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->standups->board($ctx, (string) $p['id'], $r->query)]);
    }

    public function saveStandup(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        $standup = $this->standups->save($ctx, (string) $p['id'], $r->json());
        return Response::json(['data' => [
            'id' => $standup->id,
            'date' => $standup->date,
            'userId' => $standup->userId,
            'updatedAt' => $standup->updatedAt,
        ]], 201);
    }

    public function setStandupOrder(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->standups->setOrder($ctx, (string) $p['id'], $r->json())]);
    }

    public function standupSession(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        return Response::json(['data' => $this->standups->sessionAction($ctx, (string) $p['id'], $r->json())]);
    }

    public function ceremonies(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        if ($this->ceremonies === null) { throw new \TinyTickets\Core\HttpException(500, 'server_error', 'Ceremony service unavailable.'); }
        return Response::json(['data' => $this->ceremonies->overview($ctx, (string) $p['id'], $r->query)]);
    }

    public function ceremonyRecords(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        if ($this->ceremonies === null) { throw new \TinyTickets\Core\HttpException(500, 'server_error', 'Ceremony service unavailable.'); }
        return Response::json(['data' => $this->ceremonies->records($ctx, (string) $p['id'], $r->query)]);
    }

    public function ceremonyRecord(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        if ($this->ceremonies === null) { throw new \TinyTickets\Core\HttpException(500, 'server_error', 'Ceremony service unavailable.'); }
        return Response::json(['data' => $this->ceremonies->record($ctx, (string) $p['id'], (string) $p['recordId'])]);
    }

    public function ceremonyAction(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        if ($this->plugins !== null) { $this->plugins->requireEnabled($ctx, WorkspacePluginService::PROJECTS); }
        if ($this->ceremonies === null) { throw new \TinyTickets\Core\HttpException(500, 'server_error', 'Ceremony service unavailable.'); }
        return Response::json(['data' => $this->ceremonies->action($ctx, (string) $p['id'], (string) $p['ceremonyId'], $r->json())]);
    }
}
