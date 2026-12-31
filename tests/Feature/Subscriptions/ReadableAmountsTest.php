<?php

namespace Tests\Feature\Subscriptions;

use App\Enums\CycleUnit;
use App\ValueObjects\Cycle;
use App\ValueObjects\Money;
use Tests\TestCase;

/**
 * An amount is always shown with its currency code and how often it is paid, in the person's language.
 */
class ReadableAmountsTest extends TestCase
{
    public function test_money_is_written_with_its_decimals_and_its_currency_code(): void
    {
        $this->assertSame('15.99 EUR', Money::ofMinor(1599, 'EUR')->format('en'));
        $this->assertSame('10.00 EUR', Money::ofMinor(1000, 'EUR')->format('en'));
        $this->assertSame('15,99 EUR', Money::ofMinor(1599, 'EUR')->format('nl'));
        $this->assertSame('1,234.50 USD', Money::ofMinor(123450, 'USD')->format('en'));
        $this->assertSame('1,500 JPY', Money::ofMinor(1500, 'JPY')->format('en'));
        $this->assertSame('1.234 KWD', Money::ofMinor(1234, 'KWD')->format('en'));
    }

    public function test_a_cycle_is_said_in_plain_words(): void
    {
        $this->assertSame('every month', (new Cycle(1, CycleUnit::Month))->label());
        $this->assertSame('every year', (new Cycle(1, CycleUnit::Year))->label());
        $this->assertSame('every day', (new Cycle(1, CycleUnit::Day))->label());
        $this->assertSame('every week', (new Cycle(1, CycleUnit::Week))->label());
        $this->assertSame('every 3 months', (new Cycle(3, CycleUnit::Month))->label());
        $this->assertSame('every 2 weeks', (new Cycle(2, CycleUnit::Week))->label());
    }

    public function test_the_words_follow_the_language(): void
    {
        app()->setLocale('nl');

        $this->assertSame('elke maand', (new Cycle(1, CycleUnit::Month))->label());
        $this->assertSame('elke 3 maanden', (new Cycle(3, CycleUnit::Month))->label());
    }
}
