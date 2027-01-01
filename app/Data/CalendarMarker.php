<?php

namespace App\Data;

use App\Enums\CalendarMarkerKind;
use App\Models\Subscription;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;

/**
 * A quiet note on a day of the calendar that is not a payment: a trial that starts billing, or the last day to cancel.
 * It is information and never part of a total.
 */
readonly class CalendarMarker
{
    public function __construct(
        public Subscription $subscription,
        public CarbonImmutable $date,
        public CalendarMarkerKind $kind,
        public ?Money $amount = null,
    ) {
        //
    }
}
