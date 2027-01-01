<?php

namespace App\Enums;

/**
 * An outbound call the platform can make, each off until it is switched on. See the glossary.
 */
enum Connection: string
{
    case Email = 'email';

    /** Fetching a website's icon for a Subscription: its web address is sent to that site. */
    case WebsiteIcon = 'website-icon';

    /**
     * The version of what the Disclosure says is sent. Raise it when the data or the recipients change, never for
     * wording, so that Owners confirm again exactly when their earlier consent no longer covers what is sent.
     */
    public function disclosureVersion(): int
    {
        return match ($this) {
            self::Email => 1,
            self::WebsiteIcon => 1,
        };
    }
}
