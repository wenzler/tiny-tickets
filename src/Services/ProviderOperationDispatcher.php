<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\App;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;

/** Shared local/HTTP provider operation dispatch with grant and boundary checks. */
final class ProviderOperationDispatcher
{
    public function __construct(
        private readonly ProviderOperationRegistry $operations,
        private readonly AppGrantService $grants,
    ) {
    }

    /**
     * Local in-process dispatch for AppApiClientInterface/LocalAppApiClient.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function dispatchLocal(
        App $app,
        AuthContextDTO $ctx,
        string $provider,
        string $operation,
        array $params = [],
        ?string $callingApp = null,
    ): array {
        $descriptor = $this->descriptor($provider, $operation);
        if ($ctx->isAppToken()) {
            if ($ctx->appProvider !== $provider) {
                throw new HttpException(403, 'app_token_audience', 'The delegated app token audience does not match this provider operation.', [
                    'app' => $ctx->callingApp,
                    'provider' => $ctx->appProvider,
                    'requiredProvider' => $provider,
                ]);
            }
            $callingApp = (string) $ctx->callingApp;
        } else {
            $callingApp = $callingApp !== null && trim($callingApp) !== '' ? trim($callingApp) : null;
            if ($callingApp === null) {
                throw new HttpException(403, 'app_token_required', 'A calling app context is required for provider operations.');
            }
        }
        $this->grants->authorize($ctx, $callingApp, $provider, $descriptor->scopes, $descriptor->name);
        $result = ($descriptor->handler)($app, $ctx, $callingApp, $params);
        return is_array($result) ? $result : [];
    }

    /**
     * HTTP dispatch after the controller has verified the delegated token.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function dispatchHttp(App $app, AuthContextDTO $ctx, string $provider, string $operation, array $params = []): array
    {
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
        return $this->dispatchLocal($app, $ctx, $provider, $operation, $params, (string) $ctx->callingApp);
    }

    public function descriptor(string $provider, string $operation): \TinyTickets\Apps\AppProviderOperation
    {
        $descriptor = $this->operations->get($provider, $operation);
        if ($descriptor === null) {
            throw new HttpException(404, 'provider_operation_not_found', 'Unknown provider operation: ' . $provider . '/' . $operation, [
                'provider' => $provider,
                'operation' => $operation,
            ]);
        }
        return $descriptor;
    }

    public function registry(): ProviderOperationRegistry
    {
        return $this->operations;
    }
}
