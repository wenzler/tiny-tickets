<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\WorkPlazaService;

/** Work Plaza self-service portal and manager-approval API facade. */
final class WorkPlazaController
{
    public function __construct(
        private readonly WorkPlazaService $plaza,
        private readonly AuthService $auth,
    ) {
    }

    public function overview(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->overview($ctx)]);
    }

    public function catalogue(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $search = mb_strtolower(trim($request->queryString('search', '') ?? ''));
        $category = strtolower(trim($request->queryString('category', '') ?? ''));
        $items = array_values(array_filter($this->plaza->catalogueList($ctx), static function (array $item) use ($search, $category): bool {
            if ($category !== '' && strtolower((string) ($item['category'] ?? '')) !== $category) {
                return false;
            }
            if ($search !== '' && !str_contains(mb_strtolower(($item['name'] ?? '') . ' ' . ($item['description'] ?? '') . ' ' . ($item['category'] ?? '')), $search)) {
                return false;
            }
            return true;
        }));
        return Response::json(['data' => ['items' => $items, 'total' => count($items)]]);
    }

    public function catalogueShow(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->catalogueShow($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function requests(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->requestList($ctx)]);
    }

    public function createRequest(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->submitRequest($ctx, $request->json())], 201);
    }

    public function showRequest(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->requestShow($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function actionRequest(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->requestAction($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function messageRequest(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->requestMessage($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function incidents(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->incidentList($ctx)]);
    }

    public function showIncident(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->incidentShow($ctx, (string) ($params['id'] ?? ''))]);
    }

    public function replyIncident(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->incidentReply($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function approvals(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->approvalInbox($ctx)]);
    }

    public function decideApproval(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->decideApproval($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function feedback(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->feedbackList($ctx)]);
    }

    public function help(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->helpList($ctx, ['search' => $request->queryString('search', '') ?? ''])]);
    }

    public function helpShow(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->helpShow($ctx, (string) ($params['id'] ?? ''))]);
    }
}
