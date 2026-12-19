<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SaleSailCustomerApiClientInterface;
use TinyTickets\Dto\AuthContextDTO;

/** In-shell adapter from Sale Sail to Tiny Tickets' customer provider API. */
final class LocalSaleSailCustomerApiClient implements SaleSailCustomerApiClientInterface
{
    public function __construct(
        private readonly TinyTicketsCustomerApi $provider,
        private readonly string $callingApp = AppGrantService::APP_SALE_SAIL,
    ) {
    }

    public function organisations(AuthContextDTO $ctx): array
    {
        return $this->provider->organisations($ctx, $this->callingApp);
    }

    public function contacts(AuthContextDTO $ctx): array
    {
        return $this->provider->contacts($ctx, $this->callingApp);
    }

    public function contracts(AuthContextDTO $ctx): array
    {
        return $this->provider->contracts($ctx, $this->callingApp);
    }

    public function transfer(AuthContextDTO $ctx, array $input): array
    {
        return $this->provider->transfer($ctx, $this->callingApp, $input);
    }
}
