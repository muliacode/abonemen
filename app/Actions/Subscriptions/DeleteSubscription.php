<?php

namespace App\Actions\Subscriptions;

use App\Models\Subscription;

class DeleteSubscription
{
    /**
     * Delete a Subscription for good. What was paid for it in the past leaves the statistics with it.
     */
    public function handle(Subscription $subscription): void
    {
        Subscription::whereKey($subscription->getKey())->delete();
    }
}
