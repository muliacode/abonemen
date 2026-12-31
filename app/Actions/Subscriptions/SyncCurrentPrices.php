<?php

namespace App\Actions\Subscriptions;

use App\Models\Household;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * Keeps the price stored on a Subscription equal to the price its history makes valid today.
 *
 * The price history is the truth (see Subscription::priceHistory()). The stored price and currency are a copy of what
 * is valid today, so that everything that only needs "the price now" can read it from the Subscription itself. A Price
 * change that starts today or in the past is copied when it is recorded; one dated in the future waits for its day,
 * and this runs every hour to pick it up. It is idempotent: running it again changes nothing.
 */
class SyncCurrentPrices
{
    /**
     * Bring the stored price of every Subscription that has had a Price change up to date.
     *
     * "Today" is each Household's own calendar day, in its time zone, so a change dated today applies from the Household's
     * midnight. A Subscription that never had a Price change has nothing to move and is not even loaded.
     *
     * @return int How many Subscriptions were changed
     */
    public function handle(?DateTimeInterface $now = null): int
    {
        $changed = 0;

        Household::query()->select(['id', 'timezone'])->each(function (Household $household) use ($now, &$changed) {
            $today = ($now ? CarbonImmutable::instance($now) : CarbonImmutable::now())->setTimezone($household->timezone)->format('Y-m-d');

            Subscription::query()
                ->where('household_id', $household->id)
                ->has('prices', '>', 1)
                ->with('prices')
                ->eachById(function (Subscription $subscription) use ($today, &$changed) {
                    $changed += $this->forSubscription($subscription, $today) ? 1 : 0;
                });
        });

        return $changed;
    }

    /**
     * Bring one Subscription's stored price up to date for the given day ("Y-m-d").
     *
     * @return bool Whether it had to change
     */
    public function forSubscription(Subscription $subscription, string $today): bool
    {
        $subscription->load('prices');

        $valid = $subscription->priceOn(new DateTimeImmutable($today));

        if ($subscription->price_minor === $valid->minor && $subscription->currency === $valid->currency) {
            return false;
        }

        $subscription->update(['price_minor' => $valid->minor, 'currency' => $valid->currency]);

        return true;
    }
}
