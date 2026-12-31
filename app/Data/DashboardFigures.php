<?php

namespace App\Data;

/**
 * What the dashboard shows, worked out by SubscriptionTotals: money per currency and the payments coming up.
 */
readonly class DashboardFigures
{
    /**
     * @param  list<CurrencyTotal>  $totals  One per currency, never converted into another
     * @param  list<UpcomingPayment>  $comingUp  Each Subscription's next payment inside the window, soonest first
     * @param  list<ConvertingTrial>  $willConvert  Trials set to start billing, soonest first; never part of the totals
     */
    public function __construct(
        public array $totals,
        public array $comingUp,
        public array $willConvert = [],
    ) {
        //
    }
}
