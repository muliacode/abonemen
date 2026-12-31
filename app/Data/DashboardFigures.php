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
     */
    public function __construct(
        public array $totals,
        public array $comingUp,
    ) {
        //
    }
}
