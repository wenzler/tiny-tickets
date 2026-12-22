<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\ViewService;
use TinyTickets\Support\Input;

final class ViewController
{
    public function __construct(private readonly ViewService $views, private readonly AuthService $auth)
    {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->views->overview($ctx)]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $view = $this->views->create($ctx, $request->json());
        return Response::json(['data' => $this->views->viewApi($ctx, $view)], 201);
    }

    public function show(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        foreach ($this->views->accessible($ctx) as $view) {
            if ($view->id === (string) $params['id']) {
                return Response::json(['data' => $this->views->viewApi($ctx, $view)]);
            }
        }
        return Response::json(['data' => null], 404);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $view = $this->views->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->views->viewApi($ctx, $view)]);
    }

    public function delete(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $this->views->delete($ctx, (string) $params['id']);
        return Response::json(['data' => ['deleted' => true]]);
    }

    public function results(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->views->run($ctx, (string) $params['id'])]);
    }

    public function setDefault(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $default = Input::bool($request->json()['default'] ?? true, true);
        $this->views->setDefault($ctx, (string) $params['id'], $default);
        return Response::json(['data' => $this->views->overview($ctx)]);
    }
}
