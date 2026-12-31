<?php

namespace App\Support;

use App\Data\ConvertingTrial;
use App\Models\Subscription;
use Carbon\CarbonImmutable;

/**
 * Which Trials will start billing, for the "will start billing" line of the dashboard.
 *
 * Whether a Trial converts, and what it will first pay, is the Subscription's own to say (ADR 0015); this only turns
 * that into the line's data, so that SubscriptionTotals does not know how a Trial is stored.
 */
class TrialConversions
{
    /**
     * Get what the Trial will start to cost and from when, or null when it is not a Trial that will convert.
     */
    public function of(Subscription $subscription): ?ConvertingTrial
    {
        $price = $subscription->firstPaidPrice();

        if (! $subscription->willConvert() || $price === null) {
            return null;
        }

        return new ConvertingTrial($subscription, CarbonImmutable::parse($subscription->trial_ends_on->format('Y-m-d')), $price);
    }
}
