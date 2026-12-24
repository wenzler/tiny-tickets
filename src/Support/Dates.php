<?php

declare(strict_types=1);

namespace TinyTickets\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * All timestamps are stored and exchanged as UTC ISO-8601 strings with
 * millisecond precision, e.g. 2026-12-15T10:31:07.123Z.
 */
final class Dates
{
    private const FORMAT = 'Y-m-d\TH:i:s.v\Z';

    public static function now(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format(self::FORMAT);
    }

    public static function addMinutes(string $at, int $minutes): string
    {
        return self::parse($at)
            ->modify(sprintf('%+d minutes', $minutes))
            ->format(self::FORMAT);
    }

    public static function addSeconds(string $at, int $seconds): string
    {
        return self::parse($at)
            ->modify(sprintf('%+d seconds', $seconds))
            ->format(self::FORMAT);
    }

    public static function addMilliseconds(string $at, int $milliseconds): string
    {
        return self::parse($at)
            ->modify(sprintf('%+d milliseconds', $milliseconds))
            ->format(self::FORMAT);
    }

    public static function addDays(string $at, int $days): string
    {
        return self::parse($at)
            ->modify(sprintf('%+d days', $days))
            ->format(self::FORMAT);
    }

    /** Milliseconds from $from until $to. Negative when $to is in the past. */
    public static function diffMs(string $from, string $to): int
    {
        $a = self::parse($from);
        $b = self::parse($to);
        return (int) round(((float) $b->format('U.u') - (float) $a->format('U.u')) * 1000);
    }

    public static function isPast(string $at, ?string $now = null): bool
    {
        return self::diffMs($now ?? self::now(), $at) < 0;
    }

    /** The calendar date (UTC) of a timestamp, e.g. 2026-12-15. */
    public static function day(string $at): string
    {
        return self::parse($at)->format('Y-m-d');
    }

    /** Normalise any parseable date to our storage format. */
    public static function normalize(string $at): string
    {
        return self::parse($at)->format(self::FORMAT);
    }

    public static function isIso(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?Z$/', $value) === 1;
    }

    private static function parse(string $at): DateTimeImmutable
    {
        try {
            return (new DateTimeImmutable($at))->setTimezone(new DateTimeZone('UTC'));
        } catch (\Exception) {
            return new DateTimeImmutable('now', new DateTimeZone('UTC'));
        }
    }
}
