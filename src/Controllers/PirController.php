<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\PirService;

final class PirController
{
    public function __construct(private readonly PirService $pirs, private readonly AuthService $auth)
    {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->pirs->listApi($ctx)]);
    }

    public function show(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->pirs->showApi($ctx, (string) $params['id'])]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $pir = $this->pirs->create($ctx, $request->json());
        return Response::json(['data' => $this->pirs->showApi($ctx, $pir->id)], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $pir = $this->pirs->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->pirs->showApi($ctx, $pir->id)]);
    }
}
