<?php

namespace App\Support;

use App\Data\CostGroup;
use App\Data\CostTally;
use App\Data\StatisticsFigures;
use App\Data\StatisticsMonth;
use App\Enums\PaymentStatus;
use App\Enums\StatisticsBasis;
use App\Enums\StatisticsDimension;
use App\Enums\StatisticsWindow;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\Subscription;
use App\ValueObjects\Money;
use App\ValueObjects\PriceHistory;
use App\ValueObjects\RateBook;
use Carbon\CarbonImmutable;

/**
 * The figures behind the statistics page: what was charged in each of the last 12 months and what is expected in each of the next
 * 12, and what each window cost by Category, Member and Payment method (ADR 0032).
 *
 * Like SubscriptionTotals it takes Subscriptions (with their prices, Category, Holder and Payment method loaded) and the Household's
 * own day, never reads the clock, and adds up per currency. What a Subscription costs on a day comes from what already decides
 * it: the cycle (`paymentDatesIn`) and the price history (`priceHistory()->on($day)`). The Payments a Household recorded replace
 * the calculation for the days they cover.
 *
 * What counts on a day, which is the dashboard's rule with the history it has no use for:
 *  - Active: always. Cancelled: before its "ends on" day. A Trial set to start billing: from the day its free period ends.
 *  - Ended: before the day it ended on, so what it cost while it lasted stays in the months it was paid.
 *  - Paused: before today (when it was paused is not kept, so what came before is taken as paid) and again from its resume day.
 *
 * In Recorded mode the days from `recordedSince` up to and including today are read from the stored Payments instead: a Paid one
 * at the amount really charged, a Due one at the price valid on its day, a Skipped one as nothing. A day without a Payment
 * there is a day nothing was charged. Everything else, before that day and after today, is calculated. A month that holds
 * days of both kinds says so (StatisticsBasis::Mixed).
 *
 * With a RateBook every charge is also converted into the main currency at the rate of its own day (a day still ahead at the rate
 * of today), or at the rate frozen in its Paid Payment. A charge without a rate is left out of the converted figure and its currency
 * is named on it, never guessed.
 */
class Statistics
{
    /**
     * @param  iterable<Subscription>  $subscriptions  With their prices, Category, Holder and Payment method loaded
     * @param  iterable<Payment>  $payments  The stored Payments of those Subscriptions, of any day; only the ones in the recorded days are read
     * @param  CarbonImmutable  $today  The calendar day in the Household's time zone
     * @param  CarbonImmutable|null  $recordedSince  The day recording began when the Household is in Recorded mode, else null
     * @param  RateBook|null  $rates  The exchange rates to convert with, or null when they are off
     */
    public function of(iterable $subscriptions, iterable $payments, CarbonImmutable $today, ?CarbonImmutable $recordedSince, string $mainCurrency, ?RateBook $rates = null): StatisticsFigures
    {
        $today = CarbonImmutable::parse($today->format('Y-m-d'));
        $recordedSince = $recordedSince === null ? null : CarbonImmutable::parse($recordedSince->format('Y-m-d'));
        $currentMonth = $today->startOfMonth();
        $first = $currentMonth->subMonths(StatisticsWindow::MONTHS - 1);
        $last = $currentMonth->addMonths(StatisticsWindow::MONTHS)->endOfMonth()->startOfDay();

        /** @var array<int, CostTally> $byMonth */
        $byMonth = [];
        $groups = [];
        $currencies = [];
        $rateDates = [];

        $paymentsBySubscription = [];

        foreach ($payments as $payment) {
            $paymentsBySubscription[$payment->subscription_id][] = $payment;
        }

        foreach ($subscriptions as $subscription) {
            $history = $subscription->priceHistory();

            foreach ($this->charges($subscription, $history, $paymentsBySubscription[$subscription->id] ?? [], $first, $last, $today, $recordedSince) as [$day, $amount, $payment]) {
                $month = ($day->year - $first->year) * 12 + $day->month - $first->month;
                $window = $month < StatisticsWindow::MONTHS ? StatisticsWindow::Past : StatisticsWindow::Next;
                $currencies[$amount->currency] = true;

                $tallies = [$byMonth[$month] ??= new CostTally];

                foreach ($this->groupsOf($subscription) as $dimension => [$key, $label]) {
                    $tallies[] = ($groups[$dimension][$window->value][$key] ??= new CostGroup($label, new CostTally))->cost;
                }

                $converted = $rates === null ? null : $this->convert($amount, $payment, $day, $today, $mainCurrency, $rates);

                foreach ($tallies as $tally) {
                    $tally->add($amount);

                    if ($rates === null) {
                        continue;
                    }

                    if ($converted === null) {
                        $tally->addUnconverted($amount->currency);
                    } else {
                        $tally->addConverted($converted[0]);
                    }
                }

                if ($converted !== null && $converted[1] !== null) {
                    $rateDates[] = $converted[1];
                }
            }
        }

        $months = [];

        for ($index = 0; $index < StatisticsWindow::MONTHS * 2; $index++) {
            $month = $first->addMonths($index);

            $months[] = new StatisticsMonth(
                $month,
                $this->basisOf($month, $month->endOfMonth()->startOfDay(), $today, $recordedSince),
                $month->equalTo($currentMonth),
                $month > $currentMonth,
                $byMonth[$index] ?? new CostTally,
            );
        }

        $currencies = array_keys($currencies);
        sort($currencies);

        return new StatisticsFigures(
            $months,
            array_map(fn (array $windows) => array_map(fn (array $group) => array_values($group), $windows), $groups),
            $currencies,
            $mainCurrency,
            $rates !== null,
            $rateDates === [] ? null : min($rateDates),
            $rateDates === [] ? null : max($rateDates),
            $recordedSince,
        );
    }

    /**
     * Get what the Subscription charges from the first day to the last, each with its day, amount and, when it is read from one,
     * its stored Payment.
     *
     * @param  list<Payment>  $payments
     * @return iterable<array{0: CarbonImmutable, 1: Money, 2: Payment|null}>
     */
    private function charges(Subscription $subscription, PriceHistory $history, array $payments, CarbonImmutable $first, CarbonImmutable $last, CarbonImmutable $today, ?CarbonImmutable $recordedSince): iterable
    {
        foreach ($subscription->paymentDatesIn($first, $last) as $day) {
            $recorded = $recordedSince !== null && $day >= $recordedSince && $day <= $today;

            if (! $recorded && $this->isChargedOn($subscription, $day, $today)) {
                yield [$day, $history->on($day), null];
            }
        }

        if ($recordedSince === null) {
            return;
        }

        foreach ($payments as $payment) {
            $day = CarbonImmutable::parse($payment->due_on->format('Y-m-d'));

            if ($day < $recordedSince || $day > $today || $day < $first) {
                continue;
            }

            $amount = match ($payment->status) {
                PaymentStatus::Paid => Money::ofMinor((int) $payment->amount_minor, (string) $payment->currency),
                PaymentStatus::Due => $history->on($day),
                PaymentStatus::Skipped => null,
            };

            if ($amount !== null) {
                yield [$day, $amount, $payment];
            }
        }
    }

    /**
     * Whether the Subscription is charged on a day that is calculated rather than read from a Payment.
     */
    private function isChargedOn(Subscription $subscription, CarbonImmutable $day, CarbonImmutable $today): bool
    {
        return match ($subscription->status) {
            SubscriptionStatus::Ended => $subscription->ends_on !== null && $day->format('Y-m-d') < $subscription->ends_on->format('Y-m-d'),
            SubscriptionStatus::Paused => $day < $today || ($subscription->resume_on !== null && $day->format('Y-m-d') >= $subscription->resume_on->format('Y-m-d')),
            default => $subscription->isChargedOn($day),
        };
    }

    /**
     * Get what the month is made of: the days from the day recording began up to today are recorded, every other day is calculated.
     */
    private function basisOf(CarbonImmutable $first, CarbonImmutable $last, CarbonImmutable $today, ?CarbonImmutable $recordedSince): StatisticsBasis
    {
        if ($recordedSince === null || $last < $recordedSince || $first > $today) {
            return StatisticsBasis::Calculated;
        }

        // The month holds recorded days; it also holds calculated ones unless recording covers it from its first day to its last.
        return StatisticsBasis::of(true, $first < $recordedSince || $last > $today);
    }

    /**
     * Get what the Subscription is counted under in each breakdown: a key and the name to show.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function groupsOf(Subscription $subscription): array
    {
        return [
            StatisticsDimension::Category->value => ['category-'.$subscription->category_id, $subscription->category->name],
            StatisticsDimension::Member->value => ['member-'.$subscription->holder_id, $subscription->holder->label()],
            StatisticsDimension::PaymentMethod->value => $subscription->paymentMethod === null
                ? ['none', __('No payment method')]
                : ['payment-method-'.$subscription->payment_method_id, $subscription->paymentMethod->name],
        ];
    }

    /**
     * Convert a charge into the main currency, or null when there is no rate for it.
     *
     * A Paid Payment keeps the rate it was confirmed at when that was into this currency (ADR 0023); every other charge is
     * converted at the latest rate on or before its day, and one still to come at the latest rate as of today.
     *
     * @return array{0: Money, 1: CarbonImmutable|null}|null The converted amount and the day of the rate used (none for the same currency)
     */
    private function convert(Money $amount, ?Payment $payment, CarbonImmutable $day, CarbonImmutable $today, string $main, RateBook $rates): ?array
    {
        if ($amount->currency === $main) {
            return [$amount, null];
        }

        $frozen = $payment?->frozenRate();

        if ($frozen !== null && $frozen->to === $main && $frozen->from === $amount->currency) {
            return [$frozen->apply($amount), $frozen->date];
        }

        $converted = $rates->convert($amount, $main, $day > $today ? $today : $day);

        return $converted === null ? null : [$converted->money, $converted->rate->date];
    }
}
