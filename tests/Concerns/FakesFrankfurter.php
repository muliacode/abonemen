<?php

namespace Tests\Concerns;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A stand-in for the Frankfurter API, so that no test ever reaches the network. Anything else that is requested fails.
 */
trait FakesFrankfurter
{
    /**
     * What the API answers for the ECB's rates: one entry per day and currency, against the euro.
     *
     * @param  array<string, array<string, float>>  $days  Day, then currency and rate
     * @return list<array{date: string, base: string, quote: string, rate: float}>
     */
    private function ecbAnswer(array $days = ['2026-01-29' => ['USD' => 1.0585, 'JPY' => 172.11, 'GBP' => 0.833], '2026-01-30' => ['USD' => 1.0601, 'JPY' => 171.5, 'GBP' => 0.831]]): array
    {
        $entries = [];

        foreach ($days as $day => $rates) {
            foreach ($rates as $currency => $rate) {
                $entries[] = ['date' => $day, 'base' => 'EUR', 'quote' => $currency, 'rate' => $rate];
            }
        }

        return $entries;
    }

    /**
     * Answer the rates request with this body and status, and refuse every other request.
     *
     * @param  array<mixed>|string  $body
     */
    private function frankfurterAnswers(array|string $body, int $status = 200): void
    {
        Http::preventStrayRequests();
        Http::fake(['api.frankfurter.dev/*' => Http::response($body, $status)]);
    }

    private function nothingMayBeRequested(): void
    {
        Http::preventStrayRequests();
        Http::fake();
    }

    private function assertNothingRequested(): void
    {
        Http::assertNothingSent();
    }

    /**
     * @return list<Request>
     */
    private function requests(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0])->all();
    }
}
