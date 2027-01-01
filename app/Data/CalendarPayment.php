<?php

namespace App\Data;

use App\Enums\PaymentStatus;
use App\Models\Subscription;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;

/**
 * A payment on a day of the calendar: the Subscription, the day, and what it costs.
 *
 * `status` is the state of a stored Payment (Due, Paid or Skipped), or null for a payment that is only calculated from the
 * cycle. A Skipped payment has no amount, and a Paid one holds what was really charged.
 */
readonly class CalendarPayment
{
    public function __construct(
        public Subscription $subscription,
        public CarbonImmutable $date,
        public ?Money $amount,
        public ?PaymentStatus $status = null,
        public bool $overdue = false,
    ) {
        //
    }

    /**
     * Whether the money is part of what is charged that day: everything but a Skipped payment.
     */
    public function counts(): bool
    {
        return $this->amount !== null;
    }
}
