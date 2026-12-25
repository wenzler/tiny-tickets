<?php

declare(strict_types=1);

namespace TinyTickets\Controllers;

use TinyTickets\App;
use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;
use TinyTickets\Core\Response;
use TinyTickets\Services\AuthService;
use TinyTickets\Services\PluginCatalog;
use TinyTickets\Services\ProviderOperationDispatcher;
use TinyTickets\Services\WorkspacePluginService;

/**
 * Generic authenticated provider HTTP dispatcher. Handles delegated app-token
 * boundaries, operation metadata, correlation/idempotency propagation and the
 * standard {data}/{error} envelope for /api/apps/{provider}/{operation} and
 * declared provider aliases.
 */
final class ProviderOperationController
{
    public function __construct(
        private readonly App $app,
        private readonly ProviderOperationDispatcher $dispatcher,
        private readonly AuthService $auth,
        private readonly WorkspacePluginService $plugins,
        private readonly PluginCatalog $catalog,
    ) {
    }

    /** @param array<string,string> $pathParams */
    public function dispatch(Request $request, array $pathParams): Response
    {
        return $this->dispatchOperation(
            $request,
            (string) ($pathParams['provider'] ?? ''),
            (string) ($pathParams['operation'] ?? ''),
            []
        );
    }

    /** @param array<string,string> $pathParams */
    public function dispatchAlias(Request $request, string $provider, string $operation, array $pathParams = []): Response
    {
        return $this->dispatchOperation($request, $provider, $operation, $pathParams);
    }

    /** @param array<string,string> $pathParams */
    private function dispatchOperation(Request $request, string $provider, string $operation, array $pathParams): Response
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
        $result = $this->dispatcher->dispatchHttp($this->app, $ctx, $provider, $operation, $params);
        $headers = ['X-Correlation-Id' => (string) ($params['_correlationId'] ?? '')];
        if (isset($params['_idempotencyKey']) && is_string($params['_idempotencyKey']) && $params['_idempotencyKey'] !== '') {
            $headers['X-Idempotency-Key'] = $params['_idempotencyKey'];
        }
        return Response::json(['data' => $result], $descriptor->successStatus, $headers);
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
        return $params;
    }
}
