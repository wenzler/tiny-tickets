<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

/**
 * Minimal HTTP transport contract used by standalone app API clients.
 * Implementations perform no authentication policy; callers supply headers.
 */
interface HttpTransportInterface
{
    /**
     * @param string[] $headers raw header lines such as "Accept: application/json"
     * @return array{status:int,body:string}
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): array;
}
