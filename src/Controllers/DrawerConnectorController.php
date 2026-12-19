<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\DrawerConnectorService;
use TinyTickets\Services\WorkspacePluginService;

/** Doc Drawer external connector administration, proxy testing and live embed API. */
final class DrawerConnectorController
{
    public function __construct(
        private readonly DrawerConnectorService $connectors,
        private readonly AuthService $auth,
        private readonly WorkspacePluginService $plugins,
    ) {
    }

    private function ctx(): AuthContextDTO
    {
        $ctx = $this->auth->requireContext();
        $this->plugins->requireEnabled($ctx, WorkspacePluginService::DOC_DRAWER);
        return $ctx;
    }

    public function list(Request $r): Response
    {
        return Response::json(['data' => $this->connectors->listConnectors($this->ctx(), ($r->queryString('includeInactive', '1') ?? '1') !== '0')]);
    }

    public function options(Request $r): Response
    {
        return Response::json(['data' => $this->connectors->connectorOptions($this->ctx())]);
    }

    public function show(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->connectors->showConnector($this->ctx(), (string) $p['id'])]);
    }

    public function create(Request $r): Response
    {
        return Response::json(['data' => $this->connectors->createConnector($this->ctx(), $r->json())], 201);
    }

    public function update(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->connectors->updateConnector($this->ctx(), (string) $p['id'], $r->json())]);
    }

    public function delete(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->connectors->deleteConnector($this->ctx(), (string) $p['id'])]);
    }

    public function test(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->connectors->testConnector($this->ctx(), (string) $p['id'], $r->json())]);
    }

    public function audit(Request $r): Response
    {
        return Response::json(['data' => $this->connectors->listAudit($this->ctx(), $r->query)]);
    }

    public function invokeForNode(Request $r, array $p): Response
    {
        return Response::json(['data' => $this->connectors->invokeForNode($this->ctx(), (string) $p['id'], (string) $p['connectorId'], $r->json())]);
    }
}
