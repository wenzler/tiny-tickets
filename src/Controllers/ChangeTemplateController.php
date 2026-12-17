<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\ChangeTemplateService;

final class ChangeTemplateController
{
    public function __construct(private readonly ChangeTemplateService $templates, private readonly AuthService $auth)
    {
    }

    public function index(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $includeInactive = ($request->queryString('includeInactive', '') ?? '') === '1';
        return Response::json(['data' => $this->templates->listApi($ctx, $includeInactive)]);
    }

    public function create(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $template = $this->templates->create($ctx, $request->json());
        return Response::json(['data' => $this->templates->toApi($template)], 201);
    }

    public function update(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $template = $this->templates->update($ctx, (string) $params['id'], $request->json());
        return Response::json(['data' => $this->templates->toApi($template)]);
    }

    public function deactivate(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        $template = $this->templates->deactivate($ctx, (string) $params['id']);
        return Response::json(['data' => $this->templates->toApi($template)]);
    }
}
