<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Services\AppGrantService;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\TinyTicketsPortalApi;
use TinyTickets\Services\WorkspacePluginService;

/**
 * Tiny Tickets HTTP provider API for delegated portal app tokens.
 *
 * These endpoints expose the same portal-safe contract LocalWorkPlazaApiClient
 * calls in-process. Requests must authenticate with a short-lived delegated
 * app token whose audience is tiny_tickets; tenant grants, token scopes and
 * the acting user's permissions are all enforced by the portal provider.
 */
final class TinyTicketsPortalController
{
    public function __construct(
        private readonly TinyTicketsPortalApi $portal,
        private readonly AuthService $auth,
        private readonly WorkspacePluginService $plugins,
    ) {
    }

    public function overview(Request $request): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->overview($ctx, $appId)]);
    }

    public function categories(Request $request): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->categories($ctx, $appId)]);
    }

    public function ciReferences(Request $request): Response
    {
        [$ctx, $appId] = $this->appContext();
        $params = [
            'search' => $request->queryString('search', $request->queryString('q', '') ?? '') ?? '',
            'type' => $request->queryString('type', '') ?? '',
            'limit' => $request->queryString('limit', '') ?? '',
            'offset' => $request->queryString('offset', '') ?? '',
        ];
        return Response::json(['data' => $this->portal->ciReferences($ctx, $appId, $params)]);
    }

    public function catalogue(Request $request): Response
    {
        [$ctx, $appId] = $this->appContext();
        $params = [
            'category' => $request->queryString('category', '') ?? '',
            'search' => $request->queryString('search', $request->queryString('q', '') ?? '') ?? '',
            'limit' => $request->queryString('limit', '') ?? '',
            'offset' => $request->queryString('offset', '') ?? '',
        ];
        return Response::json(['data' => $this->portal->catalogueList($ctx, $appId, $params)]);
    }

    public function catalogueShow(Request $request, array $params): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->catalogueShow($ctx, $appId, (string) ($params['id'] ?? ''))]);
    }

    public function requests(Request $request): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->requestList($ctx, $appId)]);
    }

    public function createRequest(Request $request): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->submitRequest($ctx, $appId, $request->json())], 201);
    }

    public function showRequest(Request $request, array $params): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->requestShow($ctx, $appId, (string) ($params['id'] ?? ''))]);
    }

    public function actionRequest(Request $request, array $params): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->requestAction($ctx, $appId, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function messageRequest(Request $request, array $params): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->requestMessage($ctx, $appId, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function incidents(Request $request): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->incidentList($ctx, $appId)]);
    }

    public function showIncident(Request $request, array $params): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->incidentShow($ctx, $appId, (string) ($params['id'] ?? ''))]);
    }

    public function replyIncident(Request $request, array $params): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->incidentReply($ctx, $appId, (string) ($params['id'] ?? ''), $request->json())], 201);
    }

    public function feedback(Request $request): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->feedbackList($ctx, $appId)]);
    }

    public function approvals(Request $request): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->approvalInbox($ctx, $appId)]);
    }

    public function decideApproval(Request $request, array $params): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->decideApproval($ctx, $appId, (string) ($params['id'] ?? ''), $request->json())]);
    }

    public function help(Request $request): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->helpList($ctx, $appId, ['search' => $request->queryString('search', '') ?? ''])]);
    }

    public function helpShow(Request $request, array $params): Response
    {
        [$ctx, $appId] = $this->appContext();
        return Response::json(['data' => $this->portal->helpShow($ctx, $appId, (string) ($params['id'] ?? ''))]);
    }

    /** @return array{0: AuthContextDTO, 1: string} */
    private function appContext(): array
    {
        $ctx = $this->auth->requireContext();
        if (!$ctx->isAppToken()) {
            throw new HttpException(403, 'app_token_required', 'A delegated app token is required for this API.');
        }
        if ($ctx->appProvider !== AppGrantService::PROVIDER_TINY_TICKETS) {
            throw new HttpException(403, 'app_token_audience', 'This delegated app token is not valid for the Tiny Tickets portal API.', [
                'app' => $ctx->callingApp,
                'provider' => $ctx->appProvider,
                'requiredProvider' => AppGrantService::PROVIDER_TINY_TICKETS,
            ]);
        }
        $appId = (string) $ctx->callingApp;
        if (!$this->plugins->isEnabled($ctx->tenant->id, $appId)) {
            $label = $this->plugins->catalog()[$appId]['label'] ?? $appId;
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }
        return [$ctx, $appId];
    }
}
