<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\SlaAlertService;
use TinyTickets\Services\SlaPolicyService;

final class SlaPolicyController
{
    public function __construct(
        private readonly SlaPolicyService $policies,
        private readonly SlaAlertService $alerts,
        private readonly AuthService $auth,
    ) {
    }

    public function show(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->policies->api($ctx)]);
    }

    public function update(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $this->policies->update($ctx, $request->json());
        return Response::json(['data' => $this->policies->api($ctx)]);
    }

    public function alerts(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->alerts->listApi($ctx, $request->query)]);
    }
}
