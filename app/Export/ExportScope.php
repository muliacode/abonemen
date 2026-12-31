<?php

namespace App\Export;

/**
 * How much of a Household an export covers.
 */
enum ExportScope: string
{
    /** Everything the requester may read. This is what every User gets. */
    case Visible = 'visible';

    /** The whole Household, hidden Subscriptions included. Owners only. */
    case Household = 'household';

    /**
     * The policy ability that allows the scope.
     */
    public function ability(): string
    {
        return match ($this) {
            self::Visible => 'export',
            self::Household => 'exportWhole',
        };
    }
}
