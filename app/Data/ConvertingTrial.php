<?php

namespace App\Data;

use App\Models\Subscription;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;

/**
 * A Trial that will start billing when its free period ends: the day the first payment starts and what it will cost.
 */
readonly class ConvertingTrial
{
    public function __construct(
        public Subscription $subscription,
        public CarbonImmutable $startsOn,
        public Money $price,
    ) {
        //
    }
}
