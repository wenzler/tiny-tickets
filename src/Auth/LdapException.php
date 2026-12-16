<?php

declare(strict_types=1);

namespace TinyTickets\Auth;

use RuntimeException;

final class LdapException extends RuntimeException
{
    public function __construct(string $message, public readonly int $resultCode)
    {
        parent::__construct($message);
    }
}
