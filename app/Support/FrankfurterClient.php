<?php

namespace App\Support;

use App\Exceptions\ExchangeRateException;
use App\Models\ExchangeRate;
use App\ValueObjects\RateQuote;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Symfony\Component\Intl\Currencies;

/**
 * Asks the Frankfurter API for the ECB's euro reference rates. The only place the app talks to it.
 *
 * It does not decide whether it may: FetchExchangeRates checks the Instance Admin's switch before it is ever called.
 * What it sends is the same for every instance and every Household: a dated request for the ECB's rates, with a generic
 * User-Agent. It carries no name, address, currency of a Household or any other data. Like everything outbound it fails
 * quietly into an ExchangeRateException, which the caller turns into "try again tomorrow" and never into a broken page.
 */
class FrankfurterClient
{
    /** Seconds to wait for a connection, and for the whole answer. The scheduled job can afford to wait, and so can the Instance Admin's own switch, which fetches once when it is turned on. No other page ever calls this. */
    private const CONNECT_TIMEOUT = 5;

    private const TIMEOUT = 15;

    /**
     * The ECB's rates for every day from the first to the last, both included: one for each currency, against the euro.
     * A day nothing was published for (a weekend) has none, and the answer starts at the last day before the first if
     * that is needed to cover it.
     *
     * Entries that are not a usable rate are left out; an answer with nothing usable in it is refused.
     *
     * @return list<RateQuote>
     *
     * @throws ExchangeRateException
     */
    public function between(CarbonImmutable $first, CarbonImmutable $last): array
    {
        try {
            $response = Http::withUserAgent('Abonemen')
                ->acceptJson()
                ->connectTimeout(self::CONNECT_TIMEOUT)
                ->timeout(self::TIMEOUT)
                ->get(rtrim((string) config('services.frankfurter.url'), '/').'/v2/rates', [
                    'providers' => 'ECB',
                    'base' => ExchangeRate::BASE,
                    'from' => $first->format('Y-m-d'),
                    'to' => $last->format('Y-m-d'),
                ]);
        } catch (ConnectionException) {
            throw ExchangeRateException::unreachable();
        }

        if ($response->status() === 429) {
            throw ExchangeRateException::rateLimited();
        }

        if (! $response->successful()) {
            throw ExchangeRateException::failed($response->status());
        }

        $entries = $response->json();

        if (! is_array($entries) || ! array_is_list($entries)) {
            throw ExchangeRateException::malformed();
        }

        $quotes = [];

        foreach ($entries as $entry) {
            if ($quote = $this->quoteFrom($entry)) {
                $quotes[] = $quote;
            }
        }

        if ($entries !== [] && $quotes === []) {
            throw ExchangeRateException::malformed();
        }

        return $quotes;
    }

    /**
     * One entry of the answer as a rate, or null when it is not one: another base, the euro against itself, a code that
     * is not a currency, or a rate that is missing, not a number or not above zero.
     */
    private function quoteFrom(mixed $entry): ?RateQuote
    {
        if (! is_array($entry) || ($entry['base'] ?? null) !== ExchangeRate::BASE) {
            return null;
        }

        $quote = $entry['quote'] ?? null;
        $rate = $entry['rate'] ?? null;

        if (! is_string($quote) || ! is_string($entry['date'] ?? null) || ! (is_int($rate) || is_float($rate)) || ! is_finite((float) $rate)) {
            return null;
        }

        if (! preg_match('/^[A-Z]{3}$/', $quote) || ! Currencies::exists($quote)) {
            return null;
        }

        try {
            // Through ten decimals of text, so that a float such as 1.0585 is stored as exactly that.
            return new RateQuote(ExchangeRate::BASE, $quote, $entry['date'], rtrim(rtrim(sprintf('%.10F', $rate), '0'), '.'));
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
