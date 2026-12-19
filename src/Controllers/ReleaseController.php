<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\ReleaseService;

final class ReleaseController
{
    public function __construct(
        private readonly ReleaseService $releases,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->releases->overview($ctx, $request->query)]);
    }

    public function show(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->releases->show($ctx, (string) $params['id'])]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $release = $this->releases->create($ctx, $request->json());
        return Response::json(['data' => $this->releases->show($ctx, $release->id)], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $release = $this->releases->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->releases->show($ctx, $release->id)]);
    }

    public function ready(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $release = $this->releases->markReady($ctx, (string) $params['id']);
        return Response::json(['data' => $this->releases->show($ctx, $release->id)]);
    }

    public function start(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $release = $this->releases->start($ctx, (string) $params['id']);
        return Response::json(['data' => $this->releases->show($ctx, $release->id)]);
    }

    public function outcome(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $release = $this->releases->recordOutcome($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->releases->show($ctx, $release->id)]);
    }

    public function cancel(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $release = $this->releases->cancel($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->releases->show($ctx, $release->id)]);
    }
}
