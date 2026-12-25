<?php

declare(strict_types=1);

namespace TinyTickets\Services;

/** Shared secret stripping for transfer sections and export payloads. */
final class AppTransferSanitizer
{
    private const SECRET_KEYS = [
        'password', 'passwordhash', 'secrethash', 'secret', 'clientsecret',
        'apitoken', 'apitokens', 'bindpassword', 'credentialsencrypted',
        'encryptedcredentials', 'privatekey', 'mfaSecret', 'leaseToken',
    ];

    /**
     * Recursively remove credential/secret fields from an exported row while
     * preserving ordinary domain fields and their stored shapes.
     *
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    public static function stripSecrets(array $row): array
    {
        $out = [];
        foreach ($row as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::SECRET_KEYS, true)) {
                continue;
            }
            if (is_array($value)) {
                $out[$key] = self::stripSecrets($value);
            } else {
                $out[$key] = $value;
            }
        }
        return $out;
    }
}
