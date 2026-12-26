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

    public function clusters(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listClusters($ctx, $this->query($request, ['search', 'q', 'status', 'siteId']))]);
    }

    public function createCluster(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createCluster($ctx, $request->json())], 201);
    }

    public function showCluster(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showCluster($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateCluster(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateCluster($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteCluster(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteCluster($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function hosts(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listHosts($ctx, $this->query($request, ['search', 'q', 'siteId', 'clusterId', 'state', 'observedState', 'ila']))]);
    }

    public function createHost(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createHost($ctx, $request->json())], 201);
    }

    public function showHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showHost($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteHost($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function transitionHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->transitionHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function enrollHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->enrollHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function reimageHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->reimageHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function retireHost(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->retireHost($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function hostImages(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listHostImages($ctx, $this->query($request, ['search', 'q', 'format', 'active']))]);
    }

    public function createHostImage(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createHostImage($ctx, $request->json())], 201);
    }

    public function showHostImage(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showHostImage($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateHostImage(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateHostImage($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteHostImage(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteHostImage($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function hostConfigs(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->listHostConfigs($ctx, $this->query($request, ['search', 'q', 'siteId', 'clusterId', 'hostId']))]);
    }

    public function createHostConfig(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->createHostConfig($ctx, $request->json())], 201);
    }

    public function showHostConfig(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->showHostConfig($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function updateHostConfig(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->updateHostConfig($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function deleteHostConfig(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->skywriter->deleteHostConfig($ctx, (string) ($params['id'] ?? ''))]);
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
