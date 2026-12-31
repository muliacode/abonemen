<?php

namespace App\Actions\Subscriptions;

use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\Subscription;
use App\ValueObjects\Commitment;
use App\ValueObjects\EarlyCancellationFee;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;

class RollCommitmentsForward
{
    /**
     * Roll every Commitment whose end date has passed, and that has a renewal length, forward to the end of its next term.
     *
     * "Passed" is judged on each Household's own calendar day, in its time zone: a Commitment that ends today is still
     * in its last day, the cancel-by date, and rolls tomorrow. The new end date is the first one, counting renewal
     * lengths from the stored one, that is today or later, so a run that was missed for a while catches up in one step. A Commitment without a renewal length is left alone, and a
     * Cancelled or Ended Subscription has nothing to renew.
     *
     * Safe to run as often as wanted: the end date is only changed from the value that was read, so a second run, or a
     * person editing at the same moment, changes nothing twice. Only plain columns are read (the end date and the
     * renewal length), so it needs no Household key.
     *
     * @return int How many Subscriptions were rolled forward
     */
    public function handle(?DateTimeInterface $now = null): int
    {
        $rolled = 0;

        Household::query()->select(['id', 'timezone'])->each(function (Household $household) use ($now, &$rolled) {
            $today = ($now ? CarbonImmutable::instance($now) : CarbonImmutable::now())->setTimezone($household->timezone)->format('Y-m-d');

            Subscription::query()
                ->where('household_id', $household->id)
                ->whereNotIn('status', [SubscriptionStatus::Cancelled, SubscriptionStatus::Ended])
                ->whereNotNull('commitment_renewal_months')
                ->whereDate('commitment_ends_on', '<', $today)
                ->eachById(function (Subscription $subscription) use ($today, &$rolled) {
                    $ends = $subscription->commitment_ends_on->format('Y-m-d');

                    $next = (new Commitment(new DateTimeImmutable($ends), $subscription->commitment_renewal_months, EarlyCancellationFee::none()))
                        ->rolledOver(new DateTimeImmutable($today));

                    // Only if nobody changed the date in the meantime.
                    $rolled += Subscription::whereKey($subscription->id)
                        ->whereDate('commitment_ends_on', $ends)
                        ->update(['commitment_ends_on' => $next->format('Y-m-d')]);
                });
        });

        return $rolled;
    }
}
