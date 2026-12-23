<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\Dto\AuthContextDTO;

/**
 * Generic consumer-facing app provider contract. Local and remote adapters
 * implement the same interface so a consumer app does not know whether the
 * provider runs in-process or on another server.
 */
interface AppApiClientInterface
{
    public function appId(): string;

    public function providerApp(): string;

    /** @param array<string, mixed> $params @return array<string, mixed> */
    public function call(AuthContextDTO $ctx, string $operation, array $params = []): array;
}
