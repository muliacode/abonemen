<?php

namespace Tests\Unit\ExchangeRates;

use App\Data\ConvertedFigures;
use App\Data\CurrencyTotal;
use App\Support\ConvertedTotals;
use App\ValueObjects\Money;
use App\ValueObjects\RateBook;
use App\ValueObjects\RateQuote;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/**
 * One total in the main currency, only when every currency has a rate (ADR 0023).
 */
class ConvertedTotalsTest extends TestCase
{
    private function total(string $currency, int $monthly, int $due): CurrencyTotal
    {
        return new CurrencyTotal($currency, Money::ofMinor($monthly, $currency), Money::ofMinor($due, $currency));
    }

    private function book(): RateBook
    {
        return new RateBook([
            new RateQuote('EUR', 'USD', '2026-01-30', '1.25'),
            new RateQuote('EUR', 'GBP', '2026-01-29', '0.80'),
        ]);
    }

    private function convert(array $totals, string $main = 'EUR', ?RateBook $book = null): ConvertedFigures
    {
        return (new ConvertedTotals)->of($totals, $main, $book ?? $this->book(), CarbonImmutable::parse('2026-01-30'));
    }

    public function test_every_currency_is_converted_into_the_main_currency_and_added_up(): void
    {
        $figures = $this->convert([$this->total('EUR', 1000, 2000), $this->total('GBP', 800, 1600), $this->total('USD', 1250, 2500)]);

        $this->assertSame('EUR', $figures->total->currency);
        // 10.00 + 8.00 GBP / 0.80 = 10.00 + 12.50 USD / 1.25 = 10.00.
        $this->assertSame(3000, $figures->total->monthlyEquivalent->minor);
        $this->assertSame(6000, $figures->total->dueThisMonth->minor);
        $this->assertSame([], $figures->unconverted);
    }

    public function test_the_date_told_is_the_oldest_of_the_rates_used(): void
    {
        $figures = $this->convert([$this->total('GBP', 800, 800), $this->total('USD', 1250, 1250)]);

        $this->assertSame('2026-01-29', $figures->rateDate->format('Y-m-d'));
    }

    public function test_a_currency_without_a_rate_is_named_and_no_total_is_made(): void
    {
        $figures = $this->convert([$this->total('EUR', 1000, 1000), $this->total('CHF', 500, 500), $this->total('USD', 1250, 1250)]);

        $this->assertNull($figures->total);
        $this->assertNull($figures->rateDate);
        $this->assertSame(['CHF'], $figures->unconverted);
    }

    public function test_with_only_the_main_currency_there_is_nothing_to_convert(): void
    {
        $figures = $this->convert([$this->total('EUR', 1000, 1000)]);

        $this->assertNull($figures->total);
        $this->assertSame([], $figures->unconverted);
    }

    public function test_the_main_currency_can_be_another_one(): void
    {
        $figures = $this->convert([$this->total('EUR', 1000, 1000), $this->total('USD', 1250, 1250)], 'USD');

        $this->assertSame('USD', $figures->total->currency);
        $this->assertSame(2500, $figures->total->monthlyEquivalent->minor);
    }

    public function test_with_rates_off_the_book_is_empty_and_nothing_is_converted(): void
    {
        $figures = $this->convert([$this->total('EUR', 1000, 1000), $this->total('USD', 1250, 1250)], 'EUR', new RateBook);

        $this->assertNull($figures->total);
        $this->assertSame(['USD'], $figures->unconverted);
    }

    public function test_no_totals_is_nothing(): void
    {
        $figures = $this->convert([]);

        $this->assertNull($figures->total);
        $this->assertSame([], $figures->unconverted);
    }
}
