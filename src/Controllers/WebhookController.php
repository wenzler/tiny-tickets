<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\WebhookService;

final class WebhookController
{
    public function __construct(
        private readonly WebhookService $webhooks,
        private readonly AuthService $auth,
    ) {
    }

    public function overview(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->webhooks->overview($ctx)]);
    }

    public function subscriptions(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $items = $this->webhooks->listSubscriptions($ctx);
        return Response::json(['data' => ['items' => $items, 'total' => count($items)]]);
    }

    public function showSubscription(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->webhooks->showSubscription($ctx, (string) $params['id'])]);
    }

    public function createSubscription(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->webhooks->createSubscription($ctx, $request->json())], 201);
    }

    public function updateSubscription(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->webhooks->updateSubscription($ctx, (string) $params['id'], $request->json())]);
    }

    public function deleteSubscription(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->webhooks->deleteSubscription($ctx, (string) $params['id'])]);
    }

    public function testSubscription(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->webhooks->testPing($ctx, (string) $params['id'])], 202);
    }

    public function deliveries(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->webhooks->listDeliveries($ctx, $request->query)]);
    }

    public function retryDelivery(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->webhooks->retryDelivery($ctx, (string) $params['id'])], 202);
    }

    public function events(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->webhooks->listEvents($ctx, $request->query)]);
    }

    public function replayEvent(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->webhooks->replayEvent($ctx, (string) $params['eventId'], $request->json())], 202);
    }
}
