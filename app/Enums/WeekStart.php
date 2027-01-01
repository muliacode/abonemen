<?php

namespace App\Enums;

/**
 * The day a week starts on in calendars.
 */
enum WeekStart: string
{
    case Monday = 'monday';
    case Sunday = 'sunday';
    case Saturday = 'saturday';

    /**
     * Get the day a language's weeks start on, which is what a User who never chose gets.
     */
    public static function forLanguage(string $locale): self
    {
        return match ($locale) {
            'id' => self::Sunday,
            default => self::Monday,
        };
    }

    /**
     * Get the day as a number, 0 for Sunday to 6 for Saturday, as Carbon and JavaScript count.
     */
    public function dayNumber(): int
    {
        return match ($this) {
            self::Monday => 1,
            self::Sunday => 0,
            self::Saturday => 6,
        };
    }
}
