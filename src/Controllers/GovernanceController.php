<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\DataLifecycleService;

/** Governance app control-plane endpoints (records/data lifecycle, stage-2 archive and legal holds). */
final class GovernanceController
{
    public function __construct(
        private readonly DataLifecycleService $lifecycle,
        private readonly AuthService $auth,
    ) {
    }

    public function lifecycle(Request $request): Response
    {
        return Response::json(['data' => $this->lifecycle->overview($this->auth->requireContext())]);
    }

    public function updatePolicy(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->lifecycle->updatePolicy(
            $this->auth->requireContext(),
            (string) ($params['objectType'] ?? ''),
            $request->json()
        )]);
    }

    public function runLifecycle(Request $request): Response
    {
        return Response::json(['data' => $this->lifecycle->run($this->auth->requireContext(), $request->json())]);
    }

    public function restoreDrawer(Request $request, array $params): Response
    {
        $body = $request->json();
        $dryRun = filter_var($body['dryRun'] ?? false, FILTER_VALIDATE_BOOLEAN);
        return Response::json(['data' => $this->lifecycle->restoreDrawer($this->auth->requireContext(), (string) ($params['id'] ?? ''), $dryRun)]);
    }

    public function restoreStage2(Request $request, array $params): Response
    {
        $body = $request->json();
        $dryRun = filter_var($body['dryRun'] ?? false, FILTER_VALIDATE_BOOLEAN);
        return Response::json(['data' => $this->lifecycle->restoreStage2($this->auth->requireContext(), (string) ($params['id'] ?? ''), $dryRun)]);
    }

    public function createHold(Request $request): Response
    {
        return Response::json(['data' => $this->lifecycle->createHold($this->auth->requireContext(), $request->json())], 201);
    }

    public function releaseHold(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->lifecycle->releaseHold($this->auth->requireContext(), (string) ($params['id'] ?? ''), $request->json())]);
    }
}
