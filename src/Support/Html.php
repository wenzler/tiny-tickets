<?php

declare(strict_types=1);

namespace TinyTickets\Support;

final class Html
{
    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function nl2br(string $value): string
    {
        return nl2br(self::e($value), false);
    }

    /** Mask an email address for display in logs and the outbox UI. */
    public static function maskEmail(string $email): string
    {
        $parts = explode('@', $email, 2);
        if (count($parts) !== 2) {
            return '***';
        }
        $local = $parts[0];
        $first = $local !== '' ? mb_substr($local, 0, 1) : '';
        return $first . '***@' . $parts[1];
    }

    public static function initials(string $name): string
    {
        $words = preg_split('/\s+/', trim($name)) ?: [];
        $initials = '';
        foreach (array_slice($words, 0, 2) as $word) {
            if ($word !== '') {
                $initials .= mb_strtoupper(mb_substr($word, 0, 1));
            }
        }
        return $initials !== '' ? $initials : '?';
    }
}
