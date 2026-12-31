<?php

namespace App\ValueObjects;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * What a Subscription cost over time: its first price and every Price change after it.
 *
 * This is the one place that answers "what is the price, and in which currency, on this date?". Everything that
 * adds up money by date (totals, the Monthly equivalent, Budgets) asks it, so that they all follow the price valid
 * at the time.
 *
 * Dates are calendar dates. A price applies from its date on, the date itself included, until the next price
 * starts. A date before the first price takes that first price, so a change dated before the first payment
 * simply makes the earlier price the first. Two prices that start on the same date cannot both be valid: the one
 * given last wins.
 */
final readonly class PriceHistory
{
    /** @var list<PricePoint> Oldest first */
    private array $points;

    /**
     * @param  iterable<PricePoint>  $points  In the order they were recorded, which settles two with the same date
     *
     * @throws InvalidArgumentException when there is no price at all
     */
    public function __construct(iterable $points)
    {
        $ordered = [];

        foreach ($points as $point) {
            $ordered[] = [$point, count($ordered)];
        }

        if ($ordered === []) {
            throw new InvalidArgumentException('A price history holds at least one price.');
        }

        // The position breaks a tie between equal dates, so the one given last is the one that stays valid.
        usort($ordered, fn (array $a, array $b) => [$a[0]->from, $a[1]] <=> [$b[0]->from, $b[1]]);

        $this->points = array_map(fn (array $entry) => $entry[0], $ordered);
    }

    /**
     * Get the price valid on the date.
     */
    public function on(DateTimeInterface $date): Money
    {
        return $this->pointOn($date)->price;
    }

    /**
     * Get the step of the history that is valid on the date.
     */
    public function pointOn(DateTimeInterface $date): PricePoint
    {
        $day = $date->format('Y-m-d');
        $valid = $this->points[0];

        foreach ($this->points as $point) {
            if ($point->from > $day) {
                break;
            }

            $valid = $point;
        }

        return $valid;
    }

    /**
     * Get every price with the date it starts, oldest first.
     *
     * @return list<PricePoint>
     */
    public function points(): array
    {
        return $this->points;
    }
}
