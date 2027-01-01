<?php

namespace App\Support;

use App\Data\ConvertedFigures;
use App\Data\CurrencyTotal;
use App\ValueObjects\Money;
use App\ValueObjects\RateBook;
use Carbon\CarbonImmutable;

/**
 * Turns the dashboard's totals per currency into one total in the Household's main currency, at the latest rates (ADR 0023).
 *
 * It is all or nothing, so that a total is never quietly short: the single total exists only when there is something to
 * convert and every currency has a rate. If even one currency has no rate, no total is made and that currency is named,
 * and the figures stay per currency as they always were. Each currency is converted once, with one rate for its Monthly
 * equivalent and its Due this month, and then added to the others, so the result is the sum of what the breakdown shows.
 *
 * It is pure: it takes the totals, the main currency, a RateBook and the day, and never looks at the clock or the database.
 * Whether rates are on is decided before: an empty RateBook converts nothing.
 */
class ConvertedTotals
{
    /**
     * @param  list<CurrencyTotal>  $totals  One per currency, as SubscriptionTotals made them
     * @param  CarbonImmutable  $on  The Household's own calendar day, for the latest rate on or before it
     */
    public function of(array $totals, string $mainCurrency, RateBook $rates, CarbonImmutable $on): ConvertedFigures
    {
        $monthly = 0;
        $due = 0;
        $rateDate = null;
        $converted = false;
        $unconverted = [];

        foreach ($totals as $total) {
            $rate = $rates->rate($total->currency, $mainCurrency, $on);

            if ($rate === null) {
                $unconverted[] = $total->currency;

                continue;
            }

            $monthly += $rate->apply($total->monthlyEquivalent)->minor;
            $due += $rate->apply($total->dueThisMonth)->minor;

            if (! $rate->isIdentity()) {
                $converted = true;
                $rateDate = $rateDate === null || $rate->date < $rateDate ? $rate->date : $rateDate;
            }
        }

        if ($unconverted !== [] || ! $converted) {
            return new ConvertedFigures(null, null, $unconverted);
        }

        return new ConvertedFigures(
            new CurrencyTotal($mainCurrency, Money::ofMinor($monthly, $mainCurrency), Money::ofMinor($due, $mainCurrency)),
            $rateDate,
            [],
        );
    }
}
