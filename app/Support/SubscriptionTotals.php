<?php

namespace App\Support;

use App\Data\ConvertingTrial;
use App\Data\CurrencyTotal;
use App\Data\DashboardFigures;
use App\Data\UpcomingPayment;
use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use DateTimeImmutable;

/**
 * The figures behind the dashboard: the Monthly equivalent, what is Due this month and what is coming up.
 *
 * It takes Subscriptions (with their prices loaded) and a day, the Household's own "today", and never looks at the
 * clock, so any day can be asked about. Money is added up per currency and never converted. What counts is decided by
 * Subscription::countsAsCostOn (Active, and Cancelled until its "ends on" date), the price by Subscription::priceOn
 * (the price valid on the day the money is for) and the cycle arithmetic by Cycle (a year is 1/12 a month, 52/12 and
 * 365/12 for weeks and days).
 *
 * Trials are not in the totals: they are not a cost until they start billing. The ones set to convert are listed apart,
 * as information (see TrialConversions).
 *
 * Where payments fall: an automatically renewing Subscription pays on its cycle, counted from the day the cycle began;
 * one that is renewed by hand has a single date, its "renew by" date. Past payments this month count as due this month
 * because the figure is the month's cash, not what is left to pay.
 */
class SubscriptionTotals
{
    /**
     * How many days ahead "coming up" looks, counting today.
     */
    public const COMING_UP_DAYS = 30;

    public function __construct(private TrialConversions $trials)
    {
        //
    }

    /**
     * @param  iterable<Subscription>  $subscriptions  With their prices loaded
     * @param  CarbonImmutable  $today  The calendar day in the Household's time zone
     */
    public function of(iterable $subscriptions, CarbonImmutable $today): DashboardFigures
    {
        // Only the calendar day matters: every date here is a plain day at midnight UTC, so that they compare as days.
        $today = CarbonImmutable::parse($today->format('Y-m-d'));
        $monthly = [];
        $due = [];
        $comingUp = [];
        $willConvert = [];

        foreach ($subscriptions as $subscription) {
            if ($subscription->countsAsCostOn($today)) {
                $price = $subscription->priceOn($today);
                $this->add($monthly, $subscription->cycle()->monthlyEquivalent($price));
            }

            foreach ($this->paymentDatesIn($subscription, $today->startOfMonth(), $today->endOfMonth()) as $date) {
                $this->add($due, $subscription->priceOn($date));
            }

            if ($next = $this->nextPayment($subscription, $today)) {
                $comingUp[] = $next;
            }

            if ($trial = $this->trials->of($subscription)) {
                $willConvert[] = $trial;
            }
        }

        usort($comingUp, fn (UpcomingPayment $a, UpcomingPayment $b) => [$a->date, mb_strtolower($a->subscription->name)] <=> [$b->date, mb_strtolower($b->subscription->name)]);

        usort($willConvert, fn (ConvertingTrial $a, ConvertingTrial $b) => [$a->startsOn, mb_strtolower($a->subscription->name)] <=> [$b->startsOn, mb_strtolower($b->subscription->name)]);

        $currencies = array_unique([...array_keys($monthly), ...array_keys($due)]);
        sort($currencies);

        return new DashboardFigures(
            totals: array_map(fn (string $currency) => new CurrencyTotal(
                $currency,
                Money::ofMinor($monthly[$currency] ?? 0, $currency),
                Money::ofMinor($due[$currency] ?? 0, $currency),
            ), $currencies),
            comingUp: $comingUp,
            willConvert: $willConvert,
        );
    }

    /**
     * Get the Subscription's next charged payment from today on, if it falls inside the coming-up window.
     */
    private function nextPayment(Subscription $subscription, CarbonImmutable $today): ?UpcomingPayment
    {
        $last = $today->addDays(self::COMING_UP_DAYS);
        $date = $this->paymentDatesIn($subscription, $today, $last)[0] ?? null;

        return $date === null ? null : new UpcomingPayment($subscription, $date, $subscription->priceOn($date));
    }

    /**
     * Get the days the Subscription is charged on, from the first day to the last, both included.
     *
     * Only Active and Cancelled Subscriptions are charged, and a Cancelled one only on days before its "ends on" date.
     *
     * @return list<CarbonImmutable>
     */
    private function paymentDatesIn(Subscription $subscription, CarbonImmutable $first, CarbonImmutable $last): array
    {
        if (! in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Cancelled], true)) {
            return [];
        }

        $dates = [];

        if (! $subscription->renews_automatically) {
            $dates[] = CarbonImmutable::parse($subscription->next_payment_date->format('Y-m-d'));
        } else {
            $cycle = $subscription->cycle();
            $date = $cycle->firstOnOrAfter($subscription->cycle_start_date, new DateTimeImmutable($first->format('Y-m-d')));

            while ($date->format('Y-m-d') <= $last->format('Y-m-d')) {
                $dates[] = CarbonImmutable::parse($date->format('Y-m-d'));
                $date = $cycle->firstOnOrAfter($subscription->cycle_start_date, $date->modify('+1 day'));
            }
        }

        return array_values(array_filter($dates, fn (CarbonImmutable $date) => $date >= $first
            && $date <= $last
            && $subscription->countsAsCostOn($date)));
    }

    /**
     * Add an amount to the running total of its currency.
     *
     * @param  array<string, int>  $totals  Minor units by currency
     */
    private function add(array &$totals, Money $amount): void
    {
        $totals[$amount->currency] = ($totals[$amount->currency] ?? 0) + $amount->minor;
    }
}
