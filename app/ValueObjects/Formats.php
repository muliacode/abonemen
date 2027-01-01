<?php

namespace App\ValueObjects;

use App\Enums\DateFormat;
use App\Enums\NumberFormat;
use App\Enums\TimeFormat;
use App\Enums\WeekStart;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use NumberFormatter;

/**
 * How one person reads numbers, dates and times: the one place the app turns an amount or a day into text (ADR 0022).
 *
 * Everything a person reads goes through here, screens and emails alike, so that a User's choices apply everywhere and a
 * language's own habits are the default for anyone who never chose. What is stored never changes: amounts stay integer
 * minor units and dates stay calendar dates. Exports do not use this at all; they write ISO dates and plain decimals.
 */
final readonly class Formats
{
    public function __construct(
        public string $locale,
        public NumberFormat $numbers,
        public DateFormat $dates,
        public WeekStart $weekStart,
        public TimeFormat $time,
    ) {
        //
    }

    /**
     * Get the formats a language reads in, for anyone who has chosen nothing.
     */
    public static function automatic(string $locale): self
    {
        return new self(
            $locale,
            NumberFormat::forLanguage($locale),
            DateFormat::forLanguage($locale),
            WeekStart::forLanguage($locale),
            TimeFormat::forLanguage($locale),
        );
    }

    /**
     * Get the formats a User reads in: each choice they made, and their language's habit for the rest.
     *
     * Without a User, or without a chosen language, the current language is used. That is how a Reminder is written for
     * its recipient when a command sends it, and how a guest reads an invitation.
     */
    public static function forUser(?User $user, ?string $locale = null): self
    {
        return self::choosing(
            $locale ?? $user?->locale->value ?? app()->getLocale(),
            $user?->number_format,
            $user?->date_format,
            $user?->week_starts_on,
            $user?->time_format,
        );
    }

    /**
     * Get the formats for the choices made, a language's habit standing in for each one not made.
     */
    public static function choosing(string $locale, ?NumberFormat $numbers = null, ?DateFormat $dates = null, ?WeekStart $weekStart = null, ?TimeFormat $time = null): self
    {
        $automatic = self::automatic($locale);

        return new self($locale, $numbers ?? $automatic->numbers, $dates ?? $automatic->dates, $weekStart ?? $automatic->weekStart, $time ?? $automatic->time);
    }

    /**
     * Get the formats of whoever the app is being shown to now.
     */
    public static function current(): self
    {
        return self::forUser(auth()->user());
    }

    /**
     * Write a number with the given decimals, grouped in thousands: "1,234.56".
     */
    public function number(float|int $value, int $decimals = 0): string
    {
        $formatter = new NumberFormatter('en', NumberFormatter::DECIMAL);
        $formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $decimals);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $decimals);
        $formatter->setSymbol(NumberFormatter::DECIMAL_SEPARATOR_SYMBOL, $this->numbers->decimalSeparator());
        $formatter->setSymbol(NumberFormatter::GROUPING_SEPARATOR_SYMBOL, $this->numbers->groupSeparator());

        return (string) $formatter->format($value);
    }

    /**
     * Write an amount with its currency code after it: "1,234.56 EUR".
     *
     * The code always follows the amount, so a figure is never shown without its meaning.
     */
    public function money(Money $money): string
    {
        $digits = $money->decimals();

        return $this->number($money->minor / 10 ** $digits, $digits).' '.$money->currency;
    }

    /**
     * Write several amounts side by side, one for each currency: "12.99 EUR · 2.99 USD".
     *
     * @param  list<Money>  $amounts
     */
    public function moneys(array $amounts): string
    {
        return implode(' · ', array_map(fn (Money $money) => $this->money($money), $amounts));
    }

    /**
     * Write a calendar date, in words or digits as chosen, with the year or without it, and with the weekday in front
     * when it helps to know on which day it falls.
     */
    public function date(DateTimeInterface $date, bool $withYear = true, bool $weekday = false): string
    {
        return $this->in($date)->isoFormat(($weekday ? 'dddd ' : '').$this->dates->pattern($withYear));
    }

    /**
     * Write a month with its year in words: "June 2026".
     */
    public function monthYear(DateTimeInterface $date): string
    {
        return $this->in($date)->isoFormat('MMMM YYYY');
    }

    /**
     * Write the name of the weekday a date falls on, in full or short ("Monday", "Mon"), for the head of a calendar column.
     */
    public function weekdayName(DateTimeInterface $date, bool $short = false): string
    {
        return $this->in($date)->isoFormat($short ? 'ddd' : 'dddd');
    }

    /**
     * Write a time of day on the chosen clock.
     */
    public function time(DateTimeInterface $moment): string
    {
        return $this->in($moment)->isoFormat($this->time->pattern());
    }

    /**
     * Get the name of a weekday in the language, for showing a choice of the first day of the week.
     */
    public function dayName(WeekStart $day): string
    {
        return CarbonImmutable::parse($day->value)->settings(['locale' => $this->locale])->isoFormat('dddd');
    }

    /**
     * Get the moment as an immutable date that names its months and days in the reader's language.
     */
    private function in(DateTimeInterface $date): CarbonImmutable
    {
        return CarbonImmutable::instance($date)->settings(['locale' => $this->locale]);
    }
}
