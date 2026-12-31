<?php

namespace Tests\Unit\ValueObjects;

use App\Enums\DateFormat;
use App\Enums\NumberFormat;
use App\Enums\TimeFormat;
use App\Enums\WeekStart;
use App\ValueObjects\Formats;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FormatsTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function languages(): array
    {
        return [
            'English' => ['en', '1,234.56 EUR'],
            'Dutch' => ['nl', '1.234,56 EUR'],
            'German' => ['de', '1.234,56 EUR'],
            'Indonesian' => ['id', '1.234,56 EUR'],
            'French' => ['fr', "1\u{202F}234,56 EUR"],
        ];
    }

    #[DataProvider('languages')]
    public function test_a_language_writes_money_as_its_readers_expect_when_nothing_was_chosen(string $locale, string $expected): void
    {
        $this->assertSame($expected, Formats::automatic($locale)->money(Money::ofMinor(123456, 'EUR')));
    }

    public function test_money_always_ends_with_its_currency_code_and_keeps_the_currencys_decimals(): void
    {
        $formats = Formats::automatic('en');

        $this->assertSame('1,500 JPY', $formats->money(Money::ofMinor(1500, 'JPY')));
        $this->assertSame('1.234 KWD', $formats->money(Money::ofMinor(1234, 'KWD')));
        $this->assertSame('0.05 EUR', $formats->money(Money::ofMinor(5, 'EUR')));
        $this->assertSame('1,234,567.00 USD', $formats->money(Money::ofMinor(123456700, 'USD')));
    }

    public function test_money_follows_a_chosen_number_format_whatever_the_language(): void
    {
        $money = Money::ofMinor(123456, 'EUR');
        $dutch = new Formats('nl', NumberFormat::CommaThenPoint, DateFormat::DayMonthYear, WeekStart::Monday, TimeFormat::TwentyFourHour);

        $this->assertSame('1,234.56 EUR', $dutch->money($money));
        $this->assertSame('1,234.56 EUR', $money->format($dutch));
        $this->assertSame('1.234,56 EUR', (new Formats('en', NumberFormat::PointThenComma, DateFormat::DayMonthYear, WeekStart::Monday, TimeFormat::TwentyFourHour))->money($money));
    }

    public function test_money_can_still_be_written_from_just_a_language(): void
    {
        $this->assertSame('15,99 EUR', Money::ofMinor(1599, 'EUR')->format('nl'));
    }

    public function test_a_number_is_grouped_in_thousands_with_the_chosen_marks(): void
    {
        $this->assertSame('1,234.5', Formats::automatic('en')->number(1234.5, 1));
        $this->assertSame('12', Formats::automatic('nl')->number(12));
        $this->assertSame('1.234.567', Formats::automatic('nl')->number(1234567));
    }

    /**
     * @return array<string, array{DateFormat, string, string}>
     */
    public static function dates(): array
    {
        return [
            'day month year' => [DateFormat::DayMonthYear, '31 January 2027', '31 January'],
            'month day year' => [DateFormat::MonthDayYear, 'January 31, 2027', 'January 31'],
            'year month day' => [DateFormat::YearMonthDay, '2027-01-31', '01-31'],
            'numeric day month year' => [DateFormat::NumericDayMonthYear, '31/01/2027', '31/01'],
            'numeric month day year' => [DateFormat::NumericMonthDayYear, '01/31/2027', '01/31'],
        ];
    }

    #[DataProvider('dates')]
    public function test_a_date_is_written_in_the_chosen_order(DateFormat $format, string $withYear, string $withoutYear): void
    {
        $formats = new Formats('en', NumberFormat::CommaThenPoint, $format, WeekStart::Monday, TimeFormat::TwentyFourHour);
        $date = CarbonImmutable::parse('2027-01-31');

        $this->assertSame($withYear, $formats->date($date));
        $this->assertSame($withoutYear, $formats->date($date, withYear: false));
    }

    public function test_the_month_is_written_in_the_language_of_the_reader(): void
    {
        $date = CarbonImmutable::parse('2027-01-31');

        $this->assertSame('31 januari 2027', Formats::automatic('nl')->date($date));
        $this->assertSame('31 janvier 2027', Formats::automatic('fr')->date($date));
        $this->assertSame('31 Januari 2027', Formats::automatic('id')->date($date));
        $this->assertSame('31 Januar 2027', Formats::automatic('de')->date($date));
    }

    public function test_a_date_does_not_move_when_it_is_written(): void
    {
        $formats = Formats::automatic('en');

        $this->assertSame('31 January 2027', $formats->date(new \DateTimeImmutable('2027-01-31', new \DateTimeZone('Pacific/Auckland'))));
        $this->assertSame('31 January 2027', $formats->date(new \DateTime('2027-01-31 23:59:59', new \DateTimeZone('America/Los_Angeles'))));
    }

    public function test_a_time_is_written_on_the_chosen_clock(): void
    {
        $moment = CarbonImmutable::parse('2027-01-31 14:05');

        $this->assertSame('14:05', Formats::automatic('nl')->time($moment));
        $this->assertSame('2:05 PM', Formats::automatic('en')->time($moment));
        $this->assertSame('12:00 AM', Formats::automatic('en')->time(CarbonImmutable::parse('2027-01-31 00:00')));
    }

    public function test_each_language_has_a_default_for_the_first_day_of_the_week(): void
    {
        $this->assertSame(WeekStart::Monday, Formats::automatic('nl')->weekStart);
        $this->assertSame(WeekStart::Monday, Formats::automatic('en')->weekStart);
        $this->assertSame(WeekStart::Sunday, Formats::automatic('id')->weekStart);
        $this->assertSame([1, 0, 6], array_map(fn (WeekStart $day) => $day->dayNumber(), WeekStart::cases()));
    }

    public function test_a_day_is_named_in_the_readers_language(): void
    {
        $this->assertSame('maandag', Formats::automatic('nl')->dayName(WeekStart::Monday));
        $this->assertSame('Sunday', Formats::automatic('en')->dayName(WeekStart::Sunday));
    }

    public function test_every_stored_value_is_a_choice_that_can_be_read_back(): void
    {
        foreach ([NumberFormat::class, DateFormat::class, WeekStart::class, TimeFormat::class] as $enum) {
            foreach ($enum::cases() as $case) {
                $this->assertSame($case, $enum::from($case->value));
                $this->assertLessThanOrEqual(20, strlen($case->value));
            }
        }
    }
}
