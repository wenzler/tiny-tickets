<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\AppApiClientInterface;
use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\RemoteProviderClient;

/** Remote app API adapter (split app-server deployment shape). */
final class HttpAppApiClient implements AppApiClientInterface
{
    private readonly RemoteProviderClient $client;

    /**
     * @param array<string,mixed> $options remote execution/security policy options
     * @param string[] $staticHeaders additional raw header lines (for example provider API key)
     */
    public function __construct(
        string $baseUrl,
        HttpTransportInterface $transport,
        \Closure $tokenProvider,
        private readonly string $callingApp,
        private readonly string $providerApp,
        array $options = [],
        array $staticHeaders = [],
    ) {
        $this->client = new RemoteProviderClient(
            $baseUrl,
            $transport,
            $tokenProvider,
            $callingApp,
            $providerApp,
            $options,
            $staticHeaders,
            [],
            'The app token provider did not return a token.'
        );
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
        return $this->client->callOperation($ctx, $operation, $params);
    }
}
