<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AuthContextDTO;

/**
 * Consumer-facing Tiny Tickets customer API used by Sale Sail. The in-shell
 * adapter (LocalSaleSailCustomerApiClient) calls TinyTicketsCustomerApi, where
 * tenant grants and actor permissions are enforced; a standalone deployment
 * can supply an HTTP adapter without changing the Sale Sail service.
 */
interface SaleSailCustomerApiClientInterface
{
    /** @return array{items:array<int,array<string,mixed>>,total:int} */
    public function organisations(AuthContextDTO $ctx): array;

    /** @return array{items:array<int,array<string,mixed>>,total:int} */
    public function contacts(AuthContextDTO $ctx): array;

    /** @return array{items:array<int,array<string,mixed>>,total:int} */
    public function contracts(AuthContextDTO $ctx): array;

    /** @param array<string, mixed> $input @return array{organisation:array<string,mixed>,contact:array<string,mixed>,contract:?array<string,mixed>} */
    public function transfer(AuthContextDTO $ctx, array $input): array;
}
