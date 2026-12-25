<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\HttpTransportInterface;
use TinyTickets\Contracts\SaleSailCustomerApiClientInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Support\RemoteProviderClient;

/**
 * Remote Sale Sail customer provider adapter. Shares the remote provider HTTP
 * client/envelope/error layer with App and Work Plaza clients and calls the
 * generic Tiny Tickets provider operations.
 */
final class HttpSaleSailCustomerApiClient implements SaleSailCustomerApiClientInterface
{
    private readonly RemoteProviderClient $client;

    /**
     * @param array<string,mixed> $options optional remote endpoint/security policy
     * @param string[] $staticHeaders additional raw header lines
     */
    public function __construct(
        string $baseUrl,
        HttpTransportInterface $transport,
        \Closure $tokenProvider,
        array $options = [],
        array $staticHeaders = [],
    ) {
        $defaults = $options === [] ? ['requireHttps' => false, 'allowInsecureHttp' => true] : [];
        $this->client = new RemoteProviderClient(
            $baseUrl,
            $transport,
            $tokenProvider,
            AppGrantService::APP_SALE_SAIL,
            AppGrantService::PROVIDER_TINY_TICKETS,
            $options,
            $staticHeaders,
            $defaults,
            'The Sale Sail app token provider did not return a token.'
        );
    }

    public function organisations(AuthContextDTO $ctx): array
    {
        return $this->call($ctx, 'customers.organisations');
    }

    public function contacts(AuthContextDTO $ctx): array
    {
        return $this->call($ctx, 'customers.contacts');
    }

    public function contracts(AuthContextDTO $ctx): array
    {
        return $this->call($ctx, 'customers.contracts');
    }

    public function transfer(AuthContextDTO $ctx, array $input): array
    {
        return $this->client->requestArray($ctx, 'POST', '/api/apps/' . AppGrantService::PROVIDER_TINY_TICKETS . '/customers.transfer', [], $input);
    }

    private function call(AuthContextDTO $ctx, string $operation): array
    {
        return $this->client->requestArray($ctx, 'GET', '/api/apps/' . AppGrantService::PROVIDER_TINY_TICKETS . '/' . $operation);
    }
}
