<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\App;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\PluginCatalog;
use TinyTickets\Services\ProviderIdempotencyService;
use TinyTickets\Services\ProviderOperationDispatcher;
use TinyTickets\Services\WorkspacePluginService;
use TinyTickets\Support\ProviderApiContract;

/**
 * Generic authenticated provider HTTP dispatcher. Handles delegated app-token
 * boundaries, operation metadata, provider API v1 negotiation, correlation /
 * idempotency propagation, versioned /api/provider/v1 dispatch, handshake and
 * the standard {data}/{error} envelope. Legacy /api/apps/{provider}/{operation}
 * and portal aliases delegate to the same dispatcher.
 */
final class ProviderOperationController
{
    public function __construct(
        private readonly App $app,
        private readonly ProviderOperationDispatcher $dispatcher,
        private readonly AuthService $auth,
        private readonly WorkspacePluginService $plugins,
        private readonly PluginCatalog $catalog,
        private readonly ?ProviderIdempotencyService $idempotency = null,
    ) {
    }

    /** @param array<string,string> $pathParams */
    public function dispatch(Request $request, array $pathParams): Response
    {
        return $this->dispatchOperation(
            $request,
            (string) ($pathParams['provider'] ?? ''),
            (string) ($pathParams['operation'] ?? ''),
            [],
            null
        );
    }

    /** @param array<string,string> $pathParams */
    public function dispatchAlias(Request $request, string $provider, string $operation, array $pathParams = []): Response
    {
        return $this->dispatchOperation($request, $provider, $operation, $pathParams, null);
    }

    /** @param array<string,string> $pathParams */
    public function dispatchVersioned(Request $request, array $pathParams): Response
    {
        $version = (string) ($pathParams['version'] ?? '');
        $config = $this->contractConfig();
        ProviderApiContract::assertVersion($version, $config);
        ProviderApiContract::assertRequest($request, $config, $version);
        return $this->dispatchOperation(
            $request,
            (string) ($pathParams['provider'] ?? ''),
            (string) ($pathParams['operation'] ?? ''),
            [],
            $version
        );
    }

    /** @param array<string,string> $pathParams */
    public function handshake(Request $request, array $pathParams): Response
    {
        $config = $this->contractConfig();
        $version = (string) ($pathParams['version'] ?? '');
        ProviderApiContract::assertVersion($version, $config);
        ProviderApiContract::assertRequest($request, $config, $version);
        $provider = (string) ($pathParams['provider'] ?? '');
        $ctx = $this->requireProviderContext($request, $provider);
        $callingApp = (string) $ctx->callingApp;
        if (!$this->plugins->isEnabled($ctx->tenant->id, $callingApp)) {
            $label = $this->catalog->find($callingApp)['label'] ?? $callingApp;
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }
        if (!$this->plugins->isEnabled($ctx->tenant->id, $provider)) {
            $label = $this->catalog->find($provider)['label'] ?? $provider;
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }
        $this->dispatcher->assertPeerContext($ctx, $provider, [], 'handshake');
        $payload = $this->app->federationPeers->handshakePayload($ctx, $provider);
        $correlation = trim((string) ($request->header('x-correlation-id') ?? ''));
        if ($correlation === '') {
            $correlation = 'corr_' . bin2hex(random_bytes(8));
        }
        $headers = ProviderApiContract::responseHeaders($config);
        $headers['Content-Type'] = ProviderApiContract::responseContentType($config);
        $headers['X-Correlation-Id'] = $correlation;
        return new Response(200, $headers, ['data' => $payload]);
    }

    /** @param array<string,string> $pathParams */
    private function dispatchOperation(Request $request, string $provider, string $operation, array $pathParams, ?string $pathVersion): Response
    {
        $config = $this->contractConfig();
        ProviderApiContract::assertRequest($request, $config, $pathVersion);
        $ctx = $this->requireProviderContext($request, $provider);
        $callingApp = (string) $ctx->callingApp;
        $descriptor = $this->dispatcher->descriptor($provider, $operation);
        if (!$this->plugins->isEnabled($ctx->tenant->id, $callingApp)) {
            $label = $this->catalog->find($callingApp)['label'] ?? $callingApp;
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }
        if (!$this->plugins->isEnabled($ctx->tenant->id, $provider)) {
            $label = $this->catalog->find($provider)['label'] ?? $provider;
            throw HttpException::forbidden($label . ' is disabled for this tenant.', 'plugin_disabled');
        }
        if (strtoupper($request->method) !== $descriptor->method()) {
            throw new HttpException(405, 'method_not_allowed', 'This HTTP method is not allowed for this provider operation.', [
                'provider' => $provider,
                'operation' => $operation,
                'method' => $descriptor->method(),
            ]);
        }
        $params = $this->params($request, $pathParams);
        $this->dispatcher->authorizeHttp($this->app, $ctx, $provider, $operation);
        $idempotencyKey = isset($params['_idempotencyKey']) && is_string($params['_idempotencyKey']) && $params['_idempotencyKey'] !== ''
            ? $params['_idempotencyKey']
            : '';
        $replayed = false;
        $receiptResult = null;
        $receiptStatus = $descriptor->successStatus;
        $requestHash = '';
        if ($descriptor->mutating && !$descriptor->providerManagedIdempotency && $idempotencyKey !== '' && $this->idempotency !== null) {
            $requestHash = $this->idempotency->requestHash($descriptor->method(), $provider, $operation, $params);
            $cached = $this->idempotency->lookup($ctx->tenant->id, $callingApp, $provider, $operation, $idempotencyKey, $requestHash);
            if ($cached !== null) {
                $replayed = true;
                $receiptResult = is_array($cached['result'] ?? null) ? $cached['result'] : [];
                $receiptStatus = (int) ($cached['status'] ?? $descriptor->successStatus);
            }
        }
        if (!$replayed) {
            $receiptResult = $this->dispatcher->dispatchHttp($this->app, $ctx, $provider, $operation, $params, true);
            $receiptStatus = $descriptor->successStatus;
            if ($descriptor->mutating && !$descriptor->providerManagedIdempotency && $idempotencyKey !== '' && $this->idempotency !== null) {
                $this->idempotency->store(
                    $ctx->tenant->id,
                    $callingApp,
                    $provider,
                    $operation,
                    $idempotencyKey,
                    $requestHash,
                    $receiptResult,
                    $receiptStatus
                );
            }
        }
        $headers = ProviderApiContract::responseHeaders($config);
        $headers['X-Correlation-Id'] = (string) ($params['_correlationId'] ?? '');
        $headers['X-Provider-Api-Version'] = $descriptor->apiVersion;
        if ($idempotencyKey !== '') {
            $headers['X-Idempotency-Key'] = $idempotencyKey;
        }
        if ($replayed) {
            $headers['Idempotent-Replayed'] = 'true';
        }
        $body = ['data' => $receiptResult];
        if ($pathVersion !== null) {
            return new Response($receiptStatus, ['Content-Type' => ProviderApiContract::responseContentType($config)] + $headers, $body);
        }
        return Response::json($body, $receiptStatus, $headers);
    }

    private function requireProviderContext(Request $request, string $provider): \TinyTickets\Dto\AuthContextDTO
    {
        $ctx = $this->auth->requireContext();
        if (!$ctx->isAppToken()) {
            throw new HttpException(403, 'app_token_required', 'A delegated app token is required for this API.');
        }
        if ($ctx->appProvider !== $provider) {
            throw new HttpException(403, 'app_token_audience', 'This delegated app token is not valid for this provider API.', [
                'app' => $ctx->callingApp,
                'provider' => $ctx->appProvider,
                'requiredProvider' => $provider,
            ]);
        }
        if ($ctx->peerInstallId !== null && $ctx->peerInstallId !== '') {
            $headerInstall = trim((string) ($request->header(strtolower(ProviderApiContract::INSTALL_ID_HEADER)) ?? ''));
            if ($headerInstall !== '' && $headerInstall !== $ctx->peerInstallId) {
                throw HttpException::forbidden('The federation installation header does not match the delegated peer token.', 'peer_identity_mismatch');
            }
        }
        return $ctx;
    }

    /** @return array<string,mixed> */
    private function contractConfig(): array
    {
        return ProviderApiContract::fromConfig($this->app->itsm->get('federation', []) ?? []);
    }

    /**
     * @param array<string,string> $pathParams
     * @return array<string,mixed>
     */
    private function params(Request $request, array $pathParams): array
    {
        $params = [];
        if (strtoupper($request->method) === 'GET' || strtoupper($request->method) === 'DELETE') {
            foreach ($request->query as $key => $value) {
                $params[(string) $key] = $value;
            }
        } else {
            $body = $request->json();
            foreach ($body as $key => $value) {
                $params[(string) $key] = $value;
            }
            foreach ($request->query as $key => $value) {
                if (!array_key_exists((string) $key, $params)) {
                    $params[(string) $key] = $value;
                }
            }
        }
        foreach ($pathParams as $key => $value) {
            $params[(string) $key] = $value;
        }
        $correlation = trim((string) ($request->header('x-correlation-id') ?? ''));
        if ($correlation === '') {
            $correlation = 'corr_' . bin2hex(random_bytes(8));
        }
        $params['_correlationId'] = $correlation;
        $idempotency = trim((string) ($request->header('x-idempotency-key') ?? ''));
        if ($idempotency !== '') {
            $params['_idempotencyKey'] = $idempotency;
        }
        $ifMatch = trim((string) ($request->header('if-match') ?? ''));
        if ($ifMatch !== '') {
            $params['_ifMatch'] = $ifMatch;
        }
        return $params;
    }
}
