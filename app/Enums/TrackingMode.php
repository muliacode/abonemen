<?php

namespace App\Enums;

/**
 * How a Household handles payments (ADR 0004): worked out from the cycle, or each one stored and confirmed.
 */
enum TrackingMode: string
{
    case Projected = 'projected';
    case Recorded = 'recorded';

    /**
     * Get the plain word for the mode.
     */
    public function label(): string
    {
        return match ($this) {
            self::Projected => __('Projected'),
            self::Recorded => __('Recorded'),
        };
    }

    /**
     * Get what the mode means, in a sentence a person can choose by.
     */
    public function description(): string
    {
        return match ($this) {
            self::Projected => __('Payments are worked out from each Subscription\'s price and cycle. There is nothing to confirm.'),
            self::Recorded => __('Every charge becomes a payment you confirm as paid, with the amount that was really charged, or skip.'),
        };
    }
}
