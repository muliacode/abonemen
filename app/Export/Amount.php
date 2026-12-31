<?php

namespace App\Export;

use Symfony\Component\Intl\Currencies;

/**
 * Writes an amount of money for a program to read.
 */
final class Amount
{
    /**
     * Write an amount in minor units as a plain decimal with the currency's own number of places ("9.99", "1000" for
     * yen), never localised.
     */
    public static function decimal(int $minor, string $currency): string
    {
        $digits = Currencies::getFractionDigits($currency);

        if ($digits === 0) {
            return (string) $minor;
        }

        $padded = str_pad((string) $minor, $digits + 1, '0', STR_PAD_LEFT);

        return substr($padded, 0, -$digits).'.'.substr($padded, -$digits);
    }
}
