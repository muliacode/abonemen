<?php

namespace App\Enums;

/**
 * Which twelve months of the statistics a breakdown covers: the last twelve, the current month included, or the next twelve.
 */
enum StatisticsWindow: string
{
    case Past = 'past';
    case Next = 'next';

    /**
     * How many months the statistics look back, the current month included, and ahead.
     */
    public const MONTHS = 12;

    /**
     * Get the words for the window.
     */
    public function label(): string
    {
        return match ($this) {
            self::Past => __('Last 12 months'),
            self::Next => __('Next 12 months'),
        };
    }
}
