<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\ChangeService;

final class ChangeController
{
    public function __construct(
        private readonly ChangeService $changes,
        private readonly AuthService $auth,
    ) {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->changes->overview($ctx, $request->query)]);
    }

    public function calendar(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $from = $request->queryString('from', '') ?? '';
        $to = $request->queryString('to', '') ?? '';
        return Response::json(['data' => $this->changes->calendar($ctx, $from, $to)]);
    }

    public function show(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->changes->show($ctx, (string) $params['id'])]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $change = $this->changes->create($ctx, $request->json());
        return Response::json(['data' => $this->changes->show($ctx, $change->id)], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $change = $this->changes->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->changes->show($ctx, $change->id)]);
    }

    public function submit(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $change = $this->changes->submit($ctx, (string) $params['id']);
        return Response::json(['data' => $this->changes->show($ctx, $change->id)]);
    }

    public function approve(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $change = $this->changes->approve($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->changes->show($ctx, $change->id)]);
    }

    public function reject(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $change = $this->changes->reject($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->changes->show($ctx, $change->id)]);
    }

    public function start(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $change = $this->changes->start($ctx, (string) $params['id']);
        return Response::json(['data' => $this->changes->show($ctx, $change->id)]);
    }

    public function complete(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $change = $this->changes->complete($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->changes->show($ctx, $change->id)]);
    }

    public function cancel(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $change = $this->changes->cancel($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->changes->show($ctx, $change->id)]);
    }
}
