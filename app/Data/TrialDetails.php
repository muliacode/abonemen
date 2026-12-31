<?php

namespace App\Data;

use DateTimeImmutable;

/**
 * What a person fills in about a free trial: the day it ends, the last day to cancel without being charged (never later
 * than the day it ends) and whether it starts billing then or just stops.
 */
final readonly class TrialDetails
{
    public function __construct(
        public DateTimeImmutable $endsOn,
        public DateTimeImmutable $cancelBy,
        public bool $converts = true,
    ) {
        //
    }
}
