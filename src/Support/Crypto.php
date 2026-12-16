<?php

declare(strict_types=1);

namespace TinyTickets\Support;

/**
 * Small authenticated encryption helper (AES-256-GCM) used for directory bind
 * passwords stored at rest in the data directory.
 */
final class Crypto
{
    public static function encrypt(string $plaintext, string $secret): string
    {
        $key = hash('sha256', 'tiny-tickets-crypto|' . $secret, true);
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'tiny-tickets');
        if ($ciphertext === false) {
            throw new \RuntimeException('Unable to encrypt value.');
        }
        return 'v1:' . base64_encode($iv . $tag . $ciphertext);
    }

    public static function decrypt(string $encoded, string $secret): string
    {
        if (!str_starts_with($encoded, 'v1:')) {
            return '';
        }
        $raw = base64_decode(substr($encoded, 3), true);
        if ($raw === false || strlen($raw) < 28) {
            return '';
        }
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $ciphertext = substr($raw, 28);
        $key = hash('sha256', 'tiny-tickets-crypto|' . $secret, true);
        $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'tiny-tickets');
        return $plain === false ? '' : $plain;
    }
}
