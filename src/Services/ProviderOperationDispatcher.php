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
        private readonly ?FederationPeerService $peers = null,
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
        $this->assertPeerContext($ctx, $provider, $descriptor->scopes, $descriptor->name);
        $this->grants->authorize($ctx, $callingApp, $provider, $descriptor->scopes, $descriptor->name);
        $result = ($descriptor->handler)($app, $ctx, $callingApp, $params);
        return is_array($result) ? $result : [];
    }

    /**
     * Enforce inbound connected-installation trust for peer-bound app tokens:
     * the peer must still be active and bound to the same apps, and the
     * operation's scopes must stay inside the peer's allowed-scope ceiling.
     *
     * @param string[] $requiredScopes
     */
    public function assertPeerContext(AuthContextDTO $ctx, string $provider, array $requiredScopes, string $operation): void
    {
        if ($ctx->peerId === null || $ctx->peerId === '') {
            return;
        }
        if ($this->peers === null) {
            throw HttpException::forbidden('Connected-installation peer trust is not configured.', 'peer_trust_revoked');
        }
        $peer = $this->peers->inboundPeerById($ctx->tenant->id, $ctx->peerId);
        if ($peer === null) {
            throw HttpException::forbidden('This connected installation peer trust has been revoked.', 'peer_trust_revoked');
        }
        if (!$peer->active) {
            throw HttpException::forbidden('This connected installation peer is disabled.', 'peer_disabled');
        }
        if ($peer->installId !== $ctx->peerInstallId || $peer->callingApp !== $ctx->callingApp || $peer->providerApp !== $provider) {
            throw HttpException::forbidden('The connected installation peer identity does not match this provider call.', 'peer_identity_mismatch');
        }
        $missing = array_values(array_diff($requiredScopes, $peer->allowedScopes));
        if ($missing !== []) {
            throw HttpException::forbidden('This connected installation peer relationship does not allow the required scope(s).', 'peer_scope_missing');
        }
    }

    /**
     * HTTP dispatch after the controller has verified the delegated token.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function dispatchHttp(App $app, AuthContextDTO $ctx, string $provider, string $operation, array $params = [], bool $alreadyAuthorized = false): array
    {
        if (!$alreadyAuthorized) {
            $descriptor = $this->authorizeHttp($app, $ctx, $provider, $operation);
        } else {
            $descriptor = $this->descriptor($provider, $operation);
        }
        $result = ($descriptor->handler)($app, $ctx, (string) $ctx->callingApp, $params);
        return is_array($result) ? $result : [];
    }

    /**
     * Perform the HTTP delegated-token boundary, peer trust and grant checks
     * once before optional idempotency replay/caching.
     */
    public function authorizeHttp(App $app, AuthContextDTO $ctx, string $provider, string $operation): \TinyTickets\Apps\AppProviderOperation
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
        $descriptor = $this->descriptor($provider, $operation);
        $this->assertPeerContext($ctx, $provider, $descriptor->scopes, $descriptor->name);
        $this->grants->authorize($ctx, (string) $ctx->callingApp, $provider, $descriptor->scopes, $descriptor->name);
        return $descriptor;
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
