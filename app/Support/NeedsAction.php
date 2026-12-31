<?php

namespace App\Support;

use App\Data\NeedsActionItem;
use App\Enums\NeedsActionKind;
use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * What the Household should act on, and nothing else: the one place that decides it (glossary: Needs action).
 *
 * An item is one of these, each when its date is no more than the lead time away (the Household's Reminder lead time,
 * 3 days unless changed):
 * - a Trial's cancel-by date, or its last day when nothing is left to cancel (Trial);
 * - a Commitment's end date, which is a cancel-by date (Subscription::cancelByDates);
 * - a Paused Subscription's resume date;
 * - a Cancelled Subscription's "ends on" date, while it can still be undone;
 * - the "renew by" date of a Subscription that does not renew automatically, near or already passed.
 *
 * A Subscription has at most one item, so that the list stays short: its cancel-by deadline if it has one in reach,
 * otherwise whichever date falls first. Ended Subscriptions and
 * every date further away say nothing, and neither does anything else about a Subscription: not its price, nor a late
 * payment of one that renews by itself.
 *
 * `items()` is pure: Subscriptions, today and a lead time in, ordered items out, with nothing read from the database. The
 * dashboard reads it through `forUser()`; Reminders (#20) ask the same question to know who to tell, and when.
 */
class NeedsAction
{
    /**
     * Get the items for the Subscriptions, the one falling first at the top.
     *
     * Items are ordered by date (a "renew by" date that has passed is first), then by kind and then by Subscription,
     * so that the order never changes between two looks at the same day.
     *
     * @param  iterable<Subscription>  $subscriptions
     * @return list<NeedsActionItem>
     */
    public function items(iterable $subscriptions, CarbonImmutable $today, int $leadDays): array
    {
        $items = [];

        foreach ($subscriptions as $subscription) {
            $candidates = [];

            foreach ($this->candidates($subscription, $today) as [$kind, $date]) {
                $item = new NeedsActionItem($kind, $subscription, $date, $today);

                if ($item->days() <= $leadDays) {
                    $candidates[] = $item;
                }
            }

            // A cancel-by deadline costs money if it is missed, so it speaks for the Subscription before any other date does.
            usort($candidates, fn (NeedsActionItem $a, NeedsActionItem $b) => [$a->kind->isCancelBy() ? 0 : 1, ...$this->order($a)] <=> [$b->kind->isCancelBy() ? 0 : 1, ...$this->order($b)]);

            if ($candidates !== []) {
                $items[] = $candidates[0];
            }
        }

        usort($items, fn (NeedsActionItem $a, NeedsActionItem $b) => [...$this->order($a), $a->subscription->getKey()] <=> [...$this->order($b), $b->subscription->getKey()]);

        return $items;
    }

    /**
     * Get the items for the Subscriptions the User may read in the Household, on the Household's own calendar day.
     *
     * It follows the same read scope as the Subscription list, so Visibility applies here once it applies there.
     *
     * @return list<NeedsActionItem>
     */
    public function forUser(User $user, Household $household, ?DateTimeInterface $now = null): array
    {
        return $this->items(
            Subscription::query()
                ->readableBy($user, $household)
                ->where('household_id', $household->getKey())
                ->whereIn('status', [SubscriptionStatus::Trial, SubscriptionStatus::Active, SubscriptionStatus::Paused, SubscriptionStatus::Cancelled])
                ->get(),
            $household->today($now),
            $household->reminderLeadDays(),
        );
    }

    /**
     * Get the dates a Subscription could be listed for, each with its kind, whenever they fall.
     *
     * @return list<array{NeedsActionKind, CarbonImmutable}>
     */
    private function candidates(Subscription $subscription, CarbonImmutable $today): array
    {
        $candidates = [];
        $cancelBy = $subscription->cancelByDates($today);

        foreach ($cancelBy as $source => $date) {
            $candidates[] = [$source === 'trial' ? NeedsActionKind::TrialCancelBy : NeedsActionKind::CommitmentCancelBy, $date];
        }

        // Once there is nothing left to cancel for free (or nothing to cancel at all), the day the free period ends is still worth knowing.
        if ($subscription->hasTrialTerms() && ! isset($cancelBy['trial']) && $this->isTodayOrLater($subscription->trial_ends_on, $today)) {
            $candidates[] = [NeedsActionKind::TrialEnds, $subscription->trial_ends_on];
        }

        if ($subscription->status === SubscriptionStatus::Paused && $subscription->resume_on !== null && $this->isTodayOrLater($subscription->resume_on, $today)) {
            $candidates[] = [NeedsActionKind::Resumes, $subscription->resume_on];
        }

        // On its "ends on" day it is Ended and can no longer be undone, so only the days before it are listed.
        if ($subscription->status === SubscriptionStatus::Cancelled && $subscription->ends_on !== null && $subscription->ends_on->format('Y-m-d') > $today->format('Y-m-d')) {
            $candidates[] = [NeedsActionKind::Ends, $subscription->ends_on];
        }

        if ($subscription->status === SubscriptionStatus::Active && ! $subscription->renews_automatically) {
            $candidates[] = [NeedsActionKind::RenewBy, $subscription->next_payment_date];
        }

        return $candidates;
    }

    private function isTodayOrLater(CarbonImmutable $date, CarbonImmutable $today): bool
    {
        return $date->format('Y-m-d') >= $today->format('Y-m-d');
    }

    /**
     * Get what orders items: the date (a "renew by" that has passed is first), then the kind.
     *
     * @return array{string, int}
     */
    private function order(NeedsActionItem $item): array
    {
        return [$item->date->format('Y-m-d'), $item->kind->rank()];
    }
}
