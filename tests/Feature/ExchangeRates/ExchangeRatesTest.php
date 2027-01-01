<?php

namespace Tests\Feature\ExchangeRates;

use App\Models\ExchangeRate;
use App\Support\ExchangeRates;
use App\Support\PlatformSettings;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The stored rates, read as one RateBook (ADR 0023). Off means empty: nothing is converted, whatever is stored.
 */
class ExchangeRatesTest extends TestCase
{
    use RefreshDatabase;

    private function store(string $quote, string $day, string $rate): void
    {
        ExchangeRate::create(['base' => 'EUR', 'quote' => $quote, 'rate_date' => $day, 'rate' => $rate]);
    }

    private function turnOn(): void
    {
        app(PlatformSettings::class)->setExchangeRates(true);
    }

    public function test_while_they_are_off_nothing_converts_even_if_rates_were_stored(): void
    {
        $this->store('USD', '2026-01-30', '1.0601');

        $this->assertNull(app(ExchangeRates::class)->convert(Money::ofMinor(1000, 'EUR'), 'USD', CarbonImmutable::parse('2026-01-30')));
    }

    public function test_a_weekend_uses_the_latest_rate_on_or_before_it(): void
    {
        $this->turnOn();
        $this->store('USD', '2026-01-29', '1.0500');
        $this->store('USD', '2026-01-30', '1.0600');

        $converted = app(ExchangeRates::class)->convert(Money::ofMinor(1000, 'EUR'), 'USD', CarbonImmutable::parse('2026-02-01'));

        $this->assertSame(1060, $converted->money->minor);
        $this->assertSame('2026-01-30', $converted->rate->date->format('Y-m-d'));
    }

    public function test_the_rate_of_a_past_day_is_the_one_of_that_day_whatever_came_after(): void
    {
        $this->turnOn();
        $this->store('USD', '2026-01-29', '1.0500');
        $this->store('USD', '2026-01-30', '1.0600');
        $rates = app(ExchangeRates::class);

        $this->assertSame(1050, $rates->convert(Money::ofMinor(1000, 'EUR'), 'USD', CarbonImmutable::parse('2026-01-29'))->money->minor);
        $this->assertSame(1060, $rates->convert(Money::ofMinor(1000, 'EUR'), 'USD', CarbonImmutable::parse('2026-01-30'))->money->minor);
    }

    public function test_two_currencies_convert_through_the_euro(): void
    {
        $this->turnOn();
        $this->store('USD', '2026-01-30', '1.0585');
        $this->store('JPY', '2026-01-30', '172.11');

        $this->assertSame(163, app(ExchangeRates::class)->convert(Money::ofMinor(100, 'USD'), 'JPY', CarbonImmutable::parse('2026-01-30'))->money->minor);
    }

    public function test_a_book_covers_a_range_of_days_for_statistics(): void
    {
        $this->turnOn();
        $this->store('USD', '2026-01-10', '1.0400');
        $this->store('USD', '2026-01-30', '1.0600');
        $book = app(ExchangeRates::class)->bookFor(['USD', 'EUR'], CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2026-01-31'));

        $this->assertSame('1.0400', $book->rate('EUR', 'USD', CarbonImmutable::parse('2026-01-20'))->value);
        $this->assertSame('1.0600', $book->rate('EUR', 'USD', CarbonImmutable::parse('2026-01-31'))->value);
    }

    public function test_only_the_currencies_asked_for_are_read(): void
    {
        $this->turnOn();
        $this->store('USD', '2026-01-30', '1.0600');
        $this->store('GBP', '2026-01-30', '0.8300');

        $book = app(ExchangeRates::class)->bookFor(['USD'], CarbonImmutable::parse('2026-01-30'));

        $this->assertNotNull($book->rate('EUR', 'USD', CarbonImmutable::parse('2026-01-30')));
        $this->assertNull($book->rate('EUR', 'GBP', CarbonImmutable::parse('2026-01-30')));
    }

    public function test_rates_that_stopped_arriving_are_not_used_for_today(): void
    {
        $this->turnOn();
        $this->store('USD', '2026-01-02', '1.0600');

        $this->assertNull(app(ExchangeRates::class)->convert(Money::ofMinor(1000, 'EUR'), 'USD', CarbonImmutable::parse('2026-01-30')));
    }

    public function test_the_newest_day_stored_is_known(): void
    {
        $rates = app(ExchangeRates::class);
        $this->assertNull($rates->latestDate());

        $this->store('USD', '2026-01-29', '1.0500');
        $this->store('USD', '2026-01-30', '1.0600');

        $this->assertSame('2026-01-30', $rates->latestDate()->format('Y-m-d'));
    }
}
