<?php

namespace App\Enums;

/**
 * How a User wants the app to look: light, dark, or whatever their device is set to.
 */
enum Theme: string
{
    case System = 'system';
    case Light = 'light';
    case Dark = 'dark';

    /**
     * Get the plain words for the choice.
     */
    public function label(): string
    {
        return match ($this) {
            self::System => __('Follow my device'),
            self::Light => __('Light'),
            self::Dark => __('Dark'),
        };
    }

    /**
     * Get the name of the Heroicon shown beside the choice.
     */
    public function icon(): string
    {
        return match ($this) {
            self::System => 'computer-desktop',
            self::Light => 'sun',
            self::Dark => 'moon',
        };
    }
}
