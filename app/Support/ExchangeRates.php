<?php

namespace App\Support;

use App\Models\ExchangeRate;
use App\ValueObjects\ConvertedMoney;
use App\ValueObjects\Money;
use App\ValueObjects\RateBook;
use App\ValueObjects\RateQuote;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * The stored exchange rates, as the RateBook that answers questions about them (ADR 0023).
 *
 * This is where the Instance Admin's switch is honoured for reading: while exchange rates are off every book is empty, so
 * nothing is converted, even if rates were stored while they were on. Statistics and Budgets use it the same way the
 * dashboard does: ask for a book covering the days and currencies they need, then convert through it.
 *
 *     $book = $rates->bookFor(['USD', 'EUR'], $from, $to);
 *     $book->convert($amount, $household->main_currency, $day);
 *
 * Fetching the rates is not done here (FetchExchangeRates).
 */
class ExchangeRates
{
    /**
     * How many days old a rate may be and still be used. The ECB skips weekends and a few holidays, so anything past a
     * fortnight means the rates have stopped coming, and a total built on them would look current when it is not.
     */
    public const MAX_AGE_DAYS = 14;

    public function __construct(private PlatformSettings $settings)
    {
        //
    }

    /**
     * Whether the Instance Admin has turned exchange rates on.
     */
    public function areOn(): bool
    {
        return $this->settings->exchangeRatesAreOn();
    }

    /**
     * The rates for converting between the currencies on the days from the first to the last (the first alone when no
     * last is given). It holds the latest rate on or before each day, so it reads only the few rows needed, not the table.
     * Empty while exchange rates are off.
     *
     * @param  iterable<string>  $currencies
     */
    public function bookFor(iterable $currencies, DateTimeInterface $first, ?DateTimeInterface $last = null): RateBook
    {
        $currencies = array_values(array_unique([...$currencies]));

        if (! $this->areOn() || $currencies === []) {
            return new RateBook([], self::MAX_AGE_DAYS);
        }

        $from = CarbonImmutable::parse($first->format('Y-m-d'))->subDays(self::MAX_AGE_DAYS);
        $to = CarbonImmutable::parse(($last ?? $first)->format('Y-m-d'));

        $quotes = ExchangeRate::query()
            ->whereIn('quote', $currencies)
            ->whereBetween('rate_date', [$from->format('Y-m-d'), $to->format('Y-m-d')])
            ->get()
            ->map(fn (ExchangeRate $rate) => new RateQuote($rate->base, $rate->quote, $rate->rate_date->format('Y-m-d'), $rate->rate));

        return new RateBook($quotes, self::MAX_AGE_DAYS);
    }

    /**
     * The amount in another currency at the latest rate on or before the day, or null when there is none or rates are off.
     * For one amount; to convert many, ask for a book once and reuse it.
     */
    public function convert(Money $amount, string $to, DateTimeInterface $on): ?ConvertedMoney
    {
        return $this->bookFor([$amount->currency, $to], $on)->convert($amount, $to, $on);
    }

    /**
     * The day of the newest rate stored, or null when there are none.
     */
    public function latestDate(): ?CarbonImmutable
    {
        $latest = ExchangeRate::query()->max('rate_date');

        return $latest === null ? null : CarbonImmutable::parse($latest)->startOfDay();
    }
}
