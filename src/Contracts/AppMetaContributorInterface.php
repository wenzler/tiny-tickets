<?php

declare(strict_types=1);

namespace TinyTickets\Contracts;

use TinyTickets\App;
use TinyTickets\Dto\AuthContextDTO;

/** App runtime provider contribution to the signed-in metadata bundle (options, labels, scoped lookups). */
interface AppMetaContributorInterface
{
    /** @param array<string,mixed> $meta @return array<string,mixed> */
    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array;
}
