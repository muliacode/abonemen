<?php

namespace App\Actions\ExchangeRates;

use App\Exceptions\ExchangeRateException;
use App\Models\ExchangeRate;
use App\Support\ExchangeRates;
use App\Support\FrankfurterClient;
use Carbon\CarbonImmutable;

/**
 * Stores the ECB's dated rates that are not stored yet. The scheduled job and the Instance Admin's switch both run it.
 *
 * It is the gate of the connection: while exchange rates are off it returns at once and the service is never called
 * (ADR 0023). It asks for every day from the newest one it has (or, the first time and after a long pause, the last ninety days) to today, so a
 * run after downtime fills the gap. Rates are only ever added, so running it twice, or twice a day, changes nothing more.
 */
class FetchExchangeRates
{
    /**
     * How far back the first run goes, so that statistics of the last quarter can be converted from the start.
     */
    public const FIRST_RUN_DAYS = 90;

    public function __construct(private ExchangeRates $rates, private FrankfurterClient $client)
    {
        //
    }

    /**
     * @return int How many rates were stored that were not there before
     *
     * @throws ExchangeRateException when the service could not be used; nothing was stored
     */
    public function handle(?CarbonImmutable $today = null): int
    {
        if (! $this->rates->areOn()) {
            return 0;
        }

        // The ECB publishes in the afternoon Central European Time: the server's UTC day is the same day or just behind.
        $today ??= CarbonImmutable::now('UTC')->startOfDay();
        $earliest = $today->subDays(self::FIRST_RUN_DAYS);
        $latest = $this->rates->latestDate();
        $first = $latest === null || $latest < $earliest ? $earliest : $latest;

        $quotes = $this->client->between($first, $today);

        $stored = 0;

        foreach (array_chunk($quotes, 200) as $chunk) {
            $stored += ExchangeRate::query()->insertOrIgnore(array_map(fn ($quote) => [
                'base' => $quote->base,
                'quote' => $quote->quote,
                'rate_date' => $quote->date,
                'rate' => $quote->value,
            ], $chunk));
        }

        return $stored;
    }
}
