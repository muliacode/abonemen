<?php

namespace App\Enums;

/**
 * What a Subscription gets when it follows the Household's default (Visibility::HouseholdDefault).
 */
enum HouseholdVisibility: string
{
    case Everyone = 'everyone';
    case Hidden = 'hidden';

    /**
     * Get the display label for the choice.
     */
    public function label(): string
    {
        return match ($this) {
            self::Everyone => __('Visible to everyone'),
            self::Hidden => __('Hidden from Viewers and Contributors'),
        };
    }

    /**
     * Get one plain sentence on what the choice means.
     */
    public function description(): string
    {
        return match ($this) {
            self::Everyone => __('Everyone in the Household can see the Subscriptions that follow this choice.'),
            self::Hidden => __('Viewers and Contributors see only what they hold, or what is made visible to them.'),
        };
    }
}
