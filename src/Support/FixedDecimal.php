<?php

declare(strict_types=1);

namespace TinyTickets\Support;

/**
 * Deterministic fixed-scale decimal arithmetic used by Skywriter billing
 * contracts. Values are normalised to strings with a fixed six-decimal scale
 * and rounded half-up; calculations use integer-string math so binary floats
 * never introduce drift in rate-card totals.
 */
final class FixedDecimal
{
    public const SCALE = 6;

    public static function normalize(mixed $value, bool $allowNegative = false, int $scale = self::SCALE): ?string
    {
        if ($value === null || is_bool($value) || is_array($value) || is_object($value)) {
            return null;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                return null;
            }
            $raw = sprintf('%.10F', $value);
        } elseif (is_int($value)) {
            $raw = (string) $value;
        } else {
            $raw = trim((string) $value);
        }
        if (preg_match('/^([+-]?)(\d+)(?:\.(\d+))?$/', $raw, $m) !== 1) {
            return null;
        }
        $negative = $m[1] === '-';
        $whole = ltrim($m[2], '0');
        if ($whole === '') {
            $whole = '0';
        }
        $fraction = $m[3] ?? '';
        $padded = str_pad($fraction, $scale + 1, '0');
        $keep = substr($padded, 0, $scale);
        $next = $padded[$scale] ?? '0';
        if ($next >= '5') {
            $whole = self::incrementDigits($whole);
        }
        if ($negative && !$allowNegative && ($whole !== '0' || trim($keep, '0') !== '')) {
            return null;
        }
        if ($whole === '0' && trim($keep, '0') === '') {
            $negative = false;
        }
        return ($negative ? '-' : '') . $whole . '.' . $keep;
    }

    public static function add(string $a, string $b, int $scale = self::SCALE): string
    {
        [$aNeg, $aDigits] = self::toSignedDigits($a, $scale);
        [$bNeg, $bDigits] = self::toSignedDigits($b, $scale);
        return self::formatSigned(self::addSigned($aNeg, $aDigits, $bNeg, $bDigits), $scale);
    }

    public static function sub(string $a, string $b, int $scale = self::SCALE): string
    {
        [$aNeg, $aDigits] = self::toSignedDigits($a, $scale);
        [$bNeg, $bDigits] = self::toSignedDigits($b, $scale);
        return self::formatSigned(self::addSigned($aNeg, $aDigits, !$bNeg, $bDigits), $scale);
    }

    public static function mul(string $a, string $b, int $scale = self::SCALE): string
    {
        [$aNeg, $aDigits] = self::toSignedDigits($a, $scale);
        [$bNeg, $bDigits] = self::toSignedDigits($b, $scale);
        $product = self::multiplyDigits($aDigits, $bDigits);
        $rounded = self::scaleProduct($product, $scale);
        $negative = $aNeg !== $bNeg && !self::isZeroDigits($rounded);
        return self::render($rounded, $negative, $scale);
    }

    public static function cmp(string $a, string $b, int $scale = self::SCALE): int
    {
        [$aNeg, $aDigits] = self::toSignedDigits($a, $scale);
        [$bNeg, $bDigits] = self::toSignedDigits($b, $scale);
        $aZero = self::isZeroDigits($aDigits);
        $bZero = self::isZeroDigits($bDigits);
        if ($aZero && $bZero) {
            return 0;
        }
        if ($aNeg !== $bNeg) {
            return $aNeg ? -1 : 1;
        }
        $cmp = self::compareDigits($aDigits, $bDigits);
        return $aNeg ? -$cmp : $cmp;
    }

    /** @param array<int, string> $values */
    public static function sum(array $values, int $scale = self::SCALE): string
    {
        $total = self::zero($scale);
        foreach ($values as $value) {
            $normalized = self::normalize($value, true, $scale);
            if ($normalized !== null) {
                $total = self::add($total, $normalized, $scale);
            }
        }
        return $total;
    }

    public static function zero(int $scale = self::SCALE): string
    {
        return '0.' . str_repeat('0', $scale);
    }

    public static function trim(string $fixed, int $scale = self::SCALE): string
    {
        $normalized = self::normalize($fixed, true, $scale);
        if ($normalized === null) {
            return '0';
        }
        $trimmed = rtrim(rtrim($normalized, '0'), '.');
        return $trimmed === '' || $trimmed === '-0' ? '0' : $trimmed;
    }

    /** @return array{0:bool,1:string} */
    private static function toSignedDigits(string $value, int $scale): array
    {
        $normalized = self::normalize($value, true, $scale) ?? self::zero($scale);
        $negative = str_starts_with($normalized, '-');
        $digits = str_replace('.', '', ltrim($normalized, '-'));
        $digits = ltrim($digits, '0');
        return [$negative, $digits === '' ? '0' : $digits];
    }

    /** @return array{0:bool,1:string} */
    private static function addSigned(bool $aNeg, string $aDigits, bool $bNeg, string $bDigits): array
    {
        $aZero = self::isZeroDigits($aDigits);
        $bZero = self::isZeroDigits($bDigits);
        if ($aZero) {
            return [$bNeg && !$bZero, $bDigits];
        }
        if ($bZero) {
            return [$aNeg, $aDigits];
        }
        if ($aNeg === $bNeg) {
            return [$aNeg, self::addDigits($aDigits, $bDigits)];
        }
        $cmp = self::compareDigits($aDigits, $bDigits);
        if ($cmp === 0) {
            return [false, '0'];
        }
        if ($cmp > 0) {
            return [$aNeg, self::subDigits($aDigits, $bDigits)];
        }
        return [$bNeg, self::subDigits($bDigits, $aDigits)];
    }

    private static function formatSigned(array $signed, int $scale): string
    {
        [$negative, $digits] = $signed;
        return self::render($digits, $negative && !self::isZeroDigits($digits), $scale);
    }

    private static function render(string $digits, bool $negative, int $scale): string
    {
        $digits = ltrim($digits, '0');
        if ($digits === '') {
            $digits = '0';
        }
        $padded = str_pad($digits, $scale + 1, '0', STR_PAD_LEFT);
        $whole = substr($padded, 0, -$scale);
        $fraction = substr($padded, -$scale);
        return ($negative ? '-' : '') . $whole . '.' . $fraction;
    }

    private static function isZeroDigits(string $digits): bool
    {
        return trim($digits, '0') === '';
    }

    private static function compareDigits(string $a, string $b): int
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        if (strlen($a) !== strlen($b)) {
            return strlen($a) <=> strlen($b);
        }
        return strcmp($a, $b);
    }

    private static function incrementDigits(string $digits): string
    {
        return self::addDigits($digits, '1');
    }

    private static function addDigits(string $a, string $b): string
    {
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $carry = 0;
        $out = '';
        while ($i >= 0 || $j >= 0 || $carry > 0) {
            $sum = ($i >= 0 ? (int) $a[$i] : 0) + ($j >= 0 ? (int) $b[$j] : 0) + $carry;
            $out = (string) ($sum % 10) . $out;
            $carry = intdiv($sum, 10);
            $i--;
            $j--;
        }
        return $out === '' ? '0' : $out;
    }

    private static function subDigits(string $a, string $b): string
    {
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $borrow = 0;
        $out = '';
        while ($i >= 0) {
            $diff = (int) $a[$i] - ($j >= 0 ? (int) $b[$j] : 0) - $borrow;
            if ($diff < 0) {
                $diff += 10;
                $borrow = 1;
            } else {
                $borrow = 0;
            }
            $out = (string) $diff . $out;
            $i--;
            $j--;
        }
        $out = ltrim($out, '0');
        return $out === '' ? '0' : $out;
    }

    private static function multiplyDigits(string $a, string $b): string
    {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        if ($a === '' || $b === '') {
            return '0';
        }
        $lenA = strlen($a);
        $lenB = strlen($b);
        $result = array_fill(0, $lenA + $lenB, 0);
        for ($i = $lenA - 1; $i >= 0; $i--) {
            $da = (int) $a[$i];
            for ($j = $lenB - 1; $j >= 0; $j--) {
                $mul = $da * (int) $b[$j];
                $sum = $mul + $result[$i + $j + 1];
                $result[$i + $j + 1] = $sum % 10;
                $result[$i + $j] += intdiv($sum, 10);
            }
        }
        $out = ltrim(implode('', $result), '0');
        return $out === '' ? '0' : $out;
    }

    private static function scaleProduct(string $product, int $scale): string
    {
        if (self::isZeroDigits($product)) {
            return '0';
        }
        $product = str_pad($product, 2 * $scale + 1, '0', STR_PAD_LEFT);
        $keepLength = strlen($product) - $scale;
        $whole = ltrim(substr($product, 0, $keepLength), '0');
        if ($whole === '') {
            $whole = '0';
        }
        $remainder = substr($product, $keepLength);
        if ($remainder !== '' && $remainder[0] >= '5') {
            $whole = self::incrementDigits($whole);
        }
        return $whole;
    }
}
