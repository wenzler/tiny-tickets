<?php

declare(strict_types=1);

namespace TinyTickets\Modules;

use TinyTickets\App;
use TinyTickets\Dto\AuthContextDTO;

trait NullMetaTrait
{
    public function contributeMeta(AuthContextDTO $ctx, array $meta, App $app): array
    {
        return $meta;
    }
}
