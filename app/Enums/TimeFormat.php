<?php

namespace App\Enums;

/**
 * Whether a time of day is written on a 24-hour clock or a 12-hour one.
 */
enum TimeFormat: string
{
    case TwentyFourHour = '24h';
    case TwelveHour = '12h';

    /**
     * Get the clock a language reads, which is what a User who never chose gets.
     */
    public static function forLanguage(string $locale): self
    {
        return $locale === 'en' ? self::TwelveHour : self::TwentyFourHour;
    }

    /**
     * Get the pattern, in Carbon's isoFormat tokens.
     */
    public function pattern(): string
    {
        return match ($this) {
            self::TwentyFourHour => 'HH:mm',
            self::TwelveHour => 'h:mm A',
        };
    }
}
