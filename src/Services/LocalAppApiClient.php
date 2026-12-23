<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AppApiClientInterface;
use TinyTickets\Dto\AuthContextDTO;

/** In-process app API adapter (monolith deployment shape). */
final class LocalAppApiClient implements AppApiClientInterface
{
    public function __construct(
        private readonly AppProviderRegistry $providers,
        private readonly string $callingApp,
        private readonly string $providerApp,
    ) {
    }

    public function appId(): string
    {
        return $this->callingApp;
    }

    public function providerApp(): string
    {
        return $this->providerApp;
    }

    public function call(AuthContextDTO $ctx, string $operation, array $params = []): array
    {
        return $this->providers->call($ctx, $this->providerApp, $operation, $params + ['callingApp' => $this->callingApp]);
    }
}
