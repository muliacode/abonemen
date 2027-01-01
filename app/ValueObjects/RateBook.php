<?php

namespace App\ValueObjects;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Exchange rates by day, and the one place that answers "what is this worth in that currency on this day?".
 *
 * It is pure: it is handed the published rates and never reads a database, a clock or the network, so statistics and
 * Budgets ask it the same way the dashboard does (ExchangeRates builds one from the stored rates).
 *
 *     $book->convert(Money::ofMinor(1000, 'USD'), 'EUR', $day)   // ConvertedMoney, or null when there is no rate
 *
 * How a rate is found:
 *
 * - The same currency is never converted and needs no rate.
 * - A rate is the latest one published on or before the day, so weekends and holidays, when nothing is published, take
 *   Friday's. One older than $maxAgeDays is not used at all: a long-stale rate is worse than saying there is none.
 * - Two currencies are related directly, in either direction, or through a base both are quoted against (the ECB quotes
 *   everything against the euro, so USD to JPY goes through EUR). Through a base, the rate's day is the older of the two.
 * - A currency with no usable rate gives null, never a guess.
 */
final class RateBook
{
    /** @var array<string, list<array{0: string, 1: numeric-string}>> "BASE>QUOTE" to [day, value] pairs, latest day first */
    private array $series = [];

    /** @var list<string> */
    private array $bases = [];

    /**
     * @param  iterable<RateQuote>  $quotes  In any order; two for the same pair and day keep the first
     */
    public function __construct(iterable $quotes = [], private int $maxAgeDays = 14)
    {
        $seen = [];
        $bases = [];

        foreach ($quotes as $quote) {
            $key = $quote->base.'>'.$quote->quote;

            if (isset($seen[$key][$quote->date])) {
                continue;
            }

            $seen[$key][$quote->date] = true;
            $this->series[$key][] = [$quote->date, $quote->value];
            $bases[$quote->base] = true;
        }

        foreach ($this->series as &$days) {
            usort($days, fn (array $a, array $b) => strcmp($b[0], $a[0]));
        }

        unset($days);

        $this->bases = array_keys($bases);
        sort($this->bases);
    }

    /**
     * The rate that converts from one currency to another on a day, or null when there is none.
     */
    public function rate(string $from, string $to, DateTimeInterface $on): ?Rate
    {
        if ($from === $to) {
            return Rate::identity($from);
        }

        $day = $on->format('Y-m-d');

        $direct = $this->latest($from, $to, $day);

        if ($direct !== null) {
            return $this->make($from, $to, $direct[1], $direct[0]);
        }

        $inverse = $this->latest($to, $from, $day);

        if ($inverse !== null) {
            return $this->make($from, $to, bcdiv('1', $inverse[1], Rate::SCALE), $inverse[0]);
        }

        foreach ($this->bases as $base) {
            $toFrom = $this->latest($base, $from, $day);
            $toTo = $this->latest($base, $to, $day);

            if ($toFrom !== null && $toTo !== null) {
                return $this->make($from, $to, bcdiv($toTo[1], $toFrom[1], Rate::SCALE), min($toFrom[0], $toTo[0]));
            }
        }

        return null;
    }

    /**
     * The amount in another currency at the rate of the day, or null when there is no rate for it.
     */
    public function convert(Money $amount, string $to, DateTimeInterface $on): ?ConvertedMoney
    {
        $rate = $this->rate($amount->currency, $to, $on);

        return $rate === null ? null : new ConvertedMoney($rate->apply($amount), $rate);
    }

    /**
     * The latest published rate of a pair on or before the day, if it is not too old.
     *
     * @return array{0: string, 1: numeric-string}|null
     */
    private function latest(string $base, string $quote, string $day): ?array
    {
        $oldest = CarbonImmutable::parse($day)->subDays($this->maxAgeDays)->format('Y-m-d');

        foreach ($this->series[$base.'>'.$quote] ?? [] as $entry) {
            if ($entry[0] <= $day) {
                return $entry[0] >= $oldest ? $entry : null;
            }
        }

        return null;
    }

    /**
     * @param  numeric-string  $value
     */
    private function make(string $from, string $to, string $value, string $day): ?Rate
    {
        // A rate that rounds away to nothing cannot convert anything: treat it as not there.
        return bccomp($value, '0', Rate::SCALE) > 0 ? new Rate($from, $to, $value, CarbonImmutable::parse($day)) : null;
    }
}
