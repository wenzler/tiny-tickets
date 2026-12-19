<?php
declare(strict_types=1);
namespace TinyTickets\Controllers;

use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AppTokenService;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\PlatformService;
use TinyTickets\Core\HttpException;

final class PlatformController
{
    public function __construct(
        private readonly PlatformService $platform,
        private readonly AuthService $auth,
        private readonly ?AppTokenService $appTokens = null,
    ) {
    }

    public function overview(Request $request): Response
    {
        return Response::json(['data' => $this->platform->overview($this->auth->requireContext())]);
    }

    public function mainApp(Request $request): Response
    {
        return Response::json(['data' => $this->platform->mainApp($this->auth->requireContext())]);
    }

    public function updateMainApp(Request $request): Response
    {
        return Response::json(['data' => $this->platform->setMainApp($this->auth->requireContext(), $request->json())]);
    }

    public function updateAppGrants(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->platform->setAppGrants(
            $this->auth->requireContext(),
            (string) ($params['id'] ?? ''),
            $request->json()
        )]);
    }

    public function exchangeAppToken(Request $request): Response
    {
        if ($this->appTokens === null) {
            throw new HttpException(500, 'server_error', 'App token exchange is not configured.');
        }
        $ctx = $this->auth->requireContext();
        return Response::json(['data' => $this->appTokens->issue($ctx, $request->json())]);
    }
}
