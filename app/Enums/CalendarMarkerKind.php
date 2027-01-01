<?php

namespace App\Enums;

/**
 * The quiet notes a month calendar keeps next to its payments: dates that matter but are not a payment themselves.
 *
 * Each says what it is in words and has its own icon, so none is told by colour alone.
 */
enum CalendarMarkerKind: string
{
    case TrialStartsBilling = 'trial-starts-billing';
    case TrialCancelBy = 'trial-cancel-by';
    case MinimumTermEnds = 'minimum-term-ends';

    /**
     * Get what the note says, in plain words.
     */
    public function label(): string
    {
        return match ($this) {
            self::TrialStartsBilling => __('Trial starts billing'),
            self::TrialCancelBy => __('Last day to cancel the trial'),
            self::MinimumTermEnds => __('Minimum term ends: last day to cancel'),
        };
    }

    /**
     * Get the name of the icon that goes with the words.
     */
    public function icon(): string
    {
        return match ($this) {
            self::TrialStartsBilling => 'play-circle',
            self::TrialCancelBy => 'flag',
            self::MinimumTermEnds => 'lock-closed',
        };
    }
}
