<?php

namespace App\Actions\Subscriptions;

use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;

class AdvanceNextPaymentDates
{
    /**
     * Move the next payment date of every Subscription whose date has passed on to its next date, by its cycle.
     *
     * "Passed" is judged on each Household's own calendar day, in its time zone: a payment dated today is still to come.
     * A Subscription that does not renew automatically keeps its date, which is the day it must be renewed by, and only
     * an Active one is moved (the other statuses keep their own dates, see SubscriptionStatus).
     *
     * Dates are worked out from the date the cycle started, never from the previous payment, so a monthly cycle that
     * began on the 31st falls on the last day of a short month and returns to the 31st after it.
     *
     * Nothing protected is read: only dates, cycles and statuses, which are plain.
     *
     * @return int How many Subscriptions were moved
     */
    public function handle(?DateTimeInterface $now = null): int
    {
        $moved = 0;

        Household::query()->select(['id', 'timezone'])->each(function (Household $household) use ($now, &$moved) {
            $today = ($now ? CarbonImmutable::instance($now) : CarbonImmutable::now())->setTimezone($household->timezone)->format('Y-m-d');

            Subscription::query()
                ->where('household_id', $household->id)
                ->where('status', SubscriptionStatus::Active)
                ->where('renews_automatically', true)
                ->whereDate('next_payment_date', '<', $today)
                ->eachById(function (Subscription $subscription) use ($today, &$moved) {
                    $next = $subscription->cycle()->firstOnOrAfter($subscription->cycle_start_date, new DateTimeImmutable($today));

                    // Only if nobody changed the date in the meantime.
                    $moved += Subscription::whereKey($subscription->id)
                        ->whereDate('next_payment_date', $subscription->next_payment_date->toDateString())
                        ->update(['next_payment_date' => $next->format('Y-m-d')]);
                });
        });

        return $moved;
    }
}
