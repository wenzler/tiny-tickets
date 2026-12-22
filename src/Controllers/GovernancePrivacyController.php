<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\PrivacyRequestService;

/** Governance privacy request queue endpoints (staff handlers). */
final class GovernancePrivacyController
{
    public function __construct(
        private readonly PrivacyRequestService $privacyRequests,
        private readonly AuthService $auth,
    ) {
    }

    public function listRequests(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->listRequests($ctx, $request->query)]);
    }

    public function showRequest(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->showRequest($ctx, (string) $params['id'])]);
    }

    public function updateRequest(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->update($ctx, (string) $params['id'], $request->json())]);
    }

    public function verifyStaff(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->manualVerify($ctx, (string) $params['id'], $request->json())]);
    }

    public function prepareExport(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->prepareExport($ctx, (string) $params['id'], $request->json())]);
    }

    public function downloadStaffExport(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $result = $this->privacyRequests->downloadExportStaff($ctx, (string) $params['id']);
        return new Response(200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $result['filename'] . '"',
        ], $result['content']);
    }

    public function erasurePreview(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->erasurePreview($ctx, (string) $params['id'])]);
    }

    public function erasureExecute(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->executeErasure($ctx, (string) $params['id'], $request->json())]);
    }

    public function linkPreview(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->privacyRequests->linkPreview($ctx, (string) $params['id'])]);
    }
}
