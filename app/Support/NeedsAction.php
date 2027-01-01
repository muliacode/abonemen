<?php

namespace App\Support;

use App\Data\NeedsActionItem;
use App\Enums\NeedsActionKind;
use App\Enums\SubscriptionStatus;
use App\Models\Household;
use App\Models\Payment;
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
 * - the "renew by" date of a Subscription that does not renew automatically, near or already passed;
 * - in Recorded mode, the Payments nobody has confirmed whose day has passed (Payment::isOverdueOn), however far back.
 *
 * A Subscription has at most one item of the dates above, so that the list stays short: its cancel-by deadline if it has
 * one in reach, otherwise whichever date falls first. Ended Subscriptions and every date further away say nothing, and
 * neither does anything else about a Subscription: not its price, nor a late payment of one that renews by itself.
 *
 * Overdue Payments are a kind of their own, because they are a different question (did it go through?) from a deadline:
 * a Subscription can have a deadline item and an overdue-Payment item side by side. Several late Payments of one
 * Subscription make one item, dated by the oldest, so that a few missed months are one line.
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
     * @param  iterable<Payment>  $payments  The Payments of a Household that records them, each with its Subscription loaded;
     *                                       only the Due ones whose day has passed count. Pass none in Projected mode.
     * @return list<NeedsActionItem>
     */
    public function items(iterable $subscriptions, CarbonImmutable $today, int $leadDays, iterable $payments = []): array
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

        array_push($items, ...$this->overduePayments($payments, $today));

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
        $today = $household->today($now);

        return $this->items(
            Subscription::query()
                ->readableBy($user, $household)
                ->where('household_id', $household->getKey())
                ->whereIn('status', [SubscriptionStatus::Trial, SubscriptionStatus::Active, SubscriptionStatus::Paused, SubscriptionStatus::Cancelled])
                ->get(),
            $today,
            $household->reminderLeadDays(),
            // Only a Household that records its payments has Payments to confirm; in Projected mode nothing is asked, even
            // of Payments left over from before the switch back (ADR 0019).
            $household->isRecorded()
                ? Payment::query()->overdueOn($today)->where('household_id', $household->getKey())->readableBy($user, $household)->with('subscription.prices')->get()
                : [],
        );
    }

    /**
     * Get one item for each Subscription that has overdue Payments, dated by the oldest of them.
     *
     * @param  iterable<Payment>  $payments
     * @return list<NeedsActionItem>
     */
    private function overduePayments(iterable $payments, CarbonImmutable $today): array
    {
        $bySubscription = [];

        foreach ($payments as $payment) {
            if ($payment->isOverdueOn($today)) {
                $bySubscription[$payment->subscription_id][] = $payment;
            }
        }

        $items = [];

        foreach ($bySubscription as $overdue) {
            usort($overdue, fn (Payment $a, Payment $b) => [$a->due_on->format('Y-m-d'), $a->getKey()] <=> [$b->due_on->format('Y-m-d'), $b->getKey()]);

            $items[] = new NeedsActionItem(NeedsActionKind::PaymentOverdue, $overdue[0]->subscription, CarbonImmutable::parse($overdue[0]->due_on->format('Y-m-d')), $today, $overdue);
        }

        return $items;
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
