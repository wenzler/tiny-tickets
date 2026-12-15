<?php

declare(strict_types=1);

namespace TinyTickets\Support;

final class Input
{
    /** Return a trimmed string from raw JSON input, or $default when absent/non-scalar. */
    public static function str(array $input, string $key, ?string $default = null): ?string
    {
        if (!array_key_exists($key, $input) || $input[$key] === null) {
            return $default;
        }
        if (is_string($input[$key]) || is_int($input[$key]) || is_float($input[$key])) {
            return trim((string) $input[$key]);
        }
        return $default;
    }

    public static function has(array $input, string $key): bool
    {
        return array_key_exists($key, $input);
    }

    /** Interpret booleans and common JSON/form representations. */
    public static function bool(mixed $value, bool $default = false): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }
        if (is_string($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            return $parsed ?? $default;
        }
        return $default;
    }

    /** @return string[] */
    public static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            if (is_string($item) || is_int($item)) {
                $item = trim((string) $item);
                if ($item !== '' && !in_array($item, $out, true)) {
                    $out[] = $item;
                }
            }
        }
        return $out;
    }

    public static function int(mixed $value, ?int $default = null): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1) {
            return (int) trim($value);
        }
        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }
        return $default;
    }

    public static function isEmail(?string $value): bool
    {
        if ($value === null || $value === '' || strlen($value) > 190) {
            return false;
        }
        if (preg_match('/[\r\n]/', $value) === 1) {
            return false;
        }
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function normalizeEmail(string $email): string
    {
        return strtolower(trim($email));
    }

    /** Turn a display name into a lowercase slug using ASCII characters. */
    public static function slugify(string $value, string $separator = '-'): string
    {
        $value = trim($value);
        if (function_exists('iconv')) {
            $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
            if ($converted !== false) {
                $value = $converted;
            }
        }
        $value = strtolower($value);
        $value = (string) preg_replace('/[^a-z0-9]+/', $separator, $value);
        return trim($value, $separator);
    }

    /** Return a human-readable problem with a password, or null when acceptable. */
    public static function passwordProblem(string $password): ?string
    {
        if (strlen($password) < 12) {
            return 'Password must be at least 12 characters long.';
        }
        if (strlen($password) > 200) {
            return 'Password must be 200 characters or fewer.';
        }
        if (preg_match('/[A-Za-z]/', $password) !== 1 || preg_match('/\d/', $password) !== 1) {
            return 'Password must contain at least one letter and one number.';
        }
        return null;
    }

    public static function isSlug(string $value): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9-]{0,30}[a-z0-9]$/', $value) === 1;
    }

    public static function isColor(string $value): bool
    {
        return preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1;
    }
}
