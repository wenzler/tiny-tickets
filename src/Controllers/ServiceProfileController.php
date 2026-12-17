<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\ServiceProfileService;

final class ServiceProfileController
{
    public function __construct(
        private readonly ServiceProfileService $profiles,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->profiles->listServices($ctx)]);
    }

    public function show(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->profiles->profile($ctx, (string) $params['id'])]);
    }

    public function operations(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->profiles->operationsDashboard($ctx)]);
    }
}
