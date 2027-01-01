<?php

namespace App\Support;

use App\Data\StatisticsFigures;
use App\Enums\PaymentStatus;
use App\Enums\StatisticsWindow;
use App\Models\Household;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * The statistics of a Household as one User may see them: the page reads them here.
 *
 * Everything starts from the Subscriptions the User may read (Subscription::scopeReadableBy, ADR 0029) and the Payments of those,
 * so a hidden Subscription moves no figure for someone who may not see it. The figures are made on every request and not kept:
 * the Subscriptions are loaded once, with their prices, Category, Holder and Payment method, and added up in memory because what
 * they cost is stored protected (ADR 0010); the Payments and the exchange rates are one query each, whatever the size.
 */
class HouseholdStatistics
{
    public function __construct(private Statistics $statistics, private ExchangeRates $rates)
    {
        //
    }

    public function for(User $user, Household $household, CarbonImmutable $today): StatisticsFigures
    {
        $subscriptions = Subscription::query()
            ->readableBy($user, $household)
            ->with(['prices', 'holder', 'category', 'paymentMethod'])
            ->get();

        // A Household that records its payments reads them for the days since it began; any other reads none. A Household that went back
        // to Projected keeps its stored Payments but its figures are calculated again, as the dashboard's are.
        $recordedSince = $household->isRecorded() ? $household->recorded_since : null;

        $payments = $recordedSince === null ? collect() : Payment::query()
            ->readableBy($user, $household)
            ->where('household_id', $household->getKey())
            ->where('status', '!=', PaymentStatus::Skipped)
            ->whereDate('due_on', '>=', $recordedSince->format('Y-m-d'))
            ->whereDate('due_on', '<=', $today->format('Y-m-d'))
            ->get();

        $main = $household->main_currency;
        $first = $today->startOfMonth()->subMonths(StatisticsWindow::MONTHS - 1);

        $currencies = $subscriptions
            ->flatMap(fn (Subscription $subscription) => [$subscription->currency, ...$subscription->prices->pluck('currency')->all()])
            ->merge($payments->pluck('currency')->filter())
            ->push($main)
            ->unique()
            ->values();

        return $this->statistics->of(
            $subscriptions,
            $payments,
            $today,
            $recordedSince,
            $main,
            $this->rates->areOn() ? $this->rates->bookFor($currencies, $first, $today) : null,
        );
    }
}
