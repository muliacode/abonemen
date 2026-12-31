<?php

namespace App\Data;

use App\Models\Subscription;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;

/**
 * A payment that is coming: the Subscription, the day it falls on and the price valid on that day.
 *
 * For a Subscription that does not renew by itself the day is its "renew by" date.
 */
readonly class UpcomingPayment
{
    public function __construct(
        public Subscription $subscription,
        public CarbonImmutable $date,
        public Money $price,
    ) {
        //
    }
}
