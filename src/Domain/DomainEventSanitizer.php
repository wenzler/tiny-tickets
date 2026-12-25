<?php

declare(strict_types=1);

namespace TinyTickets\Domain;

/** Shared sanitisation for domain event payloads, notification params and audit details. */
final class DomainEventSanitizer
{
    private const SECRET_KEY_PATTERN = '/password|passwd|secret|token|api[_-]?key|authorization|cookie|credential|private[_-]?key|hash|bindpassword/i';
    private const INTERNAL_KEY_PATTERN = '/^(body|bodyText|content|note|notes|internal|internalNote|internalNotes|resolutionNote|resolutionNotes|fulfillmentNotes|decisionNote|description|reason|comment|reply|message|rawBody)$/i';

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    public static function sanitizePayload(array $payload, int $depth = 0): array
    {
        if ($depth > 6) {
            return [];
        }
        $out = [];
        foreach ($payload as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            if (preg_match(self::SECRET_KEY_PATTERN, $key) === 1 || preg_match(self::INTERNAL_KEY_PATTERN, $key) === 1) {
                continue;
            }
            if (is_array($value)) {
                $out[$key] = self::sanitizePayload($value, $depth + 1);
            } elseif (is_string($value)) {
                $out[$key] = mb_strlen($value) > 500 ? mb_substr($value, 0, 500) : $value;
            } elseif (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /** @param array<string,mixed> $params @return array<string,mixed> */
    public static function sanitizeNotificationParams(array $params, int $depth = 0): array
    {
        if ($depth > 3) {
            return [];
        }
        $out = [];
        foreach ($params as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            if (preg_match(self::SECRET_KEY_PATTERN, $key) === 1 || preg_match(self::INTERNAL_KEY_PATTERN, $key) === 1 || preg_match('/attachment|bytes|internal/i', $key) === 1) {
                continue;
            }
            if (is_string($value)) {
                $out[$key] = mb_strlen($value) > 500 ? mb_substr($value, 0, 500) : $value;
            } elseif (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
                $out[$key] = $value;
            } elseif (is_array($value)) {
                $out[$key] = self::sanitizeNotificationParams($value, $depth + 1);
            }
        }
        return $out;
    }

    public static function safeActionHref(string $href): string
    {
        $href = trim($href);
        if ($href === '') {
            return '';
        }
        return preg_match('#^\#/[A-Za-z0-9_\-./?=&%]*$#', $href) === 1 ? $href : '';
    }
}
