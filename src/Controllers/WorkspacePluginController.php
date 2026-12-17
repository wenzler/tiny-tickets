<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\WorkspacePluginService;
use TinyTickets\Support\Input;

final class WorkspacePluginController
{
    public function __construct(private readonly WorkspacePluginService $plugins, private readonly AuthService $auth) {}
    public function index(Request $r): Response { $ctx = $this->auth->requireContext(); return Response::json(['data' => $this->plugins->listFor($ctx)]); }
    public function update(Request $r, array $p): Response
    {
        $ctx = $this->auth->requireContext();
        $body = $r->json();
        $result = $this->plugins->setEnabled($ctx, (string) $p['id'], Input::bool($body['enabled'] ?? false, false));
        return Response::json(['data' => $result]);
    }
}
