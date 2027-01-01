<?php

namespace App\Enums;

/**
 * Who may see one Subscription: what its own setting says, or what the Household decided for all of them.
 *
 * It narrows what Viewers and Contributors see. Roles that hold the permission to see Restricted Subscriptions (Owner and
 * Editor) and a Subscription's Holder always see it (ADR 0002).
 */
enum Visibility: string
{
    /** Follow the Household's default (see HouseholdVisibility). */
    case HouseholdDefault = 'household';

    /** Everyone in the Household sees it, whatever the default is. */
    case Everyone = 'everyone';

    /** Only Owners, Editors and the Holder see it, plus the Users and roles it was shared with. */
    case Restricted = 'restricted';

    /**
     * Get the display label for the choice.
     */
    public function label(): string
    {
        return match ($this) {
            self::HouseholdDefault => __('Household default'),
            self::Everyone => __('Visible to everyone'),
            self::Restricted => __('Restricted'),
        };
    }

    /**
     * Get one plain sentence on what the choice means.
     */
    public function description(HouseholdVisibility $default): string
    {
        return match ($this) {
            self::HouseholdDefault => __('Follows the Household\'s choice, which is now: :choice.', ['choice' => $default->label()]),
            self::Everyone => __('Everyone in the Household can see it.'),
            self::Restricted => __('Only Owners, Editors and the Holder can see it, and anyone you add.'),
        };
    }
}
