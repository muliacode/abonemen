<?php

namespace App\ValueObjects;

/**
 * An amount converted into another currency, with the rate it was converted at, so that it can always be explained.
 */
final readonly class ConvertedMoney
{
    public function __construct(
        public Money $money,
        public Rate $rate,
    ) {
        //
    }
}
