<?php

namespace App\ValueObjects;

use DateTimeInterface;

/**
 * One step of a price history: a price (with its currency) that applies from a calendar date on.
 */
final readonly class PricePoint
{
    /**
     * The calendar date as "Y-m-d". Any time of day or time zone on the date that is passed in is ignored.
     */
    public string $from;

    /**
     * @param  int|null  $id  The id of the stored step this came from, if it came from one
     */
    public function __construct(DateTimeInterface $from, public Money $price, public ?int $id = null)
    {
        $this->from = $from->format('Y-m-d');
    }
}
