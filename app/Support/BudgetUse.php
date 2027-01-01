<?php

namespace App\Support;

use App\Data\BudgetFigures;
use App\Enums\BudgetScope;
use App\Models\Budget;
use App\Models\Subscription;
use App\ValueObjects\Money;
use App\ValueObjects\RateBook;
use Carbon\CarbonImmutable;

/**
 * How much of each Budget is used: the one place that decides it (ADR 0024).
 *
 * The use of a Budget is the monthly equivalent of the Subscriptions in its scope (the whole Household, one Category, or
 * the ones a Member holds) that count: Active ones, Cancelled ones until their "ends on" date, and Trials set to start
 * billing, at the price valid today. The adding up is SubscriptionTotals's (monthlyEquivalents); this only picks what is
 * in scope and turns each currency into the main currency through the RateBook (ADR 0023).
 *
 * It is pure: Budgets, Subscriptions, a RateBook and a day in, figures out, with nothing read from the database or the
 * clock. An empty RateBook (exchange rates are off) converts nothing, so only main-currency Subscriptions count. A currency
 * without a rate is never guessed: it is left out and named in the figures, so that the screen can say what was not counted.
 */
class BudgetUse
{
    public function __construct(private SubscriptionTotals $totals)
    {
        //
    }

    /**
     * @param  iterable<Budget>  $budgets  The ones to work out, each with its Household loaded
     * @param  iterable<Subscription>  $subscriptions  Every Subscription of the Household, with their prices loaded
     * @param  CarbonImmutable  $today  The calendar day in the Household's time zone
     * @return list<BudgetFigures> In the order of the Budgets
     */
    public function of(iterable $budgets, iterable $subscriptions, string $mainCurrency, RateBook $rates, CarbonImmutable $today): array
    {
        $subscriptions = [...$subscriptions];
        $figures = [];

        foreach ($budgets as $budget) {
            $figures[] = $this->figuresOf($budget, $subscriptions, $mainCurrency, $rates, $today);
        }

        return $figures;
    }

    /**
     * @param  array<Subscription>  $subscriptions
     */
    private function figuresOf(Budget $budget, array $subscriptions, string $mainCurrency, RateBook $rates, CarbonImmutable $today): BudgetFigures
    {
        $inScope = array_values(array_filter($subscriptions, fn (Subscription $subscription) => $this->isInScope($budget, $subscription)));

        $use = 0;
        $uncounted = [];
        $rateDate = null;

        foreach ($this->totals->monthlyEquivalents($inScope, $today, withConvertingTrials: true) as $currency => $minor) {
            $rate = $rates->rate($currency, $mainCurrency, $today);

            if ($rate === null) {
                $uncounted[] = $currency;

                continue;
            }

            $use += $rate->apply(Money::ofMinor($minor, $currency))->minor;

            if (! $rate->isIdentity() && $rate->date !== null) {
                $rateDate = $rateDate === null || $rate->date < $rateDate ? $rate->date : $rateDate;
            }
        }

        sort($uncounted);

        $amount = Money::ofMinor($budget->amount_minor, $mainCurrency);

        return new BudgetFigures(
            $budget,
            $amount,
            Money::ofMinor($use, $mainCurrency),
            $amount->minor > 0 ? intdiv($use * 100, $amount->minor) : 0,
            $uncounted,
            $rateDate,
        );
    }

    private function isInScope(Budget $budget, Subscription $subscription): bool
    {
        return match ($budget->scope) {
            BudgetScope::Household => true,
            BudgetScope::Category => $subscription->category_id === $budget->category_id,
            BudgetScope::Member => $subscription->holder_id === $budget->member_id,
        };
    }
}
