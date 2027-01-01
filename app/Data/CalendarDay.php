<?php

namespace App\Data;

use App\ValueObjects\Money;
use Carbon\CarbonImmutable;

/**
 * One day of a month calendar, with the payments and notes that fall on it.
 *
 * A day of the week that belongs to the next or the previous month only fills the row (`inMonth` is false) and holds nothing.
 */
readonly class CalendarDay
{
    /**
     * @param  list<CalendarPayment>  $payments  By Subscription name
     * @param  list<CalendarMarker>  $markers  By Subscription name
     */
    public function __construct(
        public CarbonImmutable $date,
        public bool $inMonth,
        public bool $isToday,
        public array $payments = [],
        public array $markers = [],
    ) {
        //
    }

    /**
     * Whether anything falls on the day.
     */
    public function hasContent(): bool
    {
        return $this->payments !== [] || $this->markers !== [];
    }

    /**
     * Get what is charged that day, a sum for each currency, never converted. A Skipped payment is not charged.
     *
     * @return list<Money>
     */
    public function totals(): array
    {
        return CalendarMonth::sum(array_map(fn (CalendarPayment $payment) => $payment->amount, $this->payments));
    }

    /**
     * How many payments are charged that day.
     */
    public function chargedCount(): int
    {
        return count(array_filter($this->payments, fn (CalendarPayment $payment) => $payment->counts()));
    }
}
