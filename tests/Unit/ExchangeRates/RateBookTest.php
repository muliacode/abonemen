<?php

namespace Tests\Unit\ExchangeRates;

use App\ValueObjects\Money;
use App\ValueObjects\Rate;
use App\ValueObjects\RateBook;
use App\ValueObjects\RateQuote;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The one module that converts money on a day (ADR 0023): pure, so that statistics and Budgets can ask it the same way.
 */
class RateBookTest extends TestCase
{
    /**
     * A book like the ECB's: everything quoted against the euro, Monday 26 to Friday 30 January 2026.
     *
     * @param  array<string, string>  $values  Units of each currency for one euro, on every one of the days
     * @param  list<string>  $days
     */
    private function ecb(array $values = ['USD' => '1.0585', 'JPY' => '172.11', 'GBP' => '0.833'], array $days = ['2026-01-26', '2026-01-27', '2026-01-28', '2026-01-29', '2026-01-30'], int $maxAge = 14): RateBook
    {
        $quotes = [];

        foreach ($days as $day) {
            foreach ($values as $currency => $value) {
                $quotes[] = new RateQuote('EUR', $currency, $day, $value);
            }
        }

        return new RateBook($quotes, $maxAge);
    }

    private function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date);
    }

    public function test_the_same_currency_needs_no_rate_and_no_book(): void
    {
        $converted = (new RateBook)->convert(Money::ofMinor(1234, 'EUR'), 'EUR', $this->day('2026-01-30'));

        $this->assertSame(1234, $converted->money->minor);
        $this->assertTrue($converted->rate->isIdentity());
        $this->assertNull($converted->rate->date);
    }

    public function test_euro_into_another_currency_multiplies_by_the_rate_rounding_half_a_minor_unit_up(): void
    {
        // 10.00 EUR x 1.0585 = 10.585 USD, which is 10.59 (the half goes up).
        $converted = $this->ecb()->convert(Money::ofMinor(1000, 'EUR'), 'USD', $this->day('2026-01-30'));

        $this->assertSame(1059, $converted->money->minor);
        $this->assertSame('USD', $converted->money->currency);
        $this->assertSame('1.0585', $converted->rate->value);
        $this->assertSame('2026-01-30', $converted->rate->date->format('Y-m-d'));
    }

    public function test_another_currency_into_euro_goes_the_other_way_round(): void
    {
        // 10.00 USD / 1.0585 = 9.4473 EUR.
        $converted = $this->ecb()->convert(Money::ofMinor(1000, 'USD'), 'EUR', $this->day('2026-01-30'));

        $this->assertSame(945, $converted->money->minor);
        $this->assertSame('2026-01-30', $converted->rate->date->format('Y-m-d'));
    }

    public function test_two_currencies_are_converted_through_the_base_they_are_both_quoted_against(): void
    {
        // 1.00 USD x (172.11 / 1.0585) = 162.59 JPY, and yen has no minor unit: 163.
        $converted = $this->ecb()->convert(Money::ofMinor(100, 'USD'), 'JPY', $this->day('2026-01-30'));

        $this->assertSame(163, $converted->money->minor);
        $this->assertSame('JPY', $converted->money->currency);
    }

    public function test_the_number_of_minor_units_of_each_currency_is_respected(): void
    {
        $book = $this->ecb(['JPY' => '172.11', 'KWD' => '0.3251']);

        // 1,000.00 EUR is 172,110 JPY, and 325.100 KWD (three decimals) is 325,100 minor units.
        $this->assertSame(172110, $book->convert(Money::ofMinor(100000, 'EUR'), 'JPY', $this->day('2026-01-30'))->money->minor);
        $this->assertSame(325100, $book->convert(Money::ofMinor(100000, 'EUR'), 'KWD', $this->day('2026-01-30'))->money->minor);
        $this->assertSame(100000, $book->convert(Money::ofMinor(325100, 'KWD'), 'EUR', $this->day('2026-01-30'))->money->minor);
    }

    public function test_a_weekend_takes_the_latest_rate_on_or_before_the_day(): void
    {
        $saturday = $this->ecb()->convert(Money::ofMinor(1000, 'EUR'), 'USD', $this->day('2026-01-31'));
        $monday = $this->ecb()->convert(Money::ofMinor(1000, 'EUR'), 'USD', $this->day('2026-02-02'));

        $this->assertSame('2026-01-30', $saturday->rate->date->format('Y-m-d'));
        $this->assertSame('2026-01-30', $monday->rate->date->format('Y-m-d'));
    }

    public function test_a_day_takes_the_rate_of_that_day_not_a_later_one(): void
    {
        $book = new RateBook([
            new RateQuote('EUR', 'USD', '2026-01-29', '1.0500'),
            new RateQuote('EUR', 'USD', '2026-01-30', '1.0600'),
        ]);

        $this->assertSame('1.0500', $book->rate('EUR', 'USD', $this->day('2026-01-29'))->value);
        $this->assertSame('1.0600', $book->rate('EUR', 'USD', $this->day('2026-01-30'))->value);
        $this->assertNull($book->rate('EUR', 'USD', $this->day('2026-01-28')), 'A rate from the future is never used.');
    }

    public function test_the_order_the_rates_are_given_in_does_not_matter(): void
    {
        $book = new RateBook([
            new RateQuote('EUR', 'USD', '2026-01-30', '1.0600'),
            new RateQuote('EUR', 'USD', '2026-01-28', '1.0400'),
            new RateQuote('EUR', 'USD', '2026-01-29', '1.0500'),
        ]);

        $this->assertSame('1.0500', $book->rate('EUR', 'USD', $this->day('2026-01-29'))->value);
    }

    public function test_a_rate_that_is_too_old_is_not_used(): void
    {
        $book = $this->ecb(maxAge: 14);

        $this->assertNotNull($book->rate('EUR', 'USD', $this->day('2026-02-13')), 'Fourteen days after the last rate is still fine.');
        $this->assertNull($book->rate('EUR', 'USD', $this->day('2026-02-14')));
        $this->assertNull($book->convert(Money::ofMinor(1000, 'EUR'), 'USD', $this->day('2026-03-01')));
    }

    public function test_a_currency_without_a_rate_is_not_converted_and_nothing_is_guessed(): void
    {
        $this->assertNull($this->ecb()->convert(Money::ofMinor(1000, 'CHF'), 'EUR', $this->day('2026-01-30')));
        $this->assertNull($this->ecb()->convert(Money::ofMinor(1000, 'EUR'), 'CHF', $this->day('2026-01-30')));
        $this->assertNull($this->ecb()->convert(Money::ofMinor(1000, 'USD'), 'CHF', $this->day('2026-01-30')));
        $this->assertNull((new RateBook)->convert(Money::ofMinor(1000, 'USD'), 'EUR', $this->day('2026-01-30')));
    }

    public function test_a_rate_through_the_base_is_as_old_as_the_older_of_the_two(): void
    {
        $book = new RateBook([
            new RateQuote('EUR', 'USD', '2026-01-30', '1.0585'),
            new RateQuote('EUR', 'JPY', '2026-01-28', '172.11'),
        ]);

        $this->assertSame('2026-01-28', $book->rate('USD', 'JPY', $this->day('2026-01-30'))->date->format('Y-m-d'));
    }

    public function test_the_first_of_two_rates_for_the_same_pair_and_day_is_kept(): void
    {
        $book = new RateBook([
            new RateQuote('EUR', 'USD', '2026-01-30', '1.0585'),
            new RateQuote('EUR', 'USD', '2026-01-30', '9.9999'),
        ]);

        $this->assertSame('1.0585', $book->rate('EUR', 'USD', $this->day('2026-01-30'))->value);
    }

    public function test_a_rate_can_be_applied_again_later_and_gives_the_same_amount(): void
    {
        // What a Paid Payment does: keep the three facts of the rate, and convert with them whatever the rates do afterwards.
        $rate = $this->ecb()->rate('USD', 'EUR', $this->day('2026-01-30'));
        $stored = new Rate('USD', 'EUR', $rate->value, $rate->date);

        $this->assertSame($rate->apply(Money::ofMinor(12345, 'USD'))->minor, $stored->apply(Money::ofMinor(12345, 'USD'))->minor);
    }

    public function test_a_rate_only_converts_the_currency_it_is_from(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Rate('USD', 'EUR', '0.94'))->apply(Money::ofMinor(100, 'GBP'));
    }

    public function test_a_small_cross_rate_keeps_its_digits(): void
    {
        // 1 / 19,000 is 0.0000526315789...: cut at twelve decimals it would lose about 2e-8 of itself, and round down.
        $book = new RateBook([new RateQuote('EUR', 'VND', '2026-01-30', '19000')]);

        $rate = $book->rate('VND', 'EUR', $this->day('2026-01-30'));

        $this->assertSame('0.000052631578947368', $rate->value);
    }

    public function test_a_large_amount_keeps_every_digit(): void
    {
        // One billion rupiah (it has no minor unit) at 19,605.54 per euro is 51,005.99 EUR: exact, with no float in between.
        $book = new RateBook([new RateQuote('EUR', 'IDR', '2026-01-30', '19605.54')]);

        $this->assertSame(5100599, $book->convert(Money::ofMinor(1_000_000_000, 'IDR'), 'EUR', $this->day('2026-01-30'))->money->minor);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
     */
    public static function badQuotes(): array
    {
        return [
            'same currency' => ['EUR', 'EUR', '2026-01-30', '1'],
            'not a code' => ['EUR', 'usd', '2026-01-30', '1.05'],
            'not a day' => ['EUR', 'USD', '2026-02-30', '1.05'],
            'zero' => ['EUR', 'USD', '2026-01-30', '0'],
            'not a number' => ['EUR', 'USD', '2026-01-30', 'NaN'],
            'negative' => ['EUR', 'USD', '2026-01-30', '-1.05'],
            'absurd' => ['EUR', 'USD', '2026-01-30', '1234567890123.5'],
        ];
    }

    #[DataProvider('badQuotes')]
    public function test_a_rate_that_is_not_one_is_refused(string $base, string $quote, string $date, string $value): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RateQuote($base, $quote, $date, $value);
    }
}
