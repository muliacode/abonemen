<?php

namespace App\Data;

use App\Enums\StatisticsBasis;
use Carbon\CarbonImmutable;

/**
 * One calendar month of the statistics: what was (or will be) charged in it and what that is made of.
 */
readonly class StatisticsMonth
{
    public function __construct(
        public CarbonImmutable $first,
        public StatisticsBasis $basis,
        public bool $isCurrent,
        public bool $isAhead,
        public CostTally $cost,
    ) {
        //
    }
}
