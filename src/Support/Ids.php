<?php

declare(strict_types=1);

namespace TinyTickets\Support;

final class Ids
{
    /** Generate a short, URL-safe, prefixed identifier. */
    public static function new(string $prefix): string
    {
        return $prefix . '_' . bin2hex(random_bytes(8));
    }

    /** Generate a hex token with the given number of random bytes. */
    public static function token(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }
}
