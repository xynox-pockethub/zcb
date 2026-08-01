<?php

namespace App\Services;

class MoneyService
{
    // Default internal scale for bc math operations
    private const SCALE = 18;

    private static function normalizeAmount(mixed $amount): string
    {
        if (is_float($amount)) {
            // Use high precision string representation for floats
            $s = sprintf('%.18F', $amount);
        } elseif (is_int($amount)) {
            $s = (string) $amount;
        } else {
            $s = (string) $amount;
        }

        // Remove thousands separators if present
        $s = str_replace(',', '', $s);

        // Ensure we have a valid numeric string
        if (!is_numeric($s)) {
            throw new \InvalidArgumentException("Invalid amount: {$s}");
        }

        return $s;
    }

    public static function add(mixed $a, mixed $b, int $decimals = 6): string
    {
        $scale = max($decimals, self::SCALE);
        $ra = self::normalizeAmount($a);
        $rb = self::normalizeAmount($b);
        $res = bcadd($ra, $rb, $scale);
        return self::formatToDecimals($res, $decimals);
    }

    public static function sub(mixed $a, mixed $b, int $decimals = 6): string
    {
        $scale = max($decimals, self::SCALE);
        $ra = self::normalizeAmount($a);
        $rb = self::normalizeAmount($b);
        $res = bcsub($ra, $rb, $scale);
        return self::formatToDecimals($res, $decimals);
    }

    public static function mul(mixed $a, mixed $b, int $decimals = 6): string
    {
        $scale = max($decimals, self::SCALE);
        $ra = self::normalizeAmount($a);
        $rb = self::normalizeAmount($b);
        $res = bcmul($ra, $rb, $scale);
        return self::formatToDecimals($res, $decimals);
    }

    public static function div(mixed $a, mixed $b, int $decimals = 6): string
    {
        $scale = max($decimals, self::SCALE);
        $ra = self::normalizeAmount($a);
        $rb = self::normalizeAmount($b);
        if ($rb === '0' || $rb === 0) {
            throw new \DivisionByZeroError('Division by zero');
        }
        $res = bcdiv($ra, $rb, $scale);
        return self::formatToDecimals($res, $decimals);
    }

    public static function percent(mixed $amount, mixed $pct, int $decimals = 6): string
    {
        $scale = max($decimals, self::SCALE);
        $ra = self::normalizeAmount($amount);
        $rp = self::normalizeAmount($pct);
        // (amount * pct) / 100
        $mul = bcmul($ra, $rp, $scale + 4);
        $res = bcdiv($mul, '100', $scale);
        return self::formatToDecimals($res, $decimals);
    }

    /**
     * Format amount string to the specified number of decimals.
     * Uses bcadd(..., 0, $decimals) to truncate/pad without introducing floating point
     */
    public static function formatToDecimals(mixed $amount, int $decimals = 6): string
    {
        $s = self::normalizeAmount($amount);
        // bcadd will return a string with exactly $decimals decimal places
        $res = bcadd($s, '0', $decimals);
        // Remove any leading + sign
        if (strpos($res, '+') === 0) {
            $res = substr($res, 1);
        }
        return $res;
    }

    public static function toAtomic(mixed $amount, int $decimals): string
    {
        $scale = max($decimals, self::SCALE);
        $s = self::normalizeAmount($amount);
        $multiplier = bcpow('10', (string) $decimals, 0);
        $res = bcmul($s, $multiplier, 0);
        return preg_replace('/^\+?0+(?!$)/', '', $res) ?: '0';
    }

    public static function fromAtomic(string $atomic, int $decimals): string
    {
        $atomic = ltrim($atomic, '+');
        $negative = false;
        if (strpos($atomic, '-') === 0) {
            $negative = true;
            $atomic = substr($atomic, 1);
        }
        $len = strlen($atomic);
        if ($decimals === 0) {
            return ($negative ? '-' : '') . $atomic;
        }
        if ($len <= $decimals) {
            $padded = str_pad($atomic, $decimals, '0', STR_PAD_LEFT);
            $intPart = '0';
            $frac = $padded;
        } else {
            $intPart = substr($atomic, 0, $len - $decimals);
            $frac = substr($atomic, $len - $decimals);
        }
        $frac = rtrim($frac, '0');
        $res = $intPart . ($frac === '' ? '' : '.' . $frac);
        return ($negative ? '-' : '') . ($res === '' ? '0' : $res);
    }

    /**
     * Compare two amounts using BCMath. Returns -1 if a<b, 0 if equal, 1 if a>b
     */
    public static function compare(mixed $a, mixed $b, int $scale = 6): int
    {
        $ra = self::normalizeAmount($a);
        $rb = self::normalizeAmount($b);
        $s = max(self::SCALE, $scale);
        return bccomp($ra, $rb, $s);
    }
}
