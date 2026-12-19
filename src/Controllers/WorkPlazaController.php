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
        $params = [
            'category' => $request->queryString('category', '') ?? '',
            'search' => $request->queryString('search', $request->queryString('q', '') ?? '') ?? '',
            'limit' => $request->queryString('limit', '') ?? '',
            'offset' => $request->queryString('offset', '') ?? '',
        ];
        return Response::json(['data' => $this->plaza->catalogueList($ctx, $params)]);
    }

    public function categories(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->categories($ctx)]);
    }

    public function ciReferences(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        $params = [
            'search' => $request->queryString('search', $request->queryString('q', '') ?? '') ?? '',
            'type' => $request->queryString('type', '') ?? '',
            'limit' => $request->queryString('limit', '') ?? '',
            'offset' => $request->queryString('offset', '') ?? '',
        ];
        return Response::json(['data' => $this->plaza->ciReferences($ctx, $params)]);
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

    public function products(Request $request): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->productList($ctx, ['scope' => $request->queryString('scope', '') ?? ''])]);
    }

    public function removeProduct(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->removeProduct($ctx, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function updateProduct(Request $request, array $params): Response
    {
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->plaza->managerUpdateProduct($ctx, (string) ($params['id'] ?? ''), $request->json())]);
    }
}
