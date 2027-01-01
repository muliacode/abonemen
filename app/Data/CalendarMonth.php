<?php

namespace App\Data;

use App\ValueObjects\Money;
use Carbon\CarbonImmutable;

/**
 * A month of payments laid out in whole weeks, for a grid, and the same days as a plain list.
 */
readonly class CalendarMonth
{
    /**
     * @param  list<list<CalendarDay>>  $weeks  Whole weeks from the first day of the week before the 1st to the one after the last
     */
    public function __construct(
        public CarbonImmutable $first,
        public array $weeks,
    ) {
        //
    }

    /**
     * Get the days of the month itself that have a payment or a note, in order: what the list shows.
     *
     * @return list<CalendarDay>
     */
    public function busyDays(): array
    {
        return array_values(array_filter(
            array_merge(...$this->weeks),
            fn (CalendarDay $day) => $day->inMonth && $day->hasContent(),
        ));
    }

    /**
     * Get what is charged in the whole month, a sum for each currency, never converted.
     *
     * @return list<Money>
     */
    public function totals(): array
    {
        $amounts = [];

        foreach ($this->busyDays() as $day) {
            foreach ($day->payments as $payment) {
                $amounts[] = $payment->amount;
            }
        }

        return self::sum($amounts);
    }

    /**
     * Add amounts up per currency, currencies in alphabetical order. Amounts that are null (nothing charged) are left out.
     *
     * @param  list<Money|null>  $amounts
     * @return list<Money>
     */
    public static function sum(array $amounts): array
    {
        $minor = [];

        foreach ($amounts as $amount) {
            if ($amount !== null) {
                $minor[$amount->currency] = ($minor[$amount->currency] ?? 0) + $amount->minor;
            }
        }

        ksort($minor);

        return array_map(fn (string $currency) => Money::ofMinor($minor[$currency], $currency), array_keys($minor));
    }
}
