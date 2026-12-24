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

    public function clientCredentialsToken(Request $request): Response
    {
        if ($this->appTokens === null) {
            throw new HttpException(500, 'server_error', 'App token exchange is not configured.');
        }
        $input = $request->json();
        $authorization = (string) ($request->header('authorization') ?? '');
        if (preg_match('/^\s*Basic\s+([A-Za-z0-9+\/=]+)\s*$/i', $authorization, $matches) === 1) {
            $decoded = base64_decode($matches[1], true);
            if (is_string($decoded) && str_contains($decoded, ':')) {
                [$basicId, $basicSecret] = explode(':', $decoded, 2);
                if (!isset($input['clientId']) && !isset($input['client_id'])) {
                    $input['clientId'] = rawurldecode($basicId);
                }
                if (!isset($input['clientSecret']) && !isset($input['client_secret'])) {
                    $input['clientSecret'] = rawurldecode($basicSecret);
                }
            }
        }
        return Response::json(['data' => $this->appTokens->issueClientCredentials($input)]);
    }

    public function createAppCredential(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->platform->createAppCredential(
            $this->auth->requireContext(),
            (string) ($params['id'] ?? ''),
            $request->json()
        )], 201);
    }

    public function rotateAppCredential(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->platform->rotateAppCredential(
            $this->auth->requireContext(),
            (string) ($params['id'] ?? ''),
            (string) ($params['credentialId'] ?? '')
        )]);
    }

    public function revokeAppCredential(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->platform->revokeAppCredential(
            $this->auth->requireContext(),
            (string) ($params['id'] ?? ''),
            (string) ($params['credentialId'] ?? '')
        )]);
    }

    public function createProviderEndpoint(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->platform->createProviderEndpoint(
            $this->auth->requireContext(),
            (string) ($params['id'] ?? ''),
            $request->json()
        )], 201);
    }

    public function updateProviderEndpoint(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->platform->updateProviderEndpoint(
            $this->auth->requireContext(),
            (string) ($params['id'] ?? ''),
            (string) ($params['endpointId'] ?? ''),
            $request->json()
        )]);
    }

    public function deleteProviderEndpoint(Request $request, array $params): Response
    {
        return Response::json(['data' => $this->platform->deleteProviderEndpoint(
            $this->auth->requireContext(),
            (string) ($params['id'] ?? ''),
            (string) ($params['endpointId'] ?? '')
        )]);
    }
}
