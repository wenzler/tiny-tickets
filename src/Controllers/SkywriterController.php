<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\SkywriterService;

/** Skywriter app API facade (thin HTTP layer over SkywriterService). */
final class SkywriterController
{
    public function __construct(
        private readonly SkywriterService $skywriter,
        private readonly AuthService $auth,
    ) {
    }

    public function overview(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->overview($ctx)]);
    }

    public function sites(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listSites($ctx, $this->query($request, ['search', 'q', 'status']))]);
    }

    public function createSite(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createSite($ctx, $request->json())], 201);
    }

    public function showSite(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showSite($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateSite(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateSite($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteSite(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteSite($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function operations(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listOperations($ctx, $this->query($request, ['siteId', 'status', 'type']))]);
    }

    public function createOperation(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createOperation($ctx, $request->json())], 201);
    }

    public function showOperation(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showOperation($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function cancelOperation(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->cancelOperation($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function retryOperation(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->retryOperation($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function observations(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listObservations($ctx, $this->query($request, ['siteId', 'resourceType', 'resourceId', 'operationId', 'state']))]);
    }

    public function showObservation(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showObservation($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function auditLog(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->auditLog($ctx, $this->query($request, ['search', 'q', 'action', 'limit']))]);
    }

    public function providerHealth(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->providerHealth($ctx)]);
    }

    public function providerCapabilities(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->providerCapabilities($ctx)]);
    }

    public function settings(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->settings($ctx)]);
    }

    public function saveSettings(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->saveSettings($ctx, $request->json())]);
    }

    /**
     * @param string[] $keys
     * @return array<string, mixed>
     */
    private function query(Request $request, array $keys): array
    {
        $out = [];
        foreach ($keys as $key) {
            $value = $request->query($key, null);
            if ($value !== null && is_scalar($value)) {
                $out[$key] = trim((string) $value);
            }
        }
        return $out;
    }
}
