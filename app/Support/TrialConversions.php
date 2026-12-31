<?php

namespace App\Support;

use App\Data\ConvertingTrial;
use App\Models\Subscription;

/**
 * Which Trials will start billing, for the "will start billing" line of the dashboard.
 *
 * SEAM (#15): the Trials ticket (#15) was not merged when the dashboard was built, so this answers "none" for now.
 * When #15 is in, the body becomes:
 *
 *     return $subscription->willConvert()
 *         ? new ConvertingTrial($subscription, CarbonImmutable::parse($subscription->trial_ends_on->format('Y-m-d')), $subscription->firstPaidPrice())
 *         : null;
 *
 * Nothing else changes: SubscriptionTotals, the page and the tests already use this class.
 */
class TrialConversions
{
    /**
     * Get what the Trial will start to cost and from when, or null when it is not a Trial that will convert.
     */
    public function of(Subscription $subscription): ?ConvertingTrial
    {
        return null;
    }
}
