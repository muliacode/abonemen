<?php

namespace App\ValueObjects;

use App\Enums\CycleUnit;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * A minimum term on a Subscription: it runs until the commitment end date, optionally rolls over by a renewal length in
 * months, and cancelling inside it may cost an early-cancellation fee.
 *
 * Cancelling "inside" the Commitment means ending the Subscription before the commitment end date: ending on that day
 * leaves nothing to pay, because the payment dated that day starts the next term.
 *
 * The fee is information only. It is worked out here, on demand, and is never part of a price, a payment or a total.
 */
final readonly class Commitment
{
    public function __construct(
        public DateTimeImmutable $endsOn,
        public ?int $renewalMonths,
        public EarlyCancellationFee $fee,
    ) {
        if ($renewalMonths !== null && $renewalMonths < 1) {
            throw new InvalidArgumentException('A Commitment renews for at least 1 month.');
        }
    }

    /**
     * Whether ending on the date is inside the Commitment, so that a fee may be due.
     */
    public function containsEnd(DateTimeImmutable $endsOn): bool
    {
        return $endsOn->format('Y-m-d') < $this->endsOn->format('Y-m-d');
    }

    /**
     * Get the commitment end date it rolls over to, so that it lies after today. It stays as it is while it is still ahead,
     * and when there is no renewal length.
     *
     * Every end date is worked out from the one that was typed, never from the previous one, so that a term that began on
     * the 31st falls on the last day of a short month and returns to the 31st.
     */
    public function rolledOver(DateTimeImmutable $today): DateTimeImmutable
    {
        if ($this->renewalMonths === null || $this->endsOn->format('Y-m-d') > $today->format('Y-m-d')) {
            return $this->endsOn;
        }

        $cycle = new Cycle($this->renewalMonths, CycleUnit::Month);

        return $cycle->firstOnOrAfter($this->endsOn, $today->modify('+1 day'));
    }

    /**
     * Work out what ending on the date is expected to cost, for a Subscription with this cycle and price history.
     *
     * The payments that would still have been made inside the Commitment are those dated from the day it ends up to the
     * commitment end date, each at the price valid on its own date, so a Price change inside the Commitment is followed.
     * Null when it is not known, because a share cannot be added up over payments in different currencies.
     */
    public function expectedFee(Cycle $cycle, DateTimeImmutable $cycleStart, PriceHistory $prices, DateTimeImmutable $endsOn): ?Money
    {
        $fallback = $prices->on($endsOn);

        if (! $this->containsEnd($endsOn)) {
            return Money::ofMinor(0, $fallback->currency);
        }

        // A fixed fee is due even when no payment remains; a share of nothing is nothing.
        $dates = $cycle->datesInRange($cycleStart, $endsOn, $this->endsOn);

        return $this->fee->costOf(array_map(fn (DateTimeImmutable $date) => $prices->on($date), $dates), $fallback);
    }
}
