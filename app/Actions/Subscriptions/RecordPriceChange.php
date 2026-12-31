<?php

namespace App\Actions\Subscriptions;

use App\Models\Subscription;
use App\Models\SubscriptionPrice;
use App\ValueObjects\Money;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * The one place a Price change is recorded: a new price, and optionally a new currency, from a date on.
 */
class RecordPriceChange
{
    public function __construct(private SyncCurrentPrices $sync)
    {
        //
    }

    /**
     * Record that the Subscription costs the given price from the given day on (the day itself included).
     *
     * The day may be in the past or in the future. A change already recorded for the same day is replaced, so correcting
     * a mistake is recording it again. Payments before the day keep their price. The stored price follows at once when
     * the change is already valid today, and on its day otherwise.
     */
    public function handle(Subscription $subscription, DateTimeImmutable $effectiveFrom, Money $price): SubscriptionPrice
    {
        return DB::transaction(function () use ($subscription, $effectiveFrom, $price) {
            // Held back until the end of the transaction, so that two changes made at the same moment cannot interleave.
            $subscription = Subscription::whereKey($subscription->getKey())->lockForUpdate()->firstOrFail();

            $day = $effectiveFrom->format('Y-m-d');

            $step = $subscription->prices()->whereDate('effective_from', $day)->first() ?? new SubscriptionPrice([
                'household_id' => $subscription->household_id,
                'subscription_id' => $subscription->getKey(),
                'effective_from' => $day,
            ]);

            $step->fill(['price_minor' => $price->minor, 'currency' => $price->currency])->save();

            $this->sync->forSubscription($subscription, CarbonImmutable::now($subscription->household->timezone)->format('Y-m-d'));

            return $step;
        });
    }
}
