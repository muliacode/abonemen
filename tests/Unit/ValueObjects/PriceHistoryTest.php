<?php

namespace Tests\Unit\ValueObjects;

use App\ValueObjects\Money;
use App\ValueObjects\PriceHistory;
use App\ValueObjects\PricePoint;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class PriceHistoryTest extends TestCase
{
    private function point(string $from, int $minor, string $currency = 'EUR'): PricePoint
    {
        return new PricePoint(new DateTimeImmutable($from), Money::ofMinor($minor, $currency));
    }

    private function on(PriceHistory $history, string $date): string
    {
        $price = $history->on(new DateTimeImmutable($date));

        return $price->minor.' '.$price->currency;
    }

    public function test_a_single_price_is_valid_on_every_date(): void
    {
        $history = new PriceHistory([$this->point('2026-03-10', 999)]);

        $this->assertSame('999 EUR', $this->on($history, '2020-01-01'));
        $this->assertSame('999 EUR', $this->on($history, '2026-03-10'));
        $this->assertSame('999 EUR', $this->on($history, '2090-01-01'));
    }

    public function test_a_change_applies_on_its_effective_date_and_not_before(): void
    {
        $history = new PriceHistory([$this->point('2026-01-05', 999), $this->point('2026-06-01', 1299)]);

        $this->assertSame('999 EUR', $this->on($history, '2026-05-31'));
        $this->assertSame('1299 EUR', $this->on($history, '2026-06-01'));
        $this->assertSame('1299 EUR', $this->on($history, '2026-06-02'));
    }

    public function test_several_changes_each_apply_in_their_own_stretch(): void
    {
        $history = new PriceHistory([
            $this->point('2026-01-05', 999),
            $this->point('2026-06-01', 1299),
            $this->point('2027-02-01', 1499),
        ]);

        $this->assertSame('999 EUR', $this->on($history, '2026-03-01'));
        $this->assertSame('1299 EUR', $this->on($history, '2026-12-31'));
        $this->assertSame('1499 EUR', $this->on($history, '2027-02-01'));
        $this->assertSame('1499 EUR', $this->on($history, '2030-01-01'));
    }

    public function test_the_order_the_prices_are_given_in_does_not_matter(): void
    {
        $history = new PriceHistory([$this->point('2027-02-01', 1499), $this->point('2026-01-05', 999), $this->point('2026-06-01', 1299)]);

        $this->assertSame('999 EUR', $this->on($history, '2026-03-01'));
        $this->assertSame('1299 EUR', $this->on($history, '2026-07-01'));
        $this->assertSame('1499 EUR', $this->on($history, '2027-03-01'));
        $this->assertSame(['2026-01-05', '2026-06-01', '2027-02-01'], array_map(fn (PricePoint $point) => $point->from, $history->points()));
    }

    public function test_a_change_may_switch_the_currency(): void
    {
        $history = new PriceHistory([$this->point('2026-01-05', 999), $this->point('2026-06-01', 1099, 'USD')]);

        $this->assertSame('999 EUR', $this->on($history, '2026-05-31'));
        $this->assertSame('1099 USD', $this->on($history, '2026-06-01'));
    }

    public function test_a_future_dated_change_leaves_today_unchanged_until_its_day(): void
    {
        $history = new PriceHistory([$this->point('2026-01-05', 999), $this->point('2099-01-01', 1999)]);

        $this->assertSame('999 EUR', $this->on($history, '2026-12-31'));
        $this->assertSame('1999 EUR', $this->on($history, '2099-01-01'));
    }

    public function test_a_change_dated_before_the_first_payment_makes_the_earlier_price_the_first(): void
    {
        $history = new PriceHistory([$this->point('2026-03-10', 999), $this->point('2026-03-01', 799)]);

        $this->assertSame('799 EUR', $this->on($history, '2026-02-01'));
        $this->assertSame('799 EUR', $this->on($history, '2026-03-05'));
        $this->assertSame('999 EUR', $this->on($history, '2026-03-10'));
    }

    public function test_a_date_before_the_first_price_takes_the_first_price(): void
    {
        $history = new PriceHistory([$this->point('2026-03-10', 999), $this->point('2026-06-01', 1299)]);

        $this->assertSame('999 EUR', $this->on($history, '1999-01-01'));
    }

    public function test_two_prices_starting_on_the_same_day_leave_the_one_recorded_last(): void
    {
        $history = new PriceHistory([$this->point('2026-01-05', 999), $this->point('2026-06-01', 1299), $this->point('2026-06-01', 1199)]);

        $this->assertSame('999 EUR', $this->on($history, '2026-05-31'));
        $this->assertSame('1199 EUR', $this->on($history, '2026-06-01'));
    }

    public function test_the_time_of_day_and_time_zone_of_a_date_are_ignored(): void
    {
        $history = new PriceHistory([$this->point('2026-01-05', 999), $this->point('2026-06-01', 1299)]);

        $this->assertSame('999 EUR', $this->on($history, '2026-05-31 23:59:59'));
        $this->assertSame('1299 EUR', $this->on($history, '2026-06-01 00:00:00'));
        $this->assertSame('1299 EUR', $this->on($history, '2026-06-01T00:30:00+14:00'));
    }

    public function test_a_history_without_any_price_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new PriceHistory([]);
    }
}
