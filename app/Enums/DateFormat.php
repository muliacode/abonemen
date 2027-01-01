<?php

namespace App\Enums;

/**
 * How a calendar date is written: the order of day, month and year, with the month in words or in digits.
 */
enum DateFormat: string
{
    case DayMonthYear = 'dmy';
    case MonthDayYear = 'mdy';
    case YearMonthDay = 'ymd';
    case NumericDayMonthYear = 'dmy-numeric';
    case NumericMonthDayYear = 'mdy-numeric';

    /**
     * Get the format a language writes dates in, which is what a User who never chose gets. Every launch language writes
     * day, month in words, year, so none is told apart yet; a language that reads otherwise is added here.
     */
    public static function forLanguage(string $locale): self
    {
        return self::DayMonthYear;
    }

    /**
     * Get the pattern, in Carbon's isoFormat tokens, with the year or without it.
     */
    public function pattern(bool $withYear = true): string
    {
        return match ($this) {
            self::DayMonthYear => $withYear ? 'D MMMM YYYY' : 'D MMMM',
            self::MonthDayYear => $withYear ? 'MMMM D, YYYY' : 'MMMM D',
            self::YearMonthDay => $withYear ? 'YYYY-MM-DD' : 'MM-DD',
            self::NumericDayMonthYear => $withYear ? 'DD/MM/YYYY' : 'DD/MM',
            self::NumericMonthDayYear => $withYear ? 'MM/DD/YYYY' : 'MM/DD',
        };
    }

    /**
     * Get the pattern for a month with its year, in Carbon's isoFormat tokens: "March 2026", "2026-03" or "03/2026".
     */
    public function monthPattern(): string
    {
        return match ($this) {
            self::DayMonthYear, self::MonthDayYear => 'MMMM YYYY',
            self::YearMonthDay => 'YYYY-MM',
            self::NumericDayMonthYear, self::NumericMonthDayYear => 'MM/YYYY',
        };
    }
}
