<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\ReportSubscriptionService;

final class ReportSubscriptionController
{
    public function __construct(
        private readonly ReportSubscriptionService $subscriptions,
        private readonly AuthService $auth,
    ) {
    }

    public function overview(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->subscriptions->overview($ctx)]);
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $rows = $this->subscriptions->list($ctx);
        return Response::json(['data' => ['items' => $rows, 'total' => count($rows)]]);
    }

    public function show(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->subscriptions->show($ctx, (string) $params['id'])]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->subscriptions->create($ctx, $request->json())], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->subscriptions->update($ctx, (string) $params['id'], $request->json())]);
    }

    public function delete(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->subscriptions->delete($ctx, (string) $params['id'])]);
    }

    public function run(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->subscriptions->enqueueNow($ctx, (string) $params['id'])], 202);
    }

    public function runs(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->subscriptions->listRuns($ctx, $request->query)]);
    }
}
