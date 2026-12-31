<?php

namespace App\Data;

use App\ValueObjects\Money;

/**
 * The two headline figures in one currency: what the Subscriptions cost per month, and what is actually charged this month.
 */
readonly class CurrencyTotal
{
    public function __construct(
        public string $currency,
        public Money $monthlyEquivalent,
        public Money $dueThisMonth,
    ) {
        //
    }
}
