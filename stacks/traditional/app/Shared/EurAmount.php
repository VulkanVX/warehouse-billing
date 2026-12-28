<?php

declare(strict_types=1);

namespace App\Shared;

use InvalidArgumentException;

final class EurAmount
{
    /** A positive request amount. Never pass a PHP float through this boundary. */
    public static function parse(string $decimal): int
    {
        if (! preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/', $decimal, $parts)) {
            throw new InvalidArgumentException('Expected plain EUR with up to two fractional digits.');
        }

        $digits = ltrim($parts[1].str_pad($parts[2] ?? '', 2, '0'), '0');
        $max = (string) PHP_INT_MAX;
        if ($digits === '' || strlen($digits) > strlen($max)
            || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            throw new InvalidArgumentException('Cents are outside the positive integer range.');
        }

        return (int) $digits;
    }

    public static function format(int $cents): string
    {
        $digits = str_pad(ltrim((string) $cents, '-'), 3, '0', STR_PAD_LEFT);

        return ($cents < 0 ? '-' : '').substr($digits, 0, -2).'.'.substr($digits, -2);
    }
}
